<?php

namespace App\Services\Terms;

use App\Models\AppSetting;
use Illuminate\Support\Carbon;

/**
 * Status persetujuan ketentuan (satu pengguna lokal, disimpan di app_settings).
 */
final class TermsAcceptance
{
    public const VERSION_KEY = 'terms.accepted_version';

    public const AT_KEY = 'terms.accepted_at';

    public function currentVersion(): int
    {
        return (int) config('menimpa.terms_version');
    }

    public function acceptedVersion(): ?int
    {
        $version = AppSetting::get(self::VERSION_KEY);

        return is_int($version) ? $version : null;
    }

    public function acceptedAt(): ?Carbon
    {
        $at = AppSetting::get(self::AT_KEY);

        return is_string($at) ? Carbon::parse($at) : null;
    }

    /**
     * Sudah setuju dengan versi yang berlaku sekarang (versi naik = harus setuju ulang).
     */
    public function isAccepted(): bool
    {
        return $this->acceptedVersion() === $this->currentVersion();
    }

    public function accept(): void
    {
        AppSetting::put(self::VERSION_KEY, $this->currentVersion());
        AppSetting::put(self::AT_KEY, now()->toIso8601String());
    }
}
