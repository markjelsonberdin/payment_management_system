# Schema Impact — Phase 2C Ready-to-Bill OR-05 Approval & Lifecycle

**Migration Set:** `ready-billing-or05-{preflight,migration,validation,rollback}.sql`  
**Target Database:** Payment database (`pms_payment_db` on cutover; restricted to local allowlisted `_test` databases until owner cutover authorization).  
**Prerequisite:** Base `ready-billing-migration.sql` (`FS-T13b`) applied and validated.

## Additive Changes

1. **`ready_billing_runs` (ALTER TABLE — additive columns & lifecycle ENUM expansion):**
   - Expands `status` ENUM to canonical owner-approved states: `DRAFT`, `SUBMITTED`, `RETURNED_FOR_CORRECTION`, `RESUBMITTED`, `APPROVED_PENDING_POSTING`, `POSTED`, `EXPIRED`, `CANCELLED`, `POSTING_FAILED` (retaining legacy `Running`, `Completed`, `CompletedWithExceptions` values for safe compatibility).
   - Adds `parent_run_id` (nullable self-FK `ON DELETE RESTRICT`) to link Supplemental/Additional Bulk Billing runs to their parent run while preserving the parent run unchanged.
   - Adds `revision_no`, `submitted_by`, `submitted_by_name_snapshot`, `submitted_at`, `expires_at` (7-calendar-day approval expiration).
   - Adds `approved_by`, `approved_by_name_snapshot`, `approved_at`, `returned_by`, `returned_at`, `return_remarks`, `cancelled_by`, `cancelled_at`, `cancellation_reason`.
   - Adds `source_retrieved_at`, `eligibility_cutoff_at` (Registrar data freshness & official eligibility cutoff audit).
   - Adds `duplicate_report_json` and `summary_json` (frozen financial summary, fee breakdown, and automatic duplicate student exclusion report).

2. **`ready_billing_assignments` (ALTER TABLE — additive returned assessment tracking):**
   - Expands `status` ENUM to include `Returned` (holds the entire Bulk Billing run from approval/posting while any individual returned assessment remains unresolved).
   - Adds `return_remarks`, `returned_by`, `returned_at` with `CHECK` constraint `ck_ready_return_remarks` enforcing non-empty remarks whenever `status = 'Returned'`.

3. **`ready_billing_run_revisions` (NEW InnoDB TABLE — append-only):**
   - Stores every submitted revision snapshot (`manifest_hash`, `confirmed_manifest`, `duplicate_report_json`, `summary_json`, `submitted_by`, `submitted_at`, `expires_at`, `remarks`, `correlation_id`) across multiple return-and-resubmit cycles.
   - Protected by `BEFORE UPDATE` (`trg_ready_run_revisions_no_update`) and `BEFORE DELETE` (`trg_ready_run_revisions_no_delete`) triggers.

## Rollback Safety

- `ready-billing-or05-rollback.sql` refuses to execute if any row exists in `ready_billing_run_revisions`, if any run holds OR-05 lifecycle/approval/parent state, or if any assignment is in `Returned` status.
- No existing financial tables (`billing`, `billing_items`, `payments`, `payment_allocations`, `one_time_fee_ledger`) are modified.
