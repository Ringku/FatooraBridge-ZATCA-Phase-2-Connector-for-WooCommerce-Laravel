# 04 — ZATCA Integration: Flows, Engines, Compliance Versioning

## 1. ZATCA verification register

Verification pass of 2026-10-05. **Status legend:**

- **OFFICIAL**: confirmed on zatca.gov.sa.
- **CORROBORATED**: consistent across ZATCA's developer community forum and widely used
  implementations, but not yet read in the current official spec. Must be confirmed before the phase
  that uses it.
- **REQUIRES OFFICIAL ZATCA VERIFICATION**: an unverified assumption. Built behind an adapter or a
  profile parameter only.

| # | Fact | Status | Source / next action |
|---|---|---|---|
| Z1 | Latest **XML Implementation Standard** is *vF dated 2023-05-19* | OFFICIAL | zatca.gov.sa → Systems Developers → E-Invoice specifications. Check again at Phase 5 kickoff. |
| Z2 | Latest **Data Dictionary** is *vF dated 2023-05-19* (xlsx) | OFFICIAL | Same page |
| Z3 | **Security Features Implementation Standards v1.2** (2023-05-19) | OFFICIAL (document exists); latest-version status CORROBORATED | zatca.gov.sa PDF. Confirm no newer version at Phase 7 kickoff. |
| Z4 | XML cryptographic stamp = **XAdES** enveloped signature (ETSI EN 319 132-1), **ECDSA on secp256k1 with SHA-256** | CORROBORATED | Read Security Standard v1.2 in full in Phase 7 |
| Z5 | Gateway base URLs: `https://gw-fatoora.zatca.gov.sa/e-invoicing/{developer-portal \| simulation \| core}` | CORROBORATED | ZATCA developer community forum. Forum also reports the legacy `gw-apic-gov.gazt.gov.sa` host was decommissioned on 14 Sep 2025. Confirm in the Developer Portal API docs (sandbox.zatca.gov.sa). |
| Z6 | Endpoints: `POST /compliance` (CSR → compliance CSID), `POST /compliance/invoices` (compliance checks), `POST /production/csids` (production CSID), `POST /invoices/reporting/single`, `POST /invoices/clearance/single` | CORROBORATED | Same as Z5 |
| Z7 | Headers: `OTP` on compliance CSID request; `Accept-Version: V2`; HTTP Basic auth with `binarySecurityToken` as username and `secret` as password | CORROBORATED | Same as Z5 |
| Z8 | `Clearance-Status` header semantics on the clearance endpoint; `Accept-Language` | REQUIRES OFFICIAL ZATCA VERIFICATION | API spec |
| Z9 | Production CSID **renewal** mechanism (method, OTP requirement) and CSID validity period | REQUIRES OFFICIAL ZATCA VERIFICATION | API spec / Fatoora portal |
| Z10 | CSR content: subject/extension fields (EGS serial, VAT number, invoice-type capability, address, industry) and certificate template name per environment | REQUIRES OFFICIAL ZATCA VERIFICATION | Developer Portal manual, Fatoora CLI docs |
| Z11 | QR TLV tag list (phase-2 tags incl. hash, signature, public key, certificate signature) and which tags apply to standard vs simplified | REQUIRES OFFICIAL ZATCA VERIFICATION | Security Standard v1.2 |
| Z12 | Canonicalization algorithm and the exact element-exclusion rules used for the invoice hash | REQUIRES OFFICIAL ZATCA VERIFICATION | Security Standard + SDK cross-check |
| Z13 | Initial PIH value for the first document of an EGS unit; whether rejected documents remain in the chain | REQUIRES OFFICIAL ZATCA VERIFICATION | XML standard / FAQ |
| Z14 | Simplified-invoice reporting deadline (commonly cited as 24 h) | REQUIRES OFFICIAL ZATCA VERIFICATION | E-invoicing regulation / detailed guideline |
| Z15 | Document type codes (invoice / credit / debit) and the `InvoiceTypeCode/@name` transaction-flag string | REQUIRES OFFICIAL ZATCA VERIFICATION | XML standard (Z1) |
| Z16 | Required compliance-check sample set per EGS capability (standard/simplified × invoice/credit/debit) | REQUIRES OFFICIAL ZATCA VERIFICATION | Developer Portal manual |
| Z17 | Clearance response returns a ZATCA-stamped cleared invoice (with QR) that must be what is shared with the buyer | REQUIRES OFFICIAL ZATCA VERIFICATION | API spec |
| Z18 | Behaviour on resubmission of an identical UUID/hash (duplicate detection) | REQUIRES OFFICIAL ZATCA VERIFICATION | API spec / sandbox experiment |
| Z19 | Developer-portal sandbox uses fixed dummy taxpayer data | CORROBORATED | Community forum. Confirm when sandbox access is set up. |
| Z20 | ZATCA SDK licence: may it be redistributed inside a container image? | REQUIRES OFFICIAL ZATCA VERIFICATION (legal) | SDK licence terms |
| Z21 | Error/warning code catalogue returned by the APIs | REQUIRES OFFICIAL ZATCA VERIFICATION | Only verified codes go into `zatca_error_catalog` |

