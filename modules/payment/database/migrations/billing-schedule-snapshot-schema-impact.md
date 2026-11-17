# FS-T12 Migration C (`billing-schedule-snapshot`): schema impact

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Target | **Local only:** `pms_payment_db` (dev) or a `pms_payment_db..._test` database. Each script refuses any other database and any non-localhost connection. Not production, not `payment_db`, not HostForge. |
| Servers | MariaDB 11.8.8 (`innodb_snapshot_isolation` ON, production `sql_mode`, `+08:00`) and MariaDB 10.4.32 (XAMPP) |
| Source design | FS-T1 Rev 4 section 6.4, review fix #1; FS-02 rule 6, FS-03, FS-09 rule 10; owner task FS-T12 (2026-11-17) |
| Files | `billing-schedule-snapshot-preflight.sql`, `-migration.sql`, `-validation.sql`, `-rollback.sql`, this file |
| Code | **No billing code change** (FS-T13 does that). No application path writes the new columns yet. |

## What it changes

| Object | Change |
|---|---|
| `billing` | **Additive:** `academic_term_id` (term snapshot, nullable); generated `assessment_term_key` (= term for Enrollment and Assessment billings); `UNIQUE uq_billing_one_assessment_per_term (student_id, assessment_term_key)`; `UNIQUE uq_billing_term_ref (billing_id, student_id, academic_term_id)` as the target of the items' composite FK; index on `academic_term_id` |
| `billing_items` | **Additive:** `fee_group_version_id`, `fee_breakdown_line_id`, `billing_student_id`, `billing_academic_term_id`, `category_code_snapshot`, `fee_catalog_group_id_snapshot`, `group_name_snapshot`, `behavior_snapshot`, `allocation_priority_snapshot`, `line_order_snapshot`, `excluded_from_enrollment_priority_snapshot`, generated `term_breakdown_key`; CHECK `chk_billing_items_schedule_snapshot`; `UNIQUE uq_billing_items_student_term_breakdown`; `UNIQUE uq_billing_items_ledger_ref`; three indexes |
| `billing_items` → `billing` FK | `billing_items_ibfk_1` (**ON DELETE CASCADE**) replaced by `fk_billing_items_billing` (**RESTRICT/RESTRICT**), in one statement. New composite FK `fk_billing_items_billing_term (billing_id, billing_student_id, billing_academic_term_id)` → `billing (billing_id, student_id, academic_term_id)`, RESTRICT/RESTRICT |
| `one_time_fee_ledger` | **New**, append-only. CHARGE / REVERSAL rows; FKs to `students`, to the item (composite: same student and breakdown), and to itself (composite: same student, breakdown, item) |
| Triggers | New: `trg_billing_items_snapshot_immutable` (BEFORE UPDATE on `billing_items`; the existing `before_billing_items_update` is untouched and still recomputes `remaining_amount` and `status`), `trg_otfl_before_insert`, `trg_otfl_no_update`, `trg_otfl_no_delete` |

The breakdown name snapshot is the existing `billing_items.fee_name`, the amount is the existing `amount DECIMAL(10,2)`, and the breakdown id is the existing `fee_id`. No float column exists in `billing`, `billing_items`, or the ledger (validation S9).

## How each owner item is enforced (all by the database)

| Owner item | Enforcement |
|---|---|
| 1. Snapshot columns | Every schedule item must carry the full snapshot (CHECK, written with `IS NOT NULL`): version, line, student/term copies, category, group id and non-blank name, behaviour, line order ≥ 1, the enrollment-priority flag (0/1), a non-blank name, amount > 0, and no legacy `fee_version_id`. `allocation_priority_snapshot` may be NULL, because the real priority order (FS-05) is still open. A legacy item must leave every new column NULL. Snapshots cannot be changed later (trigger). Payments still update `paid_amount` (validation T44–T45). |
| 2. One-Time ledger | `UNIQUE (student_id, fee_id, charge_no)` plus `CHECK charge_no = 1` on CHARGE: one CHARGE per student per breakdown, for the student's whole stay. A reversed charge cannot be charged again (T37). **Re-charge after reversal stays open (FS-03 / ISS-15).** If it is approved later, only the CHECK (`charge_no = 1` → `charge_no ≥ 1`) and the insert trigger (require a REVERSAL of the previous charge and the next `charge_no`) change. There is no table rebuild and no data rewrite, so nothing is decided now. |
| 3. RESTRICT | `fk_billing_items_billing` RESTRICT. `DELETE FROM billing` with items now fails (T49, T50). |
| 4. One assessment billing per student-term | `uq_billing_one_assessment_per_term`. **Review fix #1:** each schedule item carries its billing's student and term. A composite FK keeps these copies equal to the billing, and `uq_billing_items_student_term_breakdown` allows each breakdown once per student-term **across all billings**, including an Adjustment billing (T09; two-process race 20/20). |
| 5. REVERSAL reason | `chk_otfl_shape`: REVERSAL requires `reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0` (T32 NULL and T33 blank are both refused) |

