# SMS2 Database Approval Decision Register

**Purpose:** track explicit, evidence-backed decisions from the Core DBA/application owner, Payment DBA/application owner, Security lead, and authorized Hostforge administrator.
**Current overall status: BLOCKED — database initialization is not approved.**
**Scope:** isolated test-environment preparation only. This register does not authorize production changes or SQL execution.

## Status rules

- `PENDING` — decision is outstanding; current evidence does not by itself block a future decision.
- `NEEDS_EVIDENCE` — the responsible owner must provide verification or an evidence reference before deciding.
- `APPROVED` — only an authorized human may set this after recording decision, approver role/identity, date, and evidence reference.
- `REJECTED` — an authorized owner rejected the proposed artifact or plan; record the reason and required next action.
- `BLOCKED` — a required artifact, prerequisite, or upstream approval is missing; dependent work must not proceed.

Approval of one decision **does not approve any other decision**. Do not mark `APPROVED` based on this repository review, a verbal assumption, or a document being present. Maintain `BLOCKED` for database initialization until all mandatory decisions and artifacts are approved.

## Decision records

Complete the evidence and approver fields only after an authorized human provides the decision. Current statuses below reflect repository evidence as reviewed; no approval is recorded.

| ID / decision | Responsible owner | Current status | Required decision, evidence, dependencies, and approval condition | Authorized record — approver / date / evidence reference / notes |
|---|---|---|---|---|
| D-01 Core baseline | Core DBA / Core system owner | `BLOCKED` | Identify and provide the complete approved, data-free `sms2_db` baseline, provenance, checksum, schema revision, required objects, engines, keys, and initialization prerequisites. The repository installer expects absent `database/sms2_db.sql`. Approve only after completeness and data-safety are attested. | Approver: ______; Date: ______; Reference: ______; Notes: ______ |
| D-02 Payment baseline | Payment DBA / Payment application owner | `BLOCKED` | Identify and provide the complete approved, data-free `payment_db` baseline with provenance, checksum, schema revision, required tables/indexes/FKs/triggers/routines, and prerequisites. `modules/payment/database/payment.sql` is absent; incremental migrations and populated dumps are not substitutes. | Approver: ______; Date: ______; Reference: ______; Notes: ______ |
| D-03 Legacy role compatibility | Core application owner + Payment RBAC owner | `NEEDS_EVIDENCE` | Decide the status/mapping of installer-seeded `admin` and `finance`, given `admin` normalizes to `superadmin` and current Payment bundles define `mis_admin`, `accounting_admin`, `accounting_officer`, and `cashier`. Confirm Student/Core ownership, grants, and any separately approved conversion plan. Do not rename/remove roles automatically. | Approver: ______; Date: ______; Reference: ______; Notes: ______ |
| D-04 Complete migration order | Payment DBA + application owner | `NEEDS_EVIDENCE` | Approve a release-specific manifest that classifies each applicable file as Core or Payment, test-only or production-targeted, migration/seed, preflight, validation, helper, completion, or rollback. Provide verified dependencies, exact order, exclusions, checksums, and stop conditions. The current inventory establishes only local edges, not a global sequence. | Approver: ______; Date: ______; Reference: ______; Notes: ______ |
| D-05 OCR parent-schema compatibility | Payment DBA + OCR application owner | `BLOCKED` | Compare approved Payment baseline definitions with MIS-5B preflight and migration: existing InnoDB `payment_concerns`, `concern_id INT(10) UNSIGNED` non-null PK, expected InnoDB `ocr_results` identity, `utf8mb4`, FKs/indexes, and the four additive OCR support tables. Approve the OCR migration inclusion and order only after baseline D-02 and version D-06 are resolved. | Approver: ______; Date: ______; Reference: ______; Notes: ______ |
| D-06 Runtime/version/collation target | DBA + release owner | `NEEDS_EVIDENCE` | Select the application release, PHP version, MariaDB version, required PDO driver/extensions, InnoDB/locking/SQL-mode behavior, charset, and collation strategy. Reconcile repository evidence including PHP `>=8.1`/Docker 8.4, migration-specific MariaDB minimums/targets, and UCA1400 references. Require compatibility evidence for the full applicable application, not one migration. | Approver: ______; Date: ______; Reference: ______; Notes: ______ |
| D-07 Backup and DDL recovery | DBA | `NEEDS_EVIDENCE` | Document a verified backup/restore process for isolated test DBs and failure recovery at each DDL boundary. Explain MariaDB implicit commits and why paired rollback scripts may not restore prior schema/data. Approve only when restore readiness and recovery decision points are evidenced. | Approver: ______; Date: ______; Reference: ______; Notes: ______ |
| D-08 Export security and provider handling | Security lead + Hostforge administrator/support | `NEEDS_EVIDENCE` | Confirm whether an export artifact exists, its storage classification/status, access principals/history, retention/deletion requirements, and incident/privacy handling. Record authorized provider/security references without copying records or secrets. Repository inspection cannot satisfy this decision. | Approver: ______; Date: ______; Reference: ______; Notes: ______ |
| D-09 Isolated test environment authorization | DBA + Security lead | `BLOCKED` | Approve isolated host, separate Core/Payment test DB names, least-privilege connection configuration, network/access controls, disposable synthetic MIS Admin identity procedure, and cleanup/retention. Depends on D-01 through D-08 as applicable. | Approver: ______; Date: ______; Reference: ______; Notes: ______ |
| D-10 Final initialization authorization | Core DBA + Payment DBA + application owner + Security lead | `BLOCKED` | Explicitly authorize the exact approved baselines, release-specific manifest, versions, seeds, and runbook revision for isolated test initialization. All preceding mandatory decisions must be `APPROVED`; record a single execution authorization reference. Does not authorize production changes or external provider calls. | Approver(s): ______; Date: ______; Reference: ______; Notes: ______ |

## Gate conditions

- **Baseline gate:** D-01 and D-02 are `APPROVED`, with checksummed artifacts and data-safety attestations.
- **Compatibility/plan gate:** D-03 through D-06 are `APPROVED`; migration ordering is supported by source evidence and the selected target.
- **Security/recovery gate:** D-07 and D-08 are `APPROVED` with evidence from authorized owners/provider.
- **Isolation gate:** D-09 is `APPROVED` after the prerequisites above.
- **Execution gate:** D-10 is `APPROVED` for the exact runbook revision. Until then, do not create databases, run the installer, import files, or execute migrations.

## Related package

- [Approval request](database-baseline-approval-request.md)
- [Approval checklist](database-baseline-approval-checklist.md)
- [Payment migration manifest](payment-migration-manifest.md)
- [Initialization runbook](database-initialization-runbook.md)
- [Readiness audit report](database-readiness-audit-report.md)
- [Ownership and dependency matrix](database-ownership-and-dependency-matrix.md)
