# PHASE 0 — Frontend Audit

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Audit Date:** 2026-12-21  
**Audit Scope:** Read-only inspection of frontend framework, styling stack, UI components, role-scoped navigation, page inventory, JS API communication, and UI/UX compliance.

---

## 1. Verified Frontend Technology Stack (`Verified`)

| Layer | Technology / Version | Delivery Mechanism | Status |
|---|---|---|---|
| **Rendering Model** | Server-Rendered PHP 8.4 views + Progressive Enhancement Vanilla ES6 JavaScript | Direct Apache/PHP execution | **Verified — Retain** |
| **CSS Framework** | **Bootstrap v5.3.3** (`assets/vendor/bootstrap/bootstrap.min.css`) | Local vendor bundle (CSP-safe, offline-safe) | **Verified — Retain** |
| **Charting Library** | **Chart.js v4.4.3** (`assets/vendor/chartjs/chart.umd.min.js`) | Local vendor bundle (opt-in via `$loadChartJs`) | **Verified — Retain** |
| **Typography** | **Inter** (`assets/vendor/fonts/inter.css`) | Local font files | **Verified — Retain** |
| **Iconography** | **Tabler Icons 3.50.0** (primary UI icons) + FontAwesome (legacy sidebar icons) | Tabler SRI CDN + local FontAwesome | **Verified — Standardize on Tabler** |
| **Shared UI Kit** | `pms-ui` (`assets/css/pms-ui.css`, `assets/js/pms-ui.js`, `includes/ui-components.php`) | Shared shell loaded in `includes/header.php` | **Verified — Retain & Extend** |
| **Dialogs & Notices** | `sms-popup` (`assets/css/sms-popup.css`, `assets/js/sms-popup.js`) | Mandatory modal/toast system (`smsPopup.notify`, `confirm`, `details`) | **Verified — Mandatory Standard** |
| **Money Formatting** | `modules/payment/assets/js/money-format.js` (`SMS2MoneyFormat`) | Decimal-safe string formatting (no JS binary float rounding drift) | **Verified — Retain** |

**No SPA Framework Present (`Verified`):** There is no React, Vue, Angular, or build-step bundler (`webpack`/`vite`). Retaining this zero-build PHP + Bootstrap 5 + Vanilla ES6 JS stack aligns 100% with the owner's *"Existing Frontend Stack"* constraint and HostForge's `php:8.4-apache-bookworm` container.

---

## 2. Complete Payment Frontend Page Inventory (`30` Pages — `Verified`)

### A. Accounting Admin (`accounting_admin` — 4 pages)
- `modules/payment/pages/accounting_admin/dashboard.php` — Fee Setup & Term Readiness dashboard (live MariaDB, Production MIS Admin card/KPI style)
- `modules/payment/pages/accounting/fee-setup-configuration.php` — Fee Setup v2 tabbed workspace (Academic Terms, Fee Catalogue, Fee Schedule; gated by `PAYMENT_FEE_SETUP_TABS_ENABLED`)
- `modules/payment/pages/accounting_admin/school-sales-catalog.php` — School Sales Categories, Catalog, Pricing & Inventory Movement Ledger
- `modules/payment/pages/accounting_admin/payment-fee-policy.php` — Online Payment convenience fee responsibility policy (`absorb_by_school` vs `pass_to_student`)
- *(Legacy wrapper: `modules/payment/pages/accounting/fee-setup.php`)*

### B. Accounting Manager (`accounting_manager` — 2 dedicated + 3 shared read-only views)
- `modules/payment/pages/accounting_manager/dashboard.php` — Full Financial Insights (6 KPIs, Collection Movement Digital/Cash bar chart, Payment Methods & School Sales donuts) + 4 Maker-Checker queues (OR-05 Bulk Billing, OR-04 Cashier Voids, OR-03 Billing Corrections, SS-BR-11 Escalated Cash Discrepancies)
- `modules/payment/pages/accounting_manager/bulk-billing-approvals.php` — Dedicated OR-05 Bulk Billing Manager review/approval queue
- Shared read-only oversight routes: `collection-reporting-analytics.php` (`collection-reporting-integrated.php`), `payment-history-ledger-system.php`, `payment-concern-portal.php` (read-only)

### C. Accounting Officer (`accounting_officer` — 8 pages)
- `modules/payment/pages/accounting/dashboard.php` → `dashboard-integrated.php` — Billing & Payment Operations dashboard (live KPIs, 7-day stacked bar chart, outcomes donut, bulk billing queue, actor-scoped `PaymentMoney` summary)
- `modules/payment/pages/accounting/student-billing-invoicing.php` — Canonical Ready-to-Bill & Individual/Bulk Billing workspace
- `modules/payment/pages/accounting/payment-concern-portal.php` — Split Payment Concern Review Workspace (Staff Availability toggle, Manual Scan Only OCR, `Apply to Billing` vs Option A OR-03 Correction Modal)
- `modules/payment/pages/accounting/bank-reconciliation.php` — AUB CSV import, candidate review, exceptions, 1-to-many concern linkage, completion/reopen
- `modules/payment/pages/accounting/payment-history-ledger-system.php` — Official payment ledger & history with pagination
- `modules/payment/pages/accounting/collection-reporting-analytics.php` / `collection-reporting-integrated.php` — Collection, As-Of, and Separated School Sales & Daily Closing Verification reports
- `modules/payment/pages/accounting/view-soa.php` — Statement of Account view

