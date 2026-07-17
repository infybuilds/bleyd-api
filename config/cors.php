<?php

/**
 * @return array<int, string>
 */
$allowedOrigins = array_values(array_filter(array_map(
    static fn (string $origin): string => trim($origin),
    explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://127.0.0.1:5173'))
)));

$localDevOriginPatterns = [
    '#^https?://localhost(?::\d+)?$#',
    '#^https?://127\.0\.0\.1(?::\d+)?$#',
];

$configuredOriginPatterns = array_values(array_filter(array_map(
    static fn (string $pattern): string => trim($pattern),
    explode(',', (string) env('CORS_ALLOWED_ORIGIN_PATTERNS', ''))
)));

$appEnv = (string) env('APP_ENV', 'production');

if ($appEnv === 'local') {
    $configuredOriginPatterns = array_values(array_unique(array_merge(
        $configuredOriginPatterns,
        $localDevOriginPatterns
    )));
}

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => $allowedOrigins,

    'allowed_origins_patterns' => $configuredOriginPatterns,

    'allowed_headers' => [
        'Content-Type',
        'Authorization',
        'Idempotency-Key',
        'X-Requested-With',
        'X-XSRF-TOKEN',
        'X-Active-Player-Profile',
        'Accept',
        'Last-Event-ID',
    ],

    'exposed_headers' => ['Cache-Control', 'Content-Type', 'Last-Event-ID'],

    'max_age' => (int) env('CORS_MAX_AGE', 600),

    'supports_credentials' => (bool) env('CORS_SUPPORTS_CREDENTIALS', true),
];
