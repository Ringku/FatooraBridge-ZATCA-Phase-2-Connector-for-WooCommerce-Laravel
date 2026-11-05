# 09 — Phased Development Roadmap

Ordering follows prompt §58 but is re-cut around the MVP priority (§64) so a **sandbox-verified P0 slice** exists as early as possible. Durations are rough for a team of 2–3 senior engineers; they are planning aids, not commitments.

## Status

| Phase | State | Notes |
|-------|-------|-------|
| M3 Merchant dashboard | Done (beta exit criteria open) | `apps/web` (React 19 + TypeScript + Vite + TanStack Router/Query + Tailwind v4 + Radix), Arabic-first RTL with English, IBM Plex Sans Arabic, Saudi Riyal sign (U+20C1), Hijri (Umm al-Qura) + Gregorian dates in Riyadh time. Screens: sign-in/MFA, registration, overview (technical health, KPIs, 30-day volume, items needing action), documents list (filters, cursor paging, phone card list), document detail (three separate check results, parties, lines, totals, ZATCA messages with explanations, QR, XML download, timeline), EGS units + onboarding wizard (profile check → unit/CSR → OTP → compliance checks → production CSID), business profile (national address, 13 regions), API keys, security (TOTP). New API: `/app/dashboard/summary`, `/app/organization` (GET/PUT), `/app/documents/{id}/timeline|validation|qr.svg|xml`, permissions per organization on `/app/auth/me`, onboarding session id on `/app/egs-units`, `Accept-Language` for error explanations. Invoice PDF (bilingual A4 HTML rendered by headless Chromium: Gotenberg in production, local Chrome in development; fonts embedded; Umm al-Qura date; QR from the cleared XML once cleared; test-environment and not-yet-cleared notices; stored as artifact once final) at `/api/v1/invoices/{id}/pdf` and `/app/documents/{id}/pdf`. Arabic texts for our validation issues (`lang/ar/issues.php`, tool and ZATCA messages stay verbatim) and for the ZATCA error catalog (labelled as our interpretation). Route-level code splitting (main bundle 434 kB). CI (`.github/workflows/ci.yml`): API tests + Pint, dashboard typecheck/lint/tests/build, Playwright E2E (register → profile → API key → invoice via public API → Arabic/English validation result → sign-in redirect). Open: credit/debit note screens (P1), live PCSID (Z-ONB-03), closed beta with 3–5 merchants on simulation, native-speaker review of the Arabic texts |
| 12 WooCommerce | Done (pending WordPress E2E) | `packages/woocommerce-plugin`: thin client, no runtime Composer dependencies, HPOS and block checkout compatible. Orders → simplified/standard invoices (buyer VAT number decides), refunds → credit notes; Action Scheduler jobs with retry/backoff and a 10-minute status sync; external reference + payload-hash idempotency key (duplicates recovered, never re-issued); tax class → VAT category mapping checked against the tax WooCommerce charged; order meta box (status, QR, issues with fixes, PDF/XML, retry), list column, bulk action; B2B checkout fields (classic + block); shopper invoice/QR/PDF on the order page; API key sealed with libsodium; Arabic translation. API: `/api/v1/credit-notes` and `/api/v1/debit-notes`. Tests: 30 unit tests, contract tests against the real API. Open: tests inside a real WordPress (WP test suite / Playwright with dockerized WordPress), PHPCS WPCS, webhooks (phase 13), non-SAR orders |
| 1 Architecture | Done | Decisions D1–D9 approved 2026-10-21 |
| 2 Database | Done | Schema, RLS, immutability triggers, append-only grants |
| 11 Onboarding | Done (API) | `CsrGenerator` (own DER encoder, key stays in the vault, byte-identical to SDK 3.0.8 for the same inputs), CSR rules from the Detailed Technical Guideline, `EgsOnboarding` wizard (start → compliance CSID with OTP → compliance checks with real engine samples → production CSID → unit active), renewal with new key (428 → restart onboarding), `CredentialStore` (secret in vault, certificate checked against the CSR key), `fatoora:certificates:check` (daily), dashboard endpoints `/app/egs-units`, `/app/onboarding/{id}/…`. Organization profile validated before an OTP is spent; OTPs never stored. Open: wizard UI (no dashboard frontend yet), connection test step (Z-ONB-02), simulation/production template and base URLs, live onboarding run of our own CSR |
| 10 Reporting / Clearance | Done | `SubmitDocument` (claim under row locks → ZATCA call outside transactions → append-only attempt + response + raw body → conclude), routing standard→clearance / simplified→reporting (config), clearance-off (303) fallback to reporting with `Clearance-Status: 0`, cleared XML stored and served, failure classes (transient: backoff + jitter, max 8 per round, then FAILED; credential: submission paused + EGS unit `credential_error`, `ResumeEgsSubmissions`; permanent: REJECTED; unknown: FAILED), manual retry, `fatoora:submissions:dispatch` (every minute: due retries, stale claims, lost jobs via RLS-safe definer function), ZATCA messages as `submission` validation layer, error catalog (unverified interpretations) + `fatoora:errors:uncatalogued`, submission API. Open: webhooks/outbox (Phase 13), alert channel beyond logs, live PCSID run |
| 9 ZATCA sandbox | Done | Official API files (Sandbox Release 2.1.0) transcribed to `docs/zatca-sources/`. `ApiProfile` (DB-driven base URL, endpoints, headers), `ZatcaClient` (compliance CSID, compliance check, production CSID, renewal, reporting, clearance; outcome classification; secrets never logged), `fatoora:sandbox-check`. Live sandbox run 2026-10-21: compliance CSID issued, 6 generated documents (simplified/standard invoice, credit/debit note, mixed VAT, USD) REPORTED/CLEARED without warnings; QR tag 3 fixed (no `Z`). Open: simulation/core base URLs, live production CSID + reporting/clearance with PCSID, Java 11 for the SDK signature check |
| 8 QR | Done | TLV encoder/decoder, `QrCodeService` (build from canonical document + signing result, embed, validate every tag against the final XML, SVG), certificate-signature extraction (tag 9), QR written in the same signing step as the ICV. API: `/invoices/{id}/qr`, `/qr.svg`, `/xml`. Tags 1-6 match SDK byte-for-byte; a standard document signed with QR passes every SDK 3.0.8 check. Open: tags 7-9 layout and 500/700 limit (Z-QR-01, Z-SDK-08) until the ZATCA sandbox confirms |
| 7 Signing | Done | Security Features standard v1.2 read from the official PDF. Envelope `SecretVault` (libsodium, keys bound to organization/environment/purpose), `KeyOperator` (secp256k1), `CertificateService`, `HashService`, `InvoiceSigner` (XAdES sign + verify, layout as SDK). Hash/signature/digest encodings verified against SDK output. `SignDocument` under the EGS row lock: ICV, PIH, sign, self-verify, store signed XML, `document_hashes`, chain advance, SIGNED; signing job after successful validation. Open: QR (Phase 8, must be written in the same signing step), Java 11 for the SDK signature check (Z-SDK-07), KMS adapter |
| 6 Validation | Done | `ValidationPipeline`: business rules with XML Std rule references and fixes, UBL 2.1 XSD, official ZATCA SDK 3.0.8 via CLI (separate status, signing rules deferred on unsigned XML); results stored per layer; validation job on create (QUEUED → VALIDATION_FAILED); `POST /api/v1/validate` dry run and `GET /invoices/{id}/validation`. Seller address columns added for onboarding. Findings Z-SDK-01..05 recorded. Open: correcting a VALIDATION_FAILED document (re-snapshot + re-validate), SDK sidecar container, newer SDK |
| 5 XML/UBL | Done | XML Implementation Standard v1.2 read from the official PDF. `XmlEngine` + versioned `ZatcaUblMapperV1_2` (structured node tree, DOM serializer, deterministic), golden corpus of 7 documents, invariant tests. Calculator aligned with §9.3/§10 (per-category VAT, separate line rounding); VATEX exemption codes enforced; prepaid amounts refused until prepayment references exist. Open: Z-XML-07 details (Data Dictionary/SDK samples); XSD + SDK validation is Phase 6 |
| 4 Core invoice engine | Done | CanonicalDocument contract, value objects, configurable TotalsCalculator (rounding/VAT strategy pending Z-XML-04), document state machine with timeline, `POST/GET /api/v1/invoices`, `/app/documents`. Credit/debit note endpoints follow in P1 (M4); documents stay QUEUED until the Phase 5–7 pipeline exists |
| 3 Auth / Multi-tenancy | Done | Sanctum SPA auth, TOTP MFA, roles/permissions (spatie teams), TenantContext, API keys, idempotency, rate limiting, audit, request IDs. Deferred: password reset & email verification, WebAuthn (P2), agency access to client orgs (Phase 14), plan-based rate limits (Phase 15) |

