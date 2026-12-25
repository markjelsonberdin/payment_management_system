# Accounting Manager Workflow Elevation Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver the 6 approved Accounting Manager & cross-portal workflow enhancements (bell notifications across Manager ↔ Officer ↔ Cashier, top-header Pending Approvals jump pill & `< 48h` expiry warning, Recent Decisions history tabs in Manager modals, Read-Only SLA/On-Duty Officer counters on Payment Concerns, synced 7-day expiry countdown on Officer & Manager Bulk Billing queues, and the Student Credit Pool + `.mgr-modal` bugfix) with zero new database tables.

**Architecture:** Extends `PaymentNotificationService` with fail-safe, idempotent staff notification methods wired at the exact submission and approval seams of `OR-05` (`ready-to-bill.php`), `OR-03` (`billing-corrections.php`), `OR-04` (`school-sale-voids.php`), and `SS-BR-11` (`school-sales-daily-closing.php`), plus read-only `recent_decisions` queries and lightweight UI enhancements across Manager Dashboard, Bulk Billing Approvals, Payment Concerns Oversight, and Officer Billing.

**Tech Stack:** PHP 8.2 / 8.4 strict types, MariaDB 11.8.8 (`Asia/Manila` `+08:00`), vanilla JS (strict zero-float `SMS2MoneyFormat` / `PaymentMoney`), Bootstrap 5 modals, Tabler icons, `smsPopup`.

**Spec:** `docs/superpowers/specs/2026-12-25-accounting-manager-workflow-elevation-design.md`

## Global Constraints

- Zero new database tables or schema migrations (reuse `payment_notifications`, `ready_billing_runs`, `billing_correction_requests`, `cashier_sale_void_requests`, `school_sales_daily_closings`, `student_credit_ledger`, `payment_concern_sla_tracking`, `payment_concern_staff_availability`).
- Zero PHP float arithmetic for money — use `PaymentMoney::fromDecimalString()` / integer centavos only; zero `parseFloat(` / `.toFixed(` on monetary fields in JS.
- Zero cross-DB SQL joins (resolve active `accounting_manager` user IDs from Core `$corePdo`, write notifications to Payment `$pdo`).
- Zero top inline `alert-danger` / `alert-warning` banners (compact pills & contextual chips only).
- All `smsPopup.notify({ type, title, message })` calls use canonical object signature; all `smsPopup.confirm({ ..., actionLabel })` calls specify `actionLabel`.
- Never modify protected layout files (`sidebar.php`, `header.php`, `footer.php`, `layout-*`, `breadcrumbs.php`, `scripts.php`, `config.php`, `authentication.php`, `mis_admin/*`), never commit `docs/qa/*`, and never push directly to `origin/main`.
- Full CI gate (`scripts/run-phase-gate.php --with-mariadb`) + new Phase 13B test suite MUST pass (`0` failures, `0` skips) before completion.

---

## File Structure

