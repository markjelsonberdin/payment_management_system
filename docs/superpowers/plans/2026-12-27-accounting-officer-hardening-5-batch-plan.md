# Accounting Officer Portal Production Hardening — Five-Batch Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use `superpowers:subagent-driven-development` (recommended) or `superpowers:executing-plans` to implement this plan strictly one stacked batch at a time. Steps use checkbox (`- [ ]`) syntax for tracking. **DO NOT execute any code changes until the user explicitly approves this plan.**

**Goal:** Close all 5 Critical (P0), 7 actionable High (P1), and 10 Medium (P2) security, financial-integrity, Phase 3B/3C workflow, and UX/dark-mode defects across the Accounting Officer Portal while preserving existing financial records, Registrar fail-closed stubs, and protected layout files.

**Architecture:** Five strictly ordered, stacked feature branches (`Batch 1` → `Batch 5`) off `main` (`79f12685`), each carrying its own TDD live MariaDB 11.8.8 regression suite registered in `scripts/run-phase-gate.php` and gated by an independent per-batch reviewer, followed by a final adversarial whole-branch review and release gate.

**Tech Stack:** PHP 8.2/8.4 (`PDO`, strict types, `PaymentMoney` / `LedgerMoney` integer centavos), MariaDB 11.8.8 (`--innodb-snapshot-isolation=ON`, `Asia/Manila +08:00`), Vanilla ES6 JS (`smsPopup`, Bootstrap 5, Chart.js), Native CSS (`--sms-*`, `--ap-*`, Tabler Icons).

**Spec:** `docs/superpowers/specs/2026-12-27-accounting-officer-hardening-design.md`

## Global Constraints

- **Protected files untouched:** NEVER modify `includes/sidebar.php`, `includes/header.php`, `includes/footer.php`, `includes/authentication.php`, `includes/scripts.php`, `includes/layout-start.php`, `includes/layout-end.php`, `config/config.php`, or `modules/payment/pages/mis_admin/*`.
- **Registrar fail-closed preserved:** Do NOT bypass `ProductionBillingStudentContextProvider` or `ProductionReadyBillingCohortProvider`.
- **Zero floats & zero destructive DDL:** No `(float)` / `floatval()` casts in modified PHP; no `DROP`/`TRUNCATE`/`DELETE`; zero new tables needed.
- **No scholarship/discount workflows:** Remove legacy `Less Discount` UI and stale `payment.discount` seed; never add discount features.
- **Untracked & branch hygiene:** Never stage `docs/qa/*`, never touch `feat/registrar-only-and-crad-api`, never push/merge to `origin/main` without final explicit approval.
- **MariaDB 11.8.8 test toolchain:** PHP `D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe`, MariaDB `D:\Payment-Rebuild-Lab\server\mariadb-11.8.8-winx64\bin\{mysqld.exe,mariadb.exe,mariadb-admin.exe}`, ini `D:\Payment-Rebuild-Lab\config\mariadb-11.8.8.ini` (port `3307`, user `root`, blank pass; always shut down `mysqld.exe` in `finally`).

## Batch Dependency Graph

```text
main (79f12685)
 └─ Batch 1: P0 Security & RBAC Isolation (feat/officer-batch-1-rbac-security)
     └─ Batch 2: P0 Broken Flows & SOA Balance Integrity (feat/officer-batch-2-soa-credits)
         └─ Batch 3: P1 Payment Concern Phase 3B Unification (feat/officer-batch-3-concerns-3b)
             └─ Batch 4: P1 Bank Recon, Reporting & D-4 Grants (feat/officer-batch-4-recon-grants)
                 └─ Batch 5: P2 Dashboard, Deep-Links, Zero-Float & Dark Mode (feat/officer-batch-5-dashboard-polish)
                     └─ Final Whole-Branch Review & Release Gate -> User Sign-Off -> Merge to main
```

---

## Batch 1 — P0 Security & RBAC Isolation

