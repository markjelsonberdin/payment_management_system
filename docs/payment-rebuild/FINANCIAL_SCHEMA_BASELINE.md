# P0-E Financial Schema Baseline

**Status: STATIC SOURCE REVIEW COMPLETE; DEPLOYED SCHEMA AND STAGING RESTORE PENDING. G0 NOT APPROVED.**

## Evidence boundary

Reviewed the repository's checked-in `modules/payment/database/payment_db-05.sql`, migration DDL, existing `docs/payment-rebuild/00-baseline/database_table_inventory.csv`, trigger compatibility notes, allocation integrity notes/preflight, and relevant PHP services. No database connection, SQL execution, data export, or restore was performed. The source SQL contains data-bearing dump structure; it was inspected only for DDL and trigger definitions. No record values are reproduced here.

## Table and constraint coverage

The prior table inventory records 49 Payment tables. The local `payment_db-05.sql` DDL defines 44. Five additional table definitions are present in migrations: `cashier_payment_idempotency`, `ocr_usage_months`, `ocr_usage_ledger`, `ocr_scan_attempts`, and `ocr_image_cache`. The OCR scan/cache definitions appear in more than one migration and must be compared against deployed `SHOW CREATE TABLE` output before any migration.

`00-baseline/TABLE_CONSTRAINT_INVENTORY.csv` is a static parse of those local DDL sources, reconciled to the 49-name inventory. It records primary keys, foreign keys, indexes/unique constraints, check constraints, and source/version notes. The parser identified 66 FK constraints, 147 index entries, and checks on 15 tables. These are source-derived counts, not deployed counts. All 49 inventory names had a source DDL candidate and primary key in the reviewed sources; this does not prove that the live database matches them.

The 44+5 composition is a source-version reconciliation, not proof that a specific deployment ran each migration. The earlier inventory's dump-presence flags and the checked-in DDL fragment do not establish current production state.

## Financial model and invariants

- Billing headers and billing items hold assessed, paid, and remaining amounts; triggers maintain derived balances/status as described in `FINANCIAL_TRIGGER_AUDIT.md`.
- `PaymentAllocationService` locks and validates a verified payment and associated billing/student, checks source eligibility, disallows existing partial allocation without reconciliation, allocates positive cents across eligible billing items, rejects over-allocation, and commits/rolls back when it owns the transaction.
- The allocation insert trigger increments `billing_items.paid_amount`; the billing-item update trigger recalculates remaining/status. The application allocation service and trigger effects therefore form a coupled invariant.
- Cash sale creation uses a transaction, locks the student/catalog prices, requires an idempotency key, records cashier transaction/sale/line snapshots, and rolls back on error.
- Allocation and webhook records must not be treated as separate collections; one eligible allocation is counted once. Webhook duplication safeguards and signature checks are documented in source/routes, but live provider delivery behavior is not verified here.
- Refund, reversal, and void behavior must remain compensating/audited and must not be inferred from schema alone. See invariant matrix and risk register.

## Actor fields

The 42 actor-reference fields in `00-baseline/ACTOR_IDENTITY_REFERENCE_MATRIX.csv` must remain unchanged during identity migration unless an independently approved, provenance-preserving migration proves a safe transformation. Never conflate Payment `students.student_id` with Core/Registrar `user_id`. Keep source-qualified identity resolution as a separate decision; P0-D approvals and sanitized mapping evidence remain pending.

## Required next evidence

An authorized DBA must provide a schema-only export of the exact target database, plus server version, SQL mode, engines/charset/collation, trigger definitions and definer/grant context through an approved confidential channel. Then perform a disposable staging restore with synthetic data and execute the verification plan. Until then, deployed compatibility is **PENDING**.
