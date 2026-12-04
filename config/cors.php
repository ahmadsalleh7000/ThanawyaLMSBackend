<?php

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    // FRONTEND_URL stays first (security headers read index 0); CORS_EXTRA_ORIGINS adds a comma-separated list.
    'allowed_origins' => array_values(array_filter(array_map('trim', [
        env('FRONTEND_URL', 'http://localhost:3000'),
        ...explode(',', (string) env('CORS_EXTRA_ORIGINS', '')),
    ]))),
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => true,
];
