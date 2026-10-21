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
    | Calculation policy. Verified against XML Implementation Standard v1.2 (2023-05-19) §10:
    | half-up rounding, document totals at two decimals, and VAT category amounts rounded on
    | document level rather than summed from rounded line VAT (register item Z-XML-04).
    */
    'calculation' => [
        'scale' => 2,
        'rounding' => 'half_up',
        'vat_strategy' => 'per_category', // per_category (spec) | per_line
    ],

    'xml' => [
        // Used only when a document has no compliance version yet; see ComplianceVersionSeeder.
        'default_mapper' => 'zatca-ubl-1.2',
        // Unit of measure when a line has none (UN/ECE Rec 20 recommended, §11.2.6; PCE as in the §9.3 examples).
        'default_unit_code' => 'PCE',
    ],

    'validation' => [
        // 15 digits starting and ending with 3. REQUIRES OFFICIAL ZATCA VERIFICATION (Z-XML-06).
        'vat_number_pattern' => '/^3\d{13}3$/',
    ],

];
