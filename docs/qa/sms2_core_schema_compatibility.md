# SMS 2 Core Schema Compatibility — Proposed, Unapproved

**Target:** current `main / SMS2_system` architecture, on the working branch `codex/hostforge-image-optimization`.

**Status:** Partial schema reconstruction for review. No database was created or changed. The proposal is not canonical or executable-ready because the `activity_logs` contract and role catalog remain unresolved.

## Executive summary

The current checkout uses unprefixed Core queries and a separate Payment connection. Local `sms2_db` currently contains `sms2_*` tables, while `payment_db` contains the payment schema. Core login fails against the local Core database because the expected unprefixed `users` parent table is absent. The runtime OTP initializer creates a foreign key to `users(id)`, so creating the dependent security table cannot repair the missing parent.

The checkout does not contain `database/sms2_db.sql`, although `database/install.php` requires it. That installer also targets port 3306 directly; `config/database.php` defaults to 3307. It honors an existing `.installed` lock unless `--force` is supplied, and its comments state that `--force` can destroy data. Do not run it for this UAT setup.

Historical unprefixed DDL was found in Git history (including commits `7595889` and `b020f4e`). Those dumps contain data inserts and predate current structured audit fields. They are historical evidence only; no dump was restored and no row data was printed. A later dump in `ebdb8d0` uses `sms2_*` names and represents the alternate table-prefix generation.

## Core table inventory

| Table | Purpose / current evidence | Required fields or behavior | Classification |
|---|---|---|---|
| `users` | Authentication, account management, lockout, presence; `includes/authentication.php`, login handlers, user-management services | `id` INT UNSIGNED; username/email/password hash/full name/role/status; failed-attempt and lock fields; password-change flags/timestamps; optional student ID, notes, IP and presence. Historical DDL has corresponding fields. | Historical + confirmed query contract; full role catalog unresolved |
| `roles` | Role join and installer seed; `includes/authentication.php`, `database/install.php` | Unique `role_key`, label, description; historical DDL also has `id`, `is_system`, `created_at`. | Historical + confirmed |
| `role_permissions` | DB-backed module authorization; authentication/RBAC helpers and role management | `role_key`, `module_key`, `granted`; unique `(role_key,module_key)` used by upsert; historical DDL provides key and role FK. | Historical + confirmed |
| `system_settings` | Authentication defaults, maintenance settings and session-kick generations; `includes/security.php`, `includes/module-controls.php`, installer | `setting_key` primary key and text `setting_value`; upsert behavior requires unique key. | Historical + confirmed |
| `activity_logs` | Standard activity logging and structured outbox projection | Historical columns support standard logger. Current structured writer additionally requires `entity_type`, `entity_id`, `before_state`, `after_state`, `correlation_id`; duplicate correlation lookup requires unique key. | Historical base; structured extension unresolved |
| `password_resets` | Reset-token create/consume; `includes/authentication.php` | `id`, `user_id`, `token_hash`, expiry, used time, created IP/time; current code invalidates and consumes by user/token. | Historical + confirmed query contract |
| `security_otps` | OTP lifecycle; runtime `CREATE TABLE` in `includes/security-workflow.php` | `user_id` INT UNSIGNED FK to `users(id)` with cascade; purpose, code hash, expiry/use timestamps, module key; user/expiry indexes. | Confirmed runtime DDL |
| `password_reset_requests` | Account reset request workflow; runtime DDL in `includes/security-workflow.php` | User and optional admin FKs to `users(id)`; status, module, reason, requested hash, decision metadata; initializer may add `requested_password_hash` to older tables. | Confirmed runtime DDL |
| `login_throttles` | Per-login/IP attempt tracking; runtime DDL in `includes/security-workflow.php` | Auto-increment ID, unique 64-char throttle key, IP, attempts, lock time, updated time; unique key required by atomic upsert. | Confirmed runtime DDL |
| `user_authenticators` | TOTP metadata; runtime DDL in `includes/totp.php` | `user_id` PK/FK to `users(id)`; encrypted secret fields up to 512 chars, enabled and timestamps. | Confirmed runtime DDL |
| `user_passkeys` | Passkey credential metadata; runtime DDL in `includes/passkey.php` | User FK; unique credential ID (current main code says VARCHAR(255)); public key, counter, label, timestamps. | Confirmed runtime DDL |

Additional Core-only tables were not found in the inspected authentication, RBAC, settings and audit query paths. `activity_logs` is used by modules beyond the login path, so its unresolved contract blocks a complete application schema.

## Historical DDL comparison

