# 03 — API, Authentication, Multi-Tenancy, Webhooks

## 1. API architecture

- **Versioned path:** `/api/v1/...`. Breaking changes require `/v2`. Additive changes (new optional
  fields, new endpoints, new enum values documented as extensible) are allowed within v1.
- **Contract-first:** `openapi/v1.yaml` is the source of truth. CI fails if routes and the spec diverge
  (contract tests). The SDK and developer docs are generated from or checked against it.
- **Request pipeline (middleware order):**
  `AssignRequestId → ForceJson → AuthenticateApiKey|Sanctum → ResolveTenant → CheckEnvironment →
  RateLimit(tenant, key, plan) → Idempotency → EnforceScope → Controller → MeterUsage`
- **Envelope:**

```json
{ "success": true, "data": { }, "meta": { "pagination": { } }, "request_id": "req_01J..." }
```

```json
{ "success": false,
  "error": { "code": "INVALID_INVOICE", "message": "Invoice validation failed.",
             "details": [ { "code": "VAT_TOTAL_MISMATCH", "field": "tax_total", "severity": "error",
                            "message": "VAT total does not match invoice lines.",
                            "solution": "Recalculate VAT before submission.",
                            "source": "local_validation" } ] },
  "request_id": "req_01J..." }
```

  `details[].source` is one of `local_validation | sdk_validation | zatca`, so the three statuses
  required by §12 are never mixed together.
- **Pagination:** cursor-based (`?cursor=&limit=`, max 100). **Filtering:** `filter[status]=`,
  `filter[issued_at][gte]=`. **Sorting:** `sort=-issued_at`, using whitelisted fields only.
- **Status codes:** 200/201, **202 for accepted async work**, 400 malformed, 401, 403 scope/role, 404
  (also returned for cross-tenant IDs, so existence is never leaked), 409 idempotency conflict, 422
  validation, 429 with `Retry-After`, 5xx with no internals exposed.

### Idempotency (§40)

1. `Idempotency-Key` is **required** on every POST that creates documents or submissions, and optional
   elsewhere.
2. Key scope: `(organization_id, endpoint, key)`. The canonical request body is hashed with SHA-256.
3. First request: insert a row with status `processing` under a unique constraint, which closes the race.
4. Repeat with the same hash while processing → `409 IDEMPOTENCY_IN_PROGRESS`. Repeat after completion →
   replay the stored status and body. Same key with a different hash → `422 IDEMPOTENCY_KEY_REUSED`.
5. Retention is configurable (default 7 days). **Independently**, document uniqueness is also enforced
   by `(organization_id, source, external_ref)`, so a WooCommerce order can't produce two invoices
   even after its idempotency key expires.

### Endpoint outline (v1)

| Resource | Endpoints | Scope |
|---|---|---|
| Invoices | `POST /invoices` (create + issue; `?submit=true` default) · `GET /invoices` · `GET /invoices/{id}` · `POST /invoices/{id}/submit` · `POST /invoices/{id}/retry` · `GET /invoices/{id}/xml` · `GET /invoices/{id}/pdf` · `GET /invoices/{id}/qr` · `GET /invoices/{id}/timeline` | `invoices:write` / `invoices:read` |
| Credit notes | `POST /credit-notes` (requires `billing_reference` + `reason`) · `GET` list/show/xml/pdf/qr | `notes:write` / `notes:read` |
| Debit notes | Same as credit notes | `notes:*` |
| Drafts | `POST /invoices?issue=false` creates a mutable draft · `POST /invoices/{id}/issue` | `invoices:write` |
| Validate | `POST /validate` (dry run: full local validation, no numbering, no signing with a production key) | `validate` |
| Customers / Products | Standard CRUD | `catalog:*` |
| Tax rates | `GET /tax-rates`, CRUD for admins | `catalog:*` |
| Submissions | `GET /submissions` · `GET /submissions/{id}` (attempts, ZATCA messages, explanation) | `submissions:read` |
| ZATCA onboarding | `GET /zatca/egs-units` · `POST /zatca/egs-units` · `POST /zatca/egs-units/{id}/csr` · `POST /zatca/egs-units/{id}/compliance-csid` (body: OTP) · `POST .../compliance-checks` · `POST .../production-csid` · `POST .../renew` | `zatca:admin` (human-role-gated as well) |
| ZATCA status | `GET /zatca/status` (connection, certificates, health) | `zatca:read` |
| Webhooks | CRUD `/webhooks` · `POST /webhooks/{id}/rotate-secret` · `POST /webhooks/{id}/test` · `GET /webhooks/{id}/deliveries` · `POST /webhook-deliveries/{id}/replay` | `webhooks:*` |
| Usage | `GET /usage?period=` | `usage:read` |
| Integrations | `POST /integrations/woocommerce/connect` (exchanges a one-time connect code) · `GET /integrations/woocommerce/{store}/health` | `integrations:*` |

Exact request fields map to the canonical document DTO. They are finalized in Phase 4 against the
Data Dictionary (vF 2023-05-19 is the current one), not invented.

## 2. Authentication architecture

