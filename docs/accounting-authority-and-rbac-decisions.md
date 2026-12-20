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
| OR-03 — Split correction authority | Accounting Officer may directly correct allowlisted administrative data and unposted billing records with reason capture and audit logging. Corrections to posted financial records must be submitted as requests and approved by Accounting Manager through maker-checker control. Posted financial records must not be directly overwritten or deleted. |
| OR-04 — Cashier item voids | Accounting Manager approves cashier item-void requests. Cashier must not independently approve its own request. |
| OR-05 — Bulk Billing approval | **Accounting Manager is the approval authority for Bulk Billing.** Accounting Officer prepares and processes the bulk run; approval is a separate managerial action. |

OR-05 is the controlling decision for Bulk Billing approval. It supersedes the earlier role assumption that placed bulk approval under Accounting Admin.

## 3. Reconciled role authority matrix

| Role | Primary responsibility | May do | Must not do |
|---|---|---|---|
| `mis_admin` | Technical administration of the Payment system | Manage technical configuration, integrations, access controls, and technical operations within MIS authority | Approve or perform financial transactions, fee decisions, payment verification, cashier voids, or Bulk Billing approval |
| `accounting_manager` | Highest financial oversight and designated approval authority | Review existing financial reports, receivables, and transaction history; use existing authorized report/ledger exports; approve Bulk Billing runs and Cashier item-void requests; supervise controlled accounting operations | Replace the maker's preparation/execution activity, change fee configuration, bypass approval/audit workflows, or use technical administration |
| `accounting_admin` | Fee policy and fee configuration ownership | Manage the fee catalogue and Fee Versions; activate Fee Versions; perform explicitly assigned configuration and oversight tasks | Approve Bulk Billing under OR-05; execute the Officer's bulk-processing work |
| `accounting_officer` | Accounting operations and maker activity | Prepare and process managed billing/bulk runs; verify payments within assigned authority; directly correct allowlisted administrative data and unposted billing records with a reason and audit trail; submit correction requests for posted financial records | Approve Bulk Billing; approve own correction requests; directly overwrite posted financial records; perform unrestricted financial corrections |
| `cashier` | Front-counter collection and receipt operations | Accept and record authorized collections; issue receipts; submit item-void requests; execute an item void only after the required Accounting Manager approval and system authorization | Approve own void request; approve Bulk Billing; change fee policy or Fee Versions |
| `student` | Student self-service | Access only the student's own permitted payment, balance, receipt, and concern functions | Access staff accounting controls or another student's financial records |

**Authority principle:** permissions are the enforcement source of truth. A role label, hidden menu item, or frontend-only check is not sufficient authorization. Enforce every financial action at the server/API/service boundary and preserve an attributable audit record.

## 4. Permission consequences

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

### 4.3 Manager financial insight and exports

- Accounting Manager receives read-only access to existing financial reports, receivables, and transaction history through `report.view`, `ar.view`, and `ledger.view`.
- Authorized exports use the existing `report.export` and `ledger.export` endpoints and their server-side checks. Manager access uses the same report definitions, filters, date scope, and data limits as the corresponding screen/export contract.
- This access does not grant fee configuration, payment verification, concern approval, reconciliation processing, or unrestricted data administration.
- Export fields, row/date limits, and personal-data exposure still need review against the existing export contract; do not add a broader export endpoint under this role change.

### 4.4 OR-03 correction authority and Cashier item voids

- **Non-financial administrative corrections:** Accounting Officer may directly correct only explicitly allowlisted fields that Payment owns. Registrar-owned identity and enrollment fields are prohibited; correct them at Registrar and revalidate the Payment snapshot. Require field-level validation, reason, server-side authorization, and audit evidence.
- **Managed Billing Draft revisions:** Officer may prepare an eligible revision with a reason and immutable before/after history. Manager approval is required before processing and must bind to the exact revision number and snapshot hash. Any later edit invalidates approval. A legacy Unpaid status is not proof of an unposted draft.
- **Posted financial corrections:** Officer submits a request with an uploaded document, reference number, explanation, target, proposed change, and original-value snapshot. Submission must not mutate the posted record. A different Accounting Manager must approve or reject the exact request version regardless of amount. Approval is a decision, not a posting; only a controlled compensating adjustment may change financial outputs after successful posting. Never rewrite or delete the original record.
- **Student overpayment:** Preserve excess verified payment as a separate student credit. A refund requires its own request and approval/execution workflow. Correction approval does not issue a refund.
- **Maker-checker:** The requesting Officer cannot approve their own request. No Accounting Admin override, approval bypass, or automatic threshold-based approval is authorized. If an authorized Manager is unavailable, the request waits.
- **Audit and replay protection:** Record request and decision actors, exact version, evidence references, timestamp, result, and correlation/idempotency identifiers. Protect decisions and posting against replay and duplicate financial effects.
- **Cashier item voids:** Governed separately by OR-04. The Cashier execution endpoint must verify the approved request and current state; it must reject self-approval and replay.

