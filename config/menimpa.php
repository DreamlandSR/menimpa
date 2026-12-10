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

    'terms_version' => (int) env('MENIMPA_TERMS_VERSION', 1),

    /*
    | Default false: Laravel & vision hanya di 127.0.0.1.
    */
    'allow_lan' => (bool) env('MENIMPA_ALLOW_LAN', false),

    'fonts_dir' => env('MENIMPA_FONTS_DIR', 'fonts'),

];
