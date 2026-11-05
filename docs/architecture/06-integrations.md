# 06 — Platform Integrations: WooCommerce Plugin & Laravel SDK

## 1. WooCommerce plugin

### Principles
- **Thin client.** No XML, signing, QR generation or ZATCA calls in WordPress. The plugin maps Woo data → FatooraBridge API payload and displays results.
- No Composer runtime dependencies (avoids conflicts with other plugins); HTTP via `wp_remote_request`.
- Background work via **Action Scheduler** (bundled with WooCommerce) — never during checkout.
- Compatible with HPOS (High-Performance Order Storage); declares compatibility.
- WordPress Coding Standards (PHPCS WPCS), nonces, `current_user_can('manage_woocommerce')`, sanitize in / escape out, `$wpdb->prepare`.

### Flow

```mermaid
sequenceDiagram
    autonumber
    participant SH as Shopper
    participant WC as WooCommerce
    participant AS as Action Scheduler
    participant PL as Plugin
    participant FB as FatooraBridge API
    SH->>WC: place order
    WC-->>SH: thank-you page (no ZATCA wait)
    WC->>AS: on configured status (e.g. processing/completed) enqueue fb_issue_invoice(order_id)
    AS->>PL: run job
    PL->>PL: map order → payload (customer, lines, tax, shipping, discounts)
    PL->>FB: POST /api/v1/invoices  Idempotency-Key = site_id:order_id:invoice
    FB-->>PL: 202 {id, status}
    PL->>WC: save order meta (_fb_document_id, status)
    FB-->>PL: webhook invoice.reported (HMAC verified)
    PL->>WC: update meta, order note, QR on emails/my-account
    Note over PL,FB: Fallback poller (AS recurring) for orders without final status after N minutes
```

### Features (prompt §18)
| Area | Implementation |
|------|----------------|
| Connect account | Paste API key or "Connect" OAuth-style handshake (P1: key; P2: one-click connect issuing a store-scoped key) |
| Secret storage | API key + webhook secret in `wp_options` encrypted with a key derived from `AUTH_KEY`/`SECURE_AUTH_SALT`; never output to HTML/JS |
| Mapping | Tax class → VAT category/rate mapping screen; product/customer mapping by id; buyer VAT number checkout field (optional, for B2B) |
| Triggers | Auto (on chosen order status) / manual button on order screen / bulk action |
| Refunds | `woocommerce_order_refunded` → API refund event → server-side refund policy decides credit note (§05.6) |
| Display | Status column in orders list, meta box (status, QR, errors with fix text, retry button), PDF/XML download through signed URLs |
| Logs | Sync log table (custom table, pruned) + link to timeline in dashboard |
| Health | Connection test, webhook reachability test, Action Scheduler backlog warning |

### Testing
PHPUnit with WP test suite + WooCommerce test helpers; Playwright E2E against a dockerized WordPress pointing at a mocked FatooraBridge.

### Implementation status
Built in `packages/woocommerce-plugin` (see its README for the mapping table). Deviations from the plan above: status updates use polling (Action Scheduler, every 10 minutes and 60 s after sending) until webhooks exist; the sync log is the WooCommerce logger (source `fatoorabridge`) instead of a custom table; refunds are sent as credit notes directly (`POST /api/v1/credit-notes`), the server-side refund policy of §05.6 is not built yet; files are proxied through `admin-post.php` (capability + nonce for merchants, order ownership or order key for shoppers) instead of signed URLs. Tests so far: unit tests with WordPress/WooCommerce stand-ins and contract tests against the real API; the WP test suite and Playwright E2E are open.

## 2. Laravel SDK

Two packages so custom PHP apps get the same client:

```
packages/php-sdk       fatoorabridge/php-sdk      PSR-18 client, PHP ≥ 8.2, no framework deps
packages/laravel-sdk   fatoorabridge/laravel      ServiceProvider, Facade, config, webhook route + middleware, events
```

### Developer experience

```php
use FatooraBridge\Laravel\Facades\Fatoora;

$invoice = Fatoora::invoices()->create(
    InvoiceData::simplified('INV-1001')
        ->customer(name: 'Walk-in')
        ->line('Item A', qty: '2', unitPrice: '50.00', vat: VatCategory::standard('15.00')),
    idempotencyKey: "order-{$order->id}",
);

Fatoora::invoices()->submit($invoice->id);          // when auto_submit=false
Fatoora::invoices()->status($invoice->id);
Fatoora::creditNotes()->create(CreditNoteData::for($invoice->id, reason: 'Returned item')->fullAmount());
Fatoora::validate($invoiceData);                    // dry run
Fatoora::qr()->get($invoice->id);
Fatoora::webhooks()->verify($request);              // also auto via route middleware
```

### Architecture

```mermaid
flowchart LR
    APP["Merchant Laravel app"] --> F["Facade / injected Client"]
    F --> RES["Resources: Invoices, CreditNotes, DebitNotes, Customers, Products, Webhooks, Usage"]
    RES --> T["Transport (PSR-18)"]
    T --> MW["Middleware stack: auth · idempotency key · retry (idempotent only) · timeout · request-id · logging hook"]
    MW --> API["FatooraBridge /api/v1"]
    API -.webhook.-> WR["Webhook route + VerifySignature middleware → Laravel events (InvoiceCleared…)"]
```

- Typed DTOs + enums; responses hydrate into readonly objects.
- Exceptions: `AuthenticationException`, `ValidationException` (with `errors()`), `RateLimitedException` (`retryAfter`), `ConflictException`, `ServerException`, `NetworkException`.
- Retry only on network errors / 429 / 5xx, and only for requests that carry an idempotency key or are GETs.
- Test mode: `fb_test_` keys + `Fatoora::fake()` with assertion helpers (`assertInvoiceCreated`).
- Compatibility matrix tested in CI: supported Laravel majors × PHP versions (exact matrix fixed at Phase 13).
- Contract tests generated from `openapi.yaml` so SDK and server can't drift.

### Implementation status
Built in `packages/php-sdk` and `packages/laravel-sdk` (see their READMEs). Differences from the plan above: the transport middleware stack is a single retry loop in `Client`; the test fake is `Fatoora::fake()` with `assertInvoiceCreated` / `assertCreditNoteCreated` / `assertNothingCreated` on a `FakeTransport`; `Fatoora::webhooks()->verify()`, the webhook route and the `InvoiceCleared…` events are not built because the API does not send webhooks yet; contract tests run against a real API (`tests/Contract`) until an OpenAPI file exists. Customers, products and usage resources are not in the SDK because the API has no such public endpoints yet.
