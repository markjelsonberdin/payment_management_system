# RBAC-EV: RBAC Evidence for G0-01 to G0-04 (SPEC-02 rev 5) — Report

| Field | Value |
|---|---|
| Task | RBAC-EV (`plans/RBAC-EV_Scope.md` rev 3). One task |
| Authorization | Owner, 2026-11-29: RE-1 = A, RE-2 = C, RE-3 = A, RE-4 = A. Dev-only Core migration on the recorded local Core databases. Local commit only; not pushed |
| Branch | `security/rbac-ev-evidence`, from `origin/rebuild/future-payment-system` @ **`96a8fffe00fb33a7266f70fc400b6e5b3eb99c15`** (S0-2c-M merge; `177e957` is an ancestor and `git diff --quiet 177e957 96a8fff` holds) |
| Spec | SPEC-02 rev 5 (APPROVED: R-1 to R-7; SC-4 approved 2026-11-29; R-2 staffing as an owner assumption; RE-1 `report.admin_dashboard.view`) |
| Servers | MariaDB **11.8.8** (`innodb_snapshot_isolation` ON, production `sql_mode`, `+08:00`) and XAMPP MariaDB **10.4.32**, both on 127.0.0.1:3307, one at a time. PHP 8.2.12 CLI (lab) and PHP 8.2.12 CGI (XAMPP, has ZipArchive) |
| Governance | G0: **NO-GO**, P1: **UNAUTHORIZED** — unchanged. No production, no HostForge, no real data. No PMS payment database was written |

## 1. Decisions applied

| ID | Decision | Where |
|---|---|---|
| R-4 | `billing.bulk.approve`, `payment.verify`, `ar.manage`, `payment.reconciliation.exception.approve` removed from the `accounting_admin` bundle. All four kept in the not-implemented list **and** the explicit-grant list (`billing.bulk.approve`, `ar.manage`, `payment.verify` were added to the explicit-grant list, `billing.bulk.approve` to the not-implemented list, so all four are in both). Alias `payment.managed_bulk_approve` kept; it always denies | `includes/authentication.php` |
| RE-1 = A | New `report.admin_dashboard.view`, implemented, Accounting Admin bundle only, no grant row needed. Gates the Admin dashboard page **and** its JSON refresh (same file, same gate) together with `report.view`; the menu entry uses it | `pages/accounting_admin/dashboard.php:15`, `config/config.php:186` |
| RE-2 = C | Forward, reversible Core migration `payment-retired-permission-grants-*` (dev and test Core only). Old migrations not edited. Seed no longer creates the retired row. Production clean-up listed as a G0 deploy step | `database/migrations/`, `database/pms_core_schema.sql`, `PHASE_1_HANDOFF_CHECKLIST.md` |
| RE-3 = A | Layer 1 (every SPEC-02 §5 cell, function level) + layer 2 (API level, real endpoints) | `tests/payment-rbac-matrix-spec02-regression.php`, `tests/payment-rbac-api-spec02-mariadb-regression.php` |
| RE-4 = A | Unaudited denials reported as `FINDING:`, not fixed | §7 |

The MIS role-permission page builds its list from the bundles (`paymentPermissionCatalog()`): checked with `PaymentPermissionMatrixService::load()` — `report.admin_dashboard.view` appears and is **allowed for the Accounting Admin only** (denied for MIS, Officer, Cashier); the four retired permissions and the alias appear for **nobody**. No other UI change, no banner. The sidebar's Dashboard link is chosen by role (`includes/sidebar.php:100-105`) and skips dashboard slugs in the menu loop (`:178`, `:208`), so it reads no permission; unchanged.

## 2. Pre-flight

