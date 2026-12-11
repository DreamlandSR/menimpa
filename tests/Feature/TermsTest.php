<?php

use App\Models\AppSetting;
use App\Services\Terms\TermsAcceptance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Route uji di grup web (sama seperti route API asli) untuk memeriksa middleware & format galat.
    Route::middleware('web')->post('/api/v1/_uji', fn () => response()->json(['ok' => true]));
    Route::middleware('web')->get('/api/v1/_uji-galat', fn () => throw new RuntimeException('rahasia-internal C:\\path'));
});

it('mengalihkan halaman ke /ketentuan sebelum ketentuan disetujui dan mengingat tujuan', function () {
    $this->get('/?tab=baru')
        ->assertRedirect('/ketentuan')
        ->assertSessionHas('url.intended', '/?tab=baru');
});

it('menampilkan halaman ketentuan tanpa persetujuan, dengan placeholder retensi terisi', function () {
    $this->withSession(['url.intended' => '/?tab=baru'])
        ->get('/ketentuan')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Terms')
            ->where('accepted', false)
            ->where('needsReaccept', false)
            ->where('currentVersion', 1)
            ->where('redirectTo', '/?tab=baru')
            ->where('terms.summary.points.2', fn (string $text) => str_contains($text, '24 jam'))
            ->has('terms.sections', 5)
        );
});

it('memuat larangan, label & metadata, dan privasi (9router hanya atas izin) di ketentuan', function () {
    $terms = __('terms', ['hours' => '24']);
    $text = json_encode($terms, JSON_UNESCAPED_UNICODE);

    expect(collect($terms['sections'])->pluck('id')->all())
        ->toBe(['tujuan', 'larangan', 'label-metadata', 'privasi', 'tanggung-jawab'])
        ->and($text)->toContain('hoaks')
        ->toContain('tokoh nyata')
        ->toContain('melanggar hukum')
        ->toContain('metadata')
        ->toContain('9router')
        ->toContain('setelah Anda menyetujuinya per jenis fitur')
        ->not->toContain(':hours');
});

it('menolak API dengan 403 terms_not_accepted sebelum persetujuan', function () {
    $this->postJson('/api/v1/_uji')
        ->assertForbidden()
        ->assertExactJson(['error' => [
            'code' => 'terms_not_accepted',
            'message' => 'Setujui ketentuan penggunaan terlebih dahulu.',
        ]]);
});

it('tetap menyediakan /up tanpa persetujuan', function () {
    $this->get('/up')->assertOk();
});

it('menyimpan persetujuan beserta versi dan waktu, lalu membuka akses', function () {
    $this->freezeTime();

    $this->postJson('/api/v1/terms/accept', ['version' => 1, 'agree' => true])->assertNoContent();

    expect(AppSetting::get(TermsAcceptance::VERSION_KEY))->toBe(1)
        ->and(AppSetting::get(TermsAcceptance::AT_KEY))->toBe(now()->toIso8601String());
    $this->get('/')->assertOk();
    $this->postJson('/api/v1/_uji')->assertOk();
    $this->get('/ketentuan')->assertInertia(fn (Assert $page) => $page
        ->where('accepted', true)
        ->where('acceptedAt', now()->toIso8601String()));
});

it('menolak persetujuan tidak sah dengan format galat API', function (array $payload, string $field) {
    $this->postJson('/api/v1/terms/accept', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonStructure(['error' => ['code', 'message', 'fields' => [$field]]]);

    expect(AppSetting::get(TermsAcceptance::VERSION_KEY))->toBeNull();
})->with([
    'tidak dicentang' => [['version' => 1, 'agree' => false], 'agree'],
    'tanpa agree' => [['version' => 1], 'agree'],
    'versi lain' => [['version' => 99, 'agree' => true], 'version'],
    'tanpa versi' => [['agree' => true], 'version'],
]);

it('meminta persetujuan ulang saat versi ketentuan naik', function () {
    acceptTerms();
    config(['menimpa.terms_version' => 2]);

    $this->get('/')->assertRedirect('/ketentuan');
    $this->postJson('/api/v1/_uji')->assertForbidden();
    $this->get('/ketentuan')->assertInertia(fn (Assert $page) => $page
        ->where('accepted', false)
        ->where('needsReaccept', true)
        ->where('currentVersion', 2));
    $this->postJson('/api/v1/terms/accept', ['version' => 1, 'agree' => true])->assertUnprocessable();
    $this->postJson('/api/v1/terms/accept', ['version' => 2, 'agree' => true])->assertNoContent();
    $this->get('/')->assertOk();
});

it('hanya mengarahkan kembali ke path lokal (bukan open redirect)', function (string $intended, string $expected) {
    $this->withSession(['url.intended' => $intended])
        ->get('/ketentuan')
        ->assertInertia(fn (Assert $page) => $page->where('redirectTo', $expected));
})->with([
    'path lokal' => ['/proyek/abc?x=1', '/proyek/abc?x=1'],
    'protokol relatif' => ['//jahat.example/x', '/x'],
    'backslash' => ['/\\jahat.example', '/'],
    'URL penuh' => ['https://jahat.example/curi', '/curi'],
    'halaman ketentuan' => ['/ketentuan', '/'],
]);

it('mewajibkan kenaikan versi bila isi ketentuan berubah', function () {
    // Sidik jari isi ketentuan per versi. Mengubah lang/id/terms.php: naikkan MENIMPA_TERMS_VERSION
    // (config/menimpa.php) lalu tambahkan sidik jari baru di sini.
    $fingerprints = [
        1 => '8ee4a92e13459716da95815d8a642f558bfc903c90dd7bb4352d717a8e26f161',
    ];

    $actual = hash('sha256', (string) json_encode(__('terms'), JSON_UNESCAPED_UNICODE));
    $version = config('menimpa.terms_version');

    expect($fingerprints)->toHaveKey($version)
        ->and($actual)->toBe($fingerprints[$version], 'Isi ketentuan berubah: naikkan versi ketentuan.');
});

it('mengembalikan 404 API dalam format galat standar', function () {
    $this->getJson('/api/v1/tidak-ada')
        ->assertNotFound()
        ->assertExactJson(['error' => ['code' => 'not_found', 'message' => 'Data tidak ditemukan.']]);
});

it('menyembunyikan rincian exception di respons API', function () {
    acceptTerms();

    $response = $this->getJson('/api/v1/_uji-galat');

    $response->assertStatus(500)->assertJsonPath('error.code', 'server_error');
    expect($response->getContent())->not->toContain('rahasia-internal')->not->toContain('C:\\\\path');
});
