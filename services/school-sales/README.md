# SMS2 School Sales Microservice (`services/school-sales`)

Standalone PHP 8.4 microservice implementing **Phase 9 (School Sales Bounded Context)** under ADR-001.

## Domain Boundaries & Guarantees

- **Cash-Only POS:** PayMongo, QR Ph, online, and partial tenders are hard-blocked (`422`). Exact integer centavo arithmetic via `PaymentMoney` (zero PHP floats).
- **Atomic Inventory & Append-Only Movement Ledger:** Stock deduction executes atomically inside the sale transaction (`school_sales_inventory` + append-only `school_sales_inventory_movements`).
- **OR-04 Manager-Approved Void / Refund:** Cashier requests full-line void → Accounting Manager approves/rejects → requesting Cashier executes refund slip. Physical return inspection (`RESELLABLE` vs `DAMAGED_NON_RESELLABLE`) governs optional stock restoration (`RETURN_RESTOCK`).
- **Daily Cash Closing & Independent Verification:** `Expected Cash = Opening Cash + Cash Sales - Approved Cash Refunds`; `Variance = Actual Cash - Expected Cash`. Self-verification is blocked (`403`); Accounting Officer verifies or escalates to Accounting Manager for resolution.
- **Strict Separation:** Reporting stream is `SCHOOL_SALES_ONLY` (`excludes_academic_tuition_and_fees: true`). `V-01` clean (zero direct SQL writes to `payments`).
- **Transactional Outbox (Zero Redis/RabbitMQ):** Publishes `school_sales.sale_completed` and `school_sales.void_executed` carrying `X-Correlation-Id`.

## Internal Endpoints (`/internal/v1/school-sales/*`)

All endpoints require `S0-7` HMAC-SHA256 service authentication and echo `X-Correlation-Id`.

| Method | Path | Scope | Purpose |
| --- | --- | --- | --- |
| `GET` | `/internal/v1/school-sales/categories` | `school-sales:read` | List flexible product categories |
| `POST` | `/internal/v1/school-sales/categories` | `school-sales:catalog:write` | Create non-hardcoded product category |
| `POST` | `/internal/v1/school-sales/categories/{id}/rename` | `school-sales:catalog:write` | Rename / reorder category |
| `POST` | `/internal/v1/school-sales/categories/{id}/status` | `school-sales:catalog:write` | Activate / deactivate category preserving history |
| `GET` | `/internal/v1/school-sales/inventory` | `school-sales:read` | Stock overview & low-stock alerts |
| `POST` | `/internal/v1/school-sales/inventory/initial-stock` | `school-sales:inventory:write` | Configure opening inventory & threshold |
| `POST` | `/internal/v1/school-sales/inventory/stock-in` | `school-sales:inventory:write` | Record restock delivery |
| `POST` | `/internal/v1/school-sales/inventory/adjustment` | `school-sales:inventory:write` | Record manual count adjustment |
| `POST` | `/internal/v1/school-sales/inventory/damage` | `school-sales:inventory:write` | Report damaged/discrepancy units |
| `POST` | `/internal/v1/school-sales/returns/inspect` | `school-sales:inventory:write` | Record physical return inspection + conditional restock |
| `POST` | `/internal/v1/school-sales/sales` | `school-sales:pos:write` | Cash-Only POS checkout via Registrar `student_number` |
| `POST` | `/internal/v1/school-sales/voids/request` | `school-sales:pos:write` | Cashier full-line void request (OR-04) |
| `POST` | `/internal/v1/school-sales/voids/{id}/decide` | `school-sales:approval:write` | Accounting Manager void approval / rejection |
| `POST` | `/internal/v1/school-sales/voids/{id}/execute` | `school-sales:pos:write` | Cashier executes approved cash refund slip |
| `POST` | `/internal/v1/school-sales/closings/open` | `school-sales:pos:write` | Open Cashier daily shift with opening cash |
| `POST` | `/internal/v1/school-sales/closings/{id}/submit` | `school-sales:pos:write` | Submit physical cash count & mandatory variance remarks |
| `POST` | `/internal/v1/school-sales/closings/{id}/verify` | `school-sales:approval:write` | Independent Accounting Officer verify / escalate |
| `POST` | `/internal/v1/school-sales/closings/{id}/resolve` | `school-sales:approval:write` | Accounting Manager resolves escalated discrepancy |
| `GET` | `/internal/v1/school-sales/reports/reconciliation` | `school-sales:read` | Separated `SCHOOL_SALES_ONLY` reconciliation report |
| `GET` | `/health.php` / `/health.php?mode=ready` | Public | Liveness and MariaDB readiness probes |
