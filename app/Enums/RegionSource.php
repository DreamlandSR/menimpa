<?php

namespace App\Enums;

/**
 * Asal area teks.
 */
enum RegionSource: string
{
    case Ocr = 'ocr';
    case Manual = 'manual';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
