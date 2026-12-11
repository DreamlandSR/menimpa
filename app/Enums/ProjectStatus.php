<?php

namespace App\Enums;

/**
 * Status proyek; `expired` = berkas sudah dibersihkan retensi.
 */
enum ProjectStatus: string
{
    case Active = 'active';
    case Expired = 'expired';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
