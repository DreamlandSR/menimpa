<?php

use App\Enums\AssetKind;
use App\Enums\RegionGranularity;
use App\Enums\RegionSource;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Jobs\ProcessRun;
use App\Models\AppSetting;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Models\TextRegion;
use App\Services\Storage\ProjectStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

const VISION_DETECT = 'http://vision.test/v1/detect';

beforeEach(function () {
    Http::preventStrayRequests();
    acceptTerms();
    Storage::fake('local');
    ProcessRun::$retryDelayMs = 0;
    config([
        'services.vision.url' => 'http://vision.test',
        'services.vision.token' => 'token-uji',
    ]);
});

afterEach(function () {
    ProcessRun::$retryDelayMs = 1000;
});

function projectWithOriginal(int $width = 200, int $height = 100): Project
{
    $project = Project::factory()->create(['width' => $width, 'height' => $height]);
    $asset = app(ProjectStorage::class)->store($project, AssetKind::Original, tinyPng($width, $height), 'png');
    $project->update(['original_asset_id' => $asset->id]);

    return $project->refresh();
}

/** @return array<string, mixed> */
function detectResponse(): array
{
    return [
        'width' => 200,
        'height' => 100,
        'lines' => [
            [
                'polygon' => [[10, 10], [150, 10], [150, 30], [10, 30]],
                'text' => 'HALO DUNIA',
                'score' => 0.98,
                'words' => [
                    ['polygon' => [[10, 10], [60, 10], [60, 30], [10, 30]], 'text' => 'HALO', 'score' => 0.99],
                    ['polygon' => [[70, 10], [150, 10], [150, 30], [70, 30]], 'text' => 'DUNIA', 'score' => 0.97],
                ],
            ],
            [
                // titik di luar gambar dijepit ke batas
                'polygon' => [[-5, 60], [250, 60], [250, 90], [-5, 90]],
                'text' => 'BARIS DUA',
                'score' => 0.9,
                'words' => [],
            ],
        ],
        'timings' => ['decode_ms' => 3, 'det_ms' => 120, 'rec_ms' => 80],
    ];
}

function startDetect(Project $project): ProcessingRun
{
    $response = test()->postJson("/api/v1/projects/{$project->id}/detect")->assertStatus(202);

    return ProcessingRun::query()->findOrFail($response->json('run.id'));
}

it('menyimpan baris & kata hasil OCR dan mencatat waktu per tahap', function () {
    Http::fake([VISION_DETECT => Http::response(detectResponse())]);
    $project = projectWithOriginal();

    $run = startDetect($project)->refresh();

    expect($run->status)->toBe(RunStatus::Done)
        ->and($run->result)->toBe(['lines' => 2, 'words' => 2])
        ->and(array_keys($run->timings))->toContain('read_ms', 'vision_ms', 'save_ms', 'ocr_det_ms', 'ocr_rec_ms', 'total_ms')
        ->and($run->timings['ocr_det_ms'])->toBe(120);

    $lines = TextRegion::query()->where('granularity', RegionGranularity::Line)->orderBy('sort_order')->get();
    expect($lines)->toHaveCount(2)
        ->and($lines[0]->source)->toBe(RegionSource::Ocr)
        ->and($lines[0]->ocr_text)->toBe('HALO DUNIA')
        ->and($lines[1]->polygon)->toBe([[0, 60], [200, 60], [200, 90], [0, 90]]);

    $words = TextRegion::query()->where('granularity', RegionGranularity::Word)->orderBy('sort_order')->get();
    expect($words->pluck('ocr_text')->all())->toBe(['HALO', 'DUNIA'])
        ->and($words->pluck('parent_id')->unique()->all())->toBe([$lines[0]->id]);

    Http::assertSent(fn (Request $r) => $r->url() === VISION_DETECT && $r->hasHeader('X-Vision-Token', 'token-uji'));
});

