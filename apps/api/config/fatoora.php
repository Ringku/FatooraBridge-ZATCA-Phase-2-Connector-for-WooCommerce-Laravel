<?php

return [

    'api' => [
        // Defaults until plan-based limits arrive with Billing (Phase 15).
        'rate_limits' => [
            'per_key_per_minute' => (int) env('FATOORA_API_RATE_PER_KEY', 120),
            'per_organization_per_minute' => (int) env('FATOORA_API_RATE_PER_ORG', 600),
        ],
    ],

    'auth' => [
        // Sign-up, login and MFA challenge requests per IP.
        'attempts_per_minute_per_ip' => (int) env('FATOORA_AUTH_RATE_PER_IP', 20),
    ],

    'idempotency' => [
        'ttl_hours' => (int) env('FATOORA_IDEMPOTENCY_TTL_HOURS', 24),
    ],

    /*
    | Interim calculation policy until compliance versions carry it (Phase 5).
    | REQUIRES OFFICIAL ZATCA VERIFICATION (register item Z-XML-04): rounding mode,
    | amount scale and whether VAT is computed per line or per category.
    */
    'calculation' => [
        'scale' => 2,
        'rounding' => 'half_up',
        'vat_strategy' => 'per_line', // per_line | per_category
    ],

    'validation' => [
        // 15 digits starting and ending with 3. REQUIRES OFFICIAL ZATCA VERIFICATION (Z-XML-06).
        'vat_number_pattern' => '/^3\d{13}3$/',
    ],

];
