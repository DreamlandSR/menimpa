<?php

use App\Enums\RegionGranularity;
use App\Enums\RegionSource;
use App\Models\Project;
use App\Models\TextRegion;
use App\Support\Geometry\Quad;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => acceptTerms());

function regionProject(): Project
{
    return Project::factory()->create(['width' => 400, 'height' => 300]);
}

/** @return list<array{0: int, 1: int}> */
function rect(int $x, int $y, int $w, int $h): array
{
    return [[$x, $y], [$x + $w, $y], [$x + $w, $y + $h], [$x, $y + $h]];
}

function line(Project $project, array $polygon, string $text, int $order, RegionSource $source = RegionSource::Ocr): TextRegion
{
    return TextRegion::factory()->for($project)->create([
        'source' => $source,
        'granularity' => RegionGranularity::Line,
        'polygon' => $polygon,
        'ocr_text' => $text,
        'sort_order' => $order,
    ]);
}

it('menambah area manual: poligon dibulatkan, teks lama opsional, urutan di akhir', function () {
    $project = regionProject();
    line($project, rect(10, 10, 100, 20), 'OCR', 5);

    $response = $this->postJson("/api/v1/projects/{$project->id}/regions", [
        'polygon' => [[20.04, 30], [120, 32.26], [118, 62], [18, 60]],
        'text' => '  TEKS KECIL  ',
    ])->assertCreated();

    $region = TextRegion::query()->findOrFail($response->json('region_id'));
    expect($region->source)->toBe(RegionSource::Manual)
        ->and($region->granularity)->toBe(RegionGranularity::Line)
        ->and($region->polygon)->toBe([[20, 30], [120, 32.3], [118, 62], [18, 60]])
        ->and($region->ocr_text)->toBe('TEKS KECIL')
        ->and($region->ocr_score)->toBeNull()
        ->and($region->sort_order)->toBe(6);
    $response->assertJsonCount(2, 'regions')->assertJsonPath('regions.1.source', 'manual');
});

it('menolak poligon yang tidak valid', function (array $polygon, string $message) {
    $project = regionProject();

    $response = $this->postJson("/api/v1/projects/{$project->id}/regions", ['polygon' => $polygon])->assertUnprocessable();
    // galat bisa pada `polygon` atau titik tertentu (`polygon.1.0`); pesannya tetap satu dan jelas
    expect(array_keys($response->json('error.fields')))->each->toStartWith('polygon')
        ->and($response->json('error.message'))->toContain($message);
    expect(TextRegion::query()->count())->toBe(0);
})->with([
    'tiga titik' => [[[0, 0], [10, 0], [10, 10]], 'Area harus terdiri'],
    'lima titik' => [[[0, 0], [10, 0], [10, 10], [0, 10], [5, 5]], 'Area harus terdiri'],
    'titik bukan angka' => [[[0, 0], ['a', 0], [10, 10], [0, 10]], 'Area harus terdiri'],
    'titik 3 koordinat' => [[[0, 0, 1], [10, 0], [10, 10], [0, 10]], 'Area harus terdiri'],
    'objek, bukan daftar' => [['a' => [0, 0], 'b' => [10, 0], 'c' => [10, 10], 'd' => [0, 10]], 'Area harus terdiri'],
    'keluar kanan' => [rect(350, 10, 60, 20), 'di dalam gambar'],
    'negatif' => [rect(-1, 10, 60, 20), 'di dalam gambar'],
    'keluar bawah' => [rect(10, 290, 60, 20), 'di dalam gambar'],
    'garis' => [[[0, 0], [100, 0], [100, 0], [0, 0]], 'terlalu kecil'],
    'terlalu kecil' => [rect(5, 5, 3, 3), 'terlalu kecil'],
    'bersilangan' => [[[0, 0], [100, 50], [100, 0], [0, 50]], 'bersilangan'],
]);

it('poligon tepat di tepi gambar diterima', function () {
    $project = regionProject();

    $this->postJson("/api/v1/projects/{$project->id}/regions", ['polygon' => rect(0, 0, 400, 300)])->assertCreated();
});

