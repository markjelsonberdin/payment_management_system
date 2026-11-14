# FS-T5b: Academic Terms Tab (real)

| Field | Value |
|---|---|
| Date | 2026-11-14 |
| Authorization | Owner, autonomous batch FS-T5b to FS-T10 (2026-11-14), plus the owner's pre-answers (grant pattern; grant row on local `pms_core_db` only, after a backup). Local only, no push. G0 stays NO-GO. |
| Branch | `fee-setup/fs-t5b-t10-batch`, from `fee-setup/shared-ui-port` (`531f61e`) |
| Databases touched | `pms_payment_db_test` (tests and UI check, everything rolled back or reset); local `pms_core_db` (one `role_permissions` row, after a backup). `pms_payment_db`, `payment_db`, HostForge: not touched. |

## Objective

Make the approved FS-T5a mockup real: an API over `AcademicTermService`, the Academic Terms tab on a new tabbed Fee Setup page, the `academic_term.manage` grant, and the Archive Academic Year dialog that the mockup did not draw.

## Files

| File | Change |
|---|---|
| `includes/authentication.php` | `academic_term.manage` added to the `accounting_admin` bundle and to the explicit-grant list (like `fee.activate`); `userCanAccessModule` routes `academic_term.*` through the Payment decision |
| `database/install.php` | Fresh installs seed the grant for `accounting_admin` |
| `database/preflight/fs-t5b-academic-term-manage-grant.sql`, `database/migrations/payment_academic_term_manage_grant{.sql,_validation.sql,_rollback.sql,.md}` | Core grant: preflight, migration, validation, rollback, impact note. **Core database only** |
| `modules/payment/includes/AcademicTermService.php` | `currentAcademicYearId()` (OD-7) and the J5.16 rule: the current academic year cannot be archived (`ACADEMIC_YEAR_IS_CURRENT`) |
| `modules/payment/includes/AcademicTermApiController.php` | New. Routes reads and writes; CSRF, 403, idempotency, plain-English messages |
| `modules/payment/api/accounting/academic-terms.php` | New. HTTP entry point; computes effective permissions on the server |
| `modules/payment/pages/accounting/fee-setup.php` | New. Tabbed Fee Setup page (Fee Schedule and Fee Catalogue show an empty state until FS-T7/FS-T8) |
| `modules/payment/assets/js/fee-setup-tabs.js`, `modules/payment/assets/css/fee-setup-tabs.css` | New. Tab behaviour; CSS ported from the mockup without the mockup shell |
| `config/config.php`, `includes/nav-icons.php`, `modules/payment/index.php` | Feature flag `PAYMENT_FEE_SETUP_TABS_ENABLED`; with it on, the one Fee Setup menu item opens the new page |
| `tests/payment-academic-term-api-mariadb-regression.php` | New. 60 checks |
| `tests/payment-fee-setup-tabs-regression.php` | New. 39 checks (RBAC, flag, UI rules) |
| `tests/payment-academic-term-service-mariadb-regression.php` | 5 new checks for the current-AY rule |
| `tests/run-academic-term-tests.php` | Runs the API test as part 4 |
| `docs/payment-rebuild/01-decisions/PERMISSION_CATALOG.md` | Records the new permission |

The legacy page `fee-setup-configuration.php` and `fee-setup.js` are **not changed**.

## Decisions applied (from docs)

| Source | Applied as |
|---|---|
| FS-T1 §6.6 + owner pre-answer 2 | `academic_term.manage` for `accounting_admin` only, explicit grant like `fee.activate` |
| FS-08, ISS-25 | API and page are Accounting Admin only. Reads also need the permission (no read-only mode); every other role gets 403 |
| J5.16 + OD-7 | **Docs vs code gap fixed:** J5.16 says the current operational AY cannot be archived, and OD-7 defines "current". The FS-T4 service checked only the term statuses. Docs win, so the rule was added to the service, with tests and audit of the rejection |
| J5.43, J5.44 | Open shows the summary and five checks; a refused Open names the failed checks; nothing changes |
| J5.24–J5.26, OR-07 | Close shows the blockers with their records, the manual "every enrolled student assessed" confirmation, and a mandatory reason |
| J5.28, OR-12 | Archive a Closed term, or a never-opened Upcoming term with a "retired forever" warning |
| J5.2, OR-03, J5.32 | No Reopen or Restore control anywhere |
| Owner UI rule (CLAUDE.md §14) | No banners or inline alerts. Every result or error is `smsPopup.notify` with an icon. Form and confirmation dialogs follow the mockup |
| FS-T1 §8 (FS-T5 row) | CSRF missing → 403; non-admin → 403 including direct API calls; double-click Open sends one change |

