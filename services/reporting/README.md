# SMS2 Reporting & Analytics Microservice (`services/reporting`)

Standalone, **strictly read-only** PHP 8.4 microservice implementing **Phase 10 (Reporting & Analytics Bounded Context)** under ADR-001.

## Security & Data Isolation Guarantees

- **Strictly `SELECT`-Only:** Zero `POST`/`PUT`/`PATCH`/`DELETE` routes and zero DML/DDL SQL statements; engineered to run under least-privilege `svc_reporting` MariaDB `SELECT`-only grants.
- **Role-Scoped Dashboards & Reports:**
  - `reporting:manager:read` — Accounting Manager full financial oversight, collections, receivables, and CSV export.
  - `reporting:officer:read` — Accounting Officer operational billing queue (strictly zero financial oversight leakage).
  - `reporting:admin:read` — Accounting Admin Fee Setup & Term Readiness + online gateway configuration.
  - `reporting:school-sales:read` — Strictly separated `SCHOOL_SALES_ONLY` report (`excludes_academic_tuition_and_fees: true`).
  - `reporting:reconciliation:read` — Bank Reconciliation statement and row status summaries.
- **Exact Money & Safe Exports:** Financial oversight aggregates use integer centavos (`PaymentMoney`); CSV exports neutralize spreadsheet formula injection (`=`, `+`, `-`, `@`, tab).

## Internal Endpoints (`/internal/v1/reporting/*`)

All endpoints are `GET`-only, require `S0-7` HMAC-SHA256 service authentication, and echo `X-Correlation-Id`.

| Method | Path | Scope | Purpose |
| --- | --- | --- | --- |
| `GET` | `/internal/v1/reporting/dashboards/manager` | `reporting:manager:read` | Accounting Manager financial oversight & approval queue |
| `GET` | `/internal/v1/reporting/dashboards/officer` | `reporting:officer:read` | Accounting Officer operational billing & concern queue |
| `GET` | `/internal/v1/reporting/dashboards/admin` | `reporting:admin:read` | Accounting Admin term readiness & gateway status |
| `GET` | `/internal/v1/reporting/collections` | `reporting:manager:read` | Paginated `Asia/Manila` verified collections & receivables |
| `GET` | `/internal/v1/reporting/export/collections` | `reporting:manager:read` | Formula-injection-safe CSV export of verified collections |
| `GET` | `/internal/v1/reporting/school-sales` | `reporting:school-sales:read` | Separated `SCHOOL_SALES_ONLY` cash & reconciliation report |
| `GET` | `/internal/v1/reporting/bank-reconciliation` | `reporting:reconciliation:read` | Bank statement & transaction status summary |
| `GET` | `/health.php` / `/health.php?mode=ready` | Public | Liveness and read-only MariaDB readiness probes |
