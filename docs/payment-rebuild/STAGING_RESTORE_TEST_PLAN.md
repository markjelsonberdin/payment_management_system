# Staging Schema Restore and Verification Plan

**Approval gate:** DBA/security authorization required before any export or restore. This document is a procedure; none of its commands have been run.

## 1. Export schema only

From an authorized DBA workstation, use the organization's approved MariaDB client and credentials stored outside shell history. Export only the Payment schema DDL, with routines/events/triggers included only if explicitly needed and approved. Use `mariadb-dump --no-data` (or the approved equivalent), omit all `INSERT` data, and do not export credentials or unrelated schemas. Send the artifact only through the approved confidential channel. Record source server version, export timestamp, schema name alias, SQL mode, charset/collation, and tool version in a sanitized manifest. Do not place production usernames, hostnames, or grants in this repository.

Before sharing, verify the artifact contains no `INSERT`, `REPLACE`, student/payment rows, secret literals, or credential data. Prefer a schema-only metadata report (`SHOW CREATE TABLE`, `SHOW CREATE TRIGGER`, index/constraint metadata) when a dump file is not needed.

## 2. Isolated restore

- DBA provisions a disposable, isolated staging database with no production connectivity and synthetic-only records.
- Match the intended target MariaDB version and relevant SQL mode, charset/collation, and engine support.
- Restore schema-only DDL with a staging-only definer strategy approved by DBA; do not blindly preserve production DEFINER identities.
- Capture restore errors/warnings and resulting metadata. Never point application credentials at production during this test.

## 3. Verification

- Compare all 49 table names, columns, types, defaults, nullability, generated fields, primary/foreign keys, indexes/unique/check constraints against the source inventory and approved migration state.
- Compare four expected triggers, event/timing/body, trigger order, definer strategy, and dependent privileges.
- Confirm migration-defined tables and OCR variants; record drift, do not auto-repair.
- With synthetic data only, test billing/item balance triggers, allocation boundaries, rollback behavior, duplicate/idempotent payment handling, FK/unique/check enforcement, cashier idempotency, sale void/reversal references, webhook duplicate/signature paths via existing application tests/mocks where safe.
- Run before/after aggregate invariants and inspect that rollback leaves no partial financial state. Do not send live provider requests or create live transactions.

## 4. Reconciliation and decision gate

Capture pre/post schema hashes and metadata diffs. For any later data migration, separately define approved read-only pre/post counts and financial control totals (billing amount/discount/paid/remaining, allocation sums, payment status/environment, refund/reversal totals, cashier totals, receipt sequence, actor reference counts). Any unexplained delta, missing trigger/constraint, unexpected data-bearing export, restore warning affecting semantics, or failed invariant is a stop condition.

## 5. Rollback

This phase changes no database. For a future approved migration, require a tested backup/restore point and a written rollback sequence before execution. Stop writers only under a separately approved maintenance plan. DDL can implicitly commit; restoring schema alone will not undo financial writes. If any financial record, allocation, receipt, trigger effect, or actor attribution is changed unexpectedly, halt, preserve logs, and restore from the approved recovery plan; do not attempt ad hoc reversal SQL.
