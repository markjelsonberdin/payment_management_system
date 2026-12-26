# Fee Setup Production Hardening — Four-Batch Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use `superpowers:executing-plans` (or `superpowers:subagent-driven-development`) to execute this plan strictly one batch at a time on stacked feature branches. Steps use checkbox (`- [ ]`) syntax for tracking. **DO NOT start execution until the user explicitly approves this plan.**

**Goal:** Resolve all 2 Critical, 4 High, and 7 Medium/UX audit findings across the SMS2 Fee Setup module and downstream Published Billing engine without breaking existing financial data, historical fee versions, or protected shared layout components.

**Architecture:** Execute in 4 isolated, stacked feature branches (`Batch A` → `Batch B` → `Batch C` → `Batch D`): first fix deployment/config/schema/D-4 blockers, second enforce archived-group lifecycles + separate `billing_basis` from `excluded_from_enrollment_priority` + fix the read-only JS crash, third polish cross-tab UX/validation/dark-mode/mobile behavior, and fourth run full fresh-DB, real-D-4-account, billing, and whole-branch security review before any merge to `main`.

**Tech Stack:** PHP 8.2/8.4 (`PDO`, strict types, zero-float `DECIMAL(10,2)` / centavos), MariaDB 11.8.8 (`--innodb-snapshot-isolation=ON`, `Asia/Manila +08:00`), Vanilla ES6 JS (`smsPopup`, Bootstrap 5 modals), Native CSS (`[data-theme="dark"]`, Tabler Icons).

**Spec:** `docs/superpowers/specs/2026-12-26-fee-setup-hardening-design.md`

## Global Constraints

- **Protected files untouched:** NEVER edit `includes/sidebar.php`, `includes/header.php`, `includes/footer.php`, `includes/authentication.php`, `includes/scripts.php`, `includes/layout-start.php`, `includes/layout-end.php`, or `modules/payment/pages/mis_admin/*`. (Only `config/config.php` is updated for canonical `.env` loading in `paymentFeeSetupTabsEnabled()`.)
- **Zero destructive DDL & zero floats:** Never use `DROP`, `TRUNCATE`, or `DELETE` on production financial tables; zero `(float)` / `floatval()` casts.
- **No scholarship/discount features:** Do not add or reference scholarship/discount flows.
- **Stacked branch discipline:** Branch `Batch A` from `main`, stack `Batch B` on `Batch A`, stack `Batch C` on `Batch B`. Never merge or push to `origin/main` until Batch D passes 100% AND the user gives explicit final sign-off.
- **Untracked hygiene:** Never stage or commit `docs/qa/*`; never touch parked branch `feat/registrar-only-and-crad-api`.
- **MariaDB 11.8.8 test hygiene:** Always export `ACADEMIC_TERM_TEST_HOST/PORT/USER/PASS/MYSQL` and shut down `mysqld.exe` cleanly in `finally`.

---

## Batch A — Deployment & Configuration Integrity (Release Blockers)

**Stacked Branch:** `feat/fee-setup-batch-a-deploy-config` (branched from `main`)

### Task A1: Canonical `.env` Loading & Explicit Feature Flag Consistency (`C-1`)

**Files:**
- Modify: `config/config.php:95-115`
- Modify: `modules/payment/includes/SystemHealthService.php`
- Modify: `modules/payment/.env.example`
- Modify: `docker-compose.yml`
- Test: `tests/phase15a-fee-setup-batch-a-mariadb-regression.php` (created in Task A3)

**Interfaces:**
- Produces: `paymentEnsureModuleEnvLoaded(): void` in `config/config.php` (idempotent, calls `payment_load_env(ROOT_PATH . '/modules/payment/.env', false)` so OS/HostForge env vars remain authoritative).
- Consumes: `modules/payment/config/env_loader.php` (`payment_load_env`).
- Produces: `SystemHealthService::readiness()` includes `checks.fee_setup_tabs_enabled` (boolean) and non-fatal warning when `false`.

