# Technical Specification — Fee Setup Production Hardening & Billing Eligibility Separation

**Date:** 2026-12-26  
**System:** SMS2 Payment Management System — Bestlink College of the Philippines  
**Target Module:** Accounting Admin Fee Setup (`Fee Schedule`, `Fee Catalogue`, `Academic Terms`) & Downstream Published Billing (`PublishedScheduleBillingWriter`)  
**Status:** Draft for Final User Review (Zero source, schema, or configuration changes made during planning)

---

## 1. Purpose & Verified Audit Baseline

An end-to-end source-code and live MariaDB 11.8.8 audit of the Fee Setup module confirmed that the core domain foundation is strong (zero floating-point monetary arithmetic, MariaDB 11.8.8 snapshot isolation, race-safe activations, forward-only Academic Term lifecycle, and permanent read-only freeze on legacy Fee Setup), with **289/289 checks passing** across seven dedicated Fee Setup suites (`39` Tabs, `26` Legacy Read-Only, `47` Catalogue + `10/10` rename races, `50` Schedule + `10/10` activation races, `22` Copy Schedule, `45` Published Reader + `5,434/5,434` concurrent reads, `60` Academic Terms API).

However, the audit identified **2 Critical (P0)**, **4 High (P1)**, and **7 Medium/UX** release blockers affecting deployment reliability, fresh database provisioning, service-account least privilege, archived-group lifecycle enforcement, read-only user stability, and billing eligibility semantics.

This specification defines the approved architecture, data model changes, migration/rollback strategy, RBAC/service-account boundaries, and four-batch remediation roadmap to bring Fee Setup to full production readiness while preserving 100% of existing financial data, historical fee versions, and student billing records.

---

## 2. Global Invariants & Non-Negotiable Constraints

1. **Zero Data Loss & Historical Preservation:** Existing `billing`, `billing_items`, `one_time_fee_ledger`, `fee_group_versions` (`Active`/`Superseded`/`Archived`), `fee_breakdown_lines`, and `payment_audit_outbox` records MUST remain completely untouched and readable.
2. **Zero Floating-Point Monetary Math:** All amounts remain string-validated `DECIMAL(10,2)` or exact integer centavos (`PaymentMoney` / `LedgerMoney`). Zero `(float)` or `floatval()` casts.
3. **Protected Shared Layout Components Untouched:** Do NOT modify `includes/sidebar.php`, `includes/header.php`, `includes/footer.php`, `includes/authentication.php`, `includes/scripts.php`, `includes/layout-start.php`, `includes/layout-end.php`, or `modules/payment/pages/mis_admin/*`.
   - **Authorized Config Exception (C-1):** `config/config.php` is modified ONLY inside `paymentFeeSetupTabsEnabled()` to invoke canonical, non-overwriting `payment_load_env()` before reading `PAYMENT_FEE_SETUP_TABS_ENABLED`, preserving OS/HostForge precedence and fail-closed semantics.
4. **No Scholarship / Discount Features:** SMS2 does not implement scholarship or discount workflows; none are added.
5. **Stacked Gated Delivery:** Execute strictly in 4 batches (`Batch A` → `Batch B` → `Batch C` → `Batch D`) on stacked feature branches off `main`, with targeted + full MariaDB 11.8.8 regression and explicit review gates. Never push directly to `origin/main` without final approval.

---

## 3. Architectural Design Reconciliation

### 3.1 Decision A — Explicit Feature Flag & Canonical Environment Loading (`C-1`)

**Problem Statement:**  
`paymentFeeSetupTabsEnabled()` in `config/config.php:108-112` reads `PAYMENT_FEE_SETUP_TABS_ENABLED` via `sms2_env()`. However, `modules/payment/.env` is only loaded inside `modules/payment/database/db_connect.php:4-5`. Because `config/config.php:233` (sidebar), `api/accounting/fee-schedule.php:35`, `api/accounting/fee-catalog.php:35`, and `api/accounting/academic-terms.php:48` evaluate `paymentFeeSetupTabsEnabled()` *before* loading `db_connect.php`—whereas `pages/accounting/fee-setup.php:20-23` loads `db_connect.php` *first*—setting the flag in `modules/payment/.env` causes the Fee Setup UI page to open while the sidebar still points to the frozen legacy page and all three Fee Setup APIs return `404 FEATURE_DISABLED`.

