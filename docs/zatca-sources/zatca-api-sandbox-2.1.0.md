# ZATCA Integration Sandbox API — contract notes (Sandbox Release 2.1.0)

Read on 2026-10-21 from the official OpenAPI 3 files served by the Developer Portal
(`GET https://gw-fatoora.zatca.gov.sa/e-invoicing/developer-portal/users/api/v1/swagger/render?fileId=…`
with `fileId` = `COMPLIANCE_CSID`, `COMPLIANCE_INVOICE`, `ONBOARDING`, `RENEWAL`, `REPORTING`,
`CLEARANCE`), linked from https://sandbox.zatca.gov.sa/IntegrationSandbox (page shows release 2.1.1).
This file is our own transcription of the contract, not a copy of the specification.

Server in all six files: `https://gw-fatoora.zatca.gov.sa/e-invoicing/developer-portal`.
The portal configuration also references `https://gw-fatoora.zatca.gov.sa/e-invoicing/core/...`.
A simulation base URL is not given in these files.

## Common

| Item | Value |
|------|-------|
| `Accept-Version` | required, `V2`; anything else → 406 "This Version is not supported or not provided in the header." |
| `Accept-Language` | optional, `en` or `ar` |
| Auth | HTTP Basic. Username = `binarySecurityToken` exactly as returned, password = `secret`. Compliance CSID for compliance checks and production-CSID onboarding; production CSID for reporting, clearance and renewal |
| Certificate encoding | `binarySecurityToken` = base64 of the base64-DER certificate text (`TUlJ…` decodes to `MIIC…`) |
| Error body (4xx CSID APIs) | `{"errors":[{"code","message"[,"category"]}]}` |
| Error body (500) | `{"category","code","message"}` |

## Onboarding

| Call | Request | Success | Errors |
|------|---------|---------|--------|
| `POST /compliance` (Compliance CSID) | headers `OTP` (required), `Accept-Version`; body `{"csr": base64(PEM CSR)}` | 200 `{"requestID", "dispositionMessage":"ISSUED", "binarySecurityToken", "secret"}` | 400 `Missing-OTP`, `Invalid-OTP`, `Missing-CSR`, `Invalid-CSR`; 406; 500 |
| `POST /compliance/invoices` (compliance check) | Basic (compliance CSID); body `{"invoiceHash","uuid","invoice": base64(XML)}` | 200 `{validationResults, reportingStatus | clearanceStatus, ...}` | 400, 401, 406, 500 |
| `POST /production/csids` (onboarding) | Basic (compliance CSID); body `{"compliance_request_id"}` | 200 `{"requestID","dispositionMessage":"ISSUED","binarySecurityToken","secret"}` | 400 `Missing-ComplianceSteps`, `Missing-compliance_request_id`, `Invalid-ComplianceRequestId`; 401; 406; 500 |
| `PATCH /production/csids` (renewal) | Basic (production CSID); headers `OTP`, `Accept-Version`; body `{"csr"}` | 200 new CSID | 428 `dispositionMessage: NOT_COMPLIANT` with a compliance certificate (compliance steps required); 400; 401; 406; 500 |

## Submission

Both: Basic (production CSID); headers `Clearance-Status` (required, `1` enabled / `0` disabled),
`Accept-Version`, `Accept-Language`; body `{"invoiceHash","uuid","invoice": base64(XML)}`.

`validationResults` = `{infoMessages[], warningMessages[], errorMessages[], status: PASS|WARNING|ERROR}`;
each message `{type, code, category, message, status}`.

| Call | 200 | 202 | Other |
|------|-----|-----|-------|
| `POST /invoices/reporting/single` | `reportingStatus: REPORTED` | reported with warnings | 400 `NOT_REPORTED` with errors (e.g. `invalid-invoice-hash`, `invoiceHash_QRCODE_INVALID`); 409 "Invoice was already Reported successfully earlier."; 401; 406; 500 |
| `POST /invoices/clearance/single` | `clearanceStatus: CLEARED`, `clearedInvoice` (base64 XML with ZATCA stamp and QR) | cleared with warnings | 208 "Invoice Hash Previously Submitted" (returns the cleared invoice); 303 `{"message":"Clearance is deactiviated. Please use the /invoices/reporting/single endpoint instead."}`; 400 `NOT_CLEARED`; 401; 500 |

Examples in the files show warning codes such as `BR-CO-17`, `BR-KSA-98` ("should be submitted
within 24 hours") and `BR-KSA-51`, i.e. the platform reports business-rule warnings without rejecting.
