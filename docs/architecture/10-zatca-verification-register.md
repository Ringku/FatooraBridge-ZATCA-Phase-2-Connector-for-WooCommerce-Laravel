# 10 — ZATCA Verification Register

**Rule:** no item below may be coded as a hard fact until its status is `VERIFIED`, with a citation to an official ZATCA source (document title, version, date, section). Until then it lives in configuration / an adapter and is labelled **REQUIRES OFFICIAL ZATCA VERIFICATION**.

## Source check performed on 2026-10-21

- The ZATCA *E-Invoicing → Systems Developers → Technical Requirements & Specifications* page was reachable (page last updated 10 Aug 2026). The fetched content listed only *E-Invoice specifications* and *Security requirements* without versions, so document versions could not be confirmed automatically.
- Most recent official documents located by search: **Electronic Invoice XML Implementation Standard v1.2 (2023-05-19)** and **Electronic Invoice Security Features Implementation Standards v1.2 (2023-05-19)** on zatca.gov.sa. No newer official version was found, but this is **not proof that none exists** — must be checked manually on the portal, including the Data Dictionary, Developer Portal user manual / API docs, and the current Compliance & Enablement Toolbox (SDK) release.
- Third-party guides (not authoritative) describe: Compliance CSID requested with CSR + portal OTP; production CSID issued after compliance checks; Basic auth built from CSID token + secret; clearance for B2B before delivery, reporting for B2C within 24h. These are treated as **hypotheses** below.

## Register

