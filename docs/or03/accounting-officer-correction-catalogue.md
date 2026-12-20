# SMS2 Accounting Officer Correction Catalogue — OR-03

**Decision:** Owner-approved split correction authority  
**Date:** 2026-12-14  
**Status:** Draft revision and correction request/Manager decision runtime are implemented on the review branch; ledger posting remains gated  
**Scope:** Payment-owned accounting records only. This document does not authorize Registrar master-data edits, posted-ledger mutation, refunds, or production migrations.

**Canonical technical specification:** [OR-03 Financial Adjustment Technical Specification](or03-financial-adjustment-technical-specification.md). It governs target calculations, approval, posting, evidence, credit, and consumer outputs; implementation sections below describe branch status only.

## 1. Governing rules

1. Accounting Officer may make only allowlisted, non-financial administrative corrections and eligible unposted billing-draft corrections.
2. Every direct correction requires a reason, server-side permission enforcement, validation, before/after audit evidence, actor identity, timestamp, and correlation identifier.
3. Accounting Officer may submit a correction request for a posted financial record. Submission must not mutate that record.
4. A different Accounting Manager must approve or reject a posted-financial correction request. Approval must create a controlled compensating adjustment; it must not overwrite or delete the original posted record.
5. No user may approve their own request. Approval and adjustment execution must be replay-safe and idempotent.
6. Accounting Admin remains responsible for Fee Setup and Fee Version activation. OR-03 does not grant Accounting Officer the ability to change master fee policy.
7. Cashier School Sale voids remain governed by OR-04, not by this catalogue.

## 2. Source-of-truth boundary

The current Managed Billing implementation resolves student identity and enrollment context from the Registrar cohort provider in production. It snapshots student_number, student_full_name, program_code, year_level, and enrollment_status into billing_run_assignments for traceability. These are source snapshots, not locally editable student master data.

Therefore Accounting Officer must **not** directly edit these fields in Payment:
- student_number
- student_full_name
- program_code
- year_level
- enrollment_status

If any value is wrong, correct it in the Registrar system and re-fetch/revalidate the cohort. Do not patch the Payment snapshot to conceal a source-data defect. In controlled development/test fixtures, test data may be corrected through the fixture/provider setup, not through a production accounting correction endpoint.

## 3. Correction catalogue

| ID | Record / field or operation | Officer direct action | Required conditions | Manager approval |
|---|---|---|---|---|
| OR03-A01 | Registrar-owned student identity/enrollment fields listed in Section 2 | **Prohibited** | Correct at Registrar source, then re-fetch cohort | Not applicable |
| OR03-A02 | Fee master name, category, default amount, Fee Version amount/behavior/required/status/applicability | **Prohibited** | Accounting Admin uses Fee Setup and creates/activates the appropriate version; historical snapshots remain intact | Not under OR-03 |
| OR03-U01 | Optional One-Time fee-version selection in a Managed Billing run | Available through the controlled Draft revision endpoint on the review branch | Run status is Draft; not approved; no assignment has left Pending; fee version is active for the run AY/semester; fee is reviewable and not required; fresh preview and projected amount are recomputed; reason is mandatory | Required; Manager approval must bind to the exact revision number and snapshot hash. Any later edit invalidates approval. |
| OR03-U02 | Managed Billing cohort membership/scope | Available through the controlled Draft revision endpoint on the review branch | Run status is Draft; not approved; no assignment has been processed; cohort is re-fetched from Registrar; every assignment is rebuilt from the authoritative cohort; reason and before/after cohort counts are retained | Required; Manager approval must bind to the exact revision number and snapshot hash. Any later edit invalidates approval. |
| OR03-U03 | Managed Billing academic year / semester | **Not directly editable** | Term comes from authoritative academic context and determines fee-version eligibility; create a new draft for a different term and retain the old draft through a separately specified abandoned/cancelled lifecycle | Manager approval applies to the new draft |
| OR03-P01 | Posted billing header or billing item amount, discount, total, remaining balance, paid amount, status, term, fee-version link, or allocation | May submit a non-mutating correction request only | Request contains target ID, field, original value snapshot, proposed value, reason, supporting evidence, and correlation ID. No posted row changes at submission. | **Required**; approval creates a compensating adjustment, never an in-place edit |
| OR03-P02 | Posted fee description/name snapshot | May submit a non-mutating correction request only if materially wrong and evidence is supplied | Preserve original snapshot; proposed display correction must be separately represented and linked to the original item | **Required** |
| OR03-P03 | Refund, reversal, write-off, balance waiver, payment reallocation, or payment amount change | Not an ordinary correction; request only where a dedicated workflow exists | Requires separate workflow, reason, evidence, and explicit adjustment type. No generic correction endpoint may execute these operations. | Separate authority decision required; do not infer from OR-03 |
| OR03-X01 | Delete a posted billing, payment, ledger, allocation, receipt, or audit record | **Prohibited** | Preserve source record and history | Prohibited |

