<?php

namespace App\Enums;

/**
 * Tingkat area teks: kata -> baris -> blok (gabungan).
 */
enum RegionGranularity: string
{
    case Line = 'line';
    case Word = 'word';
    case Block = 'block';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
