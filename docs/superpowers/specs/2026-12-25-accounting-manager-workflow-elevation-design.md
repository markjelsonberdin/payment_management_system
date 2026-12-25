---
title: SMS2 PMS — Accounting Manager Workflow Elevation & Cross-Portal Loop Design Spec
date: 2026-12-25
status: approved-for-plan
branch: feat/accounting-manager-workflow-elevation
tags:
  - sms2/accounting-manager
  - sms2/workflow
  - sms2/notifications
aliases:
  - Accounting Manager Workflow Elevation Spec
---

# Accounting Manager Workflow Elevation & Cross-Portal Approval Loop — Design Specification

**Version:** 1.0  
**Date:** 2026-12-25  
**Scope:** Strictly bounded to the 6 approved Accounting Manager & cross-portal workflow enhancements (zero new database tables, zero new roles, zero protected layout modifications).

---

## 1. Objective & Scope Guardrails

Elevate the **Accounting Manager Portal** governance workflow and tighten the operational feedback loop across **Accounting Manager ↔ Accounting Officer ↔ Cashier** before end-of-December UAT, without overcomplicating any business process:

1. **Cross-Portal Approval Bell Notifications (Manager ↔ Officer ↔ Cashier)** — Reuse existing `payment_notifications` table & navbar bell icon so submissions notify active `accounting_manager` users and Manager Approve/Return/Reject/Resolve decisions notify the originating Officer or Cashier immediately with exact remarks.
2. **Top-Header "Pending Approvals" Jump Pill & `< 48h` Expiry Warning** — Add a compact, zero-banner header pill on `accounting_manager/dashboard.php` (`N Pending ↓`) that smoothly jumps to `#managerTaskReminders`, plus an amber `< 48h` urgency indicator when any submitted Bulk Billing run approaches its 7-calendar-day expiry.
3. **"Recent Decisions" History Tab Inside Manager Approval Modals** — Add a `Pending` / `Recent Decisions` toggle inside `OR-03` (Billing Corrections), `OR-04` (Cashier Voids), and `SS-BR-11` (Escalated Cash Discrepancies) modals reading from existing immutable event/request tables (last 20 decisions, actor, target #, amount, status, remarks).
4. **Read-Only Payment Concern SLA & On-Duty Officer Visibility** — Keep `payment-concern-portal.php` strictly read-only for `accounting_manager` (`$isManagerReadOnly = true`), adding 2 lightweight read-only oversight counters on Manager's dashboard chip & concern oversight header: **SLA At-Risk / Breached (> 3 days open)** and **On-Duty Officers Available** (from existing `payment_concern_sla_tracking` & `payment_concern_staff_availability`).
5. **Live "Waiting on Manager" 7-Day Expiry Countdown (`OR-05`)** — Display exact remaining review window (`expires in Xd Yh`, warning style when `<= 48h`) consistently on BOTH Manager's `bulk-billing-approvals.php` queue and Officer's `student-billing-invoicing.php` Bulk Billing table.
6. **Manager Dashboard Precision & Modal Polish Bugfix** — Fix `student_credit_ledger` query in `accounting_manager/dashboard.php:101` (`entry_type = 'CREDIT_DEPOSIT'` minus `'CREDIT_APPLICATION'/'CREDIT_REFUND'` instead of `'CREDIT'`) so the **Student Credit Pool (G-3)** displays the accurate centavo total, and move `.mgr-modal` cleanly onto `.modal-content` on all 3 Manager modals.

---

## 2. Cross-Portal Notification Contract (Zero Cross-DB SQL Joins)

Extended via `PaymentNotificationService` (`modules/payment/includes/PaymentNotificationService.php`) with an optional `?$corePdo` parameter (defaulting safely to `function_exists('db') ? db() : null`):

| Trigger Event | Sender Role | Recipients | Idempotent `event_key` | Target URL |
|---|---|---|---|---|
| Bulk Billing Run Submitted / Resubmitted (`OR-05`) | Officer | All active `accounting_manager` | `mgr-bulk-submit:{runId}:v{rev}` | `/modules/payment/pages/accounting_manager/bulk-billing-approvals.php` |
| Bulk Billing Run Approved / Returned (`OR-05`) | Manager | Submitting Officer (`actor_id`) | `off-bulk-decision:{runId}:{status}:v{rev}` | `/modules/payment/pages/accounting/student-billing-invoicing.php` |
| Billing Correction Requested (`OR-03`) | Officer | All active `accounting_manager` | `mgr-corr-submit:{reqId}` | `/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders` |
| Billing Correction Approved / Rejected (`OR-03`) | Manager | Submitting Officer (`requested_by`) | `off-corr-decision:{reqId}:{status}` | `/modules/payment/pages/accounting/student-billing-invoicing.php` |
| Cashier Sale Void Requested (`OR-04`) | Cashier | All active `accounting_manager` | `mgr-void-submit:{voidId}` | `/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders` |
| Cashier Sale Void Approved / Rejected (`OR-04`) | Manager | Requesting Cashier (`requested_by_user_id`) | `cashier-void-decision:{voidId}:{status}` | `/modules/payment/pages/cashier/school-sale-void-requests.php` |
| Cash Closing Discrepancy Escalated (`SS-BR-11`) | Officer | All active `accounting_manager` | `mgr-closing-escalate:{closingId}` | `/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders` |
| Cash Closing Discrepancy Resolved (`SS-BR-11`) | Manager | Escalating Officer + Cashier | `closing-resolved:{closingId}:{userId}` | `/modules/payment/pages/accounting/collection-reporting-integrated.php` |

**Fail-Safe Invariant:** Notification inserts are wrapped in `try/catch` and use `INSERT IGNORE` — a notification delivery failure NEVER rolls back or blocks any financial commit or approval decision.

---

## 3. Read-Only History Queries (Zero New Tables)

Each approval endpoint exposes a lightweight `history=1` (or `action=recent_decisions`) read-only query gated by the exact same Manager approval permission (`billing.correction.view`, `cashier.void.approve`, `school_sales.closing.resolve`):
- **`OR-03` (`billing-corrections.php`):** Last 20 rows from `billing_correction_requests` where `status IN ('Approved','Posted','Rejected')` ordered by `reviewed_at DESC, request_id DESC`.
- **`OR-04` (`school-sale-voids.php`):** Last 20 rows from `cashier_sale_void_requests` where `status IN ('Approved','Rejected','Executed')` ordered by `reviewed_at DESC, void_request_id DESC`.
- **`SS-BR-11` (`school-sales-daily-closing.php`):** Last 20 rows from `school_sales_daily_closings` where `status IN ('DISCREPANCY_RESOLVED','CLOSED')` and `escalated_at IS NOT NULL` ordered by `resolved_at DESC, closing_id DESC`.

---

## 4. Verification Strategy

A dedicated live MariaDB 11.8.8 TDD regression suite (`tests/phase13b-accounting-manager-workflow-mariadb-regression.php`) will verify:
1. All 8 Manager ↔ Officer ↔ Cashier notification paths write idempotent rows into `payment_notifications` without cross-DB SQL joins or duplicate rows on replay.
2. `student_credit_ledger` query computes exact `CREDIT_DEPOSIT - (CREDIT_APPLICATION + CREDIT_REFUND)` centavos (non-zero when student holds credit).
3. `Recent Decisions` read-only queries return last 20 decided rows for `OR-03`, `OR-04`, and `SS-BR-11` and enforce RBAC (`403` for non-Manager roles).
4. Manager Payment Concerns oversight remains strictly read-only (`$isManagerReadOnly = true`, zero mutation buttons) while rendering accurate SLA at-risk & On-Duty Officer counts.
5. Bulk Billing 7-day expiry countdown (`<= 48h` warning) renders consistently in both Manager & Officer views.
6. Zero regressions across the full existing `34`-suite live MariaDB 11.8.8 CI gate (`scripts/run-phase-gate.php --with-mariadb`).