- [ ] **Step 1: Write failing test assertions in `tests/phase15a-fee-setup-batch-a-mariadb-regression.php`**
  - Spawn PHP CLI sub-processes with (a) `PAYMENT_FEE_SETUP_TABS_ENABLED=true` in OS env, (b) unset in OS env + `true` in temp `.env` file, (c) `false` in OS env + `true` in `.env` file (proving OS precedence!), and (d) unset everywhere (proving fail-closed `false`).
  - Assert that `paymentFeeSetupTabsEnabled()` returns the exact same boolean before and after `db_connect.php` across `config/config.php` sidebar check and all 3 API entry points (`fee-schedule.php`, `fee-catalog.php`, `academic-terms.php`).
- [ ] **Step 2: Run test to verify RED (fails on `.env`-only case before `db_connect.php`)**
  - Run: `D:\Payment-Rebuild-Lab\php\8.2.12-nts-x64\php.exe tests/phase15a-fee-setup-batch-a-mariadb-regression.php`
  - Expected: FAIL because `config/config.php` does not load `modules/payment/.env` before evaluating `paymentFeeSetupTabsEnabled()`.
- [ ] **Step 3: Implement canonical loader in `config/config.php`, health visibility in `SystemHealthService.php`, and env docs in `.env.example` & `docker-compose.yml`**

```php
if (!function_exists('paymentEnsureModuleEnvLoaded')) {
    function paymentEnsureModuleEnvLoaded(): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        $loaded = true;
        $loader = ROOT_PATH . '/modules/payment/config/env_loader.php';
        $envFile = ROOT_PATH . '/modules/payment/.env';
        if (is_file($loader)) {
            require_once $loader;
            if (function_exists('payment_load_env') && is_file($envFile)) {
                payment_load_env($envFile, false);
            }
        }
    }
}

if (!function_exists('paymentFeeSetupTabsEnabled')) {
    function paymentFeeSetupTabsEnabled(): bool
    {
        paymentEnsureModuleEnvLoaded();
        return strtolower(trim((string) sms2_env('PAYMENT_FEE_SETUP_TABS_ENABLED', ''))) === 'true';
    }
}
```
  - Also call `paymentEnsureModuleEnvLoaded();` inside `paymentSchoolSalesSellingEnabled()`.
  - Add `PAYMENT_FEE_SETUP_TABS_ENABLED=true` documentation to `modules/payment/.env.example` and `${PAYMENT_FEE_SETUP_TABS_ENABLED:-true}` to `docker-compose.yml` (`web-gateway` and `svc-fee-catalogue`).
  - Expose `'fee_setup_tabs_enabled' => function_exists('paymentFeeSetupTabsEnabled') ? paymentFeeSetupTabsEnabled() : false` in `SystemHealthService::readiness()`.
- [ ] **Step 4: Run `php -l` + `tests/payment-fee-setup-tabs-regression.php` + `tests/phase15a-fee-setup-batch-a-mariadb-regression.php`**
  - Expected: PASS on all enabled/disabled/precedence cases.

### Task A2: Seed `academic_calendar_lock (1)` in Schema & Additive SQL (`C-2`)

**Files:**
- Modify: `modules/payment/database/staging_payment_schema.sql:14-20`
- Create: `database/migrations/phase14/stage_e_fee_setup_hardening_additive.sql`
- Test: `tests/phase15a-fee-setup-batch-a-mariadb-regression.php`

**Interfaces:**
- Produces: Guaranteed `academic_calendar_lock.lock_id = 1` row in every fresh database created from `staging_payment_schema.sql` and in `stage_e_fee_setup_hardening_additive.sql`.

- [ ] **Step 1: Add fresh-DB test case to `tests/phase15a-fee-setup-batch-a-mariadb-regression.php`**
  - Create brand-new empty MariaDB 11.8.8 database `p15a_fresh_pay_test`, import ONLY `modules/payment/database/staging_payment_schema.sql`, instantiate `AcademicTermService`, and call `createAcademicYear()` + `createTerm()` + `openTerm()`.
- [ ] **Step 2: Run test to verify RED**
  - Expected: FAIL with `ACADEMIC_CALENDAR_LOCK_ROW_MISSING` before seeding.
