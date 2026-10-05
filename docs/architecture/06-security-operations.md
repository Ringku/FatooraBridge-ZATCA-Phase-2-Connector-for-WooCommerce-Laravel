# 06 — Security, Observability, Backup, Retention

## 1. Security architecture

```mermaid
flowchart TB
    subgraph Perimeter
        WAF[WAF + TLS 1.2+/HSTS + DDoS] --> RL[Rate limits: IP, key, tenant]
    end
    subgraph App
        AUTHN[AuthN: sessions+MFA / hashed API keys] --> AUTHZ[AuthZ: policies + scopes + entitlements]
        AUTHZ --> TEN[Tenant context → global scopes → Postgres RLS]
        TEN --> INPUT[FormRequests, DTOs, XML built with DOM]
    end
    subgraph Secrets
        KV[KeyVault: envelope encryption<br/>KEK in KMS, DEK per credential]
        SM[Secrets manager: env secrets, DB creds]
    end
    subgraph Data
        PGE[(Postgres: encrypted volume, TLS, least-priv roles)]
        S3E[(Object storage: SSE-KMS, private, signed URLs)]
        AUD[(Audit log: INSERT-only role)]
    end
    App --> KV & SM & PGE & S3E & AUD
```

| Concern (§34, §60) | Control |
|---|---|
| Private keys, CSID secrets | Envelope-encrypted (AES-256-GCM DEK, KEK in KMS). Decrypted only inside `KeyVault::withPrivateKey()` in signing and submit workers. Never serialized into jobs (jobs carry the `certificate_id`). Never returned by the API (enforced by allowlisted resources, not by hiding fields). |
| Log and exception leakage | A Monolog processor redacts known keys (`otp`, `secret`, `private_key`, `binarySecurityToken`, `authorization`, `password`). Exceptions wrapping ZATCA calls strip request bodies. `APP_DEBUG=false` is asserted at boot in production. |
| Tenant isolation | Covered in 03 §3, including the CI isolation suite |
| CSRF / XSS | Laravel CSRF for the web guard. React escaping plus a strict CSP (nonce-based, no `unsafe-inline`). Sanitized rendering of any merchant-provided text in PDFs. |
| SQLi | Eloquent and query-builder bindings only. Raw SQL needs review and a lint rule. |
| SSRF | Webhook URLs: https only, DNS resolved and pinned, private/loopback/link-local/metadata ranges rejected, redirects not followed, short timeouts. The Fatoora client uses a fixed host allowlist. |
| File uploads (logos) | MIME + magic-byte check, size limit, re-encoded through an image library, SVG rejected or sanitized, stored privately and served via CDN with `Content-Disposition` |
| API keys | Prefix + hash only, scopes, environment binding, last-used tracking, rotation, leak scanning (GitHub secret-scanning partner pattern later) |
| Brute force | Login, OTP and API-key auth limiters, account lockout with notification |
| Headers | HSTS, CSP, `X-Content-Type-Options`, `Referrer-Policy`, `frame-ancestors 'none'` (white-label custom domains are served by the same app, not iframed) |
| CORS | API is server-to-server. CORS is disabled except for explicit dashboard origins. |
| Supply chain | `composer audit`, `npm audit`, Dependabot, container scanning (Trivy), pinned base images, signed images |
| Admin | Separate guard, mandatory MFA, impersonation audited, least privilege across platform roles |
| Queue security | Redis requires auth and TLS on a private network. Job payloads contain IDs only. |

A formal threat model (STRIDE over the issuance and onboarding flows) is a Phase 17 deliverable,
followed by an external penetration test before production launch.

### Audit log (§35)

`AuditLogger::record(action, resource, before, after, result)` is called from application services
(not controllers), with automatic actor, org, IP and request_id. Before/after diffs go through the
same redaction allowlist. Rows are append-only through DB grants. Monthly partitions are retained per
§4 below. Optional hash chaining (each row stores the hash of the previous one) gives tamper evidence.

## 2. Observability & monitoring

- **Structured JSON logs** with standard context on every line: `request_id`, `job_id`,
  `organization_id`, `document_id`, `submission_id`, `egs_unit_id`, `zatca_environment`. The
  request id is propagated into jobs and returned in the `X-Request-Id` header.
- **Support timeline (§36, §45):** `GET /admin/documents/{id}/timeline` merges audit rows, validation
  results, artifacts, submission attempts, ZATCA responses and webhook deliveries into one ordered
  view. Support search covers customer, number, UUID, request ID, submission ID, API key prefix, error
  code, date and status.
- **Metrics** (Prometheus/OpenTelemetry): API latency and error rate per route, issuance latency,
  ZATCA latency and outcome per environment, queue depth and age per queue, retry counts, webhook
  success rate, certificate days-to-expiry (minimum across tenants).
- **Errors:** Sentry (or equivalent) with PII scrubbing and the same redaction rules.
- **Health:** `/health/live` (process), `/health/ready` (DB, Redis, storage, KMS reachability).
  ZATCA reachability is a separate synthetic check so a ZATCA outage doesn't take pods out of the
  load balancer.
- **Alerts:** Fatoora error-rate spike, submission queue age above threshold, documents nearing the
  reporting deadline (Z14), certificate expiry, dead webhooks, failed jobs, 5xx rate, DB replication
  lag.
- **Horizon** for queue visibility (admin-only, behind the platform guard).

## 3. Backup & disaster recovery

| Asset | Mechanism | Target (assumption, to be confirmed) |
|---|---|---|
| PostgreSQL | Managed PITR (WAL archiving) + daily snapshots, cross-zone. Encrypted copy to a second region *within the approved residency boundary (D8)* | **RPO ≤ 5 min, RTO ≤ 4 h** |
| Object storage | Versioning + object lock (compliance mode) for issued-document artifacts + replication | RPO ≈ minutes |
| KMS keys | Provider-managed with deletion protection. Key policy prevents deletion by app roles. | — |
| Configuration | Infrastructure as Code in Git. Secrets in the secrets manager with versioning. | — |
| Redis | Treated as rebuildable. Queues are reconstructed from DB state (`submissions` with `next_attempt_at`), which is why submission state is never Redis-only. | — |

- **Restore testing:** quarterly automated restore into an isolated environment, plus a
  verification script (row counts, hash-chain integrity per EGS unit, artifact checksum sampling).
- **Secret recovery:** loss of the KEK makes the private keys unrecoverable, so the protection is
  KMS multi-region key replicas plus documented break-glass access. Worst case is re-onboarding the
  EGS units (new CSIDs). Historical documents remain verifiable because they embed their certificates.
- A runbook for each failure in §44 is a Phase 20 deliverable.

## 4. Data retention (§38) & privacy (§56)

| Data class | Examples | Default policy |
|---|---|---|
| Compliance | Issued documents, lines, signed/cleared XML, ZATCA responses, certificates (public) | Retained for the legally required period (**the period itself needs legal confirmation**), independent of subscription status. Read-only access after churn, plus a bulk export. |
| Audit | `audit_logs` | ≥ the compliance period |
| Operational | Drafts, idempotency keys, webhook deliveries, API request logs | 7–90 days, configurable |
| Temporary | OTP (never stored), onboarding scratch data, signed URLs | Minutes to hours |
| Logs | Application logs | 30–90 days in the log platform, redacted |

- Privacy features: tenant data export (JSON + XML/PDF archive), deletion of non-compliance personal
  data where legally permitted, data minimization in analytics (aggregates only, no buyer PII), and a
  cookie consent banner on the marketing and portal sites.
- Saudi PDPL and data-residency requirements → **legal review before commercial launch** (D8).
