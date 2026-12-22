---
title: Accounting Manager Portal — Stitch UI Visualization Prompts & Implementation Plan
date: 2026-12-21
status: ready-for-stitch
role: accounting_manager
branch: full-fcking-rebuild-deadline-before-january
tags:
  - sms2/phase-11a
  - sms2/stitch-prompts
  - sms2/accounting-manager
  - sms2/ui-ux
---

# Accounting Manager Portal — Stitch UI Prompts & Integration Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Once the project owner supplies the generated Stitch HTML/PNG outputs for each screen below, execute each integration task using `superpowers:executing-plans` + `superpowers:test-driven-development` + `superpowers:verification-before-completion`.

**Goal:** Visualize every remaining module of the **Accounting Manager Portal** in Google Stitch using one unified institutional design language, then port ONLY the page contents into SMS2's native PHP/Bootstrap 5/`--sms-*` palette without modifying any protected layout file (`includes/sidebar.php`, `header.php`, `footer.php`, `layout-*`, `config.php`, `authentication.php`, or `mis_admin/*`).

**Architecture:** All 5 screens below bind strictly to verified, existing SMS2 backend APIs and canonical RBAC permissions (`billing.bulk.view`, `billing.bulk.approve`, `billing.correction.view`, `billing.correction.approve`, `cashier.void.approve`, `report.view`, `report.export`, `ledger.view`, `ledger.export`, `payment_concern.view`). Zero new backend logic, zero invented permissions, zero floating-point PHP math, zero top inline alert banners.

**Tech Stack:** Google Stitch (visual design generation) → Native SMS2 PHP 8.2/8.4 + Bootstrap 5 + `--sms-*` CSS variables + Tabler Icons (`ti-*`) + `window.SMS2MoneyFormat` + `window.smsPopup`.

## Global Constraints (Apply to EVERY Stitch Prompt & Port)

- **Retain Native SMS2 Palette:** Institutional navy (`#1E3A8A` / `#1E40AF`), warm neutral off-white surface (`#F8FAFC`), crisp white cards (`#FFFFFF`), subtle borders (`#E2E8F0`), charcoal text (`#0F172A`), muted slate secondary text (`#64748B`). Semantic green/amber/red ONLY inside compact pills, `3px` KPI top borders, or modal/toast dialogs — NEVER as oversized top banners.
- **No Protected Layout Edits:** When porting Stitch output into SMS2, discard Stitch's sidebar, top navbar, Tailwind CDN, and demo switcher bar; port ONLY the `<main>` content components into SMS2's existing layout shell.
- **Exact Financial Precision:** Right-aligned tabular numerals (`tabular-nums`), Philippine Peso (`₱`), exact 2-decimal formatting (`SMS2MoneyFormat.formatDecimal`), zero PHP floats.
- **Zero Top Alert Banners & Zero Native `alert()`/`confirm()`:** All confirmations use `window.smsPopup.confirm()`; all feedback uses `window.smsPopup.notify()`.
- **Responsive Breakpoints:** Desktop (`1440px`), Laptop (`1200px`), Tablet (`768px`), Mobile (`390px` — stacked cards for dense tables, full-width stacked buttons/inputs, zero horizontal overflow).

---

## Ready-to-Copy Google Stitch Prompts (5 Screens)

> Paste the **Shared Style Anchor** at the top of each Stitch prompt (or keep them in the same Stitch project as Screen 1 `Financial Oversight` so Stitch inherits the exact visual theme).

### Shared Style Anchor (Keep Consistent With `Financial Oversight`)
```text
Design System & Brand:
- Product: Bestlink College of the Philippines — SMS2 Payment Management System (Accounting Manager Portal).
- Visual style: Clean, calm, high-trust institutional enterprise accounting software matching the existing "Financial Oversight" screen (Inter typeface, crisp white rounded cards with subtle 1px neutral borders and 3px top accent on KPI cards, institutional navy #1E3A8A primary actions, muted neutral surfaces #F8FAFC, tabular-nums for all ₱ PHP financial values).
- Strict rules: NO promotional hero banners, NO oversized top colored alert strips, NO generic Bootstrap clutter, NO emojis. Use clean line icons (Tabler/Material outline style).
- Include full Desktop (1440px) AND responsive Mobile (390px stacked card layout for tables) preview states.
```

---

### Stitch Prompt 1 — Bulk Billing Approvals (`OR-05` Maker-Checker Governance)
**Target SMS2 File:** `modules/payment/pages/accounting_manager/bulk-billing-approvals.php`
**Live API:** `modules/payment/api/accounting/ready-to-bill.php`