- [ ] **Step 3: Add `INSERT IGNORE INTO academic_calendar_lock (lock_id) VALUES (1);` to `staging_payment_schema.sql` and create `database/migrations/phase14/stage_e_fee_setup_hardening_additive.sql`**
  - Place `INSERT IGNORE INTO `academic_calendar_lock` (`lock_id`) VALUES (1);` right after `CREATE TABLE IF NOT EXISTS `academic_calendar_lock`` in `staging_payment_schema.sql`.
  - Initialize `database/migrations/phase14/stage_e_fee_setup_hardening_additive.sql` with header comments, pre-flight audit query comments, and `INSERT IGNORE INTO `academic_calendar_lock` (`lock_id`) VALUES (1);` (Batch B appends `billing_basis` DDL + Tuition backfill to this same additive migration file).
- [ ] **Step 4: Re-run fresh-DB test on live MariaDB 11.8.8**
  - Expected: PASS — `createAcademicYear()`, `createTerm()`, and `openTerm()` succeed on a completely fresh schema import with zero manual SQL steps.

### Task A3: Least-Privilege Service-Account Grants (`H-2`) & Real D-4 Account Live Verification

**Files:**
- Modify: `database/migrations/d4-ten-service-db-users.sql:44-116`
- Create: `tests/phase15a-fee-setup-batch-a-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php` (register `phase15a`)

**Interfaces:**
- Produces: Exact minimum grants:
  - `GRANT SELECT, INSERT, UPDATE ON payment_db.payment_audit_outbox TO 'svc_fee_catalogue'@'%';`
  - `GRANT SELECT ON payment_db.fees TO 'svc_financial_core'@'%';`

- [ ] **Step 1: Add live MariaDB real-service-account test cases to `tests/phase15a-fee-setup-batch-a-mariadb-regression.php`**
  - Provision temporary D-4 service users (`svc_fee_catalogue` and `svc_financial_core` against disposable test schemas or via `d4-ten-service-db-users.sql` grant verification) and execute:
    1. `AcademicTermService::createAcademicYear()` + `FeeCatalogService::createGroup()` using `svc_fee_catalogue` PDO → assert audit rows land in `payment_audit_outbox`.
    2. `FeeSchedulePublishedReader::readForTerm()` using `svc_financial_core` PDO → assert `LEFT JOIN fees` succeeds.
    3. Negative RBAC test: `svc_fee_catalogue` attempting `INSERT INTO payments` and `svc_financial_core` attempting `UPDATE fees` → assert MariaDB denies with `SQLSTATE[42000]` / error `1142`.
- [ ] **Step 2: Run test to verify RED**
  - Expected: FAIL with MariaDB privilege error `1142` on `payment_audit_outbox` and `fees`.
- [ ] **Step 3: Apply the 2 exact least-privilege grants in `database/migrations/d4-ten-service-db-users.sql` and register `phase15a` in `scripts/run-phase-gate.php`**
- [ ] **Step 4: Run `phase1-d4-grants-and-compose-regression.php`, `phase1-d4-privileges-mariadb-regression.php`, `phase15a`, and full Unified CI Gate (`--with-mariadb`)**
  - Expected: **41 PASSED, 0 SKIPPED, 0 FAILED**.
- [ ] **Step 5: Commit Batch A on `feat/fee-setup-batch-a-deploy-config` and pause for user review before Batch B**
  - `git commit -m "fix(fee-setup): canonical env flag loading, calendar lock seed, and D-4 grants (Batch A)"`

---

## Batch B — Financial Domain Integrity (Release Blockers)

**Stacked Branch:** `feat/fee-setup-batch-b-domain-integrity` (branched from `feat/fee-setup-batch-a-deploy-config`)

### Task B1: Block Draft Edits & Activation for Archived Fee Groups (`H-3`)

**Files:**
- Modify: `modules/payment/includes/FeeScheduleVersionService.php:258-337, 515-535`
- Modify: `modules/payment/includes/FeeScheduleApiController.php` (map `GROUP_IS_ACTIVE` failure label if needed)
- Modify: `modules/payment/assets/js/fee-setup-schedule.js` (display human-readable label for `GROUP_IS_ACTIVE` check)
- Test: `tests/phase15b-fee-setup-batch-b-mariadb-regression.php`

