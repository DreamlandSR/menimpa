<?php

namespace App\Domain\Document;

/**
 * Nilai tetap dokumen editor schemaVersion 1. Cermin: resources/js/types/document.ts.
 * Kesamaan keduanya diperiksa test kontrak terhadap tests/fixtures/document/contract.json.
 */
final class DocumentSchema
{
    public const VERSION = 1;

    /** `restore` (T-17): `assetId` = masker; editor menampilkan gambar asli di bawah masker itu. */
    public const PATCH_SOURCES = ['lama', 'cv', 'flat', 'ai', 'restore'];

    public const RANK_SOURCES = ['local', 'ai'];

    public const ALIGNS = ['left', 'center', 'right'];

    public const FIT_MODES = ['auto', 'fixed'];

    public const LABEL_ANCHORS = ['tl', 'tr', 'bl', 'br'];

    /** Teks label dari daftar tetap (PRD Q6: tidak bebas). */
    public const LABEL_TEXT_KEYS = ['editan_parodi', 'parodi', 'edited'];

    /** Kunci yang diizinkan per objek (kunci lain ditolak). */
    public const KEYS = [
        'document' => ['schemaVersion', 'patches', 'textLayers', 'overlays', 'label', 'mask'],
        'patch' => ['assetId', 'x', 'y', 'source', 'maskAssetId'],
        'textLayer' => ['id', 'regionIds', 'text', 'quad', 'font', 'fill', 'stroke', 'shadow', 'align', 'uppercase', 'tracking', 'lineHeight', 'fit', 'texture', 'renderAssetId'],
        'font' => ['id', 'candidates', 'rankSource'],
        'stroke' => ['color', 'width'],
        'shadow' => ['color', 'dx', 'dy', 'blur'],
        'fit' => ['mode', 'minSize', 'size'],
        'texture' => ['enabled', 'strength'],
        'overlay' => ['id', 'assetId', 'maskAssetId', 'x', 'y', 'scale', 'rotation', 'flipX', 'feather', 'opacity', 'colorMatch', 'texture'],
        'label' => ['enabled', 'x', 'y', 'anchor', 'size', 'opacity', 'textKey'],
        'mask' => ['assetId', 'appliedAssetId'],
    ];

    /**
     * @return array{max_bytes: int, max_patches: int, max_text_layers: int, max_overlays: int,
     *     max_text_length: int, max_regions_per_layer: int, max_font_candidates: int, max_coordinate: int,
     *     label: array{min_size: float, max_size: float, min_px: int, min_opacity: float,
     *     default_size: float, default_opacity: float}}
     */
    public static function limits(): array
    {
        /** @var array{max_bytes: int, max_patches: int, max_text_layers: int, max_overlays: int, max_text_length: int, max_regions_per_layer: int, max_font_candidates: int, max_coordinate: int, label: array{min_size: float, max_size: float, min_px: int, min_opacity: float, default_size: float, default_opacity: float}} $limits */
        $limits = config('menimpa.document');

        return $limits;
    }
}
