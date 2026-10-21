# 05 — ZATCA Integration, Onboarding & Document Lifecycles

> Every ZATCA-specific statement below is tagged with a verification ID from [doc 10](10-zatca-verification-register.md). Items marked **VERIFY** must be confirmed against the current official ZATCA documentation before the corresponding phase is coded. All of them sit behind an adapter/config so they can change without touching business code.

## 1. End-to-end integration flow

```mermaid
sequenceDiagram
    autonumber
    participant C as Channel (Woo / SDK / API)
    participant API as Core API
    participant Q as Queue (Horizon)
    participant E as ComplianceEngine
    participant S as SDK sidecar
    participant G as ZatcaGateway
    participant Z as ZATCA Fatoora
    participant W as Webhook dispatcher

    C->>API: POST /invoices (Idempotency-Key)
    API->>API: auth · scope · idempotency · app+business validation
    API-->>C: 202 QUEUED (id, uuid)
    API->>Q: PrepareDocumentJob
    Q->>E: lock EGS unit → allocate ICV, read PIH
    E->>E: map → UBL XML → schema + business rules
    E->>S: validate XML (official rules)
    S-->>E: sdk result (stored separately)
    E->>E: hash → sign → QR → embed → self-verify signature + QR
    E->>Q: commit chain (ICV, hash) · release lock
    Q->>G: SubmitDocumentJob (reporting or clearance)
    G->>Z: POST (signed XML base64, hash, uuid) with PCSID auth
    Z-->>G: response (status, warnings/errors, cleared XML for clearance)
    G->>G: classify: success / permanent / transient
    G->>Q: final status (+ retry schedule if transient)
    Q->>W: outbox event → webhooks
```

## 2. Signing chain concurrency (critical correctness point)

Each EGS unit has a strictly increasing **ICV** and each document embeds the **hash of the previous document** (PIH) — **VERIFY Z-SEC-03**. Therefore:

- Preparation for a given EGS unit is **serialized**: `SELECT … FROM egs_units WHERE id = ? FOR UPDATE` inside the transaction that allocates ICV, computes the hash, and updates `last_icv` / `last_invoice_hash`.
- Preparation jobs use a per-EGS queue key (`WithoutOverlapping` keyed by EGS id) so workers don't pile up on the row lock.
- A document that fails validation **before** signing does not consume an ICV. Once signed, a document is in the chain forever; if later rejected, the correction is a new document (credit/debit note), never a re-sign.
- High-volume merchants scale horizontally by **multiple EGS units** (e.g., one per store/branch), not by parallelizing one chain.

## 3. Reporting vs. clearance routing

| Document | Route | Timing | Source |
|----------|-------|--------|--------|
| Simplified (B2C) invoice / note | Reporting API | Within the period ZATCA defines (commonly cited 24h) | **VERIFY Z-API-05, Z-BIZ-01** |
| Standard (B2B) invoice / note | Clearance API | Before sharing with buyer; buyer receives the ZATCA-stamped XML | **VERIFY Z-API-06** |

Route selection is a rule in the active `compliance_version`, not an `if` in code. The clearance "switch" (ZATCA can disable clearance and require reporting for standard invoices) is honoured via the response/config — **VERIFY Z-API-07**.

## 4. Document lifecycle (invoice)

```mermaid
stateDiagram-v2
    [*] --> DRAFT: dashboard draft
    [*] --> QUEUED: API / Woo create
    DRAFT --> QUEUED: issue
    QUEUED --> VALIDATION_FAILED: local/schema/SDK errors (no ICV used)
    VALIDATION_FAILED --> QUEUED: corrected (still unsigned)
    VALIDATION_FAILED --> CANCELLED
    QUEUED --> SIGNED: hash · sign · QR ok
    SIGNED --> SUBMITTED: sent to ZATCA
    SUBMITTED --> REPORTED: reporting accepted
    SUBMITTED --> CLEARED: clearance accepted
    SUBMITTED --> REPORTED_WITH_WARNINGS
    SUBMITTED --> CLEARED_WITH_WARNINGS
    SUBMITTED --> REJECTED: ZATCA rejected (permanent)
    SUBMITTED --> RETRYING: timeout / 5xx / network
    RETRYING --> SUBMITTED
    RETRYING --> FAILED: max attempts reached
    FAILED --> RETRYING: admin/manual retry
    SIGNED --> PARTIALLY_PROCESSED: response ambiguous (timeout after send)
    PARTIALLY_PROCESSED --> SUBMITTED: reconciliation
    REJECTED --> [*]: correct via credit/debit note
    REPORTED --> [*]
    CLEARED --> [*]
```

Prompt status mapping: `PENDING`=`QUEUED`, plus `SUBMITTED`, `CLEARED`, `REPORTED`, `REJECTED`, `FAILED`, `CANCELLED` (pre-signing only), `RETRYING`, `PARTIALLY_PROCESSED`. `*_WITH_WARNINGS` are kept as distinct substates because ZATCA can accept with warnings — **VERIFY Z-API-08**.

**Ambiguous timeouts:** if a request may have reached ZATCA but no response arrived, we must not blindly resend a *different* payload. The retry resends the **identical signed XML** (same UUID/hash), which is safe to reprocess; how ZATCA treats a duplicate UUID submission — **VERIFY Z-API-09**.

**Implementation (Phase 10):** `SIGNED → SUBMITTED` happens when a worker claims the submission (`in_flight`); a timeout leaves the document `RETRYING` and the identical XML is resent, which ZATCA answers as a duplicate (409/208, treated as success). A claim older than `stale_after_seconds` is a crashed worker and is resent by the dispatcher, so `PARTIALLY_PROCESSED` is not used yet. Unknown answers go `SUBMITTED → FAILED` directly.

