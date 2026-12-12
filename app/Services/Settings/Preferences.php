<?php

namespace App\Services\Settings;

use App\Models\AppSetting;

/**
 * Preferensi lokal aplikasi (tabel app_settings) yang dapat diubah di halaman Pengaturan/editor.
 */
final class Preferences
{
    public const AUTO_DETECT = 'detect.auto';

    public const MASK_DILATE = 'mask.dilate';

    /** Pelebaran masker bawaan (px): cukup menutup tepi anti-alias & sisa JPEG tanpa memakan latar. */
    public const DEFAULT_MASK_DILATE = 3;

    public const MAX_MASK_DILATE = 32;

    /** Deteksi teks otomatis setelah unggah (US-03); aktif bila belum pernah diubah. */
    public function autoDetect(): bool
    {
        return (bool) AppSetting::get(self::AUTO_DETECT, true);
    }

    public function setAutoDetect(bool $enabled): void
    {
        AppSetting::put(self::AUTO_DETECT, $enabled);
    }

    /** Pelebaran masker teks dalam piksel (US-05), 0..MAX_MASK_DILATE. */
    public function maskDilate(): int
    {
        $value = AppSetting::get(self::MASK_DILATE, self::DEFAULT_MASK_DILATE);

        return is_numeric($value) ? max(0, min(self::MAX_MASK_DILATE, (int) $value)) : self::DEFAULT_MASK_DILATE;
    }

    public function setMaskDilate(int $pixels): void
    {
        AppSetting::put(self::MASK_DILATE, max(0, min(self::MAX_MASK_DILATE, $pixels)));
    }

    /** @return array{auto_detect: bool, mask_dilate: int} */
    public function toArray(): array
    {
        return ['auto_detect' => $this->autoDetect(), 'mask_dilate' => $this->maskDilate()];
    }
}