### Important current-schema finding

The legacy billing schema still does not provide a safe, generic posted flag for every legacy billing row. The review branch now adds a controlled Draft revision operation for Managed Billing, guarded by billing_runs.status = Draft, revision_no, approval/lease checks, and Pending-only assignments.

Accordingly:
- Do not infer that a legacy billing_status = Unpaid means “unposted.” An unpaid assessment may already be a posted obligation.
- Do not implement direct edits to billing, billing_items, student identity snapshots, or fee snapshots using only the Unpaid/Pending labels.
- OR03-U01 and OR03-U02 are implemented on the review branch; the Payment DB and Core RBAC migrations must be applied to an isolated _test environment before the feature can be validated.
- The current direct-correction allowlist for existing production tables is intentionally empty. This is safer than guessing which historical fields are mutable.

## 4. Managed Billing Draft revision workflow

1. Officer opens a Draft run and submits a revision with a mandatory reason.
2. Server locks the run and verifies status = Draft, approved_by IS NULL, no runner lease, and all existing assignments remain Pending.
3. Server re-fetches the authoritative Registrar cohort and active fee versions. Client-supplied student identity fields are never trusted.
4. Server validates the allowed One-Time fee selection, rebuilds the assignment and fee-version snapshots, and recalculates cohort count and projected amount.
5. Server writes an immutable revision record containing actor, reason, old/new cohort and fee snapshots, old/new projected amount, timestamp, and correlation ID in the same Payment DB transaction.
6. The run remains Draft; any prior preview is stale. The Manager's final run approval must bind to the latest revision number and snapshot hash. A later revision invalidates approval; processing is denied unless the current revision exactly matches the approved revision.
7. If any validation or audit write fails, the transaction rolls back and the original draft remains unchanged.

## 5. Posted-financial correction request and Manager decision workflow

1. Officer submits a request; no posted financial row is updated.
2. Server validates the target, snapshots the original values, validates the proposed adjustment shape, requires the uploaded document, reference number, and explanation, and writes an immutable audit event bound to that request version.
3. A different Accounting Manager reviews the request and evidence and approves or rejects it.
4. Approval creates a uniquely referenced compensating adjustment/reversal record linked to the original record and request. The original posted record remains unchanged.
5. The adjustment is idempotent; duplicate approval/execution cannot create duplicate financial effects.
6. The resulting ledger, balance, receipt, and student-facing history are reconciled through the dedicated adjustment workflow. No generic SQL update is permitted.

## 6. Permissions and enforcement

Do not invent new permission identifiers. Before implementation, reconcile the existing permission catalogue and choose narrowly scoped identifiers for:
- direct administrative correction (only after a real safe field allowlist exists);
- Managed Billing draft revision;
- posted-financial correction request submission;
- Accounting Manager correction approval.

Every endpoint and service method must enforce authorization server-side. Hiding controls in the UI is not authorization. MIS Admin technical authority does not confer financial correction authority.

## 7. Acceptance tests

1. Officer cannot change Registrar-owned student identity/enrollment snapshots.
2. Officer cannot change fee master or Fee Version fields.
3. Officer can revise only an eligible optional One-Time fee selection on a valid Draft run after implementation.
4. Officer can revise cohort membership only by re-fetching the authoritative Registrar cohort.
5. Draft revision is denied after approval, processing start, non-Pending assignment, or active runner lease.
6. A successful revision records reason and complete before/after snapshots and leaves the run in Draft.
7. A failed revision or audit write leaves the original draft unchanged.
8. An unpaid legacy billing row is not treated as an unposted draft.
9. Posted correction request submission does not mutate billing, billing_items, payment, allocation, ledger, or receipt rows.
10. Officer cannot approve a posted correction request.
11. Manager cannot approve a request they submitted; only a distinct authorized Manager may decide.
12. Approval creates one compensating adjustment and preserves the original record.
13. Duplicate/replayed decisions cannot create duplicate adjustments.
14. Posted financial records and audit records cannot be deleted.
15. Every allowed, denied, submitted, approved, rejected, and executed action is attributable and auditable.

## 8. Original policy-only implementation status (superseded by Section 9)

