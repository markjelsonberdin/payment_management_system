# SMS2 Bank Reconciliation Microservice (`services/bank-reconciliation`)

Standalone PHP 8.4 microservice implementing **Phase 8 (Bank Reconciliation Bounded Context)** under ADR-001.

## Domain Boundaries & Guarantees

- **AUB CSV Source of Truth:** Atomic import with SHA-256 duplicate file rejection (`409 DUPLICATE_STATEMENT_FILE`), exact duplicate row skipping, near-duplicate flagging, and full transaction rollback on malformed CSVs (`422 INVALID_STATEMENT_CSV`).
- **Zero PHP Floating-Point Math:** All amount comparisons and discrepancy calculations use integer centavos via `PaymentMoney`.
- **V-01 Clean:** Zero direct SQL writes to `payments`. Confirming a match on a `Pending` payment submission never auto-posts, approves, or allocates the payment.
- **1-to-Many Shared Bank Row ↔ Payment Concerns:** One canonical `bank_statement_rows` record links cleanly to multiple Payment Concerns via `bank_statement_row_concerns`.
- **Mandatory Reason & Audit Preservation:** Unlinking a match, marking a transaction Not Applicable, and reopening a completed statement all require explicit documented reasons and preserve append-only `bank_reconciliation_events` history.
- **Transactional Outbox (Zero Redis/RabbitMQ):** Publishes `reconciliation.statement_imported` and `reconciliation.completed` to `service_event_outbox` carrying `X-Correlation-Id`.

## Internal Endpoints (`/internal/v1/bank-reconciliation/*`)

All endpoints require `S0-7` HMAC-SHA256 service authentication and echo `X-Correlation-Id`.

| Method | Path | Scope | Purpose |
| --- | --- | --- | --- |
| `POST` | `/internal/v1/bank-reconciliation/statements/import` | `bank-recon:import` | Atomic AUB CSV import + candidate matching + concern retries |
| `GET` | `/internal/v1/bank-reconciliation/statements/{statementId}/overview` | `bank-recon:read` | Statement summary, counts, and completion eligibility |
| `POST` | `/internal/v1/bank-reconciliation/statements/{statementId}/complete` | `bank-recon:write` | Complete reconciled statement (blocked on unresolved rows/discrepancies) |
| `POST` | `/internal/v1/bank-reconciliation/statements/{statementId}/reopen` | `bank-recon:write` | Reopen completed statement with mandatory reason |
| `GET` | `/internal/v1/bank-reconciliation/transactions` | `bank-recon:read` | Paginated bank rows with status/search/near-duplicate filters |
| `GET` | `/internal/v1/bank-reconciliation/rows/{bankRowId}` | `bank-recon:read` | Full row detail, candidates, linked concerns, exception, audit |
| `POST` | `/internal/v1/bank-reconciliation/rows/{bankRowId}/evaluate` | `bank-recon:write` | Re-run multi-attribute candidate matching |
| `POST` | `/internal/v1/bank-reconciliation/rows/{bankRowId}/confirm-match` | `bank-recon:write` | Manually confirm match against Official or Pending payment |
| `POST` | `/internal/v1/bank-reconciliation/rows/{bankRowId}/unlink-match` | `bank-recon:write` | Unlink confirmed match with mandatory reason |
| `POST` | `/internal/v1/bank-reconciliation/rows/{bankRowId}/investigate` | `bank-recon:write` | Record exception investigation notes |
| `POST` | `/internal/v1/bank-reconciliation/rows/{bankRowId}/not-applicable` | `bank-recon:write` | Mark non-student transaction Not Applicable with mandatory reason |
| `POST` | `/internal/v1/bank-reconciliation/rows/{bankRowId}/link-concern` | `bank-recon:write` | Link canonical bank row to a Payment Concern |
| `GET` | `/internal/v1/bank-reconciliation/payments/search` | `bank-recon:read` | Search unmatched candidate SMS2 payments |
| `GET` | `/internal/v1/bank-reconciliation/audit` | `bank-recon:read` | Retrieve append-only reconciliation audit events |
| `GET` | `/health.php` / `/health.php?mode=ready` | Public | Liveness and MariaDB readiness probes |
