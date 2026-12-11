<?php

namespace App\Enums;

/**
 * Kategori font untuk filter pustaka.
 */
enum FontCategory: string
{
    case Sans = 'sans';
    case Serif = 'serif';
    case Display = 'display';
    case Handwriting = 'handwriting';
    case Mono = 'mono';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