**Interfaces:**
- Produces:
  - `FeeScheduleVersionService::updateDraft()` throws `FeeScheduleValidationException('GROUP_IS_ARCHIVED')` when parent group `status !== 'Active'`.
  - `FeeScheduleVersionService::activationChecks(array $v, array $term, array $group)` includes `['check' => 'GROUP_IS_ACTIVE', 'passed' => $group['status'] === 'Active', 'details' => ['group_status' => $group['status']]]`.
  - `FeeScheduleVersionService::activate()` rejects archived groups with `422 ACTIVATION_BLOCKED`.
  - `FeeScheduleVersionService::archiveDraft()` remains allowed for archived groups; historical `Active`/`Superseded` versions and `billing_items` remain untouched.

- [ ] **Step 1: Write failing live MariaDB test in `tests/phase15b-fee-setup-batch-b-mariadb-regression.php`**
  - Create Active group → activate v1 (Active) → create v2 Draft → archive parent Fee Group → assert:
    1. `updateDraft(v2)` throws `GROUP_IS_ARCHIVED`.
    2. `activationReadiness(v2)` returns `GROUP_IS_ACTIVE` with `passed === false`.
    3. `activate(v2)` throws `ACTIVATION_BLOCKED` and v1 remains `Active` (historical snapshot untouched).
    4. `archiveDraft(v2)` succeeds so leftover draft can be retired.
    5. Existing `billing_items` and `FeeSchedulePublishedReader` continue returning frozen v1 snapshot cleanly.
