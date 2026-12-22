# PHASE 0 — Proposed Microservices Architecture (ADR-001 10-Service Target)

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Audit Date:** 2026-12-21  
**Approved Topology:** **ADR-001 Hybrid — 10 Business Services + 1 Edge API Gateway** (Owner-confirmed 2026-12-21; Receipt merged into Collections & Cashier per `D-2`; `students` read model owned by Billing per `D-1`; Billing & Ledger co-deployed as Financial Core per `D-3`/`R6`; MariaDB Transactional Outbox + PHP Worker — zero Redis/RabbitMQ).

---

## 1. Logical Architecture Diagram

```mermaid
flowchart TB
    Browser["Existing Frontend Stack\n(Bootstrap 5.3.3 · Vanilla ES6 JS · Chart.js 4.4.3 · Tabler Icons · pms-ui / smsPopup)"]
    Ext["External SMS2 Groups\n(Student Portal · Registrar · Enrollment · SMS2 Core)"]
    GW["Edge: API Gateway & Web BFF\n(HMAC-SHA256 S0-7 · Session/CSRF · 429 Rate Limit · X-Correlation-Id)"]

    Browser --> GW
    Ext --> GW

    subgraph Services["ADR-001 10 Business Services (PHP 8.4 Containers on HostForge)"]
        S1["1. Identity & Access\n(Auth · 6-Role RBAC · MFA · Passkeys)"]
        S2["2. Fee Catalogue & Policy\n(Academic Terms · Fee Catalogue · Schedules · Sales Catalog · Policy)"]
        subgraph FinCore["Financial Core (Co-Deployed per D-3 / R6)"]
            S3["3. Billing & Assessment\n(Individual · Bulk OR-05 · Supplemental · OR-03 · students Read Model)"]
            S6["6. Payment & Ledger\n(Authoritative payments · payment_allocations · Student Credit G-3)"]
        end
        S4["4. Collections & Cashier (+ Receipt D-2)\n(Walk-In · Gapless OR · Cash-Only School Sales · Inventory · Closing)"]
        S5["5. Payment Gateway\n(PayMongo QR Ph · Signed Webhooks · Provider Verification)"]
        S7["7. Evidence, Concerns, Bank Recon & OCR\n(Payment Concerns · AUB CSV · Exceptions · Manual-Only Vision OCR)"]
        S8["8. Notification\n(In-App & Email Notices)"]
        S9["9. Reporting & Analytics\n(Event-Fed Read Models · Dashboards · As-Of & Separated Exports)"]
        S10["10. Audit & Operations\n(MIS Health · Security Monitoring · Delivery Logs · Heartbeats)"]
    end

    GW --> S1
    GW --> S2
    GW --> S3
    GW --> S4
    GW --> S5
    GW --> S6
    GW --> S7
    GW --> S8
    GW --> S9
    GW --> S10

    Outbox["MariaDB Transactional Outbox + Dedicated PHP Worker\n(service_event_outbox · service_event_delivery_log · service_worker_heartbeats)"]
    S2 -. events .-> Outbox
    S3 -. events .-> Outbox
    S4 -. events .-> Outbox
    S5 -. events .-> Outbox
    S6 -. events .-> Outbox
    S7 -. events .-> Outbox
    Outbox -. consume .-> S8
    Outbox -. projections .-> S9
    Outbox -. audit .-> S10
```

---

## 2. The 10 Approved Business Services + Edge Gateway

