<?php

use App\Enums\AssetKind;
use App\Enums\RegionGranularity;
use App\Enums\RegionSource;
use App\Enums\RunStatus;
use App\Jobs\ProcessRun;
use App\Models\Font;
use App\Models\ProcessingRun;
use App\Models\Project;
use App\Models\TextRegion;
use App\Runs\Handlers\EstimateStyle;
use App\Services\Projects\RevisionHistory;
use App\Services\Storage\ProjectStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

const VISION_STYLE = 'http://vision.test/v1/style/estimate';
const VISION_FONT_MATCH = 'http://vision.test/v1/fonts/match';

beforeEach(function () {
    Http::preventStrayRequests();
    acceptTerms();
    Storage::fake('local');
    ProcessRun::$retryDelayMs = 0;
    config([
        'services.vision.url' => 'http://vision.test',
        'services.vision.token' => 'token-uji',
    ]);
    Font::factory()->create(['id' => 'anton-regular', 'family' => 'Anton']);
    // Satu stub per test (stub yang terdaftar lebih dulu selalu menang): jawaban diatur lewat styleVision().
    styleVision();
    fontMatchVision();
    Http::fake([
        VISION_STYLE => function (Request $request) {
            $params = json_decode((string) collect($request->data())->firstWhere('name', 'params')['contents'], true);
            ['overrides' => $overrides, 'raw' => $raw] = $GLOBALS['styleVision'];
            if ($raw !== null) {
                return Http::response($raw);
            }
            $groups = array_map(fn ($g) => styleFor($g['id'], count($g['lines']), $overrides[$g['id']] ?? []), $params['groups']);

            return Http::response([
                'width' => 400, 'height' => 300, 'groups' => $groups,
                'timings' => ['decode_ms' => 3, 'style_ms' => 120],
            ]);
        },
        VISION_FONT_MATCH => function (Request $request) {
            $params = json_decode((string) collect($request->data())->firstWhere('name', 'params')['contents'], true);
            ['overrides' => $overrides, 'raw' => $raw] = $GLOBALS['fontMatchVision'];
            if ($raw !== null) {
                return Http::response($raw);
            }
            $groups = array_map(fn ($g) => [
                'id' => $g['id'],
                'candidates' => [['id' => 'anton-regular', 'score' => 0.91]],
                'low_confidence' => false,
                'reason' => null,
                ...($overrides[$g['id']] ?? []),
            ], $params['groups']);

            return Http::response([
                'width' => 400, 'height' => 300, 'groups' => $groups,
                'timings' => ['decode_ms' => 2, 'match_ms' => 85],
            ]);
        },
    ]);
});

afterEach(function () {
    ProcessRun::$retryDelayMs = 1000;
});

function styleProject(): Project
{
    $project = Project::factory()->create(['width' => 400, 'height' => 300]);
    $asset = app(ProjectStorage::class)->store($project, AssetKind::Original, tinyPng(400, 300), 'png');
    $project->update(['original_asset_id' => $asset->id]);

    return $project->refresh();
}

function styleLine(Project $project, array $polygon, int $order, ?string $text = null, ?int $parent = null): TextRegion
{
    return TextRegion::factory()->for($project)->create([
        'source' => RegionSource::Ocr,
        'granularity' => RegionGranularity::Line,
        'parent_id' => $parent,
        'polygon' => $polygon,
        'ocr_text' => $text,
        'sort_order' => $order,
    ]);
}

/**
 * Gaya palsu dari vision per kelompok; `overrides` per id kelompok.
 *
 * @param  array<int, array<string, mixed>>  $overrides
 * @return array<string, mixed>
 */
function styleFor(int $id, int $lines, array $overrides = []): array
{
    return [
        'id' => $id,
        'low_confidence' => false,
        'reason' => null,
        'fill' => '#FFFFFF',
        'stroke' => ['color' => '#000000', 'width' => 4.0],
        'shadow' => ['color' => '#202020', 'dx' => 3.0, 'dy' => 4.0, 'blur' => 2.5],
        'letter_height' => 42.0,
        'font_size' => 60.0,
        'tracking' => 0.0,
        'line_height' => $lines > 1 ? 1.15 : null,
        'rotation' => -4.5,
        'quad' => [[10.0, 20.0], [210.0, 5.0], [214.0, 65.0], [14.0, 80.0]],
        'align' => 'center',
        'uppercase' => true,
        'background' => '#336699',
        'lines' => $lines,
        ...$overrides,
    ];
}

/**
 * Atur jawaban vision palsu: gaya bawaan dengan `overrides` per id kelompok, atau jawaban mentah `raw`.
 *
 * @param  array<int, array<string, mixed>>  $overrides
 * @param  array<string, mixed>|null  $raw
 */
