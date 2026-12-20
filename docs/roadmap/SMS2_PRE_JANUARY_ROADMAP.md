# SMS2 Payment Management System — Unified Pre-January Rebuild & Microservices Transition Roadmap

**Version:** 3.1 (Phases 1–7 Complete & Live on HostForge Staging Preview — Ready for Step 3 Production Cutover Authorization)  
**Branch:** `full-fcking-rebuild-deadline-before-january` (pushed to `origin`)  
**Last Updated:** 2026-12-21  
**Target Window:** Completed ahead of January 1, 2027 (Ready for cross-group SMS2 integration & controlled `main` cutover)  
**Architecture Direction:** ADR-001 Hybrid — **Microservices-First** (*Contract first -> Process split second -> Data split last*; Strangler pattern through `/api/v1` and `/internal/v1`; Billing & Ledger co-deployed as Financial Core and never extracted first).  
**Production Safety Rule:** `main` (`6b8cdf3b`) and HostForge production remain completely untouched until the owner grants explicit merge/deploy authorization.

---

# 1. Monolith-to-Microservices Transfer Tracker (Stage 0 + Boundary Violations)

This table tracks every prerequisite from `EXTRACTION_PLAN.md` (`S0-1` to `S0-8`) and `BOUNDARY_VIOLATIONS.md` (`V-00` to `V-14`):

| Stage 0 ID | Fixes | Workstream | Status (2026-12-20) | Completed Phase & Commit |
|---|---|---|---|---|
| **S0-1** | `V-00` | Reconcile `main` baseline + consolidate all active feature branches (`s0-7`, `or03-money-core`, `bulk-approval`, `fs-t13b`) onto one rebuild branch | **DONE** | Phase 1 (`96dff5be`) |
| **S0-2a..d** | `V-01`, `V-03` | Single `PaymentLedgerPosting` contract for PayMongo webhook (`2a`), Cashier walk-in (`2b`/`2b2a`), Concern Verify (`2c`), PayMongo QR creation (`2d`), and dead writer removal | **DONE** | Phase 1–2A (`95332c02`) |
| **S0-2e / S0-8** | `V-01`, `V-04` | Move the last 4 direct `payments` writes inside frozen `modules/student-portal/api/*.php` behind `PaymentLedgerPosting::changePendingStatus` — **V-01 100% CLOSED** (static gate enforced) | **DONE** | Phase 2B (`828c9677`) |
| **S0-3** | `V-10` | `PublishedFeeScheduleReader` (`FS-T11`) + `PublishedScheduleBillingWriter` (`FS-T13a`) + `ReadyBillingService` (`FS-T13b` + OR-05 Manager approval); all legacy direct fee-table billing writers retired (`409 LEGACY_BILLING_RETIRED`) — **V-10 100% CLOSED** | **DONE** | Phase 2C (`2c968e42`) |
| **S0-6** | `V-09` | Split shared `payment_gateway_settings` into service-owned tables (`payment_gateway_config`, `ocr_service_config`, `fee_policy_config`) via `ServiceSettingsRepository` | **DONE** | Phase 4A (`be90d8b1`) |
| **S0-5** | `V-08`, `V-12` | Durable `service_event_outbox`, append-only `service_event_delivery_log`, `service_worker_heartbeats`, `OutboxDispatcher`, `scripts/outbox-worker.php`, and dependency-aware `/health.php?mode=ready` | **DONE** | Phase 4A (`be90d8b1`) |
| **S0-7** | `V-06` | HMAC-SHA256 `ServiceRequestAuthentication.php` wired as `ServiceGatewayMiddleware` on `/api/v1` and `/internal/v1` with sliding-window `429` rate limit + delegated `X-Student-Ref` | **DONE** | Phase 4B (`c8b63076`) |
| **S0-4** | `V-04`, `V-07`, `V-11` | Versioned `/api/v1` Strangler Gateway routes (Student Portal, Registrar, Enrollment, SMS2 Core notifications closing `V-07`) + `/internal/v1` HTTP adapters with byte-for-byte parity + Cross-Group REST Handoff Guide | **DONE** | Phase 4B (`c8b63076`) |
| **Extract 1–3** | `V-05`, `V-07`, `V-12` | Container-ready extraction packages under `services/notification/`, `services/ocr-worker/`, and `services/fee-catalogue/` (each with own `Dockerfile`, `/health.php`, worker/entrypoint) + `RB-7` denial logging + `D-4` least-privilege DB user split | **DONE** | Phase 5 (`5d78438f`) |
| **Financial Core** | `V-02`, `V-13` | `Billing & Assessment` + `Payment & Ledger` co-deployed as Financial Core with 100% exact integer-centavo `PaymentMoney`, immutable adjustments (`OR-03`), `G-3` Student Credit Ledger, and `StudentBalanceReadModelService` | **DONE** | Phases 2C–6 |

