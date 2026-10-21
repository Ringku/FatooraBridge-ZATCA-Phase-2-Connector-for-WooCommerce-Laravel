# 01 — System Architecture

## 1. Context diagram

```mermaid
flowchart TB
    subgraph Clients["Channels"]
        WOO["WooCommerce Plugin<br/>(merchant's WordPress)"]
        LSDK["Laravel SDK<br/>(merchant's Laravel app)"]
        PHP["Custom PHP / any HTTP client"]
        DASH["Merchant / Agency Dashboard<br/>(React SPA)"]
        ADMIN["Platform Admin Console<br/>(React SPA, separate route tree)"]
    end

    subgraph Edge["Edge"]
        LB["Load balancer / TLS / WAF"]
        NGX["Nginx"]
    end

    subgraph Core["FatooraBridge Core (Laravel modular monolith)"]
        API["HTTP layer<br/>/api/v1 (API keys)  ·  /app (Sanctum session)"]
        DOM["Domain modules<br/>Tenancy · Documents · Catalog · Billing · Webhooks"]
        ENG["Compliance Engine<br/>Canonical model → UBL/XML → Validation → Hash/Sign → QR"]
        GW["ZATCA Gateway<br/>Onboarding · Compliance · Reporting · Clearance"]
        WRK["Queue workers (Horizon)"]
        SCH["Scheduler"]
    end

    subgraph Data["State"]
        PG[("PostgreSQL")]
        RD[("Redis<br/>queues · cache · locks · rate limits")]
        S3[("S3-compatible object storage<br/>XML · PDF · responses (encrypted)")]
        KMS["SecretVault<br/>(env master key → KMS later)"]
    end

    SDKV["zatca-sdk-validator<br/>(official ZATCA toolbox sidecar, no internet)"]
    ZATCA["ZATCA Fatoora APIs<br/>developer-portal · simulation · core"]
    MER["Customer webhook endpoints"]

    WOO & LSDK & PHP --> LB
    DASH & ADMIN --> LB
    LB --> NGX --> API
    API --> DOM --> ENG
    DOM --> WRK
    WRK --> ENG
    WRK --> GW --> ZATCA
    WRK --> SDKV
    WRK --> MER
    SCH --> WRK
    DOM & ENG & GW --> PG
    WRK --> RD
    API --> RD
    ENG --> S3
    GW --> KMS
    ENG --> KMS
```

## 2. Request path vs. work path

| Path | Synchronous (in request) | Asynchronous (queued) |
|------|--------------------------|-----------------------|
| `POST /api/v1/invoices` | Auth, scope check, idempotency lookup, schema validation of payload, business-rule pre-validation, persist `documents` row in `DRAFT`/`QUEUED`, return `202` with id | Number allocation (ICV), XML build, local validation, SDK validation, hash/sign, QR, submit, response handling, webhooks, PDF |
| `POST /api/v1/validate` | Full local validation (no signing, no ZATCA call) — bounded time | — |
| Woo checkout | Nothing ZATCA-related | Plugin enqueues via Action Scheduler → API call → core queue |

> Optional `?wait=10` long-poll on create lets developers get the final status for low-latency integrations without blocking a web worker indefinitely (bounded, defaults off).

## 3. Technology stack (proposed — Decision D1/D2)

