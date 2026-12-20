<?php

/*
|--------------------------------------------------------------------------
| Auto Diag ERP application configuration
|--------------------------------------------------------------------------
|
| Business-agnostic technical settings. Business rules that administrators
| should be able to change at runtime live in organization_settings instead
| (see App\Modules\Organization\Settings\OrganizationSettingKey).
|
*/

return [

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

    /*
     * Reverse proxies / load balancers whose X-Forwarded-* headers are trusted
     * (comma-separated IPs or CIDRs). Empty = trust none.
     */
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),

    'auth' => [
        // Failed login attempts allowed per (email + IP) before a temporary lockout.
        'max_login_attempts' => (int) env('AUTH_MAX_LOGIN_ATTEMPTS', 5),
        // Lockout window in seconds.
        'lockout_seconds' => (int) env('AUTH_LOCKOUT_SECONDS', 900),
    ],

    'files' => [
        'disk' => env('FILES_DISK', 'local'),
        'max_size_kb' => (int) env('FILES_MAX_SIZE_KB', 10240),
        // Detected (content-sniffed) MIME type => stored extension.
        'allowed_mime_types' => [
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ],
    ],

    'idempotency' => [
        // How long a completed response is replayable.
        'ttl_hours' => (int) env('IDEMPOTENCY_TTL_HOURS', 24),
        // A "processing" key older than this is considered abandoned (process crash).
        'abandon_after_seconds' => (int) env('IDEMPOTENCY_ABANDON_AFTER_SECONDS', 600),
    ],

    'audit' => [
        // Database triggers that make audit_logs / activity_events append-only.
        // Only disable when the migrating DB account cannot create triggers, and
        // then apply database/sql/audit_immutability.sql as a DBA.
        'db_triggers' => filter_var(env('AUDIT_DB_TRIGGERS', true), FILTER_VALIDATE_BOOL),
    ],

    'pagination' => [
        'default_per_page' => 25,
        'max_per_page' => 100,
    ],

    'suppliers' => [
        'ledger' => [
            /*
             * Supplier sub-ledger entry types that SupplierLedger::post() accepts
             * (values of Suppliers\Enums\LedgerEntryType). Stage 2.3 (purchasing)
             * enables exactly the types its documents post: purchase invoices,
             * payments, credit notes and the reversal of those entries. Opening
             * balances, supplier returns and manual adjustments stay disabled.
             */
            'enabled_entry_types' => array_values(array_filter(array_map('trim', explode(',', (string) env('SUPPLIER_LEDGER_ENTRY_TYPES', 'purchase_invoice,payment,credit_note,reversal'))))),
        ],
    ],

    'seed' => [
        // Organization created by the base seeder.
        'organization_code' => env('SEED_ORGANIZATION_CODE', 'ADS'),
        'organization_name' => env('SEED_ORGANIZATION_NAME', 'Auto Diag Solution (Pvt) Ltd'),
        // Local/testing demo accounts only. Never used in production.
        'demo_password' => env('SEED_DEMO_PASSWORD'),
    ],
];
