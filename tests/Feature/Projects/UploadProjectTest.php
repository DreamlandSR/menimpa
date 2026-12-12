<?php

use App\Enums\AssetKind;
use App\Models\AppSetting;
use App\Models\Asset;
use App\Models\Project;
use App\Models\ProjectRevision;
use App\Services\Storage\ProjectStorage;
use App\Services\Vision\VisionClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

const VISION_NORMALIZE = 'http://vision.test/v1/image/normalize';

beforeEach(function () {
    Http::preventStrayRequests(); // tidak boleh ada permintaan sungguhan ke jaringan
    acceptTerms();
    AppSetting::put('detect.auto', false); // deteksi otomatis diuji di DetectTextTest
    Storage::fake('local');
    config([
        'services.vision.url' => 'http://vision.test',
        'services.vision.token' => 'token-uji',
        'menimpa.retention_hours' => 24,
    ]);
});

function jpegBytes(): string
{
    $image = imagecreatetruecolor(8, 6);
    ob_start();
    imagejpeg($image);

    return (string) ob_get_clean();
}

function webpBytes(): string
{
    // Header RIFF....WEBP cukup untuk pemeriksaan magic bytes; dekode sebenarnya di vision (dipalsukan).
    return 'RIFF'.pack('V', 26).'WEBPVP8L'.str_repeat("\0", 18);
}

function upload(string $contents, string $name = 'meme.jpg', string $mime = 'image/jpeg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $contents)->mimeType($mime);
}

function fakeVisionOk(int $width = 1920, int $height = 1080): void
{
    Http::fake([VISION_NORMALIZE => Http::response(tinyPng($width, $height), 200, [
        'Content-Type' => 'image/png',
        'X-Result' => json_encode([
            'width' => $width, 'height' => $height, 'source_format' => 'JPEG',
            'removed_exif' => true, 'removed_gps' => true, 'exif_orientation' => 6, 'duration_ms' => 120,
        ]),
    ])]);
}

it('membuat proyek dari gambar: aset asli PNG bersih, revisi awal berlabel, kedaluwarsa 24 jam', function () {
    $this->freezeSecond();
    fakeVisionOk(64, 36);

    $response = $this->post('/api/v1/projects', ['image' => upload(jpegBytes())], ['Accept' => 'application/json']);

    $response->assertCreated()
        ->assertJsonStructure(['project' => ['id', 'width', 'height', 'expires_at', 'editor_url'],
            'timings' => ['validate_ms', 'normalize_ms', 'store_ms', 'total_ms']])
        ->assertHeader('Server-Timing');

    $project = Project::sole();
    $original = Asset::sole();
    expect($response->json('project.editor_url'))->toBe("/proyek/{$project->id}")
        ->and([$project->width, $project->height])->toBe([64, 36])
        ->and($project->original_asset_id)->toBe($original->id)
        ->and($project->current_revision)->toBe(1)
        ->and($project->expires_at->equalTo(now()->addHours(24)))->toBeTrue()
        ->and($project->last_activity_at->equalTo(now()))->toBeTrue()
        ->and($original->kind)->toBe(AssetKind::Original)
        ->and($original->mime)->toBe('image/png')
        ->and([$original->width, $original->height])->toBe([64, 36])
        ->and($original->meta['normalize']['removed_gps'])->toBeTrue()
        ->and($original->meta['source_type'])->toBe('jpeg')
        ->and($original->meta)->not->toHaveKey('filename')
        ->and(app(ProjectStorage::class)->read($original))->toStartWith("\x89PNG");

    $revision = $project->revisions()->sole();
    expect($revision->seq)->toBe(1)
        ->and($revision->action)->toBe('create')
        ->and($revision->document['label']['enabled'])->toBeTrue();

    Http::assertSent(function (Request $request) {
        $params = collect($request->data())->firstWhere('name', 'params');

        return $request->hasHeader(VisionClient::TOKEN_HEADER, 'token-uji')
            && json_decode($params['contents'], true) === ['max_side' => 4096, 'max_pixels' => 16_000_000];
    });
});

it('menerima PNG dan WebP berdasarkan isi berkas', function (string $contents) {
    fakeVisionOk(4, 3);

    $this->post('/api/v1/projects', ['image' => upload($contents, 'tanpa-ekstensi', 'application/octet-stream')], ['Accept' => 'application/json'])
        ->assertCreated();
})->with([
    'png' => [fn () => tinyPng()],
    'webp' => [fn () => webpBytes()],
]);