| # | Service | Bounded Context & Responsibility | Owned Tables | Extraction Wave |
|---|---|---|---|---|
| **Edge** | **API Gateway / Web BFF** | `/api/v1` external REST, `/internal/v1` proxy, `S0-7` HMAC auth, `X-Student-Ref`, `429` rate limit, `X-Correlation-Id`, staff session/CSRF | None (stateless edge; rate limits in Identity) | Wave 0 (Foundation) |
| **1** | **Identity and Access** | Staff login, bcrypt, 6 canonical roles (`mis_admin`, `accounting_admin`, `accounting_manager`, `accounting_officer`, `cashier`, `student`), MFA/TOTP, Passkeys, Turnstile CAPTCHA, lockouts | `11` (`pms_core_db`) | Wave 1 (Prerequisite) |
| **2** | **Fee Catalogue and Policy** | 3 internal modules (Academic Terms `OPEN->CLOSED->ARCHIVED`, Fee Catalogue, Fee Schedule Versions) + School Sales Catalog/Pricing + Fee Policy | `24` (`payment_db`) | Wave 2 (`services/fee-catalogue` ready) |
| **3** | **Billing and Assessment** | Individual, Bulk (`OR-05` Manager approval), Supplemental billing, `OR-03` compensating adjustments, `one_time_fee_ledger`, `students` Registrar read model (`D-1`) | `20` (`payment_db`) | Wave 5 (Financial Core — never first) |
| **4** | **Collections and Cashier (+ Receipt)** | Walk-in fee collection, gapless Official Receipts (`D-2`), Cash-Only School Sales POS, inventory ledger, physical return inspection, OR-04 voids, Daily Cash Closing (`SS-BR-11`) | `15` (`payment_db`) | Wave 3 |
| **5** | **Payment Gateway** | PayMongo QR Ph PaymentIntents, signed webhook validation, provider status verification, `payment_gateway_config` | `4` (`payment_db`) | Wave 3 |
| **6** | **Payment and Ledger** | Single authoritative write gate (`PaymentLedgerPosting` — `V-01` closed), `payments`, `payment_allocations`, `payment_posting_keys`, `student_credit_ledger` (`G-3`) | `6` (`payment_db`) | Wave 5 (Financial Core — co-deployed with #3) |
| **7** | **Evidence, Concerns, Bank Recon & OCR** | 7-category Payment Concerns, on-duty availability routing, 3-business-day SLA, AUB CSV import & matching, 1-to-many concern links, Manual-Only Google Vision OCR (`services/ocr-worker`) | `20` (`payment_db`) | Wave 2 (`ocr-worker`) & Wave 4 (Concerns/Recon) |
| **8** | **Notification** | In-app and SMTP email delivery consuming outbox events (`services/notification`; zero cross-service FKs) | `1` (`payment_db`) | Wave 2 (Cleanest first extraction) |
| **9** | **Reporting and Analytics** | Role-scoped financial & operational dashboards, collection/receivables/as-of (`Asia/Manila`) reports, separated School Sales reports, XLSX/CSV exports | Event-fed read models (Phase 10) | Wave 4 (Extract late after event feeds) |
| **10** | **Audit and Operations** | MIS technical health overview, Security Monitoring, append-only `activity_logs` & `service_event_delivery_log`, `service_worker_heartbeats` | `6` (`4` Payment + `2` Core) | Wave 4 |

---

## 3. Inter-Service Communication & Reliability Contracts

### A. Synchronous REST Contracts (Versioned & Authenticated)
- **External (`/api/v1/*`):** Authenticated via `S0-7` HMAC-SHA256 (`X-Service-Id`, `X-Timestamp`, `X-Signature`, `X-Correlation-Id`, plus `X-Student-Ref` for Student Portal).
  - Student Portal: `/api/v1/me/billing`, `/api/v1/me/payments`, `/api/v1/me/credits`, `/api/v1/me/concerns`
  - Registrar / Enrollment: `/api/v1/registrar/students/sync`, `/api/v1/enrollment/payment-status`
  - SMS2 Core: `/api/v1/notifications`
- **Internal (`/internal/v1/*`):** Private HostForge `*.internal` network + `S0-7` HMAC-SHA256.
  - `PaymentLedgerPosting` (`POST /internal/v1/ledger/post-payment`, `POST /internal/v1/ledger/change-pending-status`)
  - `PublishedFeeScheduleReader` (`GET /internal/v1/fee-catalogue/published-schedule`)
  - `TermActivityReader` / `TermCloseBlockerReader`

### B. Asynchronous Messaging (MariaDB Transactional Outbox — Zero Extra Brokers)
Per owner decision (2026-12-21), **no Redis or RabbitMQ** is added. All asynchronous workflows use the existing proven MariaDB Transactional Outbox pattern:
1. Producer service writes domain state + outbox row (`service_event_outbox`) in **one local ACID transaction** with a deterministic `event_id` (UUID) and `correlation_id`.
2. Dedicated HostForge Worker container (`php scripts/outbox-worker.php --daemon --sleep=3`) claims pending events with `FOR UPDATE SKIP LOCKED`, dispatches HTTP/internal handlers with exponential backoff, records immutable outcomes in `service_event_delivery_log`, moves exhausted events to `DEAD_LETTER` after max retries, and refreshes `service_worker_heartbeats` (monitored by `/health.php?mode=ready`).
3. Consumers enforce idempotency on `event_id` so duplicate deliveries are safe no-ops.

### C. Canonical Domain Events Catalog
- `fee.schedule.activated` -> invalidates read caches; notifies Accounting Officers
- `billing.run.submitted` / `billing.run.approved` / `billing.run.posted` -> Notification + Reporting projection
- `payment.posted` / `payment.credit.recorded` / `billing.adjustment.posted` -> Notification + Reporting projection + Enrollment status callback
- `concern.submitted` / `concern.bank_matched` / `concern.decided` -> Notification to assigned staff / student
- `school_sale.completed` / `school_sale.void_approved` / `school_sale.closing_escalated` -> Reporting projection + Manager alert
- `security.access_denied` / `security.account_locked` -> Audit & Operations
