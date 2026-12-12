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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

const ERASE_MASK = 'http://vision.test/v1/mask/text';
const ERASE_INPAINT = 'http://vision.test/v1/inpaint';
const ERASE_PIPELINE = 'http://vision.test/v1/pipeline/detect-and-mask';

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

function eraseProject(): Project
{
    $project = Project::factory()->create(['width' => 200, 'height' => 100]);
    $asset = app(ProjectStorage::class)->store($project, AssetKind::Original, tinyPng(200, 100), 'png');
    $project->update(['original_asset_id' => $asset->id]);
    app(RevisionHistory::class)->commit($project->refresh(), 0, 'create', DefaultDocument::forImageHeight(100));

    return $project->refresh();
}

function eraseLine(Project $project, array $polygon, int $order, ?int $parent = null): TextRegion
{
    return TextRegion::factory()->for($project)->create([
        'source' => RegionSource::Ocr,
        'granularity' => RegionGranularity::Line,
        'parent_id' => $parent,
        'polygon' => $polygon,
        'sort_order' => $order,
    ]);
}

/** @return array<string, mixed> */
function eraseSentParams(Request $request): array
{
    return json_decode((string) collect($request->data())->firstWhere('name', 'params')['contents'], true);
}

/**
 * Vision palsu: masker seukuran gambar; inpaint → satu patch 20x10 di (10, 10) per panggilan.
 *
 * Http::fake memakai stub pertama yang cocok, jadi jawaban khusus disuntikkan lewat `$override`
 * (dipanggil dengan params; kembalikan jawaban, atau null untuk jawaban bawaan).
 *
 * @param  list<array<string, mixed>>  $inpaintCalls  diisi params tiap panggilan /v1/inpaint
 */
function fakeEraseVision(array &$inpaintCalls = [], ?Closure &$override = null): void
{
    Http::fake([
        ERASE_MASK => function (Request $request) {
            $params = eraseSentParams($request);

            return Http::response(tinyPng(200, 100), 200, [
                'Content-Type' => 'image/png',
                'X-Result' => json_encode([
                    'width' => 200, 'height' => 100, 'dilate' => $params['dilate'],
                    'regions' => array_map(fn ($r) => [
                        'id' => $r['id'], 'bbox' => [10, 10, 60, 30], 'low_confidence' => false,
                        'reason' => null, 'parts' => ['fill'], 'background' => '#336699', 'pixels' => 50,
                    ], $params['regions']),
                    'timings' => ['decode_ms' => 1, 'mask_ms' => 30, 'encode_ms' => 1],
                ]),
            ]);
        },
        ERASE_INPAINT => function (Request $request) use (&$inpaintCalls, &$override) {
            $params = eraseSentParams($request);
            $inpaintCalls[] = $params;
            $custom = $override !== null ? $override($params) : null;
            if ($custom !== null) {
                return $custom;
            }

            return Http::response([
                'width' => 200,
                'height' => 100,
                'method' => $params['method'],
                'strategy' => $params['method'] === 'lama' ? 'square' : null,
                'patches' => [[
                    'x' => 10, 'y' => 10, 'width' => 20, 'height' => 10, 'pixels' => 120,
                    'png' => base64_encode(tinyPng(20, 10)),
                ]],
                'timings' => ['decode_ms' => 2, 'inpaint_ms' => $params['method'] === 'lama' ? 4000 : 300, 'encode_ms' => 3, 'lama_runs' => 1],
            ]);
        },
    ]);
}

function startErase(Project $project, array $params): ProcessingRun
{
    $response = test()->postJson("/api/v1/projects/{$project->id}/runs", ['type' => 'erase', 'params' => $params])
        ->assertStatus(202);

    return ProcessingRun::query()->findOrFail($response->json('run.id'))->refresh();
}

/** @return list<array<string, mixed>> */
function eraseCurrentPatches(Project $project): array
{
    return app(RevisionHistory::class)->state($project->refresh())->document['patches'];
}

function eraseRunJob(string $runId): ProcessingRun
{
    (new ProcessRun($runId))->handle(app(RunRegistry::class), app());

    return ProcessingRun::query()->findOrFail($runId);
}

