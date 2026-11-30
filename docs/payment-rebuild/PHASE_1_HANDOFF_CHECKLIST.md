# Phase 1 Handoff Checklist — Not Yet Authorized

**Current state: DO NOT START PHASE 1. G0 is NO-GO / NOT APPROVED.** This checklist becomes actionable only after a separately recorded G0 GO.

## Required before handoff
- [ ] Current source baseline and deployment target SHA confirmed.
- [ ] Evidence register complete; no mandatory evidence marked Pending/Blocked.
- [ ] MIS/Core Identity, Accounting, Security, DBA, QA, Development, and Release/Deployment approvals signed.
- [ ] RBAC matrix, superadmin restriction, object/shift scopes, maker-checker rules approved and backed by deployed effective grants.
- [ ] Core identity DDL reviewed; sanitized staff mapping/collision/orphan analysis approved; historical actor handling fixed.
- [ ] Payment schema-only export compared; 49 tables/constraints/indexes and all four triggers verified.
- [ ] Isolated synthetic staging restore and rollback rehearsal passed.
- [ ] API contracts and service authentication approved; webhook and scheduler verified safely.
- [ ] Full security/financial regression suite passes; control totals and no-mutation evidence accepted by Accounting/QA.
- [ ] Phase 1 scope, non-goals, data boundaries, migration order, monitoring, recovery, and cutover authority documented.
- [ ] Explicit G0 GO decision recorded by authorized owner; production cutover remains a separate later approval.

## G0 deploy steps (production; only after G0 GO and the owner's explicit approval)

Each step runs on production only under G0 GO, with the owner's approval, after a verified backup. None is authorized now.

- [ ] Core clean-up `payment-retired-permission-grants` — run on production Core only under G0 GO with owner approval, after a backup. (RBAC-EV, RE-2 = C; files `database/migrations/payment-retired-permission-grants-*`; the scripts accept only the local Core names today, so production needs a reviewed copy whose allowed name is the production Core database. First the owner provides the read-only, sanitized export of production Core `role_permissions` for the four roles: G0-01 evidence.)

## Handoff packet after approval

Provide the approved architecture decisions, source/deployment baseline, signed RBAC matrix, approved ID mapping design and restricted evidence reference, schema compatibility report, trigger audit, API contracts, test evidence, rollback runbook, accountable owners, and open non-blocking risks. Do not include secrets, raw identity mappings, student/financial records, or production credentials.

Until all mandatory checkboxes are complete and G0 is formally approved, the Phase 1 handoff is blocked.
