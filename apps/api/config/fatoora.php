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

];
