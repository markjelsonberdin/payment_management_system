# SMS2 Isolated Database Initialization Runbook (Proposed)

**Status: NOT APPROVED / DO NOT EXECUTE**
This is a planning template. It contains no executable SQL and authorizes no database creation, import, migration, or account creation.

The [decision register](database-approval-decision-register.md) is the status source for each required approval. Every applicable decision must be approved before its dependent runbook step.

## Entry gate — all items must be approved

- [ ] DBA-approved, data-free Core baseline and checksum received.
- [ ] DBA-approved, data-free Payment baseline and checksum received.
- [ ] Source, owner, application release, and schema revision recorded for both.
- [ ] DBA/security attests no production rows, credential material, personal data, financial records, or production secrets are present.
- [ ] Exact MariaDB version, required engines, charset, collations, and application compatibility are approved.
- [ ] Core role/permission seeds reviewed against current canonical RBAC; approved seed values documented.
- [ ] Complete ordered migration manifest approved, including scope, preflight, validation, rollback/recovery, and excluded files.
- [ ] Export artifact handling and retention decision documented by security lead/provider administrator.
- [ ] Isolated test host, separate Core and Payment database names, credentials, access controls, and disposable test identity approved.
- [ ] Recovery plan covers MariaDB DDL implicit commits and has a verified restore path.

**If any item is unchecked: STOP. Keep initialization blocked.**

## Proposed phases after approval

### 1. Record approved inputs

Record baseline filenames and cryptographic checksums, source and approver references, application commit, MariaDB version, and migration-manifest revision. Keep artifacts in the approved restricted location; do not copy production dumps into the test environment.

### 2. Prepare isolation

The DBA creates only the separately approved disposable test databases and least-privilege test credentials. Confirm database names and connections point to the isolated test host before any schema operation. Never reuse `sms2_db`, `payment_db`, production credentials, or production data for this run.

### 3. Initialize Core

Use only the approved Core baseline and its separately approved seed procedure. Do not run the repository installer until its expected `database/sms2_db.sql` source and role/permission seed behavior are resolved and explicitly approved. Create no real staff or student identities; any test identity must be a documented synthetic fixture created by the approved test enrollment procedure.

Proposed sequence after approval: (a) verify the Core connection targets only the explicitly named isolated database; (b) apply the approved Core schema baseline; (c) apply only the approved Core seeds/compatibility migrations in DBA-approved order; (d) verify required identity, role, permission, settings, audit, and security tables/indexes read-only; (e) create a synthetic MIS Admin test identity only through the approved application enrollment flow. This is a proposal, not a verified sequence. The absent schema file, installer role mismatch, and exact security-table ownership are blockers.

### 4. Initialize Payment

Apply only the approved Payment baseline. Do not treat `payment_db-05.sql`, an exported production dump, or an incremental migration as a fresh-install baseline. Confirm the baseline provides the parent objects needed by the approved migration list before considering any migration.

Proposed sequence after approval: (a) verify the Payment connection targets only the explicitly named isolated database; (b) apply the approved complete Payment baseline; (c) compare baseline structure with the approved migration manifest; (d) apply only the migrations whose exact preflight passes, in the documented order, recording each result; (e) run the paired read-only validation; (f) confirm any rollback/recovery action is viable before advancing. No global sequence is currently approved.

### 5. Apply approved migrations

Follow the DBA-approved manifest exactly. For each migration, record target database, preflight result, operator, timestamp, script checksum, approval reference, validation result, and recovery decision. Stop on any unexpected object, non-PASS preflight, version mismatch, or partial application. Do not improvise table definitions to force a preflight to pass.

For MIS-5B OCR specifically, the approved baseline must already satisfy the preflight for `payment_concerns` and `ocr_results`; its four OCR foundation tables are incremental. The OCR switch must remain disabled. No Google OAuth or Vision request is part of schema initialization.

The current OCR migration creates `ocr_usage_months`, `ocr_usage_ledger`, `ocr_scan_attempts`, and `ocr_image_cache`, with InnoDB, foreign keys, unique/index constraints, CHECK constraints, and `utf8mb4` collations. Static source confirms the migration expects the existing `payment_concerns` and `ocr_results` parent schema. It does not establish that a fresh Payment baseline exists. MariaDB DDL may implicitly commit; a paired rollback script is not proof that a failed or partially completed DDL sequence can be transactionally reversed.

### 6. Validate in isolation

After approved schema work, validate Core connectivity, authentication tables, canonical roles/grants, and test-only login/session/CSRF behavior. Validate Payment schema and API workflows using synthetic data and provider mocks. Any real provider call requires separate authorization and is outside this runbook.

### 7. Recovery and closeout

If a migration fails, stop subsequent work. Follow the approved recovery decision for that specific DDL boundary; do not assume `ROLLBACK` reverses implicit commits. Restore only from the verified isolated-test backup when authorized. Record final schema/version checksums, test results, failed steps, cleanup/retention disposition, and DBA sign-off.

## Required execution log (complete only after approval)

| Step | Target test DB | Artifact/checksum | Preflight | Operator/time | Result | Recovery reference |
|---|---|---|---|---|---|---|
| Core baseline | Pending | Pending | Pending | Pending | Not run | Pending |
| Core seed procedure | Pending | Pending | Pending | Pending | Not run | Pending |
| Payment baseline | Pending | Pending | Pending | Pending | Not run | Pending |
| Approved migrations | Pending | Pending | Pending | Pending | Not run | Pending |
| Post-initialization validation | Pending | Pending | Pending | Pending | Not run | Pending |

## Exit gate

Mark the test environment ready only when all approved artifacts and migrations match their checksums, all validations pass, Core RBAC and login checks pass using synthetic identities, Payment checks pass using isolated data/mocks, OCR remains disabled, and the DBA records recovery readiness and sign-off. This does not authorize production deployment or live provider testing.
