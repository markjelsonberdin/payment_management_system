# Student Credit Application & Refund Workflow (G-3) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver end-to-end Maker-Checker request, Manager approval, execution, notifications, and cross-portal UIs for Student Credit Applications (`CREDIT_APPLICATION`, Accounting Officer -> Accounting Manager) and Student Credit Refunds (`CREDIT_REFUND`, Cashier -> Accounting Manager -> Cashier) built atop `student_credit_ledger` (`G-3`).

**Architecture:** Adds one additive queue table `student_credit_requests` in `payment_db` (preserving all existing tables, triggers, and S0-3/V-01 boundaries), a float-free centavo service `StudentCreditRequestService` delegating final ledger entries to `StudentCreditLedgerService`, one RBAC-enforced cross-portal REST endpoint `modules/payment/api/accounting/student-credit-requests.php`, and native UI integrations across Manager (`accounting_manager/dashboard.php`), Officer (`accounting/student-billing-invoicing.php`), and Cashier (`cashier/school-sale-void-requests.php`) with zero modifications to protected shared layout files (`sidebar.php`, `header.php`, `footer.php`, `authentication.php`).

**Tech Stack:** PHP 8.2, MariaDB 11.8.8, Bootstrap 5, Vanilla ES6 JS, `PaymentMoney` (64-bit integer centavos), `SMS2MoneyFormat` (`BigInt` centavos), `smsPopup`, `PaymentNotificationService`.

**Spec:** Approved design in conversation `39340ea4-cfd7-4869-8c92-307ff7506638` (2026-12-26) and canonical rules in `docs/specs/sms2-billing-process.md` (§19 & §21).

## Global Constraints

- PHP CLI: `D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe`
- MariaDB 11.8.8: `D:\Payment-Rebuild-Lab\server\mariadb-11.8.8-winx64\bin\{mysqld.exe,mariadb.exe,mariadb-admin.exe}` with `D:\Payment-Rebuild-Lab\config\mariadb-11.8.8.ini` (port `3307`)
- Do NOT touch `includes/sidebar.php`, `includes/header.php`, `includes/footer.php`, `includes/authentication.php`, `includes/scripts.php`, or `modules/payment/pages/mis_admin/*`
- Zero floating-point arithmetic (`(float)`, `floatval`, `parseFloat`, `Number` for money) in all new PHP and JS files
- Graceful degradation via `tableExists('student_credit_requests')` until `stage_c_student_credit_requests_additive.sql` is imported on Production
- Strict Maker-Checker enforcement (`reviewed_by <> requested_by`; for refunds, `executed_by <> reviewed_by`) and over-commitment protection (`available_credit - pending/approved reservations`)
- Never stage or commit `docs/qa/*`

---

### Task 1: Schema, Additive Production Migration, and `StudentCreditRequestService`

**Files:**
- Create: `database/migrations/phase13/stage_c_student_credit_requests_additive.sql`
- Modify: `modules/payment/database/staging_payment_schema.sql` (append `student_credit_requests` table DDL)
- Create: `modules/payment/includes/StudentCreditRequestService.php`
- Create: `tests/phase13c-student-credit-workflow-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php` (register `tests/phase13c-student-credit-workflow-mariadb-regression.php`)

**Interfaces:**
- `StudentCreditRequestService::__construct(PDO $pdo)`
- `StudentCreditRequestService::isSchemaReady(): bool`
- `StudentCreditRequestService::searchStudentsWithCredit(string $query = '', int $limit = 25): array` (returns student rows with `available_credit`, `reserved_credit`, `reservable_credit`, and unpaid billing items when requested)
- `StudentCreditRequestService::getStudentCreditSummary(int $studentId): array` (includes `available_credit_centavos`, `reserved_credit_centavos`, `reservable_credit_centavos`, `unpaid_items[]`)
- `StudentCreditRequestService::submitApplicationRequest(int $studentId, int $billingId, int $billingItemId, string $amountDecimal, string $referenceNumber, string $reason, int $officerUserId, string $idempotencyKey): array`
- `StudentCreditRequestService::submitRefundRequest(int $studentId, string $amountDecimal, string $referenceNumber, string $reason, int $cashierUserId, string $idempotencyKey): array`
- `StudentCreditRequestService::decideRequest(int $requestId, string $decision, string $remarks, int $managerUserId): array` (`Approve` or `Reject`; for `CREDIT_APPLICATION`, `Approve` atomically posts `CREDIT_APPLICATION` to `student_credit_ledger` and marks `Executed`; for `CREDIT_REFUND`, `Approve` marks `Approved` awaiting Cashier payout)
- `StudentCreditRequestService::executeApprovedRefund(int $requestId, string $executionReference, int $cashierUserId): array` (atomically posts `CREDIT_REFUND` to `student_credit_ledger` and marks `Executed`)
- `StudentCreditRequestService::listRequests(?string $status = null, ?string $type = null, ?int $requestedBy = null, int $limit = 50): array`
- `StudentCreditRequestService::listRecentDecisions(int $limit = 20): array`
- `StudentCreditRequestService::pendingCount(): int`

- [ ] **Step 1: Write RED MariaDB regression test `tests/phase13c-student-credit-workflow-mariadb-regression.php` covering:**
  - Table creation + additive SQL idempotency
  - `CREDIT_DEPOSIT` setup -> Officer submits `CREDIT_APPLICATION` -> reservable credit decrements -> second over-committing request rejected (`409 INSUFFICIENT_RESERVABLE_CREDIT`) -> Maker-Checker self-approval rejected (`403`) -> Manager approves & posts `CREDIT_APPLICATION` (`Executed`, `credit_entry_id` linked, student credit balance reduced, `StudentBalanceReadModelService` outstanding reduced)
  - Cashier submits `CREDIT_REFUND` -> Manager approves (`Approved`, balance not yet deducted) -> Cashier attempts execute without reference rejected (`422`) -> Cashier executes with slip ref (`Executed`, `CREDIT_REFUND` posted, available credit reduced)
  - Manager reject releases reserved credit back to reservable pool
