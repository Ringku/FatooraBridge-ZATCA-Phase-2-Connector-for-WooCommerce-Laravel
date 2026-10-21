# Local Development Setup

Two supported options. Docker is preferred once available; the native setup is what the
current Windows development machine uses.

## Option A — Docker

```bash
docker compose -f infra/docker/compose.dev.yml up -d
```

Then create the runtime role (Option B, step 3 SQL) inside the container's database.

## Option B — Native (Windows, no admin rights)

Installed under `C:\Users\User\devtools` (not on PATH; call by absolute path):

| Tool | Path | Source |
|------|------|--------|
| PHP 8.4.26 NTS x64 | `devtools\php84\php.exe` | downloads.php.net (SHA-256 verified) |
| PostgreSQL 17.10 | `devtools\pgsql\bin\` | EnterpriseDB Windows binaries |
| Cluster data | `devtools\pgdata` | `initdb`, listens on localhost:5432 only |

1. **PHP extensions** enabled in `php84\php.ini`: curl, fileinfo, gd, intl, mbstring, openssl, pdo_pgsql, pgsql, pdo_sqlite, sqlite3, sodium, zip.
2. **Start / stop PostgreSQL**
   ```bash
   /c/Users/User/devtools/pgsql/bin/pg_ctl.exe -D /c/Users/User/devtools/pgdata -l /c/Users/User/devtools/pgdata/server.log start
   ```
   ```bash
   /c/Users/User/devtools/pgsql/bin/pg_ctl.exe -D /c/Users/User/devtools/pgdata stop
   ```
3. **Roles and databases** (run once as `postgres`; local-dev passwords only):
   ```sql
   CREATE ROLE fatoorabridge LOGIN PASSWORD 'fatoorabridge' NOSUPERUSER NOBYPASSRLS CREATEROLE;
   CREATE ROLE fatoorabridge_app LOGIN PASSWORD 'fatoorabridge_app' NOSUPERUSER NOBYPASSRLS;
   GRANT fatoorabridge_app TO fatoorabridge;  -- lets tests SET ROLE to exercise RLS
   CREATE DATABASE fatoorabridge OWNER fatoorabridge;
   CREATE DATABASE fatoorabridge_test OWNER fatoorabridge;
   -- in each database:
   REVOKE ALL ON SCHEMA public FROM PUBLIC;
   ALTER SCHEMA public OWNER TO fatoorabridge;
   GRANT USAGE ON SCHEMA public TO fatoorabridge_app;
   ```

## Database roles

| Role | Used by | Rights |
|------|---------|--------|
| `fatoorabridge` (owner) | migrations, cross-tenant system jobs (`pgsql_owner` connection) | owns tables, not subject to RLS |
| `fatoorabridge_app` (runtime) | request handling (`pgsql` connection, default) | DML only, subject to RLS; append-only tables are INSERT/SELECT |

Migrations must run on the owner connection:

```bash
/c/Users/User/devtools/php84/php.exe artisan migrate --database=pgsql_owner
```

## Tests

```bash
/c/Users/User/devtools/php84/php.exe artisan test
```

Tests use the `fatoorabridge_test` database on the owner connection. With
`DB_ASSUME_RUNTIME_ROLE=true` (set in `phpunit.xml`, never in production) the app switches to the
runtime role whenever a tenant is set, so HTTP tests run under row-level security. Database-level
tests switch explicitly with `Tests\Concerns\InteractsWithTenantDatabase::actAsRuntimeRole`.

## ZATCA SDK and UBL XSD (validation layers)

1. Download the SDK from the official ZATCA page (accept its terms), see `docs/zatca-sources/README.md` for the checksum.
2. Extract it into its own folder, e.g. `C:\Users\User\devtools\zatca-sdk\`.
3. **Do not run the SDK's `install.bat`**: it rewrites user environment variables (including `SETX PATH ""`). FatooraBridge writes a per-run `config.json` and passes `SDK_CONFIG` only to the Java process.
4. Point `apps/api/.env` at it (Java 11+ on PATH, or `FATOORA_SDK_JAVA`):
   ```
   FATOORA_UBL_XSD=C:/Users/User/devtools/zatca-sdk/zatca-envoice-sdk-203/Data/Schemas/xsds/UBL2.1/xsd/maindoc/UBL-Invoice-2.1.xsd
   FATOORA_SDK_HOME=C:/Users/User/devtools/zatca-sdk/zatca-envoice-sdk-203
   ```
Without these, the schema and SDK layers report `unavailable` and `OfficialToolingTest` is skipped.

## Seed roles and permissions

```bash
/c/Users/User/devtools/php84/php.exe artisan db:seed --database=pgsql_owner
```

Roles and permissions are defined in `config/access.php`; re-run `AccessControlSeeder` after changing it.

## ZATCA sandbox check (developer portal)

PHP on Windows ships without a CA bundle, so HTTPS calls fail with cURL error 60. Point `php.ini`
at a trusted bundle (never disable TLS verification), e.g. Git for Windows' copy:

```
curl.cainfo = "C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt"
openssl.cafile = "C:/Program Files/Git/mingw64/etc/ssl/certs/ca-bundle.crt"
```

Generate a sandbox CSR and key with the SDK (`-csr -nonprod -pem`, organisation name = 10-digit TIN),
keep both outside the repository, then run the generated documents through the ZATCA compliance checks:

```bash
/c/Users/User/devtools/php84/php.exe artisan fatoora:sandbox-check --csr=/path/csr.pem --key=/path/key.pem
```

It uses only the `zatca-developer-portal` profile and the sandbox OTP, and writes a JSON report
(no secrets) to `storage/app/private/sandbox-runs`.
