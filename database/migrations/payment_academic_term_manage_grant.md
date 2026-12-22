# FS-T5b: `academic_term.manage` explicit grant (Core RBAC)

| Field | Value |
|---|---|
| Database | **Core SMS2 database only** (`role_permissions` belongs to Core/Identity). Not a Payment database. |
| Change | One row: `('accounting_admin', 'academic_term.manage', 1)`. No schema change. |
| Pattern | Same as `fee.activate` (`payment_rbac_4g3_enforcement.sql`). |
| Applied | Local dev Core database `pms_core_db` only, 2026-11-14, after a backup (owner decision). |
| Production | **Not applied.** Needs coordination with the Core owner (team lead) at go-live, and a MariaDB 11.8 check. G0 stays NO-GO. |

## Files

| File | Purpose |
|---|---|
| `database/preflight/fs-t5b-academic-term-manage-grant.sql` | Read-only checks: database, unique key, role exists, existing rows, duplicates |
| `payment_academic_term_manage_grant.sql` | Inserts the row; keeps any existing row as it is |
| `payment_academic_term_manage_grant_validation.sql` | Read-only: one row, accounting_admin only, no duplicates |
| `payment_academic_term_manage_grant_rollback.sql` | Deletes that one row |

## Order

1. Back up Core. Run the preflight while connected to Core.
2. Apply the migration **before** the FS-T5b code is deployed. The code fails closed: without the row, `academic_term.manage` is denied, because it is on the explicit-grant list.
3. Run the validation.
4. Turn on `PAYMENT_FEE_SETUP_TABS_ENABLED=true` only after the validation passes.

## Rollback

Run the rollback SQL, then turn the feature flag off. Absent and revoked rows mean the same thing for an explicit-grant key (denied), so deleting the row is safe even after an administrator edited it.

## Effect on other screens

`academic_term.manage` is now in the `accounting_admin` role bundle, so it appears in the MIS Admin Roles & Permissions matrix (`paymentPermissionCatalog()`), like `fee.activate`. MIS Admin can revoke it there.
