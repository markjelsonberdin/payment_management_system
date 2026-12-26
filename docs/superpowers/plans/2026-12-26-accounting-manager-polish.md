# Accounting Manager 3-Item Polish Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Deliver three focused Accounting Manager portal improvements: (1) dedicated read-only Payment Concerns Oversight sidebar navigation, (2) direct approval modal deep-linking for OR-03, OR-04, and SS-BR-11 notifications, and (3) float-free exact-centavo `PaymentMoney` presentation across collection reporting and payment history.

**Architecture:** All three tasks are bounded enhancements to existing Accounting Manager workflows on branch `feat/accounting-manager-polish` (branched from `main` @ `8cc77c1d`). Protected layout files (`includes/sidebar.php`, `header.php`, `footer.php`, `authentication.php`, `mis_admin/*`) remain untouched; only the owner-approved 1-line `'ACCOUNTING MANAGER PORTAL'` slug addition in `config/config.php` is modified for navigation. Every task follows strict TDD (RED -> GREEN -> commit) and finishes with the full 35-suite MariaDB 11.8.8 Unified CI Gate (`scripts/run-phase-gate.php --with-mariadb`).

**Tech Stack:** PHP 8.2, MariaDB 11.8.8, Bootstrap 5, Vanilla ES6 JS, `PaymentMoney` (64-bit integer centavos), `SMS2MoneyFormat` (`BigInt` centavos).

**Spec:** Approved Bounded design in conversation `39340ea4-cfd7-4869-8c92-307ff7506638` (2026-12-26).

## Global Constraints

- PHP CLI: `D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe`
- MariaDB 11.8.8: `D:\Payment-Rebuild-Lab\server\mariadb-11.8.8-winx64\bin\mysqld.exe` with `D:\Payment-Rebuild-Lab\config\mariadb-11.8.8.ini` (port `3307`; shut down cleanly after every test run)
- Do NOT modify `includes/sidebar.php`, `includes/header.php`, `includes/footer.php`, `includes/authentication.php`, `includes/scripts.php`, or `modules/payment/pages/mis_admin/*`
- Keep `accounting_manager` strictly read-only on `accounting/payment-concern-portal` (`$isManagerReadOnly = true`, zero mutation controls)
- Never introduce `(float)` / `floatval()` / `parseFloat()` / `Number()` for financial values or calculations; preserve exact DECIMAL / integer-centavo semantics end-to-end
- Bump `?v=` cache-busting query strings whenever JS assets are updated
- Never stage or commit `docs/qa/*`

---

### Task 1: Add Dedicated Read-Only Payment Concerns Oversight Sidebar Link for Accounting Manager

**Files:**
- Modify: `config/config.php:165-170`
- Test: `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`
- Regression Check: `tests/payment-accounting-role-matrix-regression.php`, `tests/accounting-manager-bulk-approval-regression.php`

**Interfaces:**
- Consumes: Existing page definition `'slug' => 'accounting/payment-concern-portal', 'permission' => 'payment.concern.view'` in `config/config.php:213`, existing sidebar group filtering in `includes/sidebar.php`, existing `$isManagerReadOnly` guard in `modules/payment/pages/accounting/payment-concern-portal.php:20-25`.
- Produces: `'accounting/payment-concern-portal'` entry inside `'ACCOUNTING MANAGER PORTAL'` in `config/config.php`.

- [ ] **Step 1: Write the failing test in `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`**

Add assertions checking that `'ACCOUNTING MANAGER PORTAL'` in `config/config.php` includes `'accounting/payment-concern-portal'` while `'ACCOUNTING ADMIN PORTAL'` still excludes it and `payment-concern-portal.php` preserves strict Manager read-only gating:

```php
    $configPhp = (string) file_get_contents(ROOT_PATH . '/config/config.php');
    $mgrGroupMatch = [];
    preg_match("/'ACCOUNTING MANAGER PORTAL'\s*=>\s*\[(.*?)\]/s", $configPhp, $mgrGroupMatch);
    $mgrGroupSlugs = [];
    if (!empty($mgrGroupMatch[1])) {
        preg_match_all("/'([^']+)'/", $mgrGroupMatch[1], $mSlugs);
        $mgrGroupSlugs = $mSlugs[1] ?? [];
    }
    p13bAssert(
        in_array('accounting/payment-concern-portal', $mgrGroupSlugs, true)
        && in_array('accounting_manager/bulk-billing-approvals', $mgrGroupSlugs, true),
        'ACCOUNTING MANAGER PORTAL navigation includes dedicated read-only payment-concern-portal link'
    );
```

