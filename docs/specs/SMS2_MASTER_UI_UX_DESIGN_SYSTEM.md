# SMS2 Payment Management System — Master UI/UX & Responsive Design System

**Institution:** Bestlink College of the Philippines  
**Scope:** System-wide UI/UX, Layout, Typography, Components, Interaction & Responsive Design Guidelines  
**Palette Policy:** Preserve the established SMS2 institutional color palette (`assets/css/theme.css` and `assets/css/app-redesign.css` `--sms-*` tokens). Do not alter the institutional palette; apply all structural, typographic, ergonomic, accessibility, and responsive standards consistently on top of it.

---

## 1. Visual Architecture & Layering

All Payment Management pages load the shared CSS stack via `includes/header.php`:

1. `assets/vendor/bootstrap/bootstrap.min.css` (local) + `assets/vendor/fonts/inter.css` (local `Inter`)
2. Tabler Icons (`ti ti-*`) for consistent single-weight outline iconography across navigation, headers, badges, and tables
3. `assets/css/theme.css`, `layout.css`, `navbar-components.css`, `responsive.css`
4. Payment shared stylesheets: `payment-base.css`, `payment-components.css`, `payment-utilities.css`, `payment-operational-tables.css`, `payment-theme-compat.css`
5. `assets/css/app-redesign.css`, `assets/css/sms-popup.css`, `assets/css/pms-ui.css`
6. **`assets/css/pms-master-design-system.css`** — enforces compact headers, tabular numerals, clean card borders, table readability, form ergonomics, button states, dialog spacing, and mobile responsiveness globally without altering the institutional color palette.

---

## 2. Core UI/UX Rules

### A. Compact Headers (No Decorative Banners)
- Never render oversized hero boxes, gradient strips, or filler welcome banners.
- Every page uses a compact horizontal header separated by a subtle bottom border (`1px solid var(--sms-border)`):
  - Compact role/scope eyebrow (`.pms-head__badge`)
  - Concise page `<h1>` (`clamp(1.28rem, 2vw, 1.55rem)`, `700` weight)
  - One-line functional subtitle
  - Right-aligned primary/secondary action controls or scope filters

### B. Typography & Tabular Numerals
- Typeface: `Inter` (locally bundled).
- All financial amounts (`₱`), KPI counters, student numbers, transaction references, and dates MUST use `font-variant-numeric: tabular-nums`.
- Monetary table columns MUST be right-aligned (`.text-end` / `.is-end`) and formatted via integer-centavo `PaymentMoney` / `SMS2MoneyFormat` (zero binary floats).

### C. Cards, Tables & Status Indicators
- Standard cards use clean `1px solid var(--sms-border)` edges and `10px` radius — avoid decorative 4px colored accent stripes.
- Tables use uppercase `0.7rem` headers, clear row separators, hover states, right-aligned money, search/filter controls, pagination, and explicit empty/loading/error states.
- Status indicators MUST pair clear text labels with contextual icons (never rely solely on color).

### D. Forms, Buttons & Confirmation Dialogs
- Clear button hierarchy: one primary action per section; secondary actions outlined; destructive actions clearly separated.
- All irreversible financial operations (Activate Fee Version, Submit/Approve/Post Bulk Billing, Return/Reject Payment Concern, Complete/Reopen Bank Reconciliation, Process School Sale Void/Refund) MUST use `smsPopup` confirmation dialogs stating title, record details, consequences, primary action, and Cancel.
- Never use `window.alert()`, `window.confirm()`, or `window.prompt()`.
- Never use placeholders as substitutes for `<label>` elements.

### E. Responsive Design
- **Desktop (`1200px+`):** Full sidebar, structured multi-column bento grids and full data tables.
- **Tablet (`768px–1199px`):** Adapted grids, horizontal scroll wrappers for wide tables, bounded dropdowns.
- **Mobile (`<768px`):** Stacked single-column cards, dedicated mobile list cards for complex work queues/readiness tables, `>= 40px` touch targets, `16px` input font size (prevents iOS auto-zoom), and `overflow-x: clip` to prevent horizontal page overflow.

### F. Strict CSP & Security Preservation
- Never load external UI CDNs (e.g., Tailwind CDN).
- Never bypass RBAC, permission checks, CSRF verification, or backend validation when refining UI components.
- Never embed fabricated/sample financial figures in production pages.
