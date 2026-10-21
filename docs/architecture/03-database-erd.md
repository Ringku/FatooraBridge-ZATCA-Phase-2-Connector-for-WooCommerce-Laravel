# 03 — Database Design & ERD

PostgreSQL. All primary keys are `uuid` (UUIDv7 — time-ordered, index-friendly, non-enumerable). Monetary amounts are `numeric(20,6)` at line level and stored rounded per the active rule set at document level. Timestamps are `timestamptz` (UTC); ZATCA issue date/time is stored separately as declared.

## 1. Core ERD — tenancy, identity, integrations

```mermaid
erDiagram
    organizations ||--o{ organization_user : has
    users ||--o{ organization_user : member_of
    organizations ||--o{ agency_clients : "agency side"
    organizations ||--o{ agency_clients : "merchant side"
    organizations ||--o| branding_profiles : "white-label"
    organizations ||--o{ api_keys : owns
    organizations ||--o{ connected_stores : owns
    organizations ||--o{ webhook_endpoints : owns
    webhook_endpoints ||--o{ webhook_deliveries : receives
    webhook_events ||--o{ webhook_deliveries : "fan-out"
    organizations ||--o{ subscriptions : has
    plans ||--o{ subscriptions : "priced by"
    plans ||--o{ plan_features : defines
    organizations ||--o{ usage_records : meters
    organizations ||--o{ idempotency_keys : scopes

    organizations {
        uuid id PK
        string type "platform|agency|merchant"
        string legal_name
        string legal_name_ar
        string status
        string data_region
        timestamptz created_at
    }
    users {
        uuid id PK
        string email UK
        string password_hash
        bool mfa_enabled
        string locale
    }
    organization_user {
        uuid organization_id FK
        uuid user_id FK
        string role "via spatie teams"
    }
    agency_clients {
        uuid id PK
        uuid agency_org_id FK
        uuid merchant_org_id FK
        string access_level
        timestamptz started_at
        timestamptz ended_at
    }
    api_keys {
        uuid id PK
        uuid organization_id FK
        string prefix "fb_live_ / fb_test_"
        string key_hash "sha256, never plaintext"
        jsonb scopes
        string environment
        uuid connected_store_id FK
        timestamptz last_used_at
        timestamptz revoked_at
    }
    idempotency_keys {
        uuid id PK
        uuid organization_id FK
        string key
        string endpoint
        string request_hash
        int response_status
        jsonb response_body
        string state "processing|completed"
        timestamptz expires_at
    }
    webhook_events {
        uuid id PK "event_id"
        uuid organization_id FK
        string type
        jsonb payload
    }
    webhook_deliveries {
        uuid id PK
        uuid webhook_event_id FK
        uuid webhook_endpoint_id FK
        int attempt
        string status
        int response_code
        timestamptz next_attempt_at
    }
    usage_records {
        uuid id PK
        uuid organization_id FK
        string metric
        string dedupe_key UK
        int quantity
        date period
    }
```

## 2. Compliance ERD — documents, EGS units, ZATCA

```mermaid
erDiagram
    organizations ||--o{ egs_units : operates
    organizations ||--o{ customers : has
    organizations ||--o{ products : has
    egs_units ||--o{ zatca_credentials : "CCSID / PCSID"
    zatca_credentials ||--|| certificates : wraps
    egs_units ||--o{ onboarding_sessions : "onboarded via"
    onboarding_sessions ||--o{ compliance_checks : runs
    egs_units ||--o{ documents : issues
    customers ||--o{ documents : buyer
    documents ||--o{ document_lines : contains
    document_lines }o--o| products : references
    documents ||--o{ document_allowance_charges : has
    documents ||--o{ document_references : "billing ref (CN/DN → invoice)"
    documents ||--o{ document_artifacts : "XML, PDF, signed XML, cleared XML"
    documents ||--|| document_hashes : "chain link"
    documents ||--o{ validation_results : validated
    documents ||--o| submissions : "submitted once"
    submissions ||--o{ submission_attempts : tries
    submission_attempts ||--o| zatca_responses : receives
    compliance_versions ||--o{ documents : generated
    compliance_versions ||--o{ validation_rules : contains
    zatca_api_profiles ||--o{ egs_units : "env profile"

    egs_units {
        uuid id PK
        uuid organization_id FK
        string name
        string serial_number "CSR field"
        string environment "sandbox|simulation|production"
        string invoice_type_flags "standard / simplified capability"
        bigint last_icv "invoice counter value"
        string last_invoice_hash "PIH for next doc"
        string status
        uuid zatca_api_profile_id FK
    }
    zatca_credentials {
        uuid id PK
        uuid egs_unit_id FK
        string kind "compliance|production"
        string vault_ref "pointer into SecretVault"
        string request_id
        string status
        timestamptz expires_at
    }
    certificates {
        uuid id PK
        uuid zatca_credential_id FK
        text certificate_pem "public cert only"
        string serial
        string issuer
        timestamptz not_before
        timestamptz not_after
    }
    documents {
        uuid id PK
        uuid organization_id FK
        uuid egs_unit_id FK
        string document_type "invoice|credit_note|debit_note"
        string invoice_kind "standard|simplified"
        string number "merchant-facing, unique per org"
        uuid zatca_uuid UK
        bigint icv
        string currency
        numeric total_excl_vat
        numeric total_vat
        numeric total_incl_vat
        string status "lifecycle"
        string local_validation_status
        string sdk_validation_status
        string zatca_status
        uuid compliance_version_id FK
        string xml_version
        string validation_version
        string source "api|woocommerce|dashboard|sdk"
        string external_ref "e.g. woo order id"
        timestamptz issued_at
    }
    document_lines {
        uuid id PK
        uuid document_id FK
        int line_no
        string name
        numeric quantity
        numeric unit_price
        numeric line_extension
        string vat_category "S|Z|E|O (verify)"
        numeric vat_rate
        numeric vat_amount
        string exemption_reason_code
    }
    document_references {
        uuid id PK
        uuid document_id FK
        uuid referenced_document_id FK
        string referenced_number
        string reason
    }
    document_artifacts {
        uuid id PK
        uuid document_id FK
        string kind "unsigned_xml|signed_xml|cleared_xml|pdf|qr_png"
        string storage_key
        string sha256
        bigint size_bytes
    }
    document_hashes {
        uuid document_id PK
        string invoice_hash
        string previous_invoice_hash
        bigint icv
    }
    submissions {
        uuid id PK
        uuid document_id FK "UNIQUE"
        string channel "reporting|clearance"
        string status
        int attempt_count
        timestamptz submitted_at
        timestamptz finalized_at
    }
    submission_attempts {
        uuid id PK
        uuid submission_id FK
        int attempt_no
        string request_id
        int http_status
        int duration_ms
        string failure_class "transient|permanent|unknown"
    }
    zatca_responses {
        uuid id PK
        uuid submission_attempt_id FK
        string reporting_or_clearance_status
        jsonb validation_results "warnings/errors as returned"
        string raw_storage_key
    }
    compliance_versions {
        uuid id PK
        string code "e.g. ZATCA-2023.05-v1.2"
        date effective_from
        date effective_to
        jsonb profile "xml/qr/security/api versions"
        string status "draft|active|retired"
    }
```

