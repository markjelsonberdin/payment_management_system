# Cross-Portal Staff UI/UX Polish, Process-First Ordering, Validation & Global Button System — Implementation Plan

> **Classification (Brainstorming):** **Architectural (Multi-Portal UI/UX + Targeted Backend Toggle)** — spans 4 staff portals (`Accounting Admin`, `Accounting Manager`, `Accounting Officer`, `Cashier`), shared PMS button/hover/back-button CSS in both Light & Dark Mode, process-first tab & workflow hierarchy, client-side Required/Optional form validation, and a targeted 1-line backend extension enabling Accounting Officers to unselect `Available`/`Busy` back to `Offline`.
>
> **For agentic workers (post-approval):** Execute via `superpowers:subagent-driven-development` (recommended) or `superpowers:executing-plans` in **4 independently testable batches** on a feature branch stacked on top of `feat/student-api-batch-3-portal-webhooks-docs` (`227fbb6d`) so both Student Portal Phase 1 API and these UI/UX upgrades merge & auto-deploy to `origin/main` together.

---

## Goal Description

Elevate usability, visual clarity, workflow intuition, and UI polish across all 4 active staff portals (**Accounting Admin**, **Accounting Manager**, **Accounting Officer**, **Cashier**) based on 15 live production screenshots — without breaking any existing business rules, financial calculations, RBAC guards, or database schemas:

1. **Process-First Workflow Hierarchy:** Always display setup steps in real-world execution order — **Step 1: Academic Terms → Step 2: Fee Catalogue → Step 3: Fee Schedule** (Fee Setup), and **Step 1: Product Categories → Step 2: Items & Pricing → Step 3: Inventory & Stock** (School Item Configuration).
2. **Cards, Validation & Plain-English Clarity:** Put Fee Catalogue groups into structured cards; add explicit **Required (`*`)** vs **Optional** field labels and live client-side validation across Fee Setup & School Item Configuration; replace internal jargon (`SS-BR-01`, `SS-BR-06`, `SS-BR-11/12`, cryptic KPI subtitles) with immediately understandable finance language.
3. **Layout, Spacing & Alignment Fixes:** Eliminate stacked date pickers (School Sales Report), 3-row stacked filter headers (Manager Payment Concerns Oversight & Officer Payment Concern Review), cluttered dashboard sub-strip text & giant blank column void (Accounting Officer Dashboard), and awkward card/button placement (Cashier Portal).
4. **Officer Duty Status Unselect (`Available` / `Busy` → `Offline`):** Allow Accounting Officers to click their active availability status to unselect it back to `Offline` (backed by `PaymentConcernAvailabilityService::setOwnStatus()`).
5. **Global Tabler Icons (`ti ti-*`), Hover Effects & Back Buttons:** Add consistent Tabler icons to every action, filter, modal, and back button across all 4 staff portals, and establish crisp Light + Dark Mode hover/active/focus states for all button variants (especially `.btn-outline-secondary`, `.btn-outline-primary`, and Back buttons).

---

## Global Constraints (Binding Across All 4 Batches)

- **Branching Strategy:** Branch `feat/ui-ux-cross-portal-polish` off `feat/student-api-batch-3-portal-webhooks-docs` (`227fbb6d`) — do **NOT** merge or push to `origin/main` until all 4 batches pass full review and user gives explicit merge/push approval.
- **Protected Files (UNTOUCHED):** NEVER edit `includes/*`, `config/config.php`, `modules/payment/pages/mis_admin/*`, `modules/student-portal/*`, or stage `docs/qa/*`.
- **Zero SQL Migrations & Zero Float Math:** Zero DDL/schema changes; zero PHP/JS floating-point money conversions (`PaymentMoney` / `LedgerMoney` / `SMS2MoneyFormat` only).
- **Strict Icon & Dialog Rules:**
  - Icon library is **exclusively Tabler Icons (`ti ti-*`)** (zero `fa-*`, `bi-*`, Tailwind CDN, or Material Symbols).
  - Standalone print page `cashier/print-receipt.php` (which loads no external CSS/icon CDN) uses crisp inline SVG icons.
  - Zero raw `alert()`/`confirm()`/`prompt()` and zero `alert-danger`/`alert-warning` banners — use `window.smsPopup.notify({ type, title, message })` (no `tone:` key) and `window.smsPopup.confirm({ ..., actionLabel })`.
  - Zero light-only hardcoded classes (`bg-white`, `bg-light`, `bg-light-subtle`, `text-dark`, `btn-light`, `table-light`) — every updated card, button, drawer, and badge MUST look crisp in **both Light Mode and Dark Mode**.
  - Zero `<form>` tags inside `school-sales-catalog.php` (`tests/payment-school-sales-catalog-ui-regression.php:15`).
  - Only approved palette hex values from `theme.css` / `app-redesign.css` / `sms-popup.css` / `payment-components.css` in `fee-setup-tabs.css` (`tests/payment-fee-setup-tabs-regression.php:105-110`).

---

## User Review Required