| File | Action | Responsibility |
|---|---|---|
| `modules/payment/includes/PaymentNotificationService.php` | Modify | Add fail-safe, idempotent `notifyAccountingManagers()`, `notifyStaffWorkflowDecision()` helpers resolving Manager user IDs from Core DB without cross-DB SQL joins. |
| `modules/payment/api/accounting/ready-to-bill.php` | Modify | Emit `OR-05` notifications on `submit`/`resubmit` (-> Managers) and `approve`/`return` (-> submitting Officer with remarks). |
| `modules/payment/api/accounting/billing-corrections.php` | Modify | Emit `OR-03` notifications on `request_adjustment` (-> Managers) and `approve`/`reject` (-> Officer); add read-only `recent_decisions` action (last 20). |
| `modules/payment/api/cashier/school-sale-voids.php` | Modify | Emit `OR-04` notifications on `request` (-> Managers) and `approve`/`reject` (-> requesting Cashier); add read-only `recent_decisions` action (last 20). |
| `modules/payment/api/cashier/school-sales-daily-closing.php` | Modify | Emit `SS-BR-11` notifications on discrepancy escalation (-> Managers) and resolution (-> Officer & Cashier); add read-only `recent_decisions` action (last 20). |
| `modules/payment/pages/accounting_manager/dashboard.php` | Modify | Fix `student_credit_ledger` query (`CREDIT_DEPOSIT` vs `CREDIT_APPLICATION`/`CREDIT_REFUND`), move `.mgr-modal` onto `.modal-content`, add compact top-header `Pending Approvals ↓` jump pill, `< 48h` expiring-run badge, and read-only SLA at-risk chip. |
| `modules/payment/assets/js/billing-correction-approvals.js` | Modify | Add `Pending` / `Recent Decisions` tab toggle inside `OR-03` Manager modal. |
| `modules/payment/assets/js/cashier-void-approvals.js` | Modify | Add `Pending` / `Recent Decisions` tab toggle inside `OR-04` Manager modal. |
| `modules/payment/assets/js/school-sales-closing-workspace.js` | Modify | Add `Escalated` / `Recent Decisions` tab toggle inside `SS-BR-11` Manager modal. |
| `modules/payment/pages/accounting/payment-concern-portal.php` | Modify | Add 2 read-only oversight counters (`SLA At-Risk / Breached`, `On-Duty Officers`) for `$isManagerReadOnly` view without adding any write actions. |
| `modules/payment/pages/accounting_manager/bulk-billing-approvals.php` | Modify | Highlight runs with `<= 48h` remaining before 7-day expiry (`is-expiring-soon` pill + exact `Xd Yh` countdown). |
| `modules/payment/assets/js/billing-invoicing.js` | Modify | Display synced live `Awaiting Manager · expires in Xd Yh` pill (amber when `<= 48h`) on Officer's submitted Bulk Billing rows. |
| `modules/payment/assets/css/accounting-admin-dashboard.css` | Modify | Add compact `.mgr-pending-pill`, `.mgr-expiry-soon`, and `.mgr-modal-tabs` styles (light + dark mode compatible). |
| `tests/phase13b-accounting-manager-workflow-mariadb-regression.php` | Create | Live MariaDB 11.8.8 regression suite covering all 6 features (notifications, credit pool fix, recent decisions RBAC/queries, read-only SLA counters, expiry countdowns, zero-banner compliance). |
| `scripts/run-phase-gate.php` | Modify | Register `tests/phase13b-accounting-manager-workflow-mariadb-regression.php` in the unified CI gate. |

---

### Task 1: Cross-Portal Staff Notification Helpers (`PaymentNotificationService`)

**Files:**
- Modify: `modules/payment/includes/PaymentNotificationService.php:1-84`
- Test: `tests/phase13b-accounting-manager-workflow-mariadb-regression.php` (initial scaffold + notification assertions)

**Interfaces:**
- Consumes: `PDO $pdo` (`payment_db`), optional `?PDO $corePdo` (`pms_core_db`).
- Produces:
  - `PaymentNotificationService::notifyAccountingManagers(string $eventKeyPrefix, string $title, string $body, string $targetUrl, ?PDO $corePdo = null): int`
  - `PaymentNotificationService::notifyStaffWorkflowDecision(int $recipientUserId, string $eventKey, string $title, string $body, string $targetUrl): bool`

- [ ] **Step 1: Write failing MariaDB test for staff notification helpers**

Create `tests/phase13b-accounting-manager-workflow-mariadb-regression.php` with live MariaDB test setup (two temp DBs `p13b_core_test` + `p13b_pay_test`) verifying:
- `notifyAccountingManagers('mgr-void-submit:42', 'Cashier Void Request #42', 'Cashier requested PHP 250.00 void.', '/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders', $corePdo)` inserts exactly 1 row per active `accounting_manager` user (ignoring inactive managers and non-manager roles).
- Re-calling with the same `$eventKeyPrefix` is idempotent (`0` duplicate rows inserted).
- `notifyStaffWorkflowDecision($cashierUserId, 'cashier-void-decision:42:Approved', 'Void #42 Approved', 'Manager approved refund.', '/modules/payment/pages/cashier/school-sale-void-requests.php')` inserts 1 row for the Cashier and ignores duplicate replays.

- [ ] **Step 2: Run test to verify it fails**

