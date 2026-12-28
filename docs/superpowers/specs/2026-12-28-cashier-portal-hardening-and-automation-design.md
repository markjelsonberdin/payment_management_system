# Cashier Portal Hardening & Smart Automation — Technical Specification

**Date:** 2026-12-28
**Base Branch:** `main` (`fd720118`)
**Scope:** Cashier Portal end-to-end financial integrity, RBAC/IDOR security, real-time cross-portal synchronization (Fee Setup -> Billing -> Cashier -> Student Balance; Accounting Admin School Item Configuration -> Cashier School Sales POS -> Manager Reporting & Daily Closing), and 6 audit-safe Cashier automations.

## 1. Global Constraints (Binding)

1. **Protected files untouched:** NEVER modify `includes/sidebar.php`, `includes/header.php`, `includes/footer.php`, `includes/authentication.php`, `includes/scripts.php`, `includes/layout-start.php`, `includes/layout-end.php`, `config/config.php`, or `modules/payment/pages/mis_admin/*`.
2. **Zero new DB tables & zero destructive DDL:** Only one additive, idempotent trigger update (`database/migrations/stage_f_cashier_debit_trigger.sql`, mirrored into `modules/payment/database/staging_payment_schema.sql`) on `before_billing_items_update` to support Manager-approved OR-03 DEBIT collections while preserving immutable `billing_items` snapshots and blocking overpayments.
3. **Zero PHP/JS floating-point money math:** Exact integer centavos via `PaymentMoney` / `LedgerMoney` in PHP and `SMS2MoneyFormat` (`BigInt` centavos) in JS. Zero `(float)`, `floatval()`, `parseFloat()`, `Number()`, or `.toFixed()` on Cashier monetary calculations (100% compatible with `tests/payment-cashier-ledger-no-float-regression.php` and `tests/phase11d-cashier-ui-regression.php`).
4. **UI & Popup Parity:** Zero `bg-white`, `bg-light`, `text-dark`, `btn-light`, `table-light`, `text-bg-light`, `alert alert-*`, FontAwesome (`fas `/`fa-`), Tailwind/Material Symbols CDNs, or raw `alert()`/`confirm()`/`prompt()`. Use canonical `smsPopup.notify({ type, title, message })` and `smsPopup.confirm({ ..., actionLabel: ... })` (never `confirmText:`).
5. **Approved Domain Policies:**
   - **G-3 Credit Refund Payout:** Any on-duty Cashier (except the Accounting Manager who approved the request — Maker-Checker preserved) may execute a Manager-approved `CREDIT_REFUND` cash disbursement for smooth shift handoff.
   - **OR-03 Full Authoritative Sync:** Both downward (`OR-03 CREDIT`, `G-3 CREDIT_APPLICATION`) and upward (`OR-03 DEBIT`) posted adjustments are real-time synchronized and enforced at the Cashier Counter via `StudentBalanceReadModelService` + `PaymentAllocationService`.
   - **Feature Flags:** `CashierSaleVoidService::enabled()` calls `paymentEnsureModuleEnvLoaded()` before reading `getenv('PAYMENT_SCHOOL_SALES_VOID_ENABLED')`, preserving fail-closed explicit env configuration.
   - **Zero Scholarship / Discount Forms:** Preserve historical `billing.discount_amount` read-only math where required by `StudentBalanceReadModelService`; never add discount/scholarship UI.
   - **Never commit `docs/qa/*`** and **never push directly to `origin/main`**.

## 2. Remediated Audit Findings

