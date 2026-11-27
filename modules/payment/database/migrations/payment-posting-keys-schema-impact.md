# S0-2c — payment-posting-keys: schema impact

| Field | Value |
|---|---|
| Task | S0-2c (owner decisions C-1 to C-7 = A, 2026-11-27; this table is C-2) |
| Status | **Dev-only.** Applied only to local `_test` databases in S0-2c. G0 NO-GO: not for production or HostForge |
| Files | `payment-posting-keys-preflight.sql`, `-migration.sql`, `-validation.sql`, `-rollback.sql` (this folder) |
| Guard | Every script refuses unless `DATABASE()` is `pms_payment_db` or `pms_payment_db%_test` and the connection is from localhost; the migration also refuses when already applied and when `payments.payment_id` is not `INT UNSIGNED` |

## What changes

One **new** table. Nothing else.

| Table | Columns | Keys and rules |
|---|---|---|
| `payment_posting_keys` | `posting_key` VARCHAR(100) `ascii_bin`, `posting_source` ENUM(GATEWAY, CASHIER, CONCERN), `payment_id` INT UNSIGNED, `created_at` TIMESTAMP | PK `posting_key` (a key is used once); UNIQUE `uq_ppk_payment` (`payment_id`: one key per payment); `fk_ppk_payment` → `payments.payment_id` ON DELETE RESTRICT ON UPDATE RESTRICT; `chk_ppk_concern_key`: a CONCERN key must match `^concern:[1-9][0-9]*$` |

Triggers: `trg_ppk_no_update` and `trg_ppk_no_delete` refuse every change (AC-30.12). A posted key is a financial fact.

`ascii_bin` makes the key exact: `CONCERN:12` and `concern:12` are different keys, a trailing space is not ignored, and non-ASCII text is refused. The CHECK applies only to CONCERN rows, so a later GATEWAY key (S0-2d) is not bound by the concern pattern. The CHECK is enforced on MariaDB 11.8.8 and 10.4.32 (validation T-checks and the migration test, both versions).

Key type matches the referenced column (recorded from `SHOW CREATE TABLE` on the 11.8.8 test database, 2026-11-27): `payments.payment_id` is `int(10) unsigned`. Engine InnoDB, `utf8mb4_unicode_ci`, like `payments`.

**Not changed:** `payments`, `payment_concerns`, `billing`, `billing_items`, `payment_allocations`, `payment_allocation_selections`, `payment_selection_items`, and every existing trigger and key. Existing payments get no key row (no backfill).

## Ownership (SPEC-A1 C-2, DATA_OWNERSHIP_MATRIX)

| Table | Owner | Writer | Readers |
|---|---|---|---|
| `payment_posting_keys` | Payment & Ledger | `InProcessPaymentLedger` only, inside the posting transaction (CONCERN in S0-2c; GATEWAY in S0-2d) | `InProcessPaymentLedger` (key lock and replay) |

No other service may write or join this table. `PaymentConcernService` passes the key `concern:{concern_id}`; it never reads or writes the table.

## Data impact

The table starts empty. No existing row is read, changed or deleted by the migration.

New behaviour that depends on the table (code, same task): every CONCERN posting writes one key row in the posting transaction, after the payment and the selection and before the allocation. A replay locks the key (`SELECT ... FOR UPDATE`), compares the stored payment and selection, and returns the first result or 409.

The foreign key is RESTRICT, so a payment that has a key can no longer be deleted or renumbered. No application path deletes payments; test kits remove their own synthetic rows with the test-only helper below.

## Rollback

`payment-posting-keys-rollback.sql` drops the two triggers and the table **only when the table is empty**; otherwise it refuses and changes nothing (it never deletes ledger facts). After concern postings exist, recovery is the pre-migration backup plus an owner decision about those postings. Revert the S0-2c code commit together with the rollback: the S0-2c Ledger writes this table.

## Tests and the append-only rule

Same rule as the selection tables (owner decision 2026-11-25): only the test helper `tests/helpers/ledger-posting-key-test-kit.php`, only on `pms_payment_db_test` from localhost, drops the two triggers, deletes the key rows of its own test payments, and re-creates the triggers from the exact `SHOW CREATE TRIGGER` text (in `finally` and in a shutdown handler), then checks them against this migration file. The migration itself has no bypass. Every concern test refuses to start when a trigger is missing or differs from the migration.

## Run order (local `_test` only in S0-2c)

Preflight → migration → validation (every check must pass) → rollback → migration → validation, on MariaDB 11.8.8 and on XAMPP 10.4.32. Results: `docs/payment-rebuild/03-tests/S0-2c_CONCERN_LEDGER_POSTING_REPORT.md`.
