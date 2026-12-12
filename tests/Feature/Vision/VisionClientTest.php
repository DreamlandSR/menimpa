<?php

use App\Services\Vision\VisionClient;
use App\Services\Vision\VisionException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'services.vision.url' => 'http://vision.test/',
        'services.vision.token' => 'token-rahasia-uji',
        'services.vision.timeout' => 17,
        'services.vision.export_timeout' => 45,
    ]);
});

function visionError(Closure $call): VisionException
{
    try {
        $call();
    } catch (VisionException $e) {
        return $e;
    }
    throw new RuntimeException('VisionException tidak dilempar');
}

it('mengirim token, multipart berisi berkas + params JSON, dan membaca jawaban JSON', function () {
    Http::fake(['vision.test/v1/detect' => Http::response(['lines' => [], 'duration_ms' => 12])]);

    $result = app(VisionClient::class)->call('/v1/detect', ['granularity' => 'line'], ['image' => 'PNGDATA']);

    expect($result->data)->toBe(['lines' => [], 'duration_ms' => 12])
        ->and($result->isBinary())->toBeFalse();
    Http::assertSent(function (Request $request) {
        $parts = collect($request->data())->keyBy('name');

        return $request->url() === 'http://vision.test/v1/detect'
            && $request->header(VisionClient::TOKEN_HEADER) === ['token-rahasia-uji']
            && $request->isMultipart()
            && $parts['image']['contents'] === 'PNGDATA'
            && json_decode($parts['params']['contents'], true) === ['granularity' => 'line'];
    });
});

it('mengirim params kosong sebagai objek JSON', function () {
    Http::fake(['vision.test/*' => Http::response(['ok' => true])]);

    app(VisionClient::class)->call('/v1/x');

    Http::assertSent(fn (Request $r) => collect($r->data())->firstWhere('name', 'params')['contents'] === '{}');
});

it('membaca jawaban biner dengan ringkasan di header X-Result', function () {
    Http::fake(['vision.test/*' => Http::response('BINER', 200, ['Content-Type' => 'image/png', 'X-Result' => '{"x":1}'])]);

    $result = app(VisionClient::class)->call('/v1/inpaint', [], ['image' => 'a', 'mask' => 'b']);

    expect($result->isBinary())->toBeTrue()
        ->and($result->body)->toBe('BINER')
        ->and($result->contentType)->toBe('image/png')
        ->and($result->data)->toBe(['x' => 1]);
});

it('memakai batas waktu dari env', function () {
    expect(VisionClient::defaultTimeout())->toBe(17)
        ->and(VisionClient::exportTimeout())->toBe(45);
});

it('memetakan galat HTTP vision ke kode aman', function (int $status, array $body, string $code, int $httpStatus, bool $retryable) {
    Http::fake(['vision.test/*' => Http::response($body, $status)]);

    $e = visionError(fn () => app(VisionClient::class)->call('/v1/detect', [], ['image' => 'x']));

    expect($e->errorCode)->toBe($code)
        ->and($e->status)->toBe($httpStatus)
        ->and($e->retryable)->toBe($retryable)
        ->and($e->getMessage())->not->toContain('token-rahasia-uji');
})->with([
    'token salah' => [401, ['error' => ['code' => 'invalid_token']], 'vision_auth', 503, false],
    'terlarang' => [403, [], 'vision_auth', 503, false],
    'sibuk' => [503, ['error' => ['code' => 'busy']], 'vision_busy', 503, true],
    'gateway timeout' => [504, [], 'vision_timeout', 504, true],
    'galat internal' => [500, ['detail' => 'Traceback ... /home/rahasia'], 'vision_error', 502, true],
    'ditolak, kode dikenal' => [422, ['error' => ['code' => 'image_too_large']], 'image_too_large', 422, false],
    'ditolak, kode asing' => [422, ['error' => ['code' => 'kode_aneh']], 'invalid_params', 422, false],
    'terlalu besar' => [413, [], 'file_too_large', 422, false],
    'tidak ditemukan' => [404, [], 'vision_bad_response', 502, false],
]);

it('memetakan galat koneksi: ditolak → unavailable, kehabisan waktu → timeout', function (string $message, string $code) {
    Http::fake(['vision.test/*' => fn () => throw new ConnectionException($message)]);

    $e = visionError(fn () => app(VisionClient::class)->call('/v1/detect'));

    expect($e->errorCode)->toBe($code)->and($e->retryable)->toBeTrue();
})->with([
    'ditolak' => ['cURL error 7: Failed to connect to 127.0.0.1 port 8100: Connection refused', 'vision_unavailable'],
    'connect timeout' => ['cURL error 28: Connection timed out after 2001 milliseconds', 'vision_unavailable'],
    'operasi timeout' => ['cURL error 28: Operation timed out after 17000 milliseconds', 'vision_timeout'],
]);

it('menolak jawaban yang tidak sesuai kontrak', function (string $body, array $headers) {
    Http::fake(['vision.test/*' => Http::response($body, 200, $headers)]);

    expect(visionError(fn () => app(VisionClient::class)->call('/v1/x'))->errorCode)->toBe('vision_bad_response');
})->with([
    'JSON rusak' => ['{tidak json', ['Content-Type' => 'application/json']],
    'JSON bukan objek' => ['"teks"', ['Content-Type' => 'application/json']],
    'biner tanpa X-Result' => ['PNG', ['Content-Type' => 'image/png']],
]);

it('health() mengembalikan laporan vision; jawaban aneh atau mati → VisionException', function () {
    Http::fake(['vision.test/health' => Http::sequence()
        ->push(['status' => 'ok', 'version' => '0.1.0'])
        ->push(['status' => 'rusak'])
        ->pushFailedConnection()]);
    $client = app(VisionClient::class);

    expect($client->health())->toMatchArray(['status' => 'ok', 'version' => '0.1.0'])
        ->and(visionError(fn () => $client->health())->errorCode)->toBe('vision_bad_response')
        ->and(visionError(fn () => $client->health())->errorCode)->toBe('vision_unavailable');
});

it('ping() memeriksa token lewat /v1/ping', function () {
    Http::fake(['vision.test/v1/ping' => Http::sequence()
        ->push(['ok' => true])
        ->push(['error' => ['code' => 'invalid_token']], 401)]);
    $client = app(VisionClient::class);

    $client->ping();
    expect(visionError(fn () => $client->ping())->errorCode)->toBe('vision_auth');
});