**Process rule:** every `REQUIRES OFFICIAL ZATCA VERIFICATION` item becomes a ticket that blocks its
phase. Once resolved, the source (document, version, section) is recorded in the compliance profile
metadata.

## 2. ZATCA integration flow

```mermaid
flowchart LR
    IN[API / Woo / SDK / UI input] --> MAP[Integration mapper → CanonicalDocument DTO]
    MAP --> V1[1 Application validation]
    V1 --> V2[2 Business rules: totals, VAT, rounding, references]
    V2 --> NUM[Lock EGS chain → assign ICV, PIH, UUID]
    NUM --> XML[UBL builder → unsigned XML]
    XML --> V3[3 XSD schema validation]
    V3 --> V4[4 ZATCA rule-set validation]
    V4 --> HASH[Hash → sign XAdES → embed]
    HASH --> QRG[QR/TLV from same canonical data + signature]
    QRG --> V5[5 Signature verify + 6 QR decode/compare]
    V5 --> COMMIT[(Commit: document issued, chain head advanced, artifacts stored)]
    COMMIT --> RESP[Return 201/202 + QR to caller]
    COMMIT -.async.-> SDKV[SDK validation, advisory]
    COMMIT -.async.-> SUB{standard or simplified?}
    SUB -- simplified --> REP[Reporting API]
    SUB -- standard --> CLR[Clearance API]
    REP & CLR --> PARSE[Parse response, map messages, explain errors]
    PARSE --> ST[Update submission + document status → outbox → webhooks]
```

Step 7 (final submission validation) runs in the submit job just before the HTTP call. It checks
that the certificate is valid and unexpired, that the environment matches, that the artifact checksum
matches the stored hash, and that the document isn't already finalized.

**Issuance is one DB transaction.** If anything between `NUM` and `COMMIT` fails, the transaction
rolls back and the chain head does not advance, so no ICV gap and no orphaned PIH is left behind.
The private key is decrypted only inside this step, held in memory, and zeroed afterwards as far as
PHP allows.

**Serialization:** `SELECT ... FROM egs_chain_state WHERE egs_unit_id = ? FOR UPDATE` serializes
issuance per EGS unit. Throughput per unit is bounded by about one signing operation (milliseconds).
High-volume merchants get several EGS units (for example one per store or branch), and the router
picks one.

## 3. CSID onboarding flow

```mermaid
sequenceDiagram
    actor U as Merchant (wizard)
    participant P as Platform
    participant KV as KeyVault
    participant Z as Fatoora API (env bound to EGS unit)
    U->>P: Steps 1–5: business, VAT, address, invoice config, EGS unit
    P->>P: Validate inputs (VAT format etc. per profile)
    P->>KV: Generate secp256k1 key pair; store encrypted private key
    P->>P: Step 6: build CSR (fields per Z10)
    U->>P: Step 7: paste OTP from Fatoora portal
    P->>Z: Step 8: POST /compliance (CSR, OTP)
    Z-->>P: compliance CSID (token, secret, requestID)
    P->>KV: store secret; certificates(kind=compliance)
    loop Step 9: required samples (Z16)
        P->>P: generate + sign sample document with compliance cert
        P->>Z: POST /compliance/invoices
        Z-->>P: result per sample
    end
    P->>Z: Step 10–11: POST /production/csids (compliance requestID, auth=compliance CSID)
    Z-->>P: production CSID
    P->>KV: store; certificates(kind=production, active)
    P->>Z: Step 12: connection test (non-mutating where possible, REQUIRES VERIFICATION)
    P-->>U: Step 13: Ready (environment badge shown)
```

- Each step is persisted in `onboarding_sessions.step_log`, so the wizard is resumable. Every step
  shows *what is happening, why, what to do, what succeeded or failed, how to fix it* (§8). The copy
  lives in translation files (ar/en).
- An OTP is short-lived and single-use. It is never logged, never stored after use, and the field is
  masked.
- **Renewal** reuses the same flow from Step 6 with a new key pair (key rotation by design). Old
  certificates remain stored for verifying historical documents.
- Certificate monitoring (daily job) emits `certificate.expiring` at 30/14/7/1 days (configurable) and
  `certificate.expired`, and turns compliance health yellow or red.

## 4. Invoice lifecycle