- [ ] **Step 2: Run test to verify RED**
- [ ] **Step 3: Create `stage_c_student_credit_requests_additive.sql`, append table to `staging_payment_schema.sql`, implement `StudentCreditRequestService.php`, and register test in `scripts/run-phase-gate.php`**
- [ ] **Step 4: Run live MariaDB 11.8.8 `tests/phase13c-student-credit-workflow-mariadb-regression.php` to verify GREEN**
- [ ] **Step 5: Commit Task 1**

---

### Task 2: Cross-Portal REST API (`student-credit-requests.php`) & Bell Notifications

**Files:**
- Create: `modules/payment/api/accounting/student-credit-requests.php`
- Test: `tests/phase13c-student-credit-workflow-mariadb-regression.php`

**Interfaces:**
- `GET ?action=search_students&q=...` (Officer/Cashier/Manager)
- `GET ?action=student_summary&student_id=...` (Officer/Cashier/Manager)
- `GET ?action=list&status=...&type=...` (Manager sees all; Officer sees `CREDIT_APPLICATION` / own; Cashier sees `CREDIT_REFUND` / own)
- `GET ?action=recent_decisions` (Manager only)
- `POST { action: 'submit_application', student_id, billing_id, billing_item_id, amount, reference_number, reason, idempotency_key }` (Officer only; notifies Managers with `#modalStudentCredits`)
- `POST { action: 'submit_refund', student_id, amount, reference_number, reason, idempotency_key }` (Cashier only; notifies Managers with `#modalStudentCredits`)
- `POST { action: 'decide', request_id, decision: 'Approve'|'Reject', remarks }` (Manager only; notifies Officer or Cashier)
- `POST { action: 'execute_refund', request_id, execution_reference }` (Cashier only; notifies Managers/logs audit)

- [ ] **Step 1: Add API RBAC/notification/zero-float assertions to `phase13c`**
- [ ] **Step 2: Implement `modules/payment/api/accounting/student-credit-requests.php`**
- [ ] **Step 3: Lint and verify GREEN**
- [ ] **Step 4: Commit Task 2**

---

### Task 3: Accounting Manager UI Integration (`#modalStudentCredits` + Deep-Link)

**Files:**
- Modify: `modules/payment/pages/accounting_manager/dashboard.php` (query `pending_credit_requests`, include in `$totalPendingApprovals`, make `Student Credit Pool (G-3)` chip open `#modalStudentCredits`, add 5th `G-3` Reminder card, add `#modalStudentCredits` with `Pending` / `Recent Decisions` tabs, load `manager-student-credits.js?v=1`)
- Create: `modules/payment/assets/js/manager-student-credits.js`
- Modify: `modules/payment/assets/js/manager-modal-deeplink.js` (allowlist `#modalStudentCredits`; bump `?v=1` -> `?v=2` on `dashboard.php`)
- Modify: `tests/phase13b-accounting-manager-workflow-mariadb-regression.php` (update modal count `=== 3` -> `=== 4`)
- Test: `tests/phase11a-accounting-manager-ui-regression.php`, `tests/phase13c-student-credit-workflow-mariadb-regression.php`

- [ ] **Step 1: Implement Manager dashboard card, modal, JS controller, and deep-link update**
- [ ] **Step 2: Lint PHP/JS and run Phase 11A + Phase 13B + Phase 13C checks**
- [ ] **Step 3: Commit Task 3**

---

### Task 4: Accounting Officer & Cashier UI Integration

**Files:**
- Modify: `modules/payment/pages/accounting/student-billing-invoicing.php` (add 3rd tab `Student Credit Applications (G-3)` + load `officer-student-credits.js?v=1`)
- Create: `modules/payment/assets/js/officer-student-credits.js`
- Modify: `modules/payment/pages/cashier/school-sale-void-requests.php` (add clean `.mgr-tabs-underline` Tab 1 `School Sale Voids (OR-04)` + Tab 2 `Student Credit Refunds (G-3)` + load `cashier-credit-refunds.js?v=1`)
- Create: `modules/payment/assets/js/cashier-credit-refunds.js`
- Test: `tests/phase11c-accounting-officer-ui-regression.php`, `tests/phase11d-cashier-ui-regression.php`, `tests/phase13c-student-credit-workflow-mariadb-regression.php`

- [ ] **Step 1: Implement Officer tab + `officer-student-credits.js` (zero floats, `SMS2MoneyFormat`, `smsPopup`)**
- [ ] **Step 2: Implement Cashier tab + `cashier-credit-refunds.js` (zero floats, `SMS2MoneyFormat`, `smsPopup`, preserving all existing OR-04 IDs)**
- [ ] **Step 3: Lint PHP/JS and verify Phase 11C, Phase 11D, and Phase 13C GREEN**
- [ ] **Step 4: Commit Task 4**

---

### Task 5: Full 36-Suite MariaDB 11.8.8 Unified CI Gate, Merge & Push to `origin/main`

- [ ] **Step 1: Run `scripts/run-phase-gate.php --with-mariadb` on `feat/student-credit-workflow` -> `36 PASSED, 0 SKIPPED, 0 FAILED`**
- [ ] **Step 2: Merge `--no-ff` into `main`, re-verify `36 PASSED, 0 SKIPPED, 0 FAILED`, push `origin/main`, delete local feature branch**
- [ ] **Step 3: Report live deployment + exact HostForge import path for `stage_c_student_credit_requests_additive.sql`**
