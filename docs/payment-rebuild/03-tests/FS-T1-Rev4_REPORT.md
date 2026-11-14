# FS-T1 Rev 4 (docs only)

| Field | Value |
|---|---|
| Date | 2026-11-14 |
| Authorization | Owner, autonomous batch (2026-11-14) and pre-answers 1 (OD-11) and 3 (review fix #1 text). Docs only. |
| Branch | `fee-setup/fs-t5b-t10-batch` |
| File | `docs/payment-rebuild/01-decisions/FS-T1-gap-analysis.md` (Rev 3 → Rev 4) |

## Objective

Bring the approved later decisions into the body of FS-T1, so FS-T6 to FS-T10 build from one document.

## Changes (section 13, "Rev 4", lists them in full)

| Item | Where |
|---|---|
| OR-15: Drafts in an Upcoming or Open term, activation Open only, Drafts archived with an unused Upcoming term, Copy Schedule source and target | 5.2, 6.3 enforcement, 8 (FS-T8), R6 closed |
| FS-01: Accounting Admin creates groups | 5.2, 8 (FS-T7) |
| FS-07: no default applicability (NULL = not chosen; required at activation) | 5.1, 6.3 SQL and enforcement, 8 |
| FS-09: no Fixed tuition; tuition not assessed until the units contract; units out of scope; `excluded_from_enrollment_priority` group flag and billing snapshot | 5.1, 6.3 SQL, 6.4 SQL, 6.4.1; OD-12, OD-13 answered |
| OD-11 answered (accounting_admin, `fee.manage`) | 6.3.1, 9, 11 |
| Review fix #1 (owner text, verbatim in meaning) | 6.4 note, 8 (FS-T12), R2 |
| Review fix #3: no float; amounts as strings; DECIMAL sums | 5.1, 6.3 enforcement |
| Review fix #4: replace a Draft's lines as a whole in one transaction | 5.3, 6.3 enforcement |
| NULL-passes-CHECK as a general rule, with NULL tests | 6.3 note and SQL, 6.4 SQL, 8 |
| `row_version` dropped from `fee_catalog_groups`, kept on versions | 6.3 note and SQL |

## Decisions taken while writing (no owner decision needed; reported for review)

- **Applicability "not chosen" is NULL** on a Draft rather than a NOT NULL column with no default. It lets a Draft be saved before the choice and still makes activation impossible until both dimensions are chosen. Either form meets FS-07 rule 1 ("no default, blank never means All").
- **`excluded_from_enrollment_priority` has a DB default of 0, but the API requires an explicit value on group create**, so it is never set silently.
- **Draft archive with an unused term** is done by `AcademicTermService::archiveTerm` calling the version service inside the same transaction, which keeps the lock order calendar → term → group → version.

## Results

| Check | Result |
|---|---|
| Code, SQL, database | Not changed (docs only) |
| Tests | NOT TESTED (no code). Full suite re-run after FS-T6 |

## Risks

None new. Rollback: revert this commit.