> [!IMPORTANT]
> **Three intentional behavioral & test-contract updates included in this plan — please confirm before execution:**
>
> 1. **Process-First Default Tabs (`AccountingAdminNavigationValidator.php` + `phase14b` test):**
>    - **Fee Setup:** Visual & logical tab order becomes **1. Academic Terms → 2. Fee Catalogue → 3. Fee Schedule**. When `?tab=` is omitted, users with term-management permission land on `Academic Terms` if `0` terms exist (or `Academic Terms` as Step 1), while `?tab=schedule` / `?tab=catalogue` / `?tab=terms` deep-links continue working identically and read-only users without term-management permission safely fall back to `schedule`.
>    - **School Item Configuration:** Visual & logical tab order becomes **1. Product Categories → 2. Items & Pricing → 3. Inventory & Stock**, defaulting to `categories` when `?tab=` is omitted (while keeping `?tab=items`, `?tab=categories`, `?tab=inventory` deep-links working).
> 2. **Icons on Secondary Buttons in Fee Setup (`tests/payment-fee-setup-ui-r1-regression.php`):**
>    - An older R1 UI test (`payment-fee-setup-ui-r1-regression.php:131-134`) explicitly forbade icons on secondary (`btn-outline-*` / `btn-secondary`) buttons inside Fee Setup. Because you requested icons on buttons across the entire system, Batch 1 will intentionally update that legacy assertion to **allow/verify Tabler icons (`ti ti-*`)** on Fee Setup action buttons.
> 3. **Officer Availability Unselect → `Offline` (`PaymentConcernAvailabilityService.php`):**
>    - Currently `setOwnStatus()` throws `422 INVALID_SELF_STATUS` if an officer sends `'Offline'`, even though `Offline` is already a valid DB enum value (`ALL_STATUSES`). Batch 3 extends `setOwnStatus()` to accept `Available`, `Busy`, and `Offline` (clicking the currently active `Available` or `Busy` button toggles off to `Offline` without unassigning existing concerns or firing FIFO auto-assignment).

---

## Architecture & Batch Decomposition

```mermaid
flowchart LR
    B1["Batch 1<br/>Shared Button/Hover/Back CSS<br/>+ Accounting Admin Portal"] --> B2["Batch 2<br/>Accounting Manager Portal<br/>(Dashboard, Reports, Read-Only Concerns)"]
    B2 --> B3["Batch 3<br/>Accounting Officer Portal<br/>(Dashboard, Ready-to-Bill, Concerns + Unselect)"]
    B3 --> B4["Batch 4<br/>Cashier Portal Polish<br/>+ Full 56-Suite Release Gate"]
```

---

## Proposed Changes

### Batch 1 — Global Button/Hover/Back-Button Design System + Accounting Admin Portal

#### [MODIFY] [payment-components.css](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/css/payment-components.css) & [payment-theme-compat.css](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/css/payment-theme-compat.css)
- Establish unified, high-specificity (`.sms-app .sms-main .btn`) button states that work cleanly across all 4 staff portals in **both Light Mode and Dark Mode** (overriding flat Bootstrap defaults and `pms-master-design-system.css` where hover contrast is missing):
  - **Icon alignment:** `.sms-app .sms-main .btn { display: inline-flex; align-items: center; justify-content: center; gap: 0.42rem; transition: background-color .16s ease, border-color .16s ease, color .16s ease, box-shadow .16s ease, transform .12s ease; }` and `.sms-app .sms-main .btn .ti { font-size: 1rem; line-height: 1; flex-shrink: 0; }`.
  - **Crisp Hover & Active States (Light & Dark Mode):**
    - `.btn-primary:hover`: deeper primary shade + subtle elevation shadow (`box-shadow: 0 4px 12px rgba(23, 71, 127, .24); transform: translateY(-1px);`), `:active` presses cleanly (`transform: translateY(0)`).
    - `.btn-outline-primary:hover`: crisp primary tint/fill contrast with clear border highlight and lift.
    - `.btn-outline-secondary:hover`: fixes the flat no-contrast hover in both Light & Dark Mode — clear border accent (`var(--sms-primary-border, rgba(23,71,127,.35))`), tinted surface (`var(--sms-surface-hover)`), crisp heading text, and subtle lift (`transform: translateY(-1px)`).
    - `.btn-outline-success`, `.btn-outline-warning`, `.btn-outline-danger`: matching hover fill/border/contrast states in both Light & Dark Mode, plus `.is-active-status` filled state for toggleable status buttons (used on Officer `Available`/`Busy`).
  - **Unified Back Button (`.pms-btn-back`):** Clean pill/rounded outline-secondary button with left-nudging arrow micro-interaction (`.pms-btn-back:hover .ti-arrow-left { transform: translateX(-2px); }`) and crisp dark-mode border/surface contrast.
  - **Reusable Required / Optional Field Badges (`.pms-req-badge`, `.pms-opt-badge`) & Inline Validation State (`.pms-field-error`, `.is-invalid`):** Clean visual distinction between required (`*` red indicator) and optional (`Optional` muted pill) fields + inline error feedback text under invalid inputs.