```text
Create a web application screen for "Bulk Billing Approvals (OR-05)" in the Accounting Manager Portal of Bestlink College of the Philippines SMS2 Payment Management System, matching the exact visual design system of our "Financial Oversight" screen (institutional navy #1E3A8A, clean off-white canvas, rounded white cards with subtle borders, Inter typography, tabular ₱ PHP amounts, NO top alert banners).

Role & Purpose:
- The Accounting Manager inspects Officer-submitted bulk student assessment runs (frozen snapshots) and either approves the entire run for posting or returns it (entire run or individual student assessment) with mandatory remarks. Maker-Checker prevents self-approval.

Required Layout & Sections (Top to Bottom):
1. Compact Page Header:
   - Left: Icon tile + title "Bulk Billing Approvals" + concise subtitle "Inspect frozen assessment snapshots, fee breakdowns, exclusions, and duplicates before approving or returning runs."
   - Right: Subtle "Back to Oversight" outline button + "Refresh Queue" button.

2. Summary Strip (4 compact KPI cards, 3px top accent, 4-col desktop / 2-col tablet / 1-col mobile):
   - Pending Review (e.g., 2 Runs · Submitted / Resubmitted)
   - Total Pending Amount (e.g., ₱ 3,420,500.00)
   - Approved Pending Posting (e.g., 1 Run)
   - Returned for Correction (e.g., 1 Run · Awaiting Officer)

3. Bulk Billing Queue Panel:
   - Panel header with title "Bulk Billing Approval Queue" + inline toolbar: Search input ("Search run #, term, or officer..."), Status dropdown ("Pending approval", "Returned for correction", "Approved / Posting Failed", "Posted", "Expired / Cancelled", "All runs").
   - Clean table (converts to stacked cards on mobile 390px):
     Columns: Run ID & Type (e.g. #42 · Supplemental badge if applicable), Academic Term (AY 2026-2027 · 1st Sem), Status & Revision pill (SUBMITTED · v2), Submitted By (Accounting Officer name), Included / Held students (142 / 3), Total Amount (right-aligned ₱), Expires (7-day calendar countdown date), Action ("Review" primary outline button).

4. Active Run Review Workspace Panel (shown when a run is selected — clean split/tabbed inspection area):
   - Header: "Bulk Billing Run #42 — SUBMITTED (v2)" + snapshot metadata (Submitted by, Expires timestamp, Snapshot SHA-256 short hash) + "Close Review" button.
   - 4 compact snapshot summary tiles: Total Assessed (₱), Included / Total Students, Held / Duplicates, Returned / Attention.
   - Clean Manager Decision Box (calm neutral card, NOT a loud banner):
     * Primary navy button: "Approve & Post Entire Run" (triggers confirmation dialog)
     * Mandatory Return Remarks input ("Specify correction required by Accounting Officer") + "Return Entire Run" outline danger button.
   - Tabbed Evidence Inspection (3 tabs with counts):
     * Tab 1: Fee Breakdown (Group, Fee Name, Behavior [Standard / One-Time], Students, Subtotal ₱)
     * Tab 2: Exclusions & Duplicates (two crisp tables: Held/Excluded Students with reason + Duplicate Detection Report with fee reference & reason)
     * Tab 3: Student Assessments (search input + status filter dropdown + table: Student Name & ID, Program / Year, Status pill + hold/return note, Assessed Amount ₱, Action "Return" button for individual Pending assessment).

5. Include a clean Confirmation Modal preview for "Approve & Post Bulk Billing Run #42" showing student count, total amount, and irreversible posting consequence.
```

---

### Stitch Prompt 2 — Collection & School Sales Reports (`report.view` / `report.export`)
**Target SMS2 File:** `modules/payment/pages/accounting/collection-reporting-integrated.php`
**Live Services:** `PaymentHistoryService` + `SchoolSalesDailyClosingService::salesAndReconciliationReport()` + `export-history.php`

