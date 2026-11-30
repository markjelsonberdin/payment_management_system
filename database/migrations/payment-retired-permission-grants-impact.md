# payment-retired-permission-grants — impact (RBAC-EV)

| Field | Value |
|---|---|
| Task | RBAC-EV (SPEC-02 rev 5, R-4; owner decision RE-2 = C, 2026-11-29) |
| Database | **Core** (`role_permissions`). Allowed targets: the local Core dev database `pms_core_db` and the local Core test database `pms_core_db_ui_test`, from localhost. Every other database is refused by each script, including `payment_db` and every `pms_payment_db*` database |
| Production | **Not run.** G0: NO-GO. See "Production" below |
| Files | `payment-retired-permission-grants-preflight.sql`, `-migration.sql`, `-validation.sql`, `-rollback.sql`, this file |

## Why

SPEC-02 R-4 retires four approval-type permissions from the Accounting Admin bundle: `billing.bulk.approve`, `payment.verify`, `ar.manage`, `payment.reconciliation.exception.approve`. After the code change no bundle contains them, and they are declared not implemented, so any grant row for them is dead. RE-2 = C removes those dead rows with a forward, reversible migration instead of leaving them in the grant store.

## What it changes

- **Target rows:** `role_permissions` rows of **any** role whose `module_key`, compared the way the application compares keys (`smsPermissionKeyFold`: lower case, trailing spaces ignored), is one of the four retired permissions or their registered alias `payment.managed_bulk_approve` (`paymentPermissionAliases()`). Nothing else.
- **New table** `payment_retired_grant_backup`: `id`, `role_key`, `module_key`, `granted`, `updated_at` (copied unchanged) plus `backed_up_at`. Its table comment records the row count and SHA-256 checksum of the target rows (`RBAC-EV retired grant backup;rows=N;sha256=…`), so the rollback can prove the backup is complete.
- In one transaction the migration copies the target rows into the backup and deletes exactly those rows; it rolls back if copied ≠ deleted ≠ measured, if the backup checksum differs, or if any other `role_permissions` row (count and checksum) changed.
- No other table, column, key, trigger or row changes. `role_permissions` has no triggers and no table references it by foreign key (checked by the preflight).

## Order and evidence

Preflight (read-only; prints the target rows by role and key as counts, the target checksum, and the count and checksum of every other row, plus a `SET` line for the validation) → mysqldump backup of `role_permissions` → migration → validation (8 checks; needs the preflight values) → rollback only if needed.

The validation proves: 0 target rows left; backup rows = rows the preflight counted = rows deleted; backup checksum and table comment match the preflight; every other row unchanged (count and checksum from the preflight).

## Rollback

`payment-retired-permission-grants-rollback.sql` re-inserts every backup row exactly (same `id`, `role_key`, `module_key`, `granted`, `updated_at`) and then drops the backup table. It refuses and changes nothing when:
- the backup is incomplete or changed (row count or checksum differs from the table comment);
- a backed-up `id` or (`role_key`, `module_key`) is present again, or retired rows were re-created;
- a backed-up role no longer exists in `roles`.

If the migration stopped before its delete (empty backup, every target row still present with the recorded checksum), the rollback only drops the empty backup table. In every refusal case, recover from the mysqldump backup taken before the migration.

After a rollback the retired keys are back in `role_permissions`, but the RBAC-EV code still denies them (no bundle contains them; they are declared not implemented and require an explicit grant). Reverting the code is a separate decision.

## Seed

`database/pms_core_schema.sql` no longer inserts the retired-permission row (`accounting_admin`, `payment.reconciliation.exception.approve`), so a fresh install does not recreate it.

## Historical migrations (not edited)

These earlier migrations still name a retired permission. They are historical and are **not** edited; on a database where they already ran, this migration removes the rows they created:
- `database/migrations/payment_reconciliation_permissions.sql` (granted `accounting_admin` / `payment.reconciliation.exception.approve`), with its `payment_reconciliation_permissions.md` and `payment_reconciliation_permissions_rollback.sql`.

Do not re-run `payment_reconciliation_permissions.sql` after this migration: it would re-create the retired row (the code would still deny it).

## Production

Not run, not authorized. Deploy step (also in the G0 deploy steps of `docs/payment-rebuild/PHASE_1_HANDOFF_CHECKLIST.md`):

> Core clean-up `payment-retired-permission-grants` — run on production Core only under G0 GO with owner approval, after a backup.

The production guard is the database-name check in each script: running on production needs a reviewed copy whose allowed name is the production Core database, approved with the G0 decision. Before that, the owner provides a read-only, sanitized export of the production Core `role_permissions` rows for the four roles (G0-01 evidence).

## Local results (RBAC-EV)

See `docs/payment-rebuild/03-tests/RBAC-EV_REPORT.md` for the run on each recorded Core database, on MariaDB 11.8.8 and 10.4.32.
