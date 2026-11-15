# FS-T8: Fee Schedule Versions (service, API, tab)

| Field | Value |
|---|---|
| Date | 2026-11-15 |
| Authorization | Owner, autonomous batch (2026-11-14); FS-T7-T9 mockup approved and batch continued (2026-11-14). Local only, no push. G0 stays NO-GO. |
| Branch | `fee-setup/fs-t5b-t10-batch` |
| Design reference | `docs/payment-rebuild/04-ui/fs-t7-t9-fee-setup-mockup.html` |
| Databases | `pms_payment_db_test` (tests, rolled back or reset). Dev `pms_payment_db`: no rows written. |

## Objective

`FeeScheduleVersionService` + API + Fee Schedule tab with the edit modal (FS-T1 frames 1, 2): Drafts in an Upcoming or Open term, activation in the Open term only with an applicability confirmation, duplicate as a new Draft, atomic supersede, computed group total, amount > 0, Standard/One-Time only. The server is authoritative for every rule and amount.

## Files

| File | Purpose |
|---|---|
| `modules/payment/includes/FeeScheduleVersionService.php` | New. Reads (terms, term schedule, version, group history, activation readiness, copy preview) and writes (create, duplicate, update, activate, archive Draft, copy schedule for FS-T9). Implements `TermDraftArchiver` |
| `modules/payment/includes/FeeScheduleApiController.php`, `modules/payment/api/accounting/fee-schedule.php` | New. fee.view for reads; fee.manage for writes; fee.activate (explicit grant) for activation; CSRF first; correlation id per action; plain messages |
| `modules/payment/includes/AcademicTermContracts.php`, `AcademicTermService.php`, `api/accounting/academic-terms.php` | `TermDraftArchiver`: archiving an unused Upcoming term archives its Drafts in the same transaction (OR-12, OR-15) |
| `modules/payment/assets/js/fee-setup-schedule.js` | New. Term bar, schedule by category, Edit Draft (applicability choice, lines, order, narrow, live total in centavos), Activate with checks, new draft from Active, archive Draft, history drawer |
| `modules/payment/pages/accounting/fee-setup.php`, `assets/css/fee-setup-tabs.css` | Schedule section and dialogs; Fee Schedule is the default tab (mockup) |
| `tests/payment-fee-schedule-mariadb-regression.php`, `tests/helpers/fee-schedule-test-kit.php`, `tests/helpers/fee-schedule-activate-worker.php` | New. 50 checks + a two-process activation race |
| `tests/run-academic-term-tests.php` | Part 6 |

## Decisions applied (from docs)

| Source | Applied as |
|---|---|
| FS-02 rules 1–8, OR-15 | Draft create/edit only for Upcoming or Open terms; activation Open only; Active, Superseded, Archived never change; duplicate → Draft → activate; old Active becomes Superseded in the same transaction (superseded first, freeing the one-Active key); a Draft in an Upcoming term stays a Draft when the term opens; Drafts of an unused Upcoming term are archived with it |
| FS-02 rule 6 | Activation writes no billing (count before = after) |
| FS-07 | Applicability per dimension is NULL until chosen; activation refuses "not chosen" or "only these" with no values |
| J2 | A line inherits or narrows; widening is refused |
| J3, FS-04, review fix #3 | One amount per line; text only (a JSON number is refused); pattern with at most 2 decimals; > 0; group total summed by MariaDB in DECIMAL; the UI preview uses whole centavos |
| J4 | Standard or One-Time only |
| OD-3 | One Draft and one Active per group per term (database keys) |
| OD-9 | Drafts show catalogue names; activation copies them into snapshots |
| FS-01 | Archived breakdowns cannot be added; a Draft that holds one cannot be activated (it may stay while editing) |
| Review fix #4 | A Draft's lines and scopes are replaced as a whole in one transaction |
| FS-08 | fee.view / fee.manage / fee.activate checked on the server; denied writes audited |

Choices made where the docs give the rule but not the detail (for review): "Make a new draft" creates the Draft immediately with the reason "New draft made from the active schedule" and opens it in the editor (every later edit asks for a reason); program codes archived after a Draft was saved are caught by an extra activation check (`SCOPE_VALUES_VALID`).

## Results

| Test | Result |
|---|---|
| `php -l`, `node --check` on every changed file | PASS |
| Fee Schedule regression (new) | **PASS 50**: 403 for read without fee.view, CSRF 403, 403 without fee.manage (audited), Draft in a Closed term refused, Draft in an Upcoming term, one Draft per group-term, JSON number / 3 decimals / 0 / negative amounts, Optional behaviour, archived and foreign breakdowns, duplicate breakdown, unknown program, year level 5, "only these" with nothing, line widening, stale row_version 409, exact DECIMAL total `2050.50`, order replaced, narrowing stored, amount returned as text, Upcoming activation refused with only TERM_IS_OPEN failing, Upcoming term dates still editable with a Draft present, applicability required, fee.activate 403, confirmation required, replayed activation, zero billing rows, snapshots filled, Active not editable, rename visible in Drafts only, duplicate and supersede, exactly one Active, Superseded not duplicable, archived breakdown blocks activation, archive Draft, Archived not editable, history order and names, term schedule total, unused Upcoming term archives its Draft, Draft stays a Draft when its term opens and then activates, 404 with a plain message |
| Two-process activation race (10 races) | **10/10: exactly one winner, one Active, one audit row** |
| Suite `run-academic-term-tests.php` | **SUITE PASS 6/6** (service 165, lock order 8/8, concurrency, API 60, catalogue 46, schedule 50) |
| Static Fee Setup tabs regression, role matrix | PASS 39, PASS 231 |
| Browser click-through (headless Chrome, seeded synthetic data in `pms_payment_db_test`) | **PASS 19**: Fee Schedule opens by default on the Open term; server-computed totals; Edit draft; amount 0 refused by the server; save; Activate summary with five checks; double-click confirm makes one activation; "No one was billed"; Make a new draft opens the editor; supersede shown; new total; history shows Superseded; Activate disabled in the Upcoming term; archive needs a reason; archive; closed term view-only; dark and 390 px; 0 console errors; 0 alert elements |

Screenshots (11, gitignored): `docs/payment-rebuild/04-ui/screenshots/fs-t8/`.

## Risks and open items

- **Needs an 11.8 test before production.**
- Activation does not bill, by design. Billing from the new schedule waits for FS-T11 to FS-T13 (L4, L5, and review fix #1).
- The schedule read builds each version with a few small queries; fine for tens of groups. If the catalogue grows large, combine them.

## Rollback

Revert the FS-T8 commit. No schema change; dev has no schedule rows.