## Choices made here (please confirm)

| # | Choice | Why |
|---|---|---|
| C1 | "Assessment billing" means `billing_type` **Enrollment or Assessment**. An Adjustment billing for the same student-term is allowed, but it can never carry a breakdown already charged in that term. | Both types assess term fees. The stricter reading cannot double-bill; the key can be narrowed to `'Assessment'` later without touching data. |
| C2 | The rules apply only to rows created from the new schedule: a billing with `academic_term_id`, an item with `fee_breakdown_line_id`. Legacy rows keep NULL and behave as before (T06, T22). | Legacy fees are kept and frozen (OD-1). No data is backfilled or rewritten. |
| C3 | No FK from `billing.academic_term_id`, `fee_group_version_id`, or `fee_breakdown_line_id` to the AY & Term or Fee Catalogue tables | FS-06 and ADR-001 (module boundaries). Billing validates the ids through the published-schedule reader when it writes (FS-T13). |
| C4 | Student/term copies on `billing_items` (`billing_student_id`, `billing_academic_term_id`), kept equal to the billing by a composite FK | Owner item 4 and review fix #1 require a key across billings. The FK means the copies can never disagree, which was FS-T1's reason for keeping the term only on the header. |
| C5 | Triggers: snapshot immutability, ledger append-only, a CHARGE only on a One-Time schedule item, a REVERSAL only of an existing CHARGE | The mutation check showed the insert trigger is needed: without it, a REVERSAL that names itself is accepted (T38). |
| C6 | `uq_billing_items_ledger_ref` and `uq_otfl_entry_ref` exist only as FK targets | InnoDB needs a unique key on the referenced columns of a composite FK |
| C7 | The ledger collation is `utf8mb4_unicode_ci`, the same as `billing` and `billing_items` | R9: match the related tables |

## Notes for FS-T13 and later

- **Service errors.** A duplicate assessment billing or breakdown now fails with 1062. Under 11.8 snapshot isolation, a writer that read first and then inserts can also get 1020. FS-T13 must map 1062, 1020, 1205, and 1213 to a 409 "already assessed / try again" (the D-1 pattern).
- **Managed header.** `managed_assessment_headers` still keys on `(student_id, academic_year, semester)`. Moving it to `(student_id, academic_term_id)` is FS-T13 (FS-T1 section 6.4).
- **Ledger in tests.** The ledger is append-only, so committed test rows can never be removed. Tests keep ledger rows inside rolled-back transactions. A test database that holds a committed ledger row can only be recreated (`setup-academic-term-test-db.php --recreate`), not rolled back.
- **Production.** HostForge needs the TRIGGER privilege for these triggers. The Payment DB already has triggers (`before_billing_insert`, …), so this is expected to be available, but it must be confirmed at deploy time (G0-09).
  - **Confirmed 2026-11-17** (owner, read-only, production): the production Payment database user has `ALL PRIVILEGES` on the Payment database, including `TRIGGER`. `@@log_bin = 0`, so `log_bin_trust_function_creators` does not apply. The triggers can be created at deploy.
  - G0-09 still needs the post-deploy trigger definition, order, definer, and behaviour checks.
  - **Least privilege (finding, not decided):** if the app runs as this same user, it can also `DROP` or `ALTER` Payment tables. Proposed: separate deploy/migration and runtime users (see FS-T12 report §2 item 5).
  - **Recovery (finding):** `@@log_bin = 0`, so there is no point-in-time recovery. Take a full backup immediately before applying this migration in any shared environment.
  - Production is not authorized.

## Results (2026-11-17)

Full results are in `docs/payment-rebuild/03-tests/FS-T12_MIGRATION_C_REPORT.md`.

- **Validation:** 65/65 on apply and on re-apply. This holds on 11.8.8 (snapshot isolation ON, production `sql_mode`, `+08:00`) and on 10.4.32, for both the dev and the test database.
- **Existing rows:** the `billing` / `billing_items` / `payment_allocations` counts and checksums are unchanged.
- **Rollback:** exact, with an identical schema dump; it refuses once financial data exists.
- **Concurrency races:** 20/20 on both servers.
- **Suite:** 11/11 on both servers.

## Rollback

`billing-schedule-snapshot-rollback.sql` refuses while any ledger row, any billing item carrying a snapshot value, or any billing with `academic_term_id` exists. After that point, recovery is the backup or a forward migration. Rollback restores `billing_items_ibfk_1 … ON DELETE CASCADE` exactly.