### D. Cashier (`cashier` — 7 pages)
- `modules/payment/pages/cashier/dashboard.php` — Walk-in & School Sales Cashier dashboard (period controls, charts, quick student lookup)
- `modules/payment/pages/cashier/payment-collection-portal.php` — Walk-in academic fee collection & Cash-Only School Sales checkout (`school-sales.php`, `school-items-panel.php`)
- `modules/payment/pages/cashier/walk-in-transaction-history.php` — Cashier transaction history & Daily Cash Closing / Damage / Physical Return Inspection workspace
- `modules/payment/pages/cashier/school-sale-void-requests.php` — OR-04 Cashier void request submission & post-approval cash refund execution
- `modules/payment/pages/cashier/print-receipt.php` — Official Receipt rendering (single first-render accounting)

### E. MIS Admin (`mis_admin` — 7 pages)
- `modules/payment/pages/mis_admin/dashboard.php` & `overview.php` — Technical health, 4-role personnel counts, Integration Health (PayMongo + OCR), Recent Security Events
- `modules/payment/pages/mis_admin/payment-user-management.php` — Scoped staff account CRUD (5 roles incl. `accounting_manager`)
- `modules/payment/pages/mis_admin/roles-permissions.php` — Permission matrix administration
- `modules/payment/pages/mis_admin/online-payment-integration.php` — PayMongo QR Ph credential & webhook configuration
- `modules/payment/pages/mis_admin/google-ocr-integration.php` — Google Cloud Vision OCR technical setup & manual test diagnostics
- `modules/payment/pages/mis_admin/security-monitoring.php` — Security monitoring, lockouts, anonymous attempts, and paginated audit repository

---

## 3. UI/UX & Component Audit Findings

| Area | Current State | Classification | Phase 11 Clean Rebuild Action |
|---|---|---|---|
| **Color Palette & Visual Language** | Preserves official SMS2 institutional palette (`--sms-primary` `#17477f` / `#1e3a8a`), aligned to Production MIS Admin rounded-card header & `3px` top-accent KPI cards via `assets/css/pms-master-design-system.css` | **Verified** | Keep exact SMS2 institutional palette & Production MIS Admin visual grammar; use semantic blue/green/red intentionally inside dialogs, reminders, and status pills. |
| **No Top Inline Banners (`CLAUDE.md §14`)** | Inline alert banners removed from MIS Admin, Accounting Admin, Accounting Manager, and Accounting Officer dashboards (`995bb2fc`); `smsPopup` modal/toast kit enforced | **Verified (Dashboards) / Partial (Older Sub-pages)** | Audit remaining legacy sub-pages (`cashier/payment-collection-portal.php`, `student-billing-invoicing.php`, `account/module-security.php`) to replace any remaining top inline alert divs with `smsPopup.notify()`. |
| **Icon Consistency** | Sidebar (`includes/sidebar.php` + `nav-icons.php`) uses FontAwesome (`fas fa-*`), while Payment pages use Tabler Icons (`ti ti-*`) | **Verified Discrepancy** | Standardize all Payment navigation and UI controls onto Tabler Icons (`ti ti-*`) for uniform stroke weight. |
| **API Client Layer** | Each JS module currently issues standalone `fetch()` calls with duplicated CSRF header, JSON parsing, and error handling | **Verified Gap** | Introduce a single shared `assets/js/pms-api-client.js` handling CSRF tokens, `X-Correlation-Id`, `401/403/429` interception, and automatic `smsPopup.notify()` error presentation. |
| **CSS Proliferation** | `16` CSS files under `modules/payment/assets/css/` + `13` under `assets/css/` with overlapping overrides | **Verified Technical Debt** | Consolidate into a clean 3-layer CSS architecture: `tokens.css` -> `components.css` -> per-module layout sheets. |
| **CSP `'unsafe-inline'`** | Some older PHP views still contain inline `<script>` bootstrap blocks (e.g., `cashier/dashboard.php`, `mis_admin/dashboard.php`) | **Verified Gap** | Move inline scripts into external versioned `.js` files with `data-*` attributes so strict CSP without `'unsafe-inline'` can be enabled. |
| **Role-Scoped Sidebar RBAC** | Hardened in `includes/sidebar.php` (`$paymentAllowedGroupsByRole` + `$renderedSlugs` dedup + double permission check) | **Verified** | Preserve strict server-side menu projection per role in the clean Web BFF. |
