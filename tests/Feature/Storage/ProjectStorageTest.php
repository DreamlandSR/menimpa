<?php

use App\Enums\AssetKind;
use App\Models\Asset;
use App\Models\Project;
use App\Services\Storage\ProjectStorage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->storage = app(ProjectStorage::class);
    $this->project = Project::factory()->create();
});

it('menyimpan berkas di projects/<proyek>/<asset>.<ext> dengan checksum dan dimensi', function () {
    $png = tinyPng(4, 3);

    $asset = $this->storage->store($this->project, AssetKind::Original, $png, 'png', ['source' => 'upload']);

    expect($asset->path)->toBe("projects/{$this->project->id}/{$asset->id}.png")
        ->and($asset->mime)->toBe('image/png')
        ->and($asset->bytes)->toBe(strlen($png))
        ->and($asset->sha256)->toBe(hash('sha256', $png))
        ->and([$asset->width, $asset->height])->toBe([4, 3])
        ->and($asset->meta)->toBe(['source' => 'upload'])
        ->and($this->storage->read($asset))->toBe($png);
    Storage::disk('local')->assertExists($asset->path);
});

it('menolak ekstensi yang tidak diizinkan', function (string $ext) {
    $this->storage->store($this->project, AssetKind::Patch, 'x', $ext);
})->with(['php', 'html', 'svg', '../png', ''])->throws(InvalidArgumentException::class);

it('menolak isi yang tidak sesuai dengan jenis gambar', function () {
    $this->storage->store($this->project, AssetKind::Patch, '<?php echo 1;', 'png');
})->throws(InvalidArgumentException::class, 'Isi berkas tidak sesuai');

it('menyimpan JSON tanpa pemeriksaan gambar', function () {
    $asset = $this->storage->store($this->project, AssetKind::Mask, '{"a":1}', 'json');

    expect($asset->mime)->toBe('application/json')
        ->and($asset->width)->toBeNull();
});

it('hanya menemukan asset milik proyek yang diminta', function () {
    $own = $this->storage->store($this->project, AssetKind::Patch, tinyPng(), 'png');
    $other = $this->storage->store(Project::factory()->create(), AssetKind::Patch, tinyPng(), 'png');

    expect($this->storage->find($this->project, $own->id)->is($own))->toBeTrue()
        ->and($this->storage->find($this->project, strtoupper($own->id))->is($own))->toBeTrue()
        ->and(fn () => $this->storage->find($this->project, $other->id))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $this->storage->find($this->project, '../../.env'))->toThrow(ModelNotFoundException::class);
});

it('menolak membaca asset yang path-nya dimanipulasi di database', function (string $path) {
    $asset = $this->storage->store($this->project, AssetKind::Patch, tinyPng(), 'png');
    Asset::query()->whereKey($asset->id)->update(['path' => $path]);

    $this->storage->read($asset->fresh());
})->with([
    'keluar folder' => ['../../.env'],
    'proyek lain' => ['projects/01jf0000000000000000000009/01jf0000000000000000000008.png'],
    'ekstensi lain' => ['projects/x/y.php'],
])->throws(RuntimeException::class, 'Path asset tidak valid');

it('menghapus berkas dan barisnya', function () {
    $asset = $this->storage->store($this->project, AssetKind::Patch, tinyPng(), 'png');

    $this->storage->delete($asset);

    Storage::disk('local')->assertMissing($asset->path);
    expect(Asset::query()->find($asset->id))->toBeNull();
});

it('menghapus seluruh folder berkas proyek tanpa menyentuh proyek lain', function () {
    $a = $this->storage->store($this->project, AssetKind::Patch, tinyPng(), 'png');
    $b = $this->storage->store($other = Project::factory()->create(), AssetKind::Patch, tinyPng(), 'png');

    $this->storage->deleteProjectFiles($this->project);

    Storage::disk('local')->assertMissing($a->path);
    Storage::disk('local')->assertExists($b->path);
    expect(Storage::disk('local')->directories('projects'))->toBe(["projects/{$other->id}"]);
});

it('tidak meninggalkan berkas yatim bila penyimpanan baris gagal', function () {
    $unsaved = Project::factory()->make(['id' => '01jf00000000000000000000ZZ']);

    expect(fn () => $this->storage->store($unsaved, AssetKind::Patch, tinyPng(), 'png'))->toThrow(Exception::class);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});
