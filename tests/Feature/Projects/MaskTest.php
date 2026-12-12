<?php

use App\Enums\AssetKind;
use App\Enums\RegionGranularity;
use App\Enums\RegionSource;
use App\Enums\RunStatus;
use App\Jobs\ProcessRun;
use App\Models\Asset;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Models\TextRegion;
use App\Services\Storage\ProjectStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

const VISION_MASK = 'http://vision.test/v1/mask/text';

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

function maskProject(): Project
{
    $project = Project::factory()->create(['width' => 200, 'height' => 100]);
    $asset = app(ProjectStorage::class)->store($project, AssetKind::Original, tinyPng(200, 100), 'png');
    $project->update(['original_asset_id' => $asset->id]);

    return $project->refresh();
}

function maskLine(Project $project, array $polygon, int $order, ?int $parent = null, RegionSource $source = RegionSource::Ocr): TextRegion
{
    return TextRegion::factory()->for($project)->create([
        'source' => $source,
        'granularity' => RegionGranularity::Line,
        'parent_id' => $parent,
        'polygon' => $polygon,
        'sort_order' => $order,
    ]);
}

/**
 * Jawaban palsu vision: PNG seukuran gambar + ringkasan di X-Result untuk setiap area yang diminta.
 *
 * @param  array<int, bool>  $lowConfidence  id area → low_confidence
 */
function fakeMaskVision(array $lowConfidence = [], int $width = 200, int $height = 100): void
{
    Http::fake([VISION_MASK => function (Request $request) use ($lowConfidence, $width, $height) {
        $params = json_decode((string) collect($request->data())->firstWhere('name', 'params')['contents'], true);
        $regions = array_map(fn ($r) => [
            'id' => $r['id'],
            'bbox' => [10, 10, 60, 30],
            'low_confidence' => $lowConfidence[$r['id']] ?? false,
            'reason' => ($lowConfidence[$r['id']] ?? false) ? 'no_contrast' : null,
            'parts' => ($lowConfidence[$r['id']] ?? false) ? [] : ['fill', 'outline'],
            'background' => '#336699',
            'pixels' => 120,
        ], $params['regions']);

        return Http::response(tinyPng($width, $height), 200, [
            'Content-Type' => 'image/png',
            'X-Result' => json_encode([
                'width' => $width, 'height' => $height, 'dilate' => $params['dilate'], 'regions' => $regions,
                'timings' => ['decode_ms' => 2, 'mask_ms' => 40, 'encode_ms' => 3],
            ]),
        ]);
    }]);
}

/** @return array<string, mixed> */
function sentMaskParams(): array
{
    $sent = Http::recorded(fn (Request $r) => $r->url() === VISION_MASK)->last()[0];

    return json_decode((string) collect($sent->data())->firstWhere('name', 'params')['contents'], true);
}

function startMask(Project $project, array $params): ProcessingRun
{
    $response = test()->postJson("/api/v1/projects/{$project->id}/runs", ['type' => 'mask', 'params' => $params])
        ->assertStatus(202);

    return ProcessingRun::query()->findOrFail($response->json('run.id'))->refresh();
}

it('membuat masker pratinjau: asset mask seukuran gambar, ringkasan per area, waktu per tahap', function () {
    fakeMaskVision();
    $project = maskProject();
    $a = maskLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);
    $b = maskLine($project, [[10, 60], [150, 60], [150, 90], [10, 90]], 1, source: RegionSource::Manual);

    $run = startMask($project, ['region_ids' => [$a->id]]);

    expect($run->status)->toBe(RunStatus::Done)
        ->and(array_keys($run->timings))->toContain('read_ms', 'vision_ms', 'save_ms', 'mask_ms', 'total_ms');
    $asset = Asset::query()->findOrFail($run->result['asset_id']);
    expect($asset->kind)->toBe(AssetKind::Mask)
        ->and($asset->project_id)->toBe($project->id)
        ->and([$asset->width, $asset->height])->toBe([200, 100])
        ->and($asset->meta['purpose'])->toBe('preview')
        ->and($asset->meta['dilate'])->toBe(3)
        ->and($run->result)->toMatchArray([
            'url' => "/api/v1/assets/{$asset->id}",
            'width' => 200,
            'height' => 100,
            'dilate' => 3,
            'regions' => [['id' => $a->id, 'low_confidence' => false, 'parts' => ['fill', 'outline'], 'background' => '#336699']],
        ]);

    // Ke vision: area terpilih + semua baris lain sebagai `avoid`, pelebaran dari pengaturan (bawaan 3 px).
    $params = sentMaskParams();
    expect($params['regions'])->toBe([['id' => $a->id, 'polygon' => [[10, 10], [150, 10], [150, 30], [10, 30]]]])
        ->and($params['avoid'])->toBe([$a->polygon, $b->polygon])
        ->and($params['dilate'])->toBe(3);
    Http::assertSent(fn (Request $r) => $r->url() === VISION_MASK && $r->hasHeader('X-Vision-Token', 'token-uji'));

    $this->get($run->result['url'])->assertOk()->assertHeader('Content-Type', 'image/png');
});

