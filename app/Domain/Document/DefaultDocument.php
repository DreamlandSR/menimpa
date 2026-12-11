<?php

namespace App\Domain\Document;

/**
 * Dokumen awal proyek baru: kosong, dengan label "Editan / Parodi" aktif (PRD US-17).
 */
final class DefaultDocument
{
    /**
     * @return array<string, mixed>
     */
    public static function forImageHeight(int $height): array
    {
        $label = DocumentSchema::limits()['label'];
        // Ukuran bawaan dinaikkan pada gambar kecil agar label tetap >= min_px.
        $size = max($label['default_size'], $label['min_px'] / max(1, $height));

        return [
            'schemaVersion' => DocumentSchema::VERSION,
            'patches' => [],
            'textLayers' => [],
            'overlays' => [],
            'label' => [
                'enabled' => true,
                'x' => 0.98,
                'y' => 0.98,
                'anchor' => 'br',
                // Dibulatkan ke atas agar tidak jatuh di bawah min_px karena pembulatan.
                'size' => ceil(min($size, $label['max_size']) * 10000) / 10000,
                'opacity' => $label['default_opacity'],
                'textKey' => 'editan_parodi',
            ],
        ];
    }
}
