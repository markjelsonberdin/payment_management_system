# SMS2 Payment Management System — Unified Pre-January Rebuild & Microservices Transition Roadmap

**Version:** 2.0 (Unified Business Logic + Monolith-to-Microservices Transition Plan)  
**Branch:** `full-fcking-rebuild-deadline-before-january`  
**Target Window:** Complete before January 1, 2027 (Ready for cross-group SMS2 integration & controlled `main` cutover)  
**Architecture Direction:** ADR-001 Hybrid — **Microservices-First** (*Contract first -> Process split second -> Data split last*; Strangler pattern through `/api/v1` and `/internal/v1`; Billing & Ledger co-deployed as Financial Core and never extracted first).  
**Production Safety Rule:** `main` and HostForge production remain untouched until Phase 6 verification passes and the owner grants explicit merge/deploy authorization.

---

# 1. Monolith-to-Microservices Transfer Tracker (Stage 0 + Boundary Violations)

This table tracks every prerequisite from `EXTRACTION_PLAN.md` (`S0-1` to `S0-8`) and `BOUNDARY_VIOLATIONS.md` (`V-00` to `V-14`) required to transfer the current PHP monolith into independently deployable services without breaking financial integrity:

| Stage 0 ID | Fixes | Workstream | Status (2026-12-20) | Target Phase |
|---|---|---|---|---|
| **S0-1** | `V-00` | Reconcile `main` baseline + consolidate all active feature branches (`s0-7`, `or03-money-core`, `bulk-approval`, `fs-t13b`) onto one rebuild branch | **DONE** | Phase 1 |
| **S0-2a..d** | `V-01`, `V-03` | Single `PaymentLedgerPosting` contract for PayMongo webhook (`2a`), Cashier walk-in (`2b`/`2b2a`), Concern Verify (`2c`), PayMongo QR creation (`2d`), and dead writer removal | **DONE** | Phase 1–2A |
| **S0-2e / S0-8** | `V-01`, `V-04` | Move the last 4 direct `payments` writes inside frozen `modules/student-portal/api/*.php` (`cancel-payment`, `check-payment-status`, `resume-payment`) behind `PaymentLedgerPosting::changePendingStatus` — **V-01 100% CLOSED** | **DONE** | Phase 2B |
| **S0-3** | `V-10` | `PublishedFeeScheduleReader` (`FS-T11`) + `PublishedScheduleBillingWriter` (`FS-T13a`) + `ReadyBillingService` (`FS-T13b` + OR-05 Manager approval); all legacy direct fee-table billing writers retired (`409 LEGACY_BILLING_RETIRED`) — **V-10 100% CLOSED** | **DONE** | Phase 2C |
| **S0-6** | `V-09` | Split shared `payment_gateway_settings` by owning service: Payment Gateway (`PayMongo`), Evidence & OCR (`Google Vision`), and Fee Catalogue & Policy (`PaymentFeePolicy`) | **PLANNED** | Phase 4A |
| **S0-5** | `V-08`, `V-12` | Per-service outbox tables + durable worker contract (`billing.notification_requested`, `payment.posted`, `evidence.ocr_requested`, per-service audit outbox) | **PLANNED** | Phase 4A |
| **S0-7** | `V-06` | HMAC-SHA256 service identity library (`ServiceRequestAuthentication.php`, 110/110 PASS) wired as middleware on `/api/v1` and `/internal/v1` + delegated `X-Student-Ref` | **SLICE 1 DONE; WIRING NEXT** | Phase 4B |
| **S0-4** | `V-04`, `V-07`, `V-11` | Versioned `/api/v1` Strangler Gateway routes per owning service (Student Portal `/api/v1/me/...`, Registrar, Enrollment, SMS2 Core notifications) + `/internal/v1` internal read/write contracts + Cross-Group Handoff Spec | **PLANNED** | Phase 4B |
| **Extract 1–3** | `V-05`, `V-07`, `V-12` | Prepare low-risk service extraction packages under monorepo subdirectories (`services/notification/`, `services/ocr-worker/`, `services/fee-catalogue/`) with own `Dockerfile`, dependency-aware `/health.php`, and contract parity tests (activated on HostForge once Q-2/Q-6/Q-11 are confirmed; rollback = gateway route back) | **PLANNED** | Phase 5 |
| **Financial Core** | `V-02`, `V-13` | Keep `Billing & Assessment` + `Payment & Ledger` co-deployed as Financial Core (never extracted first per ADR-001) while introducing exact-centavo read models and `payment.posted` events | **IN PROGRESS** | Phase 2C–5 |

