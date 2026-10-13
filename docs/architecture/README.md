# FatooraBridge — Architecture Package (Phase 1)

**FatooraBridge — ZATCA E-Invoicing Integration Platform**

> Status: **APPROVED 2026-10-06** (D8 legal confirmation pending). Product name: **FatooraBridge**.
> Date: 2026-10-05

FatooraBridge is **ZATCA e-invoicing integration infrastructure**: one central compliance engine
behind multiple integrations (REST API, WooCommerce plugin, Laravel SDK). It is *not* positioned as
"ZATCA certified/approved software" (see §62 of the brief).

## Contents

| # | Deliverable (brief §65) | Document |
|---|---|---|
| 1 | System architecture diagram | [01-system-architecture.md](01-system-architecture.md#1-system-architecture) |
| 2 | Module architecture | [01-system-architecture.md](01-system-architecture.md#2-module-architecture) |
| 3 | Database ERD | [02-database-erd.md](02-database-erd.md) |
| 4 | API architecture | [03-api-auth-tenancy.md](03-api-auth-tenancy.md#1-api-architecture) |
| 5 | Authentication architecture | [03-api-auth-tenancy.md](03-api-auth-tenancy.md#2-authentication-architecture) |
| 6 | Multi-tenant architecture | [03-api-auth-tenancy.md](03-api-auth-tenancy.md#3-multi-tenant-architecture) |
| 7 | ZATCA integration flow | [04-zatca-integration.md](04-zatca-integration.md#2-zatca-integration-flow) |
| 8 | CSID onboarding flow | [04-zatca-integration.md](04-zatca-integration.md#3-csid-onboarding-flow) |
| 9 | Invoice lifecycle flow | [04-zatca-integration.md](04-zatca-integration.md#4-invoice-lifecycle) |
| 10 | Credit-note lifecycle | [04-zatca-integration.md](04-zatca-integration.md#5-credit--debit-note-lifecycle) |
| 11 | WooCommerce integration flow | [05-integrations.md](05-integrations.md#1-woocommerce-plugin) |
| 12 | Laravel SDK architecture | [05-integrations.md](05-integrations.md#2-laravel-sdk) |
| 13 | Queue architecture | [01-system-architecture.md](01-system-architecture.md#3-queue-architecture) |
| 14 | Webhook architecture | [03-api-auth-tenancy.md](03-api-auth-tenancy.md#5-webhook-architecture) |
| 15 | Security architecture | [06-security-operations.md](06-security-operations.md#1-security-architecture) |
| 16 | Deployment architecture | [01-system-architecture.md](01-system-architecture.md#4-deployment-architecture) |
| 17 | Backup architecture | [06-security-operations.md](06-security-operations.md#3-backup--disaster-recovery) |
| 18 | Monitoring architecture | [06-security-operations.md](06-security-operations.md#2-observability--monitoring) |
| 19 | Compliance update architecture | [04-zatca-integration.md](04-zatca-integration.md#9-compliance-version-management) |
| 20 | Development roadmap | [07-roadmap.md](07-roadmap.md) |

ZATCA facts and how well each one is verified are tracked in the
**[verification register](04-zatca-integration.md#1-zatca-verification-register)**. Any item marked
`REQUIRES OFFICIAL ZATCA VERIFICATION` must be checked against the official PDF/portal before its
phase begins.

## Decisions requiring approval

These are the irreversible or expensive-to-reverse choices. Each has a recommendation.

| ID | Decision | Recommendation | Main alternative |
|---|---|---|---|
| D1 | Overall shape | ✅ **APPROVED 2026-10-06:** **Modular monolith** (one Laravel app, domain modules, separate worker processes) | Microservices: rejected for now |
| D2 | Backend | ✅ **APPROVED 2026-10-06:** **Laravel (latest stable at scaffold time; 13.x expected) on PHP 8.4+**, PostgreSQL 16+, Redis 7+ | — |
| D3 | Dashboard frontend | ✅ **APPROVED 2026-10-06:** React + TypeScript via Inertia.js inside the Laravel app (session auth, one deploy, no CORS). Developer portal is a separate static docs site. | — |
| D4 | Tenancy model | ✅ **APPROVED 2026-10-06:** single PostgreSQL database, shared schema, tenant key on every tenant table (`organization_id`: the organization *is* the tenant), enforced by Eloquent global scope **plus PostgreSQL Row-Level Security** | — |
| D5 | Signing implementation | ✅ **APPROVED 2026-10-06:** **Native PHP signing** (ext-openssl for secp256k1/ECDSA, ext-dom for canonicalization) in the Signing module, **cross-checked by the official ZATCA SDK** running as a validation sidecar | Delegating all signing to the Java SDK: the SDK is a validation tool, so this couples production to its CLI |
| D6 | ZATCA SDK usage | ✅ **APPROVED 2026-10-06:** **Isolated "sdk-validator" container** (Java) called over an internal HTTP or queue interface. Advisory status only. Redistribution licence → `REQUIRES VERIFICATION` | Skip SDK: loses an independent check |
| D7 | Private key custody | ✅ **APPROVED 2026-10-06:** **Envelope encryption behind a `KeyVault` interface.** Local driver for dev; AWS KMS / Vault drivers for production. Keys decrypted only in signing-worker memory. | KMS-native asymmetric signing (AWS KMS supports `ECC_SECG_P256K1`): possible later, complicates CSR generation |
| D8 | Hosting region / data residency | ✅ **TARGET APPROVED 2026-10-06:** a Saudi Arabia (in-Kingdom) cloud region is the target. Infrastructure stays cloud-agnostic (containers, S3-compatible storage, KMS/Vault interface). ⏳ Final legal decision (PDPL, retention) is still pending. | — |
| D9 | Synchronous vs async issuance | ✅ **APPROVED 2026-10-06:** **Issue synchronously** (validate → number → hash → sign → QR, target < 300 ms). **Submit to ZATCA asynchronously.** | Fully async: the WooCommerce QR can't be shown immediately |
| D10 | Product name | ✅ **FatooraBridge — ZATCA E-Invoicing Integration Platform** (final 2026-10-13; chosen over "FatooraKit"). "Bridge" matches the integration-infrastructure positioning. The tagline names no single platform and no "Phase 2", so it doesn't date. Product lines: *FatooraBridge for WooCommerce*, *FatooraBridge Laravel SDK*, *FatooraBridge API*. No existing product with either name was found in a web search on 2026-10-13 (not a trademark search). ⚠️ "Fatoora" is also the name of ZATCA's own platform. Trademark check and a non-affiliation disclaimer are needed before launch (§2, §62). Branding stays in config, so a rename stays cheap. | — |
| — | ZATCA sandbox | ✅ Sandbox account will be obtained and used (Phases 9–11) | — |

## Languages

- **Product UI, PDFs, emails, error explanations:** Arabic (RTL) and English (LTR) at launch. Translation keys and RTL-aware layout make more locales a content task, not a code change.
- **Invoice content:** follows the XML standard and Data Dictionary (Arabic requirements for invoice fields → verify in Phase 4/5).
- **Code:** PHP (platform, WooCommerce plugin, SDKs), TypeScript (dashboard), Java only inside the official ZATCA SDK sidecar.

## Guiding constraints (from the brief)

- Official ZATCA documentation overrides everything else. Nothing is invented: unknowns get an adapter
  and a `REQUIRES OFFICIAL ZATCA VERIFICATION` marker.
- Every ZATCA rule is versioned. Every invoice records which compliance profile produced it.
- Historical invoices are never modified retroactively.
- No feature counts as done without backend, authorization, validation, tests, docs, logging, and
  sandbox verification.
