# FS-T2: Fee Setup Schema Evidence (local dev)

| Field | Value |
|---|---|
| Date | 2026-11-13 |
| Task | FS-T2, read-only evidence. Nothing was written to any database. |
| Database | Local XAMPP `pms_payment_db` (the Payment DB set in `config/local.php`). Not production. |
| Server | MariaDB **10.4.32**, `sql_mode = NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION` |
| Scope | Fee Setup tables only. Billing and Registrar integration are parked by the owner (2026-11-13). Billing tables appear only where they reference fee tables. |
| Scripts | Session scratchpad `fst2.php`, `fst2_data.php` (SHOW CREATE TABLE, COUNT, information_schema reads only) |

## 1. Result

The FS-T1 section 3 "current schema map" **matches the local dev database**. Migration A (terms) and migration B (catalogue and group versions) from FS-T1 section 6 are **not applied**. No `academic_*`, `fee_catalog_*`, `fee_group_versions`, `fee_breakdown_lines`, or `fee_program_codes` table exists. There is no migration-tracking table.

## 2. Tables and row counts

| Table | Rows | UI meaning today |
|---|---|---|
| `fee_groups` | 2 | Fee Category (Academic Fees, Non-Academic Fees) |
| `fee_categories` | 6 | Fee Group (Miscellaneous, Supplementary Fees, Laboratory & Computer, Student Council & Organization, Other, Tuition) |
| `fee_types` | 8 | Extra layer under `fee_groups`; not in the J1 hierarchy |
| `fees` | 49 | Fee Breakdown master |
| `fee_versions` | 2 | One version per **fee** per AY + semester |
| `fee_applicability` | 2 | Per fee version: `course`, `year_level`, All flags |
| `fee_billing_campaigns` / `_items` / `fee_billing_assignments` | 0 / 0 / 0 | Legacy bulk billing |

No triggers on any `fee%` table.

## 3. Gaps against the approved decisions (Fee Setup only)

| # | Finding (ACTUAL) | Decision it conflicts with | Handled by |
|---|---|---|---|
| E1 | No AY or term table. AY is free text `academic_year VARCHAR(20)`; semester is `ENUM('1st','2nd','Summer')` on `fee_versions` and `fee_billing_campaigns` | J5 term lifecycle | FS-T3 (migration A) |
| E2 | Versions are per **fee**, not per **Fee Group** | FS-02 (Fee Group Version with breakdown lines) | FS-T6 (migration B), FS-T8 |
| E3 | `fee_versions.behavior` still allows `Optional`, `Manual`; `is_required` column present | J4 (Standard / One-Time only) | FS-T10 freezes legacy; new tables omit them |
| E4 | `fee_versions.effective_status` has no `Superseded` | FS-02 lifecycle | FS-T6 |
| E5 | `chk_fee_versions_amount CHECK (amount >= 0)`; 1 fee has `default_amount = 0` | FS-04 (amount > 0) | New lines table enforces `> 0`; legacy row stays frozen |
| E6 | `fees.category_id` is nullable with `ON DELETE SET NULL`; 1 fee has NULL category | J1 (every breakdown belongs to a group), FS-05 | FS-T6 (`fee_catalog_group_id` NOT NULL for new rows) |
| E7 | 47 of 49 fees have no `fee_code`, no `fee_type_id`, and `identity_status` NULL | FS-01 identity and archive | FS-T7; legacy rows stay frozen (OD-1) |
| E8 | Applicability uses free-text `course`; no program list | FS-07, OD-2 (admin program list) | FS-T7 (`fee_program_codes`) |
| E9 | `fee_types` mixes levels: "Supplementary Fees" and "Miscellaneous Fees" are types while Supplementary and Miscellaneous are also `fee_categories` rows | J1 three-level hierarchy | New catalogue replaces it; no data change in Release 1 |
| E10 | Duplicate fee names (`test` ×5, `exam`, `Insurance`, `Webinar`, and two names that look like student numbers) | FS-01 rule 5 (unique active names) | Legacy test data; stays archived history. No deletion |
| E11 | Version 1 (fee 79): Active, ₱100, applies to all courses, year level `4` only. Version 2 (fee 81): Draft, ₱500 | Plan R2: fees 79 and 81 are testing | Archive in the new design; do not delete |

## 4. What must not be deleted

`billing_items` references **42 of 49** fees (`billing_items_ibfk_2`) and `fee_versions` (`fk_billing_items_fee_version`). `billing_run_fee_versions` also references `fee_versions`. Old fees can only be **archived or frozen**, never deleted. This matches the approved "no production wipe" rule.

## 5. Not verified

| Item | Why | Needed |
|---|---|---|
| Production (HostForge) MariaDB version and schema | Console is read-only and run by the owner | Owner runs: `SELECT @@version, @@sql_mode, @@time_zone, @@collation_server, @@default_storage_engine;` |
| Behaviour on MariaDB 11.8.8 | Local is 10.4.32 | Plan step 1.9 rehearsal server on port 3398 |
| Whether the same migrations are applied on production | No migration-tracking table | Compare a fresh production `SHOW CREATE TABLE` export |

## 6. Other notes

- Collation differs: fee tables `utf8mb4_general_ci`, `billing_items` and allocation tables `utf8mb4_unicode_ci`. New Fee Setup tables should use `utf8mb4_general_ci` to match the fee tables they join.
- `billing_items.billing_id` FK is `billing_items_ibfk_1 ... ON DELETE CASCADE` (FS-T1 N5). Billing workstream (FS-T12), parked.
