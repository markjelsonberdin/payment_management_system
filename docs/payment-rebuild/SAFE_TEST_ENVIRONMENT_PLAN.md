# Safe Test Environment Plan — VM-first BR-04 / BR-05

**Current readiness: BLOCKED; no VM was provisioned. G0 remains NO-GO and Phase 1 is NOT AUTHORIZED.** This plan separates a Payment-team sandbox-development gate from the later production-cutover gate. Passing the sandbox gate authorizes only approved tests of the isolated test copy; it does not authorize architecture implementation, migration, HostForge changes, or production access.

## Ownership boundary

The Payment Technical Owner owns the application architecture, clean source snapshot, sandbox build/configuration, Payment schema parity work, Payment-side mock services, deployment/runtime evidence, and release preparation. Payment QA and an internal Security reviewer validate isolation and test safety. Obtain external department decisions only where authority is genuinely external: Core Identity/HR data and identity semantics, Registrar-owned API contracts/data, Accounting-owned financial policy and reconciliation acceptance, or other explicitly external business policy. Do not require a generic external DBA/Release department if the Payment team controls those systems; assign Payment DBA and Payment Release/Deployment owner instead. No owner approval is inferred by this reassignment.

## Recommended sandbox

Use a **dedicated disposable local virtual machine** (Hyper-V if enabled on the owner's workstation; otherwise VirtualBox or an organization-approved equivalent). Do not use the existing XAMPP host runtime. The VM should have a private host-only/internal virtual switch with no default gateway or NAT, outbound firewall deny, no production DNS, and no shared folders/clipboard/host credential mounts. If host browser access is needed, bind a test-only Apache listener to the private VM interface and allow only the owner's workstation; otherwise use loopback entirely inside the VM.

A fresh VM snapshot holds:

- Isolated Apache/PHP runtime. Match Docker source intent PHP 8.4 Apache for deployment parity; record CLI and Apache SAPI separately. Required extensions: `pdo_mysql`, `mbstring`, `json`, `openssl`, `fileinfo`, `curl`, `zip`; use `pdo_sqlite` only for tests designed for SQLite.
- A fresh MariaDB instance/volume with version/settings chosen after Payment DBA confirms target compatibility from BR-03. Create only a disposable `payment_rebuild_test` database and separate least-privilege credentials. Do not copy production/local XAMPP DB files or import full dumps.
- Synthetic Core/Auth DB/service with synthetic roles/users if route tests require Core session behavior; separate synthetic Payment students and staff. Do not import real identities. Keep Payment `student_id`, external `user_id`, and staff IDs distinct.
- Dedicated ephemeral session, receipt/storage, cache, logs, and backup directories; clear or destroy them at teardown.
- Local fake Core/Registrar, PayMongo, Vision, notification and audit/outbox endpoints bound inside the VM. No real provider credentials and no egress.

## Clean source and configuration

Create a test source snapshot in a separate VM directory from a reviewed allowlist/copy. Exclude `.git`, every `.env` including `modules/payment/.env`, `config/local.php`, credentials, private uploads, storage data, dumps, backups and unrelated host config. Do not edit the working application. Verify the copied tree has none of these files before launch.

The Payment connector loads `modules/payment/.env`; that file must be absent in the VM. Supply environment values from a VM-local test-only configuration outside the document root, with explicit `APP_ENV=test`, Core and Payment DB hosts bound to the VM, Payment database name ending `_test`, separate test credentials, mock endpoint bases, and a dedicated session/private-storage path. Remove generic DB fallback variables unless intentionally set to the test DB. Add dummy syntactic credentials only where a test harness requires them; never copy the current live/test PayMongo keys or Google credential path. The app must not start if required mock endpoints or `_test` DB identity are missing.

## Network and external-service controls

Use a private/internal virtual switch with no NAT/default route; configure the guest firewall to deny outbound traffic by default. Permit only loopback and the host-only interface as required. Verify blocked DNS/connection attempts to production DB, SMS2, Registrar, PayMongo, Google APIs, SMTP, webhook destinations and public internet using firewall counters/logs. Mocks listen on loopback only. Never rely on dummy credentials alone as the safety control.

## Concrete first provisioning steps

1. Payment Technical Owner checks whether Hyper-V is enabled; if unavailable, request/enable the organization-approved VM manager (VirtualBox/Hyper-V). Current workspace inspection found no `docker`, `podman`, `nerdctl`, `VBoxManage`, or Hyper-V PowerShell cmdlet, so provisioning is presently unavailable here.
2. Payment Technical Owner + internal Security approve VM owner, test purpose, network policy, host-only access, secret-free source handling, test duration, snapshot and teardown.
3. Create a fresh OS VM and private-only virtual switch; record OS/version, hypervisor version, network adapter mode, firewall policy and proof no default route/NAT exists. Do not attach shared folders, clipboard, existing DB volumes or host credential stores.
4. Install Apache/PHP and MariaDB in guest, matching target versions after BR-03 evidence; snapshot the clean VM.
5. Payment DBA creates the new disposable DB and test-only user; restore only approved schema-only DDL after parity review. Load synthetic fixtures, never user/payment records.
6. Create the clean source snapshot with all live env/credential/private files excluded. Add isolated test config outside document root and mock services. Verify config/source scans show no live secrets or production endpoint values (report only pass/fail, not values).
7. Run every fail-fast check in `TEST_ISOLATION_CHECKLIST.md`. If any check is unknown or fails, do not launch Apache/application requests or DB-writing tests.
8. Only after the sandbox gate passes, run test-order documented in `STAGING_TEST_EXECUTION_PLAN.md`, first read-only route smoke tests, then approved synthetic workflows. Capture commands, time, versions, redacted logs, database identity, blocked-egress evidence and before/after synthetic totals.
9. Destroy test credentials and ephemeral volumes at completion; retain only sanitized evidence and approvals.

## Separate gates

### Sandbox development gate (internal, limited)
Payment Technical Owner, Payment QA and internal Security confirm a fresh isolated VM, no live credentials, isolated `_test` DB, egress deny, synthetic-only fixtures, approved test list, snapshot/rollback and teardown. This gate authorizes only read-only smoke tests and separately approved synthetic tests in that VM. It does not change G0 or authorize Phase 1.

### Production cutover gate (separate G0 decision)
Requires all BR-01 through BR-04 evidence and external policy/data-owner decisions, full regression, rollback rehearsal, deployment plan and explicit Payment Technical Owner G0 GO. The sandbox gate never auto-approves production cutover.

Current result: **not provisioned**. Hypervisor manager tooling was unavailable in this workspace; owner authorization and approved test environment manifest are also not recorded.