- [ ] **Step 2: Run targeted test to verify RED**

Run: `D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -r "$c = file_get_contents('config/config.php'); preg_match(\"/'ACCOUNTING MANAGER PORTAL'\s*=>\s*\[(.*?)\]/s\", $c, $m); exit(str_contains($m[1] ?? '', 'accounting/payment-concern-portal') ? 0 : 1);"`
Expected: Exit code `1` (FAIL — `'accounting/payment-concern-portal'` is not yet in `'ACCOUNTING MANAGER PORTAL'`).

- [ ] **Step 3: Implement the minimal 1-line addition in `config/config.php:165-170`**

Update `'ACCOUNTING MANAGER PORTAL'` in `config/config.php`:

```php
            'ACCOUNTING MANAGER PORTAL' => [
                'accounting_manager/dashboard',
                'accounting_manager/bulk-billing-approvals',
                'accounting/payment-concern-portal',
                'accounting/payment-history-ledger-system',
                'accounting/collection-reporting-analytics',
            ],
```

- [ ] **Step 4: Run syntax check and role-matrix / manager regression tests to verify GREEN**

Run:
```powershell
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l config/config.php
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/payment-accounting-role-matrix-regression.php
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/accounting-manager-bulk-approval-regression.php
```
Expected: `No syntax errors detected` and all role-matrix + bulk-approval checks PASS.

- [ ] **Step 5: Commit Task 1**

```powershell
git add config/config.php tests/phase13b-accounting-manager-workflow-mariadb-regression.php
git commit -m "feat(manager): add dedicated read-only Payment Concerns sidebar link"
```

---

### Task 2: Implement Direct Approval Modal Deep-Linking (`OR-03`, `OR-04`, `SS-BR-11`)

**Files:**
- Modify: `modules/payment/api/accounting/billing-corrections.php:113-118`
- Modify: `modules/payment/api/cashier/school-sale-voids.php:95-101`
- Modify: `modules/payment/api/cashier/school-sales-daily-closing.php:98-103`
- Create: `modules/payment/assets/js/manager-modal-deeplink.js`
- Modify: `modules/payment/pages/accounting_manager/dashboard.php:535-543`
- Test: `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`

**Interfaces:**
- Consumes: Existing modal DOM IDs (`#modalBillingCorrections`, `#modalCashierVoids`, `#modalCashDiscrepancies`) and their `show.bs.modal` listeners in `billing-correction-approvals.js`, `cashier-void-approvals.js`, and `school-sales-closing-workspace.js`; Bootstrap 5 `window.bootstrap.Modal` loaded in `includes/scripts.php`.
- Produces:
  - Notification `target_url` values:
    - OR-03: `/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections`
    - OR-04: `/modules/payment/pages/accounting_manager/dashboard.php#modalCashierVoids`
    - SS-BR-11: `/modules/payment/pages/accounting_manager/dashboard.php#modalCashDiscrepancies`
  - Unconditionally loaded `modules/payment/assets/js/manager-modal-deeplink.js?v=1` listening on `window` `load` and `hashchange` against the strict 3-modal allowlist.

- [ ] **Step 1: Write the failing assertions in `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`**

Add checks asserting:
1. `billing-corrections.php` sends `/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections`
2. `school-sale-voids.php` sends `/modules/payment/pages/accounting_manager/dashboard.php#modalCashierVoids`
3. `school-sales-daily-closing.php` sends `/modules/payment/pages/accounting_manager/dashboard.php#modalCashDiscrepancies`
4. `dashboard.php` unconditionally loads `manager-modal-deeplink.js`
5. `manager-modal-deeplink.js` exists, restricts hashes strictly to `['#modalBillingCorrections', '#modalCashierVoids', '#modalCashDiscrepancies']`, listens on `load` and `hashchange`, hides any currently open allowlisted modal before opening the target modal, and uses `bootstrap.Modal.getOrCreateInstance`.

