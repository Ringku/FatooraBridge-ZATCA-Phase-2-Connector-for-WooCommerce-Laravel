# 05 — Integrations: WooCommerce Plugin and Laravel SDK

Both live in **separate repositories** with their own release cycles. Neither contains ZATCA logic:
they map platform data into the API's canonical document and display results.

## 1. WooCommerce plugin

### Architecture

```
fatoorabridge-woocommerce/
  fatoorabridge-woocommerce.php      bootstrap, HPOS compatibility declaration
  src/
    Admin/        settings page, connect screen, order meta box, sync log screen
    Api/          HTTP client (wp_remote_*), auth, retries, error mapping
    Mapping/      OrderMapper, RefundMapper, TaxMapper (WC tax class → platform tax category)
    Jobs/         Action Scheduler handlers (issue, refund, retry, poll)
    Webhooks/     REST route receiving platform webhooks (HMAC-verified)
    Frontend/     QR + invoice links on thank-you page, My Account, emails
  languages/      ar, en (.pot)
```

- **Async by default:** uses **Action Scheduler** (bundled with WooCommerce), so checkout never waits
  on the platform or ZATCA (§18).
- **Secrets:** the API key is stored in `wp_options` (autoload off), encrypted with a key derived from
  `AUTH_KEY`/`SECURE_AUTH_SALT` where available. It is never printed in HTML or JS and never sent to
  the browser.
- **WordPress standards:** nonces + `current_user_can('manage_woocommerce')` on every admin action,
  `sanitize_*` on input, `esc_*` on output, `$wpdb->prepare`, order meta through the WC CRUD API
  (HPOS-safe), WPCS enforced by PHPCS in CI.

### Flow

```mermaid
sequenceDiagram
    participant WC as WooCommerce
    participant PL as Plugin
    participant AS as Action Scheduler
    participant API as Platform API
    participant Core as Compliance core
    Note over PL,API: One-time: merchant clicks Connect → platform OAuth-style consent → one-time code → plugin exchanges for store-scoped API key
    WC->>PL: order status → trigger status (configurable, e.g. processing/completed)
    PL->>AS: enqueue issue_invoice(order_id)
    AS->>PL: run job
    PL->>API: POST /invoices (Idempotency-Key: store:{id}:order:{id}:invoice, external_ref=order_id)
    API->>Core: issue (sync: sign + QR)
    API-->>PL: 201 {id, uuid, status: pending, qr}
    PL->>WC: save meta (id, uuid, qr, status), add order note
    Core-->>API: async report/clear result
    API-->>PL: webhook invoice.reported/cleared/rejected (HMAC)
    PL->>WC: update meta + note, admin notice if rejected
    WC->>PL: refund created
    PL->>AS: enqueue issue_credit_note(refund_id) if policy allows
    AS->>PL: run job
    PL->>API: POST /credit-notes (billing_reference = invoice id)
```

- **B2B vs B2C:** a customer VAT number captured at checkout (an optional field the plugin adds) leads
  to a standard invoice (clearance). Otherwise the plugin issues a simplified invoice. The rule is
  configurable, and the platform validates it again.
- **Fallback polling:** if webhooks can't reach the store (local or firewalled sites), a recurring
  Action Scheduler job polls `GET /invoices?filter[status]=pending&filter[source]=woocommerce`.
- **Features (§18):** connection test, sync log (mirrors platform submissions), manual
  issue/retry, PDF download through a short-lived signed URL, XML download for admins only, and error
  display using the platform's explanation text.
- **Compatibility matrix** (to confirm at Phase 12): supported WordPress / WooCommerce / PHP versions,
  HPOS on and off, block checkout and classic checkout.

## 2. Laravel SDK

Package `[vendor]/fatoorabridge-laravel` builds on a framework-agnostic core `[vendor]/fatoorabridge-php`, so
plain PHP apps can use it too (§1, "custom PHP applications").

```
php-core/                         laravel/
  Client.php (PSR-18 HTTP)          ServiceProvider (config, binding, facade)
  Resources/Invoices.php            config/fatoorabridge.php
  Resources/CreditNotes.php         Facade: Zatca::invoices()->create(...)
  Resources/DebitNotes.php          Webhook route macro + middleware (verify signature)
  Resources/Validation.php          Events: WebhookReceived, InvoiceCleared, ...
  Resources/Qr.php                  Testing: Zatca::fake(), assertions
  Resources/Webhooks.php (verify)
  DTO/  (typed request/response)
  Exceptions/ ApiException, ValidationException(errors[]), RateLimitException(retryAfter),
              AuthenticationException, IdempotencyException, TransportException
  Retry/ (transient-only, exponential + jitter, honours Retry-After)
```

```php
$invoice = $zatca->invoices()->create($data, idempotencyKey: "order-{$order->id}");
$zatca->invoices()->status($invoice->id);
$zatca->creditNotes()->create([...]);
$result = $zatca->validate($data);              // dry run
$zatca->webhooks()->verify($payload, $headers);  // throws on bad signature or stale timestamp
```

- **Automatic idempotency keys** for create calls when the caller doesn't supply one (UUIDv4,
  reused across that call's internal retries).
- **Timeouts:** connect 5 s and request 30 s by default, both configurable. **Logging hooks:** a
  PSR-3 logger with API keys and secrets redacted.
- **Test mode:** a `zk_test_` key targets sandbox EGS units. `Zatca::fake()` provides offline unit
  tests.
- **Laravel compatibility matrix** (Phase 13): the two latest major Laravel versions on supported PHP
  versions, tested in a CI matrix.
- **Version alignment:** SDK major version = API major version (`v1`).
