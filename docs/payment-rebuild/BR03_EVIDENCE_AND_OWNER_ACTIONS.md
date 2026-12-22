# BR-03 Evidence and Owner Actions

**BR-03 status: OPEN. G0-08, G0-09, G0-10, G0-15 and G0-16 remain unresolved. G0 remains NO-GO.**

## Reused evidence

- Source-derived 49-table inventory and static constraints: `FINANCIAL_SCHEMA_BASELINE.md`, `00-baseline/TABLE_CONSTRAINT_INVENTORY.csv`.
- Four source-defined triggers and known gaps: `FINANCIAL_TRIGGER_AUDIT.md`, `02-db-and-security/TRIGGER_COMPATIBILITY.md`.
- Financial invariants: `FINANCIAL_INVARIANT_MATRIX.csv` and `FINANCIAL_REGRESSION_CHECKLIST.md`.
- Restore and rollback procedure: `STAGING_RESTORE_TEST_PLAN.md`, `STAGING_TEST_EXECUTION_PLAN.md`.
- Existing risk register: `DATABASE_MIGRATION_RISK_REGISTER.md`.

## Current evidence status

- Source DDL and migrations: **source documented**, 44 base table definitions + 5 migration candidates.
- Authoritative deployed schema parity: **PENDING**; no approved schema-only export/metadata supplied or extracted.
- Deployed trigger definitions and definer privileges: **PENDING**.
- Staging restore and financial tests: **NOT RUN**; staging owner/isolation/DBA-QA approval not recorded.
- Production verification: **NOT PERFORMED**.
- Owner approvals: **PENDING**.

The only parity information available is source-vs-source reconciliation. It cannot classify deployed objects as matching, missing, or changed.

## Exact owner actions

| Owner | Required action | Closure evidence |
|---|---|---|
| DBA | Provide authorized schema-only metadata/DDL, server version/settings, migration state, all trigger metadata/body/order, and confidential definer/privilege review | Sanitized, versioned comparison package with source/environment/date provenance; no row data/secrets |
| Release / Deployment | Confirm isolated staging owner, network boundaries, deployed PHP/MariaDB versions, and no prod/shared DB/provider credentials | Signed staging manifest and access/config evidence with secrets redacted |
| Security | Approve extraction destination/redaction, stage isolation, definer handling, and test credential custody | Dated approval reference |
| QA | Validate fixtures are synthetic and database safety guards target only disposable `_test`; execute restore, trigger, financial, rollback tests after authorization | Commands, timestamps, redacted logs, assertions, before/after synthetic controls, test report |
| Accounting | Approve expected billing/allocation/receipt/refund/reversal controls and reconcile results | Signed invariant/control-total review |
| Development | Reconcile sanitized deployed metadata to source inventory and identify every external allocation writer/service interaction | Object-level diff with each difference categorized and disposition |

## Closure rule

Do not close BR-03 until G0-08 parity is reconciled, G0-09 trigger behavior/privileges pass, G0-10 isolated restore succeeds, G0-15 required synthetic financial/security regressions pass, and G0-16 rollback rehearsal is accepted. All unexplained differences, failed invariants, missing logs, or absent owner approvals are NO-GO. No production access or schema change is authorized by this package.