---

# 2. Phase-by-Phase Execution Plan (Before January 1, 2027)

## Phase 1 — Baseline Lock & Branch Consolidation — **COMPLETED**
- [x] Created `full-fcking-rebuild-deadline-before-january` from `origin/rebuild/future-payment-system` (`7271b102`).
- [x] Deleted 17 obsolete legacy `.md` docs; established authoritative English specs (`sms2-billing-process.md`, `sms2-fee-setup-specification.md`, `school-sales-business-rules.md`, `sms2-payment-concern-specification.md`, `CLAUDE.md`, `docs/README.md`, `SMS2_REBUILD_MASTER_VISION.md`).
- [x] Merged `origin/security/s0-7-service-identity` (`ServiceRequestAuthentication.php`, 110/110 PASS).
- [x] Merged `origin/feat/or03-money-core-2026-12-14` (`PaymentMoney`, `accounting_manager`, OR-03/OR-04) and `origin/features/accounting-manager-bulk-approval-2026-12-14` (`bulk-billing-approvals.php`, `APPROVAL_AUTHORITY_PROTECTED`).
- [x] Integrated uncommitted `FS-T13b Ready-to-Bill` engine/migrations/tests + added `APP_ENV=test` isolation guard in `config/config.php` (`1,645/1,645` checks PASS across 11 non-DB + 10 MariaDB 11.8.8 suites).

---

## Phase 2A — Zero-Float Cleanup, Fee Setup Verification & S0-2d Gateway Ledger — **COMPLETED**
- [x] Verified Fee Setup v2 alignment (`Academic`/`Non-Academic`, Mandatory only, Standard/One-Time, Admin-only `fee.activate`, zero auto-billing, `FS-UI-R1` 173/173 PASS).
- [x] Converted `ConvenienceFeeService.php` (0 diffs across 795,208 points), `FeeSetupService.php`, and `PayMongoService.php` to exact integer-centavo / `PaymentMoney` arithmetic.
- [x] Completed `S0-2d`: moved all 4 direct `payments` writes in `create-qr-payment.php` onto `PaymentLedgerPosting` and removed dead-code `InternalPendingPaymentService.php` (`12 suites / 1,204 checks PASS` incl. 5 native MariaDB 11.8.8 suites).

---

## Phase 2B — Close V-01 Completely (`S0-2e` / `S0-8`) & Remaining Float Audit — **COMPLETED (2026-12-20)**
- [x] **S0-2e / S0-8 (V-01 100% CLOSED):** Moved all 4 remaining direct `payments` writes inside frozen `modules/student-portal/api/` (`cancel-payment.php`, `check-payment-status.php`, `resume-payment.php`) onto `InProcessPaymentLedger::changePendingStatus` (`MARK_CANCELLED`, `MARK_EXPIRED_IF_DUE`, `MARK_EXPIRED_BY_ID`, `REPLACE_CHECKOUT_SESSION`).
- [x] Added permanent repo-wide static gate `tests/payment-s02e-v01-closed-regression.php` proving **zero PHP files outside `InProcessPaymentLedger.php`** execute direct `INSERT/UPDATE/DELETE` on `payments`.
- [x] Converted `PaymentValidationService.php` to exact integer centavos via `PaymentMoney` (eliminating legacy 1-centavo float-tolerance drift; `no-float` suite now `181/181 PASS`).
- [x] Verified **10 suites (970/970 checks PASS)** including `s02e-v01-closed` (13), `safe-error-pages` (41), `no-float` (181), and 4 MariaDB 11.8.8 suites (`ledger-contract` 71, `paymongo-webhook` 37, `cashier-walkin` 102, `concern-verify` 90).

---