**Approved Architecture:**
1. **Single Canonical Loader (`paymentEnsureModuleEnvLoaded()`):**
   - Add an idempotent helper in `config/config.php` (using `static $loaded = false;`) that requires `modules/payment/config/env_loader.php` (if present) and calls `payment_load_env(ROOT_PATH . '/modules/payment/.env', false)` **once** before evaluating `PAYMENT_FEE_SETUP_TABS_ENABLED` (and `PAYMENT_SCHOOL_SALES_SELLING_ENABLED`).
   - Because `$overrideExisting = false` (`env_loader.php:37`), **OS / HostForge / Docker environment variables ALWAYS remain authoritative** and are never overwritten by local `.env` files.
2. **Fail-Closed Explicit Flag:**
   - `paymentFeeSetupTabsEnabled()` remains strictly fail-closed (`strtolower(trim((string) sms2_env('PAYMENT_FEE_SETUP_TABS_ENABLED', ''))) === 'true'`).
   - All consumers—sidebar (`config/config.php:233`), `fee-setup.php:23`, `fee-setup-configuration.php:37`, `accounting_admin/dashboard.php:81`, `api/accounting/fee-schedule.php:35`, `api/accounting/fee-catalog.php:35`, and `api/accounting/academic-terms.php:48`—resolve through this single function and are guaranteed to return identical results regardless of `db_connect.php` include order.
3. **Deployment Documentation & Readiness Visibility:**
   - Document `PAYMENT_FEE_SETUP_TABS_ENABLED=true` in `modules/payment/.env.example` and pass `${PAYMENT_FEE_SETUP_TABS_ENABLED:-true}` in `docker-compose.yml` (`web-gateway` and `svc-fee-catalogue`).
   - Surface non-secret boolean status `'fee_setup_tabs_enabled' => paymentFeeSetupTabsEnabled()` inside `SystemHealthService::readiness()` (`GET /health.php?mode=ready`) with a diagnostic warning (`warning: FEE_SETUP_TABS_DISABLED_WHILE_LEGACY_FROZEN`) if `false`, without failing container liveness.

---

### 3.2 Decision C-2 — Idempotent `academic_calendar_lock` Seed & Fresh DB Provisioning

**Problem Statement:**  
`AcademicTermService.php:529-530` locks `SELECT lock_id FROM academic_calendar_lock WHERE lock_id = 1 FOR UPDATE` on every Academic Year and Academic Term mutation, throwing `LogicException('ACADEMIC_CALENDAR_LOCK_ROW_MISSING')` (HTTP 500) if absent. `modules/payment/database/staging_payment_schema.sql:14-18` creates the table without inserting `lock_id = 1`, breaking all fresh Docker/Staging/Production database installs.

**Approved Architecture:**
1. Append idempotent seed immediately after `academic_calendar_lock` DDL in `modules/payment/database/staging_payment_schema.sql`:
   ```sql
   INSERT IGNORE INTO `academic_calendar_lock` (`lock_id`) VALUES (1);
   ```
2. Include the identical idempotent seed in the Production additive migration script (`database/migrations/phase14/stage_e_fee_setup_hardening_additive.sql`) so existing Staging/Production databases are also guaranteed to hold `lock_id = 1`.
3. Validate by provisioning a **completely empty disposable MariaDB 11.8.8 database** from `staging_payment_schema.sql` alone (no pre-existing rows) and executing full `AcademicTermService` create/open/close/archive mutations.

---

### 3.3 Decision H-2 — Least-Privilege Service-Account Grants (`d4-ten-service-db-users.sql`)

**Problem Statement:**
- `svc_fee_catalogue` lacks `SELECT, INSERT, UPDATE` on `payment_db.payment_audit_outbox`, causing all Fee Catalogue, Fee Schedule, and Academic Term mutations to fail under D-4 least-privilege credentials.
- `svc_financial_core` lacks `SELECT` on `payment_db.fees`, causing `FeeSchedulePublishedReader::scheduleRows()` (`LEFT JOIN fees f ON f.fee_id = l.fee_id`) to fail under D-4 credentials.

