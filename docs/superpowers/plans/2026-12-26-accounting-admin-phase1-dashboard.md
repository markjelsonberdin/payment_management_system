# Accounting Admin Phase 1 — Dashboard Accuracy & Actionable Readiness Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans or superpowers:subagent-driven-development to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fix the live `inv.stock_on_hand` SQL defect and `LIMIT 10` count truncation on the Accounting Admin Dashboard, extract testable exact DB aggregation into `AccountingAdminReadinessService`, make dashboard readiness and low-stock cards actionable with exact deep-link URLs, and align PayMongo checkout `fee_policy` reads to `ServiceSettingsRepository::OWNER_FEE_POLICY`.

**Architecture:** Extracts all read-only readiness/inventory aggregation from `accounting_admin/dashboard.php` into `modules/payment/includes/AccountingAdminReadinessService.php` so live MariaDB 11.8.8 tests can verify exact SQL counts (including > 10 low-stock items, out-of-stock splits, and term schedule statuses) directly. Updates `accounting_admin/dashboard.php` to consume the service and render actionable links (`fee-setup.php?tab=schedule&term_id=...`, `school-sales-catalog.php?tab=inventory`) plus a compact low-stock preview list. Switches `modules/payment/api/paymongo/create-qr-payment.php` from raw `payment_gateway_settings` SQL to `ServiceSettingsRepository::OWNER_FEE_POLICY`.

**Tech Stack:** PHP 8.2, MariaDB 11.8.8, Bootstrap 5, Tabler Icons, `ServiceSettingsRepository`.

**Spec:** End-to-End Accounting Admin Workflow Audit Report in conversation `39340ea4-cfd7-4869-8c92-307ff7506638` (2026-12-26).

## Global Constraints

- Feature branch ONLY: `feat/accounting-admin-phase1-dashboard` (DO NOT merge or push to `origin/main` until owner reviews the Git diff and signs off)
- Scope strictly limited to Phase 1 (Dashboard accuracy + actionable links + PayMongo `fee_policy` split-table parity). Do NOT implement Phase 2/3/4 changes in this branch.
- Do NOT modify protected layout/auth files (`sidebar.php`, `header.php`, `footer.php`, `authentication.php`, `notifications.php`)
- Zero PHP float casts, zero `inv.stock_on_hand` references, zero raw browser `alert()`/`confirm()`
- Canonical rule: SMS2 has NO scholarship/discount creation workflows (`payment.discount` remains denied)
- Never stage or commit `docs/qa/*`

## Affected Files & Dependencies

- **Create:** `modules/payment/includes/AccountingAdminReadinessService.php` (depends on `ServiceSettingsRepository.php`)
- **Modify:** `modules/payment/pages/accounting_admin/dashboard.php` (consumes `AccountingAdminReadinessService`, renders actionable term/low-stock links & preview)
- **Modify:** `modules/payment/api/paymongo/create-qr-payment.php` (uses `ServiceSettingsRepository::OWNER_FEE_POLICY` for `fee_policy`)
- **Create:** `tests/phase14a-accounting-admin-phase1-mariadb-regression.php` (live MariaDB 11.8.8 regression test)
- **Modify:** `scripts/run-phase-gate.php` (register Phase 14A test -> 37 suites)

---

### Task 1: Extract & Verify `AccountingAdminReadinessService` (TDD RED -> GREEN)

- [ ] **Step 1:** Create live MariaDB 11.8.8 test `tests/phase14a-accounting-admin-phase1-mariadb-regression.php` testing:
  - 12 low-stock variants (3 at `available_qty = 0`, 9 at `1..threshold`) + 2 healthy variants -> `low_stock_count === 12`, `out_of_stock_count === 3`, preview list has `5` items sorted by `available_qty ASC`
  - Selected-Term Readiness across `OPEN` and `UPCOMING` terms with Active, Draft, Missing, and Archived fee groups -> exact `active_fee_groups`, `archived_fee_groups`, `missing_active_schedule`, `draft_schedules`, `missing_breakdown_groups`
  - `PaymentFeePolicyService::update('pass_to_student', ...)` reflected immediately by `AccountingAdminReadinessService` AND `ServiceSettingsRepository::get(OWNER_FEE_POLICY, 'fee_policy')`
  - Zero `stock_on_hand` references in `accounting_admin/dashboard.php` or `AccountingAdminReadinessService.php`
  - `create-qr-payment.php` reads `fee_policy` through `ServiceSettingsRepository::OWNER_FEE_POLICY` (zero direct `payment_gateway_settings` `fee_policy` SQL)
  - `accounting_admin/dashboard.php` wires actionable `?term_id=` and `?tab=inventory` links and low-stock preview list
- [ ] **Step 2:** Run `tests/phase14a-accounting-admin-phase1-mariadb-regression.php` -> verify RED (`AccountingAdminReadinessService.php` missing).
- [ ] **Step 3:** Implement `modules/payment/includes/AccountingAdminReadinessService.php` using exact `inv.available_qty` + separate `COUNT(*)` query.
- [ ] **Step 4:** Update `modules/payment/pages/accounting_admin/dashboard.php` to delegate to `AccountingAdminReadinessService`, pass `?tab=schedule&term_id=` on Fee Setup / readiness links, make Low-Stock badge & top-5 preview items actionable links to `school-sales-catalog.php?tab=inventory`, and include `out_of_stock_count` + `low_stock_items` in `?format=json`.
- [ ] **Step 5:** Update `modules/payment/api/paymongo/create-qr-payment.php` to read `fee_policy` via `ServiceSettingsRepository::OWNER_FEE_POLICY`.
- [ ] **Step 6:** Register `tests/phase14a-accounting-admin-phase1-mariadb-regression.php` in `scripts/run-phase-gate.php`.
- [ ] **Step 7:** Run targeted tests (`phase14a`, `phase11b`, `phase11e`, `payment-accounting-role-matrix`, `payment-security-hardening`) + FULL **37-suite MariaDB 11.8.8 Unified CI Gate** (`scripts/run-phase-gate.php --with-mariadb`).
- [ ] **Step 8:** Commit to `feat/accounting-admin-phase1-dashboard`, inspect `git diff main..HEAD`, and present diff + evidence to owner for review before any merge/push.
