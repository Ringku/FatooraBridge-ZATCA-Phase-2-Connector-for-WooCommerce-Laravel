# 07 — Security, Authentication & Multi-Tenancy

## 1. Authentication architecture

| Actor | Mechanism | Notes |
|-------|-----------|-------|
| Dashboard users | Sanctum SPA session (HttpOnly, Secure, SameSite=Lax cookie) + CSRF token | Same registrable domain for SPA and API |
| MFA | TOTP (P0, mandatory for platform admins and agency owners; optional → enforceable per org), WebAuthn (P2) | `mfa_factors` table; recovery codes hashed |
| Passwords | Argon2id, breached-password check (k-anonymity), min length 12 | |
| Brute force | Per-IP + per-account throttling, progressive delay, lockout notification | |
| API clients | API keys `fb_{live|test}_{random 32 bytes}`; only SHA-256 hash stored; shown once; scoped; optional IP allow-list; expiry optional | |
| Sessions | Rotate on login/privilege change; idle + absolute timeouts; "log out all sessions" | |
| Impersonation (support) | Explicit, time-boxed, reason required, read-only by default, banner shown, fully audited | |

## 2. Authorization

- Roles (prompt §7) via `spatie/laravel-permission` with **teams = organization_id**.
- Permissions are fine-grained verbs (`documents.create`, `documents.submit`, `credit_notes.approve`, `egs.onboard`, `api_keys.manage`, `billing.manage`, `audit.view` …); roles are bundles of permissions, editable by platform admin.
- Every controller action uses a Policy; route groups additionally require `EnsureOrganizationContext`.
- **Agency access**: an agency user acting on a client merchant gets the intersection of (their agency role) × (`agency_clients.access_level`). Access ends instantly when the agency link ends.
- Platform roles never implicitly bypass tenancy for writes; admin reads go through dedicated admin endpoints that are audited.

## 3. Multi-tenant architecture (Decision D3)

```mermaid
flowchart TB
    REQ["Request"] --> RES["Resolve tenant<br/>API key → org · session + X-Organization header → membership check"]
    RES --> CTX["TenantContext (request-scoped singleton)"]
    CTX --> GS["Eloquent global scope<br/>WHERE organization_id = ?"]
    CTX --> RLS["Transaction start:<br/>SET LOCAL app.org_id = ?"]
    GS --> DB[("PostgreSQL")]
    RLS --> DB
    DB --> POL["RLS policies on compliance tables<br/>USING (organization_id = current_setting('app.org_id')::uuid)"]
```

Defence in depth:
1. **App layer:** `BelongsToOrganization` trait adds global scope + auto-fills `organization_id`; creating a tenant model without context throws.
2. **DB layer:** Row-Level Security on `documents`, `document_lines`, `customers`, `products`, `egs_units`, `zatca_credentials`, `certificates`, `submissions`, `api_keys`, `webhook_*`, `audit_logs`. The app DB role is *not* table owner and has no `BYPASSRLS`. Queue jobs carry `organization_id` and set the context before touching data.
3. **Storage layer:** object keys are prefixed `org/{organization_id}/…`; downloads only through signed, short-lived URLs issued after a policy check.
4. **Cache layer:** all tenant cache keys prefixed with org id via a `TenantCache` wrapper.
5. **Tests:** a dedicated `TenantIsolationTest` suite iterates over every tenant-scoped API route and model, creates data in org A, authenticates as org B, and asserts 404/empty — new routes fail CI if not registered in the suite.

> Octane caveat: request-scoped singletons must be reset between requests; this is a key reason Octane is deferred until proven necessary.

### Implementation notes (Phase 3)

- `App\Modules\Tenancy\Contracts\TenantContext` (scoped singleton) is the single switch: it sets the Eloquent scope, `app.org_id` for RLS, and the spatie permission team. `ApplyDatabaseSessionContext` clears it at the start and end of every request.
- Dashboard: `ResolveSessionTenant` reads `X-Organization-Id`, requires an active membership in an active organization, and answers 404 otherwise. Public API: `AuthenticateApiKey` resolves the key through `fb_resolve_api_key()` and sets the tenant from the key.
- Both run before throttling and route-model binding (middleware priority in `bootstrap/app.php`).
- Database sessions are pinned to UTC (`config/database.php` → `timezone`); Laravel writes timestamps without an offset, so a server-local session zone would silently shift every `timestamptz`.
- Tests connect as the owner and take on the runtime role while a tenant is set (`DB_ASSUME_RUNTIME_ROLE`), so HTTP tests run under the same RLS as production.
- Breached-password checks run only in staging/production (the check calls an external service).
- MFA is enforced by `RequireMfaForPrivilegedRoles` on tenant routes for roles in `config/access.php` → `mfa_required_roles`.