**Approved Architecture:**
Grant ONLY the exact minimum required privileges in `database/migrations/d4-ten-service-db-users.sql`:
- `GRANT SELECT, INSERT, UPDATE ON payment_db.payment_audit_outbox TO 'svc_fee_catalogue'@'%';`
- `GRANT SELECT ON payment_db.fees TO 'svc_financial_core'@'%';`
- Verify using **real MariaDB 11.8.8 `svc_fee_catalogue` and `svc_financial_core` accounts** (not `root`) that:
  1. Fee Setup writes succeed AND write durable rows to `payment_audit_outbox`.
  2. `FeeSchedulePublishedReader` reads succeed under `svc_financial_core`.
  3. Cross-boundary writes (e.g., `svc_fee_catalogue` writing to `payments` or `billing`, or `svc_financial_core` writing to `fees`) remain strictly **DENIED** by MariaDB.

---

### 3.4 Decision B (Option B1) — Billing Eligibility vs Enrollment Payment Priority (`H-4`)

**Problem Statement:**  
Currently, `fee_catalog_groups.excluded_from_enrollment_priority` is overloaded to control two distinct domain concepts:
1. **Payment Allocation Priority** (`PaymentAllocationService` / `ENROLLMENT_PRIORITY` context): whether a billed fee participates in automatic enrollment-downpayment allocation.
2. **Billing Eligibility / Unit Dependency** (`PublishedScheduleBillingWriter.php:207`): `elseif ($group['excluded_from_enrollment_priority']) $reason = 'UNITS_UNAVAILABLE';` skips ALL lines of any excluded group during billing.

As a result, fixed non-tuition fees marked *"Not included in enrollment payments"* (e.g., RFID Fee, Graduation Fee, OJT Fee) are silently skipped during Individual and Bulk Billing as `UNITS_UNAVAILABLE`.

**Approved Domain Separation Model:**

| Concept | Owner Column / Rule | Responsibilities |
|---|---|---|
| **Billing Basis** | `fee_catalog_groups.billing_basis` (`ENUM('FIXED','PER_UNIT') NOT NULL DEFAULT 'FIXED'`) | Controls whether billing requires external enrolled unit counts (`PER_UNIT` → skipped as `UNITS_UNAVAILABLE` until Registrar unit data is connected; `FIXED` → billed using the published schedule amount whenever applicable). |
| **Fee Applicability** | `fee_group_versions` & `fee_breakdown_lines` (`programs`, `year_levels`, `behavior = One-Time`) | Controls *which students* qualify for each group/breakdown line (`NOT_APPLICABLE`, `ALREADY_BILLED`, `ALREADY_CHARGED`). |
| **Enrollment Payment Priority** | `fee_catalog_groups.excluded_from_enrollment_priority` (`TINYINT(1)`) → snapshotted to `billing_items.excluded_from_enrollment_priority_snapshot` | Persists whether a billed fee is flagged as excluded from enrollment downpayment (`0` = included; `1` = excluded). **NEVER skips billing.** *(See Phased Allocation Boundary below for Batches A–D vs follow-up `PaymentAllocationService` behavior.)* |
| **Payment Allocation Order** | `fee_catalog_groups.allocation_priority` → snapshotted to `billing_items.allocation_priority_snapshot` | Controls tie-breaking priority order among eligible billed groups during payment allocation. |

**Illustrative Matrix Under Approved Model:**

| Fee Group Example | `billing_basis` | `excluded_from_enrollment_priority` | Billed in Term Assessment? | Included in Enrollment Priority Downpayment? |
|---|---|---|---|---|
| Tuition (Per-Unit) | `PER_UNIT` | `1` (Excluded) | Skipped (`UNITS_UNAVAILABLE`) until Registrar unit counts exist | No |
| Tuition (Flat-Rate) | `FIXED` | `1` (Excluded) | **Yes** (if applicable) | No |
| Laboratory Fee | `FIXED` | `0` (Included) | **Yes** (if applicable) | Yes |
| RFID / Graduation / OJT Fee | `FIXED` | `1` (Excluded) | **Yes** (if applicable) | No |