it('deteksi ulang mengganti hasil OCR lama tetapi mempertahankan area manual', function () {
    Http::fake([VISION_DETECT => Http::response(detectResponse())]);
    $project = projectWithOriginal();
    $manual = TextRegion::factory()->for($project)->create(['source' => RegionSource::Manual, 'granularity' => RegionGranularity::Line]);

    startDetect($project);
    startDetect($project);

    expect(TextRegion::query()->where('source', RegionSource::Ocr)->count())->toBe(4)
        ->and(TextRegion::query()->whereKey($manual->id)->exists())->toBeTrue();
});

it('tanpa teks: run selesai dengan 0 baris', function () {
    Http::fake([VISION_DETECT => Http::response(['width' => 200, 'height' => 100, 'lines' => [], 'timings' => []])]);
    $project = projectWithOriginal();

    expect(startDetect($project)->refresh()->result)->toBe(['lines' => 0, 'words' => 0]);
    $this->getJson("/api/v1/projects/{$project->id}/regions")->assertOk()->assertJsonPath('regions', []);
});

it('jawaban vision yang tidak sesuai kontrak → vision_bad_response, tidak ada yang disimpan', function () {
    Http::fake([VISION_DETECT => Http::response(['lines' => [['polygon' => [[1, 2]], 'text' => 'x']]])]);
    $project = projectWithOriginal();

    $run = startDetect($project)->refresh();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error_code)->toBe('vision_bad_response')
        ->and(TextRegion::query()->count())->toBe(0);
});

it('model OCR belum diunduh → pesan yang menjelaskan cara memperbaiki', function () {
    Http::fake([VISION_DETECT => Http::response(['error' => ['code' => 'model_missing', 'message' => 'x']], 422)]);
    $project = projectWithOriginal();

    $run = startDetect($project)->refresh();

    expect($run->error_code)->toBe('model_missing')
        ->and($run->error_message)->toContain('download-models.ps1');
});

it('teks OCR tidak masuk log, juga saat vision gagal sementara', function () {
    $messages = [];
    Log::listen(function ($event) use (&$messages) {
        $messages[] = $event->message.' '.json_encode($event->context);
    });
    Http::fakeSequence(VISION_DETECT)
        ->push(['error' => ['code' => 'busy']], 503)
        ->push(detectResponse());
    $project = projectWithOriginal();

    expect(startDetect($project)->refresh()->status)->toBe(RunStatus::Done)
        ->and($messages)->not->toBeEmpty() // percobaan ulang dicatat …
        ->and(implode("\n", $messages))->not->toContain('HALO')->not->toContain('DUNIA'); // … tanpa teks OCR
});

it('GET regions mengembalikan area berurutan + run deteksi terakhir', function () {
    Http::fake([VISION_DETECT => Http::response(detectResponse())]);
    $project = projectWithOriginal();
    $run = startDetect($project);

    $this->getJson("/api/v1/projects/{$project->id}/regions")
        ->assertOk()
        ->assertJsonCount(4, 'regions')
        ->assertJsonPath('regions.0.granularity', 'line')
        ->assertJsonPath('regions.0.text', 'HALO DUNIA')
        ->assertJsonPath('regions.0.score', 0.98)
        ->assertJsonPath('regions.1.granularity', 'word')
        ->assertJsonPath('regions.1.parent_id', fn ($id) => $id === TextRegion::query()->where('ocr_text', 'HALO DUNIA')->value('id'))
        ->assertJsonPath('detect_run.id', $run->id)
        ->assertJsonPath('detect_run.status', 'done');
});

it('POST detect saat deteksi masih berjalan mengembalikan run yang sama', function () {
    Queue::fake();
    $project = projectWithOriginal();

    $first = $this->postJson("/api/v1/projects/{$project->id}/detect")->assertStatus(202)->json('run.id');
    $this->postJson("/api/v1/projects/{$project->id}/detect")->assertOk()->assertJsonPath('run.id', $first);

    expect(ProcessingRun::query()->count())->toBe(1);
    Queue::assertPushed(ProcessRun::class, 1);
});