### Failure classification

| Class | Examples | Action |
|-------|----------|--------|
| Transient | timeout, connection reset, DNS, 429, 5xx, ZATCA maintenance | Retry: exponential backoff + jitter, max N (config, default 8 over ~24h), then `FAILED` + alert |
| Permanent | ZATCA validation error, 400 with business errors | `REJECTED`, no retry, human-readable explanation |
| Credential | 401 / expired / revoked CSID | Pause the EGS unit's queue, mark health RED, notify, no burning retries |
| Unknown | unparseable response | `FAILED`, raw response stored, admin review |

## 5. CSID onboarding flow

```mermaid
sequenceDiagram
    autonumber
    actor M as Merchant
    participant UI as Onboarding Wizard
    participant ON as OnboardingService
    participant V as SecretVault
    participant FP as Fatoora Portal (merchant logs in)
    participant Z as ZATCA API

    M->>UI: Steps 1–5: business, VAT, address, invoice config, EGS unit
    UI->>ON: validate inputs (VAT no. format, CR, address fields)
    ON->>V: generate EC key pair inside vault boundary
    ON->>ON: build CSR with required subject/extension fields (VERIFY Z-CSR-01..03)
    M->>FP: log in to Fatoora portal, generate OTP
    M->>UI: Step 7: enter OTP (short-lived, never logged)
    ON->>Z: request Compliance CSID (CSR + OTP)  (VERIFY Z-API-01)
    Z-->>ON: CCSID token + secret + request id
    ON->>V: store CCSID secret (encrypted)
    loop Step 9: compliance checks per required doc type (VERIFY Z-API-02, Z-ONB-01)
        ON->>ON: generate sample doc via the real engine
        ON->>Z: compliance invoice check
        Z-->>ON: result → compliance_checks
    end
    ON->>Z: request Production CSID (compliance request id)  (VERIFY Z-API-03)
    Z-->>ON: PCSID token + secret
    ON->>V: store PCSID (encrypted, env-bound)
    ON->>Z: Step 12: connection test (VERIFY approach Z-ONB-02)
    ON-->>UI: Step 13: Ready — EGS unit ACTIVE
```

Wizard rules (per prompt §8): each step shows *what is happening · why · what you must do · result · how to fix*. Steps are resumable (`onboarding_sessions.state` JSON, no secrets in it). OTP and CSR content are never written to logs. Renewal re-runs steps 6–13 for an existing EGS unit (`PATCH` renewal endpoint — **VERIFY Z-API-04**).

Required compliance-check document set (which types — standard/simplified × invoice/credit/debit — depends on the capabilities declared in the CSR) — **VERIFY Z-ONB-01**.

## 6. Credit-note lifecycle (refund workflow)

```mermaid
flowchart TD
    R["Refund event<br/>(Woo refund / API / dashboard)"] --> P{"Refund policy<br/>(per org, configurable)"}
    P -- "auto_credit_note = off" --> N["Record refund only<br/>+ suggest CN in dashboard"]
    P -- "manual approval" --> A["Pending approval task<br/>(Accountant role)"]
    P -- "auto" --> C
    A -- approved --> C["Build credit note<br/>ref original invoice · reason · lines/amount"]
    C --> G{"Guards"}
    G -- "original not REPORTED/CLEARED" --> H["Hold until original final<br/>or block with explanation"]
    G -- "cumulative credits > original total" --> X["Reject: over-credit"]
    G -- ok --> L["Same pipeline as invoice:<br/>validate → sign → QR → report/clear"]
    L --> S["credit_note.* webhooks<br/>+ Woo order note"]
```

- Credit note kind (standard/simplified) follows the original invoice — **VERIFY Z-BIZ-03**.
- Reason codes / free-text reason requirement — **VERIFY Z-XML-05**.
- Debit notes follow the same pipeline, triggered manually or via API (price adjustments), never automatically from Woo.

## 7. Compliance update architecture

```mermaid
flowchart LR
    DOC["New official ZATCA doc / SDK release"] --> REV["Compliance Admin review<br/>(verification register updated)"]
    REV --> NEW["New compliance_version (draft)<br/>mapper / rules / QR map / API profile"]
    NEW --> TEST["Compatibility suite:<br/>golden corpus re-generated under new version<br/>+ SDK validation + sandbox run"]
    TEST --> DIFF["Diff report: affected doc types,<br/>tenants, changed fields"]
    DIFF --> ACT["Activate with effective_from date<br/>(optionally per-tenant canary via feature flag)"]
    ACT --> RUN["New docs use new version;<br/>historical docs untouched & re-renderable with their own version"]
```

- `compliance_versions.profile` pins: `xml_mapper`, `validation_ruleset`, `security_standard`, `qr_map`, `api_profile`, `sdk_version`.
- Versioned code lives side by side (`UblMapperV1_2`, `UblMapperV1_3`) and is selected by the profile; old classes are never deleted while documents reference them.
- **Golden corpus:** a set of canonical documents (every type × VAT category × allowance/charge combo × currency) with expected XML; any change producing a diff fails CI unless the version is bumped.
- Historical documents are never re-generated or re-signed; PDF re-rendering reads stored XML.

## 8. Error explanation engine

`zatca_error_catalog(code, source, verified bool, title_en/ar, cause_en/ar, fix_en/ar, doc_reference)`.

- Raw ZATCA error codes/messages are **always** stored and shown to admins verbatim.
- Merchant-facing explanation shown only from catalog entries; entries with `verified=false` are labelled *"FatooraBridge interpretation"*.
- Unknown codes fall back to the raw message + "We're reviewing this error" and auto-create an admin task to catalog it.