it('Otomatis: menyimpan hasil cepat (cv_ns) sebagai revisi, lalu LaMa menggantikannya di antrean refine', function () {
    $calls = [];
    fakeEraseVision($calls);
    $project = eraseProject();
    $line = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);

    $run = startErase($project, ['regions' => [['id' => $line->id, 'method' => 'auto']]]);

    expect($run->status)->toBe(RunStatus::Done)
        ->and(array_column($calls, 'method'))->toBe(['cv_ns', 'lama'])
        ->and($calls[0]['feather'])->toBe(2)
        ->and(array_keys($run->timings))->toContain('read_ms', 'vision_ms', 'mask_ms', 'inpaint_ms', 'commit_ms', 'total_ms')
        ->and($run->result['patches'])->toBe(1)
        ->and($run->result['regions'])->toEqual([['id' => $line->id, 'method' => 'auto']])
        ->and($run->result['refine_run_ids'])->toHaveCount(1);

    $refine = ProcessingRun::query()->findOrFail($run->result['refine_run_ids'][0]);
    expect($refine->type)->toBe(RunType::Refine)
        ->and($refine->status)->toBe(RunStatus::Done)
        ->and($refine->result['replaced'])->toBe(1);

    // Dua revisi: hapus cepat, lalu hasil LaMa menggantikan patch cepat di posisi yang sama.
    $history = app(RevisionHistory::class)->state($project->refresh());
    expect($history->seq)->toBe(3)->and($history->action)->toBe('refine');
    $patches = $history->document['patches'];
    expect($patches)->toHaveCount(1)->and($patches[0]['source'])->toBe('lama');

    $lama = Asset::query()->findOrFail($patches[0]['assetId']);
    expect($lama->kind)->toBe(AssetKind::Patch)
        ->and([$lama->width, $lama->height])->toBe([20, 10])
        ->and($lama->meta['method'])->toBe('lama');
    $mask = Asset::query()->findOrFail($patches[0]['maskAssetId']);
    expect($mask->kind)->toBe(AssetKind::Mask)->and($mask->meta['purpose'])->toBe('erase');

    // Undo kembali ke hasil cepat.
    $this->postJson("/api/v1/projects/{$project->id}/history/undo")->assertOk();
    expect(eraseCurrentPatches($project)[0]['source'])->toBe('cv');
});

it('mengirim run refine ke antrean refine, bukan antrean utama', function () {
    fakeEraseVision();
    $project = eraseProject();
    $line = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);
    Queue::fake();

    $run = startErase($project, ['regions' => [['id' => $line->id, 'method' => 'auto']]]);
    Queue::assertPushedOn('default', ProcessRun::class, fn (ProcessRun $job) => $job->runId === $run->id);

    $run = eraseRunJob($run->id);
    expect($run->status)->toBe(RunStatus::Done);
    $refineId = $run->result['refine_run_ids'][0];
    Queue::assertPushedOn('refine', ProcessRun::class, fn (ProcessRun $job) => $job->runId === $refineId);
});

it('refine menjadi superseded bila area sudah diubah sebelum LaMa selesai', function (string $change) {
    $calls = [];
    fakeEraseVision($calls);
    $project = eraseProject();
    $line = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);
    Queue::fake();

    $erase = eraseRunJob(startErase($project, ['regions' => [['id' => $line->id, 'method' => 'auto']]])->id);
    $refineId = $erase->result['refine_run_ids'][0];

    $history = app(RevisionHistory::class);
    $state = $history->state($project->refresh());
    if ($change === 'undo') {
        $history->undo($project);
    } elseif ($change === 'dihapus ulang') {
        // Area yang sama dihapus lagi dengan Warna rata: patch baru menimpa patch cepat.
        eraseRunJob(startErase($project, ['regions' => [['id' => $line->id, 'method' => 'flat', 'color' => '#ff0000']]])->id);
    } else {
        $document = $state->document;
        $document['patches'] = [];
        $history->commit($project, $state->seq, 'unknown', $document);
    }
    $before = $history->state($project->refresh());
    $lamaCalls = count(array_filter($calls, fn ($c) => $c['method'] === 'lama'));

    $refine = eraseRunJob($refineId);

    expect($refine->status)->toBe(RunStatus::Superseded)
        ->and($refine->result)->toBe(['reason' => 'area_changed'])
        ->and($history->state($project->refresh())->seq)->toBe($before->seq)
        // Pemeriksaan sebelum LaMa: tidak ada CPU yang terbuang.
        ->and(count(array_filter($calls, fn ($c) => $c['method'] === 'lama')))->toBe($lamaCalls)
        ->and(Asset::query()->where('kind', AssetKind::Patch)->where('meta->method', 'lama')->count())->toBe(0);
})->with(['undo', 'dihapus ulang', 'patch dibuang']);