it('regions & detect mengikuti ProjectPolicy dan retensi', function () {
    $expired = Project::factory()->expired()->create();

    $this->getJson("/api/v1/projects/{$expired->id}/regions")->assertNotFound();
    $this->postJson("/api/v1/projects/{$expired->id}/detect")->assertNotFound();
    $this->getJson('/api/v1/projects/01ARZ3NDEKTSV4RRFFQ69G5FAV/regions')->assertNotFound();
});

it('unggah memulai deteksi otomatis, kecuali dimatikan di pengaturan', function (bool $auto) {
    Queue::fake();
    Http::fake(['http://vision.test/v1/image/normalize' => Http::response(tinyPng(40, 30), 200, [
        'Content-Type' => 'image/png',
        'X-Result' => json_encode(['width' => 40, 'height' => 30, 'source_format' => 'PNG', 'has_alpha' => false]),
    ])]);
    $this->patchJson('/api/v1/settings', ['auto_detect' => $auto])->assertOk()->assertJsonPath('settings.auto_detect', $auto);

    $response = $this->postJson('/api/v1/projects', ['image' => UploadedFile::fake()->createWithContent('m.png', tinyPng(40, 30))])
        ->assertCreated();

    $run = ProcessingRun::query()->first();
    if ($auto) {
        expect($run?->type)->toBe(RunType::Detect)->and($response->json('detect_run_id'))->toBe($run?->id);
        Queue::assertPushed(ProcessRun::class, 1);
    } else {
        expect($run)->toBeNull()->and($response->json('detect_run_id'))->toBeNull();
        Queue::assertNothingPushed();
    }
})->with([true, false]);

it('pengaturan deteksi otomatis: default aktif, tervalidasi, tampil di halaman', function () {
    expect(AppSetting::get('detect.auto'))->toBeNull();
    $this->get('/pengaturan')->assertInertia(fn ($page) => $page->where('preferences.auto_detect', true));

    $this->patchJson('/api/v1/settings', ['auto_detect' => 'mungkin'])->assertUnprocessable();
    $this->patchJson('/api/v1/settings', ['auto_detect' => false])->assertOk();

    $this->get('/pengaturan')->assertInertia(fn ($page) => $page->where('preferences.auto_detect', false));
});

it('editor menerima area, run deteksi terakhir, dan pengaturan otomatis', function () {
    Http::fake([VISION_DETECT => Http::response(detectResponse())]);
    $project = projectWithOriginal();
    startDetect($project);

    $this->get("/proyek/{$project->id}")->assertInertia(fn ($page) => $page
        ->component('Editor')
        ->has('detection.regions', 4)
        ->where('detection.detect_run.status', 'done')
        ->where('autoDetect', true));
});

it('deteksi ulang membubarkan blok berisi baris OCR tanpa menghapus area manual di dalamnya', function () {
    Http::fake([VISION_DETECT => Http::response(detectResponse())]);
    $project = projectWithOriginal();
    startDetect($project);
    $ocrLine = TextRegion::query()->where('granularity', RegionGranularity::Line)->firstOrFail();
    $manual = TextRegion::factory()->for($project)->create(['source' => RegionSource::Manual, 'granularity' => RegionGranularity::Line, 'polygon' => [[0, 50], [50, 50], [50, 70], [0, 70]]]);
    $block = $this->postJson("/api/v1/projects/{$project->id}/regions/merge", ['region_ids' => [$ocrLine->id, $manual->id]])
        ->assertCreated()->json('region_id');

    startDetect($project);

    expect(TextRegion::query()->whereKey($block)->exists())->toBeFalse()
        ->and($manual->fresh()?->parent_id)->toBeNull()
        ->and(TextRegion::query()->where('source', RegionSource::Ocr)->count())->toBe(4);
});
