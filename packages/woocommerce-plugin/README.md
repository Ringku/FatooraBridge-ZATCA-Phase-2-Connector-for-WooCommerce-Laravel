# FatooraBridge for WooCommerce (`packages/woocommerce-plugin`)

WordPress plugin that turns WooCommerce orders into invoices and refunds into credit notes through the FatooraBridge public API. Design: [docs/architecture/06-integrations.md](../../docs/architecture/06-integrations.md) §1. User-facing description: [readme.txt](readme.txt).

## Principles

- **Thin client.** No XML, signing, QR generation or ZATCA calls in WordPress. The plugin maps order data to the API payload and shows the results.
- **No runtime Composer dependencies.** HTTP with `wp_remote_request`, its own autoloader. Composer is only used for PHPUnit.
- **Background only.** Issuing, credit notes and status checks run as Action Scheduler jobs, never during checkout.
- **HPOS-safe.** Order data is read and written only through WooCommerce CRUD.
- **Never guess tax.** When WooCommerce's tax setup cannot produce a correct invoice (unmapped tax class, VAT not charged on a standard-rated line, VAT charged on a zero-rated line, rate mismatch, non-SAR currency), nothing is sent and the order shows "Needs attention" with the reason.

## Flow

| Event | What happens |
|-------|--------------|
| Order reaches a trigger status (default: processing, completed) or the merchant presses "Issue e-invoice" / bulk action | `fatoorabridge_issue_invoice` job → `POST /api/v1/invoices` |
| Order refunded | `fatoorabridge_issue_credit_note` job → `POST /api/v1/credit-notes` with `original_invoice_id` |
| 60 s after sending, and every 10 minutes for documents in progress | `GET` the document; on a final status the QR code SVG is cached; on `VALIDATION_FAILED` / `REJECTED` the issues are stored |
| Network error, 429, 5xx | Retried up to 6 times with exponential backoff (Retry-After respected) |
| 4xx input errors | "Needs attention" with the API's issues; not retried until the order changes |

- **External reference** `woo:{store-id}:order:{id}` / `woo:{store-id}:refund:{id}`: the API refuses a second document for the same reference, and the plugin then recovers the existing one.
- **Idempotency key**: the reference plus a hash of the payload, so an unchanged retry is answered from the API's cache and a corrected order is sent again.
- **Store id**: generated on activation and kept on uninstall, so a reinstalled plugin can never issue a second invoice for an order.

## Mapping

| WooCommerce | API |
|-------------|-----|
| Order with buyer VAT number (classic field `_billing_fatoorabridge_vat_number` or block field `_wc_billing/fatoorabridge/vat_number`) | `kind: standard`, buyer name, VAT number and national address; `supply_date` = completed date (else issue date) |
| Other orders | `kind: simplified`, buyer name when known |
| Paid date (else created date) | `issue_date` / `issue_time` in Asia/Riyadh |
| Line items | `quantity`, `unit_price` = subtotal / quantity (6 decimals), `discount` = subtotal − total (coupons) |
| Shipping lines | One line each (free shipping omitted), VAT treatment of the configured tax class |
| Positive fees / negative fees | A line / a document-level allowance |
| Tax class | VAT category, rate, exemption code and text from the settings, checked against the tax WooCommerce charged (±0.5 percentage points) |
| Payment gateway | Payment means code (cod → 10, bacs → 30, others → default 48) |
| Refund lines (or one line for an amount-only refund when the order has a single VAT treatment) | Credit note lines; reason from the refund |

## Development

```bash
cd packages/woocommerce-plugin
composer install                    # PHPUnit only
vendor/bin/phpunit --testsuite unit # WordPress/WooCommerce stand-ins in tests/bootstrap.php
```

Contract tests send real requests to a running FatooraBridge API (test key with `invoices:*` and `credit_notes:*` scopes, queue worker running) and check that the API accepts the payloads and its validation passes:

```bash
FATOORABRIDGE_API_URL=http://127.0.0.1:8000 FATOORABRIDGE_API_KEY=fb_test_… vendor/bin/phpunit --testsuite contract
```

Translations: `languages/*.pot` and `languages/fatoorabridge-for-woocommerce-ar.po` are the sources. After editing the `.po`, run `python bin/compile-mo.py languages/fatoorabridge-for-woocommerce-ar.po` (or `wp i18n make-mo languages`).

Distribution: everything listed in `.distignore` (tests, Composer files, `bin/`) stays out of the plugin zip.

## Not done yet

- Smoke and E2E tests inside a real WordPress + WooCommerce install (WordPress test suite, Playwright against a dockerized WordPress), and PHPCS with the WordPress Coding Standards.
- Webhooks from FatooraBridge (the plugin polls until the outbox/webhooks of roadmap phase 13 exist).
- Non-SAR orders (exchange rate), one-click connect.