| Component | Historical definition | Current requirement | Difference / action |
|---|---|---|---|
| Core naming | Historical main dump defines unprefixed tables; later dump defines `sms2_*`. | Current checkout directly queries unprefixed names; no prefix mapper is established. | Use unprefixed names for the proposed main UAT schema; do not rename or map the active prefixed database. |
| `users` / `roles` | Historical DDL includes compatible ID types, core account fields, unique username/email/role key and role FK. | Current code uses the account and lockout fields and joins role labels. `database/install.php` seeds only a subset while user-management accepts additional role keys. | Confirm the complete role catalog and seed coverage before retaining/enforcing the historical role FK. |
| `role_permissions` | Historical unique `(role_key,module_key)` and FK to roles. | Current RBAC uses exact-key lookups and duplicate-key upserts. | Compatible if every permission role key exists in the role catalog. |
| Security tables | Historical DDL partly overlaps; current PHP defines exact runtime DDL for OTP, reset requests, throttle, TOTP and passkeys. | Runtime initializers expect `users` to exist first. | Prefer current code definitions; provision parent `roles`/`users` before dependent tables. Move runtime DDL to a reviewed migration later only as a separate approved change. |
| TOTP | Historical dump modifies `user_id` as AUTO_INCREMENT. | Current initializer defines `user_id` only as the PK/FK, not auto-increment. | Historical auto-increment alteration is incompatible; use current initializer definition in the proposal. |
| Passkey | Historical dump is data-bearing and older. | Current `includes/passkey.php` defines `credential_id VARCHAR(255)` and unique index. | Use current runtime definition; do not reuse historical credential records or the alternate prefixed schema. |
| `activity_logs` | Historical base and Phase 4B preflight define baseline columns/indexes and the actor FK. | Phase 4B migration defines structured columns/indexes; Phase 5B makes correlation IDs unique. | Complete test-only DDL is now in the proposal, derived from code and migration evidence. |
| Installer | Expects missing `database/sms2_db.sql`; uses port 3306; has a force-reinstall path. | Local Core config defaults to port 3307. | Do not use installer for UAT. A dedicated non-destructive initializer requires a separate implementation approval. |

## `activity_logs` compatibility detail

The current writer inserts and reads: `user_id`, `user_name`, `role_key`, `action`, `module_key`, `entity_type`, `entity_id`, `detail`, `before_state`, `after_state`, `correlation_id`, `ip_address`, and `user_agent`. It validates UUID-v4 format for the correlation ID, validates JSON syntax for non-null state strings, and catches a duplicate-key event before checking the stored event for equality. The writer also imposes the following character limits: action 40, module 60, entity type 60, detail 500, user name 150, role 40, IP 45, user agent 255.

Resolved test-schema contract:

- `entity_id` is nullable `BIGINT UNSIGNED`, defined by `phase4b-core-audit-extension.sql`.
- `before_state` and `after_state` are nullable `LONGTEXT`; the migration explicitly selects LONGTEXT for MariaDB 10.4. The writer validates JSON before insert.
- `correlation_id` is nullable `CHAR(36)` with unique `uq_logs_correlation`, established by the Phase 5B idempotency migration. NULL remains valid for legacy `logActivity()` calls.
- `user_id` retains the historical FK to `users(id) ON DELETE SET NULL` so deleting a user preserves audit history.
- Indexes include baseline `idx_logs_user`, `idx_logs_action`, `idx_logs_created`, structured `idx_logs_entity`, migration-defined `idx_logs_module_action_created`, and correlation uniqueness.
- Request metadata is stored in `ip_address` and `user_agent`; event action values encode outcomes. There is no supported separate outcome/status column.

These source-derived choices apply to this disposable test schema only and do not approve a production migration.

## Role catalog and access boundary

`docs/qa/sms2_core_uat_roles_seed.proposed.sql` contains role identifiers found in the installer, current user-role allowlists, module role map, and Payment permission matrix. It includes aliases normalized by authentication (`admin`/`superadmin`, `crad`/`crad_officer`) so role FKs remain valid. No real users are seeded.

Payment capability ceilings come from `paymentRolePermissionBundles()` in `includes/authentication.php`. The seed grants those capabilities only to their existing roles. Runtime role ceilings and `paymentCapabilityImplemented()` continue to reject unsupported capabilities. Accounting Admin has explicit `ledger.view` and `ledger.export`; Accounting Officer retains its ledger/export bundle; Cashier receives only existing cashier history permissions; Student has no Payment History access; MIS Admin receives its technical/security bundle and no ledger access.

