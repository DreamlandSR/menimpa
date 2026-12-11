<?php

namespace App\Enums;

/**
 * Hasil panggilan AI; `blocked_limit` = ditolak batas panggilan harian.
 */
enum AiUsageStatus: string
{
    case Ok = 'ok';
    case Error = 'error';
    case BlockedLimit = 'blocked_limit';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