## 3. Why one `documents` table (Decision D4)

- ICV (invoice counter) and Previous Invoice Hash chain run **per EGS unit across all document types** — **REQUIRES OFFICIAL ZATCA VERIFICATION** (current understanding from Security Features standard v1.2). One table gives one ordered sequence and one locking point.
- Credit/debit notes share ~95% of structure with invoices.
- The API still exposes `/invoices`, `/credit-notes`, `/debit-notes` separately; Eloquent subtypes (`Invoice`, `CreditNote`, `DebitNote` with global scope on `document_type`) keep code readable.
- If the prompt's literal `credit_notes`/`debit_notes` tables are required, we can expose them as PostgreSQL views.

## 4. Remaining tables (no diagram)

`roles`, `permissions`, `model_has_roles` (spatie), `invitations`, `branding_profiles`, `mfa_factors`, `tax_categories`, `tax_rates`, `refund_policies`, `qr_codes` (merged into `document_artifacts` + `documents.qr_tlv_base64`), `validation_results` (+ `validation_errors` rows), `zatca_api_profiles`, `zatca_error_catalog`, `plan_features`, `usage_counters`, `billing_invoices`, `audit_logs`, `notifications`, `support_tickets`, `health_reports`, `feature_flags`, `system_settings`, `announcements`, `connected_stores`, `onboarding_sessions`, `compliance_checks`.

## 5. Key constraints & indexes (query-pattern driven)

| Table | Constraint / Index | Why |
|-------|--------------------|-----|
| documents | `UNIQUE(organization_id, document_type, number)` | No duplicate merchant numbers |
| documents | `UNIQUE(egs_unit_id, icv)` | Chain integrity |
| documents | `UNIQUE(zatca_uuid)` | ZATCA UUID uniqueness |
| documents | `UNIQUE(organization_id, source, external_ref, document_type) WHERE external_ref IS NOT NULL` | Woo order can't produce two invoices |
| documents | `(organization_id, status, created_at DESC)` | Dashboard lists |
| documents | partial `(status) WHERE status IN ('QUEUED','RETRYING','SUBMITTED')` | Workers/scanner |
| submissions | `UNIQUE(document_id)` | Never submit the same document twice |
| idempotency_keys | `UNIQUE(organization_id, endpoint, key)` | Idempotency |
| usage_records | `UNIQUE(dedupe_key)` | No double counting |
| api_keys | `UNIQUE(key_hash)` | O(1) auth |
| audit_logs | Partitioned monthly by `created_at`; `(organization_id, created_at)`, `(request_id)` | Volume + support search |
| webhook_deliveries | `(status, next_attempt_at)` | Retry sweeper |

## 6. Immutability

- Once a document receives an ICV (it has entered the signing chain), a DB trigger rejects updates to its identity/financial columns, rejects deletion, and freezes its lines, allowances/charges and references; only status columns may change. Before that point a `VALIDATION_FAILED` document can still be corrected (see lifecycle in doc 05).
- `egs_units.last_icv` can only increase (trigger).
- `audit_logs`, `document_hashes`, `zatca_responses`, `submission_attempts`: application DB role has `INSERT, SELECT` only (no `UPDATE/DELETE`).

## 7. Retention classes

| Class | Examples | Default policy |
|-------|----------|----------------|
| Compliance | documents, lines, artifacts, hashes, submissions, ZATCA responses | Retained regardless of subscription state; period configurable (legal minimum **REQUIRES LEGAL VERIFICATION**) |
| Audit | audit_logs | Long retention, cold storage after N months |
| Operational | webhook deliveries, usage records | 13–24 months |
| Temporary | idempotency keys, onboarding OTP state, export bundles | Hours–days |
| Logs | app logs, traces | 30–90 days in log platform |

Subscription expiry → account becomes **read-only + export**, never auto-delete compliance data.