## Phase 2C — Unified Bulk Billing Lifecycle + Complete `S0-3` (`V-10`) — **COMPLETED (2026-12-20)**
- [x] Wired **Accounting Manager (`accounting_manager`, OR-05)** run-level approval directly onto the canonical `ReadyBillingService` + `PublishedScheduleBillingWriter` engine via additive MariaDB migration `ready-billing-or05-{preflight,migration,validation,rollback}.sql`:
  - Full lifecycle: `DRAFT -> SUBMITTED -> RETURNED_FOR_CORRECTION -> RESUBMITTED -> APPROVED_PENDING_POSTING -> POSTED` (+ `EXPIRED` after 7 calendar days, `CANCELLED` with mandatory reason, `POSTING_FAILED`, and append-only `ready_billing_run_revisions`).
  - Configurable Registrar freshness check (`PAYMENT_REGISTRAR_FRESHNESS_HOURS`, default 24h; holds run with `REGISTRAR_DATA_STALE` if stale).
  - Automatic duplicate student exclusion report + exact integer-centavo financial summary & fee breakdown + incomplete Registrar/One-Time hold handling.
  - Frozen submission snapshot hash + individual returned assessment hold (`Returned` blocks approval/posting until Officer resolves & resubmits) + single-action Manager approval (`approve` / `approveAndPost`) + Supplemental Bulk Billing runs linked via `parent_run_id`.
- [x] Updated Accounting Officer (`student-billing-invoicing.php`, `billing-invoicing.js`) and Accounting Manager (`bulk-billing-approvals.php`, `accounting_manager/dashboard.php`) onto canonical `ready-to-bill.php` (`pms-ui`, `smsPopup`, exact `SMS2MoneyFormat` centavos).
- [x] Retired all legacy direct-billing write paths (`BillingService`, `FeeBillingWorkflow`, `ManagedStandardAssessmentWriter`, `ManagedBillingRunService`, `managed-assessment.php`, `managed-billing-runs.php` -> `409 LEGACY_BILLING_RETIRED`), locked by permanent gate `tests/payment-s03-v10-billing-closed-regression.php` — **`S0-3` (`V-10`) 100% CLOSED** and `ready-billing-api-render-regression.php` **121/121 PASS**.

---

## Phase 2D — OR-03 Atomic Adjustment Posting, Student Credit Ledger & As-Of Reporting — **COMPLETED (2026-12-20)**
- [x] Added additive MariaDB migration set `or03-ledger-credit-{preflight,migration,validation,rollback}.sql` + `or03-ledger-credit-schema-impact.md` (`billing_adjustments`, `billing_allocation_reversals`, `student_credit_ledger`, all protected by `BEFORE UPDATE`/`BEFORE DELETE` append-only triggers).
- [x] Upgraded `BillingCorrectionRequestService` to 100% `PaymentMoney` exact integer centavos, mandatory OR-03 evidence (`evidence_reference`, `evidence_file_ref`, `reason`), `source_module` (`BILLING`|`LEDGER`|`PAYMENT_CONCERN`), and atomic idempotent `postApprovedAdjustment()` + `decideAndPost()` (appending immutable Debit/Credit adjustments and transferring excess allocated payments atomically to `student_credit_ledger` without ever mutating original `billing_items` or `payment_allocations`).
- [x] Built `StudentCreditLedgerService` (`G-3` Payment & Ledger owned: separate from outstanding balances, never auto-expires, never auto-applied across bills, Maker-Checker enforced on applications/refunds, FIFO aging & unclaimed credit report) and `StudentBalanceReadModelService` (single exact-centavo balance read model across multi-term Student Account + Historical As-Of Reporting in `Asia/Manila`).
- [x] Wired `api/accounting/billing-corrections.php`, `api/accounting/financial-position-asof.php`, and Manager UI `billing-correction-approvals.js` (`SMS2MoneyFormat` + `smsPopup`). Verified 10 suites (**908/908 checks PASS**, incl. `or03-ledger-credit-asof` 47 on MariaDB 11.8.8, `or03-workflow` 21, and `no-float` 206).

---

## Phase 3A — School Sales Rebuild (Cash-Only, Flexible Catalog & Inventory Ledger) — **COMPLETED (2026-12-20)**
- [x] Added additive MariaDB 11.8.8 migration set `school-sales-inventory-closing-{preflight,migration,validation,rollback}.sql` + `school-sales-inventory-closing-schema-impact.md` (`school_sales_inventory`, append-only `school_sales_inventory_movements`, append-only `school_sales_return_inspections`, `school_sales_daily_closings`, and append-only `school_sales_closing_events` with 6 `BEFORE UPDATE`/`BEFORE DELETE` triggers).
- [x] Implemented `SchoolSalesCategoryManagementService` (`SS-BR-01` flexible non-hardcoded Category CRUD) and `SchoolSalesInventoryService` (`SS-BR-06` initial stock, stock-in, manual adjustment, damage/discrepancy report, atomic in-tx sale deduction, low-stock alerts, and `SS-BR-10` mandatory physical inspection before resellable `RETURN_RESTOCK`).
- [x] Upgraded `CashSaleService` to 100% exact integer-centavo `PaymentMoney` arithmetic, hard-blocked PayMongo/online/partial payments (`Cash-Only`, `SS-BR-07`), and integrated atomic inventory deduction inside the checkout transaction (`SS-BR-06`).
- [x] Implemented `SchoolSalesDailyClosingService` (`SS-BR-11` Daily Cash Closing `Expected = Opening + Cash Sales - Approved Refunds`, `Variance = Actual - Expected`, Cashier closing -> Accounting Officer independent verification -> Accounting Manager discrepancy escalation; `SS-BR-12` separated School Sales & Reconciliation reporting) + RBAC APIs (`school-sales-categories.php`, `school-sales-inventory.php`, `school-sales-daily-closing.php`, `school-sales-reports.php`). Verified 8 suites (**868/868 checks PASS**, incl. `school-sales-phase3a-rebuild` 42 on MariaDB 11.8.8, `cashier-sale-void` 66, and `no-float` 241).