#### [MODIFY] [AccountingAdminNavigationValidator.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/includes/AccountingAdminNavigationValidator.php)
- Update canonical tab ordering arrays to process-first order:
  - `FEE_SETUP_TABS = ['terms', 'catalogue', 'schedule']` (Step 1 → Step 2 → Step 3).
  - Default Fee Setup tab when `?tab=` is omitted: `'terms'` when `$canManageTerms` is true (fallback `'schedule'` when `!$canManageTerms`); preserve explicit `?tab=schedule|catalogue|terms` deep-linking and unauthorized fallback behavior.
  - `SCHOOL_SALES_TABS = ['categories', 'items', 'inventory']` (Step 1 → Step 2 → Step 3), defaulting to `'categories'` when `?tab=` is omitted (preserving explicit `?tab=items|categories|inventory` deep-linking).

#### [MODIFY] [fee-setup.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting/fee-setup.php), [fee-setup-tabs.css](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/css/fee-setup-tabs.css), [fee-setup-tabs.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/fee-setup-tabs.js), [fee-setup-catalogue.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/fee-setup-catalogue.js), [fee-setup-schedule.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/fee-setup-schedule.js), [fee-setup-copy.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/fee-setup-copy.js)
- **Process-First Tab Bar (`fee-setup.php:91-95`):**
  1. `Step 1 · Academic Terms` (`#tabbtn-terms`, `data-tab="terms"`, `ti-calendar-event`) — visible when `$canManageTerms`
  2. `Step 2 · Fee Catalogue` (`#tabbtn-catalogue`, `data-tab="catalogue"`, `ti-category`)
  3. `Step 3 · Fee Schedule` (`#tabbtn-schedule`, `data-tab="schedule"`, `ti-list-details`)
  - Keep exact `aria-label="Academic Terms|Fee Catalogue|Fee Schedule"` and `.fs-tab-label` / `.fs-tab-prefix` structure with compact step number badge (`.fs-step-num`).
- **Fee Catalogue Cards & Order (`fee-setup-catalogue.js`, `fee-setup-tabs.css`):**
  - Reorder `CATS` to put **`Academic groups`** first, **`Non-Academic groups`** second (matching academic-first setup flow, or clearly sectioned cards).
  - Wrap each category section inside a structured `.fs-cat-section-card` container (surface background, subtle border, rounded corners, header with icon `ti-school` / `ti-building-store`, plain-English 1-line helper subtitle, group count badge, and a polished card-styled empty state with an inline `+ Add group` CTA button instead of bare floating text!).
  - Add Tabler icons to action buttons: `Copy schedule` (`ti-copy`), `Go to Academic Terms` (`ti-calendar-plus`), `More` (`ti-dots-vertical`), `Retry` (`ti-refresh`), `Cancel` (`ti-x`), modal save/submit/archive/activate buttons (`ti-check`, `ti-device-floppy`, `ti-archive`, `ti-rocket`).
  - Fix `#schedulePageActions` (`Copy schedule`) bug: keep hidden/disabled when `0` terms exist even after switching tabs back to `schedule`.
- **Required vs Optional Badges & Client-Side Inline Validation:**
  - Every modal field across `#ayModal`, `#termModal`, `#fcFormModal`, `#fcCodesPanel`, `#draftModal`, `#copyModal`, `#activateModal`, `#fsArchiveModal` clearly displays `<span class="pms-req-badge">Required</span>` (or `*`) vs `<span class="pms-opt-badge">Optional</span>`.
  - Add client-side inline validation helpers (with clear field-level messages before API submission):
    - `#ayModal`: validate `YYYY-YYYY` consecutive academic years (`endYear === startYear + 1`) and `start_date < end_date`.
    - `#termModal`: validate `start_date < end_date` and term dates within parent Academic Year range.
    - `#draftModal`: upgrade `draftGate` to validate Programs selected, Year levels selected, ≥1 fee line present, and all fee amounts are valid positive decimals (`> 0.00`) — showing exact inline field messages instead of letting invalid drafts hit the server.
    - `#fcFormModal` / `#fcCodesPanel`: inline validation messages for Category, Name, Enrollment Priority, Billing Basis, Code format (`A-Z0-9_-`), and Reason.

#### [MODIFY] [school-sales-catalog.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting_admin/school-sales-catalog.php), [school-sales-catalog.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/school-sales-catalog.js), [school-sales-inventory-admin.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/school-sales-inventory-admin.js), [school-sales-catalog.css](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/css/school-sales-catalog.css)
- **Process-First Tab Hierarchy (Zero `<form>` tags preserved!):**
  1. `1. Product Categories` (`#btnTabSsCategories`, `data-tab-key="categories"`, `ti-category`)
  2. `2. Items & Pricing` (`#btnTabSsItems`, `data-tab-key="items"`, `ti-package`)
  3. `3. Inventory & Stock` (`#btnTabSsInventory`, `data-tab-key="inventory"`, `ti-box`)
  - Replace raw rule-code labels (`SS-BR-01`, `SS-BR-06`) in tab titles, KPI subtitles, and panel pills with plain-English tags (`Step 1 · Item Groups`, `Step 3 · Stock Ledger`, `Organize sellable school items`).
  - Add a subtle 1-line guided flow bar (`Step 1: Create Categories → Step 2: Add Items & Set Prices → Step 3: Add Initial Stock`) at the top of the workspace.
