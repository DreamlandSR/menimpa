<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'vision' => [
        'url' => env('VISION_URL', 'http://127.0.0.1:8100'),
        'token' => env('VISION_TOKEN'),
        'timeout' => (int) env('VISION_TIMEOUT_SECONDS', 30),
        'export_timeout' => (int) env('VISION_EXPORT_TIMEOUT_SECONDS', 60),
        // Tahap LaMa (run `refine`, T-16): beberapa potongan 512 px per gambar; maks 110 (< batas waktu job).
        'refine_timeout' => (int) env('VISION_REFINE_TIMEOUT_SECONDS', 100),
    ],

    // 9router: proxy AI lokal yang dinyalakan pengguna (https://github.com/decolua/9router).
    // Opsional; aplikasi berfungsi penuh tanpanya. Hanya dipanggil dari Laravel.
    'ninerouter' => [
        'enabled' => (bool) env('NINEROUTER_ENABLED', false),
        'base_url' => rtrim((string) env('NINEROUTER_BASE_URL', 'http://127.0.0.1:20128/v1'), '/'),
        // API key dari dasbor 9router. Hanya dibaca di server; jangan pernah dibagikan ke props Inertia.
        'api_key' => env('NINEROUTER_API_KEY'),
        // Model dari penyedia yang tersambung lewat OAuth/langganan di 9router.
        'models' => [
            'vision' => env('NINEROUTER_MODEL_VISION'),
            'llm' => env('NINEROUTER_MODEL_LLM'),
            'image_edit' => env('NINEROUTER_MODEL_IMAGE_EDIT'),
        ],
        'timeout' => (int) env('NINEROUTER_TIMEOUT_SECONDS', 30),
        'image_edit_timeout' => (int) env('NINEROUTER_IMAGE_EDIT_TIMEOUT_SECONDS', 90),
        'daily_call_limit' => (int) env('NINEROUTER_DAILY_CALL_LIMIT', 50),
    ],

];
