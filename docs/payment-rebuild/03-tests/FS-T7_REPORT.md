# FS-T7: Fee Catalogue (backend and tab done)

| Field | Value |
|---|---|
| Date | 2026-11-14 |
| Authorization | Owner, autonomous batch (2026-11-14). Local only, no push. G0 stays NO-GO. |
| Branch | `fee-setup/fs-t5b-t10-batch` |
| Status | **Done.** Backend (commit `1d7b47e`) and the Fee Catalogue tab (owner approved the FS-T7-T9 mockup on 2026-11-14 and asked to continue). |

## History: why the tab was first stopped

The batch's stop rule covers "a decision docs don't answer (… UI flow not in mockup/rules)". The approved FS-T5a mockup covers the Academic Terms tab only; the Fee Catalogue (FS-T1 frame 5), Fee Schedule (frames 1, 2), and Copy Schedule (frame 6) appear in it as placeholders. The handoff file `fee-setup-ui.html` that held those frames is not in the repository. The only other reference, `C:\Users\Jay\Documents\SMS2-production-backups\Accounting admin UI - reference\Fee setup\` (2026-11-04), predates FS-01 to FS-09: it is a single page per term, with an info banner, "Remove/Delete" actions, per-fee rows instead of group versions, and "Set as Current Term". Building from it would contradict approved rules (no banners, no delete, OR-15, J1). So the screens need an owner-approved layout first.

## Objective (backend part)

`FeeCatalogService` + API for groups, breakdowns, allocation priority, breakdown order, and the admin program code list; `FeeApplicabilityScopeProvider` with the admin-list implementation.

## Files

| File | Purpose |
|---|---|
| `modules/payment/includes/FeeCatalogService.php` | Create, rename/update, archive, restore groups (category fixed at creation, explicit `excluded_from_enrollment_priority`); create, rename, archive, restore breakdowns (never move groups); set group priorities; replace breakdown order as a whole; add and archive program codes. Reason on every write; outbox audit in the same transaction; denied attempts audited; idempotent by correlation id |
| `modules/payment/includes/FeeApplicabilityScopeProvider.php` | Interface + `AdminProgramListScopeProvider` (Active codes only, exact canonical form; year levels `'1'`–`'4'`) |
| `modules/payment/includes/FeeCatalogApiController.php`, `modules/payment/api/accounting/fee-catalog.php` | GET `catalogue` (fee.view); 12 POST actions (fee.manage checked by the service); CSRF first; flag-gated |
| `tests/payment-fee-catalog-mariadb-regression.php`, `tests/helpers/fee-catalog-rename-worker.php` | 46 checks + a two-process rename race |
| `tests/helpers/academic-term-test-db.php` | `academicTestReset()` also clears catalogue and schedule rows (test DB only, FK checks stay on) |
| `tests/run-academic-term-tests.php` | Part 5 |

## Decisions applied (from docs)

FS-01 (create/rename/archive/restore with reason; restore blocked by a duplicate name; no group move), J1 (two fixed categories), FS-05 (priority and order in the catalogue), FS-09 rule 10 (explicit flag), OD-2/OD-11 (admin list via fee.manage, codes rejected not normalised), OD-8 (system-wide unique active group names), FS-08 (Accounting Admin only), OD-1 (legacy fees untouched: a legacy `fees` row is not found by the catalogue).

Choices made where the docs give the rule but not the detail (reported for review): codes are system-generated `GRP-`/`BRK-` plus 10 hex characters; a new breakdown goes last in the order; `setGroupPriorities` changes only the listed groups and rejects duplicate values among them; program codes have add and archive only (no restore: not in the docs).

## Results

