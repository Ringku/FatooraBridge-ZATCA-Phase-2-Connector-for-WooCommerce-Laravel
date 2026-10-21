<?php

use App\Modules\ComplianceEngine\Validation\BusinessRules\BuyerRules;
use App\Modules\ComplianceEngine\Validation\BusinessRules\DocumentRules;
use App\Modules\ComplianceEngine\Validation\BusinessRules\SellerRules;
use App\Modules\ComplianceEngine\Validation\BusinessRules\VatRules;

return [

    'api' => [
        // Defaults until plan-based limits arrive with Billing (Phase 15).
        'rate_limits' => [
            'per_key_per_minute' => (int) env('FATOORA_API_RATE_PER_KEY', 120),
            'per_organization_per_minute' => (int) env('FATOORA_API_RATE_PER_ORG', 600),
            'validate_per_minute' => (int) env('FATOORA_API_RATE_VALIDATE', 30),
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

    // Envelope encryption for private keys and CSID secrets. The master key (32 random bytes,
    // base64) must come from a secret store in production, never from the repository.
    'vault' => [
        'master_key' => env('FATOORA_VAULT_MASTER_KEY'),
        'key_version' => (int) env('FATOORA_VAULT_KEY_VERSION', 1),
    ],

    'signing' => [
        // Sign documents automatically once local validation passes.
        'auto' => (bool) env('FATOORA_SIGN_AUTOMATICALLY', true),
    ],

    // Private disk for signed XML and PDFs (S3-compatible in production).
    'artifacts' => [
        'disk' => env('FATOORA_ARTIFACT_DISK', 'local'),
    ],

    'xml' => [
        // Used only when a document has no compliance version yet; see ComplianceVersionSeeder.
        'default_mapper' => 'zatca-ubl-1.2',
        // Unit of measure when a line has none (UN/ECE Rec 20 recommended, §11.2.6; PCE as in the §9.3 examples).
        'default_unit_code' => 'PCE',
    ],

    'validation' => [
        // 15 digits starting and ending with 3 (XML Std v1.2 BR-KSA-40/44).
        'vat_number_pattern' => '/^3\d{13}3$/',

        // Validate every new document in the background (queue "validation").
        'on_create' => (bool) env('FATOORA_VALIDATE_ON_CREATE', true),

        // Business rule groups run on every document (validation layer 2).
        'business_rules' => [
            SellerRules::class,
            BuyerRules::class,
            DocumentRules::class,
            VatRules::class,
        ],
        // Individual issue codes switched off. The SDK_* compatibility warnings describe
        // behaviour of ZATCA SDK 3.0.8 that the ZATCA sandbox does not share (verified
        // 2026-10-21, docs/zatca-sources/sandbox-runs); set FATOORA_DISABLED_RULES= to see them.
        'disabled_rules' => array_filter(explode(',', (string) env('FATOORA_DISABLED_RULES', 'SDK_MULTIPLE_ALLOWANCE_CHARGES,SDK_STANDARD_WITH_EXEMPTIONS,SDK_LINE_VAT_NOT_EXACT'))),

        // UBL 2.1 Invoice XSD (layer 3). The ZATCA SDK ships one under Data/Schemas/xsds.
        'ubl_xsd' => env('FATOORA_UBL_XSD'),

        // Official ZATCA SDK (layer "zatca_sdk"). Unset = unavailable, never "passed".
        'sdk' => [
            'home' => env('FATOORA_SDK_HOME'),
            'java' => env('FATOORA_SDK_JAVA', 'java'),
            'timeout' => (int) env('FATOORA_SDK_TIMEOUT', 90),
            'run_on_create' => (bool) env('FATOORA_SDK_ON_CREATE', false),
            // Rules an unsigned document must fail; re-checked after signing (Phase 7/8).
            'deferred_until_signed' => ['BR-KSA-27', 'BR-KSA-28', 'BR-KSA-29', 'BR-KSA-30', 'BR-KSA-60'],
        ],
    ],

];