---

# 2. Phase-by-Phase Completion Record (All Phases Complete)

## Phase 1 — Baseline Lock & Branch Consolidation — **COMPLETED (`96dff5be`)**
- [x] Created `full-fcking-rebuild-deadline-before-january` from `origin/rebuild/future-payment-system` (`7271b102`).
- [x] Removed 17 obsolete legacy `.md` docs; established authoritative English specifications (`sms2-billing-process.md`, `sms2-fee-setup-specification.md`, `school-sales-business-rules.md`, `sms2-payment-concern-specification.md`, `CLAUDE.md`, `docs/README.md`, `SMS2_REBUILD_MASTER_VISION.md`).
- [x] Merged `origin/security/s0-7-service-identity`, `origin/feat/or03-money-core-2026-12-14`, `origin/features/accounting-manager-bulk-approval-2026-12-14`, and `FS-T13b Ready-to-Bill` + `APP_ENV=test` isolation guard.

## Phase 2A — Zero-Float Cleanup, Fee Setup Verification & S0-2d Gateway Ledger — **COMPLETED (`95332c02`)**
- [x] Verified Fee Setup v2 alignment (`Academic`/`Non-Academic`, Mandatory only, Standard/One-Time, Admin-only `fee.activate`, `FS-UI-R1` 173/173 PASS).
- [x] Converted `ConvenienceFeeService.php`, `FeeSetupService.php`, and `PayMongoService.php` to exact integer centavos (`PaymentMoney`).
- [x] Completed `S0-2d`: moved `create-qr-payment.php` onto `PaymentLedgerPosting` and removed dead-code `InternalPendingPaymentService.php`.

## Phase 2B — Close V-01 Completely (`S0-2e` / `S0-8`) & Float Audit — **COMPLETED (`828c9677`)**
- [x] Moved all remaining direct `payments` writes inside `modules/student-portal/api/` onto `InProcessPaymentLedger::changePendingStatus`.
- [x] Locked repo-wide with permanent static gate `tests/payment-s02e-v01-closed-regression.php` (zero PHP files outside `InProcessPaymentLedger.php` write to `payments`).
- [x] Converted `PaymentValidationService.php` to exact integer centavos.

## Phase 2C — Unified Bulk Billing Lifecycle + Complete `S0-3` (`V-10`) — **COMPLETED (`2c968e42`)**
- [x] Added `ready-billing-or05-{preflight,migration,validation,rollback}.sql` wiring `accounting_manager` OR-05 approval onto canonical `ReadyBillingService` + `PublishedScheduleBillingWriter` (7-day expiration, 24h Registrar freshness guard, duplicate exclusion report, frozen snapshot hash, individual returned assessment holds, supplemental runs).
- [x] Updated Officer (`student-billing-invoicing.php`) and Manager (`bulk-billing-approvals.php`, `accounting_manager/dashboard.php`) onto canonical `ready-to-bill.php`.
- [x] Retired all legacy direct-billing paths (`409 LEGACY_BILLING_RETIRED`), locked by `tests/payment-s03-v10-billing-closed-regression.php` (**V-10 100% CLOSED**).

## Phase 2D — OR-03 Atomic Adjustments, Student Credit Ledger (`G-3`) & As-Of Read Model — **COMPLETED (`7f991220`)**
- [x] Added `or03-ledger-credit-{preflight,migration,validation,rollback}.sql` (6 append-only triggers on `billing_adjustments`, `billing_allocation_reversals`, `student_credit_ledger`).
- [x] Upgraded `BillingCorrectionRequestService` (zero-float, mandatory evidence, atomic idempotent `postApprovedAdjustment()` & `decideAndPost()`).
- [x] Built `StudentCreditLedgerService` (`G-3` separate balance, no auto-expiry/auto-apply, Maker-Checker) and `StudentBalanceReadModelService` (multi-term + `Asia/Manila` As-Of reporting).

## Phase 3A — School Sales Rebuild (Cash-Only, Flexible Catalog & Inventory Ledger) — **COMPLETED (`9aa8cea5`)**
- [x] Added `school-sales-inventory-closing-{preflight,migration,validation,rollback}.sql` (6 append-only triggers).
- [x] Built `SchoolSalesCategoryManagementService`, `SchoolSalesInventoryService` (atomic sale deduction, physical return inspection before restock), Cash-Only zero-float `CashSaleService`, and `SchoolSalesDailyClosingService` (Cashier -> Officer verification -> Manager discrepancy escalation) + separated reports.