it('memecah blok ke baris anggotanya dan menggabungkan ringkasannya', function () {
    $project = maskProject();
    $block = TextRegion::factory()->for($project)->create([
        'granularity' => RegionGranularity::Block,
        'polygon' => [[10, 10], [150, 10], [150, 90], [10, 90]],
        'sort_order' => 0,
    ]);
    $one = maskLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 1, $block->id);
    $two = maskLine($project, [[10, 60], [150, 60], [150, 90], [10, 90]], 2, $block->id);
    $solo = maskLine($project, [[160, 10], [190, 10], [190, 30], [160, 30]], 3);
    fakeMaskVision([$two->id => true]);

    $run = startMask($project, ['region_ids' => [$solo->id, $block->id], 'dilate' => 0]);

    expect($run->status)->toBe(RunStatus::Done)
        ->and(array_column(sentMaskParams()['regions'], 'id'))->toBe([$solo->id, $one->id, $two->id])
        ->and(sentMaskParams()['dilate'])->toBe(0)
        // toEqual: kolom JSON MySQL mengurutkan ulang kunci objek; urutan area (list) tetap diperiksa.
        ->and($run->result['regions'])->toEqual([
            ['id' => $solo->id, 'low_confidence' => false, 'parts' => ['fill', 'outline'], 'background' => '#336699'],
            ['id' => $block->id, 'low_confidence' => true, 'parts' => ['fill', 'outline'], 'background' => '#336699'],
        ])
        ->and(Asset::query()->findOrFail($run->result['asset_id'])->meta['leaves'])->toHaveCount(3);
});

it('memakai pelebaran dari pengaturan bila params tidak menyebutnya', function () {
    fakeMaskVision();
    $project = maskProject();
    $a = maskLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);

    $this->patchJson('/api/v1/settings', ['mask_dilate' => 7])->assertOk()->assertJsonPath('settings.mask_dilate', 7);
    startMask($project, ['region_ids' => [$a->id]]);
    expect(sentMaskParams()['dilate'])->toBe(7);

    startMask($project, ['region_ids' => [$a->id], 'dilate' => 1]);
    expect(sentMaskParams()['dilate'])->toBe(1);
});

it('memvalidasi pengaturan pelebaran masker', function (mixed $value) {
    $this->patchJson('/api/v1/settings', ['mask_dilate' => $value])->assertUnprocessable();
})->with([-1, 33, 'lebar', 2.5]);

it('menolak params run masker yang tidak valid', function (array $params) {
    Http::fake();
    $project = maskProject();

    $this->postJson("/api/v1/projects/{$project->id}/runs", ['type' => 'mask', 'params' => $params])
        ->assertUnprocessable();
    expect(ProcessingRun::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'tanpa area' => [[]],
    'daftar kosong' => [['region_ids' => []]],
    'bukan angka' => [['region_ids' => ['a']]],
    'ganda' => [['region_ids' => [1, 1]]],
    'terlalu banyak' => [['region_ids' => range(1, 51)]],
    'pelebaran terlalu besar' => [['region_ids' => [1], 'dilate' => 33]],
]);

it('gagal dengan pesan jelas bila area sudah berubah atau milik proyek lain', function () {
    Http::fake();
    $project = maskProject();
    $other = maskLine(maskProject(), [[10, 10], [150, 10], [150, 30], [10, 30]], 0);

    $run = startMask($project, ['region_ids' => [$other->id]]);

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error_code)->toBe('regions_changed');
    $this->getJson("/api/v1/runs/{$run->id}")->assertJsonPath('run.error.message', __('runs.errors.regions_changed'));
    Http::assertNothingSent();
});

it('menolak jawaban vision yang ukurannya tidak sama dengan gambar', function () {
    fakeMaskVision(width: 50, height: 50);
    $project = maskProject();
    $a = maskLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);

    $run = startMask($project, ['region_ids' => [$a->id]]);

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error_code)->toBe('vision_bad_response')
        ->and(Asset::query()->where('kind', AssetKind::Mask)->count())->toBe(0);
});

it('menolak jawaban vision tanpa ringkasan untuk area yang diminta', function () {
    Http::fake([VISION_MASK => Http::response(tinyPng(200, 100), 200, [
        'Content-Type' => 'image/png',
        'X-Result' => json_encode(['width' => 200, 'height' => 100, 'regions' => []]),
    ])]);
    $project = maskProject();
    $a = maskLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);

    expect(startMask($project, ['region_ids' => [$a->id]])->error_code)->toBe('vision_bad_response');
});

it('hanya menyimpan beberapa pratinjau masker terbaru', function () {
    fakeMaskVision();
    $project = maskProject();
    $a = maskLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);

    $ids = [];
    foreach (range(1, 5) as $i) {
        $ids[] = startMask($project, ['region_ids' => [$a->id]])->result['asset_id'];
    }

    $kept = Asset::query()->where('kind', AssetKind::Mask)->orderBy('id')->pluck('id')->all();
    expect($kept)->toBe(array_slice($ids, -3))
        ->and(Storage::disk('local')->files("projects/{$project->id}"))->toHaveCount(4); // asli + 3 masker
});

it('editor menerima pengaturan pelebaran masker', function () {
    $project = maskProject();

    $this->get("/proyek/{$project->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('maskDilate', 3)
        ->has('editorStrings.mask'));
});