- **Required vs Optional Markers & Client-Side Validation:**
  - **Create Category:** Mark `Category Code` (`Required`, uppercase alphanumeric/underscore), `Category Name` (`Required`), `Sort Order` (`Optional`, integer `>= 1`). Validate inline on blur & submit with clear field error highlights.
  - **Create/Edit Item, Variant, Price, Book, Applicability (`#catalogEditorModal`):**
    - Add explicit `Required` (`*`) vs `Optional` badges to every generated field in `school-sales-catalog.js`.
    - Add full client-side validation inside `#catalogEditorSave` before calling the API: non-empty required fields, valid category selected, positive decimal unit price (`> 0.00`), valid `effective_to > effective_from` when set, valid JSON syntax on metadata, valid `sort_order >= 0` — highlighting invalid inputs inline and showing a concise `smsPopup.notify({ type: 'warning', ... })`.
  - **Stock Movement (`#ssBtnSubmitInventory`):**
    - Mark `Selected Variant` (`Required`), `Action` (`Required`), `Qty / Delta` (`Required`, non-zero integer; strictly `> 0` for `Stock-In`), `Low Threshold` (`Optional`, integer `>= 0`), `Reason` (`Required`, min 3 chars). Validate `#ssInvQty` client-side so `0` or blank cannot be submitted silently.
- **Button Icons:** Add Tabler icons to `#ssBtnSubmitInventory` (`ti-transfer-in`), `#catalogEditorSave` (`ti-device-floppy`), `#catalogConfirmRun` (`ti-check`), Cancel/Close (`ti-x`), row actions (`Edit` `ti-pencil`, `Activate` `ti-player-play`, `Deactivate` `ti-player-pause`, `Archive` `ti-archive`, `Add variant` `ti-versions`, `Draft price` `ti-tag`, `Manage Stock` `ti-adjustments`, `Ledger` `ti-history`).

#### [MODIFY] [dashboard.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting_admin/dashboard.php) & [accounting-admin-dashboard.css](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/css/accounting-admin-dashboard.css)
- Keep `Fee Setup &amp; Term Readiness` page title & all `phase11b`/`phase14d` hooks intact while rewriting technical labels/subtitles into clear plain English:
  - Header subtitle: `Check if your academic terms, tuition/fee schedules, and school items are ready for student billing.`
  - KPI 1: `Academic Terms` → subtitle `Configured school years & semesters` (keeps `$termsBreakdownText`)
  - KPI 2: `Active Fee Groups` → subtitle `Fee types ready to assign rates`
  - KPI 3: `Unscheduled Fee Groups` (alt-friendly clarity for `Missing Active Schedule`) → subtitle `Active fees still missing rates for this term` / `All active fees have published rates`
  - KPI 4: `Unpublished Fee Drafts` (clarity for `Draft Schedules`) → subtitle `Saved drafts waiting to be activated`
  - Left panel: `Term Fee Readiness` / `Shows which fee groups already have active rates for the selected term.`
  - Right panel: `Setup Checklist & Alerts` (instead of `Catalogue Checks`) with plain-English row labels (`Archived Fee Groups`, `Online Convenience Fee Rule` instead of `Online Fee Policy`, `Low-Stock School Items` instead of `School Sales Low-Stock`) + icons on all buttons/links (`ti-arrow-right`, `ti-plus`, `ti-adjustments-horizontal`).
  - Improve vertical & internal card spacing (`gap: 1.25rem`, balanced card padding in `accounting-admin-dashboard.css` / `academic-pillar-dashboards.css`).

#### [MODIFY] Batch 1 Tests
- Update `tests/payment-fee-setup-ui-r1-regression.php`, `tests/phase14b-accounting-admin-phase2-mariadb-regression.php`, and `tests/phase14d-accounting-admin-phase4-ui-regression.php` where exact tab order/defaults, icon rules, or `?v=` asset query strings intentionally changed; add assertions verifying process-first tab order, Fee Catalogue card wrappers, and Required/Optional validation hooks.

---

<hr />

### Batch 2 — Accounting Manager Portal (Plain-English KPI Cards, Inline Date Pickers, Read-Only Concerns Toolbar & Drawer)

#### [MODIFY] [accounting-admin-dashboard.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/accounting-admin-dashboard.js) & [dashboard.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting_manager/dashboard.php)
- **Plain-English KPI Card Labels & Subtitles (`accounting-admin-dashboard.js:76-102`):**
  1. `Walk-In Cash Payments` — `Paid over the counter at the Cashier Desk` (tag: `Cashier Desk`, `ti-cash-banknote`)
  2. `Online QR Ph Payments` — `Verified online payments via PayMongo QR Ph` (tag: `Online Gateway`, `ti-qrcode`)
  3. `Total Tuition & Fee Collections` — `Combined verified academic fee payments (before bank fees)` (tag: `N txns`, `ti-building-bank`)
  4. `Bank Transfer Payments (AUB)` — `Verified AUB / HelloMoney bank deposit matches` (tag: `AUB Bank`, `ti-wallet`)
  5. `Unpaid Student Balances` — `Remaining student collectibles as of <timestamp>` (tag: `Selected Term`, `ti-receipt`)
  6. `Collection Rate` — `Collected vs. total billed (<term_to_date> ÷ <net_assessed>)` (tag: `<AY · Sem>`, `ti-trending-up`)
