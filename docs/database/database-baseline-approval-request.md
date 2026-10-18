# SMS2 Database Baseline and Test-Environment Approval Request

**Decision requested:** approve the authoritative, data-free Core and Payment database baselines and a reproducible plan for an isolated integration-test environment.
**Current decision:** BLOCKED — no database initialization or migration is authorized.
**Repository evidence:** branch `codex/payment-stabilization-production`, commit `5edd40ffb3b38a40c30825f97fa65fc4884f95bb`.

Use the [database approval decision register](database-approval-decision-register.md) to record each independent decision. No request has been sent; this package is for authorized human review.

## Request to the Core DBA / Core application owner

Please provide or identify the approved, complete, data-free `sms2_db` baseline for this application release, together with its source, schema revision, checksum, required MariaDB version, engines, charset/collations, and initialization procedure.

The repository installer at `database/install.php` expects `database/sms2_db.sql`, which is absent. The installer also seeds roles, permissions, system settings, and an audit record. Please make explicit decisions on:

1. What approved schema artifact replaces the missing file, and who owns it?
2. Which Core-wide roles and permission seeds are valid for this release?
3. Should legacy `admin` and `finance` roles remain, be mapped, or be retired through a separately reviewed migration? How should `admin` normalization to `superadmin` be handled?
4. How are canonical Payment roles (`mis_admin`, `accounting_admin`, `accounting_officer`, `cashier`) represented and granted, given that the installer does not explicitly seed `mis_admin` or `cashier`?
5. Which authentication/security tables are part of the baseline versus created by security helpers, and what is their approved initialization order?
6. Which synthetic, test-safe role/permission seed values and MIS Admin test identity procedure are approved for the isolated environment?

Please confirm the baseline contains no production rows, account credentials or password hashes, personal data, or production secrets. If any seed data is required, list it and confirm it is synthetic and reviewed.

## Request to the Payment DBA / Payment application owner

Please provide or identify the approved, complete, data-free `payment_db` baseline for the same application release. Include its source, schema revision, checksum, MariaDB version, charset/collations, storage engines, required triggers/routines, and approved installation prerequisites.

The repository contains 61 SQL files and 10 Markdown notes in `modules/payment/database/migrations/`, but no approved complete baseline-to-current migration order. `modules/payment/database/payment.sql` is referenced as a target-schema reference but is absent. Please decide:

1. What artifact is the authoritative complete Payment baseline?
2. Which of the inventoried migrations apply to the selected release and which are obsolete, production-only, test-only, optional, or excluded?
3. What is the exact ordered sequence, including preflight, migration, seed/configuration, validation, and rollback/recovery steps?
4. Which scripts target Core rather than Payment, and how must they be coordinated with Core initialization?
5. Which Payment tables/columns/indexes and foreign keys are baseline requirements for authentication integration, billing, payments, concerns, audit, Cashier, and School Sales?
6. Should MIS-5B OCR be included in the isolated schema validation? Its migration is incremental and expects existing InnoDB `payment_concerns` and `ocr_results`; the preflight checks `concern_id INT UNSIGNED` primary key, OCR identity columns, and `utf8mb4`. Please confirm those parent definitions in the approved baseline and the exact OCR migration sequence.
7. What is the approved MariaDB version and collation strategy, including compatibility for UCA1400 references and all required CHECK/JSON, FK, InnoDB transaction, and `SELECT ... FOR UPDATE` behavior?

Please document how MariaDB implicit DDL commits affect recovery and identify a verified restore/recovery procedure for the disposable test databases. A rollback script alone is not evidence of full recovery.

## Request to the Security lead / Hostforge administrator

Repository review cannot verify Hostforge export jobs or artifacts. Please coordinate with Hostforge through the authorized channel and record:

1. Whether an export job/artifact exists for the reported incident timeframe.
2. Artifact storage location classification, status, retention/deletion requirements, and access principals.
3. Whether access history is available and whether any additional incident/privacy handling is required.
4. The approved handling, restricted storage, and retention/deletion process for any downloaded SQL exports already present locally.
5. Whether the proposed synthetic test identities, database credentials, and isolated host/network controls meet security requirements.

Do not include production records, credentials, hashes, personal identifiers, or secrets in the approval response. Use ticket/reference IDs and sanitized aggregate statements where evidence must be recorded.

## Version and compatibility decision requested

Please approve a single target application release and MariaDB version for the isolated environment. Repository evidence varies: Composer permits PHP `>=8.1`, the Docker image uses PHP 8.4, MIS-5B preflight requires MariaDB `>=10.2` for CHECK/JSON support, a Cashier note names MariaDB 10.4 compatibility, and Phase 5B/5D documentation names MariaDB 11.8.8. One migration minimum is not a project-wide compatibility certification. Confirm required PDO MySQL/extensions, InnoDB, `utf8mb4`, selected collation availability, foreign-key compatibility, transaction isolation/locking, and SQL-mode assumptions.

## Requested approval record

Please reply with explicit decisions or references for each section. “Approved” should identify the approving owner, date, applicable application commit, and artifact checksums; unresolved items should remain marked pending.

| Decision | Owner | Register ID | Current status |
|---|---|---|---|
| Core baseline and source | Core DBA | D-01 | `BLOCKED` |
| Core roles, permission seeds, and security-table sequence | Core/application owner + RBAC owner | D-03 | `NEEDS_EVIDENCE` |
| Payment baseline and source | Payment DBA | D-02 | `BLOCKED` |
| Applicable migration set and exact execution order | Payment DBA + application owner | D-04 | `NEEDS_EVIDENCE` |
| Application, PHP, MariaDB, engine, charset/collation targets | DBA + release owner | D-06 | `NEEDS_EVIDENCE` |
| OCR parent-schema compatibility and OCR migration inclusion | Payment DBA + OCR application owner | D-05 | `BLOCKED` |
| DDL recovery and isolated restore readiness | DBA | D-07 | `NEEDS_EVIDENCE` |
| Export artifact handling / retention / access review | Security lead + Hostforge administrator | D-08 | `NEEDS_EVIDENCE` |
| Isolated test DB authorization and synthetic identity procedure | DBA + security lead | D-09 | `BLOCKED` |
| Final isolated initialization authorization for the exact approved runbook | Core DBA + Payment DBA + application owner + Security lead | D-10 | `BLOCKED` |

## Evidence references

- `docs/database/database-baseline-approval-checklist.md` — approval gates and compatibility evidence.
- `docs/database/payment-migration-manifest.md` — per-file migration inventory and documented dependency edges.
- `docs/database/database-initialization-runbook.md` — proposed, non-executable test setup sequence and stop conditions.
- `docs/database/database-readiness-audit-report.md` — consolidated findings and gate status.
- `docs/database/database-ownership-and-dependency-matrix.md` — proposed Core/Payment ownership and integration boundaries.
- `docs/database/database-approval-decision-register.md` — per-decision status, dependencies, and authorized approval fields.

## Hold condition

Until all required decisions and artifacts are approved and recorded, keep Core/Payment test database creation, imports, installer use, migrations, and test-account creation on hold. This request does not authorize production database changes, deployment, or Google/PayMongo provider calls.
