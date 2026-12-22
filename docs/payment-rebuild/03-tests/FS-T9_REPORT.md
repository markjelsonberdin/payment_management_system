# FS-T9: Copy Schedule

| Field | Value |
|---|---|
| Date | 2026-11-15 |
| Authorization | Owner, autonomous batch (2026-11-14). Local only, no push. G0 stays NO-GO. |
| Branch | `fee-setup/fs-t5b-t10-batch` |
| Design reference | `docs/payment-rebuild/04-ui/fs-t7-t9-fee-setup-mockup.html` (Copy Schedule, two steps) |

## Objective

Copy Schedule (FS-T1 frame 6): default source = the same semester of the previous AY; target Upcoming or Open; idempotent skip; archived breakdowns skipped with a warning; nothing activated; source unchanged.

## Files

| File | Purpose |
|---|---|
| `modules/payment/includes/FeeScheduleVersionService.php` | `copyPreview()` and `copySchedule()` (built with FS-T8, tested here) |
| `modules/payment/includes/FeeScheduleApiController.php` | GET `copy_preview`, POST `copy_schedule` |
| `modules/payment/assets/js/fee-setup-copy.js` | New. Two-step dialog: choose terms (suggested source), server preview, copy as Drafts |
| `modules/payment/pages/accounting/fee-setup.php` | Copy Schedule dialog markup and script |
| `tests/payment-fee-copy-schedule-mariadb-regression.php` | New. 22 checks |
| `tests/payment-fee-setup-tabs-regression.php` | Escaping check reads the whole property chain (`p.source.term_name`); a false alarm fixed, and a manual check confirmed unescaped text is still flagged |
| `tests/run-academic-term-tests.php` | Part 7 |

## Decisions applied (from docs)

| FS-02 Copy Schedule rule | Applied as |
|---|---|
| 1. Source Closed or Archived; default the same semester of the previous AY; Accounting Admin may pick another | Server refuses Open/Upcoming sources; the dialog lists only Closed/Archived terms and preselects and labels the suggested one |
| 2. Target Upcoming or Open (OR-15) | Server refuses Closed/Archived targets; dialog lists only Upcoming/Open |
| 3. Active versions copied as Drafts with breakdowns, amounts, behaviour, applicability | `copyVersion()` copies lines, line scopes, group scopes, and the applicability flags; `source_kind = COPY_SCHEDULE`, `source_version_id` kept |
| 4. Nothing activated | Copies are Drafts |
| 5. Group with a version in the target is skipped and reported | Skip rule, also what makes a re-run create nothing |
| 6. Archived breakdown skipped with a warning | Left out of the copy and listed with a warning icon; archived groups are skipped too |
| 7. Source never modified | Checksum of the source versions and lines before and after |

## Results

| Test | Result |
|---|---|
| Copy Schedule regression (new) | **PASS 22**: preview lists copies and skips; totals exclude archived breakdowns; 403 without fee.manage; 403 without CSRF; reason required; Open source, Upcoming source, and same term refused; two Drafts created in the Open target; nothing activated; source version remembered; archived breakdown left out; behaviour and applicability copied; source unchanged; no billing; audited once; copy into the Upcoming term; replay returns the same result; re-run creates nothing; Closed target refused; Archived term accepted as source |
| Suite `run-academic-term-tests.php` | **SUITE PASS 7/7** |
| Static Fee Setup tabs regression | PASS 39 |
| Browser click-through (seeded synthetic data) | **PASS 8**: suggested source is 2nd Semester of the previous AY; target is the viewed term; reason required; preview copies Supplementary and Laboratory and skips Miscellaneous; double-clicked "Copy as drafts" made one copy (DB: one `FEE_SCHEDULE_COPY` audit row, two copied Drafts); the term shows three Drafts; 0 console errors |

Screenshots (3, gitignored): `docs/payment-rebuild/04-ui/screenshots/fs-t9/`.

## Risks

- **Needs an 11.8 test before production.**
- A copied Draft keeps the source's program codes; if a code was archived since, the Draft's activation check (`SCOPE_VALUES_VALID`) names it.

## Rollback

Revert the FS-T9 commit. No schema change.
