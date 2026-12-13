<?php

use App\Domain\Document\DefaultDocument;
use App\Enums\AssetKind;
use App\Enums\RegionGranularity;
use App\Enums\RegionSource;
use App\Enums\RunStatus;
use App\Enums\RunType;
use App\Jobs\ProcessRun;
use App\Models\Asset;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Models\TextRegion;
use App\Runs\RunRegistry;
use App\Services\Projects\RevisionHistory;
use App\Services\Storage\ProjectStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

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

function brushProject(): Project
{
    $project = Project::factory()->create(['width' => 200, 'height' => 100]);
    $asset = app(ProjectStorage::class)->store($project, AssetKind::Original, tinyPng(200, 100), 'png');
    $project->update(['original_asset_id' => $asset->id]);
    app(RevisionHistory::class)->commit($project->refresh(), 0, 'create', DefaultDocument::forImageHeight(100));

    return $project->refresh();
}

function brushMask(Project $project, string $purpose = 'brush'): Asset
{
    return app(ProjectStorage::class)->store($project, AssetKind::Mask, tinyPng(200, 100), 'png', ['purpose' => $purpose], 200, 100);
}

function brushPatch(Project $project): Asset
{
    return app(ProjectStorage::class)->store($project, AssetKind::Patch, tinyPng(20, 10), 'png', ['method' => 'cv_ns'], 20, 10);
}

/** Ubah dokumen aktif langsung (seperti revisi dari editor). */
function brushCommit(Project $project, Closure $mutate, string $action = 'mask.add'): void
{
    $history = app(RevisionHistory::class);
    $state = $history->state($project->refresh());
    $history->commit($project, $state->seq, $action, $mutate($state->document));
}

/** @return array<string, mixed> */
function brushDocument(Project $project): array
{
    return app(RevisionHistory::class)->state($project->refresh())->document;
}

/** @return array<string, mixed> */
function brushParams(Request $request): array
{
    return json_decode((string) collect($request->data())->firstWhere('name', 'params')['contents'], true);
}

function brushParts(Request $request, string $name): int
{
    return collect($request->data())->where('name', $name)->count();
}

/**
 * Vision palsu untuk hapus ulang: /v1/inpaint → 1 patch + (bila ada `previous`) 1 masker pulihkan;
 * /v1/mask/union → masker seukuran gambar.
 *
 * @param  list<array{params: array<string, mixed>, previous: int}>  $calls
 */
function fakeBrushVision(array &$calls = [], array &$unions = [], ?Closure &$override = null): void
{
    Http::fake([
        'http://vision.test/v1/inpaint' => function (Request $request) use (&$calls, &$override) {
            $params = brushParams($request);
            $previous = brushParts($request, 'previous');
            $calls[] = ['params' => $params, 'previous' => $previous];
            $custom = $override !== null ? $override($params, $previous) : null;
            if ($custom !== null) {
                return $custom;
            }
            $body = [
                'width' => 200, 'height' => 100, 'method' => $params['method'], 'strategy' => null,
                'patches' => [['x' => 10, 'y' => 10, 'width' => 20, 'height' => 10, 'pixels' => 80, 'png' => base64_encode(tinyPng(20, 10))]],
                'timings' => ['decode_ms' => 1, 'inpaint_ms' => 200, 'encode_ms' => 1, 'lama_runs' => 0],
            ];
            if ($previous > 0) {
                $body['restores'] = [['x' => 40, 'y' => 5, 'width' => 8, 'height' => 6, 'pixels' => 30, 'png' => base64_encode(tinyPng(8, 6))]];
                $body['changed'] = ['added' => 50, 'removed' => 30];
            }

            return Http::response($body);
        },
        'http://vision.test/v1/mask/union' => function (Request $request) use (&$unions) {
            $unions[] = brushParts($request, 'masks');

            return Http::response(tinyPng(200, 100), 200, ['Content-Type' => 'image/png', 'X-Result' => json_encode(['width' => 200, 'height' => 100, 'pixels' => 10])]);
        },
        'http://vision.test/v1/mask/text' => fn (Request $request) => Http::response(tinyPng(200, 100), 200, [
            'Content-Type' => 'image/png',
            'X-Result' => json_encode([
                'width' => 200, 'height' => 100, 'dilate' => 3,
                'regions' => array_map(fn ($r) => [
                    'id' => $r['id'], 'bbox' => [10, 10, 60, 30], 'low_confidence' => false,
                    'reason' => null, 'parts' => ['fill'], 'background' => '#336699', 'pixels' => 50,
                ], brushParams($request)['regions']),
                'timings' => ['mask_ms' => 10],
            ]),
        ]),
    ]);
}

