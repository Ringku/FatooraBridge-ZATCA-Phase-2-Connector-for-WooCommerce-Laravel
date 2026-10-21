# FatooraBridge — Architecture Package (Phase 1)

> **Status:** APPROVED — decisions D1–D9 accepted as recommended on 2026-10-21. D8 (first payment-gateway adapter) and D9 (hosting region) remain open sub-choices; they block only Phase 15 and production deployment respectively.
> **Date:** 2026-10-21
> **Positioning:** FatooraBridge is *ZATCA e-invoicing integration infrastructure*: it is designed to help taxpayers connect their systems to ZATCA/Fatoora according to the applicable technical requirements. It is **not** "ZATCA certified", "ZATCA approved" or "official ZATCA software".

## Documents

| # | Document | Covers (prompt §65 items) |
|---|----------|---------------------------|
| 01 | [System Architecture](01-system-architecture.md) | 1 System diagram, tech stack, repo layout |
| 02 | [Module Architecture](02-module-architecture.md) | 2 Modules, boundaries, code conventions |
| 03 | [Database ERD](03-database-erd.md) | 3 ERD, tables, indexes, retention classes |
| 04 | [API Specification Outline](04-api-specification.md) | 4 API, 14 Webhooks, idempotency, rate limits |
| 05 | [ZATCA Integration](05-zatca-integration.md) | 7 ZATCA flow, 8 CSID onboarding, 9 Invoice lifecycle, 10 Credit-note lifecycle, 19 Compliance updates |
| 06 | [Platform Integrations](06-integrations.md) | 11 WooCommerce flow, 12 Laravel SDK |
| 07 | [Security, Auth & Tenancy](07-security-architecture.md) | 5 Auth, 6 Multi-tenancy, 15 Security, secrets |
| 08 | [Operations](08-operations.md) | 13 Queues, 16 Deployment, 17 Backup, 18 Monitoring |
| 09 | [Roadmap](09-roadmap.md) | 20 Phased development plan, MVP priority |
| 10 | [ZATCA Verification Register](10-zatca-verification-register.md) | Every ZATCA-specific assumption + verification status |

## Guiding principles

1. **One compliance engine, many channels.** WooCommerce, Laravel SDK, custom PHP and raw REST all hit the same `/api/v1` and the same engine. No ZATCA logic outside the core.
2. **Modular monolith first.** One Laravel deployable with strict module boundaries; extract services only when measured load requires it.
3. **Nothing ZATCA-specific is hard-coded if it can be versioned.** Endpoints, headers, rule sets, QR tag maps, XML profiles live in versioned configuration (`compliance_versions`, `zatca_api_profiles`, `validation_rules`). Every document records which versions produced it.
4. **Official documentation wins.** Anything not verified against current official ZATCA documentation is tagged **`REQUIRES OFFICIAL ZATCA VERIFICATION`** and sits behind an adapter interface. See [doc 10](10-zatca-verification-register.md).
5. **Async by default.** No customer-facing request (checkout, API create) waits on ZATCA.
6. **Immutable compliance records.** A signed/submitted document is never mutated; corrections happen via credit/debit notes.
7. **Tenant isolation is tested, not assumed.**

## Decisions that need your approval

These are the decisions that are expensive to reverse. Each is explained in the linked doc.

| ID | Decision | Recommendation | Doc |
|----|----------|----------------|-----|
| D1 | Backend framework version | Laravel 13.x on PHP 8.4 (latest stable at kickoff; fall back to 12.x LTS-equivalent if a key package lags) | 01 |
| D2 | Dashboard frontend | React + TypeScript SPA (Vite, TanStack Router/Query) on Sanctum cookie auth; Next.js only for the public marketing/developer-portal site | 01 |
| D3 | Tenancy model | Single PostgreSQL DB, `organization_id` on every tenant row, Eloquent global scope **plus** PostgreSQL Row-Level Security on compliance tables | 07 |
| D4 | Document storage model | One `documents` table (invoice / credit note / debit note via `document_type`) instead of three parallel tables, because ICV + Previous-Invoice-Hash chain spans all document types per EGS unit | 03 |
| D5 | ZATCA SDK validation | Run the official (Java) Compliance & Enablement Toolbox in an isolated sidecar container (`zatca-sdk-validator`) called over an internal HTTP/queue interface | 01, 05 |
| D6 | Repository layout | Monorepo (`apps/api`, `apps/web`, `packages/laravel-sdk`, `packages/php-sdk`, `packages/woocommerce-plugin`, `services/zatca-sdk-validator`) | 01 |
| D7 | Secrets/KMS | `SecretVault` interface; Phase 1 implementation = envelope encryption with a master key from env/Docker secret; production target = AWS KMS (or equivalent) without business-layer change | 07 |
| D8 | Billing provider | Abstracted `PaymentGateway`; first adapter to be chosen by you (Stripe vs. a Saudi gateway such as Moyasar/Tap/HyperPay — affects SAR/mada support) | 02 |
| D9 | Hosting region | Must be decided with legal input (Saudi data-residency expectations). Architecture is cloud-agnostic (Docker + S3-compatible storage) | 08 |
