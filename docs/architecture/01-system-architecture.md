# 01 — System, Module, Queue and Deployment Architecture

## 1. System architecture

```mermaid
flowchart TB
    subgraph Clients
        WOO[WooCommerce plugin]
        SDK[Laravel SDK / PHP]
        EXT[Any platform via REST]
        UI[Merchant / Agency dashboard<br/>React + Inertia]
        ADM[Platform admin]
    end

    subgraph Edge
        LB[Load balancer / WAF / TLS]
        NGX[Nginx]
    end

    subgraph App["Laravel modular monolith (stateless)"]
        WEB[Web + Inertia controllers]
        API[REST API /api/v1]
        subgraph Core["Compliance core (no HTTP knowledge)"]
            INV[Invoice engine]
            UBL[UBL/XML engine]
            VAL[Validation engine]
            SIG[Signing + Hash]
            QR[QR/TLV engine]
            CV[Compliance versions]
        end
        ZC[ZATCA gateway client]
    end

    subgraph Workers["Queue workers (Horizon)"]
        WSUB[zatca-submit]
        WHK[webhooks]
        WPDF[pdf / artifacts]
        WMON[monitoring / scheduler]
    end

    SDKV[sdk-validator sidecar<br/>official ZATCA SDK, Java]
    PG[(PostgreSQL<br/>RLS enabled)]
    RD[(Redis<br/>queue, cache, locks, rate limits)]
    S3[(S3-compatible object storage<br/>XML, PDF, encrypted)]
    KMS[KeyVault<br/>KMS / Vault]
    FAT[[ZATCA Fatoora APIs<br/>developer-portal / simulation / core]]
    CWH[[Customer webhook endpoints]]

    WOO & SDK & EXT --> LB
    UI & ADM --> LB
    LB --> NGX --> WEB & API
    WEB & API --> Core
    Core --> PG & S3 & KMS
    API --> RD
    Core -. enqueue .-> RD
    RD --> Workers
    WSUB --> ZC --> FAT
    WSUB --> SDKV
    WHK --> CWH
    Workers --> PG & S3
```

**Key properties**

- **One compliance core.** WooCommerce, the SDK and the raw API all reach the same `InvoiceService`.
  Integrations only map their own data into the canonical invoice DTO.
- **Stateless app nodes.** Sessions, cache, locks and queues live in Redis, files live in object
  storage, so nodes scale horizontally.
- **Outbound calls only from workers.** No user request waits on ZATCA (brief §22). The one
  exception is onboarding, where a user deliberately triggers an OTP exchange and gets a progress UI.
- **Egress allowlist.** Only workers can reach Fatoora hosts. Customer webhook delivery goes through an
  SSRF-guarded HTTP client (see 06).

## 2. Module architecture

Every module is a namespace under `app/Modules/<Module>` with the same internal layout, and modules
talk to each other only through their public services, DTOs and events.

```
app/Modules/<Module>/
  Domain/          Entities (Eloquent models), Value Objects, Enums, domain events
  Application/     Services / actions (use cases), DTOs, policies
  Infrastructure/  External adapters (HTTP clients, storage, KMS), repositories where useful
  Http/            Thin controllers, FormRequests, API Resources (only if the module is exposed)
  Jobs/            Queue jobs
  Tests/           Module-scoped unit tests (feature tests live in /tests)
```

The brief lists 38 modules. Several of them are thin and are merged here so they don't become
empty abstractions:

| Bounded context | Modules (brief §5) | Responsibility |
|---|---|---|
| **Identity & Access** | Auth, Users, Roles/Permissions | Login, MFA-ready, sessions, roles, policies |
| **Tenancy** | Organizations, Agencies, Merchants, Settings | Tenant hierarchy, tenant context, branding (white-label) |
| **Commercial** | Subscriptions, Billing, Usage | Plans (data-driven), entitlements, metering, payment provider adapter |
| **Developer access** | API, APIKeys, Webhooks | Keys and scopes, idempotency, rate limits, webhook endpoints and deliveries |
| **Catalog** | Customers, Products, Taxes | Buyer master data, product master data, tax categories and rates |
| **Invoicing** | Invoices, CreditNotes, DebitNotes, Refunds | Canonical document model, numbering, lifecycle state machine, refund policy |
| **Compliance core** | XML/UBL, Validation, Signing, QR, Compliance | Pure, deterministic engines plus versioned compliance profiles |
| **ZATCA gateway** | ZATCA, Onboarding, Reporting, Clearance | EGS units, CSR/CSID, Fatoora HTTP client, submissions, response parsing, error catalogue |
| **Integrations** | WooCommerce, LaravelSDK | Server-side connector endpoints and mappings. The plugin and SDK themselves live in separate repos. |
| **Operations** | Audit, Logs, Notifications, Support, Administration | Append-only audit log, timeline, notifications, support search, admin tools, feature flags |

**Dependency rule:** `Http → Application → Domain`. `Infrastructure` implements interfaces declared in
`Application`. The compliance core depends on nothing but its DTOs and the compliance profile, which
makes it testable with golden files.