function brushRun(Project $project, string $type, array $params = []): ProcessingRun
{
    $response = test()->postJson("/api/v1/projects/{$project->id}/runs", ['type' => $type, 'params' => $params])
        ->assertStatus(202);

    return ProcessingRun::query()->findOrFail($response->json('run.id'))->refresh();
}

function brushJob(string $runId): ProcessingRun
{
    (new ProcessRun($runId))->handle(app(RunRegistry::class), app());

    return ProcessingRun::query()->findOrFail($runId);
}

/** Proyek yang sudah dihapus (patch cepat dengan masker) lalu disapu kuas: mask.appliedAssetId = null. */
function brushErasedAndPainted(Project $project): array
{
    $old = brushMask($project, 'erase');
    $patch = brushPatch($project);
    $painted = brushMask($project);
    brushCommit($project, function (array $d) use ($old, $patch, $painted) {
        $d['patches'][] = ['assetId' => $patch->id, 'x' => 10, 'y' => 10, 'source' => 'cv', 'maskAssetId' => $old->id];
        $d['mask'] = ['assetId' => $painted->id, 'appliedAssetId' => null];

        return $d;
    });

    return [$old, $patch, $painted];
}

// ------------------------------------------------------------------ POST /masks

it('menyimpan masker kuas seukuran gambar sebagai asset mask', function () {
    $project = brushProject();
    $file = UploadedFile::fake()->createWithContent('mask.png', tinyPng(200, 100));

    $response = $this->post("/api/v1/projects/{$project->id}/masks", ['image' => $file, 'purpose' => 'erase'], ['Accept' => 'application/json'])
        ->assertCreated();

    $asset = Asset::query()->findOrFail($response->json('asset.id'));
    expect($asset->kind)->toBe(AssetKind::Mask)
        ->and($asset->project_id)->toBe($project->id)
        ->and($asset->meta)->toBe(['purpose' => 'brush'])
        ->and([$asset->width, $asset->height])->toBe([200, 100])
        ->and($response->json('asset'))->toMatchArray(['width' => 200, 'height' => 100])
        ->and($response->json('asset.url'))->toEndWith("/api/v1/assets/{$asset->id}");
});

it('menyimpan potongan sapuan Pulihkan beserta posisinya', function () {
    $project = brushProject();
    $file = UploadedFile::fake()->createWithContent('restore.png', tinyPng(30, 20));

    $response = $this->post("/api/v1/projects/{$project->id}/masks", ['image' => $file, 'purpose' => 'restore', 'x' => 170, 'y' => 80], ['Accept' => 'application/json'])
        ->assertCreated();

    // toEqual: kolom JSON MySQL mengurutkan ulang kunci objek (lihat MaskTest).
    expect(Asset::query()->findOrFail($response->json('asset.id'))->meta)->toEqual(['purpose' => 'restore', 'x' => 170, 'y' => 80]);
});

