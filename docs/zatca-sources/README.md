# Official ZATCA sources

Copies of official documents the implementation was verified against (see
[verification register](../architecture/10-zatca-verification-register.md)).

| File | Document | Version / date | Source URL | SHA-256 | Retrieved |
|------|----------|----------------|------------|---------|-----------|
| `20230519_ZATCA_Electronic_Invoice_Security_Features_Implementation_Standards_vF.pdf` | Electronic Invoice Security Features Implementation Standards | v1.2, 2023-05-19 | https://zatca.gov.sa/ar/E-Invoicing/SystemsDevelopers/Documents/20230519_ZATCA_Electronic_Invoice_Security_Features_Implementation_Standards_vF.pdf | `9049935ee34f9d491c592151506984944d036b5f946f77b443321bf580e704d4` | 2026-10-21 |
| `E-invoicing-Detailed-Technical-Guideline.pdf` | E-invoicing Detailed Technical Guideline | 2022-11 (onboarding, reporting, clearance processes) | https://zatca.gov.sa/en/E-Invoicing/Introduction/Guidelines/Documents/E-invoicing-Detailed-Technical-Guideline.pdf | `313393cc506191449fab44e2db1a930801676d172f214533e1995ca91e2487ab` | 2026-10-21 |
| [`zatca-api-sandbox-2.1.0.md`](zatca-api-sandbox-2.1.0.md) | Our transcription of the Integration Sandbox OpenAPI files | Sandbox Release 2.1.0 | Developer Portal swagger service | — | 2026-10-21 |
| `20230519_ZATCA_Electronic_Invoice_XML_Implementation_Standard_vF.pdf` | Electronic Invoice XML Implementation Standard | v1.2, 2023-05-19 | https://zatca.gov.sa/ar/E-Invoicing/SystemsDevelopers/Documents/20230519_ZATCA_Electronic_Invoice_XML_Implementation_Standard_%20vF.pdf | `5aa15ff95efb98d3696083c309470d116d7e93ea7e134cca63f9680bc112685e` | 2026-10-21 |

Not stored here (40 MB, LGPL v3; download per developer):

| File | Document | Version | Source | SHA-256 | Retrieved |
|------|----------|---------|--------|---------|-----------|
| `zatca-envoice-sdk-203.zip` | Compliance & Enablement Toolbox (CLI) | 3.0.8, ZATCA rules file dated 2021-08-19 | Download link on https://zatca.gov.sa/en/E-Invoicing/SystemsDevelopers/ComplianceEnablementToolbox/Pages/DownloadSDK.aspx (terms accepted on 2026-10-21) | `1a7df6d91fd34968ad59a97087f637f56504fdf92c42050916b838be20fc5ae3` | 2026-10-21 |

Test fixture `apps/api/tests/Fixtures/zatca-sdk/simplified-signed-by-sdk-3.0.8.xml` is our
golden simplified invoice signed by `fatoora -sign` with the SDK's bundled sample certificate
(public certificate only; no private key is stored in this repository).

Still to obtain: KSA e-invoicing Data Dictionary (spreadsheet), a newer SDK (developer portal
login), and the Developer Portal API documentation.
