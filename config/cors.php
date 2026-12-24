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

    'allowed_methods' => ['*'],

    // Production origins only. Local development adds its own browser origins through
    // CORS_LOCAL_ORIGINS (comma separated), which production never sets.
    'allowed_origins' => array_values(array_unique(array_merge(
        ['https://www.kredit.az', 'https://alert.az', 'https://www.alert.az'],
        array_filter(array_map('trim', explode(',', (string) env('CORS_LOCAL_ORIGINS', ''))))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