Run with MariaDB 11.8.8 (`ACADEMIC_TERM_TEST_*`):  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/phase13b-accounting-manager-workflow-mariadb-regression.php`  
Expected: FAIL (`Call to undefined method PaymentNotificationService::notifyAccountingManagers()`).

- [ ] **Step 3: Implement `notifyAccountingManagers()` and `notifyStaffWorkflowDecision()`**

Append to `modules/payment/includes/PaymentNotificationService.php`:
```php
    /**
     * Notifies every active accounting_manager user idempotently (fail-safe; never throws).
     * Resolves manager user IDs from Core DB without cross-DB SQL joins.
     */
    public function notifyAccountingManagers(
        string $eventKeyPrefix,
        string $title,
        string $body,
        string $targetUrl,
        ?PDO $corePdo = null
    ): int {
        try {
            $core = $corePdo ?? (function_exists('db') ? db() : null);
            if (!($core instanceof PDO)) {
                return 0;
            }
            $st = $core->query("SELECT id FROM users WHERE role_key = 'accounting_manager' AND status = 'active'");
            $ids = $st ? $st->fetchAll(PDO::FETCH_COLUMN) : [];
            $sent = 0;
            foreach ($ids as $rawId) {
                $uid = (int) $rawId;
                if ($uid > 0 && $this->notifyStaffWorkflowDecision($uid, $eventKeyPrefix . ':u' . $uid, $title, $body, $targetUrl)) {
                    $sent++;
                }
            }
            return $sent;
        } catch (Throwable $e) {
            error_log('Manager workflow notification failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Writes one idempotent in-app bell notification to a specific staff member (fail-safe).
     */
    public function notifyStaffWorkflowDecision(
        int $recipientUserId,
        string $eventKey,
        string $title,
        string $body,
        string $targetUrl
    ): bool {
        try {
            if ($recipientUserId <= 0 || trim($eventKey) === '') {
                return false;
            }
            $stmt = $this->pdo->prepare(
                'INSERT IGNORE INTO payment_notifications (recipient_user_id, event_key, title, body, target_url)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $recipientUserId,
                mb_substr(trim($eventKey), 0, 120),
                mb_substr(trim($title), 0, 140),
                mb_substr(trim($body), 0, 500),
                mb_substr(trim($targetUrl), 0, 255),
            ]);
            return $stmt->rowCount() === 1;
        } catch (Throwable $e) {
            error_log('Staff workflow decision notification failed: ' . $e->getMessage());
            return false;
        }
    }
```

- [ ] **Step 4: Run Phase 13B test to verify Task 1 passes**

Run: `D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/phase13b-accounting-manager-workflow-mariadb-regression.php`  
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add modules/payment/includes/PaymentNotificationService.php tests/phase13b-accounting-manager-workflow-mariadb-regression.php
git commit -m "feat(manager): add idempotent cross-portal staff workflow notification helpers"
```

---

### Task 2: Wire Notifications & Read-Only `recent_decisions` Across All 4 Manager Approval APIs

**Files:**
- Modify: `modules/payment/api/accounting/ready-to-bill.php`
- Modify: `modules/payment/api/accounting/billing-corrections.php`
- Modify: `modules/payment/api/cashier/school-sale-voids.php`
- Modify: `modules/payment/api/cashier/school-sales-daily-closing.php`
- Modify: `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`

**Interfaces:**
- Consumes: `PaymentNotificationService::notifyAccountingManagers()`, `PaymentNotificationService::notifyStaffWorkflowDecision()`.
- Produces:
  - Automatic bell notifications after successful commit on all 8 submission/decision transitions (`OR-05`, `OR-03`, `OR-04`, `SS-BR-11`).
  - Read-only `GET ...?action=recent_decisions` returning `{ ok: true, decisions: [...] }` (last 20 decided rows, strictly gated by each queue's Manager permission) on `billing-corrections.php`, `school-sale-voids.php`, and `school-sales-daily-closing.php`.

- [ ] **Step 1: Add failing tests for `recent_decisions` SQL contracts & API notification hooks**

Append to `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`:
- Verify all 4 API PHP files wire `notifyAccountingManagers` and `notifyStaffWorkflowDecision`.
- Verify `billing-corrections.php`, `school-sale-voids.php`, and `school-sales-daily-closing.php` expose `recent_decisions` returning up to 20 decided rows ordered newest-first, and enforce Manager permission checks before querying.

- [ ] **Step 2: Run test to verify it fails**

Run: `D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/phase13b-accounting-manager-workflow-mariadb-regression.php`  
Expected: FAIL (`recent_decisions` and notification hooks absent).

- [ ] **Step 3: Wire post-commit notifications & `recent_decisions` queries in all 4 API endpoints**

- In `modules/payment/api/accounting/ready-to-bill.php`:
  - After successful `submit` / `resubmit`: call `notifyAccountingManagers("mgr-bulk-submit:{$runId}:v{$rev}", "Bulk Billing Run #{$runId} Submitted", ..., '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php')`.
  - After successful `approve` / `return`: call `notifyStaffWorkflowDecision($submitterUserId, "off-bulk-decision:{$runId}:{$status}:v{$rev}", "Bulk Billing Run #{$runId} {$label}", $remarksSummary, '/modules/payment/pages/accounting/student-billing-invoicing.php')`.
- In `modules/payment/api/accounting/billing-corrections.php`:
  - After `request_adjustment`: notify Managers (`mgr-corr-submit:{$reqId}`).
  - After `approve` / `reject`: notify requesting Officer (`off-corr-decision:{$reqId}:{$status}`).
  - Add `GET action=recent_decisions` (requires `billing.correction.view` + `billing.correction.approve`): returns last 20 rows from `billing_correction_requests` where `status IN ('Approved','Posted','Rejected')`.
- In `modules/payment/api/cashier/school-sale-voids.php`:
  - After `request`: notify Managers (`mgr-void-submit:{$voidId}`).
  - After `approve` / `reject`: notify requesting Cashier (`cashier-void-decision:{$voidId}:{$status}`).
  - Add `GET action=recent_decisions` (requires `cashier.void.approve`): returns last 20 rows from `cashier_sale_void_requests` where `status IN ('Approved','Rejected','Executed')`.
- In `modules/payment/api/cashier/school-sales-daily-closing.php`:
  - After escalation (`DISCREPANCY_ESCALATED`): notify Managers (`mgr-closing-escalate:{$closingId}`).
  - After `resolve_discrepancy`: notify escalating Officer and submitting Cashier (`closing-resolved:{$closingId}:{$uid}`).
  - Add `GET action=recent_decisions` (requires `school_sales.closing.resolve`): returns last 20 rows from `school_sales_daily_closings` where `escalated_at IS NOT NULL AND status IN ('DISCREPANCY_RESOLVED','CLOSED')`.

- [ ] **Step 4: Lint modified API files and run Phase 13B + existing void/billing tests**

Run:
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/api/accounting/ready-to-bill.php`  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/api/accounting/billing-corrections.php`  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/api/cashier/school-sale-voids.php`  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/api/cashier/school-sales-daily-closing.php`  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/phase13b-accounting-manager-workflow-mariadb-regression.php`  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/payment-cashier-sale-void-approval-regression.php`  
Expected: PASS (`0` lint errors, `0` failures).

- [ ] **Step 5: Commit**

```bash
git add modules/payment/api/accounting/ready-to-bill.php modules/payment/api/accounting/billing-corrections.php modules/payment/api/cashier/school-sale-voids.php modules/payment/api/cashier/school-sales-daily-closing.php tests/phase13b-accounting-manager-workflow-mariadb-regression.php
git commit -m "feat(manager): wire cross-portal approval notifications and recent decision history endpoints"
```

---

### Task 3: Manager Dashboard Credit Pool Bugfix, Pending Jump Pill, Modal Tabs & Read-Only SLA Counters

**Files:**
- Modify: `modules/payment/pages/accounting_manager/dashboard.php:85-120,130-165,315-485`
- Modify: `modules/payment/pages/accounting/payment-concern-portal.php:95-145,230-290`
- Modify: `modules/payment/assets/js/billing-correction-approvals.js`
- Modify: `modules/payment/assets/js/cashier-void-approvals.js`
- Modify: `modules/payment/assets/js/school-sales-closing-workspace.js`
- Modify: `modules/payment/assets/css/accounting-admin-dashboard.css`
- Modify: `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`

**Interfaces:**
- Consumes: Task 2 `GET ?action=recent_decisions` endpoints.
- Produces:
  - Accurate `student_credit_pool` calculation (`entry_type = 'CREDIT_DEPOSIT'` minus `'CREDIT_APPLICATION','CREDIT_REFUND'`).
  - Compact header jump pill `<a href="#managerTaskReminders" class="mgr-pending-pill">` showing pending total & `< 48h` expiring Bulk Billing count (zero top banner!).
  - Clean `Pending` / `Recent Decisions` tab toggles inside all 3 Manager modals (with `.mgr-modal` moved from outer `.modal.fade` onto `.modal-content`).
  - Read-only `SLA At-Risk (> 3 days)` & `On-Duty Officers` oversight chips on Manager's Payment Concerns view (preserving `$isManagerReadOnly = true` strictly).

- [ ] **Step 1: Add failing tests for Credit Pool SQL accuracy, `.mgr-pending-pill`, modal tabs, and read-only SLA counters**

Append to `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`:
- Seed `student_credit_ledger` with `CREDIT_DEPOSIT` `₱1,250.00` and `CREDIT_APPLICATION` `₱250.00`; assert the exact SQL expression used in `accounting_manager/dashboard.php` returns `1000.00` (not `0.00`).
- Assert `dashboard.php` contains `CREDIT_DEPOSIT`, `mgr-pending-pill`, `#managerTaskReminders`, and puts `mgr-modal` on `modal-content` (not outer `modal fade`).
- Assert `payment-concern-portal.php` renders SLA at-risk & On-Duty Officer read-only counters for `$isManagerReadOnly` without adding any POST/mutation buttons.
- Assert `billing-correction-approvals.js`, `cashier-void-approvals.js`, and `school-sales-closing-workspace.js` support `recent_decisions` tab toggle and pass `node --check`.

- [ ] **Step 2: Run test to verify it fails**

Run: `D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/phase13b-accounting-manager-workflow-mariadb-regression.php`  
Expected: FAIL.

- [ ] **Step 3: Apply Dashboard fixes, Modal Recent-Decisions tabs, SLA chips & CSS**

- In `modules/payment/pages/accounting_manager/dashboard.php`:
  - Fix line 101:
    ```php
    $val = $pdo->query(
        "SELECT COALESCE(SUM(CASE
            WHEN entry_type = 'CREDIT_DEPOSIT' THEN amount
            WHEN entry_type IN ('CREDIT_APPLICATION','CREDIT_REFUND') THEN -amount
            ELSE 0
         END), 0) FROM student_credit_ledger"
    )->fetchColumn();
    ```
  - Compute `$oversight['expiring_bulk_runs']` (runs in `SUBMITTED`/`RESUBMITTED` with `expires_at <= DATE_ADD(NOW(), INTERVAL 48 HOUR)` and `expires_at > NOW()`) and `$oversight['sla_at_risk_concerns']` (open concerns with `sla_due_at <= NOW()` or `TIMESTAMPDIFF(HOUR, created_at, NOW()) >= 72` where not paused).
  - Add compact `.mgr-pending-pill` anchor inside `.mgr-header__actions` linking to `#managerTaskReminders` (plus compact `< 48h` pill if `$oversight['expiring_bulk_runs'] > 0`).
  - Move `mgr-modal` class from `<div class="modal fade mgr-modal">` onto `<div class="modal-content mgr-modal">` on all 3 Manager modals and add compact `Pending` / `Recent Decisions` tab buttons in each modal body.
- In `billing-correction-approvals.js`, `cashier-void-approvals.js`, and `school-sales-closing-workspace.js`:
  - Wire the `Pending` / `Recent Decisions` tab toggle fetching `?action=recent_decisions` and rendering a compact read-only table (ID, target, amount via `SMS2MoneyFormat`, decision badge, remark, timestamp).
- In `modules/payment/pages/accounting/payment-concern-portal.php`:
  - Inside `$isManagerReadOnly` branch ONLY, compute and display 2 read-only oversight chips: `SLA At-Risk / Breached` (`payment_concern_sla_tracking`) and `On-Duty Officers` (`payment_concern_staff_availability` where `availability_status = 'Available'`).
- In `modules/payment/assets/css/accounting-admin-dashboard.css`:
  - Add `.mgr-pending-pill`, `.mgr-expiry-soon`, and `.mgr-modal-tabs` styles respecting existing neutral light & dark theme variables.

- [ ] **Step 4: Run PHP lint, JS `node --check`, Phase 11A, Phase 11E, and Phase 13B tests**

Run:
`node --check modules/payment/assets/js/billing-correction-approvals.js`  
`node --check modules/payment/assets/js/cashier-void-approvals.js`  
`node --check modules/payment/assets/js/school-sales-closing-workspace.js`  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/phase11a-accounting-manager-ui-regression.php`  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/phase11e-cross-portal-ui-regression.php`  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/phase13b-accounting-manager-workflow-mariadb-regression.php`  
Expected: PASS (`0` failures).

- [ ] **Step 5: Commit**

```bash
git add modules/payment/pages/accounting_manager/dashboard.php modules/payment/pages/accounting/payment-concern-portal.php modules/payment/assets/js/billing-correction-approvals.js modules/payment/assets/js/cashier-void-approvals.js modules/payment/assets/js/school-sales-closing-workspace.js modules/payment/assets/css/accounting-admin-dashboard.css tests/phase13b-accounting-manager-workflow-mariadb-regression.php
git commit -m "feat(manager): add pending jump pill, modal decision history, read-only SLA visibility, and credit pool fix"
```

---

### Task 4: Synced 7-Day Bulk Billing Expiry Countdown (`OR-05`) & Unified CI Gate Registration

**Files:**
- Modify: `modules/payment/pages/accounting_manager/bulk-billing-approvals.php`
- Modify: `modules/payment/assets/js/billing-invoicing.js`
- Modify: `scripts/run-phase-gate.php`
- Modify: `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`

**Interfaces:**
- Consumes: `expires_at` timestamp returned by `ready-to-bill.php` for `SUBMITTED` / `RESUBMITTED` runs.
- Produces: Consistent `formatExpiryCountdown(expiresAt)` pill (`expires in Xd Yh`, `.mgr-expiry-soon` highlight when `<= 48h` remaining) on both Manager's `bulk-billing-approvals.php` queue and Officer's `billing-invoicing.js` submitted Bulk Billing rows.

- [ ] **Step 1: Add failing assertions for synced `<= 48h` expiry countdown on Manager & Officer views**

Append assertions in `tests/phase13b-accounting-manager-workflow-mariadb-regression.php` verifying both `bulk-billing-approvals.php` and `billing-invoicing.js` render `mgr-expiry-soon` when a submitted run has `<= 48h` left before its 7-day expiry.

- [ ] **Step 2: Run test to verify it fails**

Run: `D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/phase13b-accounting-manager-workflow-mariadb-regression.php`  
Expected: FAIL.

- [ ] **Step 3: Implement consistent `formatExpiryCountdown` pill in Manager & Officer Bulk Billing UIs and register suite in CI gate**

- In `modules/payment/pages/accounting_manager/bulk-billing-approvals.php`:
  - Render explicit `Xd Yh left` countdown badge on pending rows and apply `.mgr-expiry-soon` class whenever `hoursRemaining <= 48`.
- In `modules/payment/assets/js/billing-invoicing.js`:
  - For runs with status `SUBMITTED` or `RESUBMITTED` and non-empty `expires_at`, render `Awaiting Manager · expires in Xd Yh` pill (applying `.mgr-expiry-soon` when `<= 48h`).
- In `scripts/run-phase-gate.php`:
  - Register `tests/phase13b-accounting-manager-workflow-mariadb-regression.php` in the live MariaDB suite list.

- [ ] **Step 4: Run JS `node --check`, PHP lint, protected-file check, and FULL Unified MariaDB 11.8.8 CI Gate**

Run:
`node --check modules/payment/assets/js/billing-invoicing.js`  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/pages/accounting_manager/bulk-billing-approvals.php`  
`D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe scripts/run-phase-gate.php --with-mariadb`  
Expected: **`SUMMARY: 35 PASSED, 0 SKIPPED, 0 FAILED`** (zero protected files modified).

- [ ] **Step 5: Commit**

```bash
git add modules/payment/pages/accounting_manager/bulk-billing-approvals.php modules/payment/assets/js/billing-invoicing.js scripts/run-phase-gate.php tests/phase13b-accounting-manager-workflow-mariadb-regression.php
git commit -m "feat(manager): sync 7-day bulk billing expiry countdown across Manager and Officer queues"
```