it('mengubah titik sudut membuang kata OCR baris itu; mengubah teks saja tidak', function () {
    $project = regionProject();
    $line = line($project, rect(10, 10, 100, 20), 'HALO', 0);
    TextRegion::factory()->for($project)->create(['granularity' => RegionGranularity::Word, 'parent_id' => $line->id, 'polygon' => rect(10, 10, 40, 20)]);

    $this->patchJson("/api/v1/projects/{$project->id}/regions/{$line->id}", ['text' => 'HALO DUNIA'])
        ->assertOk()->assertJsonCount(2, 'regions');
    expect($line->fresh()->ocr_text)->toBe('HALO DUNIA');

    $this->patchJson("/api/v1/projects/{$project->id}/regions/{$line->id}", ['polygon' => rect(12, 10, 100, 22)])
        ->assertOk()->assertJsonCount(1, 'regions')->assertJsonPath('regions.0.polygon', rect(12, 10, 100, 22));

    $this->patchJson("/api/v1/projects/{$project->id}/regions/{$line->id}", ['text' => ''])->assertOk();
    expect($line->fresh()->ocr_text)->toBeNull();
});

it('PATCH tanpa perubahan, poligon di luar gambar, atau titik kata ditolak', function () {
    $project = regionProject();
    $line = line($project, rect(10, 10, 100, 20), 'HALO', 0);
    $word = TextRegion::factory()->for($project)->create(['granularity' => RegionGranularity::Word, 'parent_id' => $line->id, 'polygon' => rect(10, 10, 40, 20)]);

    $this->patchJson("/api/v1/projects/{$project->id}/regions/{$line->id}", [])->assertUnprocessable();
    $this->patchJson("/api/v1/projects/{$project->id}/regions/{$line->id}", ['polygon' => rect(10, 10, 500, 20)])
        ->assertJsonValidationErrors(['polygon' => 'di dalam gambar'], 'error.fields');
    $this->patchJson("/api/v1/projects/{$project->id}/regions/{$word->id}", ['polygon' => rect(10, 10, 50, 20)])
        ->assertJsonValidationErrors(['polygon' => 'Titik sudut kata'], 'error.fields');
    $this->patchJson("/api/v1/projects/{$project->id}/regions/{$word->id}", ['text' => 'HAI'])->assertOk();
});

it('menghapus area beserta kata-katanya', function () {
    $project = regionProject();
    $line = line($project, rect(10, 10, 100, 20), 'HALO', 0);
    TextRegion::factory()->for($project)->create(['granularity' => RegionGranularity::Word, 'parent_id' => $line->id]);

    $this->deleteJson("/api/v1/projects/{$project->id}/regions/{$line->id}")->assertOk()->assertJsonPath('regions', []);
    expect(TextRegion::query()->count())->toBe(0);
});

it('menggabung baris menjadi blok lalu memisahnya kembali', function () {
    $project = regionProject();
    $a = line($project, rect(50, 20, 200, 30), 'BARIS SATU', 0);
    $b = line($project, rect(60, 60, 180, 30), 'BARIS DUA', 3, RegionSource::Manual);
    TextRegion::factory()->for($project)->create(['granularity' => RegionGranularity::Word, 'parent_id' => $a->id, 'sort_order' => 1]);

    $response = $this->postJson("/api/v1/projects/{$project->id}/regions/merge", ['region_ids' => [$b->id, $a->id]])->assertCreated();

    $block = TextRegion::query()->findOrFail($response->json('region_id'));
    expect($block->granularity)->toBe(RegionGranularity::Block)
        ->and($block->source)->toBe(RegionSource::Manual)
        ->and($block->ocr_text)->toBe("BARIS SATU\nBARIS DUA")
        ->and($block->polygon)->toBe([[50, 20], [250, 20], [250, 90], [50, 90]])
        ->and($block->sort_order)->toBe(0)
        ->and($a->fresh()->parent_id)->toBe($block->id)
        ->and($b->fresh()->parent_id)->toBe($block->id);

    // anggota blok tidak bisa digabung lagi sendiri-sendiri
    $this->postJson("/api/v1/projects/{$project->id}/regions/merge", ['region_ids' => [$a->id, $b->id]])
        ->assertJsonValidationErrors(['region_ids' => 'belum tergabung'], 'error.fields');

    $this->postJson("/api/v1/projects/{$project->id}/regions/{$block->id}/split")
        ->assertOk()
        ->assertJsonPath('region_ids', [$a->id, $b->id]);
    expect(TextRegion::query()->whereKey($block->id)->exists())->toBeFalse()
        ->and($a->fresh()->parent_id)->toBeNull()
        ->and(TextRegion::query()->count())->toBe(3); // dua baris + kata tetap ada
});

