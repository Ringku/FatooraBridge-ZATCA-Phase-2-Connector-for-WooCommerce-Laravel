# 04 — API Specification Outline

The contract lives in `openapi/openapi.yaml` (OpenAPI 3.1) and is the single source of truth: server request validation tests, SDK generation checks and developer-portal docs all read it. A CI job fails on breaking changes (`oasdiff breaking`).

## 1. Surfaces

| Surface | Prefix | Auth | Consumers |
|---------|--------|------|-----------|
| Public API | `/api/v1` | `Authorization: Bearer fb_live_…` / `fb_test_…` API key (scoped) | SDKs, WooCommerce, custom apps |
| App API | `/app/*` | Sanctum SPA session cookie + CSRF | Dashboard SPA |
| Admin API | `/admin/*` | Sanctum session + platform role + MFA required | Admin console |
| Webhooks in | `/hooks/{provider}` | Provider signature | Billing provider |

API key prefix encodes environment: a `fb_test_` key can only reach sandbox/simulation EGS units; `fb_live_` only production units.

## 2. Public API resources

| Method & path | Scope | Notes |
|---------------|-------|-------|
| `POST /api/v1/invoices` | `invoices:write` | Requires `Idempotency-Key`. Returns `202` + document (status `QUEUED`) |
| `GET /api/v1/invoices` | `invoices:read` | Cursor pagination, filters: `status`, `kind`, `from`, `to`, `number`, `external_ref` |
| `GET /api/v1/invoices/{id}` | `invoices:read` | Includes 3 separate statuses: local / sdk / zatca |
| `POST /api/v1/invoices/{id}/submit` | `invoices:submit` | For merchants using `auto_submit=false` |
| `POST /api/v1/invoices/{id}/retry` | `invoices:submit` | Only from `FAILED` (409 `SUBMISSION_NOT_RETRYABLE` otherwise); starts a new retry round with the identical signed XML |
| `GET /api/v1/invoices/{id}/submission` | `invoices:read` | Channel, status, attempts with ZATCA codes/messages verbatim plus catalog explanation (`label: "FatooraBridge interpretation"` when unverified) |
| `GET /api/v1/invoices/{id}/xml` | `invoices:read` | ZATCA-cleared XML once cleared, else the signed XML; `?variant=signed` forces ours; header `X-Fatoora-Xml-Variant` (signed URL redirect: later) |
| `GET /api/v1/invoices/{id}/pdf` | `invoices:read` | `application/pdf`, bilingual (Arabic first). 409 `DOCUMENT_NOT_SIGNED` before signing, 503 `PDF_UNAVAILABLE` while the renderer is down. Single-language variants and signed URLs are not built yet |
| `GET /api/v1/invoices/{id}/qr` | `invoices:read` | `{qr, profile, tags}` once signed (409 `DOCUMENT_NOT_SIGNED` before) |
| `GET /api/v1/invoices/{id}/qr.svg` | `invoices:read` | QR image (SVG) |
| `GET /api/v1/invoices/{id}/timeline` | `invoices:read` | Ordered technical events |
| `POST /api/v1/credit-notes` | `credit_notes:write` | Invoice body + `reason` (+ optional `reason_code`) + `original_invoice_id` (an invoice issued here: its number, issue date and kind are used, and its buyer when the note names none) or `original_invoice: {number, issue_date}` (issued elsewhere; `kind` then required). Credit notes on an invoice issued here may not exceed its open amount (`CREDIT_EXCEEDS_INVOICE`). Errors: `ORIGINAL_INVOICE_NOT_FOUND` (other organization/environment too), `ORIGINAL_INVOICE_NOT_ISSUED` (not signed), `ORIGINAL_INVOICE_KIND_MISMATCH` |
| `GET /api/v1/credit-notes[/{id}]`, `…/{id}/timeline|validation|qr|qr.svg|xml|pdf|submission`, `POST …/{id}/submit|retry` | `credit_notes:read` (`invoices:submit` for submit/retry) | Same as the invoice endpoints; responses add `billing_references` |
| `POST /api/v1/debit-notes` and the same read endpoints | `debit_notes:*` | As credit notes, without the amount cap |
| `POST /api/v1/validate` | `validate` | Dry-run full local validation, no persistence, no ZATCA call |
| `CRUD /api/v1/customers` | `customers:*` | |
| `CRUD /api/v1/products` | `products:*` | |
| `GET /api/v1/zatca/status` | `zatca:read` | EGS units, credential status, expiry, health colour |
| `POST /api/v1/zatca/onboarding` + sub-resources | `zatca:onboard` | Programmatic onboarding for agencies/enterprise |
| `GET /api/v1/submissions[/{id}]` | `submissions:read` | Raw submission attempts (sanitized) |
| `CRUD /api/v1/webhooks` · `POST /webhooks/{id}/rotate-secret` · `POST /webhooks/deliveries/{id}/replay` | `webhooks:*` | |
| `GET /api/v1/usage` | `usage:read` | Current period metrics vs plan limits |
| `GET /api/v1/ping` | any | Connection test (returns org, env, key scopes) |