- [ ] **Step 2: Run test to verify RED**
  - Expected: FAIL (`updateDraft` and `activate` currently succeed on archived group's draft).
- [ ] **Step 3: Implement `$group = $this->lockGroup(...)` guard in `updateDraft()`, pass `$group` into `activationChecks($v, $term, $group)` (and update `activationReadiness()` caller), and add UI check label in `fee-setup-schedule.js`**
- [ ] **Step 4: Re-run `phase15b` + `tests/payment-fee-schedule-mariadb-regression.php`**
  - Expected: PASS (all existing 50 schedule tests + new H-3 assertions green).

### Task B2: Separate `billing_basis` (`FIXED`/`PER_UNIT`) from `excluded_from_enrollment_priority` (`H-4`, Option B1)

**Files:**
- Modify: `modules/payment/database/staging_payment_schema.sql:1227-1250`
- Modify: `database/migrations/phase14/stage_e_fee_setup_hardening_additive.sql`
- Modify: `modules/payment/includes/FeeCatalogService.php`
- Modify: `modules/payment/includes/FeeCatalogApiController.php`
- Modify: `modules/payment/includes/FeeScheduleVersionService.php`
- Modify: `modules/payment/includes/PublishedFeeScheduleReader.php`
- Modify: `modules/payment/includes/FeeSchedulePublishedReader.php`
- Modify: `modules/payment/includes/billing/PublishedScheduleBillingWriter.php:200-215`
- Modify: `modules/payment/assets/js/fee-setup-catalogue.js`
- Modify: `modules/payment/pages/accounting/fee-setup.php` (bump `fee-setup-catalogue.js` cache-buster)
- Modify: `tests/billing-published-schedule-writer-mariadb-regression.php` (update synthetic Tuition fixture to explicitly set `billing_basis = 'PER_UNIT'` while adding `FIXED + excluded=true` billed assertion)
- Test: `tests/phase15b-fee-setup-batch-b-mariadb-regression.php`

**Interfaces:**
- Schema: `fee_catalog_groups.billing_basis ENUM('FIXED','PER_UNIT') NOT NULL DEFAULT 'FIXED'`.
- `FeeCatalogService::createGroup()` / `updateGroup()`: accepts `'billing_basis' => 'FIXED'|'PER_UNIT'` (defaults to `'FIXED'` on create if omitted; rejects invalid strings with `INVALID_BILLING_BASIS`), returns `'billing_basis'` on every group row.
- `PublishedFeeScheduleReader` contract: every group array includes `'billing_basis' => 'FIXED'|'PER_UNIT'`.
- `PublishedScheduleBillingWriter::plan()`: skips with `'UNITS_UNAVAILABLE'` **ONLY** when `($group['billing_basis'] ?? 'FIXED') === 'PER_UNIT'`; `FIXED` groups with `excluded_from_enrollment_priority = true` are **billed** and snapshot `excluded_from_enrollment_priority_snapshot = 1` for payment allocation.

- [ ] **Step 1: Write failing live MariaDB tests in `tests/phase15b-fee-setup-batch-b-mariadb-regression.php`**
  - Test migration backfill: seed pre-migration groups (`Tuition Fees` with `excluded=1`, `RFID Card Fee` with `excluded=1`, `Laboratory Fees` with `excluded=0`), run `stage_e_fee_setup_hardening_additive.sql` twice (idempotency), assert `Tuition Fees` → `PER_UNIT`, `RFID Card Fee` → `FIXED`, `Laboratory Fees` → `FIXED`.
  - Test `PublishedScheduleBillingWriter` preview & commit:
    - `Laboratory Fees` (`FIXED`, `excluded=0`) → **billed**, `excluded_from_enrollment_priority_snapshot = 0`.
    - `RFID / Graduation / OJT` (`FIXED`, `excluded=1`) → **billed**, `excluded_from_enrollment_priority_snapshot = 1` (and skipped by `ENROLLMENT_PRIORITY` payment allocation while payable by `ALL_OUTSTANDING` / `SPECIFIC_ITEMS`).
    - `Tuition Fees` (`PER_UNIT`, `excluded=1`) → **skipped** with `skipped_reason = 'UNITS_UNAVAILABLE'`.
- [ ] **Step 2: Run test to verify RED**
  - Expected: FAIL (`billing_basis` missing; `RFID` skipped as `UNITS_UNAVAILABLE`).
- [ ] **Step 3: Implement schema column, additive SQL + Tuition backfill, `FeeCatalogService`, `FeeCatalogApiController`, `FeeScheduleVersionService`, `FeeSchedulePublishedReader`, `PublishedScheduleBillingWriter`, and `fee-setup-catalogue.js` UI selector**
  - In `PublishedScheduleBillingWriter.php:204-207`:
    ```php
    $line = $line + array_intersect_key($group, array_flip([
        'fee_group_version_id', 'category_code', 'fee_catalog_group_id',
        'group_name', 'allocation_priority', 'excluded_from_enrollment_priority', 'billing_basis',
    ]));
    $reason = null;
    if (!$groupMatches || ($line['programs'] !== null && !in_array($student->programCode, $line['programs'], true)) || ($line['year_levels'] !== null && !in_array($student->yearLevel, $line['year_levels'], true))) {
        $reason = 'NOT_APPLICABLE';
    } elseif (($group['billing_basis'] ?? 'FIXED') === 'PER_UNIT') {
        $reason = 'UNITS_UNAVAILABLE';
    }
    ```
  - In `fee-setup-catalogue.js`: add **Billing basis** radio/select (`FIXED` = "Fixed amount per term", `PER_UNIT` = "Per unit (requires Registrar unit load)") to `addGroup()` and `editGroup()`, render `<span class="fs-tag is-outline-gray ms-1">Per unit</span>` badge when `g.billing_basis === 'PER_UNIT'`.
- [ ] **Step 4: Run `phase15b`, `payment-fee-catalog-mariadb-regression.php`, `payment-published-fee-schedule-mariadb-regression.php`, and `payment-snapshot-allocation-mariadb-regression.php`**
  - Expected: All PASS.

### Task B3: Fix Read-Only (`fee.view`) JS Crash in Fee Catalogue (`H-1`)

**Files:**
- Modify: `modules/payment/assets/js/fee-setup-catalogue.js:300-315`
- Modify: `modules/payment/assets/js/fee-setup-common.js:180-195`
- Modify: `modules/payment/pages/accounting/fee-setup.php` (bump `fee-setup-common.js?v=4`, `fee-setup-catalogue.js?v=4`)
- Test: `tests/phase15b-fee-setup-batch-b-mariadb-regression.php`

**Interfaces:**
- Produces: Safe null-guarded `K.gate(root, button, ...)` and read-only-safe initialization in `fee-setup-catalogue.js` so `fee.view`-only users browse groups, breakdowns, and program codes with zero console `TypeError`.

- [ ] **Step 1: Write failing static/JS assertion in `tests/phase15b-fee-setup-batch-b-mariadb-regression.php`**
  - Assert `fee-setup-catalogue.js` guards `#fcCodeAdd` with `canManage && codeAddBtn` before calling `K.gate` / `addEventListener`, and `fee-setup-common.js` `gate()` checks `if (!root || !button) return function () {};`.
- [ ] **Step 2: Run test to verify RED**
- [ ] **Step 3: Implement null guards in `fee-setup-catalogue.js` & `fee-setup-common.js` and bump script versions in `fee-setup.php`**
- [ ] **Step 4: Run `php -l`, `phase15b`, and full MariaDB 11.8.8 Unified CI Gate (`--with-mariadb`)**
  - Expected: **42 PASSED, 0 SKIPPED, 0 FAILED**.
- [ ] **Step 5: Commit Batch B on `feat/fee-setup-batch-b-domain-integrity` and pause for user review before Batch C**
  - `git commit -m "feat(fee-setup): block archived group activation, separate billing_basis from enrollment priority, fix read-only JS (Batch B)"`

---

## Batch C — UX, Validation & Dark-Mode Polish (Quality Improvements)

**Stacked Branch:** `feat/fee-setup-batch-c-ux-polish` (branched from `feat/fee-setup-batch-b-domain-integrity`)

### Task C1: Service & Controller Validation Tightening (Medium #3, #5)

**Files:**
- Modify: `modules/payment/includes/FeeScheduleVersionService.php:455-465, 542-560`
- Modify: `modules/payment/includes/AcademicTermService.php:855-868`
- Modify: `modules/payment/includes/FeeCatalogApiController.php:75-85, 148-155`
- Modify: `modules/payment/includes/billing/ReadyBillingFactory.php:18-25`
- Test: `tests/phase15c-fee-setup-batch-c-mariadb-regression.php`

- [ ] **Step 1: Write failing tests in `tests/phase15c-fee-setup-batch-c-mariadb-regression.php`**
  - Copy Schedule succeeds when target term only has an `Archived` draft (`status IN ('Draft','Active')`).
  - `appliesInput()` rejects `all_programs: null` paired with non-empty `programs: ['BSIT']` (`INVALID_APPLICABILITY`).
  - `AcademicTermService::createAcademicYear()` rejects non-consecutive `2026-2020` and `2026-2099` (`INVALID_AY_CODE`).
  - `FeeCatalogApiController` returns `FEE_VIEW_REQUIRED` on unauthorized GET.
  - `ReadyBillingFactory` uses English message (`No Open academic term is available for billing.`).
- [ ] **Step 2: Run test to verify RED**
- [ ] **Step 3: Implement all 5 clean server-side validation fixes**
- [ ] **Step 4: Run `phase15c`, `payment-fee-copy-schedule-mariadb-regression.php`, `payment-academic-term-api-mariadb-regression.php`, and `payment-fee-catalog-mariadb-regression.php`**
  - Expected: All PASS.

### Task C2: Frontend Workflow, Double-Click Protection, Dark Mode & Responsive Polish (Medium #1, #2, #4, #6, #7)

**Files:**
- Modify: `modules/payment/assets/js/fee-setup-tabs.js` (defer initial `load()` until `terms` tab active; emit `sms:fee-setup-mutated`; refresh `state.terms` in `openDetails()`; add `STATEMENT_IN_PROGRESS` / `STATEMENT_REOPENED` labels; WAI-ARIA arrow-key tab navigation)
- Modify: `modules/payment/assets/js/fee-setup-catalogue.js` (emit `sms:fee-setup-mutated`; pass trigger button + persistent `ctx` to `archive_program_code`)
- Modify: `modules/payment/assets/js/fee-setup-schedule.js` (refresh on `schedule` tab when `state.dirty`; prune narrowed `l.programs`/`l.year_levels` + re-render on group scope toggle; pass trigger button + persistent `ctx` to `duplicate`; tighten `cents()` regex against leading zeros)
- Modify: `modules/payment/assets/css/fee-setup-tabs.css` (dark-mode overrides for `.fs-tag.is-*` and `.fs-chip.is-priority`; fix sticky `.fs-termbar.is-stuck` card collision; responsive `#tbTerm` `min-width: 0` on `<576px`)
- Modify: `modules/payment/pages/accounting/fee-setup.php` (bump CSS/JS cache-busters)
- Modify: `tests/payment-fee-setup-ui-r1-regression.php` (sync stale `?v=8` and `.payment-page-header` checks to `.mgr-header` + version regex)
- Modify: `scripts/run-phase-gate.php` (register `phase15c`)

- [ ] **Step 1: Add Batch C static & workflow assertions to `tests/phase15c-fee-setup-batch-c-mariadb-regression.php`**
- [ ] **Step 2: Implement JS, CSS, and UI R1 test updates cleanly**
- [ ] **Step 3: Run `tests/payment-fee-setup-ui-r1-regression.php`, `tests/payment-fee-setup-tabs-regression.php`, `tests/phase11b-accounting-admin-ui-regression.php`, `tests/phase14d-accounting-admin-phase4-ui-regression.php`, `phase15c`, and full MariaDB 11.8.8 Unified CI Gate**
  - Expected: **43 PASSED, 0 SKIPPED, 0 FAILED** + `payment-fee-setup-ui-r1-regression.php` PASS!
- [ ] **Step 4: Commit Batch C on `feat/fee-setup-batch-c-ux-polish` and pause for user review before Batch D**
  - `git commit -m "fix(fee-setup): cross-tab sync, scope pruning, validation hardening, and dark-mode polish (Batch C)"`

---

## Batch D — Full Regression, Adversarial Review & Release Validation (Required Release Gate)

**Branch:** `feat/fee-setup-batch-c-ux-polish` (whole-branch review `main..HEAD`)

### Task D1: Exhaustive Fresh-DB, Service-Account, Billing & Full-CI Verification

- [ ] **Step 1: Fresh Empty MariaDB 11.8.8 Installation Drill**
  - Import `staging_payment_schema.sql` into a clean empty schema and run `phase15a` + `phase15b` + `phase15c` + `payment-fee-catalog`, `payment-fee-schedule`, `payment-fee-copy-schedule`, `payment-published-fee-schedule`, `payment-academic-term-api`.
- [ ] **Step 2: Real Service DB-Account Verification**
  - Verify `svc_fee_catalogue` and `svc_financial_core` least-privilege positive AND negative tests under live MariaDB 11.8.8.
- [ ] **Step 3: Full Unified CI Gate (`scripts/run-phase-gate.php --with-mariadb`)**
  - Verify `43 PASSED, 0 SKIPPED, 0 FAILED` (zero skipped, zero failed, zero floats, zero protected-file violations).
- [ ] **Step 4: Independent Adversarial Whole-Branch Code Review (`requesting-code-review`)**
  - Dispatch a fresh `research` reviewer over `main..HEAD` covering RBAC, migration/rollback safety, MariaDB locking, monetary precision, `billing_basis` vs `excluded_from_enrollment_priority` correctness, cross-role regression (Cashier, Officer, Manager, MIS), and XSS/dark-mode polish.
  - Fix any Critical/Important findings and re-run the full gate until reviewer returns `APPROVED`.
- [ ] **Step 5: Present Release Sign-Off Package (`finishing-a-development-branch`)**
  - Present full diff summary, test evidence, and HostForge Production 2-step SQL runbook (Pre-Flight Audit SQL → Import `stage_e_fee_setup_hardening_additive.sql` into `payment_db` with **"Empty the database first" UNCHECKED** → Post-Migration Verification SQL).
  - Wait for explicit user approval before merging `--no-ff` to `main`, re-verifying the full gate on merged `main`, pushing to `origin/main`, and cleaning up the 3 merged feature branches.
