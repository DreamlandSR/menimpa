<?php

use App\Enums\FontCategory;
use App\Models\Font;
use App\Services\Fonts\FontLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

/**
 * Pustaka font kecil di folder sementara: Anton (Impact) & Tinos (Times New Roman), berkas asli dari fonts/.
 *
 * @param  callable(array<string, mixed>): array<string, mixed>|null  $change
 * @return array<string, mixed> manifest yang ditulis
 */
function fontLibraryFixture(?callable $change = null): array
{
    $repo = base_path('fonts');
    $real = json_decode((string) file_get_contents($repo.'/manifest.json'), true);
    $dir = storage_path('framework/testing/fonts-'.getmypid());
    File::deleteDirectory($dir);
    $fonts = array_values(array_filter($real['fonts'], fn ($f) => in_array($f['id'], ['anton-regular', 'tinos-regular'], true)));
    foreach ($fonts as $f) {
        foreach (['file', 'license_file'] as $key) {
            File::ensureDirectoryExists(dirname($dir.'/'.$f[$key]));
            File::copy($repo.'/'.$f[$key], $dir.'/'.$f[$key]);
        }
    }
    $manifest = [
        'version' => 1,
        'source' => $real['source'],
        'aliases' => ['Impact' => ['anton-regular'], 'Times New Roman' => ['tinos-regular']],
        'fonts' => $fonts,
    ];
    if ($change !== null) {
        $manifest = $change($manifest);
    }
    File::put($dir.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    config(['menimpa.fonts_dir' => $dir]);

    return $manifest;
}

uses(RefreshDatabase::class);

afterEach(fn () => File::deleteDirectory(storage_path('framework/testing/fonts-'.getmypid())));

// ------------------------------------------------------------------ sinkronisasi

it('menyinkronkan seluruh pustaka bundel di repo tanpa entri yang dilewati, idempoten', function () {
    $count = count(json_decode((string) file_get_contents(base_path('fonts/manifest.json')), true)['fonts']);

    $this->artisan('menimpa:fonts-sync')
        ->expectsOutputToContain("{$count} baru, 0 diperbarui, 0 tetap, 0 dihapus, 0 dilewati")
        ->assertSuccessful();
    $this->artisan('menimpa:fonts-sync')
        ->expectsOutputToContain("0 baru, 0 diperbarui, {$count} tetap, 0 dihapus, 0 dilewati")
        ->assertSuccessful();

    $anton = Font::query()->findOrFail('anton-regular');
    expect($anton->category)->toBe(FontCategory::Display)
        ->and($anton->alias_of)->toBe(['Impact'])
        ->and($anton->license)->toBe('OFL-1.1')
        ->and($anton->sha256)->toHaveLength(64)
        ->and(Font::query()->findOrFail('oswald-regular')->axes)->toEqual(['wght' => [200.0, 700.0]])
        ->and(Font::query()->distinct()->pluck('license')->sort()->values()->all())
        ->toBe(['Apache-2.0', 'OFL-1.1', 'UFL-1.0']);
});

it('mempertahankan enabled & fitur, mereset fitur bila berkas berubah, dan menghapus font yang hilang', function () {
    fontLibraryFixture();
    $this->artisan('menimpa:fonts-sync')->assertSuccessful();
    Font::query()->whereKey('anton-regular')->update(['enabled' => false, 'features' => json_encode(['x' => 1])]);
    Font::query()->whereKey('tinos-regular')->update(['features' => json_encode(['y' => 2])]);
    Font::factory()->create(['id' => 'lama-regular']);

    fontLibraryFixture(function (array $m) {
        $m['fonts'][1]['sha256'] = str_repeat('a', 64); // tinos "berubah"
        $m['fonts'][0]['version'] = '9.9';

        return $m;
    });
    $this->artisan('menimpa:fonts-sync')
        ->expectsOutputToContain('0 baru, 2 diperbarui, 0 tetap, 1 dihapus, 0 dilewati')
        ->assertSuccessful();

    $anton = Font::query()->findOrFail('anton-regular');
    expect($anton->enabled)->toBeFalse()
        ->and($anton->features)->toBe(['x' => 1])
        ->and($anton->version)->toBe('9.9')
        ->and(Font::query()->findOrFail('tinos-regular')->features)->toBeNull()
        ->and(Font::query()->find('lama-regular'))->toBeNull();
});

it('melewati entri yang tidak aman atau berlisensi lain dan gagal', function (Closure $change, string $problem) {
    fontLibraryFixture(function (array $m) use ($change) {
        $m['fonts'][0] = $change($m['fonts'][0]);

        return $m;
    });

    $this->artisan('menimpa:fonts-sync')
        ->expectsOutputToContain($problem)
        ->expectsOutputToContain('1 baru')
        ->assertFailed();
    expect(Font::query()->pluck('id')->all())->toBe(['tinos-regular']);
})->with([
    'lisensi proprietary' => [fn ($f) => [...$f, 'license' => 'Proprietary'], 'lisensi di luar daftar izin'],
    'path keluar folder' => [fn ($f) => [...$f, 'file' => 'files/../../.env'], 'path berkas tidak valid'],
    'berkas hilang' => [fn ($f) => [...$f, 'file' => 'files/anton/tidak-ada.ttf'], 'berkas font tidak ada'],
    'lisensi hilang' => [fn ($f) => [...$f, 'license_file' => 'licenses/anton/LAIN.txt'], 'berkas lisensi tidak ada'],
    'id tidak valid' => [fn ($f) => [...$f, 'id' => 'Anton Regular'], 'id tidak valid'],
    'kategori asing' => [fn ($f) => [...$f, 'category' => 'fancy'], 'kategori tidak dikenal'],
    'bobot salah' => [fn ($f) => [...$f, 'weight' => 0], 'weight tidak valid'],
]);

it('dry-run tidak menyimpan apa pun', function () {
    fontLibraryFixture();

    $this->artisan('menimpa:fonts-sync', ['--dry-run' => true])
        ->expectsOutputToContain('Akan disinkronkan: 2 baru')
        ->assertSuccessful();
    expect(Font::query()->count())->toBe(0);
});

it('gagal dengan pesan jelas bila manifest tidak ada atau rusak', function () {
    config(['menimpa.fonts_dir' => storage_path('framework/testing/tidak-ada')]);
    $this->artisan('menimpa:fonts-sync')->expectsOutputToContain('Manifest font tidak ditemukan')->assertFailed();

    fontLibraryFixture();
    File::put(config('menimpa.fonts_dir').'/manifest.json', '{rusak');
    $this->artisan('menimpa:fonts-sync')->expectsOutputToContain('Manifest font tidak valid')->assertFailed();
});

// ------------------------------------------------------------------ API

function syncedFontLibrary(): void
{
    fontLibraryFixture();
    app(FontLibrary::class)->sync();
}

it('mendaftar font aktif beserta padanan dan URL berversi', function () {
    acceptTerms();
    syncedFontLibrary();

    $response = $this->getJson('/api/v1/fonts')->assertOk();

    expect($response->json('fonts.*.id'))->toBe(['anton-regular', 'tinos-regular'])
        ->and($response->json('aliases'))->toBe(['Impact' => ['anton-regular'], 'Times New Roman' => ['tinos-regular']])
        ->and($response->json('categories'))->toBe(FontCategory::values())
        ->and($response->json('fonts.0'))->toMatchArray([
            'family' => 'Anton',
            'style' => 'Regular',
            'weight' => 400,
            'italic' => false,
            'category' => 'display',
            'license' => 'OFL-1.1',
            'alias_of' => ['Impact'],
            'latin_ext' => true,
        ])
        ->and($response->json('fonts.0.url'))->toEndWith('/api/v1/fonts/anton-regular/file?v=a4ba3a92350e');
});

it('menyaring font dengan q (nama atau padanan) dan kategori', function (array $query, array $ids) {
    acceptTerms();
    syncedFontLibrary();

    $response = $this->getJson('/api/v1/fonts?'.http_build_query($query))->assertOk();

    expect($response->json('fonts.*.id'))->toBe($ids);
})->with([
    'padanan Impact' => [['q' => 'impact'], ['anton-regular']],
    'nama keluarga' => [['q' => 'TIN'], ['tinos-regular']],
    'kategori serif' => [['category' => 'serif'], ['tinos-regular']],
    'q + kategori tak cocok' => [['q' => 'anton', 'category' => 'serif'], []],
]);

it('menyembunyikan font nonaktif dan memvalidasi parameter', function () {
    acceptTerms();
    syncedFontLibrary();
    Font::query()->whereKey('tinos-regular')->update(['enabled' => false]);

    $response = $this->getJson('/api/v1/fonts')->assertOk();
    expect($response->json('fonts.*.id'))->toBe(['anton-regular'])
        ->and($response->json('aliases'))->toBe(['Impact' => ['anton-regular']]);

    $this->getJson('/api/v1/fonts?category=fancy')->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
    $this->getJson('/api/v1/fonts?q='.str_repeat('a', 61))->assertUnprocessable();
});

it('menyajikan berkas font dengan cache panjang hanya untuk URL berversi, tanpa perlu persetujuan', function () {
    syncedFontLibrary();
    $sha = Font::query()->findOrFail('anton-regular')->sha256;

    $versioned = $this->get('/api/v1/fonts/anton-regular/file?v='.substr($sha, 0, 12))->assertOk();
    expect($versioned->headers->get('Content-Type'))->toBe('font/ttf')
        ->and($versioned->headers->get('Cache-Control'))->toContain('max-age=31536000')
        ->and($versioned->headers->get('Cache-Control'))->toContain('immutable')
        ->and($versioned->headers->get('ETag'))->toBe('"'.$sha.'"')
        ->and(hash_file('sha256', $versioned->baseResponse->getFile()->getPathname()))->toBe($sha);

    $plain = $this->get('/api/v1/fonts/anton-regular/file')->assertOk();
    expect($plain->headers->get('Cache-Control'))->not->toContain('immutable');
});

it('menolak berkas font nonaktif, tak dikenal, atau di luar folder pustaka', function () {
    syncedFontLibrary();
    Font::query()->whereKey('tinos-regular')->update(['enabled' => false]);
    Font::factory()->create(['id' => 'jahat-regular', 'file' => '../.env']);

    $this->get('/api/v1/fonts/tinos-regular/file')->assertNotFound();
    $this->get('/api/v1/fonts/tidak-ada/file')->assertNotFound();
    $this->get('/api/v1/fonts/jahat-regular/file')->assertNotFound();
    $this->get('/api/v1/fonts/ANTON/file')->assertNotFound();
});

it('API daftar font tetap butuh persetujuan ketentuan', function () {
    syncedFontLibrary();

    $this->getJson('/api/v1/fonts')->assertForbidden()->assertJsonPath('error.code', 'terms_not_accepted');
});

// ------------------------------------------------------------------ halaman

it('halaman Pustaka font memuat font, padanan, dan teks UI', function () {
    acceptTerms();
    syncedFontLibrary();

    $this->get('/font')->assertOk()->assertInertia(fn ($page) => $page
        ->component('Fonts')
        ->has('fonts', 2)
        ->where('fonts.0.id', 'anton-regular')
        ->where('aliases.Impact', ['anton-regular'])
        ->where('strings.title', 'Pustaka font')
        ->has('categories', 5));
});

it('halaman Pustaka font memberi petunjuk bila font belum disinkronkan', function () {
    acceptTerms();

    $this->get('/font')->assertOk()->assertInertia(fn ($page) => $page
        ->component('Fonts')
        ->has('fonts', 0)
        ->where('strings.not_synced', fn ($s) => str_contains($s, 'menimpa:fonts-sync')));
});