## Payment History & Ledger integration contract

The Payment UI uses the separate Payment PDO. Its table/query contract is:

| UI feature | Existing backend source | Authoritative data contract | Readiness / limitation |
|---|---|---|---|
| Verified Collections | `PaymentHistoryService::getPaymentSummary()` and `PaymentReportingScope::officialCondition()` | `payments`, `payment_allocations.applied_amount`; official predicate gates the sum. | Code path is present; database-backed result still needs UAT fixtures. |
| Total Transactions / Pending | `getPaymentSummary()` | Filtered `payments.payment_id` count and `payment_status = 'Pending'`. | Requires valid Payment test schema and fixtures. |
| Today's verified collections | `getPaymentSummary()` | Official predicate plus `DATE(payments.verified_at) = CURDATE()`, summed from applied allocations. | Uses server-side PHP/PDO SQL, not a JavaScript financial calculation. |
| Transaction table and filters | `getPaginatedPayments()`, `getTotalPaymentsCount()`, `normalizeFilters()` | `payments` joined to `students`, optional `billing`; supported status/channel/date/processor/category/search filters. | Requires matching schema columns and filtered browser UAT. |
| Allocation breakdown | `getAllocationsByPaymentIds()` and page renderer | `payment_allocations` joined to `billing_items`; allocation display is gated by the same official-payment predicate. | Verify official, pending and inconsistent synthetic fixtures. |
| Current ledger snapshot | `getLedgerSummariesByBillingIds()` | `billing.total_amount`, `discount_amount`, `remaining_balance`; official allocation sum from `payment_allocations` + `payments` + `billing_items`. | This is a current billing snapshot, not a historical balance-at-payment-time. |
| View Ledger drawer | `payment-history-ledger-system.php` page payload and `payment-history-ledger.js` | Selected payment fields from the paginated service result plus allocation/ledger summaries. | No separate financial source should be introduced in the drawer; test rapid selection changes in UAT. |
| Export | `api/export-history.php`, `getExportPayments()`, `SimpleXlsxWriter` | Permission-checked, same filter scope; hard cap 10,000 rows and marks incomplete output. | Cap is disclosed. Count/export snapshot consistency remains a known risk. |
| Cashier scope | Shared page/service with cashier identity | Walk-in transaction restriction by `verified_by` and `transaction_type`. | Verify scope isolation with Cashier fixtures and permission checks. |

No new financial tables or client-side authoritative calculations are proposed. Official-payment eligibility, allocation posting rules and billing math remain unchanged.

## Source references

Line numbers refer to the current checkout at this report's preparation:

- Core DB environment/defaults and PDO: `config/database.php:11-45`.
- Missing schema requirement, fixed installer port and lock: `database/install.php:21-64`; installer role/permission and settings seeds: `database/install.php:76-197`.
- Current authentication table use and throttle behavior: `includes/authentication.php:232-355`, `:873-1048`, `:1173-1225`, `:1530-1580`, `:1680-1735`.
- Runtime OTP, reset-request and login-throttle DDL: `includes/security-workflow.php:15-94`.
- TOTP DDL: `includes/totp.php:11-35`.
- Passkey DDL: `includes/passkey.php:14-35`.
- Structured audit write/read/validation contract: `includes/StructuredActivityAuditWriter.php:10-106`.
- Standard activity log insert and settings access: `includes/audit.php:14-56`; `includes/security.php:130-199`.
- Account creation and role allowlist: `modules/user-management/includes/save-user.php:26-31`, `:268-323`.
- Payment DB env vars: `modules/payment/database/db_connect.php:1-24`.
- Payment summary, filters, history, allocations and billing snapshot: `modules/payment/includes/PaymentHistoryService.php:31-220`.
- Official payment predicate: `modules/payment/includes/PaymentReportingScope.php:1-29`.
- Page result/detail assembly and drawer payload: `modules/payment/pages/accounting/payment-history-ledger-system.php:92-153`, `:380-435`.
- Export limit and incomplete metadata: `modules/payment/api/export-history.php:12-49`; page disclosure `modules/payment/pages/accounting/payment-history-ledger-system.php:300-306`.
- Historical unprefixed DDL commits inspected: `7595889`, `b020f4e`; later prefixed dump: `ebdb8d0`. Historical dump records were not restored or printed.

## Non-destructive validation evidence

