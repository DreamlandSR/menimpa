<?php

namespace App\Services\Vision;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Klien HTTP ke layanan vision lokal (FastAPI, 127.0.0.1). Satu-satunya tempat token vision dipakai.
 *
 * T-09 hanya butuh normalisasi; endpoint lain (deteksi, inpaint, render, ...) ditambahkan bersama
 * infrastruktur run di T-11.
 */
final class VisionClient
{
    public const TOKEN_HEADER = 'X-Vision-Token';

    /** Kode penolakan dari vision yang boleh diteruskan ke pengguna; selain ini → corrupt_image. */
    public const REJECTION_CODES = [
        'unsupported_format', 'corrupt_image', 'image_too_large', 'animated_image', 'file_too_large',
    ];

    private const PNG_MAGIC = "\x89PNG\r\n\x1a\n";

    public function __construct(private readonly HttpFactory $http) {}

    private function request(?int $timeout = null): PendingRequest
    {
        return $this->http
            ->baseUrl(rtrim((string) config('services.vision.url'), '/'))
            ->withHeaders([self::TOKEN_HEADER => (string) config('services.vision.token')])
            ->connectTimeout(2)
            ->timeout($timeout ?? (int) config('services.vision.timeout', 30));
    }

    /**
     * @throws VisionException
     */
    public function normalize(string $contents, int $maxSide, int $maxPixels): NormalizedImage
    {
        try {
            $response = $this->request()
                ->attach('image', $contents, 'unggahan')
                ->post('/v1/image/normalize', [
                    'params' => json_encode(['max_side' => $maxSide, 'max_pixels' => $maxPixels]),
                ]);
        } catch (ConnectionException) {
            throw VisionException::unavailable('connection');
        }

        if ($response->status() === 422) {
            throw VisionException::rejected($this->rejectionCode($response));
        }
        if ($response->status() === 413) {
            throw VisionException::rejected('file_too_large');
        }
        if (! $response->successful()) {
            throw VisionException::unavailable('http_'.$response->status());
        }

        $png = $response->body();
        $meta = json_decode((string) $response->header('X-Result'), true);
        $size = str_starts_with($png, self::PNG_MAGIC) ? @getimagesizefromstring($png) : false;

        if (! is_array($meta) || $size === false || ($meta['width'] ?? null) !== $size[0] || ($meta['height'] ?? null) !== $size[1]) {
            throw VisionException::unavailable('bad_response');
        }

        /** @var array<string, mixed> $meta */
        return new NormalizedImage($png, $size[0], $size[1], $meta);
    }

    private function rejectionCode(Response $response): string
    {
        $code = $response->json('error.code');

        return is_string($code) && in_array($code, self::REJECTION_CODES, true) ? $code : 'corrupt_image';
    }
}