it('menolak masker kuas yang tidak valid', function (Closure $payload, string $field) {
    $project = brushProject();

    $this->post("/api/v1/projects/{$project->id}/masks", $payload(), ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonValidationErrors([$field], 'error.fields');
    expect(Asset::query()->where('kind', AssetKind::Mask)->count())->toBe(0);
})->with([
    'ukuran beda dari gambar' => [fn () => ['image' => UploadedFile::fake()->createWithContent('m.png', tinyPng(199, 100)), 'purpose' => 'erase'], 'image'],
    'bukan PNG' => [fn () => ['image' => UploadedFile::fake()->createWithContent('m.png', 'GIF89a....'), 'purpose' => 'erase'], 'image'],
    'pulihkan keluar gambar' => [fn () => ['image' => UploadedFile::fake()->createWithContent('m.png', tinyPng(30, 20)), 'purpose' => 'restore', 'x' => 171, 'y' => 0], 'image'],
    'pulihkan tanpa posisi' => [fn () => ['image' => UploadedFile::fake()->createWithContent('m.png', tinyPng(30, 20)), 'purpose' => 'restore'], 'x'],
    'posisi untuk masker utuh' => [fn () => ['image' => UploadedFile::fake()->createWithContent('m.png', tinyPng(200, 100)), 'purpose' => 'erase', 'x' => 0, 'y' => 0], 'x'],
    'tujuan tak dikenal' => [fn () => ['image' => UploadedFile::fake()->createWithContent('m.png', tinyPng(200, 100)), 'purpose' => 'sam'], 'purpose'],
    'tanpa berkas' => [fn () => ['purpose' => 'erase'], 'image'],
]);

it('menerima revisi kuas (masker & pulihkan) dan urungkan mengembalikan masker sebelumnya', function () {
    $project = brushProject();
    $first = brushMask($project);
    $second = brushMask($project);
    $restore = app(ProjectStorage::class)->store($project, AssetKind::Mask, tinyPng(8, 6), 'png', ['purpose' => 'restore'], 8, 6);
    $history = app(RevisionHistory::class);

    foreach ([[$first, 'mask.add'], [$second, 'mask.subtract']] as [$mask, $action]) {
        $state = $history->state($project->refresh());
        $document = $state->document;
        $document['mask'] = ['assetId' => $mask->id, 'appliedAssetId' => null];
        $this->postJson("/api/v1/projects/{$project->id}/revisions", ['base_seq' => $state->seq, 'action' => $action, 'document' => $document])
            ->assertCreated();
    }
    $state = $history->state($project->refresh());
    $document = $state->document;
    $document['patches'][] = ['assetId' => $restore->id, 'x' => 4, 'y' => 5, 'source' => 'restore', 'maskAssetId' => null];
    $this->postJson("/api/v1/projects/{$project->id}/revisions", ['base_seq' => $state->seq, 'action' => 'mask.restore', 'document' => $document])
        ->assertCreated()
        ->assertJsonPath('history.action', 'mask.restore');

    $this->postJson("/api/v1/projects/{$project->id}/history/undo")->assertOk();
    expect(brushDocument($project)['patches'])->toBe([])
        ->and(brushDocument($project)['mask']['assetId'])->toBe($second->id);
    $this->postJson("/api/v1/projects/{$project->id}/history/undo")->assertOk();
    expect(brushDocument($project)['mask']['assetId'])->toBe($first->id);
});

// ------------------------------------------------------------------ run erase_mask (Hapus ulang)

it('hapus ulang: hanya selisih masker yang diproses, pulihkan dulu lalu patch baru, lalu LaMa', function () {
    $calls = [];
    fakeBrushVision($calls);
    $project = brushProject();
    [$old, $patch, $painted] = brushErasedAndPainted($project);

    $run = brushRun($project, 'erase_mask', ['method' => 'auto']);

    expect($run->status)->toBe(RunStatus::Done)
        ->and($run->type)->toBe(RunType::EraseMask)
        ->and($run->result)->toMatchArray(['patches' => 1, 'restores' => 1, 'changed' => ['added' => 50, 'removed' => 30]])
        // masker sebelumnya = gabungan masker patch (belum pernah dihapus ulang)
        ->and($calls[0]['params'])->toMatchArray(['method' => 'cv_ns', 'feather' => 2])
        ->and($calls[0]['previous'])->toBe(1)
        ->and(array_keys($run->timings))->toContain('read_ms', 'vision_ms', 'inpaint_ms', 'save_ms', 'commit_ms');

    $refine = ProcessingRun::query()->findOrFail($run->result['refine_run_ids'][0]);
    expect($refine->type)->toBe(RunType::Refine)
        ->and($refine->params['previous_asset_ids'])->toBe([$old->id])
        ->and($refine->params['mask_asset_id'])->toBe($painted->id)
        ->and($refine->status)->toBe(RunStatus::Done)
        // LaMa mendapat masker sebelumnya yang sama → kelompok yang sama
        ->and($calls[1]['params']['method'])->toBe('lama')
        ->and($calls[1]['previous'])->toBe(1);

    $history = app(RevisionHistory::class)->state($project->refresh());
    $patches = $history->document['patches'];
    expect($history->action)->toBe('refine')
        ->and(array_column($patches, 'source'))->toBe(['cv', 'restore', 'lama'])
        ->and($patches[0]['assetId'])->toBe($patch->id)
        ->and($patches[2]['maskAssetId'])->toBe($painted->id)
        ->and($history->document['mask'])->toEqual(['assetId' => $painted->id, 'appliedAssetId' => $painted->id]);
    $restore = Asset::query()->findOrFail($patches[1]['assetId']);
    expect($restore->kind)->toBe(AssetKind::Mask)
        ->and($restore->meta)->toMatchArray(['purpose' => 'restore', 'x' => 40, 'y' => 5])
        ->and([$patches[1]['x'], $patches[1]['y']])->toBe([40, 5]);

    // Undo dua kali: kembali ke masker yang belum diterapkan; tombol Hapus ulang aktif lagi.
    $this->postJson("/api/v1/projects/{$project->id}/history/undo")->assertOk();
    $this->postJson("/api/v1/projects/{$project->id}/history/undo")->assertOk();
    expect(brushDocument($project)['mask'])->toEqual(['assetId' => $painted->id, 'appliedAssetId' => null])
        ->and(array_column(brushDocument($project)['patches'], 'source'))->toBe(['cv']);
});

it('hapus ulang berikutnya membandingkan dengan masker yang terakhir diterapkan', function () {
    $calls = [];
    fakeBrushVision($calls);
    $project = brushProject();
    brushErasedAndPainted($project);
    Queue::fake();
    brushJob(brushRun($project, 'erase_mask', ['method' => 'cv'])->id);
    $applied = brushDocument($project)['mask']['appliedAssetId'];
    $again = brushMask($project);
    brushCommit($project, function (array $d) use ($again) {
        $d['mask']['assetId'] = $again->id;

        return $d;
    }, 'mask.subtract');

    $run = brushJob(brushRun($project, 'erase_mask', ['method' => 'flat', 'color' => '#00FF00'])->id);

    expect($run->status)->toBe(RunStatus::Done)
        ->and($calls[1]['params'])->toMatchArray(['method' => 'flat', 'color' => '#00ff00'])
        ->and($calls[1]['previous'])->toBe(1)
        ->and($run->result['refine_run_ids'])->toBe([]) // Warna rata & Cepat saja tidak memicu LaMa
        ->and(brushDocument($project)['mask'])->toEqual(['assetId' => $again->id, 'appliedAssetId' => $again->id])
        ->and($applied)->not->toBe($again->id);
    Queue::assertNotPushed(ProcessRun::class, fn (ProcessRun $job) => ProcessingRun::query()->find($job->runId)?->type === RunType::Refine);
});

it('hapus ulang tanpa perubahan masker gagal dengan pesan jelas', function (string $state) {
    $calls = [];
    $override = fn () => Http::response([
        'width' => 200, 'height' => 100, 'method' => 'cv_ns', 'strategy' => null, 'patches' => [], 'restores' => [],
        'changed' => ['added' => 0, 'removed' => 0], 'timings' => [],
    ]);
    $unions = [];
    fakeBrushVision($calls, $unions, $override);
    $project = brushProject();
    if ($state === 'sudah diterapkan') {
        $mask = brushMask($project);
        brushCommit($project, fn (array $d) => [...$d, 'mask' => ['assetId' => $mask->id, 'appliedAssetId' => $mask->id]]);
    } elseif ($state === 'vision: tidak ada selisih') {
        brushErasedAndPainted($project);
    }
    $seq = app(RevisionHistory::class)->state($project->refresh())->seq;

    $run = brushRun($project, 'erase_mask');

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error_code)->toBe('mask_unchanged')
        ->and($run->error_message)->toBe(__('runs.errors.mask_unchanged'))
        ->and(app(RevisionHistory::class)->state($project->refresh())->seq)->toBe($seq)
        ->and(count($calls))->toBe($state === 'vision: tidak ada selisih' ? 1 : 0);
})->with(['belum disapu', 'sudah diterapkan', 'vision: tidak ada selisih']);

