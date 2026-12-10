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
    ],

    'openrouter' => [
        'enabled' => (bool) env('OPENROUTER_ENABLED', false),
        // Hanya dibaca di server (Laravel). Jangan pernah dibagikan ke props Inertia.
        'api_key' => env('OPENROUTER_API_KEY'),
        'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
        'models' => [
            'vision' => env('OPENROUTER_MODEL_VISION'),
            'llm' => env('OPENROUTER_MODEL_LLM'),
            'image_edit' => env('OPENROUTER_MODEL_IMAGE_EDIT'),
        ],
        'timeout' => (int) env('OPENROUTER_TIMEOUT_SECONDS', 30),
        'image_edit_timeout' => (int) env('OPENROUTER_IMAGE_EDIT_TIMEOUT_SECONDS', 60),
        'daily_budget_usd' => (float) env('OPENROUTER_DAILY_BUDGET_USD', 1.0),
        'fallback_price_image_edit_usd' => env('OPENROUTER_FALLBACK_PRICE_IMAGE_EDIT_USD'),
        'app_title' => env('OPENROUTER_APP_TITLE', 'Menimpa'),
    ],

];