| Test | Result |
|---|---|
| `php -l` on all new files | PASS |
| Fee Catalogue regression | **PASS 46** (403 for read without fee.view, CSRF 403, three roles 403 with forged permissions and audited, explicit flag required, reason required, category fixed, replay, duplicate names in any case, Tuition flag, rename, no group move, legacy fee not reachable, order replaced as a whole, unique priorities, archive/restore with confirmation and duplicate-name block, program code format (4 bad forms) and duplicates, scope provider, catalogue read, exactly one audit row per successful change) |
| Two-process rename race (20 races) | **20/20: exactly one winner, one audit row.** The loser fails on the unique name key or as an InnoDB deadlock (409, try again); first run expected only the first code (test defect, fixed) |
| Suite `run-academic-term-tests.php` | **SUITE PASS 5/5** |
| Static and RBAC regressions | Fee Setup tabs 39, role matrix 231, RBAC remediation 24, permission management 25: PASS |
| Test DB after the run | catalogue rows 0, outbox 0, legacy `fees` unchanged |

## Not done

- **Fee Catalogue tab** (stop condition above).
- No HTTP or browser check of `fee-catalog.php` (no screen yet). The controller is fully covered by the regression.

## Rollback

Revert the FS-T7 commits (`1d7b47e` backend, `b9f748e` tab). No schema or data change.

## Part 2: Fee Catalogue tab (2026-11-15)

Design reference: `docs/payment-rebuild/04-ui/fs-t7-t9-fee-setup-mockup.html` (owner approved on 2026-11-14). The server is authoritative; the screen only offers actions the server would accept and shows its messages.

| File | Change |
|---|---|
| `modules/payment/assets/js/fee-setup-common.js` | New shared helpers: escaping, request ids, pop-ups, busy buttons, JSON client with CSRF and correlation id, applicability words, peso formatting of server strings |
| `modules/payment/assets/js/fee-setup-catalogue.js` | New. Groups by category, breakdowns, show archived, add/edit/archive/restore group, add/rename/archive/restore breakdown, reorder, payment priority, program codes drawer (add; archive through `smsPopup.confirm`) |
| `modules/payment/pages/accounting/fee-setup.php` | Catalogue section, page actions (only with `fee.manage`), form dialog, program codes drawer, scripts |
| `modules/payment/assets/css/fee-setup-tabs.css` | Mockup styles ported (v2) |
| `tests/payment-fee-setup-tabs-regression.php` | UI rules now cover every `fee-setup-*.js` script; the colour check compares with the shared kit files instead of a fixed list; the escaping check covers catalogue fields |

| Test | Result |
|---|---|
| Static Fee Setup tabs regression | PASS 39 |
| Browser click-through (headless Chrome, `pms_core_db` + `pms_payment_db_test`, flag on) | **PASS 19**: actions shown for Accounting Admin; missing fields → pop-up; group added; duplicate name refused by the server; 3 breakdowns; reorder saved and shown; duplicate priority refused by the server; priorities shown; archive; restore onto a duplicate name refused (FS-01 rule 5); lowercase code refused; code added; code archived through the confirm pop-up; 0 console errors; 0 alert elements. One audit row per change (11) |
| Suite `run-academic-term-tests.php` | 3 consecutive runs **SUITE PASS 5/5**; concurrency alone 5/5 PASS |
| RBAC regressions | role matrix 231, RBAC remediation 24: PASS |

**One suite run failed once** (concurrency, 2026-11-14, right after the browser flow). Its output had no `FAIL (a)/(b) iteration` line, so no rule check failed. It failed the harness condition that every iteration is truly parallel: in one iteration the two workers did not overlap while Chrome and the PHP server were busy. Classified as test timing; 8 consecutive passes afterwards. Not a lock or rule problem.

Fixes found by the browser run: the success pop-up now opens only after the form dialog has fully closed (a pop-up opened during the close animation could leave the form unable to reopen); breakdown numbers show the position among active breakdowns (stored numbers may have gaps after an archive).

Screenshots (10, gitignored): `docs/payment-rebuild/04-ui/screenshots/fs-t7/`. Test DB reset afterwards.

