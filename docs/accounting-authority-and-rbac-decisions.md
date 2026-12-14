# SMS2 Accounting Authority and RBAC Decision Record

**Decision date:** 2026-12-13  
**Repository update:** 2026-12-14  
**Status:** Owner-approved authority decisions; implementation impact register  
**Scope:** SMS2 Payment Management System — Accounting, Cashier, and MIS responsibilities

## 1. Purpose

This record consolidates the approved Accounting role boundaries and the resulting documentation, permission, application, and test changes. It is an authority reference for subsequent implementation work.

These decisions do not authorize a production database migration, automatic role reassignment, or a change to live financial records.

## 2. Approved owner decisions

| Decision | Approved rule |
|---|---|
| OR-01 — Separate Accounting Manager | Create a distinct `accounting_manager` role. Accounting Manager is separate from Accounting Admin and Accounting Officer. |
| OR-02 — Fee Version activation | Accounting Admin is authorized to activate Fee Versions. |
| OR-03 — Limited corrections | Accounting Officer may execute only explicitly permitted, limited corrections. Each correction must be authorized by a dedicated permission and recorded in the audit trail. The exact correction catalogue must be defined before implementation. |
| OR-04 — Cashier item voids | Accounting Manager approves cashier item-void requests. Cashier must not independently approve its own request. |
| OR-05 — Bulk Billing approval | **Accounting Manager is the approval authority for Bulk Billing.** Accounting Officer prepares and processes the bulk run; approval is a separate managerial action. |

OR-05 is the controlling decision for Bulk Billing approval. It supersedes the earlier role assumption that placed bulk approval under Accounting Admin.

## 3. Reconciled role authority matrix

| Role | Primary responsibility | May do | Must not do |
|---|---|---|---|
| `mis_admin` | Technical administration of the Payment system | Manage technical configuration, integrations, access controls, and technical operations within MIS authority | Approve or perform financial transactions, fee decisions, payment verification, cashier voids, or Bulk Billing approval |
| `accounting_manager` | Accounting supervision and approval authority | Approve Bulk Billing runs; approve Cashier item-void requests; supervise controlled accounting operations | Replace the maker's preparation/execution activity or bypass the approval/audit workflow |
| `accounting_admin` | Fee policy and fee configuration ownership | Manage the fee catalogue and Fee Versions; activate Fee Versions; perform explicitly assigned configuration and oversight tasks | Approve Bulk Billing under OR-05; execute the Officer's bulk-processing work |
| `accounting_officer` | Accounting operations and maker activity | Prepare and process managed billing/bulk runs; verify payments within assigned authority; execute only the limited corrections explicitly granted and audited | Approve Bulk Billing; approve own work; perform unrestricted financial corrections |
| `cashier` | Front-counter collection and receipt operations | Accept and record authorized collections; issue receipts; submit item-void requests; execute an item void only after the required Accounting Manager approval and system authorization | Approve own void request; approve Bulk Billing; change fee policy or Fee Versions |
| `student` | Student self-service | Access only the student's own permitted payment, balance, receipt, and concern functions | Access staff accounting controls or another student's financial records |

**Authority principle:** permissions are the enforcement source of truth. A role label, hidden menu item, or frontend-only check is not sufficient authorization. Enforce every financial action at the server/API/service boundary and preserve an attributable audit record.

## 4. Permission consequences

**Implementation update (2026-12-14):** OR-05 is now represented in the application RBAC ceiling and the manager-only Managed Billing approval workflow on branch `features/accounting-manager-bulk-approval-2026-12-14`. The implementation includes a dedicated approval action, maker/checker enforcement, and a Draft-to-Approved gate before processing. The additive Core database migration is `modules/payment/database/migrations/payment_accounting_manager_bulk_approval.sql`; it is prepared for review and has not been applied to production.


### 4.1 Bulk Billing

- Introduce or restore the dedicated permission key `billing.bulk.approve`.
- Grant `billing.bulk.approve` to `accounting_manager` only.
- Do not grant `billing.bulk.approve` to `accounting_admin`, `accounting_officer`, `cashier`, `mis_admin`, or `student`.
- Keep bulk-run preparation and processing separate from approval. The Accounting Officer remains the maker; Accounting Manager is the approver.
- Require server-side approval checks on every approval endpoint and state transition. A UI-only restriction is not acceptable.
- Preserve the actor, role, timestamp, run identifier, decision, and relevant before/after state in the audit trail.

### 4.2 Fee Version activation

- Keep Fee Version activation under Accounting Admin authority, as approved by OR-02.
- Do not transfer Fee Version activation to Accounting Manager merely because the Manager approves Bulk Billing.
- Activation must remain distinct from student assessment or billing execution.

### 4.3 Limited corrections and Cashier item voids

- Accounting Officer correction access must be allowlisted by correction type; do not interpret OR-03 as unrestricted edit access.
- Each correction type needs a server-side permission, validation rules, reason capture, audit event, and regression coverage.
- Cashier item-void requests and Accounting Manager approval must be separate actions and permissions.
- The Cashier execution endpoint must verify the approved request and its current state; it must reject self-approval and replay.

