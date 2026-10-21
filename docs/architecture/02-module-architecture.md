# 02 — Module Architecture

## 1. Bounded contexts

The prompt lists ~37 modules. Making each a top-level module would create artificial boundaries and cross-module chatter. They are grouped into **10 bounded contexts**; the prompt's names survive as sub-namespaces so nothing is lost.

| Context (`app/Modules/…`) | Contains (prompt modules) | Owns tables |
|---------------------------|---------------------------|-------------|
| **Identity** | Auth, Users, roles/permissions, MFA | users, roles, permissions, sessions, mfa_factors |
| **Tenancy** | Organizations, Merchants, Agencies, White-label | organizations, organization_user, agency_clients, branding_profiles, invitations |
| **Catalog** | Customers, Products, Taxes | customers, products, tax_categories, tax_rates |
| **Documents** | Invoices, CreditNotes, DebitNotes, Refunds | documents, document_lines, document_allowance_charges, document_references, refund_policies |
| **ComplianceEngine** | UBL, XML, Validation, Signing, QR, Compliance (versions & rules) | compliance_versions, validation_rules, document_artifacts, document_hashes, validation_results |
| **ZatcaGateway** | ZATCA, Onboarding, Reporting, Clearance, certificates | egs_units, zatca_credentials, certificates, onboarding_sessions, compliance_checks, submissions, submission_attempts, zatca_responses, zatca_api_profiles, zatca_error_catalog |
| **Integrations** | API, APIKeys, WooCommerce, LaravelSDK (server side), Webhooks | api_keys, idempotency_keys, connected_stores, webhook_endpoints, webhook_events, webhook_deliveries |
| **Billing** | Subscriptions, Billing, Usage | plans, plan_features, subscriptions, usage_records, usage_counters, billing_invoices |
| **Platform** | Audit, Notifications, Settings, FeatureFlags, Logs, Administration | audit_logs, notifications, system_settings, feature_flags, announcements |
| **Support** | Support, Health scanner, timeline | support_tickets, health_reports |

## 2. Dependency rules

```mermaid
flowchart LR
    Integrations --> Documents
    Integrations --> Tenancy
    Documents --> Catalog
    Documents --> ComplianceEngine
    Documents --> ZatcaGateway
    ZatcaGateway --> ComplianceEngine
    Billing --> Tenancy
    Support -.read-only.-> Documents
    Support -.read-only.-> ZatcaGateway
    Documents & ZatcaGateway & Billing & Integrations --> Platform
    Tenancy --> Identity
```

- **ComplianceEngine is pure**: no HTTP, no Eloquent writes, no queue knowledge. Input = `CanonicalDocument` DTO + `ComplianceProfile`; output = artifacts + results. This makes it unit-testable and extractable later.
- Modules talk through **public contracts** (`Contracts/` interfaces + DTOs) and **domain events**, never through each other's Eloquent models. Enforced with `deptrac` (or PHPat) in CI.
- Only `Platform` may be depended on by everyone (audit, flags, notifications).

## 3. Internal structure of a module

```
app/Modules/Documents/
├── Contracts/            # public interfaces & DTOs other modules may use
├── Domain/
│   ├── Models/           # Eloquent models (module-private)
│   ├── Enums/            # DocumentType, DocumentStatus, ...
│   ├── ValueObjects/     # Money, VatNumber, InvoiceNumber, ...
│   ├── Events/           # DocumentCreated, DocumentCleared, ...
│   └── Services/         # DocumentFactory, TotalsCalculator, ...
├── Application/
│   ├── Actions/          # CreateInvoice, IssueCreditNote (one use case each)
│   └── Jobs/             # PrepareDocumentJob, ...
├── Infrastructure/       # adapters (repositories only where useful, external clients)
├── Http/
│   ├── Controllers/      # thin: FormRequest → Action → Resource
│   ├── Requests/
│   ├── Resources/
│   └── routes.php
├── Policies/
├── Database/Migrations/
└── Tests/
```

Controllers: authorize → validate (FormRequest) → call one Action → return API Resource. No business logic.

