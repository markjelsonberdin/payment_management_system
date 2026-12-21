# SMS2 Academic Finance Microservice (Phase 4 — Fee Setup + Billing Management)

Standalone PHP 8.4 microservice unifying Fee Setup readiness (`Academic`/`Non-Academic`, `Standard`/`One-Time`, `OPEN -> CLOSED -> ARCHIVED`) with Billing & Assessment operations (`OR-05` Bulk Billing Maker-Checker Manager Approval, `APPROVED_PENDING_POSTING` separation, 7-calendar-day approval expiry, Registrar `student_number` assessments, lifetime `one_time_fee_ledger`, and `OR-03` correction oversight).

## Authenticated Internal HTTP Contracts (`S0-7` HMAC-SHA256)
| Method | Endpoint | Required Scope | Purpose |
|---|---|---|---|
| `GET` | `/internal/v1/academic-finance/terms` | `fee-catalogue:read` | Academic terms & active/draft fee version readiness |
| `GET` | `/internal/v1/academic-finance/terms/{termId}/published-schedule` | `fee-catalogue:read` | FS-T11 single-snapshot published fee schedule (exact centavos) |
| `GET` | `/internal/v1/academic-finance/fee-groups` | `fee-catalogue:read` | Canonical `ACADEMIC` / `NON_ACADEMIC` fee groups |
| `GET` | `/internal/v1/academic-finance/billing/runs` | `billing:read` | Bulk Billing runs queue with expiry visibility |
| `GET` | `/internal/v1/academic-finance/billing/runs/{runId}` | `billing:read` | Run details, immutable revisions, and per-student outcome summary |
| `POST` | `/internal/v1/academic-finance/billing/runs/{runId}/decision` | `billing:approval:write` | Independent Accounting Manager `approve` (`APPROVED_PENDING_POSTING`) or `return` (`RETURNED_FOR_CORRECTION`) with outbox event |
| `GET` | `/internal/v1/academic-finance/students/{studentRef}/assessments` | `billing:balance:read` | Student term assessments, breakdown lines, exact centavo totals, and lifetime One-Time fee ledger |
| `GET` | `/internal/v1/academic-finance/corrections` | `billing:read` | OR-03 posted-billing correction request oversight queue |