- **`Recent Verified Collections` (`dashboard.php:303`):** Add `ti-history` icon to `Full History` button (`<i class="ti ti-history"></i><span>Full History</span>`), plus icons on all modal footer `Close` / `Cancel` / `Approve` / `Reject` buttons (`dashboard.php` + `manager-student-credits.js`).
- **Pending Reminders Grid Balance (`accounting-admin-dashboard.css:704-707`):** Switch `.mgr-reminders-grid` from fixed 4 columns (which orphans the 5th card on row 2) to a responsive `repeat(auto-fit, minmax(230px, 1fr))` layout so all 5 reminder cards distribute cleanly without an awkward lonely orphan card!

#### [MODIFY] [collection-reporting-integrated.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting/collection-reporting-integrated.php)
- **Fix Stacked Date Pickers on School Sales Report (`L442-446`, Screenshot 7):**
  - Replace bare `.form-control` inputs with a dedicated `.pms-date-range-toolbar` flex row:
    ```html
    <div class="d-flex flex-wrap align-items-center gap-2 pms-date-range-toolbar">
      <div class="d-inline-flex align-items-center gap-1">
        <label for="ssRepStart" class="small text-muted fw-semibold mb-0">From</label>
        <input type="date" id="ssRepStart" class="form-control form-control-sm w-auto" ...>
      </div>
      <div class="d-inline-flex align-items-center gap-1">
        <label for="ssRepEnd" class="small text-muted fw-semibold mb-0">To</label>
        <input type="date" id="ssRepEnd" class="form-control form-control-sm w-auto" ...>
      </div>
      <button type="button" id="ssBtnRefreshReport" class="btn btn-sm btn-outline-primary">
        <i class="ti ti-refresh"></i><span>Refresh</span>
      </button>
    </div>
    ```
  - Replace cryptic subtitle `(SS-BR-11 / SS-BR-12)` with plain-English `Separated from Student Tuition & Fee collections (daily cashier closings & returns).`
  - Add Tabler icons to any remaining buttons on `collection-reporting-integrated.php` (Export / Print / Apply / Refresh).

#### [MODIFY] [payment-concern-portal.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting/payment-concern-portal.php) (Manager Read-Only Branch `L263-544`) & [accounting-admin-dashboard.css](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/css/accounting-admin-dashboard.css)
- **Fix 3-Row Stacked Header Toolbar (Screenshot 8):**
  - Move the filter controls (`Search student, HelloMoney ref`, `All Statuses` select with `w-auto` / `min-width: 175px; max-width: 210px`, and `Refresh` button with `ti-refresh`) into a clean single-row `.pms-filter-bar` aligned side-by-side (`flex-nowrap` on `>= md`, graceful wrap on mobile) — zero awkward 3-row vertical stack!
  - Ensure Manager mobile `Inspect` button (`L409`) also has `<i class="ti ti-eye"></i>` matching desktop `Inspect Read-Only`.
- **Upgrade Read-Only Inspection Drawer (`#mgrConcernReadOnlyDrawer`, Screenshot 9):**
  - Add custom `.mgr-offcanvas` Light + Dark Mode styling (`width: min(540px, 100vw)`).
  - Restructure drawer sections into clean 2-column key-value definition grids (`.mgr-kv-grid`) with section icons (`ti-user-check` Student Claim, `ti-scan` OCR Evidence, `ti-building-bank` Bank Match & Adjustment Link, `ti-timeline` SLA & Audit Trail), status pills, formatted currency badges, and a clean styled empty state for legacy records (replacing the bare plain bullet list) + `<i class="ti ti-x"></i> Close` button!
  - Strictly preserve Manager Read-Only security boundary (`phase11a` / `phase13b` / `phase16c`: zero `pcwSetAvailability`, `scanConcernOCR`, `action_concern`, or `pcwOr03CorrectionModal` in the Manager branch).

---

<hr />

### Batch 3 — Accounting Officer Portal (Dashboard Rebalance, Ready-to-Bill Icons, Payment Concern Status Unselect + Search Placement)

#### [MODIFY] [dashboard-integrated.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting/dashboard-integrated.php), [accounting-officer-dashboard.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/accounting-officer-dashboard.js), [academic-pillar-dashboards.css](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/css/academic-pillar-dashboards.css)
- **Remove Cluttered Bottom Sub-Strip (Screenshot 11):**
  - Remove the `AY 2026–2027 · 1st Semester · Live operational metrics` + `Updated 2:24 PM` text bar (`dashboard-integrated.php:60-63`) completely (keep safe null-guards in `accounting-officer-dashboard.js:461-462` so JS never throws on missing elements).
- **Clean Academic Year & Semester Filter Bar:**
  - Move `#officerDashboardFilters` (`#officerAcademicYear` + `#officerSemester`) out of the cramped header right edge into a dedicated, consistent `.ap-card.ap-term-bar` directly below the header (matching Accounting Admin & Accounting Manager dashboards!) with clear labels, balanced spacing, and a `Refresh` button (`ti-refresh`).
