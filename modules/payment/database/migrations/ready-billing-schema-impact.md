# FS-T13b workflow storage

Four new Billing-owned InnoDB tables, eleven Payment-local RESTRICT foreign keys, JSON_VALID checks, two append-only event triggers. Existing Payment/Core tables, triggers, grants and financial contracts are unchanged. Money in payloads is DECIMAL text or integer centavos. Actor IDs have no cross-Core FK. Counts derive from assignments.

Only the explicitly listed local `_test` schemas are authorized. Back up Payment and Core before execution. Run preflight, migration, validation through the native MariaDB client; stop on any error. DDL is not transactionally reversible. A partial application must be reported, never repaired automatically. Rollback is permitted only when all four tables are empty; it never deletes workflow or audit rows.

Canonical writer acquires billing/items locks before workflow assignment/state locks, and commits financial and success metadata/event together. Metadata-only operations never acquire financial locks. Run reconciliation holds no locks while a student is generated. No production or dev application is authorized.