## 4. Certificate / CSID / private-key security

```mermaid
flowchart LR
    BIZ["Signing / Onboarding services"] --> KO["KeyOperator interface<br/>sign(ref, digest) · createKeyPair(ref) · publicKey(ref)"]
    KO --> IMPL1["EnvelopeVault (P0)<br/>AES-256-GCM data keys, wrapped by master key from Docker secret"]
    KO -.later.-> IMPL2["AWS KMS / Secrets Manager"]
    KO -.later.-> IMPL3["Azure Key Vault / GCP Secret Manager / HashiCorp Vault"]
```

- Business code only ever holds a `vault_ref`. Private keys are decrypted in memory inside `EnvelopeVault`, used, and zeroed (best effort in PHP); never serialized into jobs, events, logs or exceptions.
- Note: ZATCA's curve (secp256k1 — **VERIFY Z-SEC-01**) is not supported by all cloud KMS signing APIs; the KMS adapter may therefore use KMS for *envelope key wrapping* rather than in-HSM signing. Design keeps both possible.
- Separate data-encryption keys per environment (sandbox/simulation/production) → credential cross-use is cryptographically impossible.
- `#[SensitiveParameter]` on all secret-bearing parameters; custom Monolog processor redacts known secret patterns (PEM blocks, `fb_live_`, base64 tokens > N chars in auth headers).
- Certificate monitoring: daily job checks `not_after`; alerts at 30/14/7/1 days; `certificate.expiring` webhook; health turns YELLOW → RED.
- Key rotation: master-key rotation re-wraps data keys without touching ciphertexts; CSID renewal creates a new credential row, old one kept (revoked) for audit.

## 5. OWASP controls (summary)

| Risk | Control |
|------|---------|
| Injection | Eloquent/query builder bindings only; raw SQL reviewed + static check |
| XSS | React escaping; strict CSP (no inline script), sanitize any rich text; PDF templates escape all data |
| CSRF | Sanctum CSRF for SPA; API keys are header-only (no cookies) |
| SSRF | Webhook URL validation + DNS-pinning at send time; ZATCA base URLs from allow-listed config only |
| XXE | XML parsing with `LIBXML_NONET`, no external entities, size limits |
| File uploads | Only logos/branding: MIME sniff + extension allow-list + size limit + re-encode images + random names + private bucket |
| Headers | HSTS, CSP, X-Content-Type-Options, Referrer-Policy, frame-ancestors none |
| CORS | Allow-list: dashboard origin(s) + white-label custom domains |
| Errors | Generic messages + request id externally; details only in logs/Sentry |
| Secrets in git | gitleaks in CI + pre-commit; `.env` never committed |
| Dependencies | composer/npm audit, Dependabot/Renovate, Trivy on images |
| Rate limiting/abuse | §04.7, plus WAF rules at edge |

## 6. Audit log

`audit_logs(id, occurred_at, actor_type, actor_id, organization_id, impersonator_id, ip, user_agent, action, resource_type, resource_id, before jsonb, after jsonb, result, request_id)`.

- Written via `Audit::record()` from Actions (not model observers alone, so the business intent is captured).
- `before/after` pass through a redactor; secret fields are replaced by `"[REDACTED]"`.
- Append-only: DB role lacks UPDATE/DELETE; optional hash-chaining (`prev_hash`) for tamper evidence (P2).

## 7. White-label

`branding_profiles(organization_id, brand_name, logo_key, favicon_key, colors jsonb, support_email, support_phone, custom_domain, domain_verified_at)`. The SPA loads branding by host name at boot; no platform brand is hard-coded in tenant-facing templates (emails, PDFs, dashboard). Custom domains: CNAME verification + automated TLS (Caddy/ACME or cloud LB managed certs).
