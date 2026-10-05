# 02 — Database ERD (PostgreSQL)

Conventions

- Primary keys are **UUIDv7** (time-ordered, so they index well and are safe to expose). Human-facing
  numbers such as invoice numbers are separate columns.
- Every tenant-owned table has `organization_id uuid NOT NULL` + FK + RLS policy (see 03 §3).
- Money is stored as `numeric(19,4)` for line math, with ZATCA-rounded totals stored explicitly. The
  rounding rules come from the compliance profile.
- Timestamps are `timestamptz`, stored in UTC. The ZATCA issue date/time is stored as the exact
  values written to the XML.
- **Compliance records are never hard-deleted.** Soft delete is used only for master data.
- Large artifacts (XML, PDF) live in object storage. The DB keeps a pointer, a SHA-256 checksum and
  the size.

## 2.1 Tenancy, identity, commercial

```mermaid
erDiagram
    agencies ||--o{ organizations : manages
    agencies ||--o| brandings : "white-label"
    organizations ||--o{ memberships : has
    users ||--o{ memberships : has
    agencies ||--o{ agency_memberships : has
    users ||--o{ agency_memberships : has
    roles ||--o{ memberships : grants
    roles ||--o{ agency_memberships : grants
    roles }o--o{ permissions : role_permissions
    organizations ||--o{ api_keys : owns
    organizations ||--o| subscriptions : has
    agencies ||--o| subscriptions : has
    plans ||--o{ subscriptions : defines
    plans ||--o{ plan_entitlements : includes
    organizations ||--o{ usage_records : meters

    agencies {
        uuid id PK
        string name
        string status
        bool white_label_enabled
    }
    organizations {
        uuid id PK
        uuid agency_id FK "nullable"
        string legal_name_ar
        string legal_name_en
        string vat_number
        string crn_or_other_id
        string status
        string data_region
    }
    users {
        uuid id PK
        string email UK
        string password_hash
        timestamptz mfa_enabled_at
        string locale
    }
    memberships {
        uuid id PK
        uuid user_id FK
        uuid organization_id FK
        uuid role_id FK
    }
    agency_memberships {
        uuid id PK
        uuid user_id FK
        uuid agency_id FK
        uuid role_id FK
    }
    roles {
        uuid id PK
        string scope "platform|agency|merchant"
        string key
    }
    permissions {
        uuid id PK
        string key UK
    }
    brandings {
        uuid id PK
        uuid agency_id FK
        string brand_name
        string logo_path
        jsonb colors
        string support_email
        string custom_domain UK
    }
    api_keys {
        uuid id PK
        uuid organization_id FK
        string prefix UK
        string secret_hash
        jsonb scopes
        string environment
        timestamptz last_used_at
        timestamptz revoked_at
    }
    plans {
        uuid id PK
        string key UK
        string interval
        jsonb price_minor
        bool active
    }
    plan_entitlements {
        uuid id PK
        uuid plan_id FK
        string feature_key
        bigint limit_value
    }
    subscriptions {
        uuid id PK
        string subscriber_type
        uuid subscriber_id
        uuid plan_id FK
        string status
        timestamptz current_period_end
        string provider_ref
    }
    usage_records {
        uuid id PK
        uuid organization_id FK
        string metric
        string dedupe_key UK
        int quantity
        timestamptz occurred_at
    }
```

The brief's `agency_clients` table is the `organizations.agency_id` relationship. A separate join table
would only be needed if one merchant could belong to several agencies, which is not recommended.

## 2.2 ZATCA onboarding and credentials

```mermaid
erDiagram
    organizations ||--o{ egs_units : operates
    egs_units ||--o{ onboarding_sessions : goes_through
    egs_units ||--o{ certificates : holds
    certificates ||--|| key_material : "encrypted private key"
    onboarding_sessions ||--o{ compliance_checks : runs
    egs_units ||--|| egs_chain_state : "ICV/PIH head"

    egs_units {
        uuid id PK
        uuid organization_id FK
        string zatca_environment "developer_portal|simulation|core"
        string common_name
        string serial_number
        string invoice_type_capability
        string branch_name
        string industry
        jsonb location
        string status
    }
    onboarding_sessions {
        uuid id PK
        uuid egs_unit_id FK
        string step
        string status
        jsonb step_log
        uuid compliance_version_id FK
    }
    compliance_checks {
        uuid id PK
        uuid onboarding_session_id FK
        string sample_type
        string result
        jsonb response_summary
        uuid submission_attempt_id FK
    }
    certificates {
        uuid id PK
        uuid egs_unit_id FK
        string kind "compliance|production"
        string zatca_request_id
        text certificate_pem
        string serial
        timestamptz not_before
        timestamptz not_after
        string secret_ref "KeyVault ref"
        string status
    }
    key_material {
        uuid id PK
        uuid certificate_id FK
        bytea ciphertext
        bytea wrapped_dek
        string kek_ref
        string algorithm
        timestamptz rotated_at
    }
    egs_chain_state {
        uuid egs_unit_id PK
        bigint last_icv
        string last_invoice_hash
        uuid last_document_id
        bigint lock_version
    }
```

