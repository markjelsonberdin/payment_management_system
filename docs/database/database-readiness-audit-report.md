# SMS2 Database Baseline and Integration Readiness Audit

**Audit status:** repository-side review complete; database initialization **BLOCKED**.
**Repository snapshot:** `codex/payment-stabilization-production` at `5edd40ffb3b38a40c30825f97fa65fc4884f95bb`.
**Method:** static source/documentation inspection only. No SQL, installer, migration, database query, provider request, or external system access was performed for this audit.

Track outstanding owner decisions in the [database approval decision register](database-approval-decision-register.md). It contains no approvals.

## Executive summary

The repository does not contain the Core schema file required by its installer, nor the referenced complete Payment target-schema file. The Payment migration directory has 61 SQL files plus 10 Markdown notes, but no complete approved fresh-install migration manifest. Migration files span Core and Payment, tests and production-targeted steps, seeds, DDL, validation, guarded rollback, and helper routines. Individual phase notes establish only local dependencies. They do not define an approved end-to-end initialization order.

The existing Core installer also seeds legacy roles and permission rows that need application-owner review against current Payment role bundles. The repository supports separate Core and Payment connection settings, but legacy environment fallbacks mean isolated test configuration must explicitly pin both targets. The target MariaDB version, full schema compatibility, and provider-side export handling remain unresolved.

**No database initialization, migration, test DB creation, or production change is authorized by this report.**

## Confirmed findings

| Status | Finding | Evidence |
|---|---|---|
| VERIFIED | Core installer references missing `database/sms2_db.sql`. | `database/install.php` constructs this path and exits if unreadable; direct repository existence check found no file. |
| VERIFIED | Installer seeds roles, permissions, system settings, audit record, and locks itself; `--force` is documented as destructive. | `database/install.php`, `database/README.txt`. |
| VERIFIED | Installer role seeds contain `admin`, `finance`, `accounting_officer`, `accounting_admin`, `student`, and other Core-wide roles; it does not explicitly seed `mis_admin` or `cashier`. | Role and permission arrays in `database/install.php`. |
| VERIFIED | Current Payment permission bundles include `mis_admin`, `accounting_admin`, `accounting_officer`, and `cashier`; Core normalization maps `admin` to `superadmin`. | `paymentRolePermissionBundles()`, `smsNormalizeRoleKey()` in `includes/authentication.php`. |
| VERIFIED | Payment DB connection prefers `PAYMENT_DB_*`; Core uses `SMS2_DB_*`; both retain legacy `DB_*` fallbacks. | `modules/payment/database/db_connect.php`, `config/database.php`. |
| VERIFIED | Payment migration folder contains 61 `.sql` and 10 `.md` files. SQL categories are 30 migration/seed/script, 11 preflight, 8 validation, 11 rollback, and 1 completion. | Direct filename inventory; detailed register in `payment-migration-manifest.md`. |
| VERIFIED | `modules/payment/database/payment.sql` is absent, though referenced as a target-schema reference by Cashier notes. | Existence check; `cashier-transaction-schema-impact.md`. |
| VERIFIED | MIS-5B migration creates four OCR support tables and references existing Payment parent objects. | `mis5b-ocr-foundation-migration.sql`; paired preflight and schema-impact note. |
| VERIFIED | MIS-5B preflight requires MariaDB >=10.2, `utf8mb4`, InnoDB parents, `payment_concerns.concern_id INT(10) UNSIGNED` PK, and compatible existing `ocr_results` identifiers. | `mis5b-ocr-foundation-preflight.sql`. |
| VERIFIED | OCR design requires InnoDB, FKs, unique/check constraints, row locks, and documents implicit DDL commits. | `mis5b-ocr-foundation-migration.sql`, `mis5b-ocr-foundation-schema-impact.md`, `OcrUsageGuardService.php`. |
| VERIFIED | Version requirements vary across the source: Composer PHP >=8.1; Docker uses PHP 8.4; MIS-5B says MariaDB >=10.2; a Cashier note says MariaDB 10.4-compatible; Phase 5B/5D notes name MariaDB 11.8.8. | `composer.json`, `Dockerfile`, migration/preflight/schema-impact files. |
| VERIFIED | Phase 5D notes specify `utf8mb4_uca1400_ai_ci`; OCR migration uses `utf8mb4_general_ci`. | `phase5d-2ha-book-metadata-schema-impact.md`, `mis5b-ocr-foundation-migration.sql`. |
| UNRESOLVED | A single MariaDB target version and collation strategy compatible with the whole application has not been approved. | No authoritative approval record in the repository. |
| UNRESOLVED | Hostforge export-job existence, artifact location, access history, and retention are not verifiable from repository files. | Requires authorized provider/security confirmation; not assessed externally here. |

## Core schema, authentication, and RBAC

The Core application connection is configured in `config/database.php`. Authentication code queries `users` and joins `roles` by `role_key`; it reads user login identity, password, status, failed-login, and lockout state. Permission lookups use `role_permissions`; settings and audit behavior use `system_settings` and `activity_logs`. Security helpers additionally create or use login-throttle, OTP, password-reset, authenticator, and passkey tables (`includes/security-workflow.php`, `includes/totp.php`, `includes/passkey.php`). This runtime behavior does not replace an approved complete baseline.

The Core installer seeds `admin` and `finance`; `smsNormalizeRoleKey()` maps `admin` to `superadmin`, while `finance` has no canonical Payment bundle in `paymentRolePermissionBundles()`. The current Payment bundles define `mis_admin`, `accounting_admin`, `accounting_officer`, and `cashier`; Student is a Core role. Do not silently equate role names or carry over grants. Application owners must decide which Core-wide roles remain, how migration/conversion affects existing users, and how a synthetic MIS Admin test identity is provisioned. The separate migration files `payment_accounting_admin_role.sql`, `payment_accounting_officer_grants.sql`, and `payment_mis_admin_role_conversion.sql` target Core and require separate review; they are not Payment schema initialization.

