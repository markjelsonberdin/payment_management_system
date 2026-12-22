# PHASE 0 — Backend Audit

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Audit Date:** 2026-12-21  
**Audit Scope:** Read-only audit of backend PHP architecture, REST APIs, portal endpoints, domain services, authentication/RBAC, database access patterns, external integrations, and background workers.

---

## 1. Backend Architecture Overview (`Verified`)

The current backend is a **Transitional Modular PHP 8.4 Monolith** with an implemented **Strangler API Gateway** (`/api/v1` and `/internal/v1`) and **3 container-ready extraction packages** (`services/`). It uses pure PHP 8.4 with `declare(strict_types=1)`, native `PDO` (MariaDB), and zero heavy third-party framework overhead.

| Layer | Location | File Count | Role |
|---|---|---|---|
| **External REST Gateway** | `api/v1/` (`index.php` + 4 controllers in `api/v1/controllers/`) | `5` | HMAC-SHA256 authenticated endpoints for Student Portal, Registrar, Enrollment, SMS2 Core notifications |
| **Internal Service Contracts** | `internal/v1/` (`index.php` + `InternalContractsRestController.php`) | `2` | HTTP contract surface mirroring in-process PHP interfaces (`PaymentLedgerPosting`, `PublishedFeeScheduleReader`) |
| **Portal JSON/Action APIs** | `modules/payment/api/` (`accounting/`, `cashier/`, `mis_admin/`, `paymongo/`, root) | `49` | Session + CSRF + RBAC endpoints backing the staff web portal |
| **Domain Services & Repositories** | `modules/payment/includes/` (+ `bank_recon/`, `contracts/`, `ocr/`, `paymongo/`) | `115` | Business logic, exact-centavo `PaymentMoney`, ledger posting, billing, concerns, reconciliation, school sales, reporting |
| **Extraction Packages** | `services/fee-catalogue/`, `services/notification/`, `services/ocr-worker/` | `10` | Standalone Dockerized service entrypoints (`Dockerfile` + `/health.php` + worker/HTTP router) |
| **Shared Auth & Shell** | `includes/authentication.php`, `includes/security.php`, `includes/passkey.php`, `includes/totp.php` | `4+` | Core login, bcrypt, MFA/TOTP, WebAuthn Passkeys, session hardening, CSRF, audit log writer |
| **CLI Workers & Health** | `scripts/outbox-worker.php`, `health.php` | `2` | Durable outbox delivery daemon + zero-DB liveness & `?mode=ready` dependency health probe |

---

## 2. Verified Service Boundary Health (`Stage 0` Closure Status)

| Boundary Invariant | Verified Current State | Evidence |
|---|---|---|
| **Single Ledger Write Gate (`V-01`)** | **CLOSED** — Zero PHP files outside `InProcessPaymentLedger.php` write to `payments` | Enforced by `tests/payment-s02e-v01-closed-regression.php` |
| **Single Billing Write Gate (`V-10`)** | **CLOSED** — Legacy direct billing writers return `409 LEGACY_BILLING_RETIRED`; all billing flows through `ReadyBillingService` + `PublishedScheduleBillingWriter` | Enforced by `tests/payment-s03-v10-billing-closed-regression.php` |
| **Exact-Centavo Monetary Math** | **VERIFIED** — `PaymentMoney` / `LedgerMoney` integer centavos across Fee Setup, Billing, Payments, OR-03 Adjustments, Student Credit, School Sales, Cashier, Bank Recon | Enforced by `tests/payment-cashier-ledger-no-float-regression.php` (`241` checks) + module suites |
| **Settings Ownership Split (`V-09`)** | **CLOSED** — `ServiceSettingsRepository` routes to `payment_gateway_config`, `ocr_service_config`, `fee_policy_config` | `modules/payment/includes/ServiceSettingsRepository.php` |
| **Durable Outbox (`V-08`, `V-12`)** | **CLOSED** — `ServiceEventOutbox` + `OutboxDispatcher` + `scripts/outbox-worker.php` + append-only `service_event_delivery_log` + `service_worker_heartbeats` | Verified on local & HostForge Staging (`/health.php?mode=ready`) |
| **Core Notifications Coupling (`V-07`)** | **CLOSED** — `/api/v1/notifications` replaces direct Core DB queries to Payment DB | `api/v1/controllers/NotificationsRestController.php` |
| **Financial Core DB Coupling (`V-02`)** | **DOCUMENTED EXCEPTION (`R6` / `D-3`)** — `after_payment_allocations_insert` trigger updates `billing_items.paid_amount` inside the same transaction while Billing and Payment/Ledger remain co-deployed | `DATA_OWNERSHIP_MATRIX.md §2 R6` |
| **Direct Reporting Cross-Reads** | **STILL MONOLITHIC (`Verified Gap`)** — `AccountingReportingService`, `AccountingReportingPageService`, and `AccountingOfficerDashboardService` execute cross-domain SQL joins across `payments`, `billing`, `fees`, `cash_sales`, `bank_statement_rows` | Target Phase 10: migrate Reporting to event-fed read models / read APIs |