| Actor | Mechanism |
|---|---|
| Dashboard users | Laravel session (Sanctum stateful/web guard), Argon2id passwords, login throttling, MFA-ready (`TOTP` + recovery codes; enforcement can be per-tenant), secure cookies (`HttpOnly`, `Secure`, `SameSite=Lax`), CSRF tokens |
| API clients | **API keys**: `zk_live_<prefix>_<secret>` / `zk_test_...`. Only the prefix and an Argon2id/HMAC hash are stored. The key is shown once. Each key has scopes and an environment. Live keys only touch production EGS units and test keys only touch sandbox/simulation EGS units. |
| WooCommerce plugin | Same API key model, issued through the **connect flow** (one-time code → key scoped to that store with `integration:woocommerce` + `invoices:write`). The key never reaches the browser. |
| OAuth 2.0 | Deferred to P3 (Passport) for third-party platforms acting on behalf of merchants. Not needed for the MVP. |
| Platform admins | Separate guard, mandatory MFA, optional IP allowlist, all actions audited, impersonation with reason + audit + banner |

**Authorization:** Laravel Policies plus a permission matrix. Roles are seeded from the brief
(§7: platform, agency and merchant roles). Every controller action calls `authorize()`. API scopes
and user roles are both checked: an API key acts as a service principal with the intersection of
its scopes and its owner organization's plan entitlements.

## 3. Multi-tenant architecture

```mermaid
flowchart TB
    P[Platform] --> A1[Agency A] & A2[Agency B]
    P --> M0[Direct merchant org]
    A1 --> M1[Merchant org 1] & M2[Merchant org 2]
    M1 --> U1[Users / roles] & E1[EGS units] & D1[Documents]
```

**Tenant = organization.** An agency is a parent that is granted access to its child organizations.

Enforcement in depth:

1. **Resolution:** `ResolveTenant` middleware sets `TenantContext` from the API key's organization or
   from the user's selected organization (validated against memberships, or against agency membership
   + `organizations.agency_id`).
2. **Application layer:** a `BelongsToOrganization` trait adds a global scope and auto-fills
   `organization_id`. Querying a tenant model without context throws, so it fails closed.
3. **Database layer:** PostgreSQL **RLS** on every tenant table:
   `USING (organization_id = current_setting('app.org_id')::uuid)`. The app sets
   `SET LOCAL app.org_id` per transaction or job. Agency cross-client rollups run through dedicated
   read models with explicit `organization_id IN (...)` under an `app.agency_id` policy. Platform-admin
   access uses a separate DB role with audited `BYPASSRLS`.
4. **Storage:** object keys are prefixed `org/<organization_id>/...`, downloads only go through
   short-lived signed URLs issued after a policy check.
5. **Caches, queues, rate limits:** keys are namespaced by organization.
6. **Tests:** an automated **tenant isolation suite** generates, for every tenant model and every
   route, a cross-tenant access attempt that must return 404 or be blocked by RLS. It runs in CI and
   blocks merges.

## 4. Rate limiting (§41)

Redis sliding-window limiters per API key and per organization. Limits come from
`plan_entitlements`, not code. A separate global outbound limiter protects the Fatoora API. Limited
responses return `429` with `Retry-After` and `X-RateLimit-*` headers. Login and OTP endpoints have
their own brute-force limiters.

## 5. Webhook architecture

```mermaid
sequenceDiagram
    participant Core as Domain service
    participant DB as Postgres (outbox)
    participant Q as webhooks queue
    participant W as DeliverWebhook job
    participant C as Customer endpoint
    Core->>DB: state change + INSERT webhook_events (same transaction)
    DB-->>Q: outbox relay dispatches per subscribed endpoint
    Q->>W: deliver(event_id, endpoint_id)
    W->>W: SSRF guard (resolve DNS, block private/link-local/metadata IPs)
    W->>C: POST JSON + headers
    C-->>W: 2xx → delivered / non-2xx or timeout → retry with backoff
    W->>DB: webhook_deliveries row per attempt
    Note over W,DB: After max attempts → status=dead, alert, manual replay
```

- **Headers:** `X-Webhook-Id` (event_id), `X-Webhook-Timestamp`,
  `X-Webhook-Signature: v1=<hex(HMAC-SHA256(secret, timestamp + "." + body))>`. During rotation both
  the old and new signatures are sent (`v1=...,v1=...`) for the grace window. The SDK rejects
  timestamps older than 5 minutes (replay protection).
- **Payload (§48):** `{ "event": "invoice.cleared", "event_id": "...", "timestamp": "...", "data": { ... } }`.
  Only IDs and status are included, so consumers fetch details through the API. This keeps PII out of
  third-party logs.
- **Events:** as listed in §21, plus `invoice.validation_failed` and `webhook.endpoint_disabled`
  (an endpoint is auto-disabled after N consecutive dead events, with a notification).
- **Ordering:** not guaranteed. Payloads carry `occurred_at` and a document `version` so consumers can
  discard stale events.
- **No silent loss:** the transactional outbox ensures an event exists whenever its state change
  committed, and dead deliveries stay replayable.
