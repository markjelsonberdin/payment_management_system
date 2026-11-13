# VM progress addendum — 2026-10-28

This addendum records new isolated-VM evidence after the earlier readiness reports. It does not replace the rebuild plan, owner approvals, or G0 decision.

## Verified local sandbox foundation

Evidence is stored outside the application checkout at `D:\Payment-Test-VMs\PAYMENT-TEST-VM\Evidence\`.

- Ubuntu Server 26.04.1 LTS boots from a clean 40 GB VDI. The original VDI is retained and detached.
- VM has 4 GB RAM and 2 CPUs, BIOS boot, and the installer ISO ejected.
- All VM network adapters are disabled. USB, shared folders, clipboard, drag-and-drop, audio, and VRDE are disabled.
- Guest has only loopback, SSH server is not installed, UFW is enabled with inbound deny, AppArmor is enabled, and unattended upgrades are enabled.
- The documented sysctl hardening profile is loaded. The guest password was rotated after being exposed in chat; no credential is recorded here.
- Host VM-folder permissions were restricted and the evidence report records that no Authenticated Users write/modify/full-control permission remains in the VM tree.
- A post-hardening rollback snapshot is recorded in the evidence report.

## Not verified / still blocking application sandbox readiness

- Ubuntu package updates have not been fetched or installed because networking is intentionally disabled. Do not enable networking without a separate explicit decision that preserves isolation.
- No clean, secret-free source snapshot has been made or scanned.
- No disposable `_test` database, approved schema-only restore, synthetic fixtures, local service mocks, or application runtime has been created or started.
- No egress-denial test against named production/provider destinations has been run. NIC-off is strong isolation evidence, but it does not replace the checklist's recorded firewall/DNS/connection-attempt evidence.
- Payment Technical Owner, QA, internal Security, and (for financial write assertions) Accounting sandbox approvals are not recorded in the workspace evidence.
- BR-01 through BR-04 approvals/evidence and the formal G0 GO remain incomplete. Phase 1 and production cutover are not authorized.

## Current decision

**VM foundation: provisioned and hardened. Application sandbox: BLOCKED. G0: NO-GO. Phase 1: NOT AUTHORIZED.**

No application requests, database operations, production changes, or HostForge changes were performed as part of this update. Existing checkout changes were preserved.

## Consolidated items needed to proceed safely

1. Record named Payment Technical Owner, QA, and internal Security approval for this VM, the source snapshot, scope, duration, network policy, snapshot/rollback, and teardown owner. Include Accounting approval if tests assert financial write outcomes.
2. Decide on an approved offline OS update method, or explicitly authorize a narrowly scoped temporary update connection and its isolation controls. The VM is currently disconnected.
3. After those approvals, prepare a separate allowlisted source copy with secret/config/data exclusions, a fresh disposable `_test` database, approved schema-only DDL, synthetic fixtures, and local-only mocks. Keep the existing XAMPP checkout and database out of the test path.
4. Complete the fail-fast evidence in `TEST_ISOLATION_CHECKLIST.md`. Only then may the approved sandbox test scope begin. This sandbox approval does not grant G0 or production authority.
5. Obtain the remaining owner decisions and evidence in `G0_APPROVAL_MATRIX.csv` and the Phase 1 checklist before requesting a formal G0 decision.