function styleVision(array $overrides = [], ?array $raw = null): void
{
    $GLOBALS['styleVision'] = ['overrides' => $overrides, 'raw' => $raw];
}

/**
 * @param  array<int, array<string, mixed>>  $overrides
 * @param  array<string, mixed>|null  $raw
 */
function fontMatchVision(array $overrides = [], ?array $raw = null): void
{
    $GLOBALS['fontMatchVision'] = ['overrides' => $overrides, 'raw' => $raw];
}

/** @return array<string, mixed> */
function sentStyleParams(): array
{
    $sent = Http::recorded(fn (Request $r) => $r->url() === VISION_STYLE)->last()[0];

    return json_decode((string) collect($sent->data())->firstWhere('name', 'params')['contents'], true);
}

function startStyle(Project $project, array $params): ProcessingRun
{
    $response = test()->postJson("/api/v1/projects/{$project->id}/runs", ['type' => 'style', 'params' => $params])
        ->assertStatus(202);

    return ProcessingRun::query()->findOrFail($response->json('run.id'))->refresh();
}

/** @return list<array<string, mixed>> */
function styleLayers(Project $project): array
{
    return app(RevisionHistory::class)->state($project->refresh())->document['textLayers'];
}

it('membaca gaya area terpilih dan mengisi lapisan teks baru sebagai satu revisi', function () {
    $project = styleProject();
    $a = styleLine($project, [[10, 20], [210, 5], [214, 65], [14, 80]], 0, 'SAAT KAMU SADAR');
    $b = styleLine($project, [[10, 200], [200, 200], [200, 240], [10, 240]], 1, 'lainnya');

    $run = startStyle($project, ['region_ids' => [$a->id]]);

    expect($run->status)->toBe(RunStatus::Done)
        ->and(array_keys($run->timings))->toContain('read_ms', 'vision_ms', 'commit_ms', 'style_ms', 'total_ms');
    $layers = styleLayers($project);
    expect($layers)->toHaveCount(1);
    $layer = $layers[0];
    expect($layer['id'])->toMatch('/^tl_[A-Za-z0-9]{12}$/')
        ->and($layer['regionIds'])->toBe([$a->id])
        ->and($layer['text'])->toBe('SAAT KAMU SADAR')
        ->and($layer['font'])->toEqual(['id' => 'anton-regular', 'candidates' => ['anton-regular'], 'rankSource' => 'local'])
        ->and($layer['fill'])->toBe('#ffffff')
        ->and($layer['stroke'])->toEqual(['color' => '#000000', 'width' => 4])
        ->and($layer['shadow'])->toEqual(['color' => '#202020', 'dx' => 3, 'dy' => 4, 'blur' => 2.5])
        ->and($layer['quad'])->toEqual([[10, 20], [210, 5], [214, 65], [14, 80]])
        ->and($layer['align'])->toBe('center')
        ->and($layer['uppercase'])->toBeTrue()
        ->and($layer['tracking'])->toEqual(0)
        ->and($layer['lineHeight'])->toEqual(1.1)
        ->and($layer['fit'])->toEqual(['mode' => 'auto', 'minSize' => 12, 'size' => 60])
        ->and($layer['texture'])->toEqual(['enabled' => true, 'strength' => 0.8])
        ->and($layer['renderAssetId'])->toBeNull()
        ->and($run->result)->toEqual([
            'revision' => 1,
            'layers' => [[
                'region_id' => $a->id,
                'layer_id' => $layer['id'],
                'created' => true,
                'low_confidence' => false,
                'reason' => null,
                'font_low_confidence' => false,
                'font_reason' => null,
            ]],
        ]);

    expect(app(RevisionHistory::class)->state($project)->toArray()['action'])->toBe('style');

    // Ke vision: satu kelompok per area terpilih + semua baris sebagai `avoid`.
    expect(sentStyleParams())->toBe([
        'groups' => [['id' => $a->id, 'lines' => [['id' => $a->id, 'polygon' => [[10, 20], [210, 5], [214, 65], [14, 80]], 'text' => 'SAAT KAMU SADAR']]]],
        'avoid' => [$a->polygon, $b->polygon],
    ]);
    Http::assertSent(fn (Request $r) => $r->url() === VISION_STYLE && $r->hasHeader('X-Vision-Token', 'token-uji'));
});