- [ ] **Step 2: Verify RED**

Run a quick check confirming the 3 API files still point to `#managerTaskReminders` and `manager-modal-deeplink.js` does not exist yet:
```powershell
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -r "exit(is_file('modules/payment/assets/js/manager-modal-deeplink.js') ? 0 : 1);"
```
Expected: Exit code `1` (FAIL).

- [ ] **Step 3: Update the 3 API notification targets, create `manager-modal-deeplink.js`, and include it in `dashboard.php`**

1. In `modules/payment/api/accounting/billing-corrections.php`:
   Change `'/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders'` to `'/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections'`.
2. In `modules/payment/api/cashier/school-sale-voids.php`:
   Change `'/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders'` to `'/modules/payment/pages/accounting_manager/dashboard.php#modalCashierVoids'`.
3. In `modules/payment/api/cashier/school-sales-daily-closing.php`:
   Change `'/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders'` to `'/modules/payment/pages/accounting_manager/dashboard.php#modalCashDiscrepancies'`.
4. Create `modules/payment/assets/js/manager-modal-deeplink.js`:

```javascript
(function () {
    'use strict';

    const ALLOWED_MODAL_HASHES = new Set([
        '#modalBillingCorrections',
        '#modalCashierVoids',
        '#modalCashDiscrepancies',
    ]);

    function openDeepLinkedApprovalModal() {
        const hash = window.location.hash || '';
        if (!ALLOWED_MODAL_HASHES.has(hash)) {
            return;
        }
        const modalEl = document.getElementById(hash.slice(1));
        if (!modalEl || !window.bootstrap || !window.bootstrap.Modal) {
            return;
        }

        const reminders = document.getElementById('managerTaskReminders');
        if (reminders && typeof reminders.scrollIntoView === 'function') {
            reminders.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        ALLOWED_MODAL_HASHES.forEach(function (allowedHash) {
            if (allowedHash === hash) {
                return;
            }
            const otherEl = document.getElementById(allowedHash.slice(1));
            if (otherEl && otherEl.classList.contains('show')) {
                const otherInstance = window.bootstrap.Modal.getInstance(otherEl);
                if (otherInstance) {
                    otherInstance.hide();
                }
            }
        });

        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    if (document.readyState === 'complete') {
        openDeepLinkedApprovalModal();
    } else {
        window.addEventListener('load', openDeepLinkedApprovalModal);
    }
    window.addEventListener('hashchange', openDeepLinkedApprovalModal);
})();
```

5. In `modules/payment/pages/accounting_manager/dashboard.php`, load `<script src="<?= BASE_URL ?>/modules/payment/assets/js/manager-modal-deeplink.js?v=1" defer></script>` right after `school-sales-closing-workspace.js?v=4` (outside the `if ($report !== null)` block so deep-links work even during degraded reporting).

- [ ] **Step 4: Run PHP/JS syntax checks and verify GREEN**

Run:
```powershell
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/api/accounting/billing-corrections.php
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/api/cashier/school-sale-voids.php
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/api/cashier/school-sales-daily-closing.php
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/pages/accounting_manager/dashboard.php
node --check modules/payment/assets/js/manager-modal-deeplink.js
```
Expected: Zero syntax errors.

- [ ] **Step 5: Commit Task 2**

```powershell
git add modules/payment/api/accounting/billing-corrections.php modules/payment/api/cashier/school-sale-voids.php modules/payment/api/cashier/school-sales-daily-closing.php modules/payment/assets/js/manager-modal-deeplink.js modules/payment/pages/accounting_manager/dashboard.php tests/phase13b-accounting-manager-workflow-mariadb-regression.php
git commit -m "feat(manager): deep-link OR-03, OR-04, and SS-BR-11 approval modals from notifications"
```

---

### Task 3: Replace Remaining Floating-Point Display Casts with Exact `PaymentMoney` Centavo Formatting