## 4. ComplianceEngine internals

```mermaid
flowchart LR
    CD["CanonicalDocument<br/>(single source of truth)"] --> MAP["ProfileMapper<br/>(per compliance_version)"]
    MAP --> UBL["UblDocument object model"]
    UBL --> SER["XmlSerializer (DOM)"]
    SER --> V1["Validation pipeline"]
    V1 --> HS["HashService<br/>(canonicalize + digest)"]
    HS --> SS["SigningService<br/>(via CertificateService + SecretVault)"]
    SS --> QR["QrService<br/>(TLV from CanonicalDocument + signature data)"]
    QR --> EMB["Embed QR + signature → final XML"]
    EMB --> SV["SignatureValidationService<br/>(self-verify before release)"]
```

Key services (interfaces in `ComplianceEngine/Contracts`):

| Interface | Responsibility |
|-----------|----------------|
| `ComplianceProfileResolver` | Picks the active `compliance_version` for (document date, document type, environment) |
| `UblMapper` | CanonicalDocument → UBL object model, versioned (`UblMapperV1_2`, …) |
| `XmlSerializer` | Deterministic DOM serialization with fixed namespace prefixes |
| `ValidationPipeline` | Runs ordered `ValidationLayer`s, returns `ValidationReport` |
| `HashService` | Invoice hash per current Security Features standard |
| `SigningService` | Builds signature structure; delegates key ops to `KeyOperator` (never sees raw key outside vault boundary) |
| `CertificateService` | Parse/validate X.509, expiry, issuer, serial |
| `SignatureValidationService` | Verifies our own output (tamper detection) |
| `QrService` | TLV encode/decode; same input object as XML |
| `SdkValidatorInterface` | Adapter to official SDK sidecar |

**Implementation note (Phase 5):** instead of one PHP class per UBL aggregate, mappers build an immutable `UblNode` tree whose factories drop empty values, and `UblSerializer` writes it with DOM. This keeps XML structured (no string concatenation) without dozens of near-empty classes; element order is enforced by the UBL 2.1 XSD in Phase 6.

**QR/XML consistency:** QR values are derived from the same `CanonicalDocument` + signature artifacts; a final `QrConsistencyRule` decodes the produced QR and compares it with the XML values. Mismatch = hard failure.

## 5. Validation layers

| # | Layer | Implementation | Blocks submission? |
|---|-------|----------------|--------------------|
| 1 | Application | FormRequest / DTO validation | Yes (422 at API) |
| 2 | Business rules | `validation_rules` table → rule classes (`VatTotalMatchesLines`, …), versioned, toggleable, effective-dated | Yes for `error`, no for `warning` |
| 3 | XML schema | UBL 2.1 XSD via `DOMDocument::schemaValidate` | Yes |
| 4 | ZATCA-specific | Schematron via SDK sidecar + our PHP rules for fast feedback | Yes |
| 5 | Security/signature | `SignatureValidationService` | Yes |
| 6 | QR | decode + consistency | Yes |
| 7 | Final submission gate | environment match, credential valid, not already submitted, chain position correct | Yes |

Output shape (also returned by `/api/v1/validate`):

```json
{
  "valid": false,
  "layers": {"application":"passed","business":"failed","schema":"skipped","zatca_sdk":"skipped"},
  "errors": [
    {"code":"VAT_TOTAL_MISMATCH","layer":"business","field":"tax_total","severity":"error",
     "message":"VAT total does not match invoice lines.","solution":"Recalculate VAT before submission.",
     "source":"internal","rule_version":"2026.1"}
  ]
}
```

`source` is one of `internal` | `zatca_sdk` | `zatca_api` — so the UI never presents our interpretation as ZATCA's.

## 6. Billing gateway (Decision D8)

`PaymentGateway` interface (`createCustomer`, `createSubscription`, `changePlan`, `cancel`, `handleWebhook`). Plans, limits and features are data (`plans`, `plan_features`), never code constants. Entitlements checked through `Entitlements::allows($org, 'credit_notes')` combining plan features and feature flags.
