# SMS 2 Isolated Payment History UAT

**Scope:** current local checkout on `codex/hostforge-image-optimization`. The user authorized only new local `sms2_core_test` and `payment_history_test` databases, synthetic UAT identities/data, and local tests. `sms2_db`, `payment_db`, HostForge, and Git history are out of bounds. No commit, push, merge, or deploy.

## Verified environment

| Check | Evidence |
|---|---|
| Host / server | Local MariaDB on `127.0.0.1:3307`, hostname `DESKTOP-UG7P7SR`, MariaDB 10.4.32. |
| Active Core config | Local checkout resolves its normal Core database to `sms2_db`; app UAT will override all Core DB variables. |
| Payment config | Module has independent `PAYMENT_DB_*` settings; UAT will override all of them. |
| Existing schemas | `sms2_core_test` and `payment_history_test` were absent at read-only metadata inspection. Existing `sms2_db` and `payment_db` are not selected or modified. |
| Database credential | Scoped UAT `GRANT` creation failed because MariaDB reported corruption in its existing `mysql.db` index. No system-table repair was attempted. The isolated local UAT launcher therefore supplies local root credentials to the app process while explicitly pinning Core and Payment connections to `sms2_core_test` and `payment_history_test`, local `127.0.0.1:3307`, and a separate `127.0.0.1:8097` web server. This is a local test-only limitation; do not reuse the launcher for any non-UAT environment. |
| App isolation | `start-local-uat.ps1` requires exact local host/port/database values, uses a separate localhost port 8097, and places sessions/logs in the ignored `.local-uat` directory. |
| External side effects | UAT process clears PayMongo test/live keys and Google Vision credentials; new Core settings contain no SMTP or Turnstile configuration. Fixtures use inert synthetic `test` gateway evidence and do not call payment APIs. |

The launcher reads the local Core configuration only to retrieve its root password in-process. It does not persist the password to a config file or print it. Synthetic account credentials are held in the ignored, current-user/SYSTEM ACL-restricted local file. That file is local plaintext because DPAPI export could not run in the unloaded profile; keep it private and delete it only after account-based UAT is no longer needed.

## Schema and role artifacts

- [Core test schema proposal](sms2_core_test_schema.proposed.sql) creates the current authentication/RBAC/security tables plus the fully traced structured `activity_logs` table. It contains no data and no `CREATE DATABASE`, `DROP`, or production names.
- [Role seed](sms2_core_uat_roles_seed.proposed.sql) has the role definitions and only the Payment capability assignments supported by current source. It contains no users or secrets and fails unless the selected schema is exactly `sms2_core_test`.
- Payment schema uses the existing test-only [Accounting reporting fixture schema](../../tests/fixtures/accounting-reporting-test-schema.sql); its embedded guard requires an `_test` database and rejects `payment_db`. Synthetic rows are inserted separately and will be marked `TEST`.
- [UAT launcher](start-local-uat.ps1) enforces both database names and local endpoints before starting the web server. `.local-uat` is Git-ignored.

## Activity log contract

`activity_logs` includes actor fields, action/module, nullable entity fields, detail, nullable JSON state text, UUID correlation, IP/user-agent, and created timestamp. Evidence: historical unprefixed Core DDL; read-only Phase 4B baseline preflight; `phase4b-core-audit-extension.sql` for `entity_type VARCHAR(60)`, `entity_id BIGINT UNSIGNED`, `before_state`/`after_state LONGTEXT`, `correlation_id CHAR(36)`, entity/module query indexes; `phase5b-core-audit-idempotency-extension.sql` for unique nullable correlation IDs; `includes/StructuredActivityAuditWriter.php` for write/validation behavior; `includes/audit.php` for compatible legacy writes; `modules/user-management/pages/activity-logs.php`, `includes/security-workflow.php`, and `PaymentSecurityMonitoringService.php` for readers. There is no separate outcome/status column; action values represent events/outcomes. Actor FK is `ON DELETE SET NULL` to retain audit records.

## Role access used for UAT

Canonical stored role keys are read from the current installer, account-role allowlist, module role map, and Payment permission matrix. The seed includes legacy aliases accepted as stored keys where the current code normalizes them. Payment permissions mirror `paymentRolePermissionBundles()`; role ceiling and `paymentCapabilityImplemented()` remain authoritative.

- Accounting Admin: `ledger.view` and explicit `ledger.export`; other capabilities match its existing bundle.
- Accounting Officer: existing `ledger.view`, `ledger.export`, and report permissions.
- Cashier: `payment.walkin_history`; shared page scopes its records to walk-in payments verified by the signed-in cashier. Cashier export uses its own route and scope.
- MIS Admin: security/configuration bundle, no ledger/report access.
- Student: student portal role, no Payment History permission.

## Execution log

- Verified only the local server `DESKTOP-UG7P7SR:3307` (MariaDB 10.4.32); the two test schema names were absent before creation. Existing `sms2_db` and `payment_db` were not used or mutated.
- Created and validated 11 Core tables / 9 FKs and 13 Payment test tables / 9 FKs. Seeded 24 roles, 55 role-permission rows, five synthetic accounts, and five audit events from account provisioning.
- Seeded two unmistakably synthetic students and five payment rows in the Payment test DB: verified walk-in, verified live QRPh with inert `pi_TEST...` evidence, verified bank concern, pending QRPh, and verified test-environment QRPh. The last two have stored allocations for review but are excluded from official totals. No provider call was made. Database was still exactly five payments after rollback-only export boundary testing.
- Direct PaymentHistoryService integration assertions: 9/9 passed. Official applied collection was ₱1,500; transaction count was 5; pending count was 1; non-official rows had no reported applied amount; online fee/checkout values remained ₱50/₱750.
- Fresh regression executions passed: reporting 144, canonical role matrix 231, RBAC enforcement 24, account bootstrap 29, personnel security 78, MIS security 77, XLSX writer cleanup, and export boundary 7. Session tests used a separate ignored UAT session directory to avoid the machine-wide `C:\xampp\tmp` permission issue.
- Changed PHP files passed syntax checks; Payment History JS passed Node syntax check; `git diff --check` passed.
- Local unauthenticated login route responded HTTP 200. Authenticated browser UAT did not proceed: after CAPTCHA confirmation, the computer-use helper reported physical Escape stopped Computer Use. No browser interaction was retried. Responsive, theme, drawer, keyboard, filter, and download behavior remain pending actual browser verification.
- The required scoped local DB account could not be created because MariaDB `GRANT` failed on the existing `mysql.db` index. The local launcher is therefore root-backed but pins both DSNs to the new test DB names and local host/port. Do not use this launcher outside local UAT.

No existing database mutation, production interaction, commit, push, merge, or deployment was performed.

## Rollback

No destructive cleanup is authorized. Preserve the isolated databases and synthetic data after UAT for review; remove them only after a later explicit user request. Stop the local web server after testing, retain sanitized logs/screenshots, and keep the local credential/session directory ignored.