**Files:**
- Modify: `modules/payment/includes/PaymentMoney.php`
- Modify: `modules/payment/includes/PaymentHistoryService.php:1-10,55-65,290-330`
- Modify: `modules/payment/pages/accounting/collection-reporting-integrated.php:1-25,125-145,298-368`
- Modify: `modules/payment/pages/accounting/payment-history-ledger-system.php:1-50,115-135,235-270,425-475,595-603`
- Modify: `modules/payment/assets/js/payment-history-ledger.js:44-55,210-225`
- Test: `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`
- Regression Check: `tests/payment-money-precision-regression.php`, `tests/payment-collection-report-regression.php`

**Interfaces:**
- Produces on `PaymentMoney`:
  - `PaymentMoney::signedCentavosFromDecimal(mixed $value): int`
  - `PaymentMoney::signedCentavosToDecimalString(int $centavos): string`
  - `PaymentMoney::formatPeso(mixed $value, bool $spaceAfterSymbol = false): string`
- Produces on `PaymentHistoryService::getLedgerSummariesByBillingIds()`:
  - Exact DECIMAL(p,2) strings for `assessed_amount`, `discount_amount`, `opening_balance`, `payments_total`, `closing_balance`.
- Consumes on `payment-history-ledger.js`:
  - `window.SMS2MoneyFormat.toCentavos()` and `window.SMS2MoneyFormat.formatCentavos()` (already loaded via `money-format.js`).

- [ ] **Step 1: Write failing precision assertions in `tests/phase13b-accounting-manager-workflow-mariadb-regression.php`**

Add unit + static regression assertions:
1. `PaymentMoney::formatPeso('40789.01') === '₱40,789.01'`
2. `PaymentMoney::formatPeso('40789.01', true) === '₱ 40,789.01'`
3. `PaymentMoney::formatPeso('-150.00') === '-₱150.00'`
4. `PaymentMoney::formatPeso('9999999999999.99') === '₱9,999,999,999,999.99'`
5. `PaymentMoney::signedCentavosFromDecimal('1250.5000') === 125050`
6. `PaymentMoney::signedCentavosFromDecimal(12.34)` throws `InvalidArgumentException` (rejects float)
7. Zero `(float)` or `floatval(` occurrences remain in `collection-reporting-integrated.php`, `payment-history-ledger-system.php`, and `PaymentHistoryService.php`
8. `payment-history-ledger.js` uses `SMS2MoneyFormat` in `money()` with zero `toLocaleString` float formatting

- [ ] **Step 2: Verify RED**

Run:
```powershell
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -r "require 'modules/payment/includes/PaymentMoney.php'; exit(method_exists(PaymentMoney::class, 'formatPeso') ? 0 : 1);"
```
Expected: Exit code `1` (FAIL — `PaymentMoney::formatPeso` does not exist yet).

- [ ] **Step 3: Implement exact `PaymentMoney` helpers and update reporting, history, service, and JS**

1. Add `signedCentavosFromDecimal()`, `signedCentavosToDecimalString()`, and `formatPeso()` to `modules/payment/includes/PaymentMoney.php`.
2. In `modules/payment/includes/PaymentHistoryService.php`:
   - `require_once __DIR__ . '/PaymentMoney.php';`
   - Change fallback summary money strings to `'0.00'`.
   - In `getLedgerSummariesByBillingIds()`, compute `$openingCentavos = $totalCentavos - $discountCentavos` using `PaymentMoney::signedCentavosFromDecimal` and emit exact DECIMAL strings via `PaymentMoney::signedCentavosToDecimalString`.
3. In `modules/payment/pages/accounting/collection-reporting-integrated.php`:
   - `require_once __DIR__ . '/../../includes/PaymentMoney.php';`
   - Replace `$peso` with `static fn (mixed $value): string => PaymentMoney::formatPeso($value ?? '0.00');`
   - Replace `(float) $row['applied_amount'] > 0` / `(float) $row['allocated_amount'] > 0` / `(float) ($row['processing_fee'] ?? 0) > 0` with `PaymentMoney::signedCentavosFromDecimal(...) > 0`.
   - Accumulate `$items[$feeName]` in integer centavos (`PaymentMoney::signedCentavosFromDecimal($item['allocated_amount'])`) and format via `PaymentMoney::formatPeso(PaymentMoney::signedCentavosToDecimalString($cents))`.
   - Replace inline `'₱' . number_format((float) $row['applied_amount'], 2)` calls with `$peso($row['applied_amount'])`.
