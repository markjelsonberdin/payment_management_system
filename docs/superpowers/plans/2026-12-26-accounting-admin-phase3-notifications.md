# Accounting Admin Phase 3 — Stateful Low-Stock / Out-of-Stock Notifications Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans or superpowers:subagent-driven-development to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Enable Accounting Admin top-navbar bell notifications and implement a stateful, zero-spam School Sales inventory alert engine (`OK` / `LOW_STOCK` / `OUT_OF_STOCK` with cycle re-arming on replenishment) that notifies active Accounting Admins with direct deep-links to `school-sales-catalog.php?tab=inventory`.

**Architecture:** Adds one additive alert-state table `school_sales_inventory_alerts` (`payment_db`) plus `SchoolSalesInventoryAlertService` enforcing exact state transitions (`OK -> LOW_STOCK` notifies once; `LOW_STOCK -> LOW_STOCK` suppresses duplicates; `-> OUT_OF_STOCK` escalates once; `-> OK` resolves and re-arms next cycle). Extends `PaymentNotificationService` with `notifyAccountingAdmins()`, adds `'accounting_admin'` to `includes/notifications.php:48`, and invokes non-fatal alert evaluation from `SchoolSalesInventoryService` on stock deductions, adjustments, damage reports, and restocks.

**Tech Stack:** PHP 8.2, MariaDB 11.8.8, `PaymentNotificationService`, `SchoolSalesInventoryService`.

**Spec:** End-to-End Accounting Admin Workflow Audit Report & Phase 3 Roadmap in conversation `39340ea4-cfd7-4869-8c92-307ff7506638` (2026-12-26).

## Global Constraints

- Feature branch ONLY: `feat/accounting-admin-phase3-notifications` (stacked on `feat/accounting-admin-phase2-deeplinks`; DO NOT merge/push to `origin/main` yet)
- Authorized protected-file change: ONLY line 48 of `includes/notifications.php` (adding `'accounting_admin'` to allowed bell roles)
- Zero notification spam across repeated checkouts while below threshold; alert failures must never block or roll back Cashier checkouts or stock updates
- Graceful `tableExists` guard until `stage_d_school_sales_inventory_alerts_additive.sql` is imported on Production
- Update D-4 least-privilege grants (`d4-ten-service-db-users.sql`) and Phase 3 table count (`98 -> 99`) so all 39 CI suites stay green
- Never stage or commit `docs/qa/*`

## Affected Files & Dependencies

- **Create:** `database/migrations/phase13/stage_d_school_sales_inventory_alerts_additive.sql`
- **Modify:** `modules/payment/database/staging_payment_schema.sql` (append `school_sales_inventory_alerts`)
- **Modify:** `database/migrations/d4-ten-service-db-users.sql` (map `school_sales_inventory_alerts`)
- **Modify:** `includes/notifications.php:48` (enable bell for `accounting_admin`)
- **Modify:** `modules/payment/includes/PaymentNotificationService.php` (add `notifyAccountingAdmins()`)
- **Create:** `modules/payment/includes/SchoolSalesInventoryAlertService.php`
- **Modify:** `modules/payment/includes/SchoolSalesInventoryService.php` (hook non-fatal alert state evaluation)
- **Modify:** `tests/phase3-database-migration-foundation-mariadb-regression.php` (`98 -> 99` payment tables)
- **Create:** `tests/phase14c-accounting-admin-phase3-mariadb-regression.php`
- **Modify:** `scripts/run-phase-gate.php` (register Phase 14C -> 39 suites)

---

### Task 1: Stateful Alert Engine, Additive SQL & Live MariaDB Regression (TDD RED -> GREEN)

- [ ] **Step 1:** Write RED MariaDB 11.8.8 test `tests/phase14c-accounting-admin-phase3-mariadb-regression.php` verifying:
  - Additive SQL idempotency (`stage_d_school_sales_inventory_alerts_additive.sql`)
  - `includes/notifications.php` enables `accounting_admin`
  - `PaymentNotificationService::notifyAccountingAdmins()` targets ONLY active `accounting_admin` users (ignores inactive admins and non-admin roles) and is idempotent
  - Full state-machine lifecycle via `SchoolSalesInventoryService` + `SchoolSalesInventoryAlertService`:
    1. Initial stock `10` (threshold `5`) -> `OK`, 0 alerts
    2. Sale deducts `6` (`qty=4 <= 5`) -> `LOW_STOCK` (cycle 1), **1 alert** sent to active Admin (`school-sales-catalog.php?tab=inventory`)
    3. Second sale deducts `2` (`qty=2 <= 5`) -> stays `LOW_STOCK` (cycle 1), **0 new alerts** (duplicate suppressed!)
    4. Third sale deducts `2` (`qty=0`) -> escalates to `OUT_OF_STOCK` (cycle 1), **1 OOS alert** sent
    5. Stock-in `10` (`qty=10 > 5`) -> resolves to `OK` (`resolved_at IS NOT NULL`), **0 new alerts**
    6. Next sale deducts `7` (`qty=3 <= 5`) -> re-arms to `LOW_STOCK` (**cycle 2**), **1 fresh alert** sent!
- [ ] **Step 2:** Verify RED (`SchoolSalesInventoryAlertService.php` missing).
- [ ] **Step 3:** Implement additive SQL, schema, D-4 grants, `includes/notifications.php`, `PaymentNotificationService::notifyAccountingAdmins()`, `SchoolSalesInventoryAlertService`, and `SchoolSalesInventoryService` hooks.
- [ ] **Step 4:** Run targeted `phase14c` + `phase1-d4-grants` + FULL **39-suite MariaDB 11.8.8 Unified CI Gate**.
- [ ] **Step 5:** Commit on `feat/accounting-admin-phase3-notifications` and present diff + evidence for review.
