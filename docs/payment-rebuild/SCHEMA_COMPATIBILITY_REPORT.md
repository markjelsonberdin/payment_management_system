# Schema Compatibility Report

**Result: PENDING — no authoritative deployed schema or staging restore evidence available.**

## Compared evidence

- Existing inventory: 49 Payment tables.
- Checked-in `modules/payment/database/payment_db-05.sql`: 44 table definitions; header identifies MariaDB 11.8.8 and sets `NO_AUTO_VALUE_ON_ZERO` while exporting.
- Migration DDL supplies five additional table definitions matching names in the inventory. Two OCR tables have definitions in multiple migrations; exact version equivalence and applied migration state need comparison.
- Static constraint inventory is generated at `00-baseline/TABLE_CONSTRAINT_INVENTORY.csv`.
- Existing trigger set is documented in `FINANCIAL_TRIGGER_AUDIT.md`.

These sources are not sufficient to assert deployed schema equivalence, successful import, or compatibility.

## Compatibility checks still required

1. Exact target MariaDB version, storage engines, SQL mode, character sets/collations, time zone, and relevant server settings.
2. Schema-only `SHOW CREATE TABLE`/trigger output from the authorized current environment compared to source and migrations.
3. Whether target supports the dump's `utf8mb4_uca1400_ai_ci` collation. MariaDB documents UCA 14 collations as available beginning with 10.10.1; verify exact target support rather than relying on version inference. [MariaDB supported collations](https://mariadb.com/docs/server/reference/data-types/string-data-types/character-sets/supported-character-sets-and-collations)
4. CHECK constraint enforcement and syntax on the target. [MariaDB constraint reference](https://mariadb.com/docs/server/reference/sql-statements/data-definition/constraint)
5. Trigger definer account availability and required privileges; MariaDB states the definer supplies the trigger security context. [MariaDB CREATE TRIGGER](https://mariadb.com/docs/server/server-usage/triggers-events/triggers/create-trigger)
6. Migration history and duplicate/variant OCR table definitions; exact unique/index/FK/check semantics.
7. Restore rehearsal using schema-only DDL into an isolated disposable database on the target-compatible version.

No production comparison, import, restore, or compatibility execution was performed.
