# Accounting Admin Phase 4 — UI Consistency, Dark Mode & Responsive Polish

> **For agentic workers:** Follow the strict 9-step gated process on stacked branch `feat/accounting-admin-phase4-ui-polish` (branched from `feat/accounting-admin-phase3-notifications`). Do NOT push or merge to `main` until Phase 5 sign-off. Zero modifications to protected shared layout files (`sidebar.php`, `header.php`, `footer.php`, `authentication.php`, `scripts.php`, `notifications.php`, `mis_admin/*`).

**Goal:** Eliminate every remaining dark-mode contrast bug, hardcoded light-mode Bootstrap utility class (`bg-white`, `bg-light`, `text-dark`, `btn-light`), stray FontAwesome icon (`fas fa-box-archive`), modal alignment inconsistency, and mobile table/ledger gap across all Accounting Admin screens (`dashboard.php`, `payment-fee-policy.php`, `school-sales-catalog.php`, `fee-setup.php`, and read-only legacy `fee-setup-configuration.php`).

---

## Audit Summary (Concrete Verified Findings)

1. **`modules/payment/assets/css/academic-pillar-dashboards.css` + `modules/payment/pages/accounting_admin/dashboard.php`:**
   - `[data-theme="dark"] .ap-dash` leaves `--ap-primary-fixed` (`#eaf2fb`), `--ap-secondary-fixed` (`#e8f0fa`), `--ap-on-secondary-fixed-variant` (`#17477f`), and hardcoded `#cbdcf4` borders at light-mode hex values.
   - In dark mode, `.ap-notice--info` displays light text (`#f1f5f9`) on `#eaf2fb` (broken legibility), and `.ap-pill--info`, `.ap-pill--primary`, `.ap-kpi-icon--secondary`, `.ap-code-chip`, and `.ap-quick-link-left i` lose contrast or glare against dark slate surfaces.
   - Mobile readiness rows (`ap-mobile-row`) on `dashboard.php` did not match desktop rows' clickable link to `$feeSetupUrl`.
2. **`modules/payment/assets/js/school-sales-inventory-admin.js` + `modules/payment/assets/css/school-sales-catalog.css` + `modules/payment/pages/accounting_admin/school-sales-catalog.php`:**
   - `school-sales-inventory-admin.js` line 224 renders movement type badges with hardcoded light-only `badge bg-light text-dark border` instead of semantic theme-aware `mgr-status-pill is-neutral`.
   - Movement ledger lacks an explicit loading indicator, an inline error state with retry guidance, and mobile stacked cards (`mgr-mobile-cards`) on `<768px` viewports.
   - `#catalogEditorModal` omits `modal-dialog-centered` (inconsistent with `#catalogConfirmModal` and Fee Setup dialogs).
   - `school-sales-catalog.css` lacks explicit `[data-theme="dark"]` surface/border tokens for `.catalog-list`, `.catalog-meta`, and `.readiness-row`.
3. **`modules/payment/pages/accounting/fee-setup-configuration.php` + `modules/payment/assets/js/fee-setup.js` + `modules/payment/assets/css/fee-setup.css`:**
   - Legacy read-only page and JS still contain hardcoded light-only classes (`bg-white`, `bg-light`, `text-dark`, `btn-light`) and two stray FontAwesome icons (`fas fa-box-archive` instead of Tabler `ti ti-archive`).
   - All FS-T10 read-only invariants (`read_only: true`, `fee.view`, zero write buttons) MUST remain 100% preserved.

---

## Affected Files

- `modules/payment/assets/css/academic-pillar-dashboards.css`
- `modules/payment/pages/accounting_admin/dashboard.php`
- `modules/payment/assets/css/school-sales-catalog.css`
- `modules/payment/assets/js/school-sales-inventory-admin.js`
- `modules/payment/pages/accounting_admin/school-sales-catalog.php`
- `modules/payment/assets/css/fee-setup.css`
- `modules/payment/assets/js/fee-setup.js`
- `modules/payment/pages/accounting/fee-setup-configuration.php`
- `tests/phase14d-accounting-admin-phase4-ui-regression.php` (new)
- `scripts/run-phase-gate.php` (register Phase 14D suite -> 40 suites)

---

## Verification Gate

1. `php -l` on all modified/created PHP files.
2. Targeted suites: `phase14d-accounting-admin-phase4-ui-regression.php`, `phase11b-accounting-admin-ui-regression.php`, `phase11e-cross-portal-ui-regression.php`.
3. Full **40-suite live MariaDB 11.8.8 Unified CI Gate** (`scripts/run-phase-gate.php --with-mariadb`) -> `40 PASSED, 0 SKIPPED, 0 FAILED`.