- **P0-1 (OR-04 Void Deduction Across All Cashier Surfaces):** Deduct executed `cashier_sale_voids` (`status = 'Completed'`) / `cash_sale_line_reversals` in `api/cashier-dashboard-data.php`, `pages/cashier/walk-in-transaction-history.php`, `includes/CashierHistoryExportService.php`, `pages/cashier/print-receipt.php`, and `pages/cashier/payment-collection-portal.php` ("My Recent School Sales") so every Cashier surface reconciles to the exact centavo with `AccountingReportingPageService` and `SchoolSalesDailyClosingService`.
- **P0-2 (Return Inspection 422 Enum Mismatch):** Fix `NON_RESELLABLE` -> `DAMAGED_NON_RESELLABLE` in `pages/cashier/school-items-panel.php:235` and `assets/js/school-sales-closing-workspace.js:190`.
- **P0-3 (Daily Closing Read IDOR):** Scope `GET action=list` and `GET action=detail` in `api/cashier/school-sales-daily-closing.php` + `includes/SchoolSalesDailyClosingService.php` to `cashier_user_id = $actorId` for Cashiers lacking oversight permissions (`payment.reconciliation.view`, `payment.reconciliation.process`, `payment.school_sales.manage`), returning `403 CLOSING_OWNER_MISMATCH` on cross-cashier detail access.
- **P0-4 (`smsPopup.confirm` `"undefined"` Button Bug):** Replace `confirmText:` with `actionLabel:` in `assets/js/cashier-credit-refunds.js:187,248` and `assets/js/manager-student-credits.js:41`.
- **P0-5 (Authoritative OR-03 CREDIT + DEBIT & G-3 Balance Sync):** Wire `fetch_collection_billing.php`, `PaymentAllocationService`, `InProcessPaymentLedger`, and `before_billing_items_update` trigger to `StudentBalanceReadModelService` so Cashier sees and enforces exact adjusted balances (blocking over-collection on CREDIT/G-3 and allowing full collection on DEBIT) and immediately updates `billing.remaining_balance` & `billing_status`.
- **P0-6 (Remaining Cashier Float Casts):** Remove `(float)` casts / float `number_format()` on money across `payment-collection-portal.php:58,60`, `PaymentNotificationService.php:40`, `cashier-dashboard-data.php`, `CashierSchoolSalesCatalogService.php:206`, `print-receipt.php:65`, `school-items-panel.php:126,153`, and `walk-in-transaction-history.php:237,268`.
- **P1-1 (Zero Live Stock Visibility in School Sales POS):** Join `school_sales_inventory` in `CashierSchoolSalesCatalogService::itemsByIds()`, expose `available_qty`, `low_stock_threshold`, `stock_status`, cap qty inputs, and auto-disable `OUT_OF_STOCK` variants.
- **P1-2 (Single-Billing `LIMIT 1` Blindness):** Return all unpaid/partial billings (`unpaid_billings[]`) with term status badges (`OPEN`/`CLOSED`/`UPCOMING`) in `fetch_collection_billing.php` and support `?billing_id=` selection.
- **P1-3 (Silent Failure on Student Name Search):** Allow `cashier-student-search.php` for `payment.collection` OR `payment.cashier_dashboard`, and add name/partial-ID autocomplete + explicit not-found feedback on `payment-collection-portal.php`.
- **P1-4 (Enrollment Priority Mislabeling & B2-4 Preview):** Fix `#reviewContext` label to `"Enrollment Priority"` when `ENROLLMENT_PRIORITY` is active and show real-time enrollment minimum (`₱1,000.00` or exact remaining scope).
- **P1-5 (Stale Open Shift Expected Cash & Report Key Mismatch):** Compute live `expected_cash` (`Opening + Live Sales - Approved Voids`) for `OPEN` shifts in `SchoolSalesDailyClosingService` and fix `school-sales-closing-workspace.js:228-235` to read canonical `d.summary`.
- **P1-6 (`.env` Load-Order Bug):** Call `paymentEnsureModuleEnvLoaded()` inside `CashierSaleVoidService::enabled()`.

## 3. Six Audit-Safe Cashier Automations

- **A1:** Real-Time Admin Price + Live Stock Sync (`In Stock`/`Low Stock`/`Out of Stock` badges, dynamic `max`, OOS auto-disable) + SKU/Barcode `Enter`-to-Add (`+1`) in School Sales POS.
- **A2:** Quick-Denomination Cash Tender (`Exact`, `+₱100`, `+₱200`, `+₱500`, `+₱1,000`, `Clear`) + Exact-Centavo Auto-Change on both Academic Counter and School Sales POS.
- **A3:** Student Name Autocomplete + Multi-Term Billing Switcher + Real-Time Allocation Waterfall Preview (`Paid` vs `Partial` per item in pure `BigInt` centavos) + One-Click `Fill Enrollment Minimum` / `Pay Full Balance`.
- **A4:** Live Pre-Computed Daily Closing Expected Cash (`Opening + Sales - Approved Voids`) + Collapsible Cash Drawer Denomination Counter (`₱1,000` down to `₱0.25`) with automatic Variance calculation and required-remarks highlighting.
- **A5:** Auto-Populated Return Inspection Picker (`api/cashier/school-sale-voids.php?action=uninspected_returns`, scoped to actor Cashier) auto-filling `void_id`, `variant_id`, and `quantity`.
- **A6:** Void/Refund-Stamped Official Receipt (`print-receipt.php`) with per-line refund details, Net Total, and quick non-print `"Return to Counter"` toolbar action.