**Existing Tuition Record Audit & Safe Backfill Protocol (Mandatory Before Defaulting):**
1. **Pre-Migration Audit Query (Read-Only):** Before executing DDL on Staging/Production, run:
   ```sql
   SELECT fee_catalog_group_id, group_code, category_code, group_name,
          excluded_from_enrollment_priority, status
   FROM fee_catalog_groups
   WHERE excluded_from_enrollment_priority = 1
      OR LOWER(group_name) LIKE '%tuition%'
   ORDER BY status, fee_catalog_group_id;
   ```
2. **Additive Column DDL (MariaDB 11.8.8 Safe & Idempotent):**
   ```sql
   ALTER TABLE `fee_catalog_groups`
     ADD COLUMN IF NOT EXISTS `billing_basis` ENUM('FIXED','PER_UNIT') NOT NULL DEFAULT 'FIXED'
     AFTER `excluded_from_enrollment_priority`;
   ```
3. **Deterministic Tuition Backfill:**
   - Only existing groups that explicitly represent Tuition (`LOWER(TRIM(group_name)) LIKE '%tuition%'` AND `excluded_from_enrollment_priority = 1`) are classified as `billing_basis = 'PER_UNIT'` during the one-time additive migration—preserving existing `AC-20.08` behavior for legacy Tuition groups while immediately unblocking non-tuition excluded groups (RFID, Graduation, OJT, Special Fees) as `'FIXED'`.
   - Operators verify the audit query output and can adjust any flat-rate Tuition group to `'FIXED'` through the Fee Catalogue **Edit Group** dialog (audited in `payment_audit_outbox`).
4. **Backward Compatibility & API Contract:**
   - `FeeCatalogService::createGroup()` accepts `billing_basis` (`'FIXED'|'PER_UNIT'`, defaulting to `'FIXED'` if omitted by legacy callers/tests so existing API consumers do not break, and validating strictly against `['FIXED', 'PER_UNIT']` when provided).
   - `FeeCatalogService::updateGroup()` allows changing `billing_basis` with audit before/after state.
   - `FeeSchedulePublishedReader` reads `g.billing_basis` strictly from `fee_catalog_groups.billing_basis` in the migrated schema and exposes `'billing_basis' => 'FIXED'|'PER_UNIT'` in the published schedule contract (`PublishedFeeScheduleReader.php`).
   - `PublishedScheduleBillingWriter::plan()` replaces `elseif ($group['excluded_from_enrollment_priority']) $reason = 'UNITS_UNAVAILABLE';` with `elseif (($group['billing_basis'] ?? 'FIXED') === 'PER_UNIT') $reason = 'UNITS_UNAVAILABLE';`.
   - `fee-setup-catalogue.js` adds a clear **Billing Basis** selector (`Fixed amount per term` vs `Per unit — requires Registrar unit load`) in **Add Group** and **Edit Group**, plus a subtle chip (`Per unit`) on `PER_UNIT` groups.
5. **Phased Allocation Boundary (Batches A–D vs Follow-Up Allocation Policy):**
   - **Completed in Batches A–D (Billing-Eligibility Separation):** `billing_basis = 'FIXED'|'PER_UNIT'` now governs `UNITS_UNAVAILABLE` skipping in `PublishedScheduleBillingWriter`. Groups configured as `FIXED` with `excluded_from_enrollment_priority = 1` (e.g., RFID, Graduation, OJT) are now billed in Term Assessment and persist `billing_items.excluded_from_enrollment_priority_snapshot = 1`.
   - **Preserved Unchanged in Batches A–D (FS-T14 Safety):** Existing FS-T14 TU-1/TU-2/TU-3 allocation behavior in `modules/payment/includes/PaymentAllocationService.php` and `modules/payment/api/fetch_collection_billing.php:75` (`is_tuition_group`) is intentionally preserved unchanged in this release so immutable snapshot allocation parity remains intact.
   - **Tracked Follow-Up (Requires Owner Sign-Off):** Updating `PaymentAllocationService.php` `ENROLLMENT_PRIORITY` filtering and `fetch_collection_billing.php:75` (`is_tuition_group`) together with `tests/payment-snapshot-allocation-mariadb-regression.php` is tracked as an explicit follow-up allocation-policy decision for owner sign-off.

---

### 3.5 Decision C — Archived Fee Group Lifecycle Firewall (`H-3`)

