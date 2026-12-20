<?php

/*
 * Settings for public/ops.php, the token-protected deploy endpoint used by CI on
 * FTP-only hosting. The endpoint stays switched off (HTTP 404) unless OPS_TOKEN is
 * at least 40 characters. Generate one with: openssl rand -hex 32
 */
return [
    'token' => env('OPS_TOKEN'),

    // Optional comma-separated list of client IPs allowed to call ops.php. Empty = any IP
    // (GitHub-hosted runners change IP, so leave empty unless you use a fixed runner).
    'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('OPS_ALLOWED_IPS', ''))))),

    // Failed token attempts allowed per IP inside the window before it is locked out.
    'max_failures' => 5,
    'lockout_seconds' => 900,
];
