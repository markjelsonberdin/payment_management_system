# Payment Concern Phase 3B Rebuild — Schema Impact Documentation

**Migration Set:** `payment-concern-rebuild-{preflight,migration,validation,rollback}.sql`  
**Target Database:** `pms_payment_db` (tested exclusively on isolated local `_test` databases until explicit cutover)  
**MariaDB Compatibility:** 10.4.32+ and 11.8.8 (`STRICT_TRANS_TABLES`, `innodb_snapshot_isolation = ON`)

## Summary of Additive Changes
1. **`payment_concerns.ocr_status`** — Appends `'Not Scanned'` to the end of the ENUM (metadata-only in MariaDB) and updates default to `'Not Scanned'` to enforce Manual Scan Only (zero automatic OCR on student submission).
2. **`payment_concern_workflows`** — 1-to-1 workflow extension storing the 7 authoritative concern categories, 7 authoritative workflow statuses, distinct HelloMoney vs. optional AUB references, strictly separated student-claimed vs. Accounting-verified fields (`DECIMAL(12,2)`), stable internal bank transaction link (`linked_bank_row_id -> bank_statement_rows.id`), applied billing/payment IDs, linked OR-03 `correction_request_id`, resolution/rejection/reopen fields, and escalation metadata.
3. **`payment_concern_duplicate_links`** — Allow-and-flag linking of concerns sharing a HelloMoney reference without auto-rejecting or deleting submissions.
4. **`payment_concern_staff_availability`** — Tracks `Available`, `Busy`, and `Offline` staff states, Admin overrides, and session-end auto-offline transitions without auto-transferring existing assignments.
5. **`payment_concern_assignments`** — Append-only assignment and reassignment history (protected by `BEFORE UPDATE` and `BEFORE DELETE` triggers).
6. **`payment_concern_timeline_events`** — Append-only chronological activity timeline per concern (protected by `BEFORE UPDATE` and `BEFORE DELETE` triggers).
7. **`payment_concern_sla_tracking`** — 3-business-day SLA target clock with pause/resume support and separate `waiting_student_seconds` and `waiting_bank_seconds` counters.
8. **`payment_concern_bank_match_alerts`** — Append-only notifications produced when newly imported AUB CSV statements retry matches for open concerns (protected by `BEFORE UPDATE` and `BEFORE DELETE` triggers).

## Immutability & Boundary Guarantees
- Original `payments`, `billing`, `billing_items`, `payment_allocations`, and `bank_statement_rows` records are never overwritten or deleted.
- Cross-module bank references use the stable internal `bank_statement_rows.id` foreign key rather than relying solely on external reference strings.
- Already-posted financial corrections initiated from a Payment Concern link to `billing_correction_requests` (`OR-03`) for mandatory independent `accounting_manager` approval.