```text
Create a web application screen for "Collection & School Sales Reports" in the Accounting Manager Portal of Bestlink College of the Philippines SMS2 Payment Management System, matching the exact visual design system of our "Financial Oversight" screen (institutional navy #1E3A8A, clean off-white canvas, rounded white cards with subtle borders, Inter typography, tabular ₱ PHP amounts, NO top alert banners).

Role & Purpose:
- Official financial reporting hub where the Accounting Manager filters verified academic collections, inspects individual transaction vouchers, exports Excel/PDF reports, and reviews the strictly separated Non-Academic School Sales & Cash Reconciliation report.

Required Layout & Sections (Top to Bottom):
1. Compact Page Header:
   - Left: Icon tile + title "Collection & Financial Reports" + subtitle "Review verified academic collections, reconciliation items, and separated School Sales reports."
   - Right: "Print / Save PDF" outline button + "Export Excel (XLSX)" primary navy button.

2. 4 KPI Summary Cards (3px top accent, 4-col desktop / 2-col tablet / 1-col mobile):
   - Total Collected Amount (₱ · Verified official collections)
   - Total Transactions (Count · All recorded transactions)
   - Successful Transactions (Count · Confirmed & posted payments)
   - For Reconciliation (Count · Pending, unrecorded, or not official — subtle red top accent)

3. Report Scope & Filter Criteria Card:
   - Compact 2-row grid: Date From, Date To, Academic Year, Semester, Payment Channel (Cash, QRPh, Bank), Transaction Status, Fee Category, Search input ("Student ID, Name, TXN, or OR...").
   - Footer bar: removable Active Filter chips on the left + "Reset Filters" & "Apply Filters" buttons on the right.

4. Posted & Ledger Collection Transactions Table Card:
   - Header with record count + segmented Payment Method tabs: All Transactions | Cashier Desk | PayMongo Online | Bank Transfer (with counts).
   - Clean data table (stacked cards on mobile 390px):
     Columns: Date & Time (PHT), TXN ID / OR #, Student ID & Name, Fee Category & Breakdown, Channel & Source, Amount (PHP, right-aligned), Status pill (Verified & Posted / Pending / For Reconciliation), Audit Action ("View Voucher" link button).
   - Clean Pagination footer (rows per page 10/25/50 + page switcher).
   - Include a right-side "Transaction Voucher" Slide-Over Drawer preview displaying Settlement Amount hero card, Student details, OR #, Fee allocation breakdown, Authorized Processor, Channel, and Verified timestamp.

5. Quick Fiscal Report Presets Row (4 compact clickable preset cards):
   - Daily Collection Summary, Monthly Collection Summary, Channel Breakdown Report, Pending Reconciliation List.

6. Strictly Separated Section at Bottom — "School Sales & Daily Cash Reconciliation Report (Non-Academic)":
   - Clearly badged "SCHOOL SALES ONLY — Excludes Academic Tuition & Fees".
   - Date range picker + Refresh button.
   - 3 compact summary metrics: Gross Cash Sales (₱), Approved Cash Refunds (₱), Net School Sales Cash (₱).
   - Compact Cash Discrepancies & Low-Stock Alerts summary table below.
```

---

### Stitch Prompt 3 — Payment History & Ledger (`ledger.view` / `ledger.export`)
**Target SMS2 File:** `modules/payment/pages/accounting/payment-history-ledger-system.php`
**Live Service:** `PaymentHistoryService` + `export-history.php`

```text
Create a web application screen for "Payment History & Ledger" in the Accounting Manager Portal of Bestlink College of the Philippines SMS2 Payment Management System, matching the exact visual design system of our "Financial Oversight" screen (institutional navy #1E3A8A, clean off-white canvas, rounded white cards, Inter typography, tabular ₱ PHP amounts, NO top alert banners).

Role & Purpose:
- Comprehensive immutable payment ledger explorer allowing the Accounting Manager to search student payment records, verify receipt numbers, inspect fee allocation breakdowns, and export a consistent read-only Excel snapshot.

Required Layout & Sections (Top to Bottom):
1. Compact Page Header:
   - Left: Icon tile + title "Payment History & Ledger" + subtitle "Search official payment records, verify receipts, and inspect student fee allocations."
   - Right: "Export Excel Snapshot" primary outline button (with subtle subtitle showing matching record count).

2. 4 KPI Stat Cards (3px top accent, 4-col desktop / 2-col tablet / 1-col mobile):
   - Verified Collections (₱ · Applied allocations under active filters)
   - Total Transactions (Count · Matching payment records)
   - Pending Transactions (Count · Awaiting verification, excluded from collections)
   - Today's Verified Collections (PHT) (₱)

3. Compact Search & Filter Toolbar Card:
   - Single-row desktop grid (stacks cleanly on mobile):
     * Search input with leading icon ("Student name, student no., OR #, or reference...")
     * Date Range (PHT) select (All dates, Today, This Week, This Month, This Year)
     * Payment Channel select
     * Transaction Status select
     * "Apply Filters" primary button + "Clear" outline button.
   - Active filter chips row below when filters are applied.

4. Ledger Table + Slide-Over Detail Drawer:
   - Sortable columns (Date/Time PHT, Receipt / Ref #, Student Name & ID, Transaction Type & Channel, Applied Amount ₱ right-aligned, Status badge, "Inspect" action).
   - Responsive Mobile 390px view converts each ledger row into a clean stacked transaction card.
   - Right-side "Ledger Allocation Detail" Drawer showing Student info, Receipt & Reference numbers, itemized Fee Allocation table (Tuition, Lab, Misc), Processing Fee (if online), Verification Actor & Timestamp, and "Print / View SOA" link.
```

