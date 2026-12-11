<?php

namespace App\Services\Vision;

/**
 * Hasil /v1/image/normalize: PNG tanpa metadata, orientasi sudah diterapkan, ruang warna sRGB.
 */
final readonly class NormalizedImage
{
    /**
     * @param  array<string, mixed>  $meta  ringkasan dari vision (format asal, metadata yang dibuang, durasi)
     */
    public function __construct(
        public string $png,
        public int $width,
        public int $height,
        public array $meta,
    ) {}
}
