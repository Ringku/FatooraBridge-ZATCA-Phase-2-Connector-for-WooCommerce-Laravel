# fatoorabridge/laravel

Laravel 11, 12 and 13 integration for the FatooraBridge API, on top of [`fatoorabridge/php-sdk`](../php-sdk): service provider, `Fatoora` facade, config, a test fake and a connection test command.

Not affiliated with, endorsed or certified by ZATCA.

```bash
composer require fatoorabridge/laravel
php artisan vendor:publish --tag=fatoorabridge-config   # optional
```

```dotenv
FATOORABRIDGE_URL=https://your-fatoorabridge-host
FATOORABRIDGE_API_KEY=fb_test_…        # test keys issue test documents; live keys real ones
FATOORABRIDGE_LANGUAGE=ar               # messages in Arabic; empty = app locale
```

```bash
php artisan fatoorabridge:ping
```

## Usage

```php
use FatooraBridge\Laravel\Facades\Fatoora;
use FatooraBridge\Sdk\Data\{InvoiceData, NoteData, PaymentMeans, VatCategory};

$invoice = Fatoora::invoices()->create(
    InvoiceData::simplified("INV-{$order->id}")
        ->customer($order->customer_name)
        ->line('Arabic coffee', quantity: '2', unitPrice: '50.00', vat: VatCategory::standard())
        ->paidBy(PaymentMeans::CARD)
        ->externalRef("order-{$order->id}"),
    idempotencyKey: "order-{$order->id}",
);

Fatoora::creditNotes()->create(
    NoteData::for($invoice->id, "CN-{$refund->id}", reason: $refund->reason)
        ->line('Arabic coffee', '1', '50.00', VatCategory::standard())
        ->paidBy(PaymentMeans::CARD),
);
```

Or inject `FatooraBridge\Sdk\Client`. Issue documents from a queued job, not inside the web request: processing at ZATCA continues in the background anyway, and the job can retry with the same idempotency key. All methods, errors and retry rules are described in the [php-sdk README](../php-sdk/README.md).

The client uses Laravel's bundled Guzzle with redirects disabled, so the API key is never forwarded. Failed requests (network errors, 5xx) are logged as warnings without the key or request bodies.

## Testing your application

```php
$fake = Fatoora::fake();

// ... run the code that issues documents ...

$fake->assertInvoiceCreated(fn (array $body) => $body['number'] === 'INV-1001');
$fake->assertCreditNoteCreated(fn (array $body) => $body['original_invoice_id'] === $invoiceId);
$fake->assertNothingCreated();

// Simulate API errors:
$fake->respond('POST /api/v1/invoices', 422, ['success' => false, 'error' => ['code' => 'INVALID_INVOICE', 'message' => '…', 'details' => [...]]]);
```

## Development

```bash
composer install          # uses ../php-sdk through a path repository
vendor/bin/phpunit        # Orchestra Testbench
```

With `FATOORABRIDGE_URL` and `FATOORABRIDGE_API_KEY` set, one test also calls a real API through Laravel's Guzzle.