The brief's `zatca_credentials` table is split into `certificates` (public material plus a KeyVault
reference for the API secret) and `key_material` (encrypted private key). The secret and the private
key are never stored in plaintext columns.

`egs_chain_state` is the serialization point for the invoice counter (ICV) and the previous invoice
hash (PIH). It is locked with `SELECT ... FOR UPDATE` inside the issuance transaction (see 04 §4).

## 2.3 Documents (invoices, credit notes, debit notes)

```mermaid
erDiagram
    organizations ||--o{ customers : has
    organizations ||--o{ products : has
    organizations ||--o{ tax_rates : configures
    egs_units ||--o{ documents : issues
    customers ||--o{ documents : billed
    documents ||--o{ document_lines : contains
    documents ||--o{ document_allowance_charges : has
    documents ||--o{ documents : "billing reference (notes → original)"
    document_lines }o--|| tax_rates : uses
    document_lines }o--o| products : references
    documents ||--o{ document_artifacts : produces
    documents ||--o| document_signatures : signed_by
    documents ||--o| qr_codes : has
    documents ||--o{ validation_results : validated
    validation_results ||--o{ validation_errors : lists
    compliance_versions ||--o{ documents : produced
    refunds }o--o| documents : "→ credit note"

    customers {
        uuid id PK
        uuid organization_id FK
        string name
        string vat_number
        jsonb address
        string external_ref
    }
    products {
        uuid id PK
        uuid organization_id FK
        string name_ar
        string name_en
        string sku
        uuid default_tax_rate_id FK
    }
    tax_rates {
        uuid id PK
        uuid organization_id FK
        string category_code
        numeric rate
        string exemption_reason_code
        string exemption_reason_text
    }
    documents {
        uuid id PK
        uuid organization_id FK
        uuid egs_unit_id FK
        string document_type "invoice|credit_note|debit_note"
        string transaction_kind "standard|simplified"
        string invoice_type_flags
        string number
        uuid zatca_uuid UK
        bigint icv
        string pih
        string invoice_hash
        timestamptz issued_at
        string currency
        numeric total_excl_vat
        numeric total_vat
        numeric total_incl_vat
        uuid billing_reference_document_id FK
        string note_reason
        string lifecycle_status
        string submission_status
        uuid compliance_version_id FK
        string source "api|woocommerce|sdk|dashboard"
        string external_ref
        string idempotency_key
    }
    document_lines {
        uuid id PK
        uuid document_id FK
        int line_no
        string name
        numeric quantity
        string unit_code
        numeric unit_price
        numeric line_extension
        uuid tax_rate_id FK
        numeric vat_amount
        jsonb tax_snapshot
    }
    document_allowance_charges {
        uuid id PK
        uuid document_id FK
        bool is_charge
        numeric amount
        string reason
        string tax_category
    }
    document_artifacts {
        uuid id PK
        uuid document_id FK
        string kind "unsigned_xml|signed_xml|cleared_xml|pdf"
        string storage_key
        string sha256
        int bytes
        timestamptz created_at
    }
    document_signatures {
        uuid document_id PK
        uuid certificate_id FK
        string signature_value
        string signed_properties_hash
        timestamptz signing_time
    }
    qr_codes {
        uuid document_id PK
        text tlv_base64
        string source "self|zatca_cleared"
    }
    validation_results {
        uuid id PK
        uuid document_id FK
        string layer "app|business|schema|zatca_rules|signature|qr|sdk"
        bool passed
        uuid validation_rule_version_id FK
        timestamptz ran_at
    }
    validation_errors {
        uuid id PK
        uuid validation_result_id FK
        string code
        string field
        string severity
        string message_key
    }
    refunds {
        uuid id PK
        uuid organization_id FK
        string external_ref
        numeric amount
        string policy_decision
        uuid credit_note_document_id FK
    }
```

