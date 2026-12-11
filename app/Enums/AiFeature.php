<?php

namespace App\Enums;

/**
 * Fitur AI opsional (lewat 9router) yang dicatat pemakaiannya.
 */
enum AiFeature: string
{
    case VisionRank = 'vision_rank';
    case Ideas = 'ideas';
    case ImageEdit = 'image_edit';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