- **Eliminate Giant Vertical Gap (Screenshot 12):**
  - Merge Sections 4 & 5 into ONE unified responsive 2-column grid (`<section class="row g-4 align-items-start">`):
    - **Left `col-12 col-xl-8 d-flex flex-column gap-4`:**
      1. `Bulk Billing Work Queue` (with `ti-plus` on `New Bulk Run` and `ti-eye`/`ti-player-play` icons on row action links)
      2. `Recent Operational Activity` (sits snugly right underneath with `gap-4` — zero giant blank void!)
    - **Right `col-12 col-xl-4 d-flex flex-column gap-4`:**
      1. `Quick Actions` (2x2 crisp action tiles)
      2. `Attention Required`
      3. `My Bulk Generation Summary`
- **Verify all `phase11c` markers remain intact** (`mgr-header`, `mgr-code-pill">Accounting Officer</span>`, zero `pms-head__badge`).

#### [MODIFY] [student-billing-invoicing.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting/student-billing-invoicing.php), [billing-invoicing.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/billing-invoicing.js), [ready-to-bill.css](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/css/ready-to-bill.css)
- **Add Tabler Icons to EVERY Button (Screenshots 13–14):**
  - `#rbAttention`: `<i class="ti ti-alert-circle"></i> View Needs attention`
  - `#rbMissing`: `<i class="ti ti-file-plus"></i> Supplemental / Add new fees`
  - `#rbWaitingView`: `<i class="ti ti-clock-hour-4"></i> Waiting to be billed`
  - `#rbAll`: `<i class="ti ti-eye-check"></i> Preview all`
  - `#rbFilters` submit: `<i class="ti ti-filter"></i> Filter`
  - `#rbSelectedPreview`: `<i class="ti ti-checklist"></i> Preview selected groups`
  - `#rbRefreshRuns`: `<i class="ti ti-refresh"></i> Refresh runs`
  - `Payment history`: `<i class="ti ti-history"></i> Payment history`
  - `Manager Approval Queue`: `<i class="ti ti-clipboard-check"></i> Manager Approval Queue`
  - `#btnIndLookup`: `<i class="ti ti-user-search"></i> Lookup Student`
  - `#btnOffCreditSearch`: `<i class="ti ti-search"></i> Search`
  - JS-generated buttons in `billing-invoicing.js`: `Preview group` (`ti-eye`), `Previous` (`ti-chevron-left`), `Next` (`ti-chevron-right`), `Resume posting` (`ti-player-play`), `Inspect` (`ti-eye`), `Post` (`ti-send`), `Resubmit` (`ti-refresh`), `Cancel` (`ti-x`), and `<dialog id="rbDialog">` action buttons supporting `action.icon` (`Back` uses `.pms-btn-back` + `ti-arrow-left`, `Close`/`Cancel` `ti-x`, `Submit`/`Confirm` `ti-check`, `Save as Draft` `ti-device-floppy`).
- **Fix Flat Button Hover in `ready-to-bill.css:14`:** Remove the custom `.ready-billing .btn-outline-primary` flat grey override so all Ready-to-Bill buttons inherit the crisp global Light/Dark hover states from Batch 1!

#### [MODIFY] [PaymentConcernAvailabilityService.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/includes/PaymentConcernAvailabilityService.php), [payment-concern-portal.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting/payment-concern-portal.php) (Officer Branch `L678+`), [payment-concern-workspace.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/payment-concern-workspace.js)
- **Backend — Allow Officer Self-Unselect (`Offline`) (`PaymentConcernAvailabilityService.php:68-73`):**
  - Update `setOwnStatus()` allowed set from `[self::STATUS_AVAILABLE, self::STATUS_BUSY]` to `self::ALL_STATUSES` (`[self::STATUS_AVAILABLE, self::STATUS_BUSY, self::STATUS_OFFLINE]`).
  - Verified safe: `assignNextQueuedFifoInTx` ONLY triggers when `$status === self::STATUS_AVAILABLE` (`L83`), so toggling to `'Offline'` leaves existing assigned concerns intact and pauses new FIFO auto-assignments cleanly!
- **Frontend — Toggle/Unselect Status Control & Clean Layout (Screenshot 15):**
  - Track `currentStaffAvailability` in `payment-concern-workspace.js`.
  - Clicking `Available` when already `Available` (or `Busy` when already `Busy`) **unselects it and sets status to `Offline`**!
  - Highlight the active button with crisp filled active styling (`is-active-status`, `aria-pressed="true"`) and tooltip (`"Click again to go Offline"`), while `#pcwStaffAvailabilityBadge` clearly displays `Available`, `Busy`, or `Offline (Unselected)`.
  - **Restructure Header & Search Placement:**
    - Header actions (`.mgr-header__actions`): compact Duty Status pill group (`Status badge` + `[ti-circle-check Available]` + `[ti-clock-pause Busy]` — click active to unselect) + `[ti-building-bank Bank Recon]` + `[ti-refresh Refresh]` on one clean aligned row!
    - Move `#offConcernSearch` (`Search concerns...`) **out of the page header** and place it inside the table panel toolbar right beside `#pcwQuickFilterBar` (with Tabler icons on the 4 queue pills: `All Queue` `ti-list`, `Assigned to Me` `ti-user-check`, `Unassigned Queue` `ti-inbox`, `SLA At-Risk` `ti-alert-triangle`), so search + queue filters sit cleanly side-by-side in one cohesive toolbar!
  - Add Tabler icons to all remaining Officer modal & workspace buttons (`Request Info` `ti-message-question`, `Wait Bank` `ti-clock-pause`, `Reassign` `ti-arrows-exchange`, `Escalate` `ti-arrow-up-right`, `Reopen Concern` `ti-rotate-clockwise`, `Link Row` `ti-link`, modal `Close`/`Cancel` `ti-x`, `Submit for Accounting Manager Approval` `ti-send`).

