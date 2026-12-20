# OR-03 Phase 1 — Read-Only Billing and Balance Audit

**Audit date:** 2026-12-14  
**Reviewed branch:** feat/accounting-manager-approval-workflows-2026-12-14  
**Reviewed PR head:** dfb42122c275eb714724382b04220425aa29bcd9  
**Phase:** Read-only code and schema-artifact review  
**Production changes:** None  
**Database migrations executed by this audit:** None

## 1. Scope and limits

This audit maps billing creation, payment posting, allocations, balances, SOA, cashier validation, reports, and adjustment/refund paths in the review branch. It does not design or implement the OR-03 ledger writer.

The Payment DB connection defaults in modules/payment/database/db_connect.php to 127.0.0.1:3307/payment_db when no PAYMENT_DB_* or DB_* environment override is set. No Payment .env or process overrides were present in the inspected workspace. The local MySQL/MariaDB service and listeners on ports 3306 and 3307 were unavailable, and the read-only connection attempt was refused. No financial rows or live schema metadata were read. The repository PR description says no migrations were run, but that could not be independently verified against a running database.

The checked-in full schema snapshot is the SMS2 Core identity/RBAC schema. The repository contains incremental Payment migration artifacts, but this audit did not find a single canonical baseline DDL for the existing billing, payments, payment_allocations, and billing_items tables. Their deployed indexes, constraints, triggers, row counts, and migration state remain unverified.

## 2. Final OR-03 policy to use in the next specification

- Fee assignment corrections use compensating adjustments; preserve the original posted record.
- Student overpayments become credit. A refund is a separate request and approval workflow.
- Every correction includes an uploaded document, a reference number, and an explanation.
- Accounting Officer prepares and submits requests. Accounting Manager is the independent checker and approves or rejects every correction regardless of amount.
- If an authorized Manager is unavailable, the correction waits. No Accounting Admin override or approval bypass is authorized.
- Refunds and reversals are separate controlled workflows. Posted financial and audit records are not deleted.

## 3. Existing record and workflow map

### Billing and assessment

- billing is the student/term billing header. It stores total_amount, discount_amount, remaining_balance, and billing_status.
- billing_items stores per-fee rows, including fee/name snapshots, amount, paid_amount, remaining_amount, status, and source context. SOA and student views read this header/item pair.
- Managed Standard Assessment writes billing and billing_items through ManagedStandardAssessmentWriter. Managed Bulk Billing uses billing_runs, fee-version snapshots, student assignments, and a Manager approval gate before processing.
- BillingService still contains legacy generateBilling() and appendFeesToBilling() write methods. A category campaign wrapper references appendFeesToBilling(), but the static call search found no runtime route invoking that wrapper. Treat this as a legacy writer to verify before removing or allowing future use.
- Managed Billing Draft revision currently lets an Accounting Officer revise optional One-Time fee selections and refresh the Registrar cohort while the run is Draft. The Manager later approves the final run before processing. This does not provide a separate Manager decision for each revision request; reconcile that behavior with the final rule that every correction requires Manager approval.

### Payments and allocation

- payments stores the attempted/verified payment, amount, source, channel, gateway data, and receipt/reference values.
- payment_allocations links a verified payment to one or more billing_items with allocated_amount. Cashier collection, live PayMongo webhook settlement, and approved Payment Concern verification call PaymentAllocationService.
- PaymentAllocationService validates the verified payment/source, locks relevant records, uses centavo arithmetic for allocation totals, allocates to eligible unpaid items, rejects payments above the payable scope, and rejects partially allocated payments for manual reconciliation. Its source explicitly says no unapplied-credit policy exists.
- The allocation service inserts payment_allocations; payment_db_triggers.sql defines an AFTER INSERT trigger that increases billing_items.paid_amount and relies on another trigger to recalculate the item's remaining amount/status. The service then recomputes billing.remaining_balance from item balances minus the header discount. Whether those triggers are installed in the actual database is unknown.
- PayMongo validation checks a selected item or eligible assessment balance before checkout. The webhook verifies payment and only allocates explicitly live online settlements. Cashier validates the billing/item context, creates a verified Walk-in payment and receipt, then calls the same allocation service.

### Balance, SOA, cashier, and reports

- Student Account Balance and SOA display billing header balances plus billing item details. Cashier payable selection and online checkout validation use item remaining amounts as well as the header billing status/balance.
- Accounting AR/outstanding reporting reads current billing header snapshots. Collection reporting and transaction-history/ledger views derive official collections from verified payment allocations.
- The report path labeled “ledger” is an application transaction/allocation view; the checked-in code did not reveal an academic general-ledger journal table or a common adjustment journal consumed by all these readers.
- School Sales refund/reversal records are separate from academic fee billing. The implemented OR-04 path is limited to Manager-approved, full-line School Sale cash refunds; it does not refund academic payments.

### Current OR-03 correction code