- `zatca_uuid` is unique per organization and environment, and `(egs_unit_id, icv)` is unique.
  Together these give a DB-level guarantee that duplicate documents can't exist.
- `document_lines.tax_snapshot` freezes the rate, category and exemption reason as issued, so later
  edits to a tax rate can't change history.
- Once `lifecycle_status >= issued`, the document row and its lines are immutable. A DB trigger
  rejects UPDATE of financial columns. Corrections are made with credit/debit notes.

## 2.4 Submissions, ZATCA responses, compliance versions

```mermaid
erDiagram
    documents ||--o{ submissions : "one per purpose"
    submissions ||--o{ submission_attempts : tries
    submission_attempts ||--o| zatca_responses : receives
    zatca_responses ||--o{ zatca_messages : contains
    zatca_error_catalog ||--o{ zatca_messages : explains
    compliance_versions ||--o{ compliance_version_components : composed_of

    submissions {
        uuid id PK
        uuid organization_id FK
        uuid document_id FK
        string channel "reporting|clearance|compliance_check"
        string zatca_environment
        string status
        int attempt_count
        timestamptz next_attempt_at
        timestamptz finalized_at
    }
    submission_attempts {
        uuid id PK
        uuid submission_id FK
        int attempt_no
        string request_id
        string request_hash
        int http_status
        int latency_ms
        string error_class "transient|permanent|unknown"
        timestamptz sent_at
    }
    zatca_responses {
        uuid id PK
        uuid submission_attempt_id FK
        string reporting_status
        string clearance_status
        string body_storage_key
        timestamptz received_at
    }
    zatca_messages {
        uuid id PK
        uuid zatca_response_id FK
        string type "error|warning|info"
        string code
        string category
        text message
    }
    zatca_error_catalog {
        uuid id PK
        string code UK
        string verified_source
        string explanation_key
        string fix_key
        bool is_internal_interpretation
    }
    compliance_versions {
        uuid id PK
        string key UK
        string status "draft|active|retired"
        timestamptz effective_from
        timestamptz effective_to
    }
    compliance_version_components {
        uuid id PK
        uuid compliance_version_id FK
        string component "xml_schema|rule_set|security|api|qr|validation"
        string component_version
    }
```

## 2.5 Platform, developer and operations tables

| Table | Key columns | Notes |
|---|---|---|
| `idempotency_keys` | org_id, key, endpoint, request_hash, response_status, response_body (encrypted), status, expires_at | Unique `(organization_id, endpoint, key)` |
| `webhook_endpoints` | org_id, url, secret_ref, previous_secret_ref, events[], status | Secret rotation keeps the previous secret valid for a grace window |
| `webhook_events` | id (event_id), org_id, type, payload, created_at | Outbox, written in the same transaction as the domain change |
| `webhook_deliveries` | event_id, endpoint_id, attempt, http_status, latency, next_attempt_at, status | Replay creates a new delivery for the same event_id |
| `audit_logs` | id, actor_type, actor_id, org_id, ip, action, resource_type, resource_id, before, after, result, request_id, created_at | Append-only: the app DB role has INSERT/SELECT only. Partitioned monthly. |
| `notifications` | Standard Laravel table | — |
| `support_tickets` | org_id, subject, status, linked document/submission ids | — |
| `feature_flags` | key, default, rules (jsonb: org/agency/plan/percent) | — |
| `system_settings` | key, value (jsonb), updated_by | Audited |
| `retention_policies` | data_class, retain_for, action | See 06 §4 |
| `api_request_logs` | org_id, api_key_id, route, status, latency, request_id | Partitioned. Feeds usage and analytics. |

## 2.6 Key indexes (by query pattern)

| Query | Index |
|---|---|
| Dashboard list, filtered by status and date | `documents (organization_id, issued_at DESC)`, `documents (organization_id, submission_status, issued_at DESC)` |
| Look up by ZATCA UUID / number / external ref | `UNIQUE (organization_id, zatca_uuid)`, `(organization_id, number)`, `(organization_id, source, external_ref)` |
| Worker pickup | Partial index `submissions (next_attempt_at) WHERE status IN ('PENDING','RETRYING')` |
| Chain integrity | `UNIQUE (egs_unit_id, icv)` |
| Certificate expiry scan | `certificates (not_after) WHERE status = 'active'` |
| Support search by request id | `submission_attempts (request_id)`, `audit_logs (request_id)` |
| Usage dedupe | `UNIQUE usage_records (dedupe_key)` |
