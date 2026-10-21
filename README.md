# FatooraBridge

ZATCA e-invoicing integration infrastructure: one central compliance engine, with access through WooCommerce, a Laravel/PHP SDK and a REST API.

FatooraBridge is a technical integration solution. It is **not** "ZATCA certified", "ZATCA approved" or official ZATCA software.

## Repository layout

```
apps/api/                     Laravel modular monolith (core platform)
apps/web/                     React + TypeScript dashboard SPA
packages/php-sdk/             Framework-agnostic PHP client
packages/laravel-sdk/         Laravel wrapper over php-sdk
packages/woocommerce-plugin/  WordPress / WooCommerce plugin
services/zatca-sdk-validator/ Official ZATCA toolbox wrapper (sidecar)
infra/docker/                 Local development services
openapi/                      API contract (source of truth)
docs/                         Architecture, runbooks, ZATCA sources
```

Directories are created as each phase begins (see the [roadmap](docs/architecture/09-roadmap.md)).

## Documentation

- [Local development setup](docs/development/local-setup.md)
- [Architecture package](docs/architecture/README.md)
- [ZATCA verification register](docs/architecture/10-zatca-verification-register.md)
- [Original product specification](prompt.txt)

## Local development services

Requires Docker (Docker Desktop on Windows/macOS).

```bash
docker compose -f infra/docker/compose.dev.yml up -d
```

| Service | Port | Purpose |
|---------|------|---------|
| PostgreSQL 17 | 5432 | Primary database |
| Redis 7 | 6379 | Queues, cache, locks, rate limits |
| MinIO | 9000 / 9001 (console) | S3-compatible object storage |
| Mailpit | 1025 / 8025 (UI) | Local mail capture |
| Gotenberg | 3001 | HTML → PDF rendering |