Two orthogonal state machines on each document: the **lifecycle** of the document and the
**submission** status with ZATCA.

```mermaid
stateDiagram-v2
    direction LR
    state Lifecycle {
        [*] --> DRAFT
        DRAFT --> CANCELLED: discard (never issued)
        DRAFT --> ISSUED: validate+number+sign+QR
        ISSUED --> [*]: immutable, corrections via notes
    }
```

```mermaid
stateDiagram-v2
    direction LR
    [*] --> PENDING: issued
    PENDING --> SUBMITTED: job sends request
    SUBMITTED --> REPORTED: simplified accepted
    SUBMITTED --> CLEARED: standard accepted
    SUBMITTED --> REJECTED: ZATCA rejects (permanent)
    SUBMITTED --> RETRYING: transient error / timeout
    RETRYING --> SUBMITTED: backoff elapsed
    RETRYING --> FAILED: max attempts
    FAILED --> RETRYING: admin/manual retry
    REPORTED --> [*]
    CLEARED --> [*]
    REJECTED --> [*]: fix via new document / note
```

- `has_warnings` is a flag on REPORTED/CLEARED, because ZATCA can accept with warnings. Warnings are
  shown in the UI and are not hidden.
- `PARTIALLY_PROCESSED` (from the brief) is used only for **batch** API requests whose items reached
  different outcomes. A single document is never partially processed.
- `CANCELLED` applies only to drafts. An issued document can't be cancelled, only reversed by a credit
  note.
- **Standard (clearance) invoices:** the PDF and buyer copy are released only after `CLEARED`, using
  the ZATCA-returned XML (Z17). Until then the UI and the WooCommerce plugin show "awaiting
  clearance".
- **A rejected document is never edited and resent.** Its number and ICV stay consumed (subject to
  Z13). The user issues a corrected document, and the UI pre-fills it from the rejected one.

## 5. Credit / debit note lifecycle

```mermaid
flowchart TB
    R[Refund in WooCommerce / API credit-note request] --> POL{Refund policy<br/>tenant-configurable}
    POL -- auto --> CN
    POL -- require approval --> APP[Queue for approval in dashboard] --> CN
    POL -- ignore e.g. pre-invoice refund --> LOG[Log decision, no document]
    CN[Build credit note DTO] --> REF{Original document exists,<br/>issued and in same org?}
    REF -- no --> ERR[422 ORIGINAL_DOCUMENT_REQUIRED]
    REF -- yes --> AMT{Cumulative credited ≤ original total?}
    AMT -- no --> ERR2[422 CREDIT_EXCEEDS_ORIGINAL]
    AMT -- yes --> ISS[Same issuance pipeline: validate → number → sign → QR]
    ISS --> SUBM[Report or clear, following the original's transaction kind]
```

- The note's reason is required. Reason handling follows Z15 and the XML standard.
- Partial refunds produce line-level credit notes. Shipping or fee refunds map to allowance/charge
  lines.
- Refund policies are configurable per organization: `auto | approval | off`, plus thresholds. This
  meets §17's requirement not to blindly generate a note for every refund. The decision is stored on
  `refunds.policy_decision`.

## 6. UBL/XML engine

- **Builder:** typed PHP objects (`Invoice`, `Party`, `TaxTotal`, `InvoiceLine`, ...) serialized with
  `DOMDocument` / `XMLWriter` and the namespace map from the compliance profile. String concatenation
  is not used.
- **Deterministic:** fixed element order per profile, fixed decimal formatting, and no
  locale-dependent formatting. Golden-file tests compare byte-for-byte.
- **Mappers per profile:** `Zatca\Profiles\V2023_05\InvoiceMapper` etc. A new XML standard version
  means a new mapper class. Old ones stay for historical re-rendering and verification.
- **Tax engine:** per-line VAT by category (standard, zero-rated, exempt, out-of-scope, each with a
  reason code), document-level allowances and charges, and multiple rates producing one TaxSubtotal
  per category/rate. The rounding strategy comes from the profile (Z1/Z2).

## 7. Validation engine

Each rule is a class implementing `ValidationRule { code(); layer(); appliesTo(ctx); validate(ctx): Result }`.
Rules register into a `RuleSet` that belongs to a compliance profile. The DB (`validation_rule_versions`)
holds the enable/disable flag, severity overrides and effective dates. The logic stays in code, under
review and tested. Arbitrary rule logic is not stored in the DB.