| ID | Item | Current working assumption (to verify) | Status |
|----|------|----------------------------------------|--------|
| Z-DOC-01 | Current XML Implementation Standard version | v1.2 (2023-05-19); official PDF archived in `docs/zatca-sources/` (SHA-256 `5aa15ff9…2685e`). No newer version found on 2026-10-21 | VERIFIED (content); re-check for newer versions |
| Z-DOC-02 | Current Security Features Implementation Standards version | v1.2 (2023-05-19) | UNVERIFIED-LATEST |
| Z-DOC-03 | Current Data Dictionary version | unknown | OPEN |
| Z-DOC-04 | Current SDK version, licence, redistribution terms | unknown | OPEN |
| Z-API-00 | Base URLs per environment (developer-portal / simulation / core) | stored in `zatca_api_profiles` only | OPEN |
| Z-API-01 | Compliance CSID endpoint, request body (CSR base64), OTP header | from developer portal API docs | OPEN |
| Z-API-02 | Compliance invoice check endpoint & payload | invoiceHash, uuid, invoice (base64) | OPEN |
| Z-API-03 | Production CSID onboarding endpoint & payload | uses compliance request id | OPEN |
| Z-API-04 | Production CSID renewal endpoint/method | unknown | OPEN |
| Z-API-05 | Reporting endpoint, headers, response schema | unknown | OPEN |
| Z-API-06 | Clearance endpoint, headers, response schema, cleared-XML return | unknown | OPEN |
| Z-API-07 | Clearance on/off switch behaviour | unknown | OPEN |
| Z-API-08 | Accepted-with-warnings semantics & HTTP codes | unknown | OPEN |
| Z-API-09 | Duplicate UUID / resubmission behaviour | unknown | OPEN |
| Z-API-10 | API version header, language header, auth scheme | Basic(token:secret) per third-party sources | OPEN |
| Z-API-11 | Rate limits / maintenance windows | unknown | OPEN |
| Z-CSR-01 | CSR key algorithm & curve | ECDSA secp256k1 (per SFIS v1.2 understanding) | OPEN |
| Z-CSR-02 | CSR subject fields & certificate template extension | unknown exact list | OPEN |
| Z-CSR-03 | EGS serial number format & invoice-type capability flags | unknown exact format | OPEN |
| Z-ONB-01 | Required compliance-check document set | depends on capability flags | OPEN |
| Z-ONB-02 | How to perform a non-polluting production connection test | unknown | OPEN |
| Z-SEC-01 | Signature algorithm, digest, canonicalization | ECDSA-SHA256, XAdES-style, C14N per SFIS | OPEN |
| Z-SEC-02 | Elements excluded before hashing | Remove `ext:UBLExtensions`, the `cac:AdditionalDocumentReference` with ID `QR` and `cac:Signature`; canonicalize with C14N11; SHA-256; base64 (XML Std v1.2 BR-KSA-26). Cross-check with the Security Features standard pending | VERIFIED (XML Std); SFIS cross-check OPEN |
| Z-SEC-03 | ICV & PIH chain rules (scope, first-document PIH value) | ICV mandatory, digits only (BR-KSA-33/34); first PIH = base64 of the SHA-256 hex of "0" (BR-KSA-26, unit-tested). Chain scope per EGS unit still to confirm in SFIS | PARTIAL |
| Z-SEC-04 | Expected handling of chain breaks / recovery | unknown | OPEN |
| Z-QR-01 | QR TLV tag list & which tags apply to standard vs simplified | tags 1–9 (phase 2) per SFIS understanding | OPEN |
| Z-QR-02 | Max QR size / encoding constraints | unknown | OPEN |
| Z-XML-01 | Root element for credit/debit notes & type codes | `Invoice` message for all documents; 388 invoice, 381 credit note, 383 debit note, 386 prepayment (XML Std v1.2 §11.2.1) | VERIFIED |
| Z-XML-02 | Invoice transaction subtype code structure | `NNPNESB`: 01/02 subtype, then third party, nominal, export, summary, self-billed (BR-KSA-06); simplified allows only third party, nominal, summary (BR-KSA-31) | VERIFIED |
| Z-XML-03 | VAT category codes & exemption reason codes | S/Z/E/O and VATEX-SA-* codes with English texts seeded from XML Std v1.2 §11.2.4 (`TaxCategorySeeder`). Arabic texts could not be extracted from the PDF | PARTIAL (Arabic texts OPEN) |
| Z-XML-04 | Rounding rules & tolerances | Half-up; totals at 2 decimals; category VAT rounded at document level, not summed from line VAT (§10); line gross and line allowance rounded separately (§9.3). Implemented with `vat_strategy=per_category` | VERIFIED |
| Z-XML-05 | Credit/debit note reason & billing reference requirements | Reason (KSA-10) in `cac:PaymentMeans/cbc:InstructionNote` (BR-KSA-17); billing reference ID mandatory (BR-KSA-56) | VERIFIED |
| Z-XML-06 | Buyer data requirements for standard vs simplified; VAT number format | VAT number 15 digits, first and last digit 3 (BR-KSA-40/44); standard: buyer name (BR-KSA-42), buyer VAT number or other ID with scheme (BR-KSA-14/81), address rules (BR-KSA-10/63). Enforcement belongs to Phase 6 | VERIFIED (rules); enforcement OPEN |
| Z-XML-07 | Details not fixed by the XML standard text | ICV/PIH reference IDs `ICV`/`PIH`, PIH `mimeCode="text/plain"`, additional address number in `cbc:PlotIdentification`, empty `cac:AccountingCustomerParty` for simplified documents without a buyer, order of the two `cac:TaxTotal` elements. Needs the Data Dictionary and SDK sample XMLs | OPEN |
| Z-BIZ-01 | Reporting deadline | 24h per third-party sources | OPEN |
| Z-BIZ-02 | Integration wave applicability (thresholds) | do not encode; merchant self-declares | OPEN |
| Z-BIZ-03 | Credit note kind must follow original invoice kind | unknown | OPEN |
| Z-LEG-01 | Record retention period | legal review | OPEN |
| Z-LEG-02 | Permitted marketing claims (no "certified/approved") | legal review | OPEN |

## Verification procedure

1. Download the official document/SDK, store under `docs/zatca-sources/` with filename, version, publication date and SHA-256.
2. Update the row: status `VERIFIED`, citation (doc + section), verifier, date.
3. If the verified fact differs from the working assumption, open a change against the relevant `compliance_version` draft.
4. Re-run the golden corpus and sandbox suite.

## References consulted

- ZATCA — Technical Requirements & Specifications: https://zatca.gov.sa/en/E-Invoicing/SystemsDevelopers/Pages/TechnicalRequirementsSpec.aspx
- ZATCA — XML Implementation Standard v1.2 (2023-05-19): https://zatca.gov.sa/ar/E-Invoicing/SystemsDevelopers/Documents/20230519_ZATCA_Electronic_Invoice_XML_Implementation_Standard_%20vF.pdf
- ZATCA — Security Features Implementation Standards v1.2 (2023-05-19): https://zatca.gov.sa/ar/E-Invoicing/SystemsDevelopers/Documents/20230519_ZATCA_Electronic_Invoice_Security_Features_Implementation_Standards_vF.pdf
- (non-authoritative) ZATCA developer community thread on production CSID: https://zatca1.discourse.group/t/how-to-obtain-production-csid-and-is-it-necessary-after-creating-compliance-csid/4756
- (non-authoritative) Qoyod Fatoora integration guide: https://www.qoyod.com/en/blog/business-knowledge/zatca-fatoora-integration/
