# BR-03 Schema Parity Results

**Status: OPEN — deployed parity PENDING. No authoritative deployed schema evidence was supplied or extracted. G0 remains NO-GO; Phase 1 is NOT AUTHORIZED.**

## Reused source baseline

This report reuses `FINANCIAL_SCHEMA_BASELINE.md`, `00-baseline/TABLE_CONSTRAINT_INVENTORY.csv`, `00-baseline/database_table_inventory.csv`, `SCHEMA_COMPATIBILITY_REPORT.md`, `FINANCIAL_TRIGGER_AUDIT.md`, and `DATABASE_MIGRATION_RISK_REGISTER.md`; it does not regenerate the inventory.

Source evidence records 49 expected Payment tables: 44 definitions in checked-in `modules/payment/database/payment_db-05.sql`, plus five migration-defined table candidates (`cashier_payment_idempotency`, `ocr_usage_months`, `ocr_usage_ledger`, `ocr_scan_attempts`, `ocr_image_cache`). The static parser inventory has 49 rows and source-derived PK/FK/index/check details. Two OCR tables have definitions in multiple migration files; migration application state and exact versions remain unresolved.

## Parity classification

| Object/area | Source expectation | Deployed comparison | Classification |
|---|---|---|---|
| Table names | 49 names from current inventory | No authoritative deployed metadata supplied | **Unverified** |
| Columns/types/nullability/defaults/collations | Local dump + migration DDL, captured in source inventory | No deployed `SHOW CREATE TABLE`/metadata supplied | **Unverified** |
| PK/FK/unique/index/check constraints | Static inventory (source-derived) | No deployed constraint/index export supplied | **Unverified** |
| Migration/version state | 44 base + 5 migration candidates; duplicate OCR definitions noted | No authoritative migration ledger/applied-state evidence supplied | **Migration/version mismatch: Unverified** |
| Triggers | Four source definitions in trigger audit | No deployed `SHOW CREATE TRIGGER` or metadata supplied | **Trigger mismatch: Unverified** |
| MariaDB version/settings | Source dump header reports 11.8.8; settings in dump context | Target version, SQL mode, collation support, time zone and engines not supplied | **Unverified** |

No object can currently be classified as matching, missing in deployment, missing in source, or changed, because no authoritative deployed comparison artifact exists. This is a deliberate pending result, not a pass.

## DBA-only read-only extraction procedure

No extraction was performed. After DBA, Security, and Release authorization, the DBA should:

1. Confirm exact environment/schema identity through an approved secure console; record environment label, server product/version, server UUID only if policy permits, schema alias, UTC timestamp, SQL mode, time zone, default charset/collation, storage engines, and approved application migration ledger version. Do not include hostnames, usernames, passwords, grants containing sensitive identities, or connection strings in this repo.
2. Use a dedicated read-only metadata account and a controlled destination. Do not use application credentials. Do not query application rows or export `INSERT` statements.
3. Capture table/column metadata from `INFORMATION_SCHEMA.TABLES`, `COLUMNS`, `STATISTICS`, `TABLE_CONSTRAINTS`, `KEY_COLUMN_USAGE`, and `REFERENTIAL_CONSTRAINTS`, and obtain `SHOW CREATE TABLE` for every Payment table. Capture all triggers with `INFORMATION_SCHEMA.TRIGGERS`, `SHOW CREATE TRIGGER`, action order, event/timing/body, and a confidential DBA review of definer account existence/privileges. Keep raw output restricted; prepare a sanitized derivative for comparison.
4. Capture migration history/status from the actual migration tracker if one exists. If no tracker exists, DBA must document how applied migrations are established without inferring from filenames or object presence alone.
5. Verify the export contains only DDL/metadata: no `INSERT`, personal data, payment values, secrets, tokens, or credential material. Hash/version the restricted artifact; publish only sanitized diffs and approval references here.

Do not run production queries or extraction until the required authorization is explicitly recorded. Current status remains PENDING.

## Comparison and acceptance

Compare each of the 49 tables at column level (type, signedness, length, precision/scale, nullability, default, generated/auto-increment, charset/collation), then PK/FK/check/unique/index definitions, engines, triggers, and migration state. Classify each difference using the requested categories; assign owner and disposition. Any unexplained change or missing financial constraint/trigger blocks closure. G0-08 remains open until the sanitized authoritative comparison is reviewed and accepted by DBA/Development; trigger and staging gates are separate.
