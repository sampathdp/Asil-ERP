<?php

/*
| The Next.js frontend calls this API from a different origin (port or
| sub-domain) with the Sanctum session cookie, so credentials are allowed and
| origins are an explicit allow-list - never '*'.
*/

return [

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

    'allowed_origins' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000'))
    ))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => [
        'Accept',
        'Content-Type',
        'X-Requested-With',
        'X-XSRF-TOKEN',
        'X-Request-Id',
        'Idempotency-Key',
    ],

    'exposed_headers' => ['X-Request-Id', 'Idempotent-Replayed', 'Content-Disposition'],

    'max_age' => 600,

    'supports_credentials' => true,

];
