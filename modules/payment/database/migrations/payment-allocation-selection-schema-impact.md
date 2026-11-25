# S0-2b2a — payment-allocation-selection: schema impact

| Field | Value |
|---|---|
| Task | S0-2b2a (owner decisions B2-1 to B2-5 = A, 2026-11-25) |
| Status | **Dev-only.** Applied only to local `_test` databases in S0-2b2a. G0 NO-GO: not for production or HostForge |
| Files | `payment-allocation-selection-preflight.sql`, `-migration.sql`, `-validation.sql`, `-rollback.sql` (this folder) |
| Guard | Every script refuses unless `DATABASE()` is `pms_payment_db` or `pms_payment_db%_test` and the connection is from localhost; the migration also refuses when already applied and when `payments.payment_id` / `billing_items.billing_item_id` are not `INT UNSIGNED` |

## What changes

Two **new** tables. Nothing else.

| Table | Columns | Keys and rules |
|---|---|---|
| `payment_allocation_selections` | `payment_id` INT UNSIGNED, `posting_source` ENUM(GATEWAY, CASHIER, CONCERN), `selection_type` ENUM(ENROLLMENT_PRIORITY, ALL_OUTSTANDING, LEGACY_CATEGORY, SPECIFIC_ITEMS, FEE_GROUP), `category_id` INT UNSIGNED NULL, `fee_catalog_group_id` INT UNSIGNED NULL, `created_at` TIMESTAMP | PK `payment_id` (one row per payment); `fk_pas_payment` → `payments.payment_id` ON DELETE RESTRICT; `chk_pas_targets`: `category_id` only for LEGACY_CATEGORY, `fee_catalog_group_id` only for FEE_GROUP, both NULL otherwise |
| `payment_selection_items` | `payment_id` INT UNSIGNED, `billing_item_id` INT UNSIGNED, `position` SMALLINT UNSIGNED | PK (`payment_id`, `billing_item_id`); UNIQUE `uq_psi_position` (`payment_id`, `position`); `fk_psi_selection` → `payment_allocation_selections.payment_id` RESTRICT; `fk_psi_billing_item` → `billing_items.billing_item_id` RESTRICT; `chk_psi_position` (`position` ≥ 1) |

Triggers: `trg_psi_before_insert` (items only for a SPECIFIC_ITEMS selection) and four append-only triggers, `trg_pas_no_update`, `trg_pas_no_delete`, `trg_psi_no_update`, `trg_psi_no_delete` (AC-30.12). A posted selection is a financial fact; a correction is a new posting.

Key types match the referenced columns (recorded from `SHOW CREATE TABLE` on the 11.8.8 test database, 2026-11-25): `payments.payment_id` and `billing_items.billing_item_id` are `int(10) unsigned`; `fee_categories.category_id` and `fee_catalog_groups.fee_catalog_group_id` are `int(10) unsigned`. Engine InnoDB, `utf8mb4_unicode_ci`, like `payments`.

**Not changed:** `payments` (including `allocation_context`, which other readers use; B2-2), `billing`, `billing_items`, `payment_allocations`, and every existing trigger and key. Rows posted before the migration get no selection row (B2-3, no backfill).

`category_id` and `fee_catalog_group_id` have **no foreign key on purpose**: `fee_categories` and `fee_catalog_groups` belong to Fee Catalogue & Policy (SPEC-A1 C-2). The ids are stored as posted facts; a later catalogue change does not alter them.

## Ownership (SPEC-A1 C-2, DATA_OWNERSHIP_MATRIX)

| Table | Owner | Writer | Readers |
|---|---|---|---|
| `payment_allocation_selections` | Payment & Ledger | `InProcessPaymentLedger` only, inside the posting transaction (CASHIER in S0-2b2a; GATEWAY in S0-2d, CONCERN in S0-2c) | `InProcessPaymentLedger` (replay comparison). Later: history page, reporting through a Ledger read |
| `payment_selection_items` | Payment & Ledger | same | same |

No other service may write or join these tables.

## Data impact

The tables start empty. No existing row is read, changed or deleted by the migration. The preflight reports the referenced key types, the engine and collation, and existing rows that could block the new keys (none can, because the new tables are empty and only reference primary keys).

New behaviour that depends on the tables (code, same task): every CASHIER posting writes one selection row (and its item rows for SPECIFIC_ITEMS) in the posting transaction; a CASHIER replay compares the stored selection.

Foreign keys are RESTRICT, so a payment or a billing item that is part of a stored selection can no longer be deleted. No application path deletes payments or billing items; test kits remove their own synthetic rows with the test-only helper below.

## Rollback

`payment-allocation-selection-rollback.sql` drops the five triggers and both tables **only when both tables are empty**; otherwise it refuses and changes nothing (it never deletes ledger facts). After postings exist, recovery is the pre-migration backup plus an owner decision about those postings. Revert the S0-2b2a code commit together with the rollback: the S0-2b2a Ledger writes these tables.

## Tests and the append-only rule

The cashier tests commit real walk-in postings in `pms_payment_db_test` and must remove their fixtures. Owner decision (2026-11-25): only the test helper `tests/helpers/ledger-selection-test-kit.php`, only on `pms_payment_db_test` from localhost, drops the four append-only triggers, deletes the selection rows of its own test payments, and re-creates the triggers from the exact `SHOW CREATE TRIGGER` text (in `finally`), then checks all four exist. The migration itself has no bypass: in `pms_payment_db` and in production the triggers always refuse. Every cashier test refuses to start when a trigger is missing.

## Run order (local `_test` only in S0-2b2a)

Preflight → migration → validation (every check must pass) → rollback → migration → validation, on MariaDB 11.8.8 and on XAMPP 10.4.32. Results: `docs/payment-rebuild/03-tests/S0-2b2a_SELECTION_STORAGE_REPORT.md`.
