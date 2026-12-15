<?php

use App\Enums\AssetKind;
use App\Models\Asset;
use App\Models\Project;
use App\Services\Storage\ProjectStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    acceptTerms();
    Storage::fake('local');
    config(['menimpa.storage_disk' => 'local']);
});

function segPng(): string
{
    $im = imagecreatetruecolor(40, 30);
    ob_start();
    imagepng($im);
    imagedestroy($im);

    return (string) ob_get_clean();
}

it('menyimpan embedding SAM sebagai aset dan tidak memanggil ulang bila sudah ada', function () {
    $storage = app(ProjectStorage::class);
    $project = Project::factory()->create(['width' => 40, 'height' => 30]);
    $original = $storage->store($project, AssetKind::Original, segPng(), 'png', [], 40, 30);
    $project->update(['original_asset_id' => $original->id]);

    Http::fake([
        '*/v1/segment/embed' => Http::response(
            'fake-npy-bytes',
            200,
            [
                'Content-Type' => 'application/octet-stream',
                'X-Result' => json_encode([
                    'sha256' => $original->sha256,
                    'width' => 40,
                    'height' => 30,
                    'cached' => false,
                ]),
            ],
        ),
    ]);

    $this->postJson("/api/v1/projects/{$project->id}/segment/embed")
        ->assertOk()
        ->assertJsonPath('ready', true)
        ->assertJsonPath('cached', false);

    expect(Asset::where('project_id', $project->id)->where('kind', AssetKind::SamEmbedding)->count())->toBe(1);

    // Panggilan kedua memakai aset yang sudah tersimpan tanpa memanggil vision lagi.
    $this->postJson("/api/v1/projects/{$project->id}/segment/embed")
        ->assertOk()
        ->assertJsonPath('ready', true)
        ->assertJsonPath('cached', true);

    Http::assertSentCount(1);
});

it('mengirim ulang embedding .npy ke vision saat cache vision kosong (409 embedding_cache_miss)', function () {
    $storage = app(ProjectStorage::class);
    $project = Project::factory()->create(['width' => 40, 'height' => 30]);
    $original = $storage->store($project, AssetKind::Original, segPng(), 'png', [], 40, 30);
    $project->update(['original_asset_id' => $original->id]);
    $embedding = $storage->store(
        $project,
        AssetKind::SamEmbedding,
        'stored-npy-content',
        'bin',
        ['source_asset_id' => $original->id, 'image_sha256' => $original->sha256],
        40,
        30,
    );

    $maskPng = segPng();
    $attempt = 0;
    Http::fake([
        '*/v1/segment/predict' => function (Request $request) use (&$attempt, $maskPng) {
            $attempt++;
            if ($attempt === 1) {
                return Http::response([
                    'error' => ['code' => 'embedding_cache_miss', 'message' => 'Cache kosong'],
                ], 409);
            }

            expect($request->body())->toContain('stored-npy-content');

            return Http::response(
                $maskPng,
                200,
                [
                    'Content-Type' => 'image/png',
                    'X-Result' => json_encode(['width' => 40, 'height' => 30, 'iou' => 0.94, 'area_px' => 320]),
                ],
            );
        },
    ]);

    $res = $this->postJson("/api/v1/projects/{$project->id}/segment/predict", [
        'points' => [['x' => 20, 'y' => 15, 'label' => 1]],
    ]);

    $res->assertOk()
        ->assertJsonPath('iou', 0.94)
        ->assertJsonPath('area_px', 320);

    expect($attempt)->toBe(2)
        ->and($embedding->id)->not->toBeEmpty()
        ->and(Asset::where('project_id', $project->id)->where('kind', AssetKind::Mask)->count())->toBe(1);
});

it('menolak prediksi tanpa titik dan tanpa kotak', function () {
    $project = Project::factory()->create(['width' => 40, 'height' => 30]);

    $this->postJson("/api/v1/projects/{$project->id}/segment/predict", [])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
});
