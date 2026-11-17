# FS-T12: Migration C, Billing Schema (Report)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Authorization | Owner, 2026-11-17: FS-T12, one task, local dev only. No billing code change (FS-T13). No production. |
| Branch / base | `fee-setup/fs-t12-migration-c` from `rebuild/future-payment-system` `38b91bd`. That branch was fast-forwarded first from `18c2ce6` to `38b91bd` (D-1c plus the owner follow-ups); no force, nothing to `main` (`main` stays `80dcc2b`). |
| Read first | FS-T1 gap analysis Rev 4 §6.4 (and §7, §8 FS-T12 row, §12); FS-02, FS-03, FS-09 |
| Scripts | `modules/payment/database/migrations/billing-schedule-snapshot-{preflight,migration,validation,rollback}.sql` and `-schema-impact.md` |

## 1. What was built

The database now enforces all five owner items. The full design, with the reason for every key, is in `billing-schedule-snapshot-schema-impact.md`.

| Owner item | How the database enforces it | Proven by |
|---|---|---|
| 1. Billing snapshot on billing items | New columns: group version id, breakdown line id, category, group id and name, behaviour, `allocation_priority_snapshot`, line order, `excluded_from_enrollment_priority_snapshot`. The breakdown name is the existing `fee_name`, the amount the existing `amount DECIMAL(10,2)`, and the breakdown id the existing `fee_id`. A schedule item must carry the full snapshot (CHECK written with `IS NOT NULL`, amount > 0). A legacy item must leave all new columns NULL. Snapshots cannot be changed later (trigger), but payments still post. | T07, T13–T21, T42–T46; S9: no float column |
| 2. One-Time ledger, one charge per student per breakdown | `one_time_fee_ledger`, append-only. `UNIQUE (student_id, fee_id, charge_no)` with `CHECK charge_no = 1`. A CHARGE is allowed only on a One-Time schedule item of the same student and breakdown. | T24–T31, T37, T40–T41; two-session test |
| … re-charge after reversal stays OPEN (ISS-15) | Not decided. If it is ever approved, only the CHECK and the insert trigger change: no table rebuild, no data rewrite. Until then a reversed One-Time is **not** charged again (T37). | T26, T37 |
| 3. `billing_items` FK to RESTRICT | `billing_items_ibfk_1` (ON DELETE CASCADE) is replaced in one statement by `fk_billing_items_billing` RESTRICT/RESTRICT | S4–S6, T49, T50 |
| 4. One assessment billing per student per term | `UNIQUE (student_id, assessment_term_key)` on `billing`. Each schedule item also carries its billing's student and term; a composite FK keeps those copies equal to the billing. That allows each breakdown **once per student-term across all billings**, which closes FS-T1 review fix #1 (an Adjustment billing cannot re-charge it). | T01–T05, T08–T12; two two-process races |
| 5. REVERSAL with a NULL or empty reason refused | `chk_otfl_shape`: `reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0` | T32 (NULL), T33 (blank) |
| 6. Preflight first, stop on violating rows | The preflight stops on: orphan items (item 3), existing ledger rows (items 2 and 5), and billing rows that already carry a term (item 4). It also refuses the wrong DB, a missing A or B, a partly applied C, or an unexpected FK. Legacy rows are reported for information only. | See §3 |
| 7. Scripts, DB guard | Each of the four scripts refuses any database except `pms_payment_db` and `pms_payment_db…_test`, and any non-localhost connection | §3, guard probe |

## 2. Choices that need your confirmation

**Owner review (2026-11-17):** FS-T12 is not approved yet. Items 2, 3, and 4 below are **approved as-is**. Item 1 has been checked (`FS-T12_REVIEW_CHECKS_REPORT.md`, check 1; the recommendation is to keep it). Items 1 and 5 still await your decision.

1. **"Assessment billing" = `billing_type` Enrollment or Assessment.** An Adjustment billing for the same student-term is allowed, but it can never carry a breakdown that is already charged in that term.
   - This is the stricter reading. Narrowing it to Assessment only is a key change, with no data change.
2. **The new rules cover only new-schedule rows:** a billing with `academic_term_id`, or an item with `fee_breakdown_line_id`.
   - Legacy rows stay NULL and behave as before. Nothing is backfilled (OD-1: keep and freeze).