**Stacked Branch:** `feat/officer-batch-1-rbac-security` (branched from `main`)  
**Dependencies:** None (base `main` @ `79f12685`)  
**Acceptance Criteria:**
- `POST published-schedule-billing.php` with `scope='student'` succeeds for `accounting_officer` (legitimate individual billing preserved).
- `POST published-schedule-billing.php` with `scope='group'` or `scope='term'` returns `409 USE_OR05_READY_TO_BILL_FOR_BULK` for ALL roles (including `accounting_officer`), enforcing the OR-05 Manager approval gate in `ready-to-bill.php`.
- `POST payment-concern-workspace.php` with `action='confirm_bank_checked_no_match'` returns `403 FORBIDDEN` for read-only `accounting_manager`, and succeeds for authorized `accounting_officer`.
- `POST school-sales-daily-closing.php` with `action='verify_closing'` requires `payment.reconciliation.process` (rejects view-only `payment.reconciliation.view` with `403 FORBIDDEN`).

### Task 1.1: Lock `published-schedule-billing.php` to Individual Scope (`P0-1`)
**Files:**
- Modify: `modules/payment/api/accounting/published-schedule-billing.php:20-45`
- Modify: `tests/helpers/published-billing-api-checks.php:48-75`
- Create: `tests/phase16a-accounting-officer-batch1-mariadb-regression.php`

**Interfaces:**
- Public HTTP `published-schedule-billing.php` accepts ONLY `scope === 'student'`. Non-student scopes return `409` JSON `{ ok: false, error: 'USE_OR05_READY_TO_BILL_FOR_BULK', message: 'Bulk billing must be submitted through OR-05 Ready-to-Bill for Accounting Manager approval.' }` AFTER authentication/CSRF check (unauthenticated/unauthorized roles still receive `403`).
- `PublishedScheduleBillingWriter::run()` remains intact internally for `ReadyBillingService` and unit tests.

- [ ] **Step 1 (RED):** Write failing test in `tests/phase16a-accounting-officer-batch1-mariadb-regression.php` asserting `published-schedule-billing.php` rejects `scope='group'` and `scope='term'` with `409 USE_OR05_READY_TO_BILL_FOR_BULK` for `accounting_officer`, while allowing `scope='student'`.
- [ ] **Step 2 (GREEN):** Update `modules/payment/api/accounting/published-schedule-billing.php`:
  ```php
  $scope = (string) ($input['scope'] ?? 'student');
  if ($scope !== 'student') {
      if (!paymentEffectivePermission(getCurrentUserRoleKey(), 'billing.bulk.process')) {
          smsLogAccessDenied('Published schedule billing ' . $scope);
          publishedBillingRespond(['ok' => false, 'error' => 'FORBIDDEN', 'message' => 'You are not authorized to bill students.'], 403, $correlationId);
      }
      smsLogAccessDenied('Published schedule billing bulk bypass blocked: ' . $scope);
      publishedBillingRespond([
          'ok' => false,
          'error' => 'USE_OR05_READY_TO_BILL_FOR_BULK',
          'message' => 'Bulk billing must be submitted through OR-05 Ready-to-Bill for Accounting Manager approval.',
      ], 409, $correlationId);
  }
  $permission = 'billing.individual.process';
  ```
- [ ] **Step 3:** Update `tests/helpers/published-billing-api-checks.php:69` to assert `accounting_officer` posting `scope='group'` receives `409 USE_OR05_READY_TO_BILL_FOR_BULK` (while unauthorized roles still receive `403` and `scope='student'` still passes `200`).

### Task 1.2: Close Manager Concern Write Leak (`P0-2`) & Daily Closing Read-Only Write Guard (`P1-6`)
**Files:**
- Modify: `modules/payment/api/accounting/payment-concern-workspace.php:170-180`
- Modify: `modules/payment/api/cashier/school-sales-daily-closing.php:64-70`
- Modify: `tests/phase16a-accounting-officer-batch1-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php` (register `phase16a`)

- [ ] **Step 1 (RED):** Add tests in `phase16a` verifying:
  - `accounting_manager` cannot pass `pcwRequireCapability` for `confirm_bank_checked_no_match` (only `'payment_concern.bank_link'` / `'payment.concern.verify'`).
  - A role with `payment.reconciliation.view` but WITHOUT `payment.reconciliation.process` is denied `verify_closing` on `school-sales-daily-closing.php`.