it('blok = satu lapisan berisi baris-barisnya; line-height dari vision', function () {
    $project = styleProject();
    $block = TextRegion::factory()->for($project)->create([
        'granularity' => RegionGranularity::Block,
        'polygon' => [[10, 10], [300, 10], [300, 120], [10, 120]],
        'ocr_text' => null,
        'sort_order' => 0,
    ]);
    $second = styleLine($project, [[10, 70], [300, 70], [300, 120], [10, 120]], 1, 'BARIS DUA', $block->id);
    $first = styleLine($project, [[10, 10], [300, 10], [300, 60], [10, 60]], 0, 'BARIS SATU', $block->id);

    $run = startStyle($project, ['region_ids' => [$block->id]]);

    expect($run->status)->toBe(RunStatus::Done);
    $layer = styleLayers($project)[0];
    expect($layer['regionIds'])->toBe([$block->id])
        ->and($layer['text'])->toBe("BARIS SATU\nBARIS DUA")
        ->and($layer['lineHeight'])->toEqual(1.15);
    expect(array_column(sentStyleParams()['groups'][0]['lines'], 'id'))->toBe([$first->id, $second->id]);
});

it('memperbarui gaya lapisan yang sudah ada tanpa mengubah teks, font, atau tekstur pilihan pengguna', function () {
    $project = styleProject();
    $a = styleLine($project, [[10, 20], [210, 20], [210, 80], [10, 80]], 0, 'ASLI');
    startStyle($project, ['region_ids' => [$a->id]]);

    // Pengguna menyunting lapisan (T-22): teks, font, tekstur, mode fit.
    $history = app(RevisionHistory::class);
    $history->apply($project->refresh(), 'edit', function (array $doc) {
        $doc['textLayers'][0] = [
            ...$doc['textLayers'][0],
            'text' => 'TEKS BARU',
            'font' => ['id' => 'bebas-neue-regular', 'candidates' => ['bebas-neue-regular'], 'rankSource' => 'local'],
            'texture' => ['enabled' => false, 'strength' => 0.3],
            'fit' => ['mode' => 'fixed', 'minSize' => 20, 'size' => 30],
        ];

        return $doc;
    });
    $id = styleLayers($project)[0]['id'];

    styleVision([$a->id => ['fill' => '#ff0000', 'stroke' => null, 'shadow' => null, 'font_size' => 72, 'align' => 'left']]);
    $run = startStyle($project, ['region_ids' => [$a->id]]);

    $layers = styleLayers($project);
    expect($layers)->toHaveCount(1)
        ->and($layers[0])->toMatchArray([
            'id' => $id,
            'text' => 'TEKS BARU',
            'fill' => '#ff0000',
            'stroke' => null,
            'shadow' => null,
            'align' => 'left',
        ])
        ->and($layers[0]['font']['id'])->toBe('bebas-neue-regular')
        ->and($layers[0]['texture'])->toEqual(['enabled' => false, 'strength' => 0.3])
        ->and($layers[0]['fit'])->toEqual(['mode' => 'fixed', 'minSize' => 20, 'size' => 72])
        ->and($run->result['layers'][0]['created'])->toBeFalse();
});

it('merapikan jawaban vision ke rentang dokumen', function () {
    $project = styleProject();
    $a = styleLine($project, [[10, 20], [210, 20], [210, 80], [10, 80]], 0, 'halo');
    styleVision([$a->id => [
        'fill' => 'putih',
        'stroke' => ['color' => '#000000', 'width' => 0.2],
        'shadow' => ['color' => '#000000', 'dx' => 9999, 'dy' => -9999, 'blur' => 900],
        'tracking' => 7,
        'line_height' => 9,
        'font_size' => 2,
        'align' => 'justify',
        'uppercase' => null,
        'quad' => [[-99999, 0], [99999, 0], [99999, 50], [-99999, 50]],
        'low_confidence' => true,
        'reason' => 'no_contrast',
    ]]);

    $run = startStyle($project, ['region_ids' => [$a->id]]);

    expect($run->status)->toBe(RunStatus::Done);
    $layer = styleLayers($project)[0];
    expect($layer['fill'])->toBe('#ffffff')
        ->and($layer['stroke'])->toBeNull()
        ->and($layer['shadow'])->toEqual(['color' => '#000000', 'dx' => 500, 'dy' => -500, 'blur' => 200])
        ->and($layer['tracking'])->toEqual(2)
        ->and($layer['lineHeight'])->toEqual(3)
        ->and($layer['fit'])->toEqual(['mode' => 'auto', 'minSize' => 4, 'size' => 4])
        ->and($layer['align'])->toBe('center')
        ->and($layer['uppercase'])->toBeFalse() // teks "halo" bukan kapital
        ->and($layer['quad'][0])->toEqual([-16384, 0])
        ->and($run->result['layers'][0])->toMatchArray(['low_confidence' => true, 'reason' => 'no_contrast']);
});