| Step | Result |
|---|---|
| 1. One session; no leftover `php` / `mariadbd` | PASS |
| 2. `git status --porcelain` empty | PASS |
| 3. Base | `origin/rebuild/future-payment-system` = `96a8fff` (`git ls-remote`). The local tracking ref was stale (the worktree's fetch refspec does not cover this branch); it was updated with an explicit fast-forward `git fetch origin rebuild/future-payment-system:refs/remotes/origin/rebuild/future-payment-system`. Ancestor and tree checks PASS. Branch created; it did not exist |
| 4. Inventory | Matches the expected list; nothing else grants or checks the four permissions or the alias (§3) |
| 5. Baseline 11.8.8 (full suite) | **91 tests: 84 PASS, 0 FAIL, 7 NOT RUN** (same as S0-2c). Role matrix 226, MIS-9 138, remediation 24, money suites as in S0-2c (`logs\rbac-ev-baseline-11.8.8\`) |
| 6. Core databases | Recorded: **dev `pms_core_db`** (11.8.8 and 10.4.32) and **test `pms_core_db_ui_test`** (11.8.8 only; 10.4.32 has none). Counts and backups in §4 |

## 3. Inventory (four retired permissions and alias `payment.managed_bulk_approve`)

| Place | Use |
|---|---|
| `includes/authentication.php:1820` | Accounting Admin bundle (all four) — **removed** |
| `includes/authentication.php:1786` | alias `payment.managed_bulk_approve` → `billing.bulk.approve` — kept |
| `includes/authentication.php:485` | explicit-grant list (`payment.reconciliation.exception.approve`) — kept; the other three added |
| `includes/authentication.php:1797-1803` | not-implemented list (`ar.manage`, `payment.verify`, `payment.reconciliation.exception.approve`) — kept; `billing.bulk.approve` added |
| `modules/payment/pages/accounting_admin/dashboard.php:15` | dashboard gate `billing.bulk.approve` — **replaced** by `report.admin_dashboard.view` |
| `config/config.php:186` | menu entry permission — **replaced** |
| `includes/sidebar.php:100-105, 178, 208` | no permission (role-based link, dashboard slugs skipped) |
| `database/pms_core_schema.sql:209` | seed row `accounting_admin` / `payment.reconciliation.exception.approve` — **removed** |
| `database/migrations/payment_reconciliation_permissions.sql:10` (+ `:22` its own check, `.md`, `_rollback.sql:12`) | historical; **not edited**; named in the new `-impact.md` |
| tests `payment-accounting-role-matrix-regression.php:31-45,53-54,171`, `payment-academic-term-service-mariadb-regression.php:177`, `payment-mis9-final-hardening-regression.php:61-62`, `payment-rbac-enforcement-remediation-regression.php:15` | updated (§6) |

## 4. Core databases (counts only, no user data)

`role_permissions` (`SHOW CREATE TABLE` identical on all three: `id` INT UNSIGNED PK, `role_key` VARCHAR(40), `module_key` VARCHAR(60), `granted` TINYINT(1), `updated_at` DATETIME ON UPDATE; `UNIQUE (role_key, module_key)`; FK `role_key` → `roles` ON DELETE CASCADE; utf8mb4_unicode_ci). No triggers on it, no table references it.

| Server / database | Rows | Per role (admin / officer / cashier / MIS / student) | Retired-permission rows before |
|---|---|---|---|
| 11.8.8 `pms_core_db` (dev) | 30 | 7 / 13 / 8 / 1 / 1 | **1**: `accounting_admin` / `payment.reconciliation.exception.approve`, granted 1 |
| 11.8.8 `pms_core_db_ui_test` (test) | 30 | 7 / 13 / 8 / 1 / 1 | **1**: same row |
| 10.4.32 `pms_core_db` (dev) | 30 | 7 / 13 / 8 / 1 / 1 | **1**: same row |
| 10.4.32 `sms2_core_test` — **not recorded, not changed** | 55 | — | **4**: `accounting_admin` / all four, granted 1 (read-only count; see §9) |

Backups (mysqldump of `role_permissions` only, outside the repository, `D:\Payment-Rebuild-Lab\backups\`): `pms_core_db-role_permissions-11.8.8-pre-RBAC-EV-20261130.sql` (5,786 B), `pms_core_db_ui_test-role_permissions-11.8.8-pre-RBAC-EV-20261130.sql` (5,794 B), `pms_core_db-role_permissions-10.4.32-pre-RBAC-EV-20261130.sql` (5,720 B).

## 5. Migration evidence (`payment-retired-permission-grants`)

Guard in every script: `DATABASE()` must be `pms_core_db` or `pms_core_db_ui_test`, connection from localhost, `role_permissions` present; the migration refuses when the backup table exists (already applied). Target = rows whose key folds (lower case, trailing spaces ignored, as `smsPermissionKeyFold`) to one of the five keys. The backup table's comment records the row count and SHA-256 of the target rows, so the rollback can prove completeness. See `database/migrations/payment-retired-permission-grants-impact.md`.

Sequence on each recorded database: preflight → migration → validation → rollback → preflight → migration → validation → re-apply (must refuse). Logs: `logs\rbac-ev-migration-11.8.8\`, `logs\rbac-ev-migration-10.4.32\`.

| Server / database | Preflight | Migration | Validation | Rollback | Preflight after rollback | Migration | Validation | Re-apply |
|---|---|---|---|---|---|---|---|---|
| 11.8.8 `pms_core_db_ui_test` | READY, target 1, other 29 | APPLIED 1 / copied 1 / deleted 1 | **8/8** | RESTORED 1, backup dropped | identical to the first | APPLIED 1/1/1 | **8/8** | refused "already applied" |
| 11.8.8 `pms_core_db` | READY, 1 / 29 | APPLIED 1/1/1 | **8/8** | RESTORED 1 | identical | APPLIED 1/1/1 | **8/8** | refused |
| 10.4.32 `pms_core_db` | READY, 1 / 29 | APPLIED 1/1/1 | **8/8** | RESTORED 1 | identical | APPLIED 1/1/1 | **8/8** | refused |

Final state of all three: **applied** (retired row in the backup table, 29 other rows unchanged — validated again 8/8 against the first preflight values after all tests).

## 6. Tests (exit 0 = PASS, 77 = NOT RUN, other = FAIL)

| Test | 11.8.8 | 10.4.32 | What |
|---|---|---|---|
| `payment-rbac-matrix-spec02-regression` (new, layer 1) | **PASS 894** | **PASS 894** | Every SPEC-02 §5 cell × 4 roles × {no row, granted 1, granted 0}: AC-02.01 336, AC-02.02 8, AC-02.03 20, AC-02.04 48; R-4 retired + alias for every role 107; RE-1 6; AC-02.06 (`superadmin`, `sms_admin`, `admin`, `finance`, `payment_admin` + label variants, every permission) 364; catalog and each bundle equal the SPEC-02 §5 table 5. Cells: 38 ✔, 10 ✔ᴱ, 128 ✘, 4 ⊘ |
| `payment-rbac-api-spec02-mariadb-regression` (new, layer 2) | **PASS 114** | **PASS 114** | Real endpoints/pages (below). RB-7: 9 audited, **6 FINDINGS**. AC-02.11 NOT APPLICABLE |
| `payment-retired-permission-grants-migration-mariadb-regression` (new) | **PASS 36** (`pms_core_db_ui_test`) | **PASS 36** (`pms_core_db`) | Guards G1-G4, already applied, exact rows, validation 8/8, rollback refusals R1-R3, exact restore R5, stopped-migration case R6; state left as found |
| `payment-accounting-role-matrix-regression` (updated) | PASS **242** (was 226) | PASS 242 | Admin bundle per R-4; RE-1 checks; dashboard assertion (line 171) checks `report.admin_dashboard.view` and the menu entry |
| `payment-mis9-final-hardening-regression` (updated) | PASS **139** (was 138) | PASS 139 | MIS denied `report.admin_dashboard.view` |
| `payment-rbac-enforcement-remediation-regression` (updated) | PASS **29** (was 24) | PASS 29 | Retired keys and alias fail closed with a grant |
| `payment-academic-term-service-mariadb-regression` (updated line 177) | PASS 165 | PASS 165 | Denied-admin context uses the current bundle |
| **Full suite** `tests/run-suite.sh` | **94 tests: 87 PASS, 0 FAIL, 7 NOT RUN** | not run (not required) | `logs\rbac-ev-full-11.8.8\summary.tsv`. NOT RUN = the same 7 environment-only tests as the baseline. Every other test, including all money suites (cashier contract 113, walk-in 102, concern contract 67, Verify 90, GATEWAY 71, webhook 37, selection migration 35, posting keys 43, D-1b 18, no-float 56, allocation 24, …) has the same count as the baseline |

**Layer 2, how it runs.** "In-process" = no web server and no network: each request runs the real endpoint file in a `php-cgi` child process with a CGI request environment (method, query, body, `Accept`, session cookie, CSRF and request-id headers); the HTTP status comes from the CGI response. A child per request is needed because the endpoints end with `exit`/`die`. Data: two disposable fixture databases the test creates and drops (`rbac_ev_core_api_test`, `rbac_ev_payment_api_test`; structure copied from the Core test DB and `pms_payment_db_test`, plus synthetic staff, payments and sales). `pms_payment_db_test` and the Core test DB are only read. Every denial is checked for "nothing changed" (checksums of all fixture tables; the audit trails may only gain `*_DENIED` / `access_denied` rows).

| Group / AC | Allowed (real endpoint, HTTP) | Denied (HTTP) |
|---|---|---|
| 5.1 Configuration | Admin: Payment Fee Policy page 200; Fee Setup page 200 | AC-02.10 Officer: Fee Setup page 403, Fee Policy page 403, Fee Catalogue API GET 403, Academic Terms API POST 403, Fee Catalogue API POST 403. AC-02.09 MIS: Fee Catalogue POST 403, Fee Setup page 403 |
| 5.2 Billing | Officer: Student Billing page 200 | AC-02.09 MIS: Student Billing page 403, managed bulk `create_draft` 403. AC-02.08 Admin: managed bulk `process_chunk` 403 |
| 5.3 Collection, posting | Cashier A: dashboard data 200 | AC-02.08 Admin: walk-in POST 403, concern Verify POST 403. AC-02.09 MIS: walk-in 403, Verify 403. Officer walk-in 403 (R-5) |
| 5.4 Concerns | Officer: Payment Concern Review 200 | Cashier: concern page 403; Admin: AUB reconciliation page 403 |
| 5.5 Reports, RE-1 | Admin: Admin dashboard page 200 (JSON refresh passes the gate) | AC-02.10 Officer (has `report.view`): dashboard JSON 403, page 403; Cashier 403. AC-02.09 MIS: collection report export 403. **AC-02.08 old gate path:** Admin with `report.admin_dashboard.view` revoked (row 0) plus stray `billing.bulk.approve` / alias rows granted 1 → 403; Officer with stray `billing.bulk.approve` and `report.admin_dashboard.view` rows → 403. AC-02.04: after the revocation row is removed, Admin 200 again |
| 5.6 Technical | MIS: overview API 200 | Admin: overview API 403, role change POST 403. **AC-02.12** MIS assigns itself `accounting_admin` / `accounting_officer` / `cashier` (`assign_role`) 403 each, and via `update_personnel` 403; its role stays `mis_admin` |
| AC-02.05 | — | Permission store unreadable (Core DB without `role_permissions`): Admin dashboard 403, cashier data 403. Core server unreachable: 503 (account check unavailable) — denied |
| AC-02.06 | — | `superadmin` and `sms_admin` sessions: dashboard, cashier data, walk-in POST, role change POST → 302 to login; MIS overview API 401 |
| AC-02.07 | Cashier A: history page, cashier history export (XLSX), payment history export (cashier mode, XLSX) 200 — only A's rows; Cashier B: the same, only B's rows; A's dashboard data holds no B amount | — |
| AC-02.11 | **NOT APPLICABLE** — reversals and refunds are not built (SPEC-21, SPEC-30). Printed by the test, never counted | |

## 7. RB-7 findings (RE-4 = A: reported, not fixed)

Audited (9): every denial through `requirePaymentPermission()` writes `access_denied` to Core `activity_logs` (walk-in POST as Admin, MIS, Officer; concern Verify as Admin, MIS; personnel role change as Admin); the Fee Setup APIs write a `<ACTION>_DENIED` event to `payment_audit_outbox` (Academic Terms as Officer; Fee Catalogue as Officer and MIS).

**FINDING (6), same on 11.8.8 and 10.4.32:**
1. `POST modules/payment/api/accounting/managed-billing-runs.php` `create_draft` as MIS Admin → 403 `MANAGED_BULK_OPERATOR_FORBIDDEN`, **no audit event** (the API answers 403 itself without `smsLogAccessDenied`).
2. Same endpoint, `process_chunk` as Accounting Admin → 403, **no audit event**.
3-5. `POST modules/payment/api/mis_admin/payment-users.php` `assign_role` with the MIS Admin's own id and `accounting_admin` / `accounting_officer` / `cashier` → 403 `PAYMENT_USER_SCOPE_VIOLATION`, **no audit event** (the `DomainException` path answers without auditing).
6. Same endpoint, `update_personnel` with own id and `role_key` → 403, **no audit event**.

Findings 3-6 matter for SoD-6 / R-6: an MIS Admin's attempt to give itself a financial role is refused but leaves no trace.

## 8. Mutations (11.8.8; each applied, run, restored; working tree identical before and after; 0 markers left)

| ID | Mutation | Result |
|---|---|---|
| M1 | `billing.bulk.approve` back in the Admin bundle | layer 1 **FAIL** (4 checks: catalog, bundle, R-4) — caught. Role-matrix test also threw, but see §9 finding 1 |
| M2 | Officer gets `report.admin_dashboard.view` | layer 1 **FAIL** (4), layer 2 **FAIL** (3: Officer gets the dashboard) — caught |
| M3 | Dashboard gate removed | layer 2 **FAIL** (4: Officer reaches the dashboard) — caught |
| M4 | Migration deletes one extra row | migration test **FAIL** (7); the migration's own copied = deleted check also refused and rolled back |
| M4b | M4 with the migration's own checks disabled | migration commits 7 deletions for 6 targets; migration test **FAIL** independently (rows compare, near-miss rows, validation, restore) — caught |
| M5 | Cashier history export ignores `cashier_id` | layer 2 **FAIL** (2: cashier A's export holds B's rows) — caught |

Logs: `logs\rbac-ev-mutations-11.8.8\`. The Core test DB was left as found after M4/M4b (validated 8/8 against the first preflight).

## 9. Findings and notes for the owner

1. **Test harness (pre-existing, not fixed):** with `config/config.php` loaded, an uncaught exception ends the process with **exit 0** (the app's `set_exception_handler` prints "An unexpected system error occurred." and calls `exit;`). A test that fails by throwing is then counted **PASS** by `tests/run-suite.sh`. Shown by M1 and M3: `payment-accounting-role-matrix-regression` threw but exited 0. The new RBAC-EV tests catch every exception and exit 1. Recommend a separate task (runner: treat that line as FAIL, or the handler: exit 255 on CLI).
2. **`sms2_core_test` (XAMPP 10.4.32)** holds 4 retired grant rows (`accounting_admin`, all four, granted 1). It is not a recorded Core database and the migration guard refuses it; nothing was changed. The code already denies them. Owner decision: leave it, or authorize it as an extra target.
3. **No G0 deploy checklist existed.** The production clean-up line was added as a new "G0 deploy steps" section of `PHASE_1_HANDOFF_CHECKLIST.md` and in the migration's `-impact.md`.
4. **G0 register has no notes column.** Status of G0-01..G0-04 is exactly "Evidence ready for review (RBAC-EV)"; the notes are appended to `evidence_needed`.
5. Seed text: the `accounting_admin` role **description** in `pms_core_schema.sql` still says "bulk approval … AR oversight", and the dashboard badge says "RBAC scoped: report.view". Wording only; not changed (out of scope).
6. A first run of the migration test hung (Windows pipe deadlock in the test runner) and was stopped mid-way, which left `pms_core_db_ui_test` with synthetic rows. It was restored by hand (backup repaired, rollback RESTORED 6, synthetic rows removed, migration re-applied) and validated 8/8 against the original preflight values; the runner now uses files instead of pipes.
7. The Admin dashboard JSON refresh answers 422 ("filter invalid") when there is no billing term (fixture); this is after the gate and unrelated to RBAC.
8. Production: the four roles' production Core grants still need the owner's read-only, sanitized export (G0-01).

## 10. Files

Code: `includes/authentication.php`, `modules/payment/pages/accounting_admin/dashboard.php`, `config/config.php`. Seed: `database/pms_core_schema.sql`. Migration (new): `database/migrations/payment-retired-permission-grants-{preflight,migration,validation,rollback}.sql`, `-impact.md`. Tests (new): `tests/payment-rbac-matrix-spec02-regression.php`, `tests/payment-rbac-api-spec02-mariadb-regression.php`, `tests/payment-retired-permission-grants-migration-mariadb-regression.php`. Tests (updated): `payment-accounting-role-matrix-regression.php`, `payment-academic-term-service-mariadb-regression.php`, `payment-mis9-final-hardening-regression.php`, `payment-rbac-enforcement-remediation-regression.php`. Docs: `01-decisions/PERMISSION_CATALOG.md`, `01-decisions/RBAC_MATRIX_DRAFT.md`, `G0_BLOCKER_REGISTER.csv`, `PHASE_1_HANDOFF_CHECKLIST.md`, `PROGRESS.md`, this report.

Settings outside the repository: `D:\Payment-Rebuild-Lab\config\rbac-ev-10.4.32.env` (10.4.32 run; `RBAC_EV_CORE_TEST_DB=pms_core_db`).

## 11. Rollback of this task

Code: revert the RBAC-EV commit. Database (dev/test Core): `payment-retired-permission-grants-rollback.sql` on each recorded database (restores the 1 row exactly), or the mysqldump backups in §4. Note: reverting the code without the database rollback leaves the Admin dashboard gated by `billing.bulk.approve` while no grant row exists for it; the bundle still allows it, so the dashboard keeps working.

G0 stays **NO-GO**. G0-01 to G0-04 are "Evidence ready for review"; only the owner closes a row.