### 4.5 Permission naming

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
| Payment history and ledger | `SPEC-30`, `docs/accounting-officer-correction-catalogue.md`, and related correction/void rules | Use the OR-03 catalogue as the field-level policy baseline; implement draft revision, posted-financial correction requests, Manager approval, compensating adjustments, and immutable audit evidence without rewriting posted history |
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
11. Accounting Officer can directly correct only allowlisted administrative fields and unposted billing records; each requires a reason and audit evidence.
12. An Accounting Officer can submit a posted-financial correction request, but the request itself cannot mutate the posted record.
13. Only a different authorized Accounting Manager can approve or reject the posted-financial correction request; self-approval, replay, duplicate adjustment, and unauthorized roles are denied.
14. Approval creates a controlled compensating adjustment/reversal record while preserving the original posted record and its audit history.
15. Corrections outside the allowlist, direct posted-record edits, and deletion of posted financial records are denied server-side and audited.
16. MIS Admin cannot perform financial approval, fee activation, payment verification, or cashier item-void decisions solely by virtue of technical administration.
17. Every denied action is enforced server-side and does not mutate financial records.
18. Audit records identify the acting user, effective role, action, target, timestamp, decision, and correlation/reference identifier.
19. Accounting Manager can view existing reports/receivables and export through the permission-guarded report and ledger routes; no broader export route or filter bypass is allowed.

## 7. Items that remain separately defined

The following must not be inferred from OR-01 through OR-05:

- The exact field-level allowlist, validation rules, supporting-evidence requirements, and permission identifiers for administrative and unposted billing corrections.
- The detailed posted-financial correction request/approval lifecycle, adjustment types, and any monetary thresholds or escalation rules.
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


## 9. Implementation progress — feature branch

**Implementation branch:** `feat/accounting-manager-approval-workflows-2026-12-14`  
**Production status:** Not deployed. No database migration has been executed.

### 9.1 Implemented in the review branch

- Added `accounting_manager` to the canonical Payment staff-role allowlist, role permission matrix, MIS personnel provisioning/listing, security monitoring, technical overview, sidebar, role filter, and dashboard routing.
- Added an Accounting Manager approval queue page, including the Cashier void approval/rejection queue when its C4-dependent feature flag is enabled.
- Moved `billing.bulk.approve` from the Accounting Admin role bundle to the Accounting Manager role bundle. The permission requires an explicit Core `role_permissions` grant.
- Granted Accounting Manager read-only `report.view`, `ar.view`, and `ledger.view`, with explicit `report.export` and `ledger.export` grants. The Manager dashboard links to the existing permission-guarded collection-report and transaction-history pages; no duplicate financial calculations or export endpoints were added.
- Kept Accounting Admin Fee Version activation and financial reporting authority unchanged. The Accounting Admin dashboard now requires `report.view`, not Bulk Billing approval.
- Added a server-side Managed Billing approval action. It locks the run, requires a pending `Draft`, rejects maker self-approval, records `approved_by` and `approved_at`, and rejects repeat or invalid approvals.
- Changed Managed Billing processing so `Draft` cannot be processed. Only `Approved` or an already-running run can enter/resume processing.
- Separated the Manager UI approval action from the Officer UI processing action.
- Added an idempotent Core-auth migration at `modules/payment/database/migrations/accounting-manager-bulk-approval.sql`. It grants Manager Bulk Billing/void approval and Cashier void request/execution, with explicit cross-role denials. The base `database/pms_core_schema.sql` seed also includes the Manager role and initial grants.
- Added the OR-04 Cashier School Sale void workflow: Cashier request, Manager approve/reject, and requesting Cashier execution. The service permits only completed `SCHOOL_SALE` transactions, full-line immediate cash refunds, immutable C4 void/reversal records, ownership checks, maker/checker separation, and idempotent execution. Request, decision, and execution mutations insert durable `payment_audit_outbox` events in the same Payment DB transaction, each with its own UUID v4 correlation ID. It does not reverse academic fee payments, mixed transactions, stock, or the original sale records.

### 9.2 Regression coverage added or reconciled

- Added `tests/payment-accounting-manager-approval-regression.php` for role ceilings, maker/checker separation, approval state transitions, duplicate approval rejection, and API/page permission guards.
- Added `tests/payment-cashier-sale-void-approval-regression.php` for Cashier request/Manager decision/Cashier execution, full-line amount snapshots, owner checks, duplicate protection, immutable refund/reversal records, and role boundaries.
- Updated the accounting role matrix, permission-management, personnel security, MIS security-monitoring, and Managed Billing MariaDB regression tests to include the Manager role and approval gate.

The repository connector was used to update source files, but the regression suites have **not yet been executed** in a local or HostForge test environment. A green test result must not be inferred from the source changes alone.