it('menolak unggahan tidak sah sebelum memanggil vision', function (array $payload, string $message) {
    Http::fake();

    $this->post('/api/v1/projects', $payload, ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_failed')
        ->assertJsonPath('error.message', $message)
        ->assertJsonStructure(['error' => ['fields' => ['image']]]);

    Http::assertNothingSent();
    expect(Project::count())->toBe(0);
})->with([
    'tanpa berkas' => [fn () => [], 'Pilih gambar yang akan diunggah.'],
    'bukan berkas' => [fn () => ['image' => 'teks'], 'Berkas gagal diunggah. Coba lagi.'],
    'lebih dari 10 MB' => [
        fn () => ['image' => UploadedFile::fake()->create('besar.jpg', 10 * 1024 + 1, 'image/jpeg')],
        'Berkas terlalu besar. Maksimal 10 MB.',
    ],
    'PDF berekstensi .jpg' => [
        fn () => ['image' => upload("%PDF-1.7\n".str_repeat('x', 64), 'palsu.jpg')],
        'Jenis berkas tidak didukung. Gunakan gambar JPG, PNG, atau WebP.',
    ],
    'GIF' => [
        fn () => ['image' => upload('GIF89a'.str_repeat("\0", 32), 'animasi.gif', 'image/gif')],
        'Jenis berkas tidak didukung. Gunakan gambar JPG, PNG, atau WebP.',
    ],
    'SVG' => [
        fn () => ['image' => upload('<svg xmlns="http://www.w3.org/2000/svg"/>', 'x.svg', 'image/svg+xml')],
        'Jenis berkas tidak didukung. Gunakan gambar JPG, PNG, atau WebP.',
    ],
]);

it('meneruskan penolakan vision sebagai pesan Indonesia', function (string $visionCode, string $code, string $message) {
    Http::fake([VISION_NORMALIZE => Http::response(['error' => ['code' => $visionCode, 'message' => 'internal']], 422)]);

    $this->post('/api/v1/projects', ['image' => upload(jpegBytes())], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertExactJson(['error' => ['code' => $code, 'message' => $message]]);

    expect(Project::count())->toBe(0)->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'WebP animasi' => ['animated_image', 'animated_image', 'Gambar bergerak (animasi) tidak didukung. Gunakan gambar diam.'],
    'dimensi berlebih' => ['image_too_large', 'image_too_large', 'Resolusi gambar terlalu besar. Maksimal sisi terpanjang 4096 px dan 16 megapiksel.'],
    'gambar rusak' => ['corrupt_image', 'corrupt_image', 'Gambar rusak atau tidak lengkap. Coba simpan ulang gambarnya lalu unggah lagi.'],
    'format' => ['unsupported_format', 'unsupported_format', 'Jenis berkas tidak didukung. Gunakan gambar JPG, PNG, atau WebP.'],
    'kode tak dikenal' => ['kode_aneh', 'corrupt_image', 'Gambar rusak atau tidak lengkap. Coba simpan ulang gambarnya lalu unggah lagi.'],
]);

it('memberi 503 yang jelas bila vision mati, salah token, atau menjawab aneh', function (?array $response, string $reason) {
    Log::spy();
    Http::fake([VISION_NORMALIZE => $response === null
        ? fn () => throw new ConnectionException('refused')
        : Http::response(...$response)]);

    $this->post('/api/v1/projects', ['image' => upload(jpegBytes())], ['Accept' => 'application/json'])
        ->assertStatus(503)
        ->assertExactJson(['error' => [
            'code' => 'vision_unavailable',
            'message' => 'Layanan pengolah gambar belum berjalan. Jalankan ./scripts/dev.ps1 lalu coba lagi.',
        ]]);

    expect(Project::count())->toBe(0);
    Log::shouldHaveReceived('warning')->once()->with('Vision tidak tersedia saat unggah', ['reason' => $reason]);
})->with([
    'tidak tersambung' => [null, 'connection'],
    'token salah' => [[['error' => ['code' => 'invalid_token']], 401], 'http_401'],
    'vision sibuk' => [[['error' => ['code' => 'busy']], 503], 'http_503'],
    'bukan PNG' => [['<html>', 200, ['X-Result' => '{}']], 'bad_response'],
    'ukuran tak cocok' => [[tinyPng(4, 3), 200, ['X-Result' => '{"width":5,"height":3}']], 'bad_response'],
]);

it('menghapus berkas bila penyimpanan database gagal di tengah jalan', function () {
    fakeVisionOk(4, 3);
    Project::created(fn () => null);
    ProjectRevision::creating(fn () => throw new RuntimeException('gagal'));

    $this->post('/api/v1/projects', ['image' => upload(jpegBytes())], ['Accept' => 'application/json'])
        ->assertStatus(500)
        ->assertJsonPath('error.code', 'server_error');

    expect(Project::count())->toBe(0)
        ->and(Asset::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('mewajibkan persetujuan ketentuan dan token CSRF', function () {
    config(['menimpa.terms_version' => 2]);

    $this->post('/api/v1/projects', ['image' => upload(jpegBytes())], ['Accept' => 'application/json'])
        ->assertForbidden()
        ->assertJsonPath('error.code', 'terms_not_accepted');
});

it('menampilkan editor sementara dan menyajikan gambar asli', function () {
    fakeVisionOk(4, 3);
    $id = $this->post('/api/v1/projects', ['image' => upload(jpegBytes())], ['Accept' => 'application/json'])
        ->json('project.id');
    $project = Project::findOrFail($id);

    $this->get("/proyek/{$id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Editor')
            ->where('project.id', $id)
            ->where('project.originalUrl', "/api/v1/assets/{$project->original_asset_id}"));

    $asset = $this->get("/api/v1/assets/{$project->original_asset_id}");
    $asset->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($asset->streamedContent())->toStartWith("\x89PNG");
});

it('memberi 404 untuk proyek atau aset yang tidak ada', function () {
    $this->get('/proyek/01jz0000000000000000000000')->assertNotFound();
    $this->getJson('/api/v1/assets/01jz0000000000000000000000')
        ->assertNotFound()
        ->assertJsonPath('error.code', 'not_found');
});

it('memberi teks unggah dan batas ke beranda', function () {
    $this->get('/')->assertInertia(fn (Assert $page) => $page
        ->component('Home')
        ->where('upload.maxBytes', 10 * 1024 * 1024)
        ->where('upload.mimes', ['image/jpeg', 'image/png', 'image/webp'])
        ->where('upload.hint', fn (string $hint) => str_contains($hint, "10\u{00A0}MB") && str_contains($hint, "4096\u{00A0}px"))
        ->where('upload.errors.clipboard_empty', fn (string $m) => $m !== '' && ! str_contains($m, 'upload.')));
});