it('hapus ulang tidak menimpa sapuan yang masuk selama run berjalan', function () {
    $calls = [];
    $override = null;
    $unions = [];
    fakeBrushVision($calls, $unions, $override);
    $project = brushProject();
    [, , $painted] = brushErasedAndPainted($project);
    $later = brushMask($project);
    // Sapuan baru disimpan tepat saat vision bekerja.
    $override = function () use ($project, $later) {
        brushCommit($project, function (array $d) use ($later) {
            $d['mask']['assetId'] = $later->id;

            return $d;
        });

        return null;
    };
    Queue::fake();

    $run = brushJob(brushRun($project, 'erase_mask', ['method' => 'cv'])->id);

    expect($run->status)->toBe(RunStatus::Done)
        ->and(brushDocument($project)['mask'])->toEqual(['assetId' => $later->id, 'appliedAssetId' => $painted->id]);
});

it('menolak params hapus ulang yang tidak valid', function (array $params) {
    $project = brushProject();
    $this->postJson("/api/v1/projects/{$project->id}/runs", ['type' => 'erase_mask', 'params' => $params])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
})->with([
    'metode tak dikenal' => [['method' => 'lama']],
    'warna salah' => [['method' => 'flat', 'color' => 'merah']],
]);

it('refine hapus ulang menjadi superseded bila area disapu pulihkan sesudahnya', function () {
    $calls = [];
    fakeBrushVision($calls);
    $project = brushProject();
    brushErasedAndPainted($project);
    Queue::fake();
    $run = brushJob(brushRun($project, 'erase_mask', ['method' => 'auto'])->id);
    $restore = app(ProjectStorage::class)->store($project, AssetKind::Mask, tinyPng(30, 30), 'png', ['purpose' => 'restore'], 30, 30);
    brushCommit($project, function (array $d) use ($restore) {
        $d['patches'][] = ['assetId' => $restore->id, 'x' => 0, 'y' => 0, 'source' => 'restore', 'maskAssetId' => null];

        return $d;
    }, 'mask.restore');

    $refine = brushJob($run->result['refine_run_ids'][0]);

    expect($refine->status)->toBe(RunStatus::Superseded)
        ->and(count($calls))->toBe(1); // LaMa tidak dijalankan
});

