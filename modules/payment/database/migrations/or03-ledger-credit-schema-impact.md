# Schema Impact — Phase 2D OR-03 Compensating Adjustments & Student Credit Ledger (G-3)

**Migration Set:** `or03-ledger-credit-{preflight,migration,validation,rollback}.sql`  
**Target Database:** Payment database (`pms_payment_db` on cutover; restricted to local allowlisted `_test` schemas until explicit owner cutover approval).  
**Preserved Tables:** Zero in-place changes to `billing`, `billing_items`, `payments`, `payment_allocations`, or `one_time_fee_ledger`. Original posted financial records remain immutable.

## New Append-Only Tables

1. **`billing_adjustments` (InnoDB, Billing & Assessment owned):**
   - Stores immutable `DEBIT` (increases obligation) and `CREDIT` (decreases obligation) compensating adjustments linked to `billing_correction_requests`, `billing_items`, `billing`, and `students`.
   - Enforces `amount > 0`, `requested_by <> approved_by` (database-level Maker-Checker check), unique `business_reference`, unique `(posting_group_key, billing_item_id, adjustment_type)` idempotency, and `effective_posted_at` (`DATETIME(6)`) for Historical As-Of Reporting.
   - Protected by `BEFORE UPDATE` and `BEFORE DELETE` triggers.

2. **`billing_allocation_reversals` (InnoDB, Payment & Ledger owned):**
   - Stores immutable compensating allocation transfers whenever an approved `CREDIT` adjustment reduces a billing item's effective amount below its prior net valid payment allocation, preserving `payment_allocations` untouched.
   - Protected by `BEFORE UPDATE` and `BEFORE DELETE` triggers.

3. **`student_credit_ledger` (InnoDB, Payment & Ledger owned — `G-3`):**
   - Stores immutable `CREDIT_DEPOSIT`, `CREDIT_APPLICATION`, and `CREDIT_REFUND` entries separated from outstanding billing balances.
   - Never automatically expires; supports aging and unclaimed credit monitoring.
   - Enforces `amount > 0`, mandatory non-empty `reason`, unique `idempotency_key`, and `CHECK (entry_type = 'CREDIT_DEPOSIT' OR (approved_by IS NOT NULL AND approved_by <> actor_user_id))` so credit applications and refunds always require independent approval.
   - Protected by `BEFORE UPDATE` and `BEFORE DELETE` triggers.

4. **OR-03 Workflow Tables (`IF NOT EXISTS`):**
   - Ensures `billing_correction_requests` (with mandatory `evidence_reference`, `evidence_file_ref`, `source_module`, `source_reference_id`, `posted_at`, and `Posted` / `PostingFailed` statuses), `billing_correction_request_events`, and `billing_adjustment_intents` exist with consistent `utf8mb4_unicode_ci` collation.

## Rollback Safety

- `or03-ledger-credit-rollback.sql` refuses to execute if any row exists in `billing_adjustments`, `billing_allocation_reversals`, or `student_credit_ledger`.