4. In `modules/payment/pages/accounting/payment-history-ledger-system.php`:
   - `require_once __DIR__ . '/../../includes/PaymentMoney.php';`
   - Update `paymentHistoryAmounts()` to return exact DECIMAL strings (`?string`) using `PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal(...))` (or `null`).
   - Update `paymentHistoryMoney(?string $amount): string` to return `$amount === null ? '—' : PaymentMoney::formatPeso($amount, true);`.
   - Keep `$totalCollections` and `$todayCollections` as exact DECIMAL strings (`'0.00'` fallback), remove `(float)` casts on KPI displays and `$modalPayload` (`header_amount`, `cash_received`, `change_amount`), and check `PaymentMoney::signedCentavosFromDecimal($pay['allocated_amount'] ?? '0.00') > 0`.
   - Bump `payment-history-ledger.js?v=12` -> `?v=13`.
5. In `modules/payment/assets/js/payment-history-ledger.js`:
   - Replace `Number(value).toLocaleString(...)` in `money()` with `window.SMS2MoneyFormat.toCentavos()` + `window.SMS2MoneyFormat.formatCentavos()`.
   - Replace `if (Number(data.ledger.discount_amount) > 0)` with exact centavo check via `SMS2MoneyFormat.toCentavos(data.ledger.discount_amount) > 0n`.

- [ ] **Step 4: Run PHP/JS lint + precision & report unit suites to verify GREEN**

Run:
```powershell
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/includes/PaymentMoney.php
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/includes/PaymentHistoryService.php
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/pages/accounting/collection-reporting-integrated.php
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe -l modules/payment/pages/accounting/payment-history-ledger-system.php
node --check modules/payment/assets/js/payment-history-ledger.js
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/payment-money-precision-regression.php
D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/payment-collection-report-regression.php
```
Expected: Zero syntax errors and all checks PASS.

- [ ] **Step 5: Commit Task 3**

```powershell
git add modules/payment/includes/PaymentMoney.php modules/payment/includes/PaymentHistoryService.php modules/payment/pages/accounting/collection-reporting-integrated.php modules/payment/pages/accounting/payment-history-ledger-system.php modules/payment/assets/js/payment-history-ledger.js tests/phase13b-accounting-manager-workflow-mariadb-regression.php
git commit -m "refactor(payment): replace remaining float display casts with PaymentMoney exact formatting"
```

---

### Task 4: Full 35-Suite MariaDB 11.8.8 Unified CI Gate Verification

**Files:**
- Verify: All 35 regression suites via `scripts/run-phase-gate.php --with-mariadb`

- [ ] **Step 1: Start local MariaDB 11.8.8 (port 3307), run full CI gate, and shut down MariaDB cleanly in `finally`**

Run:
```powershell
$mysqld = 'D:\Payment-Rebuild-Lab\server\mariadb-11.8.8-winx64\bin\mysqld.exe'
$ini = 'D:\Payment-Rebuild-Lab\config\mariadb-11.8.8.ini'
$admin = 'D:\Payment-Rebuild-Lab\server\mariadb-11.8.8-winx64\bin\mariadb-admin.exe'
$php = 'D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe'
$proc = Start-Process -FilePath $mysqld -ArgumentList "--defaults-file=$ini" -PassThru -WindowStyle Hidden
try {
    for ($i = 0; $i -lt 30; $i++) {
        & $admin --host=127.0.0.1 --port=3307 --user=root ping 2>$null
        if ($LASTEXITCODE -eq 0) { break }
        Start-Sleep -Milliseconds 500
    }
    & $php scripts/run-phase-gate.php --with-mariadb
    $gateExit = $LASTEXITCODE
} finally {
    & $admin --host=127.0.0.1 --port=3307 --user=root shutdown 2>$null
    if ($proc -and !$proc.HasExited) { $proc.WaitForExit(5000) | Out-Null }
}
exit $gateExit
```
Expected: `35 PASSED, 0 SKIPPED, 0 FAILED`, exit code `0`.

- [ ] **Step 2: Hand off via `finishing-a-development-branch`**

Verify `git status` is clean (except untracked `docs/qa/*`) and present the 3-option branch completion menu without pushing to `origin/main` until approved.