- [ ] **Step 2 (GREEN):**
  - `payment-concern-workspace.php:171`: change `pcwRequireCapability('payment_concern.bank_link', 'payment.concern.review');` → `pcwRequireCapability('payment_concern.bank_link', 'payment.concern.verify');`
  - `school-sales-daily-closing.php:66`: change `!paymentEffectivePermission($role, 'payment.reconciliation.view')` → `!paymentEffectivePermission($role, 'payment.reconciliation.process')`
- [ ] **Step 3 (Verify):** Run `php -l`, `tests/billing-published-schedule-writer-mariadb-regression.php` (with `php-cgi`), `tests/phase16a-accounting-officer-batch1-mariadb-regression.php`, and full Unified CI Gate (`--with-mariadb`) -> **44 PASSED, 0 SKIPPED, 0 FAILED**.
- [ ] **Step 4 (Commit & Independent Review):** Commit `fix(officer): enforce OR-05 bulk approval gate and close concern/closing RBAC leaks (Batch 1)` and run Batch 1 independent reviewer.

---

## Batch 2 — P0 Broken Flows & Authoritative SOA Balance Integrity

**Stacked Branch:** `feat/officer-batch-2-soa-credits` (stacked on Batch 1)  
**Dependencies:** Batch 1 approved  
**Acceptance Criteria:**
- `view-soa.php` and `BillingService::getBillingData()` compute ALL totals and per-item balances via `StudentBalanceReadModelService::billingSummary()` (zero `(float)` casts, zero `Less Discount` UI).
- Submitting OR-03 on `view-soa.php` sends `evidence_reference`, `evidence_file_ref`, and allows `requested_amount >= 0.00` (succeeds end-to-end).
- `student-credit-requests.php` notifies Officer on Manager decision and Manager on Cashier refund execution with exact `(int $recipientUserId, string $eventKey, ...)` arg order.
- `officer-student-credits.js` renders `"Submit to Manager"` via `actionLabel` (never `"undefined"`) and reuses a stable idempotency key per form submission.

### Task 2.1: Hydrate `BillingService` & `view-soa.php` via `StudentBalanceReadModelService` (`P0-5`) + Fix OR-03 Form (`P0-3`)
**Files:**
- Modify: `modules/payment/includes/BillingService.php:1-80`
- Modify: `modules/payment/pages/accounting/view-soa.php:45-185`
- Modify: `modules/payment/assets/js/billing-correction-request.js:1-60`

**Interfaces:**
- `BillingService::getBillingData(int $billingId): ?array` returns `['billing' => ..., 'items' => ..., 'summary' => $readModelSummary, 'student_credit' => $creditSummary]` hydrated from `StudentBalanceReadModelService::billingSummary($billingId)` and `StudentCreditLedgerService::studentCreditBalance($studentId)`.
- `view-soa.php` formats every currency value with `PaymentMoney::formatPeso(...)`, removes `Less Discount`, renders Original Assessed, Posted OR-03 Adjustments, Effective Total, Net Verified Payments, Student Credit Applied, Outstanding Balance, and separate Available Student Credit banner when `> 0`.
- `view-soa.php` OR-03 form adds required inputs `#or03EvidenceReference` (`maxlength="120"`) and `#or03EvidenceFileRef` (`maxlength="255"`), sets `#or03RequestedAmount` `min="0.00"`, updates stale copy at line 154, and `billing-correction-request.js` validates and posts both fields.

- [ ] **Step 1 (RED):** Write live MariaDB reconciliation test in `tests/phase16b-accounting-officer-batch2-mariadb-regression.php` covering Spec §4.3 (full `₱0.00` reversal, credit-pool deposit, G-3 credit application, `BillingService` == `StudentBalanceReadModelService`, zero `Less Discount`, zero `(float)` in `view-soa.php`).
- [ ] **Step 2 (GREEN):** Implement `BillingService.php`, `view-soa.php`, and `billing-correction-request.js` (bump `?v=2` in `view-soa.php`).

### Task 2.2: Fix Swapped Notification Args (`P0-4`) & Student Credit Confirm Button (`P1-7`)
**Files:**
- Modify: `modules/payment/api/accounting/student-credit-requests.php:260-275, 300-315`
- Modify: `modules/payment/assets/js/officer-student-credits.js:185-225`
- Modify: `modules/payment/pages/accounting/student-billing-invoicing.php` (bump `officer-student-credits.js?v=2`)
- Create: `tests/phase16b-accounting-officer-batch2-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php` (register `phase16b`)