---

## Phase 3B — Payment Concern Rebuild & Bank Reconciliation Integration
- [ ] Additive MariaDB 11.8.8 migration: 7 concern categories, staff availability (`Available`/`Busy`/`Offline` + Admin override + session-logout auto-offline), assignment history + Unassigned FIFO queue, 7 statuses, Allow+Flag duplicate HelloMoney links, 3-business-day SLA pause/resume tracking, 10 granular `payment_concern.*` permissions.
- [ ] Backend services: lowest-workload + FIFO automatic assignment, **Manual Scan Only** Google Vision OCR trigger/rerun, AUB CSV automatic matching + `Needs Manual Verification` + CSV-import retry notifications, stable internal bank transaction ID cross-module linkage (separate `Payment Concern` vs `Bank Reconciliation` ownership).
- [ ] Split Review Workspace UI + **Owner-Approved Option A Correction Boundary**:
  - `Apply to Billing` for unposted bank-verified payments (Officer/Staff with `payment_concern.verify`, no second-person approval, posts via `PaymentLedgerPosting` source `CONCERN`).
  - `Record Financial Correction` Modal for already-posted financial records (creates OR-03 request requiring `accounting_manager` approval).
- [ ] Automated tests covering all 20 required Payment Concern scenarios.

---

## Phase 4A — Microservices Stage 0 Boundary Decoupling (`S0-5` & `S0-6`)
- [ ] **`S0-6` (Close `V-09`):** Split `payment_gateway_settings` ownership into clean service-owned settings repositories/tables (`Payment Gateway` settings, `Evidence & OCR` settings, `Fee Policy` settings) with preflighted additive migration & backward-compatible read adapters.
- [ ] **`S0-5` (Close `V-08`, `V-12`):** Introduce per-service outbox pattern + durable CLI worker contract (`payment.posted`, `billing.notification_requested`, `evidence.ocr_requested`, and per-service audit event outbox consumed by Audit & Operations) so Notification and OCR can run asynchronously without holding browser requests.
- [ ] Add dependency-aware `/health.php` readiness checks (DB connectivity + service identity) alongside existing liveness contract.

---

## Phase 4B — Strangler API Gateway (`/api/v1` & `/internal/v1`) + `S0-7` Auth (`S0-4`)
- [ ] Wire `ServiceRequestAuthentication.php` (`S0-7`: HMAC-SHA256 signature, `X-Client-Id`, `X-Timestamp`, `Idempotency-Key`, `X-Correlation-Id`, delegated `X-Student-Ref`) as reusable middleware for all `/api/v1` and `/internal/v1` routes.
- [ ] Implement `/api/v1` external REST endpoints (one owning service per path, Strangler Gateway route table):
  - **Student Portal (`/api/v1/me/...`, scope `student:self`):** `GET /billing`, `GET /billing/{term}/soa`, `GET /payments`, `POST /payment-intents`, `POST /payment-intents/{ref}/cancel`, `POST /payment-intents/{ref}/resume`, `POST /payment-concerns`, `GET /payment-concerns`.
  - **Registrar (`/api/v1/registrar/...` + outbound adapter):** Canonical student profile sync, program/year-level codes, official eligibility & 24h freshness cutoff.
  - **Enrollment (`/api/v1/enrollment/payment-step-events`, scope `enrollment:events:write`):** Intake to Ready-to-Bill + outbound `payment.posted` completion callback.
  - **SMS2 Core (`/api/v1/notifications`, scope `notifications:read`):** Closes `V-07` (Core stops opening a direct Payment DB connection!).
