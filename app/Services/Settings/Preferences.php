<?php

namespace App\Services\Settings;

use App\Models\AppSetting;

/**
 * Preferensi lokal aplikasi (tabel app_settings) yang dapat diubah di halaman Pengaturan.
 */
final class Preferences
{
    public const AUTO_DETECT = 'detect.auto';

    /** Deteksi teks otomatis setelah unggah (US-03); aktif bila belum pernah diubah. */
    public function autoDetect(): bool
    {
        return (bool) AppSetting::get(self::AUTO_DETECT, true);
    }

    public function setAutoDetect(bool $enabled): void
    {
        AppSetting::put(self::AUTO_DETECT, $enabled);
    }

    /** @return array{auto_detect: bool} */
    public function toArray(): array
    {
        return ['auto_detect' => $this->autoDetect()];
    }
}