// ------------------------------------------------------------------ hapus teks biasa + masker kuas

function brushLine(Project $project): TextRegion
{
    return TextRegion::factory()->for($project)->create([
        'source' => RegionSource::Ocr,
        'granularity' => RegionGranularity::Line,
        'polygon' => [[10, 10], [150, 10], [150, 30], [10, 30]],
        'sort_order' => 0,
    ]);
}

it('hapus teks memperbarui masker kuas dengan masker baru (gabungan)', function (string $applied) {
    $calls = [];
    $unions = [];
    fakeBrushVision($calls, $unions);
    $project = brushProject();
    $line = brushLine($project);
    $painted = brushMask($project);
    $appliedId = match ($applied) {
        'sama' => $painted->id,
        'berbeda' => brushMask($project)->id,
        'null' => null,
    };
    brushCommit($project, fn (array $d) => [...$d, 'mask' => ['assetId' => $painted->id, 'appliedAssetId' => $appliedId]]);

    $run = brushRun($project, 'erase', ['regions' => [['id' => $line->id, 'method' => 'cv']]]);

    expect($run->status)->toBe(RunStatus::Done)
        ->and($unions)->toBe($applied === 'berbeda' ? [2, 2] : [2]);
    $mask = brushDocument($project)['mask'];
    expect($mask['assetId'])->not->toBe($painted->id)
        ->and(Asset::query()->findOrFail($mask['assetId'])->kind)->toBe(AssetKind::Mask);
    match ($applied) {
        'sama' => expect($mask['appliedAssetId'])->toBe($mask['assetId']),
        'berbeda' => expect($mask['appliedAssetId'])->not->toBeIn([null, $mask['assetId'], $appliedId]),
        'null' => expect($mask['appliedAssetId'])->toBeNull(),
    };
})->with(['sama', 'berbeda', 'null']);

it('hapus teks tanpa masker kuas tidak memanggil gabung masker', function () {
    $calls = [];
    $unions = [];
    fakeBrushVision($calls, $unions);
    $project = brushProject();
    $line = brushLine($project);

    $run = brushRun($project, 'erase', ['regions' => [['id' => $line->id, 'method' => 'cv']]]);

    expect($run->status)->toBe(RunStatus::Done)
        ->and($unions)->toBe([])
        ->and(array_key_exists('mask', brushDocument($project)))->toBeFalse();
});
