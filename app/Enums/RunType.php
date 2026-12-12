<?php

namespace App\Enums;

/**
 * Jenis proses berat (job antrean) yang dipolling browser.
 */
enum RunType: string
{
    case Detect = 'detect';
    case Mask = 'mask';
    case Erase = 'erase';
    case Refine = 'refine';
    case EraseMask = 'erase_mask';
    case Style = 'style';
    case FontMatch = 'font_match';
    case Render = 'render';
    case Export = 'export';
    case AiFix = 'ai_fix';
    case AiRank = 'ai_rank';
    case AiIdeas = 'ai_ideas';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
