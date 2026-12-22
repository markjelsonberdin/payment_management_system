# FS-T6: Migration B (catalogue and versions), dev only

| Field | Value |
|---|---|
| Date | 2026-11-14 |
| Authorization | Owner, autonomous batch (2026-11-14). Dev `pms_payment_db` only, after a backup. Local only, no push. G0 stays NO-GO. |
| Branch | `fee-setup/fs-t5b-t10-batch` |

## Objective

Create the Fee Catalogue and Fee Schedule Versions tables per FS-T1 Rev 4 on the dev Payment DB, with preflight, validation, rollback, and schema-impact files.

## Files

| File | Purpose |
|---|---|
| `modules/payment/database/migrations/fee-setup-v2-catalog-preflight.sql` | Read-only guards: target DB, localhost, MariaDB ≥ 10.4, migration A present, B absent, `fees` shape, collation, outbox; legacy baseline with a `fees` checksum |
| `…-migration.sql` | Six new tables and the additive `fees` change |
| `…-validation.sql` | 9 structure checks + 51 accept/reject tests in one rolled-back transaction, production `sql_mode`; NULL tests for every required-value CHECK; legacy counts and checksum after |
| `…-rollback.sql` | Guarded rollback; refuses while any row exists |
| `…-schema-impact.md` | What changed, differences from FS-T1 (B1–B6), results |
| `tests/setup-academic-term-test-db.php` | Builds the test DB with migrations A **and** B; refuses a schema dump that already has B's `fees` columns |
| `FS-T1-gap-analysis.md` | FS-T6 note on the case-insensitive CHECK defect |

## Decisions applied (from docs)

FS-T1 Rev 4 §6.3/6.3.1: no applicability default (FS-07); `excluded_from_enrollment_priority` (FS-09); `IS NOT NULL` in every required-value CHECK; `row_version` only on versions; amount > 0 (FS-04); Standard/One-Time only (J4); one Draft and one Active per group per term (OD-3); unique active names (OD-8); RESTRICT on every FK; utf8mb4_general_ci; additive `fees` change (OD-1 keep and freeze).

`catalog_sort_order` on `fees` follows FS-05 rule 4 (order configured in the catalogue); the FS-T1 text had the order on lines only. Both exist: the catalogue order is the default for a new Draft; each version keeps its own order.

## Results

| Check | Result |
|---|---|
| Test DB `pms_payment_db_test`: preflight → migrate → validate | first run found a **test defect** (strict mode reports a bad ENUM as SQLSTATE 01000; added a SQLWARNING handler) and a **real schema defect** (case-insensitive uppercase CHECK, fixed with BINARY) |
| Test DB: rollback → migrate → validate | **60/60 PASS** |
| Test DB: rollback refusal with a row present (negative control inside an uncommitted transaction) | refused (`45000`); row rolled back; 0 rows left, 6 tables intact |
| Dev `pms_payment_db`: backup → preflight → migrate → validate | **60/60 PASS** |
| Dev: rollback → re-apply → validate | rollback complete (0 tables, 0 columns left); **60/60 PASS** |
| Legacy invariants (dev) | `fees` 49 rows, checksum `119231735703` before and after; `fee_versions` 2, `fee_applicability` 2, `fee_groups` 2, `fee_types` 8, `billing` 3, `billing_items` 93, `payment_allocations` 92: unchanged |
| Suite `run-academic-term-tests.php` after the migration | **SUITE PASS 4/4** |

Backup: `D:\Payment-Rebuild-Lab\backups\pms_payment_db-pre-FS-T6-20261114-213823.sql`.

## Risks

- **Needs an 11.8 test before production.** Generated PERSISTENT columns, BINARY comparisons in CHECKs, and the ENUM-as-warning behaviour must be re-checked on 11.8.
- `fees` was rebuilt by the ALTER (copy algorithm, because of the generated column). Fine on 49 rows; on production size, plan a maintenance window.
- `academicTestReset()` deletes term rows only; once tests create versions (FS-T8), the reset must delete schedule rows first (RESTRICT FKs). Handled in FS-T7/FS-T8.

## Rollback

Run `fee-setup-v2-catalog-rollback.sql` on `pms_payment_db` while no catalogue rows exist; otherwise restore the backup above.