## 3a. Dashboard: EGS onboarding (implemented, Phase 11)

Session auth (`/app`, `X-Organization-Id`), permission `egs.view` for reads and `egs.onboard` for writes. Every step answers with the session: `current_step`, `next_action`, `steps` (status, time, ZATCA request id). Failures return ZATCA's codes and messages verbatim with a catalog explanation.

| Endpoint | Notes |
|----------|-------|
| `GET /app/egs-units` | Units with status, invoice type, last ICV, certificate expiry (`expires_soon`) |
| `POST /app/egs-units` | `{name, environment, invoice_type: 1000|0100|1100, location, industry, branch_name?, common_name?, organization_unit?}` → 201 session. Checks CSR rules (422 `INVALID_CSR_INPUT`), the environment (422 `ZATCA_ENVIRONMENT_NOT_AVAILABLE` while unverified) and that sample documents from the organization profile validate (422 `ORGANIZATION_PROFILE_INCOMPLETE`) before any OTP is used |
| `GET /app/onboarding/{id}` | Session state |
| `POST /app/onboarding/{id}/compliance-csid` | `{otp}` (six digits, never stored) |
| `POST /app/onboarding/{id}/compliance-checks` | Sends the required sample set; re-runnable until all pass |
| `POST /app/onboarding/{id}/production-csid` | 409 `COMPLIANCE_CHECKS_REQUIRED` until all checks passed; on success the unit is active |
| `POST /app/egs-units/{id}/renew` | `{otp}`; new key and CSR; 409 `RENEWAL_REQUIRES_COMPLIANCE` when ZATCA answers 428 |

## 3. Create invoice — example

```http
POST /api/v1/invoices
Authorization: Bearer fb_test_xxx
Idempotency-Key: 6f1c…-order-1001
Content-Type: application/json

{
  "number": "INV-1001",
  "kind": "simplified",
  "egs_unit_id": "optional; default unit used if omitted",
  "issue_date": "2026-10-21",
  "issue_time": "14:05:00",
  "currency": "SAR",
  "customer": {"name": "…", "vat_number": null, "address": {}},
  "lines": [
    {"name": "Item A", "quantity": "2", "unit_price": "50.00", "vat_category": "S", "vat_rate": "15.00"}
  ],
  "allowance_charges": [{"type": "charge", "amount": "10.00", "vat_category": "S", "vat_rate": "15.00", "reason": "Delivery"}],
  "payment": {"means_code": "10"},
  "external_ref": "woo:1001",
  "auto_submit": true,
  "metadata": {"store": "main"}
}
```

```json
{
  "success": true,
  "data": {"id": "01J…", "uuid": "…", "number": "INV-1001", "status": "QUEUED",
           "statuses": {"local_validation": "pending", "sdk_validation": "pending", "zatca": "not_submitted"}},
  "request_id": "req_01J…"
}
```

Amounts are strings (decimal-safe). Field names are **our** API; mapping to ZATCA/UBL fields happens in the engine and follows the verified Data Dictionary.

## 4. Errors

```json
{
  "success": false,
  "error": {
    "code": "INVALID_INVOICE",
    "message": "Invoice validation failed.",
    "details": [{"code":"VAT_TOTAL_MISMATCH","field":"lines[0].vat_amount","severity":"error",
                 "message":"…","solution":"…","source":"internal"}]
  },
  "request_id": "req_01J…"
}
```

