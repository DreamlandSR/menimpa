<?php

return [

    /*
    | Versi aplikasi; ditulis ke metadata setiap ekspor (XMP CreatorTool).
    */
    'version' => env('APP_VERSION', '0.1.0'),

    /*
    | Retensi berkas sesi (jam sejak aktivitas terakhir). Proyek yang disimpan
    | atas izin pengguna tidak ikut dihapus.
    */
    'retention_hours' => (int) env('MENIMPA_RETENTION_HOURS', 24),

    'upload' => [
        'max_mb' => (int) env('MENIMPA_MAX_UPLOAD_MB', 10),
        'max_side_px' => (int) env('MENIMPA_MAX_SIDE_PX', 4096),
        'max_megapixels' => (int) env('MENIMPA_MAX_MEGAPIXELS', 16),
        'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
    ],

    /*
    | Riwayat undo/redo per proyek (PRD US-13: minimal 50 langkah). Revisi tertua dipangkas di atas batas ini.
    */
    'history' => [
        'max_revisions' => 200,
    ],

    'terms_version' => (int) env('MENIMPA_TERMS_VERSION', 1),

    /*
    | Default false: Laravel & vision hanya di 127.0.0.1.
    */
    'allow_lan' => (bool) env('MENIMPA_ALLOW_LAN', false),

    'fonts_dir' => env('MENIMPA_FONTS_DIR', 'fonts'),

    // Font awal lapisan teks baru (T-20) sebelum pencocokan font (T-21); harus ada di pustaka & aktif,
    // jika tidak dipakai font aktif pertama.
    'default_font' => 'anton-regular',

    /*
    | Disk privat untuk berkas proyek (storage/app/private). Jangan arahkan ke disk publik.
    */
    'storage_disk' => env('MENIMPA_STORAGE_DISK', 'local'),

    /*
    | Batas dokumen editor (schemaVersion 1). Disalin ke resources/js/types/document.ts dan
    | diperiksa kesamaannya oleh test kontrak (tests/fixtures/document/contract.json).
    */
    'document' => [
        'max_bytes' => 512 * 1024,
        'max_patches' => 500,
        'max_text_layers' => 50,
        'max_overlays' => 20,
        'max_text_length' => 500,
        'max_regions_per_layer' => 50,
        'max_font_candidates' => 10,
        'max_coordinate' => 16384,
        'label' => [
            // Tinggi label sebagai pecahan tinggi gambar; minimum terbaca: >= 1,5 % dan >= 10 px (PRD US-17).
            'min_size' => 0.015,
            'max_size' => 0.2,
            'min_px' => 10,
            'min_opacity' => 0.3,
            'default_size' => 0.02,
            'default_opacity' => 0.7,
        ],
    ],

];
