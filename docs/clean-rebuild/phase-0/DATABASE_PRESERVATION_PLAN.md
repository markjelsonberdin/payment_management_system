# PHASE 0 — Database Preservation Plan

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Audit Date:** 2026-12-21  
**Objective:** Guarantee zero financial data loss, centavo-exact reconciliation, verifiable rollback, and clean historical anomaly handling when migrating existing `pms_core_db` and `payment_db` records into the clean 10-service ADR-001 microservices architecture.

---

## 1. Non-Negotiable Preservation Rules

1. **Zero Destructive Operations on Production:** Never `DROP`, `TRUNCATE`, or overwrite historical posted records (`billing`, `billing_items`, `payments`, `payment_allocations`, `cash_sales`, `bank_statement_rows`, `official_receipt_sequences`, `activity_logs`).
2. **Consistent Snapshots Required (`@@log_bin = 0`):** Because HostForge MariaDB has binary logging disabled, EVERY migration window starts with a verified `--single-transaction --routines --triggers --events --hex-blob` dump of BOTH `pms_core_db` and `payment_db` plus SHA-256 checksums.
3. **Backup Restore Drill Before Cutover:** Every production dump (or anonymized staging copy) must be restored into an isolated MariaDB 11.8.8 staging database and reconciled before any live migration runs.
4. **Centavo-Exact Parity Gate:** Post-migration cutover is BLOCKED if any financial invariant deviates by even `₱0.01` (`1 centavo`).

---

## 2. Historical Financial Record Inventory to Preserve

| Category | Authoritative Legacy Tables | Preservation Requirement |
|---|---|---|
| **Identity & Audit** | `users`, `roles`, `role_permissions`, `password_history`, `user_authenticators`, `user_passkeys`, `activity_logs` | Preserve all user IDs, bcrypt hashes, MFA/Passkey credentials, and append-only audit logs untouched. |
| **Student Reference** | `students` | Preserve canonical `student_id` & `student_number` mappings until live Registrar API (`DEF-11`) links authoritative IDs. |
| **Fee History** | `academic_years`, `academic_terms`, `fees`, `fee_versions`, `fee_catalog_groups`, `fee_group_versions`, `fee_breakdown_lines` | Preserve every historical fee version & breakdown referenced by existing `billing_items` (never hard-delete). |
| **Billing & Assessments** | `billing`, `billing_items`, `billing_runs`, `billing_run_assignments`, `managed_assessment_headers`, `scholarships`, `ready_billing_*`, `one_time_fee_ledger` | Preserve original billed amounts, historical discount/scholarship rows (read-only), and immutable fee snapshots. |
| **Official Payments & Allocations** | `payments`, `payment_allocations`, `paymongo_transactions`, `payment_posting_keys`, `billing_adjustments`, `billing_allocation_reversals`, `student_credit_ledger` | Preserve `payment_allocations` as critical allocation truth, all verified payment references, timestamps (`verified_at`), and credit balances. |
| **Cashier, OR & School Sales** | `cashier_transactions`, `cashier_transaction_fee_payments`, `official_receipt_sequences`, `cashier_receipt_print_events`, `cash_sales`, `cash_sale_items`, `cash_sale_line_reversals`, `cashier_sale_void*`, `school_sales_*` | Preserve gapless Official Receipt numbering continuity, printed receipt events, cash sales, inventory ledger, and closings. |
| **Concerns, OCR & Bank Recon** | `payment_concerns`, `payment_concern_*`, `payment_receipt_files`, `bank_statements`, `bank_statement_rows`, `bank_statement_row_concerns`, `bank_reconciliation_*`, `ocr_*` | Preserve original uploaded receipt blobs/references, AUB CSV rows (`row_fingerprint`), and exception/audit history. |

---

## 3. Four-Stage Controlled Preservation & Migration Protocol

### Stage 1 — Pre-Migration Read-Only Profiling (`Unknown -> Verified`)
Run read-only SQL checks against a restored copy of live `pms_core_db` and `payment_db` to capture baseline control totals:
- Total row counts across all `110` tables.
- Sum of `billing.total_amount`, `billing.discount_amount`, `billing.remaining_balance` (exact `DECIMAL`).
- Sum of `billing_items.amount` and `billing_items.paid_amount`.
- Sum of `payments.amount` grouped by `payment_status` and `payment_method`.
- Sum of `payment_allocations.allocated_amount` (must reconcile to `SUM(billing_items.paid_amount)`).
- Sum of `cash_sales.total_amount` and `cash_sale_items.line_total` net of `cash_sale_line_reversals`.
- Highest issued `official_receipt_sequences` number per series.

### Stage 2 — Legacy Anomaly Classification & Handling Rules
Do NOT assume 100% of legacy rows are clean. Classify and handle exceptions explicitly without deleting data:

| Anomaly Class | Detection Query Pattern | Approved Handling Rule |
|---|---|---|
| **Blank/Legacy Payment Status (`DQ-01`)** | `payments.payment_status = ''` or invalid enum | Quarantine in exception report; preserve raw record; require Accounting reconciliation before marking Verified/Rejected (never silently flip status). |
| **Unlinked Legacy Billing Items (`fee_version_id IS NULL`)** | Historical `billing_items` created prior to Fee Setup v2 | Keep `fee_group_version_id` nullable on legacy rows; backfill snapshot text from `fees` read-only; never alter billed `amount`. |
| **Historical Discounts / Scholarships** | `billing.discount_amount > 0` or rows in `scholarships` | Preserve read-only for historical balance math (`effective_assessed = total - discount`); block creation of new discounts under active rules. |
| **Orphaned / Incomplete `One-Time` Evidence** | Students billed before `one_time_fee_ledger` existed | Flag affected students in `ready_billing_student_states` (`Held`) for manual Accounting verification rather than double-charging or silently waiving. |
| **Duplicate HelloMoney References** | Multiple `payment_concerns` referencing same HelloMoney string | Preserve both records under `Allow+Flag` rule (`payment_concern_duplicate_links`); never delete or auto-merge concerns. |

### Stage 3 — Additive Schema Migration & Per-Service Data Split
1. **Phase 3 (Shared MariaDB Server, Logical Ownership):** Apply additive migrations (`Stage A-01..A-11` on Core, `Stage B-01..B-14` on Payment) with preflight & validation SQL; split Deploy vs Runtime DB users (`D-4`).
2. **Physical Per-Service Database Split (Per Service Extraction Order):**
   - Create target service schema (`svc_notification`, `svc_ocr`, `svc_fee_catalogue`, etc.).
   - Copy authoritative rows idempotently using deterministic primary keys.
   - Run dual-read parity checks (`source_count == target_count`, exact `SUM(DECIMAL)` match, SHA-256 row digest spot checks).
   - Switch service traffic in API Gateway / Strangler adapter; keep legacy tables read-only for 30-day rollback window before archival.

### Stage 4 — Rollback & Recovery Verification
- **Application-only defect:** Redeploy previous HostForge container image (`#179` or prior clean release); additive schema remains backward-compatible.
- **Migration / data defect:** Halt writes, restore verified `mariadb-dump` backup (matching SHA-256), OR execute reverse-ordered `-rollback.sql` scripts (`B-14 -> B-01`, `A-11 -> A-01`) when preserving post-cutover transactions.
- **Sign-Off Gate:** Production cutover requires explicit written owner approval after Staging restore + 100% reconciliation passes.
