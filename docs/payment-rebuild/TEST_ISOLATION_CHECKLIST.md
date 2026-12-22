# Test Isolation Checklist — VM-first fail-fast gate

**Any unchecked or unknown control means FAIL. Do not start Apache routes, app services, or write-workflow tests unless all pre-test controls pass with evidence.** Sandbox approval is limited to the isolated VM and is not G0/Phase 1 approval.

## Payment-team ownership and sandbox authorization
- [ ] Payment Technical Owner names VM, source snapshot, test scope, duration and teardown owner.
- [ ] Payment QA approves test list/fixture safety; internal Security reviewer approves network and secret controls.
- [ ] Accounting approves synthetic financial expectations only for write-workflow tests; external policy sign-off is still required where business rules are disputed.
- [ ] VM is fresh/disposable; clean snapshot and recovery procedure recorded.

## VM/network isolation
- [ ] Dedicated VM managed by approved Hyper-V/VirtualBox/equivalent; no shared host DB or production application runtime.
- [ ] Private host-only/internal adapter; no NAT, default gateway, host-network mode or production route.
- [ ] Guest firewall default-deny egress, with only explicitly documented local mock/host-only paths allowed.
- [ ] DNS and connection attempts to production/shared DBs, SMS2/Core, Registrar, PayMongo, Google, SMTP, production webhooks and public internet are blocked and evidenced.
- [ ] No shared folder, clipboard, drive mount, host Docker socket, DB volume, credential helper, or production secret mount.
- [ ] Apache bound to loopback/private test interface only; no public tunnel/reverse proxy.

## Source/configuration/secrets
- [ ] Test source snapshot is separate from the working checkout.
- [ ] `modules/payment/.env`, root `.env`, `config/local.php`, credentials, private uploads, storage, logs, dumps/backups and user data are absent.
- [ ] Automated/manual secret scan reports only PASS/FAIL; no secret values or paths are copied into reports.
- [ ] No live PayMongo/Google/Core/Registrar/SMTP/webhook credentials loaded; dummy credentials only if a fake requires a value.
- [ ] App uses test-only environment config outside document root; explicit mock endpoints and explicit `_test` DB are mandatory; generic fallback cannot reach external DB.
- [ ] Missing mock/test configuration causes startup/test guard failure.

## Database/data/storage/session
- [ ] Fresh disposable MariaDB instance and empty test-only volume; approved version/settings from BR-03.
- [ ] Database name explicitly ends `_test`; separate least-privilege test user; startup guard reports selected DB identity and refuses anything else.
- [ ] Schema-only DDL is DBA-approved; no full dump or data inserts from existing database.
- [ ] Only synthetic staff/student/payment/billing records are loaded; no production IDs or personal/financial data.
- [ ] Student `student_id`, external `user_id`, and staff identity namespaces remain distinct in fixtures.
- [ ] Storage/uploads/receipts/logs/cache/backups and PHP session path are new ephemeral VM-only directories.

## Runtime/schema and test controls
- [ ] PHP 8.4 Apache target (or explicitly approved test parity version), extensions, Apache SAPI, rewrite/header modules and vhost recorded.
- [ ] MariaDB target version, SQL mode, collation, schema, constraints and four triggers compared per BR-03.
- [ ] Core/Registrar/PayMongo/Vision/notification/audit services resolve only to local fakes; mock logs are synthetic.
- [ ] HTTP route smoke allowlist reviewed; internal includes and retired routes are not directly probed.
- [ ] Each write test has a specific synthetic fixture, expected balance/control totals and rollback path.
- [ ] Snapshot/restore and teardown rehearsal available before financial write tests.

## Evidence and approval
- [ ] Record owner, approvals, date, VM/hypervisor version, source hash, PHP/Apache/MariaDB versions, network/firewall result, test DB identity, secret-scan result, synthetic-fixture version and snapshot ID.
- [ ] QA dry-run verifies DB target, egress denial and absence of production credential material.
- [ ] Payment Technical Owner + QA + internal Security approve sandbox gate; Accounting approves financial assertions if applicable.

Current workspace gate: **FAIL/BLOCKED** — no VM manager tooling detected; no sandbox provisioned; live config remains in current checkout; the current local DB is not proven disposable. No application requests or financial tests were run.
