# Bank Reconciliation Phase 3C Rebuild — Schema Impact Documentation

**Migration Set:** `bank-reconciliation-rebuild-{preflight,migration,validation,rollback}.sql`  
**Target Database:** `pms_payment_db` (validated exclusively on local `_test` databases until explicit production cutover authorization)  
**MariaDB Compatibility:** 10.4.32+ and 11.8.8 (`STRICT_TRANS_TABLES`, `innodb_snapshot_isolation = ON`)

## Summary of Additive Changes
1. **`bank_statements` (Extended):** Appends `'In Progress'`, `'Completed'`, and `'Reopened'` to `status`; adds `skipped_duplicate_count`, `near_duplicate_count`, `completed_by`, `completed_at`, `reopened_by`, `reopened_at`, and `reopen_count`.
2. **`bank_statement_rows` (Canonical Transaction Table, Extended):**
   - Appends `'Suggested'`, `'Exception'`, `'Discrepancy'`, and `'Not Applicable'` to `status`.
   - Adds deterministic `NOT NULL CHAR(64)` `row_fingerprint` with `UNIQUE KEY uq_bsr_row_fingerprint` for concurrency-safe exact duplicate skipping.
   - Adds near-duplicate flagging (`is_near_duplicate`, `near_duplicate_of_row_id`, `near_duplicate_notes`), match target typing (`OFFICIAL_PAYMENT` | `PENDING_PAYMENT`), amount discrepancy tracking (`has_amount_discrepancy`, `discrepancy_amount`, `discrepancy_resolved_at`), and Not Applicable reason/attribution fields.
   - Replaces legacy `UNIQUE KEY uq_bank_row_concern` with non-unique index `idx_bank_row_concern` (retaining `uq_bank_row_payment` for 1-to-1 official/pending payment matching).
   - Changes `fk_bank_statement_rows_statement` from `ON DELETE CASCADE` to `ON DELETE RESTRICT` and protects original imported transaction fields + row deletion via triggers (`trg_bsr_immutable_import_fields`, `trg_bsr_no_delete`).
3. **`bank_statement_row_concerns` (New Join Table):** Enables one shared canonical `bank_statement_rows` record to link to multiple `payment_concerns` records (`UNIQUE (bank_row_id, concern_id)`).
4. **`bank_reconciliation_exceptions` (New):** Tracks structured Reconciliation Exceptions (`UNMATCHED`, `AMOUNT_DISCREPANCY`, `NEAR_DUPLICATE`, `MULTIPLE_CANDIDATES`) through `Open`, `Investigating`, `Resolved`, and `Not Applicable` states.
5. **`bank_reconciliation_events` (New Append-Only Audit Log):** Protected by `BEFORE UPDATE` and `BEFORE DELETE` triggers (`trg_brev_no_update`, `trg_brev_no_delete`) preserving full import, duplicate, match/unlink, exception, Not Applicable, completion, and reopening audit history.
