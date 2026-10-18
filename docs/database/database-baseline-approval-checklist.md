# SMS2 Database Baseline Approval Checklist

**Status: BLOCKED — approval and artifacts pending**
**Scope:** approval package only. This document does not authorize database creation, SQL execution, or migration execution.

Track each owner decision in the [database approval decision register](database-approval-decision-register.md). Approval of one gate does not approve the others.

## Required approvals and artifacts

| Gate | Required evidence | Owner | Status |
|---|---|---|---|
| Core baseline | Approved, complete, data-free `sms2_db` schema export, including required keys, indexes, constraints, and any routines/triggers | Core DBA / system owner | `BLOCKED` |
| Payment baseline | Approved, complete, data-free `payment_db` schema export, including OCR parent and support tables and any required triggers | Payment DBA / system owner | `BLOCKED` |
| Provenance | Source system, export method, timestamp, application release/commit, schema revision, and approving owner for each baseline | Exporting DBA | `NEEDS_EVIDENCE` |
| Data-safety attestation | Written confirmation that the approved baseline contains no production rows, credentials, hashes, personal data, financial records, or production secrets; list any reviewed test-safe seeds | DBA + security lead | `NEEDS_EVIDENCE` |
| Core seeds / RBAC | Review `database/install.php` role and permission seeds against current canonical roles and grants; approve the exact test initialization values | Core owner + Payment RBAC owner | `NEEDS_EVIDENCE` |
| Versions | Confirm application commit, PHP runtime if relevant to tests, MariaDB exact version, storage engines, charset/collations, and supported compatibility range | Release engineer + DBA | `NEEDS_EVIDENCE` |
| Migration manifest | Complete ordered list of applicable migrations, preflights, validations, and rollback/recovery actions; explain excluded scripts | DBA + application owner | `NEEDS_EVIDENCE` |
| OCR prerequisites | Confirm `payment_concerns` and `ocr_results` definitions match MIS-5B preflight; identify source of all other parent keys and storage requirements | Payment DBA + OCR owner | `BLOCKED` |
| Recovery | Tested restore method for disposable test databases; identify implicit-DDL-commit boundaries and recovery decision points | DBA | `NEEDS_EVIDENCE` |
| Export handling | Provider-side job/artifact status, storage location classification, access principals, retention/deletion policy, and audit evidence | Security lead + Hostforge administrator/support | `NEEDS_EVIDENCE` |
| Test isolation | Approval for isolated database names, credentials, network access, and a disposable test MIS Admin identity; no production data copied | DBA + security lead | `BLOCKED` |

## Application and schema ownership evidence

- Core application configuration is loaded by `config/database.php` (`SMS2_DB_*` with documented legacy `DB_*` fallbacks; default database name `sms2_db`). Payment uses `modules/payment/database/db_connect.php` and prefers `PAYMENT_DB_*`, with `DB_*` fallbacks; its default database name is `payment_db`. The baseline plan must use explicit separate test connection settings so a fallback cannot silently point both connections at an unintended database.
- The Core installer expects `database/sms2_db.sql`, absent from this repository snapshot. Do not reconstruct or substitute it.
- The installer seeds `admin`, `registrar`, `finance`, `accounting_officer`, `accounting_admin`, `hr`, `it_office`, `osa`, `qa`, `crad_officer`, and `student`, plus settings and permission rows. Current Payment permission bundles in `includes/authentication.php` explicitly define `mis_admin`, `accounting_admin`, `accounting_officer`, and `cashier`; `student` is a Core role. `smsNormalizeRoleKey()` maps `admin` to `superadmin`, but does not map `finance` to a canonical Payment role. Do not silently replace or grant legacy roles; application-owner approval is required for the intended compatibility/migration behavior.
- Shared auth code queries Core `users`, `roles`, and `role_permissions`; login also reads user identity/status/lockout fields. Security helpers create/use tables such as `login_throttles`, `security_otps`, password-reset tables, `user_authenticators`, and `user_passkeys`. Their exact approved baseline ownership and initialization sequence must be recorded by the Core owner.
- Payment API/services own financial and OCR records in Payment. OCR schema notes intentionally keep Core user IDs as actor snapshots rather than cross-database foreign keys. Any future FK or ownership change needs a separately approved design.