| HTTP | Codes |
|------|-------|
| 400 | `MALFORMED_REQUEST` |
| 401 | `UNAUTHENTICATED`, `API_KEY_REVOKED` |
| 403 | `INSUFFICIENT_SCOPE`, `ENVIRONMENT_MISMATCH`, `FEATURE_NOT_IN_PLAN` |
| 404 | `NOT_FOUND` (also for other tenants' ids — no existence leak) |
| 409 | `IDEMPOTENCY_KEY_REUSED` (same key, different body), `IDEMPOTENCY_IN_PROGRESS`, `DUPLICATE_DOCUMENT_NUMBER`, `INVALID_STATE_TRANSITION` |
| 422 | `INVALID_INVOICE`, `VALIDATION_FAILED` |
| 429 | `RATE_LIMITED`, `PLAN_QUOTA_EXCEEDED` (with `Retry-After`, `X-RateLimit-*`) |
| 5xx | `INTERNAL_ERROR` (never stack traces), `DEPENDENCY_UNAVAILABLE` |

Every response carries `X-Request-Id`; an incoming `X-Request-Id` is honoured if well-formed.

## 5. Idempotency (mandatory on all POSTs that create or submit)

1. Lookup `(org, endpoint, key)`.
2. Not found → insert `state=processing` (unique constraint arbitrates races) → execute → store response + `request_hash` → `completed`.
3. Found + same hash + completed → replay stored response (`Idempotent-Replayed: true`).
4. Found + different hash → `409 IDEMPOTENCY_KEY_REUSED`.
5. Found + processing → `409 IDEMPOTENCY_IN_PROGRESS`.
6. TTL 24h (configurable). A second, permanent guard is the DB uniqueness on `(org, document_type, number)` and `external_ref`.

## 6. Pagination, filtering, sorting

Cursor-based: `?limit=50&cursor=…` → `{"data":[…],"meta":{"next_cursor":"…"}}`. Filters as `?filter[status]=REJECTED`, sorting `?sort=-created_at` against an allow-list per resource.

## 7. Rate limits

Redis sliding window keyed by API key **and** by organization (both must pass). Limits come from the plan (`plan_features.api_rpm`). Separate, tighter bucket for `/validate` and auth endpoints. Quotas (invoices/month) are distinct from rate limits and return `PLAN_QUOTA_EXCEEDED` — configurable soft-limit behaviour so a merchant's checkout is not silently broken (grace + notification).

## 8. Webhooks (outbound)

Events: `invoice.created|validated|submitted|cleared|reported|rejected|failed`, `credit_note.created|cleared|reported|rejected`, `debit_note.*`, `onboarding.completed`, `certificate.expiring|expired`, `subscription.updated`.

```http
POST https://merchant.example/hooks/fatoora
Content-Type: application/json
FatooraBridge-Event-Id: evt_01J…
FatooraBridge-Signature: t=1761055500,v1=<hex hmac-sha256(secret, t + "." + body)>
```

```json
{"event":"invoice.cleared","event_id":"evt_01J…","api_version":"2026-10-01","timestamp":"2026-10-21T11:05:00Z",
 "organization_id":"…","data":{"invoice_id":"…","uuid":"…","number":"INV-1001","status":"CLEARED"}}
```

- **Outbox pattern:** the event row is written in the same DB transaction as the state change → dispatcher fans out to endpoints → no silent loss.
- Retries: exponential backoff with jitter (≈ 1m, 5m, 30m, 2h, 6h, 12h, 24h … up to 72h), then `failed` + dashboard alert; manual replay any time.
- Secret rotation: two active secrets during a grace window; both signatures sent (`v1=…,v1=…`).
- Receivers must dedupe by `event_id`; SDKs do it for them optionally.
- SSRF guard on endpoint URLs (HTTPS only, resolve and block private/link-local/metadata IPs at send time, no redirects).

## 9. Versioning policy

- URL major version (`/api/v1`). Additive changes only within v1.
- Date-based minor behaviour pinning via `FatooraBridge-Version` header for webhook payload shapes.
- Deprecations announced in changelog with `Deprecation`/`Sunset` headers ≥ 6 months ahead.