## Phase 3B — Payment Concern Rebuild & Bank Matching Integration — **COMPLETED (`9a85115b`)**
- [x] Added `payment-concern-rebuild-{preflight,migration,validation,rollback}.sql` (7 tables, 6 append-only triggers, `'Not Scanned'` OCR default) + `payment_concern_granular_permissions.sql` (10 granular permissions + availability override).
- [x] Built `PaymentConcernAvailabilityService` (with auto-`Offline` on logout/session timeout), `PaymentConcernBankMatchingService`, and `PaymentConcernWorkflowService` (7 categories, 7 statuses, lowest-workload+FIFO assignment, Manual Scan Only OCR, Allow+Flag duplicate HelloMoney links, 3-business-day SLA pause/resume).
- [x] Implemented Owner-Approved Option A UI (`payment-concern-portal.php`, `payment-concern-workspace.php`, `payment-concern-workspace.js`): `Apply to Billing` (unposted verified payment, no 2nd-person approval) vs `Record Financial Correction` Modal (OR-03 Maker-Checker for posted records).

## Phase 3C — Bank Reconciliation Audit & Rebuild — **COMPLETED (`d8ec1d21`)**
- [x] Added `bank-reconciliation-rebuild-{preflight,migration,validation,rollback}.sql` (`UNIQUE row_fingerprint`, near-duplicate flags, 1-to-many `bank_statement_row_concerns` replacing legacy 1-to-1 concern FK, `bank_reconciliation_exceptions`, append-only `bank_reconciliation_events`, 4 immutability triggers) + `payment_reconciliation_granular_permissions.sql`.
- [x] Upgraded `BankReconciliationService.php` (SHA-256 duplicate file rejection, concurrency-safe duplicate skip, near-duplicate flagging, Rule B.1 HelloMoney != AUB reference) & built zero-float `BankReconciliationWorkflowService.php` (multi-attribute matching vs official & pending payments without auto-confirm/post/allocate, exception/discrepancy/Not Applicable lifecycle, mandatory-reason unlink, completion & reopening guards).
- [x] Upgraded `bank-reconciliation.php`, `api/accounting/bank-reconciliation.php`, `bank-reconciliation-workspace.js`, and `PaymentConcernWorkflowService::confirmBankStatementCheckedNoMatch`.

## Phase 4A — Microservices Stage 0 Boundary Decoupling (`S0-6` & `S0-5`) — **COMPLETED (`be90d8b1`)**
- [x] Added `s0-6-s0-5-decoupling-{preflight,migration,validation,rollback}.sql` (3 service-owned config tables closing `V-09` + 3 outbox/heartbeat tables closing `V-08`/`V-12`).
- [x] Built `ServiceSettingsRepository.php`, `ServiceEventOutbox.php`, `OutboxDispatcher.php`, `scripts/outbox-worker.php`, `SystemHealthService.php`, and upgraded `/health.php` (zero-DB liveness default + `?mode=ready` readiness probe).

## Phase 4B — Strangler API Gateway (`/api/v1` & `/internal/v1`) + `S0-7` Auth — **COMPLETED (`c8b63076`)**
- [x] Built `ServiceGatewayMiddleware.php` (HMAC-SHA256 auth + sliding-window `429` rate limiter + `X-Student-Ref` resolver), `StranglerGatewayRouter.php` (routing all `/api/v1` Student Portal, Registrar, Enrollment, SMS2 Core notifications closing `V-07`, and `/internal/v1` contracts via `InProcessPaymentLedger` so `V-01` stays 100% closed), and `InternalHttpAdapters.php`.
- [x] Published `docs/api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md` for immediate cross-group SMS2 integration (and separated controllers under `api/v1/controllers/` & `internal/v1/controllers/` in `39e147e4`).

## Phase 5 — Low-Risk Microservice Extraction Packages & Security Hardening — **COMPLETED (`5d78438f`)**
- [x] Packaged container-ready extraction apps under `services/notification/`, `services/ocr-worker/`, and `services/fee-catalogue/` (each with `Dockerfile`, `/health.php`, entrypoint/worker, `README.md`).
- [x] Closed `RB-7` authorization-denial audit gaps (`managed-billing-runs.php`, `payment-users.php`), blocked direct web access to `services/` and `scripts/` in `.htaccess`, and shipped `D-4` least-privilege DB user split scripts (`d4-least-privilege-db-users.sql` + runbook).

