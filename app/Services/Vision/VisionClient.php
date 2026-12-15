<?php

namespace App\Services\Vision;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Klien HTTP ke layanan vision lokal (FastAPI, 127.0.0.1). Satu-satunya tempat token vision dipakai.
 *
 * Semua galat dipetakan ke VisionException berkode aman (ARSITEKTUR §6.3):
 *  - koneksi ditolak → vision_unavailable (coba ulang) · 401/403 → vision_auth
 *  - 503 → vision_busy (coba ulang) · batas waktu → vision_timeout (coba ulang)
 *  - 422 → kode penolakan dari vision bila ada di daftar izin · 413 → file_too_large
 *  - 5xx lain → vision_error · bentuk jawaban salah → vision_bad_response
 * Isi permintaan/jawaban tidak pernah masuk ke pesan exception.
 */
final class VisionClient
{
    public const TOKEN_HEADER = 'X-Vision-Token';

    /** Kode penolakan 422 dari vision yang boleh diteruskan ke pengguna; selain ini → $fallback pemanggil. */
    public const REJECTION_CODES = [
        'unsupported_format', 'corrupt_image', 'image_too_large', 'animated_image', 'file_too_large', 'model_missing', 'embedding_cache_miss',
    ];

    /** Batas waktu pemeriksaan kesehatan (halaman status tidak boleh menggantung). */
    public const HEALTH_TIMEOUT = 3;

    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    public function __construct(private readonly HttpFactory $http) {}

    /** Batas waktu umum (VISION_TIMEOUT_SECONDS). */
    public static function defaultTimeout(): int
    {
        return max(1, (int) config('services.vision.timeout', 30));
    }

    /** Batas waktu ekspor (VISION_EXPORT_TIMEOUT_SECONDS). */
    public static function exportTimeout(): int
    {
        return max(1, (int) config('services.vision.export_timeout', 60));
    }

    private function request(?int $timeout = null): PendingRequest
    {
        return $this->http
            ->baseUrl(rtrim((string) config('services.vision.url'), '/'))
            ->withHeaders([self::TOKEN_HEADER => (string) config('services.vision.token')])
            ->acceptJson()
            ->connectTimeout(2)
            ->timeout($timeout ?? self::defaultTimeout());
    }

    /**
     * Panggil endpoint vision: multipart berisi berkas + bagian `params` (JSON).
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, string|list<string>>  $files  nama bagian → isi berkas (biner); daftar = bagian berulang
     *
     * @throws VisionException
     */
    public function call(string $path, array $params = [], array $files = [], ?int $timeout = null, string $rejectFallback = 'invalid_params'): VisionResult
    {
        $start = hrtime(true);
        $request = $this->request($timeout)->asMultipart(); // kontrak vision: selalu multipart, juga tanpa berkas
        foreach ($files as $name => $contents) {
            foreach (is_array($contents) ? $contents : [$contents] as $i => $part) {
                $request = $request->attach($name, $part, is_array($contents) ? "{$name}{$i}" : $name);
            }
        }

        try {
            $response = $request->post($path, [
                'params' => json_encode($params === [] ? new \stdClass : $params, JSON_THROW_ON_ERROR),
            ]);
        } catch (ConnectionException $e) {
            throw self::connectionError($e);
        }

        $this->throwIfFailed($response, $rejectFallback);

        return $this->parse($response, (int) round((hrtime(true) - $start) / 1e6));
    }

    /**
     * GET /health (tanpa token di sisi vision; token tetap dikirim agar satu jalur).
     *
     * @return array<string, mixed>
     *
     * @throws VisionException
     */
    public function health(): array
    {
        try {
            $response = $this->request(self::HEALTH_TIMEOUT)->get('/health');
        } catch (ConnectionException $e) {
            throw self::connectionError($e);
        }
        $this->throwIfFailed($response, 'invalid_params');
        $data = $response->json();
        if (! is_array($data) || ($data['status'] ?? null) !== 'ok') {
            throw VisionException::badResponse();
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * GET /v1/ping: memastikan token Laravel diterima vision.
     *
     * @throws VisionException
     */
    public function ping(): void
    {
        try {
            $response = $this->request(self::HEALTH_TIMEOUT)->get('/v1/ping');
        } catch (ConnectionException $e) {
            throw self::connectionError($e);
        }
        $this->throwIfFailed($response, 'invalid_params');
        if ($response->json('ok') !== true) {
            throw VisionException::badResponse();
        }
    }

    /**
     * Dekode aman + orientasi EXIF + buang metadata + sRGB (ARSITEKTUR §6.3, T-09).
     *
     * @throws VisionException
     */
    public function normalize(string $contents, int $maxSide, int $maxPixels): NormalizedImage
    {
        $result = $this->call(
            '/v1/image/normalize',
            ['max_side' => $maxSide, 'max_pixels' => $maxPixels],
            ['image' => $contents],
            rejectFallback: 'corrupt_image',
        );

        $png = (string) $result->body;
        $meta = $result->data;
        $size = str_starts_with($png, self::PNG_MAGIC) ? @getimagesizefromstring($png) : false;

        if ($size === false || ($meta['width'] ?? null) !== $size[0] || ($meta['height'] ?? null) !== $size[1]) {
            throw VisionException::badResponse();
        }

        return new NormalizedImage($png, $size[0], $size[1], $meta);
    }

    private static function connectionError(ConnectionException $e): VisionException
    {
        // cURL 28 "Operation timed out" = vision menerima permintaan tapi tidak selesai tepat waktu;
        // "Connection timed out"/ditolak = vision tidak berjalan.
        return str_contains($e->getMessage(), 'Operation timed out')
            ? VisionException::timeout()
            : VisionException::unavailable('connection');
    }

    /**
     * @throws VisionException
     */
    private function throwIfFailed(Response $response, string $rejectFallback): void
    {
        $status = $response->status();
        if ($response->successful()) {
            return;
        }

        throw match (true) {
            $status === 422, $status === 409 => VisionException::rejected($this->rejectionCode($response, $rejectFallback)),
            $status === 413 => VisionException::rejected('file_too_large'),
            $status === 401, $status === 403 => VisionException::auth($status),
            $status === 503 => VisionException::busy(),
            $status === 504 => VisionException::timeout(),
            $status >= 500 => VisionException::failed($status),
            default => VisionException::badResponse('http_'.$status),
        };
    }

    private function parse(Response $response, int $durationMs): VisionResult
    {
        $type = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));

        if ($type === 'application/json' || $type === '') {
            $data = json_decode($response->body(), true);
            if (! is_array($data)) {
                throw VisionException::badResponse();
            }

            /** @var array<string, mixed> $data */
            return new VisionResult($data, durationMs: $durationMs);
        }

        // Berkas biner: ringkasan wajib ada di header X-Result.
        $meta = json_decode((string) $response->header('X-Result'), true);
        if (! is_array($meta)) {
            throw VisionException::badResponse();
        }

        /** @var array<string, mixed> $meta */
        return new VisionResult($meta, $response->body(), $type, $durationMs);
    }

    private function rejectionCode(Response $response, string $fallback): string
    {
        $code = $response->json('error.code');

        return is_string($code) && in_array($code, self::REJECTION_CODES, true) ? $code : $fallback;
    }
}