- The branch adds a non-mutating billing-item amount-change request, a Manager review queue, decision events, stale-target checks, and maker/checker separation.
- The form captures an amount and reason, but does not capture the required uploaded document or reference number.
- Manager approval creates billing_adjustment_intents with AwaitingLedgerIntegration. No billing item, billing header, payment, allocation, student balance, SOA, cashier payable, or report is updated by that intent.
- No academic student-credit balance or refund-request ledger was found. Existing payment validation/allocation rejects overpayments instead of recording credit.
- The current correction API does not have a default-off feature flag in the reviewed PR head. Applying its migration would make the request/decision tables available; do not apply it operationally before the final policy controls and posting design are complete.

## 4. Findings and design implications

### F1 — No academic adjustment or credit posting engine

The correction intent is not a financial posting. It is not consumed by balance, SOA, cashier, history, or report code. Student credit and academic refunds also have no common records or workflow. The ledger-aware writer must be designed only after these consumers and the actual deployed schema are verified.

### F2 — Evidence requirements are not implemented

The current request schema has reason and snapshots but no evidence document, reference number, or evidence-link fields. The UI has no upload/reference inputs. The final policy cannot be met by the current endpoint.

### F3 — Draft revision authority needs policy reconciliation

An Officer can revise a Managed Billing Draft before the Manager approves the final run. The run cannot process until that Manager approval, but the revision itself is not submitted as a separately approved correction request. The implementation specification must explicitly say whether final run approval satisfies OR-03 approval for draft changes. Apply the final “Manager checks every correction” rule consistently.

### F4 — Allocation depends on unverified database triggers

The application writer does not update billing_items paid_amount directly after inserting allocation rows. It depends on the payment_db_triggers.sql AFTER INSERT trigger. If the deployed trigger differs or is absent, item balances and the billing header can diverge. Confirm trigger presence and behavior with read-only INFORMATION_SCHEMA queries before any adjustment design or migration.

### F5 — Header/item balance and discount semantics can diverge

BillingService can create a header with remaining_balance = gross amount minus discount while billing_items retain their full per-fee remaining amounts. fetch_collection_billing.php compares the full item remainder sum directly with the discounted header balance and reports an internal consistency error when they differ. Online payment validation and allocation also calculate eligible amounts from item balances, while the header balance is net of discount. If discounted billing rows exist, a payment may be accepted against item remainder beyond the net amount due. Actual impact is unknown until the database is available and discount rows are audited.

### F6 — Monetary arithmetic is not consistently decimal-safe

PaymentAllocationService converts values to integer centavos, but BillingService, ManagedStandardAssessmentWriter, PaymentValidationService, and the current BillingCorrectionRequestService use PHP float/round/number_format calculations. The correction request calculates requested deltas and remaining amounts with floats. Standardize on exact decimal or integer-centavo arithmetic across writers, validators, and correction records before posting adjustments.

### F7 — The actual Payment DB baseline is not versioned in this repository

The current core billing/payment tables are treated as existing prerequisites by the incremental migrations. Without the live database or its authoritative schema export, table types, foreign keys, unique keys, trigger installation, legacy exceptions, and migration history cannot be confirmed. Avoid designing a compensating writer against assumptions from migration snippets alone.

## 5. Read-only database checks to run when the local DB is available

Run against a confirmed isolated/read-only connection; do not apply or repair anything during this phase.

1. Record server/database identity and confirm the target is the intended Payment DB.
2. Inspect columns, types, engines, foreign keys, unique indexes, check constraints, and installed triggers for billing, billing_items, payments, and payment_allocations.
3. Read-only reconcile:
   - billing header remaining_balance/status against fee-item amount, paid_amount, remaining_amount, and discounts;
   - each item’s amount minus paid_amount against remaining_amount/status;
   - verified payment amount against its allocations;
   - payments with no allocations, partial allocations, duplicate allocations, and orphan references;
   - header/item discrepancies and records whose status disagrees with their balances.
4. Quantify existing discount, overpayment, partial-allocation, refund, reversal, and stale/missing-reference cases without exposing student-level PII in the audit output.
5. Confirm the actual Core and Payment migration state and the trigger’s installed definition. Do not execute the pending OR-03 or OR-04 migrations.

## 6. Phase 1 conclusion

The code audit confirms that Payment uses billing headers/items and payment allocations as its operational financial source of truth; it does not yet have an integrated academic adjustment/credit ledger. The current OR-03 implementation is a request-and-approval intent only and lacks the evidence fields required by the final policy.

The source/code portion of Phase 1 is complete. The live database portion is pending because the local MariaDB service is not running on the configured port. No source code, live payment data, production setting, or database migration was changed by this audit. Use the read-only checks in Section 5 before designing the final compensating-adjustment and student-credit posting contract.


## Phase 3 follow-up — local recovered database snapshot

The Phase 1 note that the local DB connection was unavailable describes the state at the time of that audit. A later Phase 3 review recovered a copy of the local XAMPP data directory, inspected it through a read-only recovery instance, and restored a logical dump to a fresh local data directory. The rebuilt local MariaDB now starts normally. No production host was accessed and no production migration was executed.

See [OR-03 Phase 3 — Read-Only Database Verification](or03-database-verification-phase3.md) for the actual local schema, trigger, constraint, reconciliation, migration-state, and recovery findings. The local results must not be treated as production verification.
