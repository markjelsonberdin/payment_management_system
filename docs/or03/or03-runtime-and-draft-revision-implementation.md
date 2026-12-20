# OR-03 Runtime and Managed Billing Draft Revision — Implementation Note

**Review branch:** `feat/accounting-manager-approval-workflows-2026-12-14`  
**Status:** Code added; isolated regression execution and migrations pending  
**Production:** Not deployed; no database changes executed

**Canonical technical specification:** [OR-03 Financial Adjustment Technical Specification](or03-financial-adjustment-technical-specification.md). This note records current branch behavior; the linked document defines required target behavior.

## 1. Managed Billing Draft revision

| Component | Implementation |
|---|---|
| Service | `ManagedBillingRunService::reviseDraft()` |
| API action | `revise_draft` in `modules/payment/api/accounting/managed-billing-runs.php` |
| Permission | `billing.bulk.revise` — Accounting Officer only |
| Payment migration | `modules/payment/database/migrations/managed-billing-draft-revision-migration.sql` |
| Core migration | `database/migrations/payment_managed_billing_draft_revision_permission.sql` |
| UI | Draft revision controls in the Officer Managed Bulk run detail view |
| Audit | `billing_run_revision_history` stores revision number, reason, before/after JSON snapshots, actor, timestamp, and correlation ID |

Guards:
- Run must be unapproved and in `Draft`.
- Runner token and lease must be absent.
- All existing assignments must remain `Pending`.
- Caller must send the expected revision number; stale replay is rejected.
- Academic year and semester are immutable for a run.
- Production cohort membership is re-fetched from Registrar.
- Existing Standard fee selections are preserved; only active One-Time fee selections can change.
- Every revision requires a reason.
- The run remains Draft and still needs Accounting Manager approval before processing. Target policy requires the decision to store the exact approved revision number and snapshot hash; any later edit invalidates approval.

## 2. Posted-financial correction request and Manager decision

| Component | Implementation |
|---|---|
| Service | `BillingCorrectionRequestService` |
| API | `modules/payment/api/accounting/billing-corrections.php` |
| Officer permission | `billing.correction.request` |
| Manager permissions | `billing.correction.view`, `billing.correction.approve` |
| Payment migration | `modules/payment/database/migrations/or03-billing-correction-workflow-migration.sql` |
| Core migration | `database/migrations/payment_or03_billing_correction_permissions.sql` |
| Officer UI | Correction request form inside SOA, with a specific billing item selector |
| Manager UI | Correction request queue on Accounting Manager dashboard |

Actions:
- `request_amount_change`: Current branch accepts a billing item ID, proposed amount, and reason; it snapshots original values and does not mutate the item. Target policy additionally requires an uploaded document and reference number, and requires Manager approval bound to the exact immutable request version.
- `list_pending`: Manager views requests awaiting review.
- `decide`: a different Manager approves or rejects with a required decision reason.

Request states:
- `PendingManagerReview`
- `ApprovedPendingPosting`
- `Rejected`
- `Stale`

Guards include maker/checker separation, one open request per item, no proposed amount below paid amount, and a fresh original-value comparison before a Manager decision. The current request captures a mandatory reason and before/after amount snapshots, but does not yet attach the required supporting document or reference number. Evidence capture remains a pre-production requirement. Pending and approved-but-unposted requests must not affect any financial output.

## 3. Critical posting boundary

Manager approval creates one row in `billing_adjustment_intents` with `posting_status = AwaitingLedgerIntegration`. It does **not** post a compensating financial adjustment. The original `billing_items` row, billing header, payments, and allocations remain unchanged.

This boundary is deliberate. The existing student balance and payment allocation paths read directly from billing headers/items and allocation rows. A separate adjustment table is not yet consumed consistently by all these paths. Posting a credit before that integration would create inconsistent student balances, payable options, and accounting reports.

Full OR-03 completion still requires a ledger-aware compensating adjustment writer plus reconciliation of:
- billing item amount, paid amount, remaining amount, and status;
- billing header totals and remaining balance;
- existing payment allocations;
- student Account Balance and SOA;
- cashier payable/payment validation;
- accounting reports, ledger exports, receipts, and audit history.

No generic update to posted financial records is permitted. Use the canonical OR-03 specification for effective billing, outstanding, student credit, approval, and consumer-output rules. Exact-revision Manager approval, mandatory evidence, and an integrated balance contract remain release gates.

## 4. Regression coverage

Added/updated:
- `tests/payment-billing-correction-workflow-regression.php`
- `tests/managed-billing-run-mariadb-regression.php`
- `tests/payment-accounting-role-matrix-regression.php`

The tests are source changes only; they have not yet been executed in an isolated environment. Draft revision regression requires the new Payment migration to be applied to a MariaDB database ending in `_test`. Correction workflow tests use SQLite in-memory fixtures.

## 5. Deployment gates

1. Apply the new Payment migrations only to isolated `_test` databases after reviewing the preflight output.
2. Apply the Core permission migrations only to an isolated Core `_test` database.
3. Run the MariaDB Draft revision, correction workflow, and full RBAC regression suites.
4. Review the code diff and verify the Manager and Officer permissions in Core.
5. Complete the ledger-aware adjustment writer and all consumer integration before enabling actual adjustment posting.
6. Keep PR #29 in Draft and do not merge or deploy until tests and owner review pass.

No production migration, posted financial record, payment allocation, live gateway setting, or feature flag was changed by this implementation.