it('refine tetap menggantikan patch bila perubahan lain tidak menyentuh area', function () {
    fakeEraseVision();
    $project = eraseProject();
    $line = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);
    Queue::fake();

    $erase = eraseRunJob(startErase($project, ['regions' => [['id' => $line->id, 'method' => 'auto']]])->id);
    // Perubahan lain (label dipindah) sesudah hapus cepat.
    $history = app(RevisionHistory::class);
    $state = $history->state($project->refresh());
    $document = $state->document;
    $document['label']['x'] = 0.5;
    $history->commit($project, $state->seq, 'label.move', $document);

    $refine = eraseRunJob($erase->result['refine_run_ids'][0]);

    expect($refine->status)->toBe(RunStatus::Done);
    $state = $history->state($project->refresh());
    expect($state->document['patches'][0]['source'])->toBe('lama')
        ->and($state->document['label']['x'])->toBe(0.5);
});

it('refine yang terlambat tidak menimpa perubahan yang masuk saat LaMa berjalan', function () {
    $project = eraseProject();
    $line = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);
    $calls = [];
    $override = null;
    fakeEraseVision($calls, $override);
    Queue::fake();
    $erase = eraseRunJob(startErase($project, ['regions' => [['id' => $line->id, 'method' => 'auto']]])->id);

    // Pengguna mengurungkan hapus TEPAT saat vision mengerjakan LaMa.
    $override = function (array $params) use ($project) {
        app(RevisionHistory::class)->undo($project);

        return null;
    };

    $refine = eraseRunJob($erase->result['refine_run_ids'][0]);

    expect($refine->status)->toBe(RunStatus::Superseded)
        ->and(eraseCurrentPatches($project))->toBe([])
        // Patch LaMa yang sempat disimpan dibuang lagi.
        ->and(Asset::query()->where('kind', AssetKind::Patch)->where('meta->method', 'lama')->count())->toBe(0);
});

it('Cepat saja & Warna rata: tanpa LaMa, satu revisi, metode & warna per area', function () {
    $calls = [];
    fakeEraseVision($calls);
    $project = eraseProject();
    $a = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);
    $b = eraseLine($project, [[10, 60], [150, 60], [150, 90], [10, 90]], 1);
    $c = eraseLine($project, [[160, 60], [190, 60], [190, 90], [160, 90]], 2);

    $run = startErase($project, ['regions' => [
        ['id' => $a->id, 'method' => 'cv'],
        ['id' => $b->id, 'method' => 'flat', 'color' => '#FFAA00'],
        ['id' => $c->id, 'method' => 'cv'],
    ]]);

    expect($run->status)->toBe(RunStatus::Done)
        ->and($run->result['refine_run_ids'])->toBe([])
        ->and($calls)->toHaveCount(2)
        ->and($calls[0])->toMatchArray(['method' => 'cv_ns'])
        ->and($calls[1])->toMatchArray(['method' => 'flat', 'color' => '#ffaa00']);
    // Area dengan metode sama → satu masker untuk keduanya.
    $masks = Http::recorded(fn (Request $r) => $r->url() === ERASE_MASK);
    expect(array_column(eraseSentParams($masks[0][0])['regions'], 'id'))->toBe([$a->id, $c->id]);

    $state = app(RevisionHistory::class)->state($project->refresh());
    expect($state->seq)->toBe(2)
        ->and($state->action)->toBe('erase')
        ->and(array_column($state->document['patches'], 'source'))->toBe(['cv', 'flat']);
    expect(ProcessingRun::query()->where('type', RunType::Refine)->count())->toBe(0);
});

it('Hapus semua teks tanpa area terdeteksi: OCR + masker lewat pipeline, baris ikut disimpan', function () {
    $calls = [];
    fakeEraseVision($calls);
    Http::fake([ERASE_PIPELINE => Http::response(tinyPng(200, 100), 200, [
        'Content-Type' => 'image/png',
        'X-Result' => json_encode([
            'width' => 200, 'height' => 100, 'dilate' => 3,
            'lines' => [[
                'polygon' => [[10, 10], [150, 10], [150, 30], [10, 30]], 'text' => 'HALO', 'score' => 0.9,
                'words' => [['polygon' => [[10, 10], [60, 10], [60, 30], [10, 30]], 'text' => 'HALO', 'score' => 0.9]],
            ]],
            'regions' => [['id' => 1, 'bbox' => [10, 10, 150, 30], 'low_confidence' => false]],
            'timings' => ['decode_ms' => 2, 'det_ms' => 300, 'rec_ms' => 200, 'mask_ms' => 40],
        ]),
    ])]);
    $project = eraseProject();

    $run = startErase($project, ['all' => true, 'method' => 'cv']);

    expect($run->status)->toBe(RunStatus::Done)
        ->and($run->result['detected_lines'])->toBe(1)
        ->and(array_keys($run->timings))->toContain('ocr_det_ms', 'ocr_rec_ms', 'mask_ms', 'inpaint_ms')
        ->and($calls[0]['method'])->toBe('cv_ns');
    Http::assertNotSent(fn (Request $r) => $r->url() === ERASE_MASK);
    expect($project->textRegions()->where('granularity', RegionGranularity::Line)->count())->toBe(1)
        ->and(eraseCurrentPatches($project))->toHaveCount(1);
});