## Phase 6 — Full MariaDB 11.8.8 + 10.4.32 UAT Matrix, Cutover Runbook & Readiness Gate — **COMPLETED (2026-12-20)**
- [x] Executed full consolidated **35-suite regression & concurrency stress matrix** on **MariaDB 11.8.8 (`innodb_snapshot_isolation = ON`)**: **35/35 suites PASS (2,599+ assertions, 0 failures)** — including direct PHP-CGI RBAC, 25/25 truly parallel Academic Term races, 5,265/5,265 concurrent Published Fee Schedule reads, 10-round Payment Concern Verify ledger concurrency, PayMongo webhook & Cashier walk-in ledger tests, and snapshot-isolation conflict checks.
- [x] Executed cross-version compatibility matrix on an isolated **MariaDB 10.4.32** instance covering all 8 rebuild MariaDB migration/service suites (Phases 2C–5): **8/8 suites PASS (382/382 assertions, 0 failures)**.
- [x] Authored ordered production cutover, backup (`@@log_bin = 0`), HostForge `G0` parity, and rollback runbook: `docs/roadmap/SMS2_PRODUCTION_CUTOVER_RUNBOOK.md`.
- [x] Completed read-only HostForge `G0` platform verification (`Q-2`, `Q-6`, `Q-11`, `Q-12`) and updated Cutover Runbook to v2.0 (`c9cb404b`).

## Phase 7 — Canonical Rules Lock, Live HostForge Staging Preview, UI/RBAC Alignment & Pre-Cutover Fixes — **COMPLETED (2026-12-20..21)**
- [x] Locked owner-approved `Finalized` / `Implementation` / `Pending` classification across all domains in `docs/specs/SMS2_CANONICAL_BUSINESS_RULES_BASELINE.md` (`24394821`).
- [x] Provisioned isolated HostForge Staging Preview (`payment-staging`) backed by `pms_core_db_staging_test` & `pms_payment_db_staging_test` (`97` tables, `43` triggers, 6 synthetic `stg_*` accounts) via zero-PII `staging_payment_schema.sql` & `scripts/bootstrap-staging-db.php` (`a04d7610`).
- [x] Hardened strict role-scoped sidebar RBAC (`includes/sidebar.php`, `modules/payment/index.php`), added Cashier School Sales Portal nav, and moved Full Financial Insights + stacked Digital/Cash Collection Movement bar chart to Accounting Manager (`9f592be8`, `0a66081d`).
- [x] Built live MariaDB Accounting Admin (`Fee Setup & Term Readiness`) and Accounting Officer (`Billing & Payment Operations`) dashboards and unified all role dashboards with Production MIS Admin's rounded-card header & `3px` top-accent KPI visual system (`6f447944`, `fdec7a09`, `91f43624`, `docs/specs/SMS2_MASTER_UI_UX_DESIGN_SYSTEM.md`).
- [x] Fixed `AccountingReportingPeriod::fromRequest` `period=year` `cal_days_in_month` HTTP 500 bug (`6f447944`), fixed `MisOverviewService` 4-role `IN (?,?,?)` SQL placeholder bug, and removed inline alert banners in favor of `smsPopup.notify()` per `CLAUDE.md §14` (`995bb2fc`).

---

# 3. Remaining Pre-Cutover & External Dependencies

| Category | Item | Owner / Trigger |
|---|---|---|
| **Staging Sign-Off** | Complete final 6-role visual & workflow review on live HostForge Staging (`payment-staging`) | Repository owner |
| **Step 3 Production Cutover** | Run live `G0-08`/`G0-09` check & mandatory `mariadb-dump` backups (`@@log_bin = 0`), add `'payment_db'` to 10 Stage B guards, execute Stage A/B/C migrations, add 4 env vars on `payment-2`, merge into `main` (Deployment `#180`), and start `payment-outbox-worker` (`docs/roadmap/SMS2_PRODUCTION_CUTOVER_RUNBOOK.md`) | Explicit owner cutover authorization |
| **External SMS2 Groups** | Live integration wiring from Student Portal, Registrar, Enrollment, and SMS2 Core using `docs/api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md` | Cross-group teams (January integration) |
| **Deferred Governance / Specs** | `FS-03` (Pending in Canonical Baseline), BIR OR series format, `Q-13` legacy modules, per-unit tuition `FS-T16` (Curriculum Dept), Departmental Fees (`DEP-2..4`) | Post-cutover roadmap |
