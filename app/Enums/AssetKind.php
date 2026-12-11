<?php

namespace App\Enums;

/**
 * Jenis berkas proyek di disk privat.
 */
enum AssetKind: string
{
    case Original = 'original';
    case Mask = 'mask';
    case Patch = 'patch';
    case OverlaySource = 'overlay_source';
    case OverlayMask = 'overlay_mask';
    case Render = 'render';
    case SamEmbedding = 'sam_embedding';
    case Export = 'export';
    case Thumbnail = 'thumbnail';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
