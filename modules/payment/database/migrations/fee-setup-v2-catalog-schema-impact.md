# FS-T6 Migration B (`fee-setup-v2-catalog`): schema impact

| Field | Value |
|---|---|
| Date | 2026-11-14 |
| Target | **Dev only**: local `pms_payment_db` (also `pms_payment_db_test` for the test suite). Not production, not `payment_db`, not HostForge. G0 stays NO-GO. |
| Server | MariaDB 10.4.32 (XAMPP), `utf8mb4_general_ci`. **Needs an 11.8 test before production.** |
| Source design | FS-T1 Rev 4, section 6.3 and 6.3.1 |
| Files | `fee-setup-v2-catalog-preflight.sql`, `-migration.sql`, `-validation.sql`, `-rollback.sql`, this file |

## What it adds

| Object | Change |
|---|---|
| `fee_catalog_groups` | New. Fee Group master: fixed two-value category, system code, renamable name, allocation priority, `excluded_from_enrollment_priority` (FS-09 rule 10), Active/Archived with reason. Unique active name (case-insensitive) |
| `fees` | **Altered, additive:** `fee_catalog_group_id` (FK RESTRICT), `catalog_sort_order` (FS-05 rule 4), generated `catalog_active_name_key` + unique key, CHECK `chk_fees_catalog_identity`. Legacy rows keep `fee_catalog_group_id = NULL` and are not changed |
| `fee_group_versions` | New. Draft → Active → Superseded / Archived, one Active and one Draft per group per term (generated keys), applicability flags with **no default**, name snapshot at activation, `row_version` |
| `fee_breakdown_lines` | New. One amount > 0 per breakdown per version, Standard/One-Time, unique order |
| `fee_group_version_scopes`, `fee_breakdown_line_scopes` | New. PROGRAM / YEAR_LEVEL values; year levels `'1'`–`'4'`; codes uppercase, trimmed |
| `fee_program_codes` | New. Admin program code list (OD-2, OD-11), no data seeded |

All FKs are `ON DELETE RESTRICT ON UPDATE RESTRICT`. No trigger, no data, no change to `billing`, `billing_items`, `payment_allocations`, or any legacy fee table except the additive `fees` columns.

## Differences from the FS-T1 Rev 4 text (tightening only)

| # | Change | Why |
|---|---|---|
| B1 | Uppercase checks use `BINARY value = BINARY UPPER(TRIM(value))` | **Defect found by validation (T40, T43):** under `utf8mb4_general_ci`, `value = UPPER(TRIM(value))` is case-insensitive, so `'bsit'` passed. The FS-T1 proposal for `fee_program_codes` had the same defect |
| B2 | Program codes also reject inner spaces | Same format as the Registrar provider (a code is one token) |
| B3 | `chk_fees_catalog_identity`: a catalogue breakdown must have `identity_status` | `fees.identity_status` is nullable for legacy rows; the generated name key needs a status |
| B4 | `catalog_sort_order` on `fees` | FS-05 rule 4 puts breakdown order in the catalogue. It is the default line order for a new Draft; each version keeps its own `sort_order` |
| B5 | Extra CHECKs: version number ≥ 1, source kind ↔ source version, line order ≥ 1, 0/1 flags, non-empty names and codes | Cheap guards against service bugs |
| B6 | `chk_fgv_state` also requires `activated_by` on Active, `group_name_snapshot` on Superseded, and no `archived_at` on Draft/Active | Every required value `IS NOT NULL` (Rev 4 rule) |

## Results on dev `pms_payment_db` (2026-11-14)

| Step | Result |
|---|---|
| Backup | `D:\Payment-Rebuild-Lab\backups\pms_payment_db-pre-FS-T6-20261114-213823.sql` |
| Preflight | PASS |
| Migration | applied |
| Validation | **60/60 PASS** (9 structure, 51 behaviour, rolled back) |
| Rollback | complete: 0 tables, 0 `fees` columns left |
| Re-apply + validation | applied; **60/60 PASS** |
| Legacy baseline before → after | `fees` 49 rows, checksum `119231735703` → 49, `119231735703`; `fee_versions` 2, `fee_applicability` 2, `fee_groups` 2, `fee_types` 8, `billing` 3, `billing_items` 93, `payment_allocations` 92: unchanged |

## Rollback

`fee-setup-v2-catalog-rollback.sql` refuses while any catalogue or schedule row exists, or any `fees` row has `fee_catalog_group_id`. Tested on `pms_payment_db_test` with a program code inserted inside an uncommitted transaction: refused, and the row was rolled back. After that point, recovery is the backup or a forward migration.