| Layer | Choice | Reason |
|-------|--------|--------|
| Language | PHP 8.4 | Current stable; typed enums, readonly classes, property hooks |
| Framework | Laravel 13.x (verify at kickoff) | Queues, Horizon, Sanctum, Policies, Events built in |
| Runtime | PHP-FPM for API; Octane (FrankenPHP) *only after* load testing proves benefit | Octane adds state-leak risk in a multi-tenant app; adopt deliberately |
| DB | PostgreSQL 17 | Transactions, RLS, JSONB, partial indexes, partitioning for logs |
| Cache/Queue | Redis 7 (or Valkey) | Horizon, distributed locks, rate limiting |
| Object storage | S3-compatible (AWS S3 / MinIO in dev) | Externalized, versioned, SSE |
| Dashboard | React 19 + TypeScript + Vite + TanStack Router/Query + Tailwind + Radix-based accessible components; i18n with RTL | Authenticated SPA does not need SSR; simpler deploy as static assets |
| Marketing / developer portal | Next.js (static export) + OpenAPI renderer (Scalar/Redoc) | SEO + docs; separate from app |
| XML | PHP `DOMDocument` via a typed UBL object model (never string concatenation) | C14N support needed for hashing |
| Crypto | PHP `ext-openssl` (EC keys, ECDSA, X.509, CSR) + `phpseclib/phpseclib` v3 where openssl lacks features | Audited libraries; no hand-rolled crypto |
| Money | `brick/math` / `brick/money` | Exact decimal arithmetic for VAT/rounding |
| Auth | Sanctum (SPA sessions + hashed API keys); Passport/OAuth2 deferred to P3 for partner apps | KISS |
| Permissions | `spatie/laravel-permission` with *teams* = organization | Mature, team-scoped roles |
| PDF | Headless Chromium (Gotenberg sidecar) rendering HTML templates | Correct Arabic shaping/RTL — DomPDF/mPDF are weak for Arabic |
| Observability | Monolog JSON → stdout; OpenTelemetry traces; Sentry (or GlitchTip self-hosted) | |
| CI | GitHub Actions: Pint, PHPStan (level max on Domain), Pest, ESLint, tsc, Vitest, Playwright, composer/npm audit, Trivy, gitleaks | |

## 4. ZATCA SDK sidecar (Decision D5)

ZATCA's Compliance & Enablement Toolbox is distributed as a Java-based CLI with the official schematron rules. Re-implementing those rules in PHP risks drift. Plan:

- `services/zatca-sdk-validator`: small container (JRE + official SDK + thin HTTP wrapper) with **no outbound internet**.
- Core calls it through `SdkValidatorInterface`; result stored as a separate status (`sdk_validation_status`) — never conflated with ZATCA's response.
- The SDK version is pinned and recorded per validation result; upgrading it is a compliance-version change.
- Licensing/redistribution of the SDK inside our image: **REQUIRES OFFICIAL ZATCA VERIFICATION** (fallback: merchant-invisible internal use only, downloaded at build time).

## 5. Repository layout (Decision D6)

```
fatoorabridge/
├── apps/
│   ├── api/                      Laravel modular monolith (core platform)
│   └── web/                      React SPA (merchant, agency, admin route trees)
├── packages/
│   ├── php-sdk/                  Framework-agnostic PHP client (PSR-18), PHP 8.2+
│   ├── laravel-sdk/              Laravel wrapper over php-sdk (facade, config, webhooks)
│   └── woocommerce-plugin/       WordPress plugin (no Composer runtime deps)
├── services/
│   └── zatca-sdk-validator/      Official ZATCA toolbox wrapper (Java)
├── site/                         Next.js marketing + developer portal (P2)
├── infra/
│   ├── docker/                   Dockerfiles, compose for dev
│   └── deploy/                   IaC / deployment manifests
├── openapi/                      openapi.yaml — single source of truth for API contract
└── docs/
```

## 6. Environments

Platform environments and ZATCA environments are **two different axes**.

| Platform env | Purpose | ZATCA environments allowed |
|--------------|---------|----------------------------|
| LOCAL | Developer machine | Mock gateway (recorded fixtures) + developer-portal sandbox |
| TEST (CI) | Automated tests | Mock gateway only |
| STAGING | Pre-release | developer-portal sandbox, simulation |
| PRODUCTION | Customers | Per-EGS choice: simulation **or** core (production) |

Each `egs_unit` is bound to exactly one ZATCA environment at creation; its credentials are encrypted with an environment-specific data key, so a sandbox credential physically cannot be decrypted by the production gateway profile and vice-versa. The UI shows a persistent environment badge (SANDBOX / SIMULATION / PRODUCTION).

ZATCA base URLs and environment names: **REQUIRES OFFICIAL ZATCA VERIFICATION** — stored in `zatca_api_profiles`, see [doc 10](10-zatca-verification-register.md).