### Credit/debit notes as one document model

Invoices, credit notes and debit notes share about 95% of their structure (UBL `Invoice` with a
different `InvoiceTypeCode`, plus a billing reference for notes). The brief lists separate tables
(`credit_notes`, `credit_note_lines`, ...). The recommendation is **one `documents` table with a
`document_type` enum**, because:

- one hash chain (PIH) runs across all document types per EGS unit, so they have to be serialized
  together anyway;
- one state machine, one submission pipeline, one validation path;
- the API still exposes separate `/invoices`, `/credit-notes` and `/debit-notes` resources.

Type-specific data (billing reference, reason) sits in nullable columns guarded by a DB `CHECK`. If
you prefer physically separate tables, decide that at approval time.

## 3. Queue architecture

Redis queues are managed by Laravel Horizon. Each queue has its own worker pool so one slow
dependency can't starve the others.

| Queue | Jobs | Concurrency notes | Retry policy |
|---|---|---|---|
| `zatca-submit-sandbox` / `zatca-submit-production` | `SubmitDocumentToZatca` | Separate pools per environment, so production can never consume sandbox jobs. Global rate limiter in front of Fatoora. | Max 8 attempts, exponential backoff with jitter (30 s → about 2 h). Transient errors only (timeouts, 5xx, 429, DNS). 4xx validation rejections fail immediately. |
| `zatca-onboarding` | CSID requests, compliance-check batch | Low volume | Max 3, manual retry from the UI |
| `sdk-validate` | `RunSdkValidation` | CPU-bound, small pool | Max 2. Advisory, never blocks submission unless a tenant setting says so. |
| `webhooks` | `DeliverWebhook` | High fan-out | Max 10 over about 24 h, then `dead`, replayable |
| `artifacts` | `RenderPdf`, `StoreArtifact` | CPU-bound | Max 3 |
| `notifications` | Mail, in-app | — | Max 5 |
| `monitoring` | Certificate expiry scan, stuck-submission sweep, health scanner, usage rollups | Scheduler-driven, `withoutOverlapping` | Idempotent re-runs |
| `default` | Everything else | — | Max 3 |

**Rules**

- Every job has `tries`, `backoff()`, `failed()` → a terminal DB state plus an admin-visible
  failure record. Infinite retries are not allowed.
- Jobs carry `request_id`, `organization_id` and `document_id`. A job middleware restores tenant
  context and log context.
- Jobs are idempotent. `SubmitDocumentToZatca` takes a row lock on the submission and exits if the
  state is already terminal.
- Failed jobs go to a Postgres-backed failed-job table with alerting.
- **Stuck-submission sweeper:** submissions in `SUBMITTED` with no response after N minutes are
  re-queued. A submission whose outcome is ambiguous (timeout after send) is resent with the *same*
  signed XML and UUID. How ZATCA handles a duplicate submission →
  `REQUIRES OFFICIAL ZATCA VERIFICATION`.
- **Simplified-invoice deadline:** the sweeper raises an alert when a document approaches the
  reporting deadline (commonly cited as 24 h after issuance → `REQUIRES OFFICIAL ZATCA VERIFICATION`;
  stored as a compliance-profile parameter, not a constant).

## 4. Deployment architecture

```mermaid
flowchart LR
    subgraph CI["GitHub Actions"]
        T[lint · PHPStan · Pint · tests · SCA · container scan]
        B[build immutable image]
    end
    REG[(Container registry)]
    subgraph ENV["Each environment: test / staging / production"]
        direction TB
        LB2[LB + WAF]
        WEBP[web pods<br/>php-fpm or Octane + nginx]
        WRK[worker pods<br/>Horizon, per-queue]
        SCH[scheduler<br/>single replica]
        SDKC[sdk-validator]
        PGM[(Postgres primary)]
        PGR[(read replica, later)]
        RDS[(Redis, HA)]
        OBJ[(Object storage)]
        SEC[Secrets manager / KMS]
    end
    T --> B --> REG --> WEBP & WRK & SCH
    LB2 --> WEBP
    WEBP & WRK --> PGM & RDS & OBJ & SEC
    PGM -.-> PGR
    WRK --> SDKC
```

- **The same image runs as web, worker and scheduler**, chosen by the entrypoint command.
- **Local:** Docker Compose (app, nginx, postgres, redis, minio, mailpit, sdk-validator).
- **Production target:** a managed container platform (ECS/Kubernetes or equivalent) in the region
  chosen under decision **D8**. Kubernetes is not required on day one.
- **Octane:** a later optimization only, after the code has been audited for request-state leaks
  (tenant context is static state, which is a classic Octane bug).
- **Environment isolation (brief §43):** each environment has its own database, Redis, bucket, KMS
  key and secrets. The ZATCA environment (`developer-portal` / `simulation` / `core`) is bound to
  the **EGS unit record** and to the credentials stored with it, so a sandbox CSID can't be used
  against production and vice versa. The current environment is always shown in the UI header.
- **Migrations:** expand → migrate → contract. They run as a one-off release job before rollout.
