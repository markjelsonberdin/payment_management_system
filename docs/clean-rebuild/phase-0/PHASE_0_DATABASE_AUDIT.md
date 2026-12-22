# PHASE 0 — Database Audit

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Audit Date:** 2026-12-21  
**Audit Scope:** Read-only audit of Core (`pms_core_db`) and Payment (`payment_db`) database schemas, triggers, constraints, monetary data types, migration packs, and MariaDB runtime characteristics.

---

## 1. Database Topology & Engine Baseline (`Verified`)

| Instance | Logical Name | Production DB Name | Staging DB Name | Engine & Critical Flags | Status |
|---|---|---|---|---|---|
| **Core Identity & Audit DB** | `pms_core_db` | `pms_core_db` (`mariadb-snbybduq.internal:38777`) | `hf_db_9shwaua5` (`pms_core_db_staging_test`) | MariaDB `11.8.8-MariaDB-ubu2404`, `@@log_bin = 0`, `time_zone = '+08:00'` | **Verified** |
| **Payment Financial DB** | `pms_payment_db` | **`payment_db`** (`mariadb-bfim0j6t.internal:32565`) | `hf_db_rdnqykst` (`pms_payment_db_staging_test`) | MariaDB `11.8.8-MariaDB-ubu2404`, `@@log_bin = 0`, `innodb_snapshot_isolation = ON`, `time_zone = '+08:00'` | **Verified** |
| **Stopped Legacy DBs** | `sms2_db`, `crad_db` | Stopped on HostForge | N/A | Out of scope for PMS runtime | **Verified** |

> **Critical DB-Name Guard Observation (`Verified`):** Production Payment DB is named **`payment_db`**, whereas 10 additive Payment migration packs intentionally allow only `pms_payment_db` and `*_test` names as an anti-accident production lock. Production cutover requires explicit owner authorization to add `'payment_db'` after verified backups.

---

## 2. Schema Inventory Summary (`Verified`)

| Database | Table Count | Trigger Count | SQL Migration / Schema Files | Source Evidence |
|---|---|---|---|---|
| **Core DB (`pms_core_db`)** | **`13` tables** | Append-only `activity_logs` triggers (via `pms_core_audit_append_only.sql`) | `27` SQL files under `database/` | `database/pms_core_schema.sql` |
| **Payment DB (`payment_db`)** | **`97` tables** | **`43` triggers** | `118` SQL files under `modules/payment/database/migrations/` | `modules/payment/database/staging_payment_schema.sql` |
| **Combined Total** | **`110` tables** | **`43+` triggers** | **`145` SQL files** | Exact 110-table breakdown in `LEGACY_TO_NEW_DATA_MAPPING.md` |

---

## 3. Verified Monetary Data Types & Invariants (`Verified`)

- **Column Precision:** All active financial tables use exact `DECIMAL(10,2)` or `DECIMAL(12,2)` columns (`billing.total_amount`, `billing.discount_amount`, `billing.remaining_balance`, `billing_items.amount`, `billing_items.paid_amount`, `payments.amount`, `payment_allocations.allocated_amount`, `fee_breakdown_lines.amount`, `billing_adjustments.amount`, `student_credit_ledger.amount`, `cash_sales.total_amount`, `cash_sale_items.line_total`, `school_sales_daily_closings.*`, `bank_statement_rows.amount`, `payment_concern_workflows.claimed_amount`).
- **Application Arithmetic:** `PaymentMoney` & `LedgerMoney` enforce 64-bit integer centavos and explicitly reject PHP floats (`InvalidArgumentException`).
- **Time Zone Invariant:** Both Core (`config/database.php`) and Payment (`modules/payment/database/db_connect.php`) set `SET time_zone = '+08:00'` (`Asia/Manila`) on every connection.

---

## 4. Complete Verified Inventory of All `43` Payment Database Triggers (`Verified`)

