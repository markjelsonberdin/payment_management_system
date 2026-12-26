# Accounting Admin Phase 2 — Server-Validated Tab & Term Deep-Linking Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans or superpowers:subagent-driven-development to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add server-validated tab and term deep-linking plus URL persistence across `fee-setup.php` (`?tab=schedule|catalogue|terms&term_id=<int>`) and `school-sales-catalog.php` (`?tab=items|categories|inventory`) so Accounting Admin Dashboard links land directly on the exact module tab and term without allowing unauthorized tab or invalid term access via crafted URLs.

**Architecture:** Introduces a pure, testable validator `AccountingAdminNavigationValidator` enforcing strict tab allowlists, `$canManageTerms` permission checks on `terms`, and MariaDB `academic_terms` existence verification on `term_id`. Server renders the validated initial tab/term directly in HTML attributes; JS controllers honor the server-validated initial state and keep query parameters synced via `history.replaceState` on user tab/term selection.

**Tech Stack:** PHP 8.2, MariaDB 11.8.8, Bootstrap 5, Vanilla ES6 JS.

**Spec:** End-to-End Accounting Admin Workflow Audit Report & Phase 2 Roadmap in conversation `39340ea4-cfd7-4869-8c92-307ff7506638` (2026-12-26).

## Global Constraints

- Feature branch ONLY: `feat/accounting-admin-phase2-deeplinks` (stacked on `feat/accounting-admin-phase1-dashboard`; DO NOT merge/push to `origin/main` yet)
- Do NOT modify protected shared files (`sidebar.php`, `header.php`, `footer.php`, `authentication.php`, `notifications.php`)
- Server-side validation is mandatory: unknown tabs, unauthorized `terms` tab when `!$canManageTerms`, and non-existent/crafted `term_id` values must fall back safely without leaking records or throwing errors
- Bump `?v=` cache-busting query strings for every modified JS file
- Zero PHP/JS floats, zero raw browser `alert()`/`confirm()`, never stage `docs/qa/*`

## Affected Files & Dependencies

- **Create:** `modules/payment/includes/AccountingAdminNavigationValidator.php`
- **Modify:** `modules/payment/pages/accounting/fee-setup.php`
- **Modify:** `modules/payment/assets/js/fee-setup-tabs.js` (`?v=2` -> `?v=3`)
- **Modify:** `modules/payment/assets/js/fee-setup-catalogue.js` (`?v=3` -> `?v=4`)
- **Modify:** `modules/payment/assets/js/fee-setup-schedule.js` (`?v=3` -> `?v=4`)
- **Modify:** `modules/payment/pages/accounting_admin/school-sales-catalog.php`
- **Modify:** `modules/payment/assets/js/school-sales-inventory-admin.js` (`?v=2` -> `?v=3`)
- **Create:** `tests/phase14b-accounting-admin-phase2-mariadb-regression.php`
- **Modify:** `scripts/run-phase-gate.php` (register Phase 14B -> 38 suites)

---

### Task 1: Server-Validated Deep-Link Resolver & Regression Suite (TDD RED -> GREEN)

- [ ] **Step 1:** Write RED MariaDB 11.8.8 test `tests/phase14b-accounting-admin-phase2-mariadb-regression.php` testing:
  - `resolveFeeSetupContext()` with valid `tab=terms` when `$canManageTerms === true` -> `terms`
  - `resolveFeeSetupContext()` with `tab=terms` when `$canManageTerms === false` -> forced fallback to `schedule` (`UNAUTHORIZED_TAB`)
  - `resolveFeeSetupContext()` with crafted/XSS `tab=<script>` -> forced fallback to `schedule`
  - `resolveFeeSetupContext()` with existing `term_id=10` -> `initial_term_id === 10`; with non-existent `term_id=999999`, negative `-5`, or SQL injection `'10 OR 1=1'` -> `initial_term_id === null`
  - `resolveSchoolSalesTab()` allows only `items`, `categories`, `inventory`; crafted values normalize to `items`
  - Static integration checks across `fee-setup.php`, `fee-setup-tabs.js`, `fee-setup-catalogue.js`, `fee-setup-schedule.js`, `school-sales-catalog.php`, and `school-sales-inventory-admin.js`
- [ ] **Step 2:** Verify RED (`AccountingAdminNavigationValidator.php` missing).
- [ ] **Step 3:** Implement `AccountingAdminNavigationValidator.php`, update `fee-setup.php`, `fee-setup-*.js`, `school-sales-catalog.php`, `school-sales-inventory-admin.js`, and register Phase 14B in `scripts/run-phase-gate.php`.
- [ ] **Step 4:** Run `php -l`, `node --check`, `phase11b`, `phase14b`, and FULL **38-suite MariaDB 11.8.8 Unified CI Gate**.
- [ ] **Step 5:** Commit on `feat/accounting-admin-phase2-deeplinks` and present diff + test evidence for review.
