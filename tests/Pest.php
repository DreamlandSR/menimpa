<?php

use App\Services\Terms\TermsAcceptance;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
*/

pest()->extend(TestCase::class)->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Fixture JSON bersama PHP ↔ TS (tests/fixtures/…).
 *
 * @return array<string, mixed>
 */
function jsonFixture(string $path): array
{
    $json = file_get_contents(__DIR__.'/fixtures/'.$path);
    if ($json === false) {
        throw new RuntimeException("Fixture tidak ditemukan: {$path}");
    }

    /** @var array<string, mixed> */
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

/**
 * PNG kecil yang valid untuk test penyimpanan.
 */
function tinyPng(int $width = 4, int $height = 3): string
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * Tandai ketentuan versi berlaku sudah disetujui (dibutuhkan semua halaman/API selain /ketentuan).
 */
function acceptTerms(): void
{
    app(TermsAcceptance::class)->accept();
}