- [ ] Implement `/internal/v1` HTTP adapters mirroring in-process PHP interfaces (`PublishedFeeScheduleReader`, `TermActivityReader`, `TermCloseBlockerReader`, `PaymentLedgerPosting`, school-sales catalog read) so extracted services pass the exact same contract tests.
- [ ] Publish **Cross-Group REST Integration Handoff Guide** (OpenAPI / cURL / HMAC signing examples / error codes) so other capstone groups can integrate immediately in January.

---

## Phase 5 — Low-Risk Microservice Extraction Packages & Security Hardening
- [ ] **Extraction Package 1 — Notification Service (`services/notification/`):** Subdirectory app with own `Dockerfile`, `/health.php`, SMTP adapter (decoupled from Core `includes/mail.php`), outbox consumer, and `/api/v1/notifications` route. Rollback = gateway route back to in-process.
- [ ] **Extraction Package 2 — OCR Worker Service (`services/ocr-worker/`):** Subdirectory app consuming `evidence.ocr_requested` (Manual Scan Only trigger), reading receipts from Payment DB (`payment_receipt_files`), writing `ocr_*`, respecting `OcrUsageGuardService`. Rollback = route back to in-process `ReceiptOcrProcessor`.
- [ ] **Extraction Package 3 — Fee Catalogue & Policy Service (`services/fee-catalogue/`):** Subdirectory app exposing `/internal/v1/terms/{id}/published-fee-schedule` and school-sales catalog read API, verified by running `FS-T4..FS-T11` suites against BOTH in-process and HTTP implementations.
- [ ] **Security Hardening:** Close RB-7 audit-denial logging gaps (managed bulk billing & MIS self-role-assign denials), harden CSP (`'unsafe-inline'` remediation), verify CSRF/rate-limits/safe errors across all portals, and enforce least-privilege DB user split (`D-4` deploy vs runtime user scripts).

---

## Phase 6 — Full MariaDB 11.8.8 UAT, Production Parity (`G0`) & Merge-to-`main` Readiness
- [ ] Run complete PHP regression + concurrency stress suites (`innodb_snapshot_isolation = ON`) on BOTH MariaDB 11.8.8 and MariaDB 10.4.32.
- [ ] Execute 6-role end-to-end UAT (MIS Admin, Accounting Admin, Accounting Manager, Accounting Officer, Cashier, Student `/api/v1`) covering Fee Setup -> Bulk Billing -> Manager Approval -> Cashier Walk-in & PayMongo QR Ph -> Payment Concern Manual OCR + AUB Match + OR-03 Correction -> School Sales Cash Checkout + Void + Daily Cash Closing -> As-Of Reports -> External `/api/v1` Calls.
- [ ] Confirm remaining HostForge answers (`Q-2` second app, `Q-6` worker, `Q-11` PHP 8.2 vs 8.4 `Dockerfile`, `Q-12` DB instance map) and run read-only production schema/trigger parity check (`G0-08`/`G0-09`).
- [ ] Produce ordered production migration + full pre-migration backup (`@@log_bin = 0`) + rollback runbook (`G0-16`) and request explicit owner approval before merging `full-fcking-rebuild-deadline-before-january` into `main`.

---

# 3. Priority Triage Before January 1

| Priority | Must Ship Before Jan 1 | Can Activate Post-Integration on HostForge |
|---|---|---|
| **P0 (Must-Ship)** | Phases 1–4B complete: all 6 roles, zero-float core, all 4 finalized business specs (Billing, Fee Setup, School Sales, Payment Concern Option A), `S0-1..S0-8` complete (zero `V-01`/`V-04`/`V-07`/`V-09`/`V-10` violations), `/api/v1` S0-7 HMAC contracts + Cross-Group Handoff Guide, and Phase 6 UAT green. | Deploying the Phase 5 `services/*` subdirectory containers as separate HostForge apps (if HostForge `Q-2`/`Q-6` takes extra time, all services run cleanly behind the Strangler Gateway in the single container and switch routes zero-downtime once `Q-2`/`Q-6` are confirmed). |
| **External Blockers** | Live Registrar/Enrollment/Student Portal group wiring (our `/api/v1` endpoints + mock contract tests ship ready-to-wire). | Per-unit tuition `FS-T16` (waits on Curriculum Dept live units contract) & Departmental Fees billing (`DEP-2..4`). |
