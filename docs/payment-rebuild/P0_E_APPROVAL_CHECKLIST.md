# P0-E Approval Checklist

**P0-E status: Source review documented; authoritative deployed schema and staging restore pending.**  
**G0: NOT APPROVED.**

## Evidence completed
- [x] Reconciled existing 49-table name inventory against local DDL candidates: 44 base definitions + 5 migration-defined definitions.
- [x] Generated static table/constraint inventory; source-only counts are labeled as such.
- [x] Reviewed four financial trigger definitions and documented definer/security implications and gaps.
- [x] Reviewed canonical allocation and school-sale transaction boundaries statically.
- [x] Recorded actor provenance preservation requirement and kept student identity namespaces distinct.
- [x] Prepared a schema-only DBA export and isolated synthetic staging procedure.
- [x] Documented financial invariants, risks, reconciliation and rollback gates.

## Pending DBA/owner evidence
- [ ] Authorized current schema-only export or metadata report for exact target database.
- [ ] Server version, SQL mode, engine, charset/collation and relevant settings.
- [ ] Deployed table/constraint/index comparison against the 49-name inventory.
- [ ] Deployed definitions and order for all triggers; definer existence and privileges reviewed confidentially.
- [ ] Confirm actual migration history, including OCR duplicate/variant definitions.
- [ ] Confirm every writer of allocations and whether update/delete is possible outside inspected PHP module.
- [ ] Authorized isolated staging instance with synthetic data and successful schema restore.
- [ ] Synthetic trigger/allocation/idempotency/rollback and financial invariant tests pass.
- [ ] Accounting review of pre/post control totals and approved stop/rollback conditions.
- [ ] Identity mapping and RBAC approval gates from P0-C/P0-D signed separately.

## Decision register
- [ ] DBA schema baseline accepted.
- [ ] Accounting financial invariants accepted.
- [ ] Security/DBA definer policy accepted.
- [ ] Migration rollback plan accepted.
- [ ] G0 implementation approval issued separately by authorized owners.

No item in this checklist authorizes production SQL execution or migration. G0 remains closed until approvals and missing evidence are supplied.

## BR-03 evidence status
- [x] Reused existing 49-table source inventory and four-trigger source audit; no duplicate inventory generated.
- [ ] Authorized deployed schema-only metadata, server settings, and migration state compared (G0-08).
- [ ] Deployed trigger definitions/order/definer privileges and synthetic behavior verified (G0-09).
- [ ] Isolated staging ownership, DBA/QA authorization, no-production route, and synthetic-only data confirmed; restore executed (G0-10).
- [ ] Financial/security synthetic regressions and control totals accepted (G0-15).
- [ ] Backup/rollback rehearsal completed and signed (G0-16).
- [ ] BR-03 owners (DBA, QA, Release, Security, Accounting, Development) sign closure evidence.

Current BR-03 findings are in BR03_SCHEMA_PARITY_RESULTS.md, BR03_TRIGGER_VALIDATION_RESULTS.md, BR03_STAGING_RESTORE_RESULTS.md, and BR03_EVIDENCE_AND_OWNER_ACTIONS.md. No deployed comparison or staging test was performed; G0 remains NO-GO.