## Source findings requiring explicit resolution

- `database/install.php` references `database/sms2_db.sql`, which is absent from this repository snapshot. Do not substitute a populated dump or infer the missing schema.
- The installer seeds roles, permissions, settings, and an install audit record. Its current role seed includes legacy role names; compare the exact seed matrix with the current canonical RBAC before using it.
- `modules/payment/database/payment.sql`, referenced by the Cashier schema-impact documentation as a target-schema reference, is absent. `payment_db-05.sql` is not an approved initializer and must not be executed as one.
- `modules/payment/database/migrations/mis5b-ocr-foundation-preflight.sql` requires an existing InnoDB `payment_concerns` table with `concern_id INT UNSIGNED` primary key and a compatible InnoDB `ocr_results` table. This is a migration prerequisite, not a reason to create tables ad hoc.
- MIS-5B design notes describe MariaDB DDL implicit commits. A normal transaction rollback is not a complete recovery plan for that DDL.

## Approval record

Complete this section only with verified approvals; do not mark a gate complete based on verbal assumptions.

| Item | Approved value / evidence reference |
|---|---|
| Application release / commit | Pending |
| Core baseline filename, checksum, source, approval reference | Pending |
| Payment baseline filename, checksum, source, approval reference | Pending |
| MariaDB version and collation compatibility decision | Pending |
| Migration manifest version and approval reference | Pending |
| Export-handling decision / security ticket | Pending |
| Test-environment authorization reference | Pending |

## Compatibility evidence matrix

| Area | Repository evidence | Decision |
|---|---|---|
| PHP | `composer.json` requires PHP `>=8.1`; `Dockerfile` uses PHP 8.4 Apache. | Target PHP version for the integration test must be approved; Docker runtime is not evidence of local XAMPP compatibility. |
| PDO driver/extensions | Composer requires `ext-pdo_mysql`; Docker build explicitly checks `pdo_mysql`, `mbstring`, `curl`, `openssl`, `json`, `fileinfo`, and `zip`. | Confirm the test runtime has required extensions and PDO MySQL. |
| MariaDB | OCR preflight requires MariaDB >=10.2 for CHECK/JSON_VALID; Cashier notes one migration as MariaDB 10.4-compatible; Phase 5B/5D notes name MariaDB 11.8.8. A benchmark file records a prior 10.4.32 environment. | No single approved target version; DBA must decide and test all applicable scripts. |
| Engine / transaction | OCR preflight requires InnoDB for parent/support tables; application services use transactions and `SELECT ... FOR UPDATE`. | InnoDB and transaction/locking behavior must be verified on the approved target. |
| Character set / collation | OCR preflight requires database charset `utf8mb4`; OCR new tables specify `utf8mb4_general_ci` and ASCII binary keys. Phase 5D design notes specify `utf8mb4_uca1400_ai_ci`. | Collation availability and cross-table FK collation/type compatibility remain unverified for the selected server. Do not rewrite collations to force compatibility. |
| SQL features | MIS-5B uses CHECK constraints and `JSON_VALID`; service logic relies on InnoDB row locks. | Static minimum in OCR preflight is not a compatibility certification for the whole application. |

## Gate decision

**PASS** only when both approved baselines, versions, seeds, ordered migration plan, recovery procedure, export-handling decision, and test isolation approval are documented. Otherwise the decision remains **BLOCKED** and no database initialization or migration may proceed.

See the [decision register](database-approval-decision-register.md) for owner, evidence reference, approver, decision date, and notes fields.