This catalogue is a policy/specification artifact. No OR-03 mutation endpoint, correction permission, draft-revision migration, or posted-financial adjustment engine is implemented by this document. Implement those in a separate reviewed change after the schema and audit design is complete. Do not execute migrations or change production financial data as part of this policy update.


## 9. Runtime implementation update — 2026-12-14

This section supersedes earlier statements in this catalogue that Draft revision and correction-request runtime are not implemented.

### 9.1 Managed Billing Draft revision — implemented on review branch, exact-revision approval still to verify

- Service: `ManagedBillingRunService::reviseDraft()`.
- API action: `revise_draft` in `modules/payment/api/accounting/managed-billing-runs.php`.
- Permission: `billing.bulk.revise`, Accounting Officer only.
- Payment migration: `modules/payment/database/migrations/managed-billing-draft-revision-migration.sql`.
- Core permission migration: `database/migrations/payment_managed_billing_draft_revision_permission.sql`.
- UI: Officer sees the Draft fee selection controls and Revise Draft action in the Managed Bulk run detail.

Server-side guards:
1. Run must exist and remain `Draft`, with no Manager approval.
2. No runner token or lease may exist.
3. Every existing assignment must still be `Pending`.
4. Client must provide the expected revision number; stale revision submissions are rejected.
5. Academic year and semester cannot be changed.
6. Registrar cohort is re-fetched in production; client-supplied student identity fields are not used as production authority.
7. Existing Standard selections are preserved and locked. Only active One-Time fee-version selections can change.
8. A reason is mandatory.
9. Before/after cohort and fee snapshots, actor, revision number, timestamp, and UUID v4 correlation ID are written in the same transaction as the revision.
10. The run stays Draft and still requires Accounting Manager approval before processing.
11. Target-policy gate: Manager approval must persist the exact approved revision number and snapshot hash. Do not treat current run approval as meeting this requirement until implementation and regression evidence confirm the binding.

### 9.2 Posted correction request and Manager decision — implemented, posting gated

- Service: `BillingCorrectionRequestService`.
- API: `modules/payment/api/accounting/billing-corrections.php`.
- Officer permission: `billing.correction.request`.
- Manager permissions: `billing.correction.view` and `billing.correction.approve`.
- Payment migration: `modules/payment/database/migrations/or03-billing-correction-workflow-migration.sql`.
- Core permission migration: `database/migrations/payment_or03_billing_correction_permissions.sql`.
- Officer UI: request form in the Statement of Account (SOA), scoped to a selected billing item.
- Manager UI: Billing Correction Requests queue on the Accounting Manager dashboard.

Current status flow:
- `PendingManagerReview` → `ApprovedPendingPosting`
- `PendingManagerReview` → `Rejected`
- `PendingManagerReview` → `Stale` if the original billing item changed after submission.

The service snapshots the original billing item and proposed amount, requires a reason, prevents duplicate open requests, rejects maker self-approval, checks that the target snapshot has not changed, and records request/decision events. A proposed amount below the already-paid amount is rejected. The current request form does not yet attach supporting evidence files; evidence upload/reference capture remains a requirement before production use of posted-financial corrections.

**Critical limitation:** Manager approval creates a `billing_adjustment_intents` row with `posting_status = AwaitingLedgerIntegration`. It does not update `billing_items`, `billing`, `payments`, or `payment_allocations`. The Manager UI explicitly states that no balance is changed. This is an approval intent, not a posted compensating adjustment.

### 9.3 Remaining OR-03 work before full completion

The ledger-aware compensating adjustment writer is still required. It must reconcile at least:
- `billing_items` amount/paid/remaining/status semantics;
- `billing` total and remaining balance;
- `payment_allocations` and already-collected amounts;
- Student Account Balance and Statement of Account views;
- cashier collection/payable selection and payment validation;
- accounting reports, ledger exports, receipts, and audit history.

Do not enable actual adjustment posting until these consumers use the same adjustment contract and regression tests prove that credits/debits cannot create inconsistent balances. Preserve the original billing item and its payment allocations.

### 9.4 Validation status and deployment

- Added `tests/payment-billing-correction-workflow-regression.php`.
- Extended `tests/managed-billing-run-mariadb-regression.php` for Draft revision guards and history.
- Updated the accounting role-matrix regression for the new narrow permissions.
- **Tests have not yet been executed** in an isolated MariaDB/Core _test environment.
- None of the four new migrations has been executed.
- No production billing, payment, allocation, ledger, or live gateway setting has been changed.