- [ ] **Step 1 (RED):** Add live MariaDB test in `phase16b` asserting `decide` writes a real `payment_notifications` row for `$requesterId` and `execute_refund` writes a real row for `$approverId`, plus static check for `actionLabel:` in `officer-student-credits.js`.
- [ ] **Step 2 (GREEN):**
  - Swap args 1 & 2 at `student-credit-requests.php:264-265` (`$requesterId, "staff-credit-decision:{$reqId}:{$data['status']}"`) and `:304-305` (`$approverId, "mgr-credit-refund-exec:{$reqId}"`).
  - Change `confirmText: 'Submit to Manager'` → `actionLabel: 'Submit to Manager'` in `officer-student-credits.js:195`, and generate a stable per-form-edit idempotency key instead of `Date.now()` per click.
- [ ] **Step 3 (Verify):** Run `php -l`, `tests/phase13c-student-credit-workflow-mariadb-regression.php`, `tests/phase16b-accounting-officer-batch2-mariadb-regression.php`, and full Unified CI Gate (`--with-mariadb`) -> **45 PASSED, 0 SKIPPED, 0 FAILED**.
- [ ] **Step 4 (Commit & Independent Review):** Commit `fix(officer): wire SOA to StudentBalanceReadModelService, fix OR-03 form, G-3 notifications & confirm button (Batch 2)` and run Batch 2 independent reviewer.

---

## Batch 3 — P1 Payment Concern Phase 3B Unification

**Stacked Branch:** `feat/officer-batch-3-concerns-3b` (stacked on Batch 2)  
**Dependencies:** Batch 2 approved  
**Acceptance Criteria:**
- Legacy `PaymentConcernService::verifyConcern()` POST block removed from `payment-concern-portal.php`; all Officer mutations execute via `api/accounting/payment-concern-workspace.php`.
- OCR columns NEVER pre-populate `verified_amount`, `verified_reference`, `verified_channel`, or `verified_date`.
- All Phase 3B actions (`set_availability`, `request_information`, `mark_waiting_bank`, `confirm_bank_checked_no_match`, `evaluate_bank_match`, `bank_search`, `link_bank_transaction`, `record_verified_details`, `billing_preview`, `apply_to_billing`, `initiate_financial_correction`, `reassign`, `escalate`, `resolve`, `reject`, `reopen`) are wired in `payment-concern-workspace.js` respecting Officer granular capabilities (and hidden for read-only Manager).
- Concern-originated OR-03 calls `PaymentNotificationService::notifyAccountingManagers()` (**P1-3**).
- Unbounded `SELECT * FROM billing` removed from `payment-concern-portal.php:82` (replaced by lazy `billing_preview`); `$activePage = 'accounting/payment-concern-portal'`; KPI 2 & KPI 3 disjoint (no double-counting); availability badge hydrated from live `GET ?action=availability`; OR-03 modal uses student billing-item picker + auto-attached receipt ref; `view-receipt.php?download=1` sends `Content-Disposition: attachment`; all 9 `(float)` casts replaced with `PaymentMoney::formatPeso()`; badge `bg-warning text-dark` / `bg-info text-dark` replaced with semantic soft pills.

### Task 3.1: Backend Notifications (`P1-3`) & Receipt Download Header
**Files:**
- Modify: `modules/payment/api/accounting/payment-concern-workspace.php:225-245`
- Modify: `modules/payment/api/view-receipt.php:45-60`

- [ ] **Step 1 (RED):** Add live MariaDB test in `tests/phase16c-accounting-officer-batch3-mariadb-regression.php` asserting `initiate_financial_correction` inserts a `payment_notifications` row for active `accounting_manager` users targeting `/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections`.
- [ ] **Step 2 (GREEN):** Call `(new PaymentNotificationService($pdo))->notifyAccountingManagers(...)` non-fatally after `initiatePostedFinancialCorrection()` in `payment-concern-workspace.php`; honor `($_GET['download'] ?? '') === '1'` with `Content-Disposition: attachment` in `view-receipt.php`.