---

### Stitch Prompt 4 — Maker-Checker Approval Modals (`OR-03`, `OR-04`, `SS-BR-11`)
**Target SMS2 Files:** `dashboard.php` modals + `billing-correction-approvals.js`, `cashier-void-approvals.js`, `school-sales-closing-workspace.js`

```text
Create a clean UI component showcase of the 3 "Accounting Manager Approval Modal Workspaces" triggered from the bottom Task Reminder cards of the "Financial Oversight" screen in Bestlink College of the Philippines SMS2 Payment Management System (institutional navy #1E3A8A, white modal surfaces, subtle borders, tabular ₱ PHP amounts, Inter typography, zero harsh banners).

Design all 3 modals consistently (extra-large responsive modal dialogs with scrollable body, clean header with code pill + close button, compact evidence table, and clean decision controls):

1. Modal A — Billing Correction Requests (OR-03):
   - Subtitle: "Review Officer-submitted posted financial corrections. Every decision requires documented remarks."
   - Columns: Request # & Source, Student Name & ID, Billing Item, Current Amount vs Requested Amount (showing exact Delta ₱ and subtle "Student Credit Transfer" badge if overpayment occurs), Officer Reason & Evidence Ref, Maker Name, Decision column (remarks input + "Approve & Post" primary navy button + "Reject" outline danger button).

2. Modal B — Cashier School Sale Void Requests (OR-04):
   - Subtitle: "Approve or reject full-line School Sale cash refund requests. The requesting Cashier executes the refund only after approval."
   - Columns: Request # & Original OR #, Student Name & ID, Requesting Cashier, School Item & Variant (Qty), Refund Total (₱ right-aligned), Cashier Reason, Manager Decision (optional approval note / mandatory rejection reason input + "Approve" button + "Reject" outline danger button).

3. Modal C — Escalated School Sales Cash Discrepancies (SS-BR-11):
   - Subtitle: "Resolve Officer-escalated daily cash closing variances with mandatory documented remarks."
   - Columns: Closing # & Business Date, Expected Cash (₱), Actual Counted Cash (₱), Variance (₱ highlighted in muted red), Accounting Officer Escalation Notes, Manager Resolution (mandatory remarks input + "Resolve & Log" primary button).

Also show one clean Confirmation Dialog overlay ("Approve & Post Billing Correction #14") communicating the exact financial impact and Cancel / Confirm buttons, plus a subtle Empty State ("All caught up — no pending items awaiting Manager decision").
```

---

### Stitch Prompt 5 — Payment Concerns Oversight (Read-Only Manager View)
**Target SMS2 File:** `modules/payment/pages/accounting/payment-concern-portal.php` (read-only rendering branch when role is `accounting_manager` — zero mutation controls!)

```text
Create a web application screen for "Payment Concerns — Read-Only Oversight" as seen by the Accounting Manager in Bestlink College of the Philippines SMS2 Payment Management System, matching the exact visual design system of our "Financial Oversight" screen (institutional navy #1E3A8A, clean off-white canvas, rounded white cards, Inter typography, tabular ₱ PHP amounts, NO top alert banners).

CRITICAL RBAC CONSTRAINT:
- The Accounting Manager has STRICTLY READ-ONLY visibility here (payment_concern.view only).
- DO NOT show Officer "Set Available / Set Busy" toggles, DO NOT show "Run OCR", "Approve", "Reject", or "Resolve" mutation buttons!

Required Layout & Sections:
1. Compact Page Header:
   - Left: Icon tile + title "Payment Concerns Oversight" + subtle neutral pill "Read-Only Visibility" + subtitle "Monitor active student payment investigations, SLA timers, and assigned Accounting Officers."
   - Right: Live search input ("Search student, HelloMoney ref, or concern #") + Status filter dropdown (All, Submitted, Waiting for Bank Verification, Waiting for Student, Needs Manual Verification, Resolved, Rejected) + "Refresh" button.

2. 4 Compact SLA & Queue KPI Cards (3px top accent):
   - Open Concerns (Count)
   - Waiting for Bank Verification (Count · SLA Paused)
   - Needs Manual Verification (Count · Attention)
   - Overdue (> 3 Business Days SLA) (Count · subtle red accent)

3. Concerns Monitoring Table (converts to stacked cards on mobile 390px):
   - Columns: Concern #, Student Name & ID, Category & Claimed Amount (₱), HelloMoney Ref (distinct from AUB Bank Ref), Assigned Officer, SLA Status pill (On Track / Paused / Overdue), Workflow Status pill, Action ("Inspect Read-Only" button).

4. Right-Side "Concern Investigation Summary (Read-Only)" Drawer:
   - Shows Student Claimed Info, OCR Supporting Evidence (badged "Supporting Evidence Only"), Linked AUB Bank Transaction (if matched), SLA Timeline & Audit Trail — strictly read-only with zero edit/decision buttons.
```