## Milestones

| Milestone | Contents | Exit criteria |
|-----------|----------|---------------|
| **M0 — Foundation** (Phases 1–3) | Architecture approval, monorepo, Docker dev env, CI, DB schema v1, Identity, Tenancy, RLS, roles, audit log, API keys, idempotency, request IDs | Tenant-isolation suite green; CI green; security review of auth |
| **M1 — Engine** (Phases 4–8) | Canonical model, totals/VAT/rounding, UBL mapper, XSD validation, business rules engine, SDK sidecar, hash/sign, QR, golden corpus | Golden corpus passes **official SDK** validation for every document type; QR decode tests |
| **M2 — ZATCA connectivity** (Phases 9–11) | Gateway adapter, API profiles, onboarding wizard (backend + UI), compliance checks, PCSID, reporting, clearance, retry/classification, error catalog, certificate monitoring | Full onboarding + reporting + clearance run end-to-end against ZATCA **developer-portal sandbox** and **simulation**, recorded as test evidence |
| **M3 — Merchant MVP (P0 complete)** | Merchant dashboard (RTL/LTR), documents list/detail/timeline, health dashboard, PDF, public API v1 + OpenAPI | Definition of Done (§67) for every P0 feature; closed beta with 3–5 merchants on simulation |
| **M4 — P1** (Phases 12–13) | WooCommerce plugin, credit/debit notes, refund policies, Laravel/PHP SDK, webhooks (outbox), notifications | Woo E2E suite; SDK contract tests; webhook delivery guarantees tested |
| **M5 — P2** (Phases 14–16) | Agency dashboard, white-label, billing + usage metering, developer portal, analytics | Billing tests; agency isolation tests |
| **M6 — Production readiness** (Phases 17–20) | Security hardening + external pentest, load tests, DR drill, runbooks, production deploy | §60 security review signed off; §61 checklist complete; restore drill passed |

