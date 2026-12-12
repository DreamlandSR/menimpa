<?php

namespace App\Jobs;

use App\Enums\RunStatus;
use App\Models\ProcessingRun;
use App\Runs\RunCancelled;
use App\Runs\RunContext;
use App\Runs\RunFailure;
use App\Runs\RunPresenter;
use App\Runs\RunRegistry;
use App\Runs\RunSuperseded;
use App\Services\Vision\VisionException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Job dasar semua run: queued → running → done|failed|cancelled|superseded, mencatat progress, timings & error_*.
 *
 * - Pembatalan: status diubah endpoint cancel; semua penulisan di sini bersyarat `status = running`,
 *   jadi hasil yang terlambat tidak menimpa pembatalan.
 * - Galat vision sementara (mati sesaat, sibuk 503, batas waktu): handler dijalankan ulang di proses
 *   yang sama sampai ATTEMPTS kali (tanpa bergantung driver antrean; `sync` di test pun sama).
 * - Worker mati/timeout: $tries = 1 sehingga Laravel memanggil failed() → run_timeout.
 */
class ProcessRun implements ShouldQueue
{
    use Queueable;

    public const ATTEMPTS = 2;

    /** Jeda sebelum mencoba ulang galat vision sementara (ms). Diubah test agar cepat. */
    public static int $retryDelayMs = 1000;

    public int $tries = 1;

    /** Harus < DB_QUEUE_RETRY_AFTER (config/queue.php) agar job tidak diambil dua kali. */
    public int $timeout = 120;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $runId) {}

    public function handle(RunRegistry $registry, Container $container): void
    {
        $run = ProcessingRun::query()->find($this->runId);
        if ($run === null) {
            return; // proyek (beserta run-nya) sudah dihapus
        }

        $start = hrtime(true);
        $claimed = ProcessingRun::query()
            ->whereKey($run->id)
            ->where('status', RunStatus::Queued)
            ->update(['status' => RunStatus::Running, 'started_at' => now()]);
        if ($claimed === 0) {
            return; // dibatalkan sebelum sempat dikerjakan, atau sudah dikerjakan
        }
        $run->refresh();

        $queuedMs = $run->created_at !== null && $run->started_at !== null
            ? max(0, (int) $run->created_at->diffInMilliseconds($run->started_at))
            : null;
        $context = new RunContext($run);

        try {
            $handler = $container->make($registry->handler($run->type));
            $result = $this->withRetry(fn () => $handler->handle($run, $context));
        } catch (RunCancelled) {
            $this->finish($run, RunStatus::Cancelled, $context, $start, $queuedMs);

            return;
        } catch (RunSuperseded $e) {
            $this->finish($run, RunStatus::Superseded, $context, $start, $queuedMs, [
                'result' => json_encode(['reason' => $e->reason], JSON_THROW_ON_ERROR),
                'progress' => 100,
            ]);

            return;
        } catch (VisionException $e) {
            $this->fail($run, $e->errorCode, $e->getMessage(), $context, $start, $queuedMs);

            return;
        } catch (RunFailure $e) {
            $this->fail($run, $e->errorCode, $e->getMessage(), $context, $start, $queuedMs);

            return;
        } catch (Throwable $e) {
            report($e);
            $this->fail($run, 'server_error', $e::class, $context, $start, $queuedMs);

            return;
        }

        $this->finish($run, RunStatus::Done, $context, $start, $queuedMs, [
            'result' => json_encode($result, JSON_THROW_ON_ERROR),
            'progress' => 100,
        ]);
    }

    /**
     * Dipanggil Laravel bila job melewati batas waktu atau worker mati di tengah jalan.
     */
    public function failed(?Throwable $e): void
    {
        $code = $e instanceof TimeoutExceededException || $e instanceof MaxAttemptsExceededException
            ? 'run_timeout'
            : 'server_error';

        $updated = ProcessingRun::query()
            ->whereKey($this->runId)
            ->whereIn('status', [RunStatus::Queued, RunStatus::Running])
            ->update([
                'status' => RunStatus::Failed,
                'error_code' => $code,
                'error_message' => RunPresenter::message($code),
                'finished_at' => now(),
            ]);

        if ($updated > 0) {
            Log::warning('Run gagal di antrean', ['run' => $this->runId, 'code' => $code, 'reason' => $e ? $e::class : null]);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function withRetry(callable $work): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $work();
            } catch (VisionException $e) {
                if (! $e->retryable || $attempt >= self::ATTEMPTS) {
                    throw $e;
                }
                Log::info('Vision galat sementara, mencoba ulang', ['run' => $this->runId, 'code' => $e->errorCode]);
                usleep(self::$retryDelayMs * 1000);
            }
        }
    }

    private function fail(ProcessingRun $run, string $code, string $reason, RunContext $context, int $start, ?int $queuedMs): void
    {
        // Hanya id, jenis, kode & alasan teknis singkat: tanpa params, isi gambar, atau teks.
        Log::warning('Run gagal', ['run' => $run->id, 'type' => $run->type->value, 'code' => $code, 'reason' => $reason]);

        $this->finish($run, RunStatus::Failed, $context, $start, $queuedMs, [
            'error_code' => $code,
            'error_message' => RunPresenter::message($code),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function finish(ProcessingRun $run, RunStatus $status, RunContext $context, int $start, ?int $queuedMs, array $attributes = []): void
    {
        $timings = $context->timings();
        if ($queuedMs !== null) {
            $timings['queue_ms'] = $queuedMs;
        }
        $timings['total_ms'] = (int) round((hrtime(true) - $start) / 1e6);

        // Update lewat query builder (bersyarat status) tidak menerapkan cast model: JSON dikodekan sendiri.
        $timings = json_encode($timings, JSON_THROW_ON_ERROR);
        $query = ProcessingRun::query()->whereKey($run->id);

        if ($status === RunStatus::Cancelled) {
            // Status sudah diubah oleh endpoint cancel; cukup simpan waktu yang sempat terukur.
            $query->update(['timings' => $timings]);

            return;
        }

        $query->where('status', RunStatus::Running)->update([
            ...$attributes,
            'status' => $status,
            'timings' => $timings,
            'finished_at' => now(),
        ]);
    }
}