**Problem Statement:**  
`FeeScheduleVersionService::createDraft()` and `duplicateAsDraft()` reject archived groups (`GROUP_IS_ARCHIVED`), but `updateDraft()`, `activationChecks()`, and `activate()` do not verify `$group['status'] === 'Active'`. A draft created before a group was archived can still be edited and activated into live billing.

**Approved Architecture:**
1. **`updateDraft()` (`FeeScheduleVersionService.php:266`):** Capture `$group = $this->lockGroup((int) $hint['fee_catalog_group_id']);` and enforce `if ($group['status'] !== 'Active') throw new FeeScheduleValidationException('GROUP_IS_ARCHIVED');`.
2. **`activationChecks()` (`FeeScheduleVersionService.php:515`):** Pass locked `$group` and add check `'GROUP_IS_ACTIVE' => ['passed' => $group['status'] === 'Active', 'details' => ['group_status' => $group['status']]]`.
3. **`activate()` (`FeeScheduleVersionService.php:305`):** Passes `$group` into `activationChecks($v, $term, $group)`; if archived, throws `422 ACTIVATION_BLOCKED` with `GROUP_IS_ACTIVE: false` and writes zero mutations.
4. **Preserved History & Cleanup:**
   - `archiveDraft()` remains **permitted** on Drafts belonging to an archived group so Accounting Admin can retire orphaned drafts cleanly.
   - `FeeSchedulePublishedReader`, `history()`, and all `billing` / `billing_items` queries continue reading historical `Active` / `Superseded` versions and frozen `group_name_snapshot` values untouched.

---

### 3.6 Decision H-1 — Read-Only (`fee.view`) JS Crash Fix

**Problem Statement:**  
`fee-setup.php:458-471` omits `#fcCode`, `#fcCodeName`, `#fcCodeReason`, and `#fcCodeAdd` when `$canManageFees === false`, but `fee-setup-catalogue.js:305-307` unconditionally passes `$('fcCodeAdd')` (`null`) to `K.gate(...)` and attaches a click listener, throwing an uncaught `TypeError` before `load()` runs.

**Approved Architecture:**
- Guard program-code form gate & click handler in `fee-setup-catalogue.js` with `var codeAddBtn = $('fcCodeAdd'); if (canManage && codeAddBtn) { ... }`.
- Also add defensive null guard inside `fee-setup-common.js` `K.gate()` (`if (!root || !button) return function () {};`) so optional management controls can never crash read-only screens.
- Verify both `fee.view`-only AND `fee.view + fee.manage + fee.activate + academic_term.manage` sessions independently.

---

### 3.7 Batch C — UX, Validation & Dark-Mode Improvements (All 7 Medium Findings)

1. **Cross-Tab Live Refresh & Deferred Terms Load (`fee-setup-schedule.js`, `fee-setup-tabs.js`):**
   - Emit lightweight custom event `sms:fee-setup-mutated` (`detail: { source: 'terms'|'catalogue' }`) after successful mutations in `fee-setup-tabs.js` and `fee-setup-catalogue.js`; `fee-setup-schedule.js` marks `state.dirty = true` and reloads cleanly when the user switches back to `schedule`.
   - Defer initial `fee-setup-tabs.js` `load()` until the `terms` tab is active (preventing Academic Terms error popups when landing on `schedule` or `catalogue`).
2. **Edit Draft Modal Narrowed-Scope Pruning (`fee-setup-schedule.js`):**
   - When toggling group `Programs` (`c === 'prog'`) or `Year levels` (`c === 'year'`), prune removed values from any narrowed line's `l.programs` / `l.year_levels` arrays and re-render the narrowed line chips so hidden stale values can never cause `422 LINE_WIDENS_GROUP_SCOPE`.
3. **Copy Schedule Ignoring Archived-Only Target Drafts (`FeeScheduleVersionService.php:457`):**
   - Update `copyPlan()` subquery to `WHERE x.fee_catalog_group_id = v.fee_catalog_group_id AND x.academic_term_id = ? AND x.status IN ('Draft', 'Active')` so archiving an unused draft in the target term does not permanently block Copy Schedule.
4. **Double-Click Busy Protection (`fee-setup-schedule.js`, `fee-setup-catalogue.js`):**
   - Pass the trigger button element and a per-action correlation context object (`ctx`) to `K.submit()` for `duplicate` ("Make a new draft") and `archive_program_code`, disabling the trigger while in-flight (complementing server-side `X-Correlation-Id` idempotency).