### Task 3.2: Unify `payment-concern-portal.php` & `payment-concern-workspace.js` onto Phase 3B
**Files:**
- Modify: `modules/payment/pages/accounting/payment-concern-portal.php`
- Modify: `modules/payment/assets/js/payment-concern-workspace.js`
- Create: `tests/phase16c-accounting-officer-batch3-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php` (register `phase16c`)

- [ ] **Step 1 (RED):** Add assertions in `phase16c`:
  - Zero `verifyConcern(` calls and zero OCR pre-fill (`$row['extracted_amount']`/`$row['ocr_ref']` inside `verified_*` input `value=`) in `payment-concern-portal.php`.
  - Zero unbounded `SELECT ... FROM billing` in `payment-concern-portal.php`, `$activePage = 'accounting/payment-concern-portal'`, zero `(float)` casts.
  - All 12 Phase 3B actions wired in `payment-concern-workspace.js`, zero `bg-warning text-dark` / `bg-info text-dark`, and `$isManagerReadOnly` isolation preserved (compatible with `phase11c` & `phase11e`!).
- [ ] **Step 2 (GREEN):** Implement clean Phase 3B Officer review modal sections (Workflow Controls, AUB Bank Search & Link, Verified Details Form, Lazy `billing_preview` + Apply-to-Billing, OR-03 Item Picker + Auto-Attached Receipt Ref, Reassign/Escalate, Resolve/Reject/Reopen) + live availability hydration + disjoint KPI counts (`Waiting for Bank Verification` vs other `On Hold`). Bump `payment-concern-workspace.js?v=4`.
- [ ] **Step 3 (Verify):** Run `php -l`, `node --check modules/payment/assets/js/payment-concern-workspace.js`, `tests/phase7-payment-concern-service-mariadb-regression.php`, `tests/phase11c-accounting-officer-ui-regression.php`, `tests/phase11e-cross-portal-ui-regression.php`, `tests/phase16c-accounting-officer-batch3-mariadb-regression.php`, and full Unified CI Gate (`--with-mariadb`) -> **46 PASSED, 0 SKIPPED, 0 FAILED**.
- [ ] **Step 4 (Commit & Independent Review):** Commit `feat(officer): unify Payment Concern UI onto Phase 3B workflow, remove OCR pre-fill, notify managers on OR-03 (Batch 3)` and run Batch 3 independent reviewer.

---

## Batch 4 — P1 Bank Reconciliation, Reporting Alignment & D-4 Grants

**Stacked Branch:** `feat/officer-batch-4-recon-grants` (stacked on Batch 3)  
**Dependencies:** Batch 3 approved  
**Acceptance Criteria:**
- `AccountingReportingPageService.php:67` recognizes Phase 3C `bank_statements.status IN ('Processed','In Progress','Completed','Reopened')` so matched AUB concerns classify as `'Bank Transfer'` (zero false `'Unclassified'`).
- `bank-reconciliation.php` & `bank-reconciliation-workspace.js` render full pagination controls (`Previous` / `Next` / page indicator from `data.total`), wire `evaluate_row` + `investigate_exception`, compute exact centavo discrepancy on manual payment search, and enforce granular capability flags (`canProcess`, `canUnlink`, `canMarkNotApplicable`, `canComplete`, `canReopen`) so view-only users see zero active mutation buttons.
- `d4-ten-service-db-users.sql` grants `INSERT ON payment_db.payment_notifications` to `svc_financial_core` (verified live on MariaDB 11.8.8 without weakening V-01); `payment_accounting_officer_grants.sql` removes stale `payment.discount`.

### Task 4.1: Fix Phase 3C Reporting Status (`P1-2`), D-4 Grants (`P1-4`), & Stale Discount Seed
**Files:**
- Modify: `modules/payment/includes/AccountingReportingPageService.php:64-78`
- Modify: `database/migrations/d4-ten-service-db-users.sql:110-120`
- Modify: `modules/payment/database/migrations/payment_accounting_officer_grants.sql:1-25`

- [ ] **Step 1 (RED):** Write live MariaDB test in `tests/phase16d-accounting-officer-batch4-mariadb-regression.php`:
  - Seed a Phase 3C AUB statement (`status = 'Completed'` and `'In Progress'`) matched to a verified Payment Concern payment → assert `AccountingReportingPageService` classifies it as `'Bank Transfer'` (NOT `'Unclassified'`).
  - Connect as disposable MariaDB `svc_financial_core` user → assert `INSERT INTO payment_notifications` succeeds while `UPDATE fees` remains denied (`1142`).
  - Assert `payment_accounting_officer_grants.sql` contains zero `'payment.discount'`.