#### [MODIFY] Officer Subpages — Missing Icons & Back Buttons
- [bank-reconciliation.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting/bank-reconciliation.php) & [bank-reconciliation-workspace.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/bank-reconciliation-workspace.js): Add `.pms-btn-back` to `Back to Concerns` (`L105`), add icons to `Show All Statements` (`ti-list`), `Select` (`ti-check`), `Review` (`ti-eye`), `Confirm Match` (`ti-link`), modal `Close`/`Cancel`/`Confirm` (`ti-x`/`ti-check`).
- [payment-history-ledger-system.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting/payment-history-ledger-system.php): Add icons to `Apply Filters` (`ti-filter`), `Clear Filters` (`ti-rotate-2`), `Retry` (`ti-refresh`).
- [view-soa.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/accounting/view-soa.php): Add `.pms-btn-back` to `Back to List` (`L169`) and `ti-send` icon to `Submit Correction Request` (`L352`).

---

<hr />

### Batch 4 — Cashier Portal Polish (All Button Icons, Card & Button Placement) + Full Release Gate

#### [MODIFY] [dashboard.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/cashier/dashboard.php)
- Wrap `#cashierQuickActions` (`L55-77`) in a sleek, compact `.accounting-panel.p-3.mb-4` quick-action strip card with balanced spacing so it aligns visually with the KPI cards and panels below (instead of floating unboxed).
- Add `<i class="ti ti-arrow-right"></i>` (or `ti-list`) icon to `#recentTransactionsLink` (`View All`, `L200`) and ensure period filter tabs have crisp Light/Dark hover contrast.

#### [MODIFY] [payment-collection-portal.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/cashier/payment-collection-portal.php) & [school-items-panel.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/cashier/school-items-panel.php) & [school-sales-closing-workspace.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/school-sales-closing-workspace.js)
- **Payment Collection Portal (`payment-collection-portal.php`):**
  - Add icons to `#btnSearchStudent` (`ti-search` `Find`), quick-tender utility buttons (`Exact Cash` `ti-coins`, `Enrollment Min` `ti-school`, `Clear` `ti-eraser`), and `#paymentReviewModal` `Back` button (`.pms-btn-back` + `ti-arrow-left`).
  - Fix the orphan `Change` half-row (`L396-416`) by pairing `Payment Channel` (`col-md-4`), `OR / Reference` (`col-md-4`), and `Change Due` (`col-md-4`) in a balanced 3-column row (or clean 2x2 grid with `Cash Received`) — zero awkward dead space on desktop!
- **School Items & Daily Closing (`school-items-panel.php` + `school-sales-closing-workspace.js`):**
  - Add icons to `#findSaleStudent` (`ti-search`), `Exact` (`ti-coins`), `Clear` (`ti-eraser`), `#ssBtnOpenShift` (`ti-door-enter`), `#ssBtnSubmitClosing` (`ti-send`), `#ssBtnResetDenoms` (`ti-rotate-2`), `#ssBtnReportDamage` (`ti-alert-triangle`), `#ssBtnInspectReturn` (`ti-clipboard-check`), and JS `Select to Close` (`ti-checkbox`).
  - Fix `#ssBtnSubmitClosing` column squeeze (`L229-235`): widen button column or align closing inputs + button in a clean responsive flex/grid row so `Submit Closing` never clips/wraps awkwardly; add clear `<label>` elements above `#ssDmgVariantId`, `#ssDmgQty`, and `#ssDmgReason` matching the rest of the card!

#### [MODIFY] [school-sale-void-requests.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/cashier/school-sale-void-requests.php), [cashier-sale-void-requests.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/cashier-sale-void-requests.js), [cashier-credit-refunds.js](file:///c:/xampp/htdocs/SMS2_system/modules/payment/assets/js/cashier-credit-refunds.js), [walk-in-transaction-history.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/cashier/walk-in-transaction-history.php), [print-receipt.php](file:///c:/xampp/htdocs/SMS2_system/modules/payment/pages/cashier/print-receipt.php)
- `school-sale-void-requests.php`: Add leading `<span class="input-group-text"><i class="ti ti-search"></i></span>` on `#cashCreditSearch`, icon `ti-search` on `#btnCashCreditSearch`, and consistent panel header padding.
- `cashier-sale-void-requests.js` & `cashier-credit-refunds.js`: Add Tabler icons to `Request Void` (`ti-receipt-off`) and `Execute Cash Refund` (`ti-cash-banknote`).
- `walk-in-transaction-history.php`: Add `ti-rotate-2` icon to `Reset` button (`L208`) and align `.cashier-history-filter--actions` cleanly to the right edge so it never strands mid-row when Month/Year pickers are hidden.
- `print-receipt.php`: Add crisp inline SVG left-arrow + printer icons + hover styles to `Return to Counter` / `Back / Done` and `Print Student Copy` (preserving standalone zero-CDN print layout).