5. **Service & Controller Validation Tightening:**
   - `FeeScheduleVersionService::appliesInput()`: reject `$flag === null && $list !== []` with `INVALID_APPLICABILITY`.
   - `AcademicTermService::ayCode()`: enforce `$year2 === $year1 + 1` (rejecting `2026-2020` or `2026-2099`).
   - `FeeCatalogApiController`: return `FEE_VIEW_REQUIRED` (not `FEE_MANAGE_REQUIRED`) on unauthorized GET requests.
6. **Dark Mode, Sticky Toolbar & Mobile Overflow (`fee-setup-tabs.css`):**
   - Add `[data-theme="dark"]` high-contrast overrides for `.fs-tag.is-gray`, `.fs-tag.is-green`, `.fs-tag.is-amber`, `.fs-tag.is-blue`, `.fs-tag.is-outline-gray`, and `.fs-chip.is-priority`.
   - Scope `.fs-toolbar-sticky.is-stuck` cleanly so `.fs-termbar` keeps its card border/radius without colliding with `100vmax` full-bleed shadows.
   - Change `.fs-termbar #tbTerm` to `min-width: 0; width: 100%; max-width: 18rem;` on narrow screens (`<= 575.98px`) to prevent `<380px` horizontal overflow.
7. **Close-Blocker Labels, Copy Consistency & UI R1 Test Sync:**
   - Add `STATEMENT_IN_PROGRESS` and `STATEMENT_REOPENED` labels in `fee-setup-tabs.js`, standardize `ReadyBillingFactory.php:21` to plain English, tighten `cents()` regex in `fee-setup-schedule.js` against leading zeros (`0100.00`), refresh `state.terms` in `openDetails()`, and sync `tests/payment-fee-setup-ui-r1-regression.php` to current `.mgr-header` + version pattern.

---

## 4. Migration Safety & Rollback Strategy

### 4.1 Additive Production Migration (`database/migrations/phase14/stage_e_fee_setup_hardening_additive.sql`)
- Strictly additive, zero destructive statements (`DROP`, `TRUNCATE`, `DELETE`); the lock-row seed (`INSERT IGNORE`) and column DDL (`ADD COLUMN IF NOT EXISTS`) are idempotent, while the Tuition backfill `UPDATE` is a **one-time** pre-deploy step:
  1. `INSERT IGNORE INTO academic_calendar_lock (lock_id) VALUES (1);`
  2. `ALTER TABLE fee_catalog_groups ADD COLUMN IF NOT EXISTS billing_basis ENUM('FIXED','PER_UNIT') NOT NULL DEFAULT 'FIXED' AFTER excluded_from_enrollment_priority;`
  3. Targeted one-time Tuition backfill:
     ```sql
     UPDATE fee_catalog_groups
     SET billing_basis = 'PER_UNIT'
     WHERE billing_basis = 'FIXED'
       AND excluded_from_enrollment_priority = 1
       AND LOWER(TRIM(group_name)) LIKE '%tuition%';
     ```
- **Mandatory Deploy Order — SQL MUST Precede PHP:**
  - `database/migrations/phase14/stage_e_fee_setup_hardening_additive.sql` **MUST be imported into `payment_db` BEFORE pushing/deploying PHP to `origin/main`**.
  - **Why SQL-after-PHP fails:** `FeeCatalogService`, `FeeScheduleVersionService`, and `FeeSchedulePublishedReader` explicitly `SELECT ... billing_basis` from `fee_catalog_groups`, which fails with MariaDB error `1054` (`Unknown column 'billing_basis' in 'field list'`) if the column is absent.
  - **Why SQL-before-PHP is 100% safe:** Existing (pre-release) PHP uses explicit `SELECT` column lists that ignore the added `billing_basis` column, and `NOT NULL DEFAULT 'FIXED'` covers all existing `INSERT` statements cleanly.
