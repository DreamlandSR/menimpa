<?php

use App\Domain\Document\DefaultDocument;
use App\Enums\AssetKind;
use App\Enums\RunStatus;
use App\Models\ProcessingRun;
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

function fakePng(): string
{
    $im = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($im);
    imagedestroy($im);

    return (string) ob_get_clean();
}

function fakeJpg(): string
{
    $im = imagecreatetruecolor(2, 2);
    ob_start();
    imagejpeg($im);
    imagedestroy($im);

    return (string) ob_get_clean();
}

it('mengekspor proyek lewat vision /v1/export, menyimpan aset export, dan melayani unduhan attachment', function () {
    $storage = app(ProjectStorage::class);
    $project = Project::factory()->create(['width' => 400, 'height' => 300, 'current_revision' => 1]);
    $original = $storage->store($project, AssetKind::Original, fakePng(), 'png', [], 400, 300);
    $patch = $storage->store($project, AssetKind::Patch, fakePng(), 'png', [], 60, 40);
    $project->update(['original_asset_id' => $original->id]);

    $doc = DefaultDocument::forImageHeight(300);
    $doc['patches'] = [
        ['assetId' => $patch->id, 'x' => 10, 'y' => 20, 'source' => 'cv', 'maskAssetId' => null],
    ];
    $project->revisions()->create([
        'seq' => 1,
        'document' => $doc,
        'action' => 'create',
    ]);

    $jpgBytes = fakeJpg();
    Http::fake([
        '*/v1/export' => Http::response(
            $jpgBytes,
            200,
            [
                'Content-Type' => 'image/jpeg',
                'X-Result' => json_encode([
                    'width' => 200,
                    'height' => 150,
                    'format' => 'jpg',
                    'bytes' => strlen($jpgBytes),
                    'label_visible' => true,
                    'timings' => ['export_ms' => 42.5],
                ]),
            ],
        ),
    ]);

    $res = $this->postJson("/api/v1/projects/{$project->id}/runs", [
        'type' => 'export',
        'params' => ['format' => 'jpg', 'quality' => 85, 'scale' => 0.5],
    ]);

    $res->assertStatus(202)
        ->assertJsonPath('run.type', 'export')
        ->assertJsonPath('run.status', 'done');

    $run = ProcessingRun::sole();
    expect($run->status)->toBe(RunStatus::Done)
        ->and($run->result['format'])->toBe('jpg')
        ->and($run->result['width'])->toBe(200)
        ->and($run->result['height'])->toBe(150)
        ->and($run->result['label_visible'])->toBeTrue()
        ->and($run->result['filename'])->toMatch('/^menimpa-\d{8}-[0-9a-z]{26}\.jpg$/');

    Http::assertSent(function (Request $request) {
        return str_ends_with($request->url(), '/v1/export');
    });

    $downloadUrl = $run->result['download_url'];
    $dl = $this->get($downloadUrl);
    $dl->assertOk()
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('Content-Disposition', 'attachment; filename="'.$run->result['filename'].'"');
    expect($dl->streamedContent())->toBe($jpgBytes);
});

it('menolak parameter ekspor di luar rentang', function (array $params) {
    $project = Project::factory()->create();

    $this->postJson("/api/v1/projects/{$project->id}/runs", [
        'type' => 'export',
        'params' => $params,
    ])->assertStatus(422)
        ->assertJsonPath('error.code', 'validation_failed');
})->with([
    'format asing' => [['format' => 'webp']],
    'kualitas < 60' => [['format' => 'jpg', 'quality' => 50]],
    'kualitas > 100' => [['format' => 'jpg', 'quality' => 105]],
    'skala < 0.25' => [['scale' => 0.1]],
    'skala > 1' => [['scale' => 1.5]],
]);

it('mengembalikan 404 pada unduhan ekspor bila aset bukan export atau proyek kedaluwarsa', function () {
    $storage = app(ProjectStorage::class);
    $project = Project::factory()->create(['width' => 100, 'height' => 100]);
    $original = $storage->store($project, AssetKind::Original, fakePng(), 'png', [], 100, 100);
    $export = $storage->store($project, AssetKind::Export, fakePng(), 'png', [], 100, 100);

    $this->get("/api/v1/exports/{$original->id}")->assertNotFound();

    $project->update(['last_activity_at' => now()->subHours(25)]);
    $this->get("/api/v1/exports/{$export->id}")->assertNotFound();
});