#### [NEW] Automated UI Regression Suite
- Add `tests/phase18d-cross-portal-ui-polish-regression.php` (registered in `scripts/run-phase-gate.php` → **57 suites total**) verifying:
  - Process-first tab order in `fee-setup.php` (`terms → catalogue → schedule`) and `school-sales-catalog.php` (`categories → items → inventory`), plus `AccountingAdminNavigationValidator` defaults.
  - Fee Catalogue `.fs-cat-section-card` wrappers & client-side Required/Optional validation hooks.
  - Plain-English Manager KPI labels & inline `w-auto` date-range toolbar on `collection-reporting-integrated.php`.
  - Manager Read-Only Concerns toolbar (`w-auto`) & structured drawer markup (with strict zero-officer-write isolation preserved).
  - Officer Dashboard removal of bottom `Live operational metrics` strip + unified 2-column layout.
  - Officer `PaymentConcernAvailabilityService::setOwnStatus(..., 'Offline')` live MariaDB test + toggleable frontend status handler + search relocated to table toolbar.
  - Global `.pms-btn-back` + Light/Dark `.btn-outline-secondary` hover rules in `payment-components.css` / `payment-theme-compat.css`, and zero missing-icon regressions across audited portal buttons.

---

## Verification Plan

### Automated Tests (Live MariaDB 11.8.8 + PHP 8.2.12 + PHP-CGI)
After each batch (and on the final merged tree before any push):
1. **PHP Lint & JS Syntax Check:** `php -l` on all modified PHP files + `node --check` on all modified JS files.
2. **All Existing UI Regression Suites:**
   - `tests/phase11a-accounting-manager-ui-regression.php`
   - `tests/phase11b-accounting-admin-ui-regression.php`
   - `tests/phase11c-accounting-officer-ui-regression.php`
   - `tests/phase11d-cashier-ui-regression.php`
   - `tests/phase11e-cross-portal-ui-regression.php`
   - `tests/phase14d-accounting-admin-phase4-ui-regression.php`
   - `tests/payment-fee-setup-ui-r1-regression.php`
   - `tests/payment-fee-setup-tabs-regression.php`
   - `tests/payment-school-sales-catalog-ui-regression.php`
   - `tests/payment-shared-ui-port-regression.php`
3. **Live MariaDB 11.8.8 Backend & E2E Suites:**
   - `tests/payment-concern-phase3b-rebuild-mariadb-regression.php` (including new `setOwnStatus('Offline')` check!)
   - `tests/phase14b-accounting-admin-phase2-mariadb-regression.php`
   - `tests/phase18d-cross-portal-ui-polish-regression.php`
   - Full Unified CI Gate: `php scripts/run-phase-gate.php --with-mariadb` → **57 PASSED, 0 SKIPPED, 0 FAILED**
   - `RBAC_EV_PHP_CGI=... php tests/billing-published-schedule-writer-mariadb-regression.php` → **172/172 PASS**
   - `php tests/managed-billing-notification-outbox-regression.php` → **17/17 PASS**
4. **Boundary Audit:** Confirm **0** edits to protected files (`includes/*`, `config/config.php`, `mis_admin/*`), **0** edits to `modules/student-portal/*`, **0** `docs/qa/*` staged, **0** PHP floats (`payment-cashier-ledger-no-float-regression.php`).

### Manual Visual Verification (Light Mode + Dark Mode)
After deployment (or locally on XAMPP), spot-check each screenshot area in **both Light Mode and Dark Mode**:
- **Accounting Admin:** Fee Setup tabs (`1. Academic Terms → 2. Fee Catalogue → 3. Fee Schedule`), Fee Catalogue cards + Required/Optional modal validation, School Item Config (`1. Product Categories → 2. Items & Pricing → 3. Inventory & Stock`) + validation, Dashboard clarity & spacing.
- **Accounting Manager:** Dashboard 6 plain-English KPI cards + `Full History` icon, School Sales Report side-by-side date pickers + `Refresh` icon, Payment Concerns Oversight single-row toolbar + polished Read-Only drawer.
- **Accounting Officer:** Dashboard (no bottom sub-strip, clean AY/Sem filter card, balanced columns with zero empty gap), Ready-to-Bill buttons with icons + crisp hover states, Payment Concern Review clicking `Available`/`Busy` twice unselects to `Offline` + search sits cleanly beside queue filter pills.
- **Cashier:** All buttons carry Tabler icons, balanced Quick Actions & Payment Collection forms, clean Closing & Void Request toolbars, crisp Back buttons across all portals.