- **One-Time Tuition Backfill Warning:** Run `stage_e_fee_setup_hardening_additive.sql` **ONCE** before deploying PHP. Do **NOT** re-run the Tuition `UPDATE` statement after manually switching any Tuition group from `PER_UNIT` to `FIXED` in Fee Catalogue, as re-running it would revert excluded `%tuition%` groups back to `PER_UNIT`.
- **Mandatory HostForge sequence:** (1) Run read-only Pre-Flight Tuition Audit query → (2) Import `stage_e_fee_setup_hardening_additive.sql` **ONCE** into `payment_db` (`hf_db_bfim0j6t`, **"Empty the database first" UNCHECKED**) → (3) Verify Post-Migration query → (4) Push merged PHP release to `origin/main`.

### 4.2 Rollback Strategy (Zero Data Loss)
- **Code Rollback:** `git revert -m 1 <merge-sha>` on `main` immediately restores prior PHP/JS/CSS behavior without touching any database rows.
- **Database Rollback (Non-Destructive):**
  - Keep `academic_calendar_lock (lock_id = 1)` in place (required by all versions of `AcademicTermService`).
  - Leave `fee_catalog_groups.billing_basis` in place during code revert (old code never reads it; avoids locking/copying the table). Only if a full schema rollback is explicitly requested in a maintenance window, drop `billing_basis` via `ALTER TABLE fee_catalog_groups DROP COLUMN IF EXISTS billing_basis;`—which affects zero `fee_group_versions` or `billing_items`.

---

## 5. Security, RBAC & Verification Coverage

| Gate / Verification Dimension | Concrete Test Coverage |
|---|---|
| Feature Flag & `.env` Load Order (`C-1`) | Automated test toggling `PAYMENT_FEE_SETUP_TABS_ENABLED` via OS env vs `.env` file (`true` / `false` / unset) across sidebar, `fee-setup.php`, and all 3 APIs + `SystemHealthService::readiness()`. |
| Fresh Empty DB Install (`C-2`) | Create brand-new empty MariaDB 11.8.8 schema directly from `staging_payment_schema.sql`, assert `academic_calendar_lock (1)` exists, run full `AcademicTermService` lifecycle. |
| Real D-4 Service Accounts (`H-2`) | Connect as live MariaDB `svc_fee_catalogue` and `svc_financial_core` accounts (not `root`); verify Fee Setup writes + `payment_audit_outbox` rows, verify `FeeSchedulePublishedReader` JOIN `fees`, and assert forbidden cross-table writes fail with MariaDB `1142` (`ER_TABLEACCESS_DENIED_ERROR`). |
| Archived Group Firewall (`H-3`) | Live MariaDB test: create group → create draft → archive group → verify `updateDraft()` returns `GROUP_IS_ARCHIVED`, `activationChecks()` fails `GROUP_IS_ACTIVE`, `activate()` returns `ACTIVATION_BLOCKED`, `archiveDraft()` succeeds, and pre-existing `Active` versions + `billing_items` remain intact. |
| Billing Basis vs Enrollment Priority (`H-4`) | Live MariaDB Bulk & Individual Billing tests: `FIXED` + `excluded=true` (RFID/Graduation/OJT) IS billed with `excluded_from_enrollment_priority_snapshot = 1` (exact centavo `ALL_OUTSTANDING` allocation verified); `PER_UNIT` + `excluded=true` (Tuition) is skipped as `UNITS_UNAVAILABLE`; `FIXED` + `excluded=false` (Lab) IS billed with `excluded_from_enrollment_priority_snapshot = 0`. Existing FS-T14 TU-1/TU-2/TU-3 `PaymentAllocationService.php` allocation behavior and `fetch_collection_billing.php:75` remain unchanged in Batches A–D; updating `ENROLLMENT_PRIORITY` filtering and `is_tuition_group` alongside `tests/payment-snapshot-allocation-mariadb-regression.php` is tracked as a follow-up allocation-policy decision for owner sign-off. |
| Read-Only `fee.view` UI (`H-1`) | Static & DOM/JS syntax guard verifying `fee-setup-catalogue.js` never dereferences `#fcCodeAdd` when `$canManageFees === false`, plus RBAC API checks (`FEE_VIEW_REQUIRED` vs `FEE_MANAGE_REQUIRED`). |
| Full Regression Gate (`Batch D`) | All 40+ Unified CI Gate suites + all 7 dedicated Fee Setup & Academic Term MariaDB 11.8.8 suites + independent whole-branch adversarial code review. |