### 9.3 Implemented but deployment-gated — Cashier item-void workflow

The OR-04 request → Manager approve/reject → requesting Cashier execute workflow is implemented in this branch, but is **disabled by default**. It requires `PAYMENT_SCHOOL_SALES_VOID_ENABLED=true` and the separate `modules/payment/database/migrations/cashier-sale-void-approval-migration.sql`.

That migration fails closed unless the C4 Cashier transaction, `cashier_sale_voids`, and `cash_sale_line_reversals` prerequisites exist. The repository's C4 schema-impact record says the connected development database lacks the Accounting Admin catalog foundation and that the C4 preflight must fail closed until that foundation exists. Neither C4 nor the new follow-on migration has been executed by this branch.

The runtime is constrained to completed `SCHOOL_SALE` transactions owned by the requesting Cashier, full-line-only immediate cash refunds, Manager decision before execution, immutable refund/reversal records, and idempotent execution. Mixed transactions, academic fee payments, partial quantities, stock mutations, replacement/netting, and mutation of original sale records are excluded. Do not enable the feature flag until C4 preflight, both migrations, and the regression suite have passed in an isolated environment.

### 9.4 OR-03 runtime implementation status

Added `docs/accounting-officer-correction-catalogue.md` and `docs/or03-runtime-and-draft-revision-implementation.md`.

The review branch now contains:

- Managed Billing Draft revision through `ManagedBillingRunService::reviseDraft()` and API action `revise_draft`. It is Accounting Officer-only through `billing.bulk.revise`, requires an unapproved Draft, no runner token/lease, all assignments Pending, an expected revision number, a mandatory reason, unchanged term, fresh Registrar cohort, locked Standard fee selections, and active One-Time-only selection changes. Immutable before/after snapshots are written to `billing_run_revision_history`.
- Posted-financial correction request and Manager decision workflow through `BillingCorrectionRequestService` and `modules/payment/api/accounting/billing-corrections.php`. Officer submits a non-mutating amount correction request from the SOA; a different Accounting Manager reviews it from the Manager dashboard. Request/decision events, original-value snapshots, stale-target checks, duplicate-open-request protection, and maker/checker separation are implemented.
- Narrow permission boundaries: `billing.correction.request` for Accounting Officer; `billing.correction.view` and `billing.correction.approve` for Accounting Manager. Accounting Admin, Cashier, MIS Admin, and Student do not receive these grants.

**Important limitation:** Manager approval currently creates an `ApprovedPendingPosting` request and a `billing_adjustment_intents` row with `AwaitingLedgerIntegration`. It does not mutate the original billing item, billing header, payment, or allocation. The actual compensating adjustment writer is not yet implemented. Full OR-03 completion still requires ledger-aware integration across billing item amounts/status, billing header totals, payment allocations, Student Account Balance/SOA, cashier payable validation, reports, ledger exports, receipts, and audit history. Do not interpret an approved adjustment intent as a posted financial adjustment.

The legacy billing schema still has no safe generic posted-state marker. Do not infer that `Unpaid` means unposted. Registrar identity/enrollment values and fee data remain source/historical snapshots and cannot be edited by the Officer correction workflow.

Added regression source:
- `tests/payment-billing-correction-workflow-regression.php`
- Extended `tests/managed-billing-run-mariadb-regression.php`
- Updated `tests/payment-accounting-role-matrix-regression.php`

These tests have **not yet been executed** in an isolated environment. Four new Payment/Core migrations are present on the branch and have not been executed. No production financial data or live payment settings were changed.

### 9.5 Deployment and review gates

1. Run the new and updated regression suites in an isolated development/test database.
2. Review the branch diff and the Core-auth migration.
3. Verify the deployed Core role rows and Manager explicit grants using the migration's final SELECT.
4. Complete the C4 dependency preflight, apply the C4 and follow-on migrations in an isolated environment, run `cashier-sale-void-approval-validation.sql`, and pass the void regression suite before enabling Cashier item voids; keep the feature flag false until then.
5. Implement and validate the approved OR-03 catalogue in a separate reviewed change: draft revision history, narrowly scoped permissions, posted-correction request/approval, compensating adjustment records, and regression coverage.
6. Merge and deploy only after owner review. No production migration, financial-data mutation, or live payment setting change is authorized by this branch.


## 10. OR-03 financial-adjustment specification

The owner-approved OR-03 target behavior and canonical calculation/output contract are documented in [OR-03 Financial Adjustment Technical Specification](or03-financial-adjustment-technical-specification.md). That specification governs compensating adjustments, student credit, evidence, exact-version Manager approval, atomic posting, and consistent balance/SOA/cashier/payment/report/export outputs. The current branch correction workflow creates an approval intent only; it does not change posted financial balances until the adjustment engine and all consumers are integrated.
