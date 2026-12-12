<?php

use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Models\AppSetting;
use App\Models\ProcessingRun;
use App\Services\Status\SystemStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    acceptTerms();
    config([
        'services.vision.url' => 'http://vision.test',
        'services.vision.token' => 'token-rahasia-status',
        'services.ninerouter.api_key' => 'kunci-rahasia-9router',
    ]);
});

function visionHealth(array $overrides = []): array
{
    return [
        'status' => 'ok',
        'version' => '0.1.0',
        'python' => '3.12.8',
        'provider_configured' => 'cpu',
        'providers_available' => ['CPUExecutionProvider'],
        'providers_active' => ['CPUExecutionProvider'],
        'models' => [
            ['name' => 'ppocr_det', 'file' => 'ppocr/det.onnx', 'optional' => false, 'state' => 'valid'],
            ['name' => 'lama', 'file' => 'lama.onnx', 'optional' => false, 'state' => 'missing'],
        ],
        'models_ready' => false,
        'manifest_error' => null,
        'models_registered' => ['ppocr_det'],
        'models_loaded' => ['ppocr_det'],
        'token_configured' => true,
        ...$overrides,
    ];
}

function fakeVision(?array $health, int $pingStatus = 200): void
{
    Http::fake([
        'vision.test/health' => $health === null
            ? fn () => throw new ConnectionException('cURL error 7: Connection refused')
            : Http::response($health),
        'vision.test/v1/ping' => $pingStatus === 200
            ? Http::response(['ok' => true])
            : Http::response(['error' => ['code' => 'invalid_token']], $pingStatus),
    ]);
}

it('menampilkan kesehatan vision, model, provider ONNX, antrean, dan batas unggah PHP', function () {
    fakeVision(visionHealth());

    $this->get('/status')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Status')
            ->where('report.vision.reachable', true)
            ->where('report.vision.token_ok', true)
            ->where('report.vision.version', '0.1.0')
            ->where('report.vision.models_ready', false)
            ->where('report.vision.models', [
                ['name' => 'ppocr_det', 'optional' => false, 'state' => 'valid', 'loaded' => true],
                ['name' => 'lama', 'optional' => false, 'state' => 'missing', 'loaded' => false],
            ])
            ->where('report.vision.provider', [
                'configured' => 'cpu',
                'available' => ['CPUExecutionProvider'],
                'active' => ['CPUExecutionProvider'],
            ])
            ->has('report.queue.runs')
            ->has('report.php.upload_max_filesize')
            ->has('report.php.post_max_size')
            ->where('report.ninerouter', ['enabled' => false])
            ->where('strings.title', 'Status sistem')
            ->where('strings.run_types.detect', 'Mendeteksi teks'));
});

it('tidak pernah membocorkan token vision, API key, atau path berkas model', function () {
    fakeVision(visionHealth());

    $html = $this->get('/status')->assertOk()->getContent();
    $json = $this->getJson('/api/v1/status')->assertOk()->getContent();

    foreach ([$html, $json] as $body) {
        expect($body)->not->toContain('token-rahasia-status')
            ->and($body)->not->toContain('kunci-rahasia-9router')
            ->and($body)->not->toContain('ppocr/det.onnx');
    }
});

it('melaporkan vision mati', function () {
    fakeVision(null);

    $this->getJson('/api/v1/status')
        ->assertOk()
        ->assertJsonPath('vision', ['reachable' => false, 'error' => 'vision_unavailable']);
});

it('melaporkan token vision yang tidak cocok', function () {
    fakeVision(visionHealth(), 401);

    $this->getJson('/api/v1/status')
        ->assertJsonPath('vision.reachable', true)
        ->assertJsonPath('vision.token_ok', false)
        ->assertJsonPath('vision.error', 'vision_auth');
});

it('menghitung antrean database: job menunggu, worker macet, job gagal, run 24 jam terakhir', function () {
    fakeVision(visionHealth());
    $this->freezeSecond();
    config(['queue.default' => 'database']);
    DB::table('jobs')->insert([
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subMinute()->getTimestamp(), 'created_at' => now()->subMinute()->getTimestamp()],
        ['queue' => 'refine', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()],
        ['queue' => 'default', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => now()->getTimestamp(),
            'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()],
    ]);
    DB::table('failed_jobs')->insert(['uuid' => 'u-1', 'connection' => 'database', 'queue' => 'default',
        'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
    ProcessingRun::factory()->create(['status' => RunStatus::Failed]);
    ProcessingRun::factory()->create(['status' => RunStatus::Failed, 'created_at' => now()->subDays(2)]);
    ProcessingRun::factory()->create(['status' => RunStatus::Running]);
    ProcessingRun::factory()->create([
        'type' => RunType::Detect, 'status' => RunStatus::Done, 'finished_at' => now()->subMinutes(5), 'timings' => ['total_ms' => 640],
    ]);

    $this->getJson('/api/v1/status')
        ->assertOk()
        ->assertJsonPath('queue.connection', 'database')
        ->assertJsonPath('queue.jobs.pending', 2)
        ->assertJsonPath('queue.jobs.reserved', 1)
        ->assertJsonPath('queue.jobs.by_queue', ['default' => 1, 'refine' => 1])
        ->assertJsonPath('queue.jobs.oldest_pending_seconds', 60)
        ->assertJsonPath('queue.jobs.stalled', true)
        ->assertJsonPath('queue.failed_jobs', 1)
        ->assertJsonPath('queue.runs', ['queued' => 0, 'running' => 1, 'failed_24h' => 1, 'done_24h' => 1])
        ->assertJsonPath('queue.last_run.type', 'detect')
        ->assertJsonPath('queue.last_run.total_ms', 640);
});

it('antrean kosong tidak dianggap macet; driver non-database tidak dihitung', function () {
    fakeVision(visionHealth());

    config(['queue.default' => 'database']);
    $this->getJson('/api/v1/status')->assertJsonPath('queue.jobs.stalled', false)->assertJsonPath('queue.jobs.oldest_pending_seconds', null);

    config(['queue.default' => 'sync']);
    $this->getJson('/api/v1/status')->assertJsonPath('queue.jobs', null);
});

it('membaca ukuran php.ini dan menilai batas unggah', function (string $value, int $bytes) {
    expect(SystemStatus::iniBytes($value))->toBe($bytes);
})->with([
    ['12M', 12 * 1024 * 1024],
    ['2m', 2 * 1024 * 1024],
    ['1G', 1024 ** 3],
    ['512K', 512 * 1024],
    ['1048576', 1048576],
    ['', 0],
    ['abc', 0],
]);

it('mewajibkan persetujuan ketentuan untuk halaman status', function () {
    app(AppSetting::class)->newQuery()->delete();

    $this->get('/status')->assertRedirect('/ketentuan');
});