- [ ] **Step 2 (GREEN):** Apply the 3 targeted edits cleanly.

### Task 4.2: Bank Reconciliation Pagination, Investigation UI & Granular Capability Gating (`P1-8`)
**Files:**
- Modify: `modules/payment/pages/accounting/bank-reconciliation.php`
- Modify: `modules/payment/assets/js/bank-reconciliation-workspace.js`
- Create: `tests/phase16d-accounting-officer-batch4-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php` (register `phase16d`)

- [ ] **Step 1 (RED):** Add static & contract checks in `phase16d` asserting pagination controls (`brPagePrev`/`brPageNext`/`brPageInfo`), `evaluate_row` & `investigate_exception` handlers, centavo discrepancy calculation on manual search matches, and granular `canProcess`/`canUnlink`/`canMarkNotApplicable` flags in `window.SMS2_BANK_RECON`.
- [ ] **Step 2 (GREEN):** Implement pagination bar, `Evaluate Row` + `Log Exception Investigation` modal controls, centavo discrepancy detection, and granular capability guards in `bank-reconciliation.php` & `bank-reconciliation-workspace.js` (bump `?v=5`).
- [ ] **Step 3 (Verify):** Run `php -l`, `node --check modules/payment/assets/js/bank-reconciliation-workspace.js`, `tests/phase1-d4-grants-and-compose-regression.php`, `tests/phase8-bank-reconciliation-service-mariadb-regression.php`, `tests/phase16d-accounting-officer-batch4-mariadb-regression.php`, and full Unified CI Gate (`--with-mariadb`) -> **47 PASSED, 0 SKIPPED, 0 FAILED**.
- [ ] **Step 4 (Commit & Independent Review):** Commit `fix(officer): align Phase 3C bank reporting, add recon pagination/investigation UI, and fix D-4 grants (Batch 4)` and run Batch 4 independent reviewer.

---

## Batch 5 — P2 Dashboard Accuracy, Deep-Links, Zero-Float & Dark-Mode/Print Polish

**Stacked Branch:** `feat/officer-batch-5-dashboard-polish` (stacked on Batch 4)  
**Dependencies:** Batch 4 approved  
**Acceptance Criteria:**
- Dashboard → Billing deep-links (`?tab=bulk&run_id=...&bulk_status=APPROVED_PENDING_POSTING|POSTING_FAILED|RETURNED_FOR_CORRECTION`) auto-select the Bulk tab, filter status, and focus the run in `billing-invoicing.js`; bell notifications from `ready-to-bill.php` and `billing-corrections.php` deep-link to exact `run_id` / `view-soa.php?id=`.
- Officer Dashboard prioritizes the `OPEN` academic term on initial load (no hardcoded `semester=1st` override), computes Individual vs Bulk assessment trends from canonical `billing` rows for the selected term, unifies `attention()` open concern counts with `kpis()`, and displays `"Summer Term"` cleanly (also fixed in `billing-invoicing.js`).
- `search-student.php` scopes `existing_billing_id` strictly to the current `OPEN` `academic_term_id`.
- Zero `(float)` casts remain in `export-history.php` and `AccountingReportingPageService.php` (using `PaymentMoney`).
- `view-soa.php` fixes its 404 breadcrumb, removes the stray comment (`// ETO YUNG NAWAWALA BRO!`), eliminates all 14 light-only classes, and adds clean `@media print` styling.
- `payment-history-ledger-system.php` eliminates light-only `bg-white`/`bg-light`/`text-dark`/`btn-light` and FontAwesome `fas fa-sort*` icons (`ti ti-arrows-sort` / `ti-sort-ascending` / `ti-sort-descending`).
- `accounting-officer-dashboard.js` reads live CSS custom properties (`--ap-ink-muted`, `--ap-border`) for dark-mode-legible Chart.js ticks & gridlines.

