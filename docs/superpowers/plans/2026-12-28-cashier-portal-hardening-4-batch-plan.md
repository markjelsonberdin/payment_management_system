# Cashier Portal Hardening & Smart Automation — 4-Batch Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use `superpowers:subagent-driven-development` to implement this plan batch-by-batch on stacked feature branches with a fresh implementer + independent task reviewer per batch and a Final Whole-Branch Adversarial Review (`pro` model).

**Goal:** Remediate all P0/P1 Cashier Portal audit findings and deliver 6 zero-new-table, exact-centavo Cashier automations across 4 independently verifiable batches.

**Architecture:** Stacked feature branches from `main` (`fd720118`): Batch 1 (OR-04 void deduction, Daily Closing IDOR, `confirmText` fix, zero-float cleanup, A6), Batch 2 (authoritative OR-03 CREDIT+DEBIT & G-3 balance sync, `stage_f_cashier_debit_trigger.sql`, multi-term lookup, A2/A3), Batch 3 (School Sales live stock sync, SKU Enter-to-Add, Return Inspection enum + picker, Daily Closing denomination counter, A1/A2/A4/A5), Batch 4 (Cashier Dashboard net-of-voids + quick actions + full cross-portal E2E regression).

**Tech Stack:** PHP 8.2 (strict types, `PaymentMoney`/`LedgerMoney`), MariaDB 11.8.8, Vanilla ES6 JS (`SMS2MoneyFormat` BigInt centavos, `smsPopup`), Bootstrap 5 + Tabler Icons (`ti ti-*`).

**Spec:** `docs/superpowers/specs/2026-12-28-cashier-portal-hardening-and-automation-design.md`

## Global Constraints

- Protected files UNTOUCHED: `includes/sidebar.php`, `includes/header.php`, `includes/footer.php`, `includes/authentication.php`, `includes/scripts.php`, `includes/layout-start.php`, `includes/layout-end.php`, `config/config.php`, `modules/payment/pages/mis_admin/*`.
- Zero new DB tables; only `database/migrations/stage_f_cashier_debit_trigger.sql` (+ sync to `staging_payment_schema.sql`) for `before_billing_items_update`.
- Zero `(float)` / `floatval()` in touched Cashier PHP files; zero `parseFloat` / `Number(` / `.toFixed(` in `payment-collection.js` and money calculators.
- Preserve 100% of assertions in `tests/phase11d-cashier-ui-regression.php`, `tests/payment-cashier-ledger-no-float-regression.php`, `tests/phase9-school-sales-service-mariadb-regression.php`, `tests/phase13c-student-credit-workflow-mariadb-regression.php`, and `tests/billing-published-schedule-writer-mariadb-regression.php`.
- MariaDB 11.8.8 Unified CI Gate (`scripts/run-phase-gate.php --with-mariadb`) must pass 100% with 0 skipped, 0 failed after every batch, shutting down `mysqld.exe` in `finally`.

---

### Batch 1 (`feat/cashier-batch-1-voids-recon-security`): P0 Void Deductions, Daily Closing IDOR, `confirmText` Fix, Zero-Float Cleanup & Void-Stamped Receipts (A6)

**Files:**
- Modify: `modules/payment/api/cashier-dashboard-data.php`
- Modify: `modules/payment/pages/cashier/walk-in-transaction-history.php`
- Modify: `modules/payment/includes/CashierHistoryExportService.php`
- Modify: `modules/payment/includes/SimpleXlsxWriter.php`
- Modify: `modules/payment/pages/cashier/print-receipt.php`
- Modify: `modules/payment/api/cashier/school-sales-daily-closing.php`
- Modify: `modules/payment/includes/SchoolSalesDailyClosingService.php`
- Modify: `modules/payment/includes/CashierSaleVoidService.php`
- Modify: `modules/payment/includes/PaymentNotificationService.php`
- Modify: `modules/payment/pages/cashier/payment-collection-portal.php`
- Modify: `modules/payment/assets/js/cashier-credit-refunds.js`
- Modify: `modules/payment/assets/js/manager-student-credits.js`
- Create: `tests/phase17a-cashier-batch1-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php`

**Target Gate:** 49 PASSED, 0 SKIPPED, 0 FAILED.

---

### Batch 2 (`feat/cashier-batch-2-authoritative-billing-sync`): Authoritative OR-03 (CREDIT + DEBIT) & G-3 Real-Time Balance Sync, Multi-Term Lookup & Academic Counter Automations (A2, A3)

**Files:**
- Create: `database/migrations/stage_f_cashier_debit_trigger.sql`
- Modify: `modules/payment/database/staging_payment_schema.sql`
- Modify: `modules/payment/includes/PaymentAllocationService.php`
- Modify: `modules/payment/includes/ledger/InProcessPaymentLedger.php`
- Modify: `modules/payment/api/fetch_collection_billing.php`
- Modify: `modules/payment/api/cashier-student-search.php`
- Modify: `modules/payment/pages/cashier/payment-collection-portal.php`
- Modify: `modules/payment/assets/js/payment-collection.js`
- Modify: `modules/payment/assets/js/payment-search.js`
- Create: `tests/phase17b-cashier-batch2-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php`

**Target Gate:** 50 PASSED, 0 SKIPPED, 0 FAILED.

---

### Batch 3 (`feat/cashier-batch-3-school-sales-automation`): School Sales Live Stock Sync, Barcode/SKU Enter-to-Add, Quick Tender, Return Inspection Fix + Picker & Live Daily Closing Denomination Counter (A1, A2, A4, A5)

**Files:**
- Modify: `modules/payment/includes/CashierSchoolSalesCatalogService.php`
- Modify: `modules/payment/pages/cashier/school-items-panel.php`
- Modify: `modules/payment/assets/js/school-sales-closing-workspace.js`
- Modify: `modules/payment/api/cashier/school-sale-voids.php`
- Create: `tests/phase17c-cashier-batch3-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php`

**Target Gate:** 51 PASSED, 0 SKIPPED, 0 FAILED.

---

### Batch 4 (`feat/cashier-batch-4-dashboard-ux-polish`): Cashier Dashboard Net-of-Voids & Quick Actions, Zero-Float Polish & Cross-Portal E2E Regression

**Files:**
- Modify: `modules/payment/pages/cashier/dashboard.php`
- Create: `tests/phase17d-cashier-batch4-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php`

**Target Gate:** 52 PASSED, 0 SKIPPED, 0 FAILED + `billing-published-schedule-writer-mariadb-regression.php` 172/172 PASS.
