<?php

use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Jobs\ProcessRun;
use App\Models\ProcessingRun;
use App\Runs\RunContext;
use App\Runs\RunFailure;
use App\Runs\RunRegistry;
use App\Services\Vision\VisionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Log;
use Tests\Support\ScriptedRunHandler;

uses(RefreshDatabase::class);

beforeEach(function () {
    ScriptedRunHandler::reset();
    ProcessRun::$retryDelayMs = 0;
    app(RunRegistry::class)->register(RunType::Detect, ScriptedRunHandler::class);
});

afterEach(function () {
    ProcessRun::$retryDelayMs = 1000;
});

function runJob(ProcessingRun $run): ProcessingRun
{
    (new ProcessRun($run->id))->handle(app(RunRegistry::class), app());

    return $run->fresh();
}

function script(Closure $script): void
{
    ScriptedRunHandler::$script = $script;
}

it('menjalankan handler: running → done, progres 100, hasil, waktu per tahap + total', function () {
    $run = runJob(ProcessingRun::factory()->create(['params' => ['size' => 3]]));

    expect($run->status)->toBe(RunStatus::Done)
        ->and($run->progress)->toBe(100)
        ->and($run->result)->toBe(['echo' => ['size' => 3]])
        ->and($run->started_at)->not->toBeNull()
        ->and($run->finished_at)->not->toBeNull()
        ->and($run->error_code)->toBeNull()
        ->and(array_keys($run->timings))->toEqualCanonicalizing(['prepare_ms', 'work_ms', 'queue_ms', 'total_ms']);
});

it('mencatat progres selama berjalan (naik saja, maks. 99 sebelum selesai)', function () {
    $seen = [];
    script(function (ProcessingRun $run, RunContext $ctx) use (&$seen) {
        foreach ([10, 5, 60, 150] as $p) {
            $ctx->progress($p);
            $seen[] = ProcessingRun::find($run->id)->progress;
        }
        $seen[] = ProcessingRun::find($run->id)->status;

        return [];
    });

    runJob(ProcessingRun::factory()->create());

    expect($seen)->toBe([10, 10, 60, 99, RunStatus::Running]);
});

it('RunFailure → failed dengan kode & pesan aman; params tidak masuk log', function () {
    Log::spy();
    script(fn () => throw new RunFailure('invalid_params', 'poligon_di_luar_gambar'));

    $run = runJob(ProcessingRun::factory()->create(['params' => ['text' => 'TEKS RAHASIA']]));

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error_code)->toBe('invalid_params')
        ->and($run->error_message)->toBe('Pengaturan proses tidak valid.')
        ->and($run->result)->toBeNull()
        ->and($run->timings)->toHaveKey('total_ms');
    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $msg, array $ctx) use ($run) {
        return $msg === 'Run gagal'
            && $ctx === ['run' => $run->id, 'type' => 'detect', 'code' => 'invalid_params', 'reason' => 'poligon_di_luar_gambar']
            && ! str_contains(json_encode($ctx), 'RAHASIA');
    });
});

it('galat tak terduga → server_error tanpa membocorkan pesan exception', function () {
    script(fn () => throw new RuntimeException('C:\\rahasia\\path SQLSTATE'));

    $run = runJob(ProcessingRun::factory()->create());

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error_code)->toBe('server_error')
        ->and($run->error_message)->toBe('Terjadi kesalahan saat memproses. Coba lagi.');
});

it('mencoba ulang sekali galat vision sementara lalu berhasil', function () {
    script(function () {
        if (ScriptedRunHandler::$calls === 1) {
            throw VisionException::busy();
        }

        return ['ok' => true];
    });

    $run = runJob(ProcessingRun::factory()->create());

    expect(ScriptedRunHandler::$calls)->toBe(2)
        ->and($run->status)->toBe(RunStatus::Done)
        ->and($run->result)->toBe(['ok' => true]);
});

