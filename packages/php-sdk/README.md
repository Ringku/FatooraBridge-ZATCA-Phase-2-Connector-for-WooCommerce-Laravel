# fatoorabridge/php-sdk

PHP client for the FatooraBridge API: issue ZATCA e-invoices, credit notes and debit notes from any PHP 8.2+ application. FatooraBridge builds the UBL XML, validates it, applies the cryptographic stamp and QR code and reports or clears it with ZATCA; this package only talks to the FatooraBridge API.

Not affiliated with, endorsed or certified by ZATCA. Laravel applications use [`fatoorabridge/laravel`](../laravel-sdk), which wraps this client.

```bash
composer require fatoorabridge/php-sdk
```

## Usage

```php
use FatooraBridge\Sdk\Client;
use FatooraBridge\Sdk\Data\{InvoiceData, NoteData, PaymentMeans, VatCategory};

$fatoora = new Client(apiKey: getenv('FATOORABRIDGE_API_KEY'), baseUrl: 'https://your-fatoorabridge-host', language: 'ar');

// Simplified tax invoice (B2C). Amounts are decimal strings; the API computes VAT and totals.
$invoice = $fatoora->invoices()->create(
    InvoiceData::simplified('INV-1001')
        ->customer('عميل نقدي')
        ->line('قهوة عربية 500 جم', quantity: '2', unitPrice: '50.00', vat: VatCategory::standard())
        ->paidBy(PaymentMeans::CARD)
        ->externalRef('order-1001'),
    idempotencyKey: 'order-1001',          // same key when you retry the same order
);

$invoice->status;                          // QUEUED: validation, stamp, QR and ZATCA run in the background
$invoice = $fatoora->invoices()->waitUntilFinal($invoice->id, timeoutSeconds: 60);
$invoice->isAccepted();                    // REPORTED / CLEARED (with or without warnings)

// Standard tax invoice (B2B): buyer VAT number, national address and supply date.
InvoiceData::standard('INV-1002')
    ->customer('شركة الأفق', vatNumber: '300000000000003', address: [
        'street' => 'طريق الملك فهد', 'building_number' => '1234', 'district' => 'العليا',
        'city' => 'الرياض', 'postal_code' => '12211', 'country_subentity' => 'Riyadh', 'country_code' => 'SA',
    ])
    ->suppliedOn('2026-11-05')
    ->line('Consulting', '1', '1000.00', VatCategory::standard());

// Credit note for an invoice issued through FatooraBridge (number, date, kind and buyer are taken over).
$fatoora->creditNotes()->create(
    NoteData::for($invoice->id, 'CN-1001', reason: 'Returned goods')
        ->line('قهوة عربية 500 جم', '1', '50.00', VatCategory::standard())
        ->paidBy(PaymentMeans::CARD),
);

// Zero-rated / exempt / out-of-scope lines need the exemption reason code that applies.
VatCategory::zeroRated('VATEX-SA-34-4', 'Qualifying medicines');

$fatoora->validate($draft);                // dry run, nothing stored or sent
$fatoora->invoices()->validation($id);     // issues with suggested fixes, per layer
$fatoora->invoices()->pdf($id);            // bilingual PDF bytes
$fatoora->invoices()->xml($id);            // cleared XML once cleared, else signed XML
$fatoora->invoices()->qr($id);             // base64 TLV + decoded tags
$fatoora->invoices()->list(['status' => 'REJECTED']);
```

## Errors

| Exception | When |
|-----------|------|
| `ValidationException` (422) | Refused input; `errors()` per field, `codes()` e.g. `BUYER_REQUIRED`, `CREDIT_EXCEEDS_INVOICE` |
| `ConflictException` (409) | Duplicate number or external reference, idempotency key reused with another body |
| `AuthenticationException` (401) / `AuthorizationException` (403) | Wrong, revoked or expired key / missing scope |
| `NotFoundException` (404) | No such document in this organization and environment |
| `RateLimitedException` (429) | `retryAfter` seconds |
| `ServerException` (5xx), `NetworkException` | Retried automatically first |

Every exception carries `errorCode`, `details` and the `requestId` to quote to support.

## Behaviour

- **Retries** only on network errors, 429 and 5xx, and only for GET requests or requests with an idempotency key. Every write sends one (a random UUID unless you pass yours), so a retry can never create a second document. Default: 2 retries with exponential backoff and jitter; Retry-After is respected.
- **Transport**: `CurlTransport` (built in, verifies TLS, never follows redirects) or any PSR-18 client through `Psr18Transport`.
- **Logging**: `$client->onRequest(fn (array $entry) => …)` gets method, path, status, request id, attempt and duration, never the key or bodies.
- **Testing**: `new Client($key, $url, new FakeTransport)` records requests and answers with plausible responses; queue errors with `push()` / `pushNetworkError()`.

## Development

```bash
composer install
vendor/bin/phpunit --testsuite unit
FATOORABRIDGE_API_URL=http://127.0.0.1:8000 FATOORABRIDGE_API_KEY=fb_test_… vendor/bin/phpunit --testsuite contract
```

The contract tests need a running API with a queue worker and a test key with `invoices:*`, `credit_notes:*`, `debit_notes:*` and `validate`.

Webhook verification is not part of the SDK yet: the API does not send webhooks (roadmap phase 13).