## Phase detail

| # | Phase | Key deliverables | Depends on |
|---|-------|------------------|------------|
| 1 | Architecture | This package, approved decisions D1–D9, verification register owners | — |
| 2 | Database | Migrations, RLS policies, immutability triggers, seeders, ERD generated from schema | 1 |
| 3 | Auth / Multi-tenancy | Sanctum, MFA, roles/permissions, TenantContext, API keys, idempotency, rate limiting, audit | 2 |
| 4 | Core invoice engine | CanonicalDocument, value objects, totals calculator, document state machine, Documents API (create/list/get) | 3 |
| 5 | XML/UBL | Typed UBL model, versioned mapper, deterministic serializer, golden corpus | 4, Z-XML-* verified |
| 6 | Validation | Rules engine + versioned rules, XSD, SDK sidecar, `/validate` | 5 |
| 7 | Signing | KeyOperator/vault, HashService, SigningService, CertificateService, SignatureValidationService, chain locking | 5, Z-SEC-* verified |
| 8 | QR | TLV encoder/decoder, QR image, consistency rule | 7, Z-QR-* verified |
| 9 | ZATCA sandbox integration | Gateway HTTP client, `zatca_api_profiles`, mock gateway from recorded sandbox fixtures | 7, Z-API-* verified |
| 10 | Reporting / Clearance | Submit jobs, failure classification, retries, reconciliation, error catalog | 9 |
| 11 | Onboarding | CSR generation, wizard API + UI, compliance checks, PCSID, renewal, cert monitoring | 9, Z-CSR-*, Z-ONB-* verified |
| 12 | WooCommerce | Plugin (§06.1) | API v1 stable |
| 13 | Laravel SDK | php-sdk + laravel-sdk (§06.2) | API v1 stable |
| 14 | Agency dashboard | Client management, cross-client status, agency roles | 3 |
| 15 | Billing | Plans, gateway adapter (D8), usage metering, entitlements | 3 |
| 16 | Developer portal | OpenAPI docs, guides, changelog, examples (PHP/Laravel/JS/cURL) | 12–13 |
| 17 | Security hardening | Pentest, threat model review, CSP, WAF rules, secrets audit | all |
| 18 | Testing | Coverage gaps, load tests (k6), chaos tests on ZATCA failures | all |
| 19 | Performance | Query plans, indexes, caching, Octane evaluation | 18 |
| 20 | Production deployment | IaC, DR, runbooks, monitoring/alerting, go-live checklist | all |

**End of every phase:** run tests → fix → architecture review → security review → docs update → logical commits (per §58).

## Immediate next steps after approval

1. Assign an owner to verify each `Z-*` item in the [verification register](10-zatca-verification-register.md) against the current official ZATCA E-Invoicing pages, Developer Portal and SDK release (downloaded documents archived in `docs/zatca-sources/` with version + date + SHA-256).
2. `git init`, scaffold the monorepo (D6), Docker Compose (Postgres, Redis, MinIO, Mailpit, gotenberg, sdk-validator stub), CI skeleton.
3. Phase 2 migrations from [03-database-erd.md](03-database-erd.md).