**Archive Academic Year dialog** (not in the mockup): built from the same parts as the Archive term dialog: summary, three checks (at least one term, every term Closed or Archived, not the current year), mandatory reason, permanent warning. The year row shows **Archive** only when all three pass; a Completed current year shows "Current year" instead.

## Results

| Test | Result |
|---|---|
| `php -l` on every changed PHP file; `node --check` on the JS | PASS |
| Service regression (`pms_payment_db_test`, production `sql_mode`) | **PASS 165** (was 160; 5 new current-AY checks) |
| Lock order | **PASS 8/8** |
| Concurrency (FS-T4b) | **PASS** 30/30 + 30/30 |
| API regression (new) | **PASS 60**: 401, 405, unknown action, bad request id, CSRF 403 writes nothing, 5 roles × (read 403 + write 403 with a forged permission list), denied writes audited, validation messages, idempotent replay, same id + different body → 409, double-clicked Open = one change and one audit row, stale `row_version` → 409, Open blocked naming `NO_OTHER_OPEN_TERM`, close blockers passed through, no reopen, current-AY archive refused then allowed, history with names and the `User #id` fallback, 404 and 422 on bad ids, no internal text in messages. Everything rolled back |
| Suite `run-academic-term-tests.php` | **SUITE PASS 4/4** |
| Static Fee Setup tabs regression (new) | **PASS 39**: RBAC ceiling and explicit grant, flag strictly "true", menu with flag on and off (child process), entry points check CSRF and permissions, no alert markup, no browser dialogs, pop-ups used, no Reopen/Restore, busy guard and correlation id, server text escaped, legacy page untouched |
| Existing regressions | Role matrix PASS 231; RBAC remediation PASS 24; permission management PASS 25; allocation integrity PASS 24; webhook signature PASS 5; shared UI port PASS 7 |
| Core grant on local `pms_core_db` | Backup `D:\Payment-Rebuild-Lab\backups\pms_core_db-pre-FS-T5b-grant-20261114-201117.sql`; preflight clean; applied; validation: one row, `accounting_admin`, granted 1, no other role; rollback removed it (30 → 29 rows); re-applied twice: one row (idempotent) |
| HTTP (local `php -S`, `pms_core_db` + `pms_payment_db_test`, flag on) | Page 200 for admin; page 403 for cashier; API GET 200 for admin with `csrf_token`; API GET 403 for cashier, accounting_officer, mis_admin, student; POST without CSRF 403 |
| Browser click-through (headless Chrome over CDP, synthetic data) | **PASS 26 checks, 0 console errors**: overview, Add AY with missing fields (pop-up) then saved, Open-term edit locks, blocked Open naming the open term, Close with confirmation and reason, Open with a double-click (DB: one `UPCOMING→OPEN` history row and one audit row), Archive AY (reason required, then archived), never-opened term warning, details with history, stale edit → 409 pop-up, dark theme, 500 px layout |

Screenshots (19, gitignored): `docs/payment-rebuild/04-ui/screenshots/fs-t5b/`.

UI test data: a synthetic calendar (years 2324–2329) seeded through the real service into `pms_payment_db_test`, then removed with the existing test helper `academicTestReset()`. The test DB is empty again (all term tables 0).

## Risks and open items

- **Production needs the Core owner.** `role_permissions` belongs to Core/Identity. The grant row must be coordinated with the Core owner (team lead) at go-live; the code fails closed without it (403). Not applied anywhere except the local `pms_core_db`.
- **Needs a MariaDB 11.8 check before production** (tests ran on 10.4.32).
- **Status history shows status changes only.** Field edits (name, dates, description) are recorded in the audit outbox with before and after values, not in the term's status history, so the details panel does not list them. The mockup drew "Details changed" rows in the history; that would need a history read from the audit records. Not in J5.33's wording ("status history"), so left as is and noted.
- **ISS-06 gap unchanged:** archive readiness does not check non-critical pending activity (documented by the owner).
- The browser network log shows the deliberate 409 from the stale-edit check; it is not a script error.

## Rollback

1. Turn the flag off (unset `PAYMENT_FEE_SETUP_TABS_ENABLED`): the menu returns to the legacy page; the new page redirects; the API answers 404.
2. Revert the FS-T5b commit.
3. Core: run `database/migrations/payment_academic_term_manage_grant_rollback.sql` on the Core database (deletes one row).
