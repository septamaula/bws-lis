<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env(
            'CORS_ALLOWED_ORIGINS',
            env('APP_ENV', 'production') === 'production'
                ? 'https://dr-apps.id,https://www.dr-apps.id'
                : 'http://localhost:5173,http://127.0.0.1:5173,http://localhost:5174,http://127.0.0.1:5174,http://localhost:4173,http://localhost:4174,https://dr-apps.id,https://www.dr-apps.id'
        ))
    ))),

    'allowed_origins_patterns' => env('APP_ENV', 'production') === 'production'
        ? [
            '#^https?://([a-z0-9-]+\.)?dr-apps\.id$#',
        ]
        : [
            '#^https?://(localhost|127\.0\.0\.1)(:\d+)?$#',
            '#^https?://.*\.test$#',
            '#^https?://([a-z0-9-]+\.)?dr-apps\.id$#',
        ],

    'allowed_headers' => [
        'Authorization',
        'Content-Type',
        'Accept',
        'Origin',
        'X-Requested-With',
        'X-XSRF-TOKEN',
    ],

    'exposed_headers' => ['Content-Disposition'],

    'max_age' => 0,

    'supports_credentials' => true,

];