### 4.4 Permission naming

Only `billing.bulk.approve` is recorded here as the exact approved Bulk Billing permission key. For other actions, reconcile against the repository's existing permission catalogue before introducing identifiers. Do not create duplicate or near-duplicate permission keys.

## 5. Affected documentation and implementation inventory

The following artefacts must be reconciled to this decision record. This is an impact register, not a claim that every item has already been changed.

| Area | Affected artefacts | Required reconciliation |
|---|---|---|
| Requirements and role definitions | `SPEC-02` and related role/responsibility requirements | Add the distinct Accounting Manager and align each role's maker/checker boundary |
| Permission catalogue | `PERMISSION_CATALOG.md` | Define `billing.bulk.approve` as Accounting Manager-only; align other action permissions with existing naming |
| RBAC matrix | `RBAC_MATRIX_DRAFT.md`, `RBAC-EV_REPORT.md`, verified permission matrices | Replace the old Bulk Billing approver; record positive and negative grants |
| Fee configuration | Fee Setup / Fee Version specifications and School Sales configuration requirements | Preserve Accounting Admin activation authority; do not conflate activation with bulk approval |
| Billing and assessment | `SPEC-20`, managed billing requirements, bulk-run workflows | Separate Officer preparation/processing from Manager approval; define the approved state transition |
| Payment history and ledger | `SPEC-30` and related correction/void rules | Define immutable audit evidence for approved corrections and item voids; do not rewrite posted history |
| Database and migrations | Role seed/migration scripts, permission seed scripts, migration preflight/validation/rollback artefacts | Add the role and permission grants idempotently; verify existing role/permission references before migration; preserve financial data and audit history |
| Authentication and personnel administration | Role normalization, authorization helpers, personnel/user-management screens | Recognize `accounting_manager`; restrict role assignment to the authorized administration workflow; enforce server-side RBAC |
| Managed Billing backend | Managed Billing API, service, run state machine, and approval handlers | Require Manager approval before the controlled bulk-run transition; keep maker and approver actors distinct |
| Cashier backend | Item-void request and execution APIs/services | Require Manager approval before execution; prevent self-approval and duplicate execution |
| User interface | Accounting Manager dashboard, Accounting Admin pages, Accounting Officer bulk workflow, Cashier void workflow | Show actions only to authorized roles, but rely on backend enforcement; expose pending approvals to the Manager |
| Tests | RBAC, Managed Billing, approval-state, Cashier void, audit, and negative-authorization regression suites | Test allowed and denied roles, maker/checker separation, replay protection, and audit evidence |
| Process models | BPA/BPMN, workflow diagrams, user stories, acceptance criteria | Show Officer as maker and Manager as approver for Bulk Billing; show Cashier request and Manager approval for item voids |
| Reporting and dashboards | Accounting Admin/Officer/Manager dashboard specifications | Separate operational work queues from managerial approval queues |

## 6. Required acceptance tests

1. `accounting_manager` can approve a valid pending Bulk Billing run.
2. `accounting_admin` cannot approve a Bulk Billing run, even when calling the API directly.
3. `accounting_officer` can prepare/process a run within the permitted workflow but cannot approve it.
4. The Officer who prepared a run cannot satisfy the Manager approval requirement.
5. A run cannot advance to the approved/executable state without a valid Manager approval.
6. Duplicate approval requests are idempotent or safely rejected; they must not duplicate billing effects.
7. Cashier can submit an item-void request but cannot approve it.
8. Accounting Manager can approve or reject a valid Cashier item-void request.
9. A Cashier cannot approve their own request, and an unapproved/rejected/already-executed request cannot be executed.
10. Accounting Admin can activate a valid Fee Version; Accounting Officer and Accounting Manager cannot gain activation authority solely through their other responsibilities.
11. Accounting Officer correction attempts outside the explicit allowlist are denied and audited.
12. MIS Admin cannot perform financial approval, fee activation, payment verification, or cashier item-void decisions solely by virtue of technical administration.
13. Every denied action is enforced server-side and does not mutate financial records.
14. Audit records identify the acting user, effective role, action, target, timestamp, decision, and correlation/reference identifier.

## 7. Items that remain separately defined

The following must not be inferred from OR-01 through OR-05:

- The exact list and limits of Accounting Officer correction types.
- Refund and reversal approval authority and lifecycle.
- Any monetary thresholds, escalation rules, or delegation/substitution policy.
- Whether Accounting Manager may perform operational maker actions in exceptional circumstances.
- The exact approval/rejection state names and retention requirements, beyond the required separation of maker and approver.

Resolve these as explicit owner decisions before implementing their permissions or workflows.

## 8. Implementation guardrails

- Treat this document as the authority decision record; update dependent specifications and permission artefacts rather than maintaining conflicting copies.
- Do not grant broad permissions to make the UI appear functional.
- Do not rely on route visibility or client-side role checks for financial authorization.
- Do not modify production data, execute migrations, or change live payment behaviour as part of a documentation-only reconciliation.
- Preserve existing financial records, posted ledger entries, and historical audit evidence.
- Keep changes on a review branch and require owner review before merging or deployment.