3. **Student and term copies on `billing_items`.** These are needed for a key across billings (item 4 and review fix #1). The composite FK means the copies can never disagree, which was FS-T1's reason for keeping the term only on the header.
4. **No FK from the new id columns to AY & Term or Fee Catalogue tables.** This follows FS-06 and ADR-001; billing validates the ids through the published reader in FS-T13.
5. **Four triggers:** snapshot immutability, ledger append-only, and two ledger shape guards.
   - The mutation check proved the insert trigger is needed. Without it, a REVERSAL that names itself is accepted.
   - HostForge must allow TRIGGER at deploy time (G0-09). The Payment DB already uses triggers.
   - **Recorded 2026-11-17, verified read-only by the owner on production:**
     - The production Payment database user has `ALL PRIVILEGES` on the Payment database, which includes `TRIGGER`.
     - `@@log_bin = 0`, so `log_bin_trust_function_creators` does not apply.
     - **The four triggers can be created at deploy.**
   - This settles the privilege part of G0-09 only. G0-09 still needs the deployed trigger definitions, their order, their definers, and a synthetic behaviour check after deploy.
   - Production deploy is still not authorized.
   - **Two findings from the same evidence (recorded 2026-11-17; not decided, not blocking FS-T12):**
     - **Least privilege.** `ALL PRIVILEGES` suits a deploy, but if the running PHP app connects with this same user, a compromised app could also `DROP` or `ALTER` Payment tables. Safer: a **deploy/migration user** (DDL and `TRIGGER`) and a separate **runtime user** limited to `SELECT`, `INSERT`, `UPDATE`, and `DELETE` only where a table needs it. Which user the app actually uses is not yet verified. **Decided 2026-11-17 (D-4):** split the deploy and runtime users before the next production migration.
     - **Recovery.** `@@log_bin = 0` means there is no binary log, so **no point-in-time recovery**: a restore goes back only to the last full backup. Take a full backup immediately before every migration (including migration C) and before any financial data change, and record it in the backup and rollback runbook (G0-16). Whether HostForge keeps its own snapshots is not verified.

## 3. Results

**Backups, taken before any apply** (`D:\Payment-Rebuild-Lab\backups\`):
- `pms_payment_db-11.8.8-pre-FS-T12-20261117-fs-t12.sql`
- `pms_payment_db_test-11.8.8-pre-FS-T12-20261117-fs-t12.sql`
- `pms_payment_db-10.4.32-pre-FS-T12-20261117.sql`
- `pms_payment_db_test-10.4.32-pre-FS-T12-20261117.sql`

**Preflight on the dev DB (both servers).** PASS, with 0 violations for items 2, 3, 4, and 5.
- Information only: 0 legacy student-terms have two or more assessment billings, and 1 legacy student-term-fee is charged twice (§5).

**Apply / validate / rollback / re-apply**

| Server | Database | Preflight | Apply | Validate | Rollback | Re-apply | Validate |
|---|---|---|---|---|---|---|---|
| **11.8.8** (`innodb_snapshot_isolation` ON, production `sql_mode`, `+08:00`) | `pms_payment_db_test` | PASS | applied | **65/65** | done | applied | **65/65** |
| 11.8.8 | `pms_payment_db` (3 billing, 93 items, 92 allocations) | PASS | applied | **65/65** | done | applied | **65/65** |
| **10.4.32** (XAMPP) | `pms_payment_db` | PASS | applied | **65/65** | done | applied | **65/65** |
| 10.4.32 | `pms_payment_db_test` (rebuilt by setup with A+B+C) | **refused** ("already exists"), as it should be | **refused** ("already applied") | **65/65** | done | applied | **65/65** |

The 65 checks are 12 structure checks and 53 behaviour tests. The behaviour tests run in one transaction that is rolled back; S11 confirms no row is left behind.

**Existing financial rows unchanged** (preflight baseline compared with the validation "after" row, same formula):
- `billing`: 3 rows, checksum `2772125590`
- `billing_items`: 93 rows, checksum `225605562592`
- `payment_allocations`: 92 rows

The values are identical before and after, on both servers and in both cycles.

**Rollback is exact.** A schema dump of `billing` and `billing_items` with triggers was taken before C and again after C plus rollback, ignoring AUTO_INCREMENT. The two dumps are **identical** on the 11.8 dev DB, the 10.4 dev DB, and an 11.8 scratch test DB. `billing_items_ibfk_1` is back to `ON DELETE CASCADE`.

**Rollback refuses once financial data exists.** Tested on a scratch `pms_payment_db_fs_t12_scratch_test`, which was dropped afterwards:
- a billing with `academic_term_id` → *"billing rows carry academic_term_id (financial records; forward-only)"*;
- a ledger CHARGE → *"one_time_fee_ledger has rows"*.

A `DELETE` on the ledger was refused (append-only).

**DB guard.** A database named `fs_t12_guard_probe` was refused by the preflight and the migration.

**Mutation checks (the tests catch real breakage):**
- **Validation:** with the ledger insert trigger, `uq_otfl_one_charge`, and `uq_billing_one_assessment_per_term` removed, 8 checks FAIL (T02, T03, T25, T28, T38, T52, S3, S7).
- **Race test:** each key was removed in turn, and each removal made the test FAIL:
  - no billing key → 2 billings for one student-term;
  - no item key → the breakdown is charged on both billings;
  - no ledger key → the second CHARGE did not wait.
- **Restore:** all keys were restored, and validation returned to 65/65.

**Concurrency** (`tests/payment-billing-schema-c-mariadb-regression.php`, new; part 11 of the suite):

| Check | 11.8.8 (snapshot isolation ON) | 10.4.32 |
|---|---|---|
| Two-process race: two Assessment billings, same student-term | **20/20** rounds, one winner each; loser refused with 1062 | 20/20 |
| Two-process race: same breakdown on the Assessment and on the Adjustment billing of one student-term | **20/20**, one winner each; 1062 | 20/20 |
| Two sessions: the second waits on the first item, then is refused after the commit | 1205 while waiting, then 1062 | same |
| Two sessions, One-Time ledger: a second CHARGE (other item, other term) waits on the first; after the first rolls back, it goes through; no ledger row committed | PASS | PASS |
| Total | **51 checks PASS** | 51 PASS |

**Full suite** (`tests/run-academic-term-tests.php`, now 11 parts) **on 11.8.8: SUITE PASS 11/11.**

| Part | Result |
|---|---|
| Service | 165 |
| Lock order | 8/8 |
| Concurrency | PASS |
| API | 60 |
| Catalogue | 47 |
| Schedule | 50 |
| Copy | 22 |
| Published | 45 |
| D-1 | 16 |
| D-1b | 18 |
| FS-T12 | 51 |

**On 10.4.32:** SUITE PASS 11/11, with the same counts.

**Fee Setup backend:** 55 checks ×3 on 11.8, and 55 checks ×3 on 10.4.

**Other tests without a database:**
- **61 PASS**, including the D-1c safe-error test (41) and the PayMongo hardening test (78).
- **4 BLOCKED:** payment-history export tests that need the `payment_history_test` DSN. This was already the case.
- **1 not a test:** `tests/payment-mis5-production-preflight.php` is the OCR environment probe. It reports `NOT_CONFIGURED` because there is no OCR `.env` or Google credentials (OCR is paused) and exits non-zero. It does not use the billing schema.

## 4. Existing tests that relied on CASCADE

- **No application code deletes from `billing`.** Checked with grep over `modules/`.
- **Every test cleanup that deletes billing rows deletes the items first:**
  - `tests/managed-billing-run-mariadb-regression.php`
  - `tests/managed-billing-writer-mariadb-regression.php`
  - `tests/helpers/cashier-or-race-kit.php`

  None of them depends on CASCADE.
- **Tests with positional `INSERT INTO billing … VALUES` use their own in-memory schemas** (for example `managed-assessment-service-regression.php`), not MariaDB, so they are unaffected.
- **The frozen Student Portal pages use `SELECT * FROM billing`.** They read columns by name, so the two new columns change nothing there.

## 5. Not in this task / open

- **No billing code changed (FS-T13).** FS-T13 must also:
  - map 1062 and 1020 on these keys to a 409, using the D-1 pattern;
  - move `managed_assessment_headers` to `(student_id, academic_term_id)`;
  - write the item and its ledger CHARGE in one transaction.
- **FS-03 re-charge after reversal and mid-year transferees:** still open (owner / client).
- **Legacy dev data, information only, not touched:** student 850 has fee 42 twice (items 11 and 31) on one 2026-2027 1st-semester Enrollment billing, and both are paid. It is recorded as a possible double charge for Accounting review in `FS-T12_REVIEW_CHECKS_REPORT.md`. *(Corrected 2026-11-17: this is not the L5 defect.)* Migration C does not cover legacy rows; any fix needs an approved adjustment (ISS-15).
- **Committed ledger rows cannot be removed from a test database** (append-only). Tests keep ledger rows inside rolled-back transactions.
- **Production and HostForge:** not touched. This reaches production only through a later approved deploy.