it('Hapus semua teks memakai semua baris yang sudah terdeteksi', function () {
    $calls = [];
    fakeEraseVision($calls);
    $project = eraseProject();
    $block = TextRegion::factory()->for($project)->create([
        'granularity' => RegionGranularity::Block,
        'polygon' => [[10, 10], [150, 10], [150, 90], [10, 90]],
        'sort_order' => 0,
    ]);
    $one = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 1, $block->id);
    $two = eraseLine($project, [[10, 60], [150, 60], [150, 90], [10, 90]], 2);

    $run = startErase($project, ['all' => true]);

    expect($run->status)->toBe(RunStatus::Done)->and($run->result['refine_run_ids'])->toHaveCount(1);
    Http::assertNotSent(fn (Request $r) => $r->url() === ERASE_PIPELINE);
    $mask = Http::recorded(fn (Request $r) => $r->url() === ERASE_MASK)[0][0];
    expect(array_column(eraseSentParams($mask)['regions'], 'id'))->toBe([$one->id, $two->id]);
});

it('menolak params erase yang tidak valid', function (array $params) {
    $project = eraseProject();
    $line = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);
    $params = json_decode(str_replace('LINE', (string) $line->id, json_encode($params)), true);

    $this->postJson("/api/v1/projects/{$project->id}/runs", ['type' => 'erase', 'params' => $params])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
})->with([
    'tanpa area' => [[]],
    'metode asing' => [['regions' => [['id' => 'LINE', 'method' => 'blur']]]],
    'warna salah' => [['regions' => [['id' => 'LINE', 'method' => 'flat', 'color' => 'merah']]]],
    'kunci asing' => [['regions' => [['id' => 'LINE', 'method' => 'cv', 'x' => 1]]]],
    'area ganda' => [['regions' => [['id' => 'LINE', 'method' => 'cv'], ['id' => 'LINE', 'method' => 'flat']]]],
    'all + regions' => [['all' => true, 'regions' => [['id' => 'LINE', 'method' => 'cv']]]],
]);

it('gagal regions_changed bila area sudah dihapus', function () {
    fakeEraseVision();
    $project = eraseProject();
    $line = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);
    Queue::fake();
    $run = startErase($project, ['regions' => [['id' => $line->id, 'method' => 'cv']]]);
    $line->delete();

    expect(eraseRunJob($run->id))->status->toBe(RunStatus::Failed)->error_code->toBe('regions_changed');
    expect(app(RevisionHistory::class)->state($project->refresh())->seq)->toBe(1);
});

it('menolak patch vision yang keluar dari gambar', function () {
    $calls = [];
    $override = fn () => Http::response([
        'width' => 200, 'height' => 100, 'method' => 'cv_ns', 'strategy' => null,
        'patches' => [['x' => 190, 'y' => 10, 'width' => 20, 'height' => 10, 'pixels' => 1, 'png' => base64_encode(tinyPng(20, 10))]],
        'timings' => [],
    ]);
    fakeEraseVision($calls, $override);
    $project = eraseProject();
    $line = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);

    $run = startErase($project, ['regions' => [['id' => $line->id, 'method' => 'cv']]]);

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->error_code)->toBe('vision_bad_response')
        ->and(app(RevisionHistory::class)->state($project->refresh())->seq)->toBe(1);
});

it('gagal nothing_to_erase bila masker kosong', function () {
    $calls = [];
    $override = fn () => Http::response(['width' => 200, 'height' => 100, 'method' => 'cv_ns', 'patches' => [], 'timings' => []]);
    fakeEraseVision($calls, $override);
    $project = eraseProject();
    $line = eraseLine($project, [[10, 10], [150, 10], [150, 30], [10, 30]], 0);

    $run = startErase($project, ['regions' => [['id' => $line->id, 'method' => 'auto']]]);

    expect($run->status)->toBe(RunStatus::Failed)->and($run->error_code)->toBe('nothing_to_erase');
});
