<?php

namespace App\Services\Status;

use App\Enums\RunStatus;
use App\Models\ProcessingRun;
use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Ringkasan kesehatan untuk halaman /status dan GET /api/v1/status (US-23).
 *
 * Tidak pernah memuat rahasia (token, API key), path absolut, isi gambar, atau params run.
 */
final class SystemStatus
{
    /** Job yang menunggu lebih lama dari ini dianggap tanda worker antrean tidak berjalan. */
    public const STALLED_AFTER_SECONDS = 30;

    public function __construct(private readonly VisionClient $vision) {}

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        return [
            'checked_at' => now()->toIso8601String(),
            'vision' => $this->vision(),
            'queue' => $this->queue(),
            'php' => self::php(),
            'ninerouter' => ['enabled' => (bool) config('services.ninerouter.enabled')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function vision(): array
    {
        $start = hrtime(true);
        try {
            $health = $this->vision->health();
        } catch (VisionException $e) {
            return ['reachable' => false, 'error' => $e->errorCode];
        }
        $latency = (int) round((hrtime(true) - $start) / 1e6);

        $tokenError = null;
        try {
            $this->vision->ping();
        } catch (VisionException $e) {
            $tokenError = $e->errorCode;
        }

        $models = collect(is_array($health['models'] ?? null) ? $health['models'] : [])
            ->filter(fn ($m) => is_array($m))
            ->map(fn (array $m) => [
                'name' => (string) ($m['name'] ?? ''),
                'optional' => (bool) ($m['optional'] ?? false),
                'state' => (string) ($m['state'] ?? 'unknown'),
                'loaded' => in_array($m['name'] ?? null, (array) ($health['models_loaded'] ?? []), true),
            ])
            ->values()
            ->all();

        return [
            'reachable' => true,
            'error' => $tokenError,
            'token_ok' => $tokenError === null,
            'latency_ms' => $latency,
            'version' => (string) ($health['version'] ?? ''),
            'python' => (string) ($health['python'] ?? ''),
            'models' => $models,
            'models_ready' => (bool) ($health['models_ready'] ?? false),
            'manifest_error' => is_string($health['manifest_error'] ?? null) ? $health['manifest_error'] : null,
            'provider' => [
                'configured' => (string) ($health['provider_configured'] ?? ''),
                'available' => array_values(array_map('strval', (array) ($health['providers_available'] ?? []))),
                'active' => array_values(array_map('strval', (array) ($health['providers_active'] ?? []))),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function queue(): array
    {
        $connection = (string) config('queue.default');
        $driver = (string) config("queue.connections.{$connection}.driver");

        $jobs = null;
        if ($driver === 'database') {
            $table = (string) config("queue.connections.{$connection}.table", 'jobs');
            $pending = DB::table($table)->whereNull('reserved_at');
            $oldest = (clone $pending)->min('available_at');
            $age = $oldest === null ? null : max(0, now()->getTimestamp() - (int) $oldest);
            $jobs = [
                'pending' => (clone $pending)->count(),
                'reserved' => DB::table($table)->whereNotNull('reserved_at')->count(),
                // Objek JSON walau kosong ({} bukan []).
                'by_queue' => (object) (clone $pending)->selectRaw('queue, count(*) as total')->groupBy('queue')
                    ->pluck('total', 'queue')->map(fn ($n) => (int) $n)->all(),
                'oldest_pending_seconds' => $age,
                'stalled' => $age !== null && $age > self::STALLED_AFTER_SECONDS,
                'stalled_after_seconds' => self::STALLED_AFTER_SECONDS,
            ];
        }

        $failedJobs = null;
        try {
            if (Schema::hasTable('failed_jobs')) {
                $failedJobs = DB::table('failed_jobs')->count();
            }
        } catch (Throwable) {
            $failedJobs = null;
        }

        $since = now()->subDay();
        $counts = ProcessingRun::query()
            ->where(fn ($q) => $q->whereIn('status', [RunStatus::Queued, RunStatus::Running])->orWhere('created_at', '>=', $since))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $last = ProcessingRun::query()
            ->where('status', RunStatus::Done)
            ->whereNotNull('finished_at')
            ->latest('finished_at')
            ->first();

        return [
            'connection' => $connection,
            'driver' => $driver,
            'jobs' => $jobs,
            'failed_jobs' => $failedJobs,
            'runs' => [
                'queued' => (int) ($counts[RunStatus::Queued->value] ?? 0),
                'running' => (int) ($counts[RunStatus::Running->value] ?? 0),
                'failed_24h' => (int) ($counts[RunStatus::Failed->value] ?? 0),
                'done_24h' => (int) ($counts[RunStatus::Done->value] ?? 0),
            ],
            'last_run' => $last === null ? null : [
                'type' => $last->type->value,
                'finished_at' => $last->finished_at?->toIso8601String(),
                'total_ms' => isset($last->timings['total_ms']) ? (int) $last->timings['total_ms'] : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function php(): array
    {
        $required = ((int) config('menimpa.upload.max_mb') + 2) * 1024 * 1024;
        $upload = (string) ini_get('upload_max_filesize');
        $post = (string) ini_get('post_max_size');

        return [
            'version' => PHP_VERSION,
            'upload_max_filesize' => $upload,
            'post_max_size' => $post,
            'required_bytes' => $required,
            // post_max_size 0 = tanpa batas.
            'upload_ok' => self::iniBytes($upload) >= $required && (self::iniBytes($post) === 0 || self::iniBytes($post) >= $required),
            'opcache' => function_exists('opcache_get_status') && (bool) ini_get('opcache.enable'),
        ];
    }

    /** "12M" → 12582912 (format shorthand php.ini: K, M, G). */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || ! preg_match('/^(\d+)\s*([kmg]?)$/i', $value, $m)) {
            return 0;
        }

        return (int) $m[1] * match (strtolower($m[2])) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
    }
}
