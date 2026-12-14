<?php

use App\Enums\AssetKind;
use App\Models\Font;
use App\Models\Project;
use App\Services\Storage\ProjectStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    acceptTerms();
    Storage::fake('local');
    config([
        'services.vision.url' => 'http://vision.test',
        'services.vision.token' => 'token-uji',
    ]);
    Font::factory()->create(['id' => 'anton-regular', 'family' => 'Anton']);
});

function previewLayerPayload(array $overrides = []): array
{
    return [
        'text' => 'HALO ÉNÄK',
        'quad' => [[10, 20], [210, 20], [210, 80], [10, 80]],
        'font' => ['id' => 'anton-regular'],
        'fill' => '#ffffff',
        'stroke' => ['color' => '#000000', 'width' => 3],
        'shadow' => null,
        'align' => 'center',
        'uppercase' => false,
        'tracking' => 0,
        'lineHeight' => 1.1,
        'fit' => ['mode' => 'auto', 'minSize' => 12, 'size' => 32],
        'texture' => ['enabled' => true, 'strength' => 0.8],
        ...$overrides,
    ];
}

it('merender pratinjau teks lewat vision dan menyimpan asset render imutabel', function () {
    $project = Project::factory()->create(['width' => 400, 'height' => 300]);
    $orig = app(ProjectStorage::class)->store($project, AssetKind::Original, tinyPng(400, 300), 'png');
    $project->update(['original_asset_id' => $orig->id]);
    $png = tinyPng(200, 60);

    Http::fake([
        'http://vision.test/v1/render/text' => function (Request $request) use ($png) {
            $params = json_decode((string) collect($request->data())->firstWhere('name', 'params')['contents'], true);
            expect($params['font_id'])->toBe('anton-regular');
            expect($params['text'])->toBe('HALO ÉNÄK');
            expect($params['texture'])->toBe(['enabled' => true, 'strength' => 0.8]);
            expect(collect($request->data())->firstWhere('name', 'image'))->not->toBeNull();

            return Http::response($png, 200, [
                'Content-Type' => 'image/png',
                'X-Result' => json_encode([
                    'x' => 10,
                    'y' => 20,
                    'width' => 200,
                    'height' => 60,
                    'font_size' => 28.5,
                    'lines' => ['HALO ÉNÄK'],
                    'overflow' => false,
                    'missing_glyphs' => [],
                    'timings' => ['render_ms' => 12],
                ]),
            ]);
        },
    ]);

    $response = $this->postJson("/api/v1/projects/{$project->id}/render-preview", [
        'layer' => previewLayerPayload(),
    ])->assertOk();

    $assetId = $response->json('asset_id');
    expect($assetId)->toBeString()->toHaveLength(26);
    expect($response->json('font_size'))->toBe(28.5);
    expect($response->json('overflow'))->toBeFalse();
    expect($project->assets()->whereKey($assetId)->where('kind', AssetKind::Render)->exists())->toBeTrue();
});

it('menolak font yang tidak aktif atau tidak dikenal', function () {
    $project = Project::factory()->create();

    $this->postJson("/api/v1/projects/{$project->id}/render-preview", [
        'layer' => previewLayerPayload(['font' => ['id' => 'tidak-ada']]),
    ])->assertUnprocessable();
});