| Domain / Table | Trigger Name(s) | Purpose |
|---|---|---|
| **Billing Header & Items (`4`)** | `before_billing_insert`, `before_billing_items_insert`, `before_billing_items_update`, `trg_billing_items_snapshot_immutable` | Compute initial `remaining_balance`, enforce `paid_amount <= amount` & item status, freeze immutable Fee Setup snapshot columns on `billing_items` |
| **Payment Allocations (`1`)** | `after_payment_allocations_insert` | Atomically increment `billing_items.paid_amount` inside Financial Core (`R6` exception) |
| **One-Time Fee Ledger (`3`)** | `trg_otfl_before_insert`, `trg_otfl_no_update`, `trg_otfl_no_delete` | Enforce once-per-student-lifetime One-Time fee immutability |
| **OR-03 Adjustments & Credit (`6`)** | `trg_billing_adjustments_no_update`, `trg_billing_adjustments_no_delete`, `trg_billing_alloc_reversals_no_update`, `trg_billing_alloc_reversals_no_delete`, `trg_student_credit_no_update`, `trg_student_credit_no_delete` | Guarantee append-only posted adjustments, allocation reversals, and `G-3` Student Credit Ledger |
| **Payment Posting & Selections (`7`)** | `trg_ppk_no_update`, `trg_ppk_no_delete`, `trg_pas_no_update`, `trg_pas_no_delete`, `trg_psi_before_insert`, `trg_psi_no_update`, `trg_psi_no_delete` | Enforce idempotent posting keys (`S0-2`) and immutable allocation selections |
| **Ready-to-Bill Audit (`4`)** | `trg_ready_events_no_update`, `trg_ready_events_no_delete`, `trg_ready_run_revisions_no_update`, `trg_ready_run_revisions_no_delete` | Preserve immutable OR-05 Bulk Billing submission snapshots and audit events |
| **School Sales Ledger & Closing (`6`)** | `trg_ss_inv_movements_no_update`, `trg_ss_inv_movements_no_delete`, `trg_ss_return_inspections_no_update`, `trg_ss_return_inspections_no_delete`, `trg_ss_closing_events_no_update`, `trg_ss_closing_events_no_delete` | Preserve immutable inventory movements, return inspection records, and daily closing history |
| **Payment Concerns Audit (`6`)** | `trg_pca_no_update`, `trg_pca_no_delete`, `trg_pcbma_no_update`, `trg_pcbma_no_delete`, `trg_pcte_no_update`, `trg_pcte_no_delete` | Append-only assignment history, bank match alerts, and concern timeline |
| **Bank Reconciliation Audit (`4`)** | `trg_brev_no_update`, `trg_brev_no_delete`, `trg_bsr_immutable_import_fields`, `trg_bsr_no_delete` | Prevent alteration or deletion of imported AUB CSV rows and reconciliation audit trail |
| **Outbox Delivery Log (`2`)** | `trg_sedl_no_update`, `trg_sedl_no_delete` | Append-only delivery and dead-letter audit history for `service_event_outbox` |

---

## 5. Key Database Findings & Risks

1. **No Binary Logging (`@@log_bin = 0`, `Verified`):** Point-in-time recovery (PITR) is unavailable on HostForge MariaDB. Single-transaction full dumps + restore verification are mandatory before any DDL or data migration.
2. **Cross-Owner Foreign Keys (`Verified`):** `15` legacy foreign keys span across ADR-001 target service boundaries (e.g., `cash_sales -> students`, `payment_concerns -> payments`, `billing_items -> fees`). Under `ADR-001` Rule 2, these remain intact during shared-DB operation and are replaced with immutable IDs + snapshots + contract checks only as each service achieves its physical data split.
3. **Production Live Data Profiling (`Unknown — Requires Read-Only Snapshot`):** Exact live row counts, historical blank payment statuses (`DQ-01`), unallocated balances, and legacy `fee_versions` orphan references in live production `payment_db` cannot be inspected from the local workspace and must be profiled against a read-only production dump during Phase 3 preflight.
4. **Privilege Hardening (`Verified Gap on Production`):** Production currently runs under a single privileged DB user (`ALL PRIVILEGES`). Stage C (`D-4`: `database/migrations/d4-least-privilege-db-users.sql`) must split Deploy/DDL credentials from DML-only runtime credentials, followed by per-service DB users during Phase 3+.