it('menggabung blok dengan baris lain meratakan anggotanya ke blok baru', function () {
    $project = regionProject();
    [$a, $b, $c] = [line($project, rect(10, 10, 50, 20), 'A', 0), line($project, rect(10, 40, 50, 20), 'B', 1), line($project, rect(10, 70, 50, 20), 'C', 2)];
    $first = $this->postJson("/api/v1/projects/{$project->id}/regions/merge", ['region_ids' => [$a->id, $b->id]])->json('region_id');

    $second = $this->postJson("/api/v1/projects/{$project->id}/regions/merge", ['region_ids' => [$first, $c->id]])->assertCreated()->json('region_id');

    expect(TextRegion::query()->whereKey($first)->exists())->toBeFalse()
        ->and(TextRegion::query()->where('parent_id', $second)->pluck('id')->sort()->values()->all())->toBe([$a->id, $b->id, $c->id])
        ->and(TextRegion::query()->findOrFail($second)->ocr_text)->toBe("A\nB\nC");
});

it('merge menolak kata, satu area, id ganda, atau area proyek lain', function () {
    $project = regionProject();
    $a = line($project, rect(10, 10, 50, 20), 'A', 0);
    $word = TextRegion::factory()->for($project)->create(['granularity' => RegionGranularity::Word, 'parent_id' => $a->id]);
    $other = line(regionProject(), rect(10, 10, 50, 20), 'X', 0);

    foreach ([[$a->id], [$a->id, $a->id], [$a->id, $word->id], [$a->id, $other->id], [$a->id, 999999]] as $ids) {
        $this->postJson("/api/v1/projects/{$project->id}/regions/merge", ['region_ids' => $ids])->assertUnprocessable();
    }
    expect(TextRegion::query()->where('granularity', RegionGranularity::Block)->count())->toBe(0);
});

it('split hanya untuk blok', function () {
    $project = regionProject();
    $a = line($project, rect(10, 10, 50, 20), 'A', 0);

    $this->postJson("/api/v1/projects/{$project->id}/regions/{$a->id}/split")
        ->assertJsonValidationErrors(['region' => 'Hanya blok'], 'error.fields');
});

it('area proyek lain → 404; proyek kedaluwarsa → 404', function () {
    $project = regionProject();
    $other = line(regionProject(), rect(10, 10, 50, 20), 'X', 0);
    $expired = Project::factory()->expired()->create();

    $this->patchJson("/api/v1/projects/{$project->id}/regions/{$other->id}", ['text' => 'y'])->assertNotFound();
    $this->deleteJson("/api/v1/projects/{$project->id}/regions/{$other->id}")->assertNotFound();
    $this->postJson("/api/v1/projects/{$project->id}/regions/{$other->id}/split")->assertNotFound();
    $this->postJson("/api/v1/projects/{$expired->id}/regions", ['polygon' => rect(0, 0, 10, 10)])->assertNotFound();
    expect($other->fresh()->ocr_text)->toBe('X');
});

it('teks lama dibatasi panjangnya', function () {
    $project = regionProject();

    $this->postJson("/api/v1/projects/{$project->id}/regions", ['polygon' => rect(0, 0, 50, 20), 'text' => str_repeat('a', 501)])
        ->assertJsonValidationErrors('text', 'error.fields');
});

it('Quad::minAreaRect mengikuti kemiringan baris', function () {
    // dua baris miring 30°
    $rot = function (array $pts): array {
        $c = cos(deg2rad(30));
        $s = sin(deg2rad(30));

        return array_map(fn ($p) => [200 + $p[0] * $c - $p[1] * $s, 50 + $p[0] * $s + $p[1] * $c], $pts);
    };
    $points = [...$rot(rect(0, 0, 100, 20)), ...$rot(rect(0, 30, 100, 20))];

    $box = Quad::minAreaRect($points, 1000, 1000);
    expect(abs(Quad::signedArea($box)))->toEqualWithDelta(100 * 50, 5)
        ->and(Quad::problem($box, 1000, 1000))->toBeNull();
});
