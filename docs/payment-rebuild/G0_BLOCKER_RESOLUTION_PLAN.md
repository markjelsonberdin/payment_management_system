# G0 Blocker Resolution Plan — Payment-Team Ownership and Separate Gates

**Decision state: NO-GO. Phase 1 is not authorized.** This plan reallocates technical ownership; it does not close blockers or create owner approvals.

## Ownership rule

Payment owns its application architecture, source, Payment schema and trigger verification, sandbox, mocks, Payment-side provider integrations, HostForge deployment, test execution, and release preparation. Use a Payment Technical Owner, Payment DBA/Data Owner, Payment Development, Payment QA, Payment Security reviewer, and Payment Release/Deployment owner (roles may be held by the same people if accountable). Involve an external owner only for authority they actually hold: Core identity/grants/source data, Registrar or Student Portal contracts/data, and Accounting-owned financial policy or acceptance. A generic external DBA or Release sign-off is not required when Payment controls that environment. The detailed per-blocker split is in `G0_BLOCKER_REGISTER.csv`; approval boundaries are in `G0_APPROVAL_MATRIX.csv`.

## Ordered resolution sequence

| Order | Blockers | Primary owner(s) | External input only where needed | Safe evidence and completion condition |
|---|---|---|---|---|
| 1 | G0-01..04: RBAC, superadmin, scopes, maker-checker | Payment Technical Owner/Development + Payment Security reviewer | Accounting approves financial duties and business scopes; Core Identity supplies deployed Core grant/session facts only | Signed decision rows, sanitized effective grant evidence where relevant, then synthetic allow/deny and object/shift tests in isolated sandbox |
| 2 | G0-05..07: identity mapping and Core DDL | Payment Development/QA owns resolver design and offline analysis | Core Identity/HR authorizes sanitized identity extract; Core DBA supplies authoritative DDL; Security/Privacy reviews handling | Source-qualified pseudonymized evidence, repeatable collision/orphan/lifecycle results, approved exceptions; no historical row rewrite |
| 3 | G0-08..09: Payment deployed schema and triggers | Payment Technical Owner + Payment DBA + Development | Accounting validates financial semantics | Authorized schema-only Payment metadata; compare all 49 source-derived tables and four triggers; synthetic MariaDB tests and rollback evidence |
| 4 | G0-10: isolated sandbox restore | Payment Technical Owner + Payment DBA + QA + internal Security reviewer | Organization IT only if its VM policy/control is required | Fresh VM, fresh disposable MariaDB, synthetic records, no live secrets/endpoints, default-deny egress, schema restore and teardown evidence |
| 5 | G0-11..14: runtime, integrations, webhooks, scheduler | Payment Development + Payment Release/Deployment + QA | Core/Registrar owners approve only their API contract/access; Payment owns PayMongo/OCR mocks and deployment evidence | Safe local/sandbox route/API/mock/fixture evidence; production/HostForge probes separately authorized |
| 6 | G0-15: security/financial regression | Payment QA + Development | Accounting accepts financial control totals; Security reviewer accepts security tests | Existing 53-test inventory, selected synthetic tests, evidence logs, no unexplained mutations/deltas |
| 7 | G0-16: rollback | Payment DBA + Payment Technical Owner/Release | Accounting reviews financial reconciliation outcome | Rehearsal restore/cutback in disposable environment, recorded timestamps and reconciled controls |
| 8 | G0-17: final G0 decision | Payment Technical Owner prepares recommendation; designated decision authority records decision | Only still-open external policy/data/API owners sign within their scoped authority | Complete evidence register, no mandatory blocker open, explicit dated GO/NO-GO. No automatic GO. |

## Gate A — Sandbox-development readiness (not Phase 1)

This is a limited internal authorization to run only the approved read-only route checks and explicitly approved synthetic tests inside the isolated VM. It requires Payment Technical Owner, Payment QA, and Payment Security reviewer sign-off; Payment DBA confirms disposable database identity/schema; Accounting approves expected outcomes only for financial write-workflow tests. Every fail-fast control in `TEST_ISOLATION_CHECKLIST.md` must pass with evidence. Passing Gate A does not close unrelated G0 blockers, authorize architecture implementation, authorize HostForge changes, or permit production access/cutover.

## Gate B — Production cutover / G0

A separate decision after BR-01 through BR-05 evidence is complete. Requires source/deployed schema and trigger parity, approved identity/RBAC decisions, external API approvals only for external systems used, isolated full regression and rollback rehearsal, deployment/monitoring plan, and explicit dated G0 GO from the authorized decision authority. Any missing mandatory evidence means NO-GO. A sandbox pass never implies Gate B.

## Current status and next practical action

No sandbox is provisioned and no application or database test has started. Local inspection found no Docker/Podman/nerdctl, VirtualBox `VBoxManage`, or Hyper-V `Get-VM` command in the workspace. The practical route is a dedicated disposable local VM (Hyper-V if enabled; otherwise VirtualBox or an organization-approved equivalent), with no NAT/default route and default-deny egress. First, the Payment Technical Owner checks/obtains an approved VM manager and names the VM, scope, owner, and teardown date; then Payment Security and QA approve the isolation plan. Only after a VM is available should Payment DBA create a new test-only MariaDB instance and the team run the fail-fast checklist. Until then, status remains BLOCKED and no HTTP request or test is allowed.

## Evidence handling

Reuse the existing 83-route inventory, 55-permission matrix, 49-table schema baseline, four-trigger audit, and 53-test coverage matrix. Do not recreate these inventories. Store sanitized reports and synthetic test outputs only; keep mapping keys, secrets, personal data, production endpoints, and production records outside the repository.
