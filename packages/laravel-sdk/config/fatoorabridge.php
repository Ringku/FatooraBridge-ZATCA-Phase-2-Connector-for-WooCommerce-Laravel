<?php

return [

    // FatooraBridge API base URL (HTTPS; http://localhost is accepted for development).
    'base_url' => env('FATOORABRIDGE_URL'),

    // API key from the FatooraBridge dashboard (Developers → API keys). Keep it in .env only.
    // Test keys issue test documents; live keys issue real tax documents.
    'api_key' => env('FATOORABRIDGE_API_KEY'),

    // Seconds per HTTP attempt.
    'timeout' => (float) env('FATOORABRIDGE_TIMEOUT', 30),

    // Retries for network errors, 429 and 5xx (only GETs and requests with an idempotency key).
    'retries' => (int) env('FATOORABRIDGE_RETRIES', 2),

    // Language of validation messages and ZATCA explanations: 'ar', 'en', or null for the app locale.
    'language' => env('FATOORABRIDGE_LANGUAGE'),

];
