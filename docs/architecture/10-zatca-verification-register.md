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
| Z-DOC-02 | Current Security Features Implementation Standards version | v1.2 (2023-05-19), official PDF archived in `docs/zatca-sources/` (SHA-256 `9049935e…04d4`) | VERIFIED (content); re-check for newer versions |
| Z-DOC-03 | Current Data Dictionary version | unknown | OPEN |
| Z-DOC-04 | Current SDK version, licence, redistribution terms | Public download `zatca-envoice-sdk-203.zip` (SHA-256 `1a7df6d9…c5ae3`): CLI/SDK 3.0.8, LGPL v3; download page terms: passing the SDK is not ZATCA approval. Bundled ZATCA rules file is dated **2021-08-19**, older than XML Std v1.2 (2023) — a newer SDK may exist behind the Fatoora developer portal login | PARTIAL (newer SDK OPEN) |
| Z-API-00 | Base URLs per environment (developer-portal / simulation / core) | Developer portal `https://gw-fatoora.zatca.gov.sa/e-invoicing/developer-portal` (official OpenAPI, Sandbox Release 2.1.0); `/e-invoicing/core` exists (portal config) but its API paths are not documented in these files; simulation not documented. Simulation and core profiles seeded inactive with no URL | PARTIAL (sandbox VERIFIED) |
| Z-API-01 | Compliance CSID endpoint, request body, OTP header | `POST /compliance`, headers `OTP`, `Accept-Version: V2`, body `{"csr": base64(PEM)}`; sandbox OTPs 123345 valid / 111111 invalid / 222222 expired | VERIFIED (sandbox API) |
| Z-API-02 | Compliance invoice check endpoint & payload | `POST /compliance/invoices`, Basic (compliance CSID), body `{invoiceHash, uuid, invoice: base64}` | VERIFIED (sandbox API) |
| Z-API-03 | Production CSID onboarding endpoint & payload | `POST /production/csids`, Basic (compliance CSID), body `{compliance_request_id}`; 400 `Missing-ComplianceSteps` until checks pass | VERIFIED (sandbox API) |
| Z-API-04 | Production CSID renewal endpoint/method | `PATCH /production/csids`, Basic (production CSID), headers `OTP`, body `{csr}`; 428 `NOT_COMPLIANT` when compliance steps are required | VERIFIED (sandbox API) |
| Z-API-05 | Reporting endpoint, headers, response schema | `POST /invoices/reporting/single`, Basic (production CSID), `Clearance-Status` required; 200 REPORTED, 202 with warnings, 400 NOT_REPORTED, 409 already reported | VERIFIED (sandbox API) |
| Z-API-06 | Clearance endpoint, headers, response schema, cleared-XML return | `POST /invoices/clearance/single`; 200/202 `clearedInvoice` (base64 XML with ZATCA stamp + QR), 208 hash previously submitted, 400 NOT_CLEARED | VERIFIED (sandbox API) |
| Z-API-07 | Clearance on/off switch behaviour | Clearance API returns 303 when clearance is deactivated; standard documents then go to the reporting API (`Clearance-Status: 0`) | VERIFIED (sandbox API) |
| Z-API-08 | Accepted-with-warnings semantics & HTTP codes | 202 with `warningMessages`, document accepted (guideline §4.3: "accepted document with warnings") | VERIFIED |
| Z-API-09 | Duplicate UUID / resubmission behaviour | Reporting: 409 "already Reported"; clearance: 208 with the cleared invoice. Both treated as success (`AlreadySubmitted`) | VERIFIED (sandbox API) |
| Z-API-10 | API version header, language header, auth scheme | `Accept-Version: V2` (406 otherwise), `Accept-Language: en|ar`, HTTP Basic with `binarySecurityToken` (base64 of the base64 certificate) and `secret` | VERIFIED (sandbox API) |
| Z-API-11 | Rate limits / maintenance windows | unknown | OPEN |
| Z-CSR-01 | CSR key algorithm & curve | ECDSA, 256-bit, SHA-256 (SFIS §2.2.1 req. 16). Curve: the SFIS illustrative profile says "P-256", but the ZATCA test-CA certificate bundled with SDK 3.0.8 is **secp256k1** (OID 1.3.132.0.10); we generate secp256k1 | PARTIAL (curve per SDK; confirm at onboarding) |
| Z-CSR-02 | CSR subject fields & certificate template extension | Fields and rules: Detailed Technical Guideline §3.3.3.1 and SFIS v1.2 Table 1 (CN; serial "1-…|2-…|3-…"; VAT 15 digits 3…3; OU = branch, or the member's 10-digit TIN when the 11th VAT digit is 1; O = taxpayer name; C alpha-2; invoice type TSXY; location; industry; all mandatory). Encoding (subject C/OU/O/CN; template-name extension 1.3.6.1.4.1.311.20.2; SAN dirName SN/UID/title/registeredAddress/businessCategory) reproduces SDK 3.0.8 byte-for-byte (`CsrGeneratorTest`), and that CSR was accepted by the sandbox on 2026-10-21. The SFIS table names different OIDs for some fields (organizationIdentifier 2.5.4.97, businessCategory for invoice type); we follow the SDK. Template names: sandbox `TSTZATCA-Code-Signing` verified; production `ZATCA-Code-Signing` (SDK 3.0.8 only, not verified live); simulation unknown (onboarding refused) | PARTIAL (sandbox VERIFIED; simulation/production template OPEN) |
| Z-CSR-03 | EGS serial number format & invoice-type capability flags | Serial "1-<solution provider>|2-<model or version>|3-<serial>" (we use `1-FatooraBridge|2-<version>|3-<EGS id>`); invoice type 4 digits TSXY, X and Y 0 for now: 1000 / 0100 / 1100 (guideline §3.3.3.1) | VERIFIED |
| Z-ONB-01 | Required compliance-check document set | Per declared kind: tax invoice, debit note, credit note (1000 → 3 standard, 0100 → 3 simplified, 1100 → 6); all must pass (guideline §3.3.4.2). Implemented in `ComplianceSamples` | VERIFIED |
| Z-ONB-02 | How to perform a non-polluting production connection test | unknown | OPEN |
| Z-SEC-01 | Signature algorithm, digest, canonicalization | XAdES B-B enveloped, ECDSA-SHA256, C14N11, SHA-256 (SFIS §2.2.1, §2.3.3). ZATCA-specific encodings confirmed byte-for-byte against SDK 3.0.8 output: SignatureValue = ECDSA over the raw invoice digest; certificate digest = base64(hex(sha256(certificate base64 text))); SignedProperties digest = base64(hex(sha256(exclusive C14N with self-closing ds:DigestMethod))); Reference Type `xmldsig#SignatureProperties` (SFIS text names the ETSI URI). Our verifier accepts the SDK's own signature (`SdkSignatureInteropTest`) | VERIFIED (SFIS + SDK) |
| Z-SEC-02 | Elements excluded before hashing | Remove `ext:UBLExtensions`, the `cac:AdditionalDocumentReference` with ID `QR` and `cac:Signature`; canonicalize; SHA-256; base64 (XML Std BR-KSA-26, SFIS §2.3.3/§3). Our hash equals SDK `-generateHash` for unsigned and signed documents, Arabic included | VERIFIED |
| Z-SEC-03 | ICV & PIH chain rules (scope, first-document PIH value) | One sequence per EGS unit covering standard and simplified documents; the PIH chain continues through rejected documents; documents may be submitted out of generation order (Detailed Technical Guideline §4.3). ICV digits only (BR-KSA-33/34); first PIH = base64 SHA-256 hex of "0" (BR-KSA-26) | VERIFIED |
| Z-SEC-04 | Expected handling of chain breaks / recovery | unknown | OPEN |
| Z-QR-01 | QR TLV tag list & encodings | SFIS §4.1 table: 1 seller name, 2 VAT number, 3 timestamp, 4 total with VAT, 5 VAT total, 6 hash (base64 text), 7 signature (base64 text), 8 public key (DER SPKI), 9 certificate signature (DER, simplified only). Accepted without warnings by the ZATCA sandbox compliance checks 2026-10-21 (`docs/zatca-sources/sandbox-runs/2026-10-21-compliance-checks.json`). SDK 3.0.8 layout (7 = public key, 8/9 = signature r/s) is outdated | VERIFIED (sandbox) |
| Z-QR-02 | Max QR size / encoding constraints | TLV with one-byte tag and length (§4.1); base64 up to 700 characters (§4.1). SDK 3.0.8 enforces 500 (Z-SDK-08) | VERIFIED (spec) |
| Z-QR-03 | Timestamp (tag 3) | `{IssueDate}T{IssueTime}` exactly as in the XML. Appending `Z` (as SDK 3.0.8 does) gives sandbox warning `invoiceTimeStamp_QRCODE_INVALID` ("use the latest version of SDK"); without it the ZATCA sandbox compliance checks 2026-10-21 (`docs/zatca-sources/sandbox-runs/2026-10-21-compliance-checks.json`) pass without warnings | VERIFIED (sandbox) |
| Z-XML-01 | Root element for credit/debit notes & type codes | `Invoice` message for all documents; 388 invoice, 381 credit note, 383 debit note, 386 prepayment (XML Std v1.2 §11.2.1) | VERIFIED |
| Z-XML-02 | Invoice transaction subtype code structure | `NNPNESB`: 01/02 subtype, then third party, nominal, export, summary, self-billed (BR-KSA-06); simplified allows only third party, nominal, summary (BR-KSA-31) | VERIFIED |
| Z-XML-03 | VAT category codes & exemption reason codes | S/Z/E/O and VATEX-SA-* codes with English texts seeded from XML Std v1.2 §11.2.4 (`TaxCategorySeeder`). Arabic texts could not be extracted from the PDF | PARTIAL (Arabic texts OPEN) |
| Z-XML-04 | Rounding rules & tolerances | Half-up; totals at 2 decimals; category VAT rounded at document level, not summed from line VAT (§10); line gross and line allowance rounded separately (§9.3). Implemented with `vat_strategy=per_category` | VERIFIED |
| Z-XML-05 | Credit/debit note reason & billing reference requirements | Reason (KSA-10) in `cac:PaymentMeans/cbc:InstructionNote` (BR-KSA-17); billing reference ID mandatory (BR-KSA-56) | VERIFIED |
| Z-XML-06 | Buyer data requirements for standard vs simplified; VAT number format | VAT number 15 digits, first and last digit 3 (BR-KSA-40/44); standard: buyer name (BR-KSA-42), buyer VAT number or other ID with scheme (BR-KSA-14/81), address rules (BR-KSA-10/63). Enforcement belongs to Phase 6 | VERIFIED (rules); enforcement OPEN |
| Z-XML-07 | Details not fixed by the XML standard text | ICV/PIH reference IDs `ICV`/`PIH`, PIH `mimeCode="text/plain"`, additional address number in `cbc:PlotIdentification`, empty `cac:AccountingCustomerParty` for simplified documents without a buyer, order of the two `cac:TaxTotal` elements. All pass the UBL 2.1 XSD and SDK 3.0.8 (XSD, EN and KSA rules) on the golden corpus; SDK `pih.txt` equals our first-PIH constant | VERIFIED (SDK 3.0.8); Data Dictionary cross-check OPEN |
| Z-SDK-01 | SDK 3.0.8 crashes on several document-level allowances/charges | SDK-only: the sandbox CLEARED a standard invoice with an allowance and a charge without warnings (ZATCA sandbox compliance checks 2026-10-21 (`docs/zatca-sources/sandbox-runs/2026-10-21-compliance-checks.json`)). Warning `SDK_MULTIPLE_ALLOWANCE_CHARGES` disabled by default | RESOLVED (sandbox) |
| Z-SDK-02 | SDK 3.0.8 BR-KSA-50 on simplified documents | SDK-only: the sandbox REPORTED a simplified credit note with line VAT 6.825 rounded to 6.83 without warnings. Warning `SDK_LINE_VAT_NOT_EXACT` disabled by default | RESOLVED (sandbox) |
| Z-SDK-03 | SDK 3.0.8 BR-S-10 | SDK-only: the sandbox CLEARED a standard invoice combining S, Z and E without warnings. Warning `SDK_STANDARD_WITH_EXEMPTIONS` disabled by default | RESOLVED (sandbox) |
| Z-SDK-04 | SDK 3.0.8 BR-KSA-10 buyer address | Also requires `cbc:CountrySubentity` and `cbc:CitySubdivisionName`, beyond the standard text. Implemented as errors (region added to addresses) | IMPLEMENTED; confirm with newer SDK |
| Z-SDK-05 | SDK 3.0.8 BR-KSA-16 payment means codes | Accepts only 1, 10, 30, 42, 48 | IMPLEMENTED (`DocumentRules`) |
| Z-SDK-06 | SDK reads files in the JVM default charset | On Windows (Cp1252) the SDK misreads Arabic and reports a different invoice hash. `CliSdkValidator` passes `-Dfile.encoding=UTF-8`; with it the SDK hash equals ours | RESOLVED (our adapter) |
| Z-SDK-08 | SDK 3.0.8 QR length rule BR-CL-KSA-14 (500) | SDK-only: the sandbox accepted ~530-character simplified QR codes; the standard limit of 700 applies. Warning removed | RESOLVED (sandbox) |
| Z-SDK-07 | SDK signature check on Java 17 | `[SIGNATURE] wrong signature Value` even for the SDK's own signed output, which verifies with OpenSSL; Java 16+ removed secp256k1 from SunEC. The SDK's signature check needs Java 11 | OPEN (install Java 11 for the SDK) |
| Z-BIZ-01 | Reporting deadline | Simplified documents within 24 hours (Detailed Technical Guideline §4.3.1; sandbox warning BR-KSA-98) | VERIFIED |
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
