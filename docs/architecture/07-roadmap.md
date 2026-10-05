# 07 — Development Roadmap

Follows the brief's 20-phase sequence (§58) and the MVP priorities (§64). Every phase ends with:
tests green → errors fixed → architecture and security review → docs updated → logical commits.
A phase can't start while it has open `REQUIRES OFFICIAL ZATCA VERIFICATION` blockers
([register](04-zatca-integration.md#1-zatca-verification-register)).

## Repository layout

```
/platform            Laravel modular monolith (API, dashboard via Inertia/React, workers)
/platform/openapi    v1.yaml (contract source of truth)
/sdk-validator       Container wrapping the official ZATCA SDK (if licence permits, Z20)
/docs                Architecture, ADRs, runbooks
/infra               Docker Compose (dev), IaC (later)
Separate repos:      woocommerce-plugin, php-sdk, laravel-sdk, developer-portal (static docs)
```

## Phases

| Phase | Scope | Priority | Exit criteria (beyond the standard gate) | Verification blockers |
|---|---|---|---|---|
| **1 Architecture** | This package, ADRs for D1–D10 | — | **Your approval** | — |
| **2 Database** | Migrations for 02, RLS policies, seeders (roles, permissions, plans), immutability triggers | P0 | Migrations reversible, RLS tests pass | — |
| **3 Auth / tenancy** | Session auth, MFA-ready, API keys + scopes, tenant resolution, policies, audit logger, request IDs, idempotency middleware, rate limiting | P0 | Tenant-isolation suite in CI, authorization matrix tests | — |
| **4 Invoice engine** | Canonical DTO, tax/rounding engine, numbering, document state machines, customers/products/tax rates, drafts | P0 | Property-based tests on VAT math, all VAT categories covered | Z2, Z15 |
| **5 XML/UBL** | Builder, profile `zatca-2023.05`, mappers for invoice/credit/debit × standard/simplified | P0 | Golden files, XSD-valid | Z1, Z15 |
| **6 Validation** | Rule engine, layers 1–4, error format, i18n messages | P0 | Each rule has positive and negative tests and a reference to its rule ID in the standard | Z1 |
| **7 Signing** | KeyVault (local + KMS interface), CertificateService, HashService, SigningService, SignatureValidationService, EGS chain locking | P0 | Signatures accepted by the official SDK, tamper tests, concurrency test on the chain lock | Z3, Z4, Z12, Z13 |
| **8 QR** | QrService from canonical data, decoding verifier | P0 | Round-trip tests, Arabic UTF-8 tests, SDK QR validation passes | Z11 |
| **9 Sandbox integration** | `ZatcaGatewayClient` (ApiVersion adapter), developer-portal environment, sdk-validator container, response parser, error catalogue skeleton | P0 | Real sandbox calls in a gated CI job (not mocks) | Z5–Z8, Z19, Z20, Z21 |
| **10 Reporting / clearance** | Submission pipeline, retries, sweeper, outbox, status mapping, cleared-XML handling | P0 | Chaos tests (timeouts, 5xx, duplicates), no double submission under concurrency | Z14, Z17, Z18 |
| **11 Onboarding** | Wizard UI (ar/en, RTL), CSR, compliance CSID, compliance checks, production CSID, renewal, certificate monitoring | P0 | Full onboarding against developer-portal + simulation | Z9, Z10, Z16 |
| *MVP P0 gate* | Merchant dashboard basics, invoice list/detail/timeline, health panel | P0 | Internal pilot on the simulation environment | — |
| **12 WooCommerce** | Plugin, connect flow, async issuance, refunds → credit notes with policy, webhooks + polling fallback | P1 | WP/WC version matrix tests, PHPCS clean, checkout latency unaffected | — |
| **13 Laravel SDK** | php-core + Laravel package, fake, webhook verification | P1 | Contract tests against OpenAPI, Laravel/PHP CI matrix | — |
| *(P1 also)* | Webhooks UI, certificate expiry notifications, debit notes UI | P1 | — | — |
| **14 Agency dashboard** | Agency → client management, rollups, white-label branding + custom domains | P2 | Agency isolation tests (agency A can't see agency B's clients) | — |
| **15 Billing** | Plans and entitlements (data-driven), payment provider adapter, usage metering, limits | P2 | Dedupe tests on metering, plan-change tests | Payment provider choice (KSA-supported) |
| **16 Developer portal** | Static docs site from OpenAPI, guides, examples (cURL/PHP/Laravel/JS), changelog | P2 | Every endpoint has a runnable example | — |
| **17 Security hardening** | Threat model, CSP, SSRF suite, secret scanning, dependency policy, external pentest | — | Pentest findings at High or above fixed | — |
| **18 Testing** | Load tests (k6), regression suite consolidation, end-to-end tests (Playwright) for wizard and dashboard | — | Load target met (to define, e.g. N invoices/s per EGS unit and per cluster) | — |
| **19 Performance** | Query review, caching, Octane evaluation (with a state-leak audit), read replica readiness | — | p95 targets met | — |
| **20 Production** | IaC, environments, backups + restore test, monitoring/alerts, runbooks, launch checklist (§61) | — | Restore drill passed, on-call runbooks done | D8 (residency), legal review of marketing copy (§62) |

## What I need from you before Phase 2

1. Approve or amend decisions **D1–D10** in the [README](README.md#decisions-requiring-approval),
   especially D3 (Inertia vs Next.js), D4 (shared schema + RLS), the unified `documents` table
   ([01 §2](01-system-architecture.md#creditdebit-notes-as-one-document-model)), and D8 (hosting region).
2. The product name.
3. Access to the ZATCA Developer Portal (sandbox) account and, later, a Fatoora simulation
   taxpayer for Phases 9–11. Production onboarding requires a real taxpayer and OTP.