it('gagal setelah percobaan habis atau bila galat vision tidak layak diulang', function (VisionException $error, int $calls, string $code) {
    script(fn () => throw $error);

    $run = runJob(ProcessingRun::factory()->create());

    expect(ScriptedRunHandler::$calls)->toBe($calls)
        ->and($run->status)->toBe(RunStatus::Failed)
        ->and($run->error_code)->toBe($code)
        ->and($run->error_message)->toBe(__("runs.errors.{$code}"));
})->with([
    'vision mati' => [fn () => VisionException::unavailable('connection'), 2, 'vision_unavailable'],
    'timeout' => [fn () => VisionException::timeout(), 2, 'vision_timeout'],
    'token salah' => [fn () => VisionException::auth(401), 1, 'vision_auth'],
    'gambar ditolak' => [fn () => VisionException::rejected('corrupt_image'), 1, 'corrupt_image'],
    'jawaban aneh' => [fn () => VisionException::badResponse(), 1, 'vision_bad_response'],
]);

it('berhenti di titik periksa bila dibatalkan; hasil tidak disimpan dan status tetap cancelled', function () {
    script(function (ProcessingRun $run, RunContext $ctx) {
        $ctx->stage('detect', fn () => null);
        // Pengguna menekan "Batalkan" di tengah jalan.
        ProcessingRun::query()->whereKey($run->id)->update(['status' => RunStatus::Cancelled, 'finished_at' => now()]);
        $ctx->stage('mask', fn () => throw new LogicException('tidak boleh dijalankan'));

        return ['tidak' => 'disimpan'];
    });

    $run = runJob(ProcessingRun::factory()->create());

    expect($run->status)->toBe(RunStatus::Cancelled)
        ->and($run->result)->toBeNull()
        ->and($run->error_code)->toBeNull()
        ->and($run->timings)->toHaveKeys(['detect_ms', 'total_ms'])
        ->and($run->timings)->not->toHaveKey('mask_ms');
});

it('hasil yang terlambat tidak menimpa pembatalan', function () {
    script(function (ProcessingRun $run) {
        ProcessingRun::query()->whereKey($run->id)->update(['status' => RunStatus::Cancelled]);

        return ['terlambat' => true];
    });

    $run = runJob(ProcessingRun::factory()->create());

    expect($run->status)->toBe(RunStatus::Cancelled)->and($run->result)->toBeNull();
});

it('failed(): job melewati batas waktu → run_timeout; galat lain → server_error; run berhenti tidak disentuh', function () {
    $timeout = ProcessingRun::factory()->create(['status' => RunStatus::Running]);
    $attempts = ProcessingRun::factory()->create(['status' => RunStatus::Queued]);
    $other = ProcessingRun::factory()->create(['status' => RunStatus::Running]);
    $done = ProcessingRun::factory()->create(['status' => RunStatus::Done]);

    (new ProcessRun($timeout->id))->failed(new TimeoutExceededException('lama'));
    (new ProcessRun($attempts->id))->failed(new MaxAttemptsExceededException('ulang'));
    (new ProcessRun($other->id))->failed(new RuntimeException('x'));
    (new ProcessRun($done->id))->failed(new TimeoutExceededException('lama'));

    expect($timeout->fresh()->error_code)->toBe('run_timeout')
        ->and($timeout->fresh()->status)->toBe(RunStatus::Failed)
        ->and($attempts->fresh()->error_code)->toBe('run_timeout')
        ->and($other->fresh()->error_code)->toBe('server_error')
        ->and($done->fresh()->status)->toBe(RunStatus::Done)
        ->and($done->fresh()->error_code)->toBeNull();
});

it('job memakai satu percobaan antrean dan batas waktu di bawah retry_after', function () {
    $job = new ProcessRun('x');

    expect($job->tries)->toBe(1)
        ->and($job->timeout)->toBeLessThan((int) config('queue.connections.database.retry_after'));
});

it('run milik proyek yang sudah dihapus diabaikan', function () {
    (new ProcessRun('01jzzzzzzzzzzzzzzzzzzzzzzz'))->handle(app(RunRegistry::class), app());

    expect(ScriptedRunHandler::$calls)->toBe(0);
});