| Layer | Implementation |
|---|---|
| 1 Application | FormRequest + DTO construction (types, required fields) |
| 2 Business rules | Rule classes: totals, VAT math, references, currency, dates |
| 3 Schema | `DOMDocument::schemaValidate()` against the UBL 2.1 XSDs bundled per profile |
| 4 ZATCA rules | Rule classes mirroring the business rules in the XML standard, each tagged with the rule ID from the standard |
| 5 Signature | Re-verify our own signature and digest after embedding |
| 6 QR | Decode the TLV and compare every field with the canonical data |
| 7 Final submission | See §2 |
| SDK (advisory) | Official SDK result, stored as `layer=sdk` and shown separately |

The result format matches §11 of the brief. Messages are translation keys, so they render in Arabic
or English.

## 8. Signing, hashing, QR

| Service | Responsibility |
|---|---|
| `KeyVault` (interface) | `generateKeyPair()`, `wrap/unwrap`, `withPrivateKey(ref, callable)`. Drivers: `local`, `aws-kms`, `vault`. |
| `CertificateService` | CSR build (Z10), certificate parsing, status, expiry, chain to EGS unit |
| `HashService` | Canonicalize (Z12) → SHA-256 → base64. Also the certificate and signed-properties digests. |
| `SigningService` | Build the XAdES `ds:Signature` / `xades:SignedProperties`, sign with ECDSA-SHA256 through ext-openssl |
| `SignatureValidationService` | Verify signature and digests, detect tampering (artifact checksum ≠ stored hash) |
| `QrService` | TLV encode (tag byte, length, UTF-8 value) → base64 from `CanonicalDocument` + `SignatureResult`. Never reads from the XML text. |

- Libraries: PHP ext-openssl (secp256k1 is supported by OpenSSL), ext-dom (C14N), and a
  well-maintained ASN.1/X.509 library (for example `phpseclib` v3) for CSR extensions OpenSSL can't
  express from PHP. **Cryptography is not hand-rolled.** Only the XAdES structure is assembled
  (it's XML, not crypto).
- **C14N risk:** PHP's `DOMNode::C14N()` implements C14N 1.0. If Z12 confirms C14N 1.1 is required,
  outputs are identical for documents without `xml:id`/`xml:base` inheritance edge cases, but this must
  be proven with golden files cross-checked by the official SDK. Fallback if it doesn't hold: a
  dedicated canonicalizer adapter.

## 9. Compliance version management

```mermaid
flowchart TB
    CV[ComplianceVersion e.g. 'zatca-2023.05-r1'<br/>status, effective_from/to] --> XS[InvoiceSchemaVersion<br/>XSDs, namespaces, mapper class]
    CV --> RS[ZatcaRuleSet / ValidationRuleVersion<br/>enabled rules, severities]
    CV --> SS[SecurityStandardVersion<br/>c14n, algorithms, XAdES template]
    CV --> QV[QrVersion<br/>tag map per transaction kind]
    CV --> AV[ApiVersion<br/>endpoint paths, headers, response parser]
    CV --> PR[Parameters<br/>deadlines, rounding, limits]
    DOC[documents.compliance_version_id] --> CV
```

- Exactly one version is `active` per ZATCA environment at a given instant (effective-dated). Issuance
  resolves it with `ComplianceVersionResolver::for(egsUnit, issuedAt)` and stamps it on the document.
- Each component maps to **code** (a class or strategy registered under a version key) plus **data**
  (DB parameters). A ZATCA change adds new classes and a new version. Old versions are never edited.
- **Change-management workflow (admin):** create a draft version → run the **compatibility suite**
  (golden documents re-generated and compared, SDK validation, sandbox submission) → review the
  "affected tenants" report → schedule `effective_from` → activate → monitor. Rollback means
  re-activating the previous version for new documents. Historical documents are never touched.
- `ApiVersion` isolates Fatoora endpoint paths, headers and response parsing behind
  `ZatcaGatewayClient`. That's where Z5–Z9 and Z18 live, so an API change is a new adapter, not a
  rewrite.

## 10. Error explanation engine

- ZATCA messages are stored verbatim (`zatca_messages`). Explanations come from `zatca_error_catalog`,
  which maps a verified code to translation keys (`what`, `why`, `fix`) and records the source document.
- **Unverified mappings show the raw ZATCA message**, plus, optionally, a separate block labelled
  "Our interpretation (not from ZATCA)" when `is_internal_interpretation = true`. Nothing is presented
  as an official explanation unless it is one (§31).
- Local validation errors (our own codes such as `VAT_TOTAL_MISMATCH`) are fully ours to explain and
  are clearly labelled as local checks.

## 11. Compliance health scanner

A daily job, plus an on-demand run, evaluates checks (connection, certificate validity and expiry,
credentials present, EGS configured, VAT config, recent validation failure rate, rejected and failed
submissions, pending submissions near the deadline, failed jobs, webhook dead letters, API error rate).
Results are scored **green / yellow / red** with human-readable reasons and links to fixes. The UI
copy says "technical health", never legal certification (§32).
