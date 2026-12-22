# RBAC Approval Checklist — P0-C Decision Register

**Status:** Pending MIS and Accounting sign-off. All recommendations below are proposals. G0 remains **NOT APPROVED**.

| ID | Decision for sign-off | Proposed least-privilege position | Owner(s) | Status / evidence needed |
|---|---|---|---|---|
| RBAC-01 | Approve four role ceilings and route/action mapping | Use `VERIFIED_PERMISSION_MATRIX.csv` as source inventory; remove no financial controls until explicit sign-off | MIS + Accounting | Pending; source ceiling verified, live Core grants unknown |
| RBAC-02 | Accounting Admin dashboard access | Require `report.view` only for read-only dashboard; drop `billing.bulk.approve` coupling unless an approval action is identified | Accounting + MIS | Pending; local dashboard source is read/report only |
| RBAC-03 | `billing.bulk.approve` meaning | Define exact approval target, state transition, maker/checker and route; otherwise mark capability unavailable/retired in a separately approved code task | Accounting | Pending; no distinct active approval route located |
| RBAC-04 | Declare capabilities currently unavailable | Decide whether to implement or retire `ar.view`, `ar.manage`, `payment.verify`, `billing.bulk.resume`, `payment.reconciliation.process`, `payment.reconciliation.exception.approve` | MIS + Accounting | Pending; source explicitly fails closed for these |
| RBAC-05 | Accounting Officer operational scope | Confirm individual/bulk billing processing, concern decisions, reconciliation imports, report access, and explicit-grant requirements | Accounting | Pending; source-defined ceiling only |
| RBAC-06 | Accounting Admin finance scope | Confirm fee/policy management, activation, report/ledger export, catalog control, and exclusion from routine posting/collection | Accounting | Pending; live grants and dual-control policy unknown |
| RBAC-07 | Cashier scope | Confirm collection, school sales, history, billing review, own-shift/assigned-cashier limits, export behavior | Accounting + Cashier lead | Pending; row scope not universal from role bundle |
| RBAC-08 | MIS Admin scope | Confirm technical settings, user lifecycle, security monitoring only; no financial posting/approval/export | MIS + Security | Pending; source ceiling supports technical boundary |
| RBAC-09 | Core superadmin / sms_admin | Deny implicit Payment financial access; decide whether redacted read-only health access is needed | MIS + Security | Pending; local role bundle denies Payment permissions |
| RBAC-10 | Separate Payment break-glass role | If needed, define exact capabilities, MFA, ticket, expiry, approver and review; prohibit financial state changes | MIS + Security + Accounting | Pending; draft policy only |
| RBAC-11 | Explicit `role_permissions` rows | Export sanitized role/key/granted rows from approved non-production or controlled environment; identify absent, revoked, duplicate, alias-conflicting entries | MIS + DBA | Pending; no DB queried in this task |
| RBAC-12 | Alias and duplicate handling | Keep canonical permissions; report/resolve duplicate canonical+alias rows; any deny wins pending owner policy | MIS + DBA | Pending; algorithm verified locally, actual rows unknown |
| RBAC-13 | Explicit-grant list | Confirm explicit-positive requirements for reconciliation, concern evidence/decision/verification, `ledger.export`, `fee.activate`, `report.export` | MIS + Accounting | Pending; exact list source-verified |
| RBAC-14 | Object/row scope | Approve student ownership, cashier-shift, report/export, concern and reconciliation scope per route | Accounting + Security | Pending; route runtime tests required |
| RBAC-15 | Method/CSRF/session controls | Confirm POST/CSRF on browser mutations, session lifecycle and webhook signature separation | MIS + Security | Pending; static inventory only |
| RBAC-16 | Test evidence | Require allowed/denied role-route matrix, object-scope, explicit grant/revoke, Core outage fail-closed, CSRF and session expiry tests | QA + Security | Pending; previous baseline is partial only |
| RBAC-17 | Deployment parity | Verify deployed SHA and role-denied cases in controlled session; no live payment action | Release + MIS | Pending; HostForge evidence unavailable |

## Sign-off fields

- MIS approver / title / date: ______________________________
- Accounting approver / title / date: ________________________
- Security reviewer / title / date: __________________________
- QA evidence reference: ____________________________________
- Approved exceptions and expiry: ___________________________

Approval of this checklist does not itself authorize a database migration, production role grant, deployment, or financial behavior change. Those require their own approved gate and change record.
