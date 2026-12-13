<?php

use App\Domain\Document\DefaultDocument;
use App\Domain\Document\DocumentValidator;
use App\Models\Asset;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

/** Asset id yang dipakai tests/fixtures/document/valid-full.json. */
const FIXTURE_ASSET_IDS = [
    '01jf0000000000000000000001',
    '01jf0000000000000000000002',
    '01jf0000000000000000000003',
    '01jf0000000000000000000004',
    '01jf0000000000000000000005',
    '01jf0000000000000000000006',
    '01jf0000000000000000000007',
    '01jf0000000000000000000008',
];

beforeEach(function () {
    $this->validator = new DocumentValidator;
    $this->project = Project::factory()->create(['height' => 1080]);
    foreach (FIXTURE_ASSET_IDS as $id) {
        Asset::factory()->for($this->project)->create(['id' => $id]);
    }
});

/**
 * @param  array<string, mixed>  $document
 * @return array<string, list<string>>
 */
function documentErrors(DocumentValidator $validator, array $document, Project $project, ?array $previous = null): array
{
    try {
        $validator->validate($document, $project, $previous);
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

it('menerima fixture valid bersama TS', function (string $name) {
    $document = jsonFixture("document/{$name}.json");

    expect($this->validator->validate($document, $this->project))->toBe($document);
})->with(['valid-minimal', 'valid-full']);

it('menerima dokumen bawaan proyek baru, termasuk gambar kecil', function (int $height) {
    $project = Project::factory()->create(['height' => $height]);
    $document = DefaultDocument::forImageHeight($height);

    expect($document['label']['enabled'])->toBeTrue()
        ->and($document['label']['size'] * $height)->toBeGreaterThanOrEqual(10)
        ->and($this->validator->validate($document, $project))->toBe($document);
})->with([1080, 300, 120]);

it('menolak dokumen tidak valid dengan galat di kunci yang tepat', function (Closure $mutate, string $errorKey) {
    $document = jsonFixture('document/valid-full.json');
    $mutate($document);

    expect(documentErrors($this->validator, $document, $this->project))->toHaveKey($errorKey);
})->with([
    'versi skema lain' => [fn (&$d) => $d['schemaVersion'] = 2, 'schemaVersion'],
    'kunci akar tak dikenal' => [fn (&$d) => $d['script'] = 'x', 'document'],
    'kunci lapisan tak dikenal' => [fn (&$d) => $d['textLayers'][0]['onclick'] = 'x', 'textLayers.0'],
    'teks > 500 karakter' => [fn (&$d) => $d['textLayers'][0]['text'] = str_repeat('A', 501), 'textLayers.0.text'],
    'lapisan teks > 50' => [fn (&$d) => $d['textLayers'] = array_fill(0, 51, $d['textLayers'][1]), 'textLayers'],
    'warna tidak valid' => [fn (&$d) => $d['textLayers'][0]['fill'] = 'red', 'textLayers.0.fill'],
    'quad 3 titik' => [fn (&$d) => array_pop($d['textLayers'][0]['quad']), 'textLayers.0.quad'],
    'koordinat di luar rentang' => [fn (&$d) => $d['textLayers'][0]['quad'][0][0] = 99999, 'textLayers.0.quad.0.0'],
    'id lapisan ganda' => [fn (&$d) => $d['textLayers'][1]['id'] = 'tl_atas', 'textLayers.1.id'],
    'id lapisan berbahaya' => [fn (&$d) => $d['textLayers'][0]['id'] = '<script>', 'textLayers.0.id'],
    'boolean bukan strict' => [fn (&$d) => $d['textLayers'][0]['uppercase'] = '1', 'textLayers.0.uppercase'],
    'sumber patch tak dikenal' => [fn (&$d) => $d['patches'][0]['source'] = 'photoshop', 'patches.0.source'],
    'font id dengan path' => [fn (&$d) => $d['textLayers'][0]['font']['id'] = '../anton', 'textLayers.0.font.id'],
    'opasitas label < 30%' => [fn (&$d) => $d['label']['opacity'] = 0.2, 'label.opacity'],
    'ukuran label < 1,5%' => [fn (&$d) => $d['label']['size'] = 0.01, 'label.size'],
    'teks label bebas' => [fn (&$d) => $d['label']['textKey'] = 'asli 100%', 'label.textKey'],
    'label dimatikan lewat simpan' => [fn (&$d) => $d['label']['enabled'] = false, 'label.enabled'],
    'asset tidak ada' => [fn (&$d) => $d['overlays'][0]['assetId'] = '01jf0000000000000000000099', 'overlays.0.assetId'],
    'asset id bukan ULID' => [fn (&$d) => $d['patches'][0]['assetId'] = '../../.env', 'patches.0.assetId'],
    'masker tanpa assetId' => [fn (&$d) => $d['mask'] = ['appliedAssetId' => null], 'mask.assetId'],
    'masker tanpa appliedAssetId' => [fn (&$d) => $d['mask'] = ['assetId' => $d['mask']['assetId']], 'mask.appliedAssetId'],
    'kunci masker tak dikenal' => [fn (&$d) => $d['mask']['path'] = 'x', 'mask'],
    'masker bukan milik proyek' => [fn (&$d) => $d['mask']['appliedAssetId'] = '01jf0000000000000000000099', 'mask.appliedAssetId'],
]);

it('menerima dokumen tanpa masker kuas atau dengan masker null (dokumen lama)', function () {
    $document = jsonFixture('document/valid-full.json');
    $document['mask'] = null;
    expect($this->validator->validate($document, $this->project))->toBe($document);
    unset($document['mask']);
    expect($this->validator->validate($document, $this->project))->toBe($document);
});

it('menolak dokumen yang terlalu besar sebelum validasi rinci', function () {
    $document = jsonFixture('document/valid-full.json');
    $document['textLayers'][0]['regionIds'] = range(1, 200_000);

    expect(documentErrors($this->validator, $document, $this->project))->toHaveKey('document');
});

it('menolak asset milik proyek lain', function () {
    $foreign = Asset::factory()->create();
    $document = jsonFixture('document/valid-full.json');
    Arr::set($document, 'patches.0.assetId', $foreign->id);

    expect(documentErrors($this->validator, $document, $this->project))->toHaveKey('patches.0.assetId');
});

it('menolak label di bawah 10 px pada gambar kecil walau >= 1,5 %', function () {
    $project = Project::factory()->create(['height' => 500]);
    $document = jsonFixture('document/valid-minimal.json');
    $document['label']['size'] = 0.015; // 7,5 px

    expect(documentErrors($this->validator, $document, $project))->toHaveKey('label.size');
});

it('mengizinkan label nonaktif hanya lewat konfirmasi atau bila sebelumnya sudah nonaktif', function () {
    $off = jsonFixture('document/valid-minimal.json');
    $off['label']['enabled'] = false;
    $on = jsonFixture('document/valid-minimal.json');

    expect($this->validator->validate($off, $this->project, $on, allowLabelDisable: true))->toBe($off)
        ->and($this->validator->validate($off, $this->project, $off))->toBe($off)
        ->and(documentErrors($this->validator, $off, $this->project, $on))->toHaveKey('label.enabled')
        ->and(documentErrors($this->validator, $off, $this->project, null))->toHaveKey('label.enabled');
});

it('menolak ULID huruf besar karena Laravel menyimpan huruf kecil', function () {
    $document = jsonFixture('document/valid-full.json');
    $document['patches'][0]['assetId'] = strtoupper($document['patches'][0]['assetId']);

    expect(documentErrors($this->validator, $document, $this->project))->toHaveKey('patches.0.assetId');
});
