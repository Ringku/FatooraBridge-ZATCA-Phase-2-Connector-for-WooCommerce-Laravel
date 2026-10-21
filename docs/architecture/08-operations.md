# 08 — Operations: Queues, Deployment, Backup, Monitoring

## 1. Queue architecture

```mermaid
flowchart LR
    subgraph Redis queues
        Q1["zatca-prepare<br/>(per-EGS serialized)"]
        Q2["zatca-submit"]
        Q3["sdk-validate"]
        Q4["webhooks"]
        Q5["pdf"]
        Q6["notifications / mail"]
        Q7["maintenance<br/>(cert monitor, health scan, usage rollup)"]
    end
    Q1 --> W1["Horizon supervisor: compliance (balanced)"]
    Q2 --> W1
    Q3 --> W2["supervisor: sdk"]
    Q4 --> W3["supervisor: webhooks (high concurrency, short timeout)"]
    Q5 --> W4["supervisor: rendering"]
    Q6 & Q7 --> W5["supervisor: default"]
```

Every job defines `$tries`, `backoff()` (exponential with jitter), `$timeout`, `retryUntil()`, and a `failed()` handler that moves the domain object into its terminal state and raises an admin-visible alert. No infinite retries anywhere. Jobs are idempotent (re-running a job re-reads state and exits if already done). Failed-job dashboard (Horizon) is restricted to platform admins.

Scheduler: certificate expiry (daily), health scanner (hourly per org, on demand), stuck-document sweeper (every 5 min: `SIGNED`/`RETRYING` older than threshold), webhook retry sweeper, usage rollup, idempotency-key cleanup, retention jobs.

## 2. Deployment architecture

```mermaid
flowchart TB
    U["Users / integrations"] --> CDN["CDN (static SPA, site)"]
    U --> LB["Load balancer + WAF + TLS"]
    LB --> N1["api pod/container ×N<br/>Nginx + PHP-FPM"]
    N1 --> PG[("Managed PostgreSQL<br/>primary + standby, PITR")]
    N1 --> RD[("Managed Redis (HA)")]
    WK["worker containers ×N (Horizon)"] --> PG & RD
    WK --> SDKV["zatca-sdk-validator ×N (private network)"]
    WK --> GOT["gotenberg (PDF) ×N (private)"]
    WK --> S3[("Object storage<br/>SSE-KMS, versioning")]
    WK --> ZATCA["ZATCA APIs (egress allow-list)"]
    SCH["scheduler (single instance, leader lock)"] --> RD
```

- One Docker image for api / worker / scheduler (different entrypoints) → identical code everywhere.
- Stateless app containers → horizontal scaling; sessions in Redis; files in object storage.
- Egress allow-list: ZATCA hosts, billing provider, mail, error tracker; webhook sender goes through an egress proxy with SSRF rules.
- Zero-downtime deploys: build → migrate (expand/contract migrations only) → rolling restart → `horizon:terminate`.
- Targets: start on Docker Compose-on-VM or a managed container platform; Kubernetes only when the team/scale justifies it.
- Region / data residency: **Decision D9** (legal input needed).

### CI/CD (GitHub Actions)
`lint (Pint, ESLint, PHPCS-WP)` → `static (PHPStan, deptrac, tsc)` → `tests (Pest unit/feature with Postgres+Redis services, Vitest, SDK, Woo)` → `contract (OpenAPI diff, golden-corpus XML)` → `security (composer/npm audit, gitleaks, Trivy, Semgrep)` → `build image` → `deploy staging` → `sandbox smoke tests` → manual approval → `deploy production`.

## 3. Backup & disaster recovery

| Asset | Mechanism | Target |
|-------|-----------|--------|
| PostgreSQL | Continuous WAL archiving / managed PITR + daily snapshot, copied cross-region | **RPO ≤ 5 min**, RTO ≤ 4 h (assumption — confirm) |
| Object storage | Versioning + object lock (compliance mode for compliance artifacts) + cross-region replication | RPO ≤ 15 min |
| Redis | Treated as rebuildable; queues re-derivable from DB states via sweeper | RPO n/a |
| Secrets / master key | KMS-managed or offline escrow split between 2 custodians; documented recovery | Must exist before first production CSID |
| Config / IaC | Git | — |

Restore drills quarterly: restore to an isolated environment, run integrity checks (document count, hash-chain verification per EGS, artifact checksum sampling). Runbook in `docs/runbooks/restore.md` (Phase 20).

Chain integrity note: if a DB restore rolls back an EGS unit's `last_icv/last_invoice_hash` behind what ZATCA has already seen, issuing new documents would break the chain. Post-restore procedure: freeze all EGS units → reconcile against stored artifacts/ZATCA responses → unfreeze. (Exact recovery expectation from ZATCA — **VERIFY Z-SEC-04**.)

## 4. Monitoring architecture

```mermaid
flowchart LR
    APP["api / workers"] -- JSON logs --> LOGS["Log platform<br/>(Loki / CloudWatch / ELK)"]
    APP -- OTel traces/metrics --> OTEL["OTel collector"] --> MET["Prometheus/Grafana or vendor APM"]
    APP -- exceptions --> SEN["Sentry / GlitchTip"]
    HZ["Horizon metrics"] --> MET
    HC["/health (liveness) · /ready (DB, Redis, S3, SDK sidecar)"] --> UP["Uptime monitor"]
    MET --> AL["Alerting → on-call (email/Slack/PagerDuty)"]
```

Every log line carries `request_id`, `organization_id`, `job_id`, `document_id`, `submission_id`, `egs_unit_id` where applicable (Monolog processor fed from context). Key SLIs / alerts:

| Metric | Alert |
|--------|-------|
| ZATCA API error rate / latency per env | > threshold over 5 min |
| Queue wait time per queue | `zatca-submit` p95 > 2 min |
| Documents in `RETRYING`/`FAILED` | rising trend, any `PARTIALLY_PROCESSED` |
| Certificate expirations | ≤ 7 days |
| Webhook failure rate per endpoint | auto-disable after sustained failure + notify |
| API 5xx rate, p95 latency | SLO burn |

## 5. Support timeline

`GET /admin/timeline?document_id|request_id|submission_id|uuid` assembles: API request → document created → validation results (each layer) → signing → QR → submission attempts → ZATCA responses → webhooks → status changes, from `audit_logs`, `validation_results`, `submission_attempts`, `webhook_deliveries` (all indexed by the IDs above). Same view, tenant-scoped, is shown to merchants with raw technical fields hidden.
