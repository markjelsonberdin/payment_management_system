# SMS2 Payment & Ledger Microservice (ADR-001 Service #6 — Phase 5)

Standalone PHP 8.4 Financial Core write-gate microservice enforcing `V-01` (all `payments` and `payment_allocations` mutations execute exclusively through `InProcessPaymentLedger`), exact integer-centavo `PaymentMoney` arithmetic (zero floats), idempotent posting (`payment_posting_keys` / `payments.reference_number`), `service_event_outbox` `payment.posted` publication, authoritative digital receipts, and separate non-expiring `student_credit_ledger` (`G-3`).

## Authenticated Internal HTTP Contracts (`S0-7` HMAC-SHA256)
| Method | Endpoint | Required Scope | Purpose |
|---|---|---|---|
| `POST` | `/internal/v1/ledger/payments` | `ledger:payments:write` | Idempotently post `GATEWAY`, `CASHIER`, or `CONCERN` payment + allocate + publish `payment.posted` outbox event |
| `POST` | `/internal/v1/ledger/pending-attempts` | `ledger:payments:write` | Record a new Pending online gateway payment attempt |
| `POST` | `/internal/v1/ledger/pending-status` | `ledger:pending-status:write` | Pending-only transitions (`MARK_CANCELLED`, `MARK_EXPIRED_IF_DUE`, `MARK_FAILED`, etc.) |
| `GET` | `/internal/v1/ledger/payments/{paymentId}/receipt` | `ledger:posted-payments:read` | Authoritative digital receipt & exact allocation breakdown |
| `GET` | `/internal/v1/ledger/students/{studentRef}/payments` | `payments:read` | Student payment history & exact verified centavo totals (`S-2`) |
| `GET` | `/internal/v1/ledger/students/{studentRef}/credits` | `payments:read` | Separate non-expiring Student Credit Ledger balance & entries (`G-3`) |
| `POST` | `/internal/v1/ledger/credits/deposit` | `ledger:payments:write` | Record idempotent `CREDIT_DEPOSIT` |