it('gagal dengan kode yang jelas bila area berubah, jawaban vision rusak, atau lapisan penuh', function () {
    $project = styleProject();
    $a = styleLine($project, [[10, 20], [210, 20], [210, 80], [10, 80]], 0, 'X');

    styleVision(raw: ['groups' => [['id' => 999]]]);
    expect(startStyle($project, ['region_ids' => [$a->id]]))
        ->status->toBe(RunStatus::Failed)
        ->error_code->toBe('vision_bad_response');

    styleVision();
    $gone = startStyle($project, ['region_ids' => [$a->id + 1000]]);
    expect($gone->status)->toBe(RunStatus::Failed)->and($gone->error_code)->toBe('regions_changed');

    config(['menimpa.document.max_text_layers' => 0]);
    $full = startStyle($project, ['region_ids' => [$a->id]]);
    expect($full->status)->toBe(RunStatus::Failed)
        ->and($full->error_code)->toBe('text_layers_full')
        ->and($full->error_message)->toContain('lapisan teks');
});

it('menolak parameter yang tidak valid', function (array $params) {
    $project = styleProject();

    $this->postJson("/api/v1/projects/{$project->id}/runs", ['type' => 'style', 'params' => $params])
        ->assertUnprocessable();
})->with([
    'tanpa area' => [[]],
    'kosong' => [['region_ids' => []]],
    'bukan angka' => [['region_ids' => ['a']]],
    'ganda' => [['region_ids' => [1, 1]]],
    'terlalu banyak' => [['region_ids' => range(1, 51)]],
]);

it('memakai font aktif pertama bila font bawaan tidak tersedia', function () {
    Font::query()->whereKey('anton-regular')->update(['enabled' => false]);
    Font::factory()->create(['id' => 'arimo-regular', 'family' => 'Arimo']);
    $project = styleProject();
    $a = styleLine($project, [[10, 20], [210, 20], [210, 80], [10, 80]], 0, 'X');

    startStyle($project, ['region_ids' => [$a->id]]);

    expect(styleLayers($project)[0]['font']['id'])->toBe('arimo-regular');
});

it('editor menerima run gaya yang masih berjalan agar polling berlanjut setelah muat ulang', function () {
    $project = styleProject();
    $run = ProcessingRun::factory()->for($project)->create(['type' => 'style', 'status' => RunStatus::Running]);

    $this->get("/proyek/{$project->id}")->assertInertia(fn (AssertableInertia $page) => $page
        ->where('styling.id', $run->id)
        ->where('editorStrings.actions.style', 'Timpa teks: baca gaya'));
});

it('isUppercase hanya untuk teks berhuruf yang semuanya kapital', function (string $text, bool $expected) {
    expect(EstimateStyle::isUppercase($text))->toBe($expected);
})->with([
    ['SAAT KAMU', true],
    ['ÉCOLE 2024!', true],
    ['Saat kamu', false],
    ['123 !!', false],
    ['', false],
]);

it('mengisi top-5 kandidat font, memakai kandidat teratas untuk lapisan baru, dan menandai keyakinan rendah', function () {
    Font::factory()->create(['id' => 'oswald-regular', 'family' => 'Oswald']);
    Font::factory()->create(['id' => 'tinos-regular', 'family' => 'Tinos']);
    Font::factory()->create(['id' => 'arimo-regular', 'family' => 'Arimo']);
    $project = styleProject();
    $a = styleLine($project, [[10, 20], [210, 20], [210, 80], [10, 80]], 0, 'HALO');

    fontMatchVision([
        $a->id => [
            'candidates' => [
                ['id' => 'oswald-regular', 'score' => 0.88],
                ['id' => 'anton-regular', 'score' => 0.75],
                ['id' => 'tinos-regular', 'score' => 0.41],
                ['id' => 'tidak-ada-di-db', 'score' => 0.99],
            ],
            'low_confidence' => true,
            'reason' => 'low_similarity',
        ],
    ]);

    $run = startStyle($project, ['region_ids' => [$a->id]]);

    $layer = styleLayers($project)[0];
    expect($layer['font']['id'])->toBe('oswald-regular');
    expect($layer['font']['candidates'])->toBe(['oswald-regular', 'anton-regular', 'tinos-regular']);
    expect($layer['font']['rankSource'])->toBe('local');
    expect($run->result['layers'][0]['font_low_confidence'])->toBeTrue();
    expect($run->result['layers'][0]['font_reason'])->toBe('low_similarity');
});