---

## 3. Portal API & Domain Controller Inventory (`49` Endpoints — `Verified`)

- **Fee Setup & Academic Terms (`4`):** `accounting/academic-terms.php`, `accounting/fee-catalog.php`, `accounting/fee-schedule.php`, `accounting/fee-setup.php` (legacy read-only).
- **Billing & OR-03 Corrections (`5`):** `accounting/ready-to-bill.php`, `accounting/published-schedule-billing.php`, `accounting/managed-assessment.php`, `accounting/managed-billing-runs.php`, `accounting/billing-corrections.php`.
- **Payment Concerns, OCR & Bank Recon (`4`):** `accounting/payment-concern-workspace.php`, `accounting/ocr-scan-concern.php`, `accounting/bank-reconciliation.php`, `accounting/import-bank-statement.php`.
- **School Sales & Cashier (`10`):** `accounting/school-sales-catalog.php`, `accounting/school-sales-categories.php`, `accounting/school-sales-inventory.php`, `accounting/school-sales-reports.php`, `cashier/school-sale-voids.php`, `cashier/school-sales-daily-closing.php`, `cashier-school-sales-catalog.php`, `cashier-dashboard-data.php`, `cashier-student-search.php`, `fetch_cash_sale_student.php`.
- **Reporting, Exports & Dashboards (`8`):** `accounting/officer-dashboard.php`, `accounting/financial-position-asof.php`, `accounting/view-receipt.php`, `payment-admin-dashboard-data.php`, `export-accounting-collections.php`, `export-cashier-history.php`, `export-history.php`, `fetch_collection_billing.php`, `search-student.php`.
- **PayMongo Gateway (`7`):** `paymongo/available-channels.php`, `paymongo/channels.php`, `paymongo/create-checkout.php`, `paymongo/create-qr-payment.php`, `paymongo/status.php`, `paymongo/test-connection.php`, `paymongo/webhook.php` (+ legacy alias `payment-webhook.php`).
- **MIS Admin & IAM (`9`):** `mis_admin/overview.php`, `mis_admin/payment-users.php`, `mis_admin/role-permissions.php`, `mis_admin/role-permission-update.php`, `mis_admin/security-monitoring.php`, `mis_admin/paymongo-credential.php`, `mis_admin/ocr-status.php`, `mis_admin/ocr-test-connection.php`, `accounting/accounting-users.php`.

---

## 4. External Integration Clients (`Verified`)

1. **PayMongo (`modules/payment/includes/paymongo/`):** Live/Test mode isolation, QR Ph PaymentIntent creation, HMAC-SHA256 webhook signature verification (`PayMongoWebhookSecurityService`), idempotent posting via `PaymentLedgerPosting`.
2. **Google Cloud Vision OCR (`modules/payment/includes/ocr/`):** `GoogleVisionOcrService` (`DOCUMENT_TEXT_DETECTION`), disabled by default, strictly Manual Scan Only, guarded by monthly quota ledger (`OcrUsageGuardService`), never auto-confirms financial data.
3. **AUB Bank CSV (`modules/payment/includes/bank_recon/`):** `BankReconciliationService` + `BankReconciliationWorkflowService`, SHA-256 file dedup, `row_fingerprint` exact duplicate row skipping, near-duplicate flagging, Rule B.1 (`HelloMoney ref != AUB ref`).
4. **Registrar / HMA-BCP Bridge (`RegistrarStudentClient.php`, `RegistrarCohortClient.php`):** Currently uses local/stubbed `students` projection with 24-hour freshness guard (`PAYMENT_REGISTRAR_FRESHNESS_HOURS`); live HTTP wiring awaits external Registrar API availability in January (`DEF-11`, **Unknown external contract readiness**).

---

## 5. Technical Debt & Clean Rebuild Priorities (`Verified`)

1. **Procedural Endpoint Boilerplate:** Many of the 49 files in `modules/payment/api/` duplicate auth checks, JSON response formatting, CSRF verification, and exception-to-HTTP mapping. Clean Rebuild Phase 1 should introduce a unified lightweight HTTP Front Controller + Middleware pipeline per service.
2. **Shared DB Connection (`db_connect.php`):** Currently all 10 logical domains share one MariaDB credential (`PAYMENT_DB_USER`). Clean Rebuild must enforce `D-4` deploy-vs-runtime split first, then per-service least-privilege DB users.
3. **Legacy/Superseded Files Still on Disk:** Legacy read-only endpoints (`fee-setup.php`, `managed-billing-runs.php`, `payment-webhook.php`) remain for backward compatibility and regression protection; Clean Rebuild should sunset retired endpoints cleanly once all consumers move to `/api/v1` and `/internal/v1`.
4. **Correlation ID Propagation:** Present in Fee Setup, Ready Billing, and Outbox events, but not yet propagated uniformly across every HTTP header (`X-Correlation-Id`) from Web BFF through all 10 services.