| Check | Result | Evidence / limit |
|---|---|---|
| Local MariaDB connection | PASS | Read-only metadata connection to `127.0.0.1:3307` reported MariaDB `10.4.32`. No credential values were printed. |
| Existing schema inventory | PASS | `information_schema` only: `sms2_db` has 13 base tables and `payment_db` has 19. The Core tables are `sms2_*` prefixed; payment tables remain separate. No user, payment, or audit rows were queried. |
| Proposed test DB names | PASS | `sms2_core_test` and `payment_history_test` were absent from `information_schema.SCHEMATA` at inspection time. |
| Proposed SQL structure | PASS (static check) | Eleven CREATE TABLE blocks include structured audit; FK parent tables are defined before dependents. Role seed targets only `sms2_core_test` and contains no users. |
| SQL grammar validation | PASS | Core DDL applied to `sms2_core_test`; Payment fixture DDL applied to `payment_history_test`; both use the verified local MariaDB 10.4.32 server. Core schema has 11 tables and 9 foreign keys. |
| `git diff --check` | PASS | No whitespace errors; Git only reported existing LF/CRLF conversion warnings on the eight modified application files. Added QA docs also passed a separate trailing-whitespace scan. |
| PHP / JavaScript / regression suites | PASS (selected suites) | Fresh run: reporting 144, role matrix 231, RBAC 24, bootstrap 29, personnel 78, MIS security 77, XLSX failure/cleanup, and export boundary 7 checks. Changed PHP files passed `php -l`; Payment History JS passed `node --check`; `git diff --check` passed. |
| Backend fixture integration | PASS | `PaymentHistoryService` returned ₱1,500 official allocations from 5 synthetic payments; pending and test-environment online allocations were excluded; QRPh processing fee and checkout total remained ₱50 / ₱750. 9 direct service assertions passed. |
| Authenticated browser UAT | PARTIAL | Accounting Admin login and first-login password change succeeded in the local browser. Drawer selection/details, filters, pagination, filtered XLSX download, dark/light theme, Escape close and focus restoration were checked at 1280px. Cashier password change/role scope and Student denial are incomplete; widths below 1200px and reduced motion remain unverified. HostForge remains out of scope. |

## Current authorization boundary

The latest user request authorizes only brand-new local `sms2_core_test` and `payment_history_test`, test-only DDL, synthetic identities/fixtures, a separate local UAT runtime, and non-destructive validation. It does not authorize modifying `sms2_db`, `payment_db`, HostForge production, committing, pushing, merging, or deploying.

## Foreign-key and dependency review

Current runtime DDL proves these dependencies:

1. `roles` and `users` must be created before dependent tables.
2. `security_otps.user_id` references `users.id` with `ON DELETE CASCADE`.
3. `password_reset_requests.user_id` references `users.id` with cascade; optional `admin_id` references `users.id` with `ON DELETE SET NULL`.
4. `user_authenticators.user_id` references `users.id` with cascade.
5. `user_passkeys.user_id` references `users.id` with cascade.

Historical unprefixed DDL and current assignment paths support `users.role_key -> roles.role_key`, `role_permissions.role_key -> roles.role_key`, `password_resets.user_id -> users.id`, and `activity_logs.user_id -> users.id ON DELETE SET NULL`. The test role seed covers current canonical and accepted stored role keys. All FK participants use InnoDB, compatible integer widths, and matching role-key charset/collation.

## Connection/configuration boundary

- Core connection: [config/database.php](../../config/database.php) uses `SMS2_DB_HOST`, `SMS2_DB_PORT`, `SMS2_DB_DATABASE`, `SMS2_DB_USER`, `SMS2_DB_PASS`, and `SMS2_DB_CHARSET`; default port is 3307 and database is `sms2_db`.
- Payment connection: [modules/payment/database/db_connect.php](../../modules/payment/database/db_connect.php) uses `PAYMENT_DB_HOST`, `PAYMENT_DB_PORT`, `PAYMENT_DB_DATABASE`, `PAYMENT_DB_USER`, `PAYMENT_DB_PASS`, and `PAYMENT_DB_CHARSET`; default database is `payment_db` and port is 3307.
- The updated Payment History page checks Core authentication/RBAC and reads financial entities from the separate Payment PDO connection. No database merge is proposed.

## Working-tree evidence

- Branch: `codex/hostforge-image-optimization`.
- `HEAD` and `origin/main`: `a5f581bdd79cae0ab65e34c67cc077db1890e822`.
- Eight existing modified Payment History & Ledger files were preserved. No commit, reset, branch checkout, push, merge, or deployment was performed.
- `git diff --check` completed with no whitespace errors (Git emitted only the known LF/CRLF conversion warnings for modified files).