## Payment schema and migration findings

`modules/payment/database/db_connect.php` owns the Payment PDO connection and uses explicit `PAYMENT_DB_*` settings before legacy fallbacks. Payment records, concerns, gateway configuration, OCR evidence/quota, billing, allocation, and School Sales are accessed by module services. `payment_concerns` and `ocr_results` are assumed by OCR code and are not created by the MIS-5B four-table foundation. OCR design says Core actor identifiers are snapshots without cross-database FKs; this boundary should remain explicit in the approved schemas.

The migration register includes per-file classification, declared scope, observed object/operation indicators, and ordering evidence. It intentionally does not invent a global order. Some files are production-targeted or data-changing configuration/seed scripts; they are excluded from a fresh test initialization unless explicitly approved for an isolated test target. File suffixes do not guarantee behavior: preflight/validation files may use helper routine DDL, and rollback scripts can be destructive or refuse after dependent data exists.

Important locally documented edges include:

- OCR foundation requires existing compatible `payment_concerns` and `ocr_results`, a passing preflight, and a verified backup.
- Cashier receipt print tracking follows the School Sales Cashier migration.
- Category billing campaign changes follow the fee workflow and per-year-level migration.
- Managed billing Phase 5 follows the Phase 2 schema and its preflight.
- Phase 4B catalog work requires its Core audit extension and preflight; production reconciliation scripts are separately production-targeted.
- Phase 5B and 5D target Hostforge production and specify MariaDB 11.8.8; they are not test baseline scripts.

These edges do not define a full baseline-to-current plan. Do not run the migration list in alphabetical, numeric, or filename order.

## Version and compatibility matrix

| Component | Repository evidence | Status |
|---|---|---|
| PHP | Composer `>=8.1`; Docker image `php:8.4-apache-bookworm` | Test target version requires approval |
| PHP extensions | Composer requires PDO MySQL; Docker explicitly checks `pdo_mysql`, `mbstring`, `curl`, `openssl`, `json`, `fileinfo`, `zip` | Confirm actual test runtime |
| MariaDB | MIS-5B >=10.2; Cashier note says 10.4-compatible; Phase 5B/5D specifies 11.8.8; prior 10.4.32 appears in a benchmark environment artifact | Target **UNCONFIRMED** |
| Engine/locking | OCR uses InnoDB, transactions, `FOR UPDATE`; other Payment services also rely on row locks | Verify engine and lock behavior on approved MariaDB |
| Charset/collation | OCR preflight demands `utf8mb4`; OCR new tables use `utf8mb4_general_ci`; Phase 5D specifies UCA1400 collation | Cross-version collation and FK compatibility untested |
| SQL mode/features | CHECK constraints, JSON_VALID, FKs, unique indexes, transactional DML occur in migrations/services | Full compatibility requires isolated test evidence |

Do not treat a minimum required by one migration as a project-wide compatibility certification. Do not automatically downgrade collations.

## Ownership and integration boundary

See `database-ownership-and-dependency-matrix.md`. In brief: Core owns shared identity and authentication; Payment owns financial and OCR business records; Payment access depends on Core identity plus Payment permission policy/grants. The independent DB connection settings and legacy fallback behavior require explicit isolation checks. Repository evidence does not approve merging database ownership or adding cross-database FKs.

## Export security and recovery

No provider-side audit was performed. The authorized DBA/security lead and Hostforge administrator/support must determine whether export jobs/artifacts exist, where they reside, who can access them, whether access history exists, retention/deletion requirements, and whether incident/privacy escalation is required. Do not reproduce records or secrets in this package.

MIS-5B and other migrations include DDL. MariaDB DDL may implicitly commit, so `ROLLBACK` scripts do not guarantee restoration of the pre-migration schema or data. Approval must identify a verified isolated backup/restore process and failure recovery for each DDL boundary. No production backup or restore is claimed here.

## Readiness gates

| Gate | Status | Reason |
|---|---|---|
| A — Repository audit | PASS (repository scope) | Relevant files and references statically reviewed; no external verification implied. |
| B — Baseline definition | BLOCKED | Core schema source absent; complete approved Payment baseline absent. |
| C — Compatibility and migration plan | BLOCKED | Global version, collation, migration order, and recovery plan require approval/evidence. |
| D — Security and recovery | BLOCKED | Export artifact handling and recovery approval require authorized owners/provider. |
| E — Test initialization authorization | BLOCKED | Separate test DBs and synthetic identity need authorization after Gates B–D. |

## Required owner decisions

1. **Core DBA/system owner:** provide the authoritative data-free Core schema and seed plan; approve Core tables, role seeds, settings, audit and security-table initialization.
2. **Payment DBA/application owner:** provide the complete data-free Payment baseline and decide which migration files apply to the target application release.
3. **Application/RBAC owner:** resolve legacy `admin`/`finance` seed compatibility with canonical Payment roles and approve any conversion/grant behavior.
4. **DBA/release engineer:** approve MariaDB/PHP target, collation/engine requirements, ordered manifest, preflight/validation and DDL recovery plan.
5. **Security lead/Hostforge administrator:** confirm export artifact/access/retention handling and any incident response obligations.
6. **DBA/security lead:** authorize isolated database names, least-privilege credentials, and synthetic test identity after prior gates pass.

## Next action

Submit the [approval request](database-baseline-approval-request.md), [decision register](database-approval-decision-register.md), checklist, and supporting audit package to the authorized DBA, application owner, and security lead. Do not initialize databases until each blocked gate has its required evidence and approval reference.