### Task 5.1: Dashboard Metrics, Open-Term Filtering & Deep-Links
**Files:**
- Modify: `modules/payment/includes/AccountingOfficerDashboardService.php`
- Modify: `modules/payment/pages/accounting/dashboard-integrated.php`
- Modify: `modules/payment/assets/js/accounting-officer-dashboard.js`
- Modify: `modules/payment/assets/js/billing-invoicing.js`
- Modify: `modules/payment/api/search-student.php:25-45`
- Modify: `modules/payment/api/accounting/ready-to-bill.php` *(notif URL deep-link)*
- Modify: `modules/payment/api/accounting/billing-corrections.php` *(notif URL deep-link)*

- [ ] **Step 1 (RED):** Write live MariaDB tests in `tests/phase16e-accounting-officer-batch5-mariadb-regression.php` verifying:
  - `AccountingOfficerDashboardService` selects the `OPEN` term by default, returns non-zero Individual trend counts from canonical `billing` rows, and matches `attention()` concern counts with `kpis()`.
  - `search-student.php` returns `existing_billing_id = null` when a student only has a prior-term billing (and returns the open-term `billing_id` when billed in the open term).
- [ ] **Step 2 (GREEN):** Implement backend service fixes + frontend `URLSearchParams` deep-link handling, OR-05 status params, `"Summer Term"` label fix, and dark-mode Chart.js color reading.

### Task 5.2: Zero-Float Cleanup, SOA Dark Mode / Print CSS & Ledger Icon/Theme Parity
**Files:**
- Modify: `modules/payment/api/export-history.php:55-90`
- Modify: `modules/payment/includes/AccountingReportingPageService.php:70-135`
- Modify: `modules/payment/pages/accounting/view-soa.php`
- Modify: `modules/payment/pages/accounting/payment-history-ledger-system.php`
- Modify: `modules/payment/pages/accounting/student-billing-invoicing.php` *(bump `billing-invoicing.js` cache-buster)*
- Create: `tests/phase16e-accounting-officer-batch5-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php` (register `phase16e`)

- [ ] **Step 1 (RED):** Add static assertions in `phase16e` asserting zero `(float)` casts in `export-history.php`, `AccountingReportingPageService.php`, `view-soa.php`, `payment-concern-portal.php`; zero light-only `bg-white`/`bg-light`/`text-dark`/`btn-light`/`table-light` and zero `fas ` icons in `view-soa.php` & `payment-history-ledger-system.php`; `@media print` and fixed breadcrumb in `view-soa.php`; zero stray comment `ETO YUNG NAWAWALA BRO!`.
- [ ] **Step 2 (GREEN):** Implement all cleanups and bump asset cache-busters.
- [ ] **Step 3 (Verify):** Run `php -l`, `node --check` on all modified JS, `tests/phase11a-e`, `tests/phase16e-accounting-officer-batch5-mariadb-regression.php`, and full Unified CI Gate (`--with-mariadb`) -> **48 PASSED, 0 SKIPPED, 0 FAILED**.
- [ ] **Step 4 (Commit & Independent Review):** Commit `fix(officer): fix dashboard metrics, deep-links, open-term SOA lookup, zero-float & dark-mode/print polish (Batch 5)` and run Batch 5 independent reviewer.

---

## Final Release Gate (Post-Batch 5 — Before Any Merge to `main`)

- [ ] **Step 1:** Run full **48-suite live MariaDB 11.8.8 Unified CI Gate** (`scripts/run-phase-gate.php --with-mariadb`) + `tests/billing-published-schedule-writer-mariadb-regression.php` (`php-cgi` enabled) -> `48 PASSED, 0 SKIPPED, 0 FAILED` + `172/172 PASS`.
- [ ] **Step 2:** Verify protected-files diff (`main..HEAD`) = zero unauthorized files, and zero `(float)` / `floatval()` casts across all changed production PHP files.
- [ ] **Step 3:** Dispatch **Independent Adversarial Whole-Branch Code Reviewer** (`pro` model) over `main..HEAD`; resolve any Critical/Important findings with 1 fix wave + 1 scoped re-review until verdict is `APPROVED`.
- [ ] **Step 4:** Present final release sign-off package via `finishing-a-development-branch` and WAIT for explicit user approval before merging `--no-ff` into `main`, re-verifying 48/48 on merged `main`, and pushing to `origin/main`.