---

## Integration Plan (Executed After Owner Supplies Stitch Outputs)

### Task 1: Port Stitch Screen 1 (`Bulk Billing Approvals`)
**Files:**
- Modify: `modules/payment/pages/accounting_manager/bulk-billing-approvals.php`
- Modify: `modules/payment/assets/css/accounting-admin-dashboard.css`
- Test: `tests/phase11a-accounting-manager-ui-regression.php`
- [ ] **Step 1:** Inspect Stitch HTML/PNG output and strip Stitch shell (sidebar/topbar/Tailwind/demo bar).
- [ ] **Step 2:** Write failing TDD assertions in `tests/phase11a-accounting-manager-ui-regression.php` for the new KPI strip, queue layout, tabbed review workspace, and mobile cards.
- [ ] **Step 3:** Run test (RED), port content using native `--sms-*` CSS variables and existing `ready-to-bill.php` API calls, re-run full CI gate (GREEN).

### Task 2: Port Stitch Screen 2 (`Collection & School Sales Reports`)
**Files:**
- Modify: `modules/payment/pages/accounting/collection-reporting-integrated.php`
- Test: `tests/phase11a-accounting-manager-ui-regression.php`
- [ ] **Step 1:** Preserve `PaymentHistoryService`, `SchoolSalesDailyClosingService`, and `export-history.php` contracts 100%.
- [ ] **Step 2:** Write failing TDD assertions (RED), port Stitch visual layout into native CSS/HTML, verify responsive mobile cards + zero banners + `29/29` CI gate (GREEN).

### Task 3: Port Stitch Screen 3 (`Payment History & Ledger`)
**Files:**
- Modify: `modules/payment/pages/accounting/payment-history-ledger-system.php`
- Test: `tests/phase11a-accounting-manager-ui-regression.php`
- [ ] **Step 1:** Preserve `PaymentHistoryService` & `SimpleXlsxWriter` snapshot export 100% (including Cashier walk-in history compatibility mode!).
- [ ] **Step 2:** TDD RED → port Stitch toolbar/cards/responsive ledger → verify full CI gate (GREEN).

### Task 4: Port Stitch Screen 4 (`Maker-Checker Approval Modals`)
**Files:**
- Modify: `modules/payment/pages/accounting_manager/dashboard.php`
- Modify: `modules/payment/assets/js/billing-correction-approvals.js`
- Modify: `modules/payment/assets/js/cashier-void-approvals.js`
- Modify: `modules/payment/assets/js/school-sales-closing-workspace.js`
- Test: `tests/phase11a-accounting-manager-ui-regression.php`
- [ ] **Step 1:** TDD RED → align all 3 approval modals & empty/confirm states to Stitch Screen 4 → verify zero raw `alert()`/`confirm()` + full CI gate (GREEN).

### Task 5: Port Stitch Screen 5 (`Payment Concerns Read-Only Oversight`)
**Files:**
- Modify: `modules/payment/pages/accounting/payment-concern-portal.php` (role-gated read-only branch for `accounting_manager` without breaking `accounting_officer` mutation controls!)
- Test: `tests/phase11a-accounting-manager-ui-regression.php`
- [ ] **Step 1:** Verify `accounting_manager` never sees Officer availability buttons or decision buttons (RBAC server-side + UI hiding).
- [ ] **Step 2:** TDD RED → port read-only oversight cards/drawer → verify full CI gate (`29/29 PASS`) + commit & push to `full-fcking-rebuild-deadline-before-january`.
