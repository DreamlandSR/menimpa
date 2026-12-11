<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Jenis gambar ditentukan dari isi (tanda tangan berkas), bukan ekstensi atau Content-Type dari browser.
 */
final class ImageMagicBytes implements ValidationRule
{
    public static function detect(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1a\n") => 'png',
            strlen($head) >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $head = $value instanceof UploadedFile && $value->isValid()
            ? (string) @file_get_contents($value->getRealPath(), false, null, 0, 16)
            : '';

        if (self::detect($head) === null) {
            $fail(__('upload.errors.unsupported_format'));
        }
    }
}
