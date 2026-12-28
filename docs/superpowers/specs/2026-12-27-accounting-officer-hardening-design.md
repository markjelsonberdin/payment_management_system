# Technical Specification — Accounting Officer Portal Production Hardening

**Date:** 2026-12-27  
**System:** SMS2 Payment Management System — Bestlink College of the Philippines  
**Target Portal:** Accounting Officer Portal (`accounting_officer`)  
**Baseline Commit:** `main` @ `79f12685`  
**Status:** Planning & Specification Only — Zero source-code, database, migration, or configuration changes made.

---

## 1. Purpose & Scope

This specification defines the complete, source-verified remediation architecture for the **Accounting Officer Portal** across **5 isolated batches** (plus final whole-branch verification and adversarial review). It preserves all established business rules, financial records, audit trails, Registrar fail-closed stubs, and protected shared layout components while closing all **5 Critical (P0)**, **7 actionable High (P1)**, and **10 Medium (P2)** findings uncovered in the end-to-end audit.

### Global Invariants & Strict Boundaries
1. **Protected Layout Components Untouched:** NEVER edit `includes/sidebar.php`, `includes/header.php`, `includes/footer.php`, `includes/authentication.php`, `includes/scripts.php`, `includes/layout-start.php`, `includes/layout-end.php`, `config/config.php`, or `modules/payment/pages/mis_admin/*`.
2. **Preserve Registrar Fail-Closed Behavior (`P1-5`):** Do NOT bypass `ProductionBillingStudentContextProvider` or `ProductionReadyBillingCohortProvider` (`HTTP 503 ACADEMIC_SOURCE_UNAVAILABLE` remains intact until live Registrar API integration).
3. **No Scholarship / Discount Features:** Remove legacy `Less Discount` UI from `view-soa.php` and stale `payment.discount` seed from `payment_accounting_officer_grants.sql`; never introduce discount/scholarship controls.
4. **Zero Floating-Point Monetary Math:** All displayed and computed money uses `PaymentMoney` / `LedgerMoney` exact integer centavos (`DECIMAL(10,2)` / `DECIMAL(12,2)`). Zero `(float)` or `floatval()` casts.
5. **Preserve Existing Financial Records & Audit History:** Zero destructive DDL/DML (`DROP`, `TRUNCATE`, `DELETE`). All OR-03 adjustments, allocation reversals, Student Credit entries, Phase 3B concern timelines, and Phase 3C reconciliation events remain strictly append-only.
6. **Gated Delivery:** Execute strictly one stacked batch at a time (`Batch 1` → `Batch 2` → `Batch 3` → `Batch 4` → `Batch 5` → `Final Whole-Branch Gate`). Never merge or push to `origin/main` without explicit user sign-off.

---

## 2. Complete RBAC & API Permission Matrix

### 2.1 Officer Portal Pages & Endpoints

| Surface / Endpoint | Action / Scope | Required Server Permission | Allowed Roles | Explicitly Blocked Roles | Security / Business Rule Enforcement |
|---|---|---|---|---|---|
| `pages/accounting/dashboard-integrated.php` & `api/accounting/officer-dashboard.php` | `GET` | `billing.individual.process` | `accounting_officer` | Manager, Admin, Cashier, Student | Operational metrics only; zero Manager revenue analytics |
| `pages/accounting/student-billing-invoicing.php` | `GET` | `billing.bulk.view` | `accounting_officer` | Admin, Cashier, Student | Tab 1 Bulk OR-05, Tab 2 Individual, Tab 3 G-3 Credit Applications |
| `api/accounting/published-schedule-billing.php` | `POST scope='student'` (`preview` / `generate`) | `billing.individual.process` + CSRF | `accounting_officer` | Manager, Admin, Cashier, Student | **Batch 1:** Legitimate individual student billing preserved |
| `api/accounting/published-schedule-billing.php` | `POST scope='group' \| 'term'` | **BLOCKED (`409 USE_OR05_READY_TO_BILL_FOR_BULK`)** | **None (public HTTP)** | **All roles (incl. Officer)** | **Batch 1 (P0-1):** Forces ALL bulk billing through `ready-to-bill.php` OR-05 Manager approval gate |
| `api/accounting/ready-to-bill.php` | `create_run`, `submit_run`, `revise_run`, `post_run`, `retry_failed` | `billing.bulk.create` / `revise` / `process` / `retry` + CSRF | `accounting_officer` | Manager (approve only), Admin, Cashier | Maker-Checker (`actor_id != managerId && submitted_by != managerId`) |
| `api/accounting/ready-to-bill.php` | `approve_run`, `return_run`, `reject_run` | `billing.bulk.approve` + CSRF | `accounting_manager` | `accounting_officer`, Admin, Cashier | Unchanged — Manager sole approver |
| `pages/accounting/view-soa.php` | `GET` | `billing.individual.review` | `accounting_officer`, `accounting_manager` | Admin, Cashier, Student | **Batch 2:** Hydrated via `StudentBalanceReadModelService::billingSummary()` |
| `api/accounting/billing-corrections.php` | `POST submit` | `billing.correction.request` + CSRF | `accounting_officer` | Manager (approver only), Admin, Cashier | Requires `evidence_reference` (≤120) + `evidence_file_ref` (≤255); `requested_amount >= 0.00` |
| `api/accounting/billing-corrections.php` | `POST approve / reject` | `billing.correction.approve` + CSRF | `accounting_manager` | `accounting_officer` | Maker != Checker (`requested_by != reviewer_id`) |
| `api/accounting/student-credit-requests.php` | `POST submit_application` | `billing.individual.process` + CSRF | `accounting_officer` | Manager, Admin, Cashier | **Batch 2 (P0-4):** Fix swapped args in `notifyStaffWorkflowDecision(int $userId, string $eventKey, ...)` |
| `api/accounting/student-credit-requests.php` | `POST decide` | `billing.correction.approve` + CSRF | `accounting_manager` | `accounting_officer`, Cashier | Maker != Checker; notifies Officer/Cashier on decision |
| `api/accounting/payment-concern-workspace.php` | `GET overview / detail / availability` | `payment_concern.view` / `payment.concern.view` | `accounting_officer`, `accounting_manager` (read-only) | Admin (availability override only), Cashier, Student | Manager is strictly read-only |
| `api/accounting/payment-concern-workspace.php` | `POST confirm_bank_checked_no_match` | **`payment_concern.bank_link` / `payment.concern.verify`** + CSRF | `accounting_officer` | **`accounting_manager` (FIXED P0-2)**, Admin, Cashier | **Batch 1 (P0-2):** Remove `'payment.concern.review'` fallback (which aliased to `'payment.concern.view'`) |
| `api/accounting/payment-concern-workspace.php` | All other mutating POST actions (see §3) | Granular `payment_concern.*` + CSRF | `accounting_officer` (excl. `admin_override_availability`) | `accounting_manager`, Cashier, Student | Enforced per §3 matrix |
| `api/accounting/bank-reconciliation.php` | `GET` read actions | `payment.reconciliation.view` | `accounting_officer`, `accounting_manager` | Admin, Cashier, Student | View-only users see read-only UI (**Batch 4 P1-8**) |
| `api/accounting/bank-reconciliation.php` | `POST evaluate_row / confirm_match / investigate_exception / link_concern` | `payment.reconciliation.process` + CSRF | `accounting_officer` | Manager, Admin, Cashier | No second-person approval per Phase 3C spec |
| `api/accounting/bank-reconciliation.php` | `POST unlink_match / mark_not_applicable / complete_statement / reopen_statement` | `payment.reconciliation.unlink` / `not_applicable` / `complete` / `reopen` + CSRF | `accounting_officer` | Manager, Admin, Cashier | Granular capability flags exported to UI (**Batch 4**) |
| `api/cashier/school-sales-daily-closing.php` | `POST verify_closing` | **`payment.reconciliation.process`** + CSRF | `accounting_officer` | View-only recon users (**FIXED P1-6**), Cashier, Admin | **Batch 1 (P1-6):** Replace read-only `payment.reconciliation.view` with `payment.reconciliation.process` |

---

## 3. Phase 3B Payment Concern State-Transition & Action-Permission Matrix (`Batch 3`)

### 3.1 Canonical 7 Workflow Statuses & SLA Rules (`PaymentConcernWorkflowService.php`)
Statuses: `Submitted`, `Under Review`, `Waiting for Student`, `Waiting for Bank Verification`, `Needs Manual Verification`, `Resolved`, `Rejected`.

- **3-Business-Day SLA Clock:** Active during `Submitted`, `Under Review`, and `Needs Manual Verification`; **PAUSED** during `Waiting for Student` and `Waiting for Bank Verification`; **COMPLETED** on `Resolved` / `Rejected`; **RESUMED** on `Reopen`.
- **Manual OCR Rule (Strictly Preserved):** OCR runs ONLY on explicit Officer click (`ocr-scan.php`). Verified fields (`verified_amount`, `verified_reference`, `verified_channel`, `verified_date`) MUST start blank or from prior **Officer-verified** values (`pcw.verified_*`), **NEVER pre-populated from OCR columns (`extracted_amount`, `ocr_ref`, `bank_name`, `transaction_date`)**.
- **AUB as Source of Proof & Option A Approval Boundary:**
  - Unposted bank-verified payment: Officer links AUB bank statement row → records verified details → `apply_to_billing` posts through `InProcessPaymentLedger` (`CONCERN`, key `concern:{id}`) directly (no second-person approval).
  - Already-posted financial correction: Officer triggers `initiate_financial_correction` → delegates to OR-03 `BillingCorrectionRequestService` → requires independent **Accounting Manager approval** AND sends bell notification via `PaymentNotificationService::notifyAccountingManagers()` (**P1-3**).
- **Legacy `POST` Path Retirement (`payment-concern-portal.php:27-57`):** Remove the legacy server-side `PaymentConcernService::verifyConcern()` POST handler from `payment-concern-portal.php` (all Officer mutations route exclusively through authenticated JSON `api/accounting/payment-concern-workspace.php`).

### 3.2 Action-Permission & State-Transition Matrix

| Action (`payment-concern-workspace.php`) | HTTP | Required Permission | Valid From Statuses | Target Status / Effect | SLA Effect | UI Control in Batch 3 |
|---|---|---|---|---|---|---|
| `set_availability` | POST | `payment_concern.review` / `payment.concern.decision` / `verify` | Any (staff profile) | Sets Officer `Active` / `Busy` / `On Leave` / `Inactive` (triggers FIFO Unassigned Queue wakeup on `Active`) | N/A | Header availability toggle (hydrated from `GET ?action=availability` on load!) |
| `request_information` | POST | `payment_concern.request_information` / `payment.concern.decision` | `Submitted`, `Under Review`, `Needs Manual Verification` | → `Waiting for Student` | **Pause SLA** | Review modal "Request Info" section |
| `mark_waiting_bank` | POST | `payment_concern.review` / `payment.concern.decision` | `Submitted`, `Under Review`, `Needs Manual Verification` | → `Waiting for Bank Verification` | **Pause SLA** | Review modal "Wait for AUB Bank" action |
| `evaluate_bank_match` | POST | `payment_concern.bank_link` / `payment.concern.evidence.review` | Open statuses | Computes candidate AUB bank rows & duplicate HelloMoney warnings | Unchanged | Review modal "Evaluate AUB Match" button |
| `bank_search` | GET | `payment_concern.bank_link` / `payment.concern.verify` | Open statuses | Searches unmatched AUB `bank_statement_rows` | Unchanged | Review modal "Search AUB Rows" panel |
| `link_bank_transaction` | POST | `payment_concern.bank_link` / `payment.concern.verify` | Open statuses | Links `bank_statement_row_id` (1-to-many allowed, flagged) | Unchanged | Candidate / search result "Link Bank Row" button |
| `confirm_bank_checked_no_match` | POST | **`payment_concern.bank_link` / `payment.concern.verify`** | `Waiting for Bank Verification`, `Under Review` | → `Needs Manual Verification` | **Resume SLA** | Review modal "Confirm Bank Checked — No Match" |
| `record_verified_details` | POST | `payment_concern.verify` / `payment.concern.verify` | Open statuses | Saves Officer-verified amount/ref/channel/date (never auto-filled from OCR) | Unchanged | Review modal Verified Details form (empty unless already Officer-verified) |
| `billing_preview` | GET | `payment_concern.verify` / `payment.concern.verify` | Open statuses | Loads student's eligible billings via service (replaces unbounded `SELECT * FROM billing`!) | Unchanged | Review modal Apply-to-Billing dropdown (lazy-loaded on modal open!) |
| `apply_to_billing` | POST | `payment_concern.verify` / `payment.concern.verify` | Open statuses (requires verified details + review confirm) | Posts unposted payment via `InProcessPaymentLedger` (`concern:{id}`) | Unchanged | Review modal "Apply Verified Payment to Billing" |
| `initiate_financial_correction` | POST | `payment_concern.financial_correction` / `billing.correction.request` | Open statuses | Creates OR-03 request (`PendingManagerReview`) + **notifies Accounting Managers (P1-3)** | Unchanged | Review modal OR-03 drawer/form with student billing-item picker & auto-attached receipt ref |
| `reassign` | POST | `payment_concern.reassign` / `payment.concern.decision` | Open statuses | Reassigns handler to another on-duty Officer (reason required) | Unchanged | Review modal "Reassign" control |
| `escalate` | POST | `payment_concern.escalate` / `payment.concern.decision` | Open statuses | Flags escalation + timeline audit entry (reason required) | Unchanged | Review modal "Escalate" control |
| `resolve` | POST | `payment_concern.resolve` / `payment.concern.verify` | Open statuses (guards satisfied) | → `Resolved` (summary required) | **Stop SLA** | Review modal "Resolve Concern" action |
| `reject` | POST | `payment_concern.reject` / `payment.concern.decision` | Open statuses | → `Rejected` (reason required) | **Stop SLA** | Review modal "Reject Concern" action |
| `reopen` | POST | `payment_concern.resolve` / `payment.concern.decision` | `Resolved`, `Rejected` | → `Under Review` (reason required; preserves prior resolution history) | **Resume SLA** | Closed-concern "Reopen" action |

---

## 4. OR-03 / G-3 Balance Integration & Reconciliation Architecture (`Batch 2`)

### 4.1 Authoritative Equations (`StudentBalanceReadModelService::billingSummary()`)
All balances on `view-soa.php` and `BillingService::getBillingData()` MUST derive from `StudentBalanceReadModelService::billingSummary($billingId)` using exact integer centavos (`PaymentMoney`):

- `Effective Item Amount = max(0, Original Item Amount + Posted Debit Adjustments − Posted Credit Adjustments)`
- `Net Item Paid = max(0, Official Verified Payment Allocations − Posted Allocation Reversals)`
- `Item Outstanding = max(0, Effective Item Amount − Net Item Paid − Posted Credit Applications)`
- `Billing Effective Total = sum(Effective Item Amount)`
- `Billing Outstanding = max(0, Billing Effective Total − Historical Discount − sum(Net Item Paid) − sum(Credit Applications))`
- `Available Student Credit = max(0, Posted Credit Deposits − Posted Credit Applications − Posted Refunds)` (retrieved separately via `StudentCreditLedgerService::studentCreditBalance($studentId)` — never netted as a negative invoice!).
- **Pending Guard:** `PendingManagerReview` or `ApprovedPendingPosting` OR-03 requests and `Pending` G-3 requests NEVER alter displayed balances until `Posted` / `Executed`.

### 4.2 SOA Presentation Changes (`view-soa.php`)
- **Remove legacy `Less Discount` row** (`view-soa.php:122-125`). (Historical DB `discount_amount` column remains untouched in the database for historical integrity, never surfaced as an active discount workflow.)
- Display exact centavo-formatted (`PaymentMoney::formatPeso()`) summary rows:
  1. Original Assessed Total
  2. Posted OR-03 Adjustments (Net Debit / Credit, shown when non-zero)
  3. Effective Total Due
  4. Less: Verified Payments Applied (Net of Allocation Reversals)
  5. Less: Student Credit Applied (G-3, shown when non-zero)
  6. **Outstanding Balance Due**
  7. Separate non-netted callout when `available_credit_centavos > 0`: *"Available Student Credit Balance (G-3): ₱X.XX"*
- Per-item table shows Original Amount, Posted Adjustments (if any), Effective Amount, Paid/Credited, and Item Outstanding — all formatted via `PaymentMoney::formatPeso()` (zero `(float)` casts).
- Fix OR-03 Correction Request form on `view-soa.php` + `billing-correction-request.js`:
  - Add required `evidence_reference` (`maxlength="120"`, e.g. Memo / Receipt / Ticket Reference) and `evidence_file_ref` (`maxlength="255"`, e.g. Document / Receipt File Reference) inputs.
  - Set `min="0.00"` (allowing valid `₱0.00` full-fee reversals).
  - Replace stale "not yet deployed" text (`view-soa.php:154`) with accurate live OR-03 Manager-approval workflow copy.

### 4.3 OR-03 / G-3 Reconciliation Test Plan (`tests/phase16b-accounting-officer-batch2-mariadb-regression.php`)
On disposable MariaDB 11.8.8 schemas (`p16b_core_test`, `p16b_pay_test`):
1. Seed a student billing with 2 items (`₱5,000.00` Tuition + `₱1,500.00` Lab = `₱6,500.00`) and post a `₱5,000.00` official Verified payment.
2. Submit an OR-03 correction reducing Lab from `₱1,500.00` → `₱0.00` (tests `min="0.00"` full reversal) with `evidence_reference` + `evidence_file_ref`; verify while `PendingManagerReview` that `BillingService::getBillingData()` still shows Effective `₱6,500.00` / Outstanding `₱1,500.00`.
3. Manager approves & posts OR-03 → verify `BillingService::getBillingData()` matches `StudentBalanceReadModelService::billingSummary()` to the exact centavo: Effective `₱5,000.00`, Net Paid `₱5,000.00`, Outstanding `₱0.00`.
4. Submit a second OR-03 reducing Tuition from `₱5,000.00` → `₱3,500.00` (creating `₱1,500.00` allocation reversal → `₱1,500.00` `CREDIT_DEPOSIT` in `student_credit_ledger`) → verify `BillingService` shows Effective `₱3,500.00`, Net Paid `₱3,500.00`, Outstanding `₱0.00`, and separate Available Student Credit `₱1,500.00`.
5. Bill a second term (`₱2,000.00`), Officer submits G-3 `CREDIT_APPLICATION` (`₱1,500.00`), Manager approves → verify:
   - Term 2 `BillingService` shows Effective `₱2,000.00`, Credit Applied `₱1,500.00`, Outstanding `₱500.00`, Available Credit `₱0.00`.
   - **`payment_notifications` receives an actual bell notification row for the Officer** (proving `P0-4` swapped-args fix!) and for the Manager when Cashier executes a refund!
6. Assert `officer-student-credits.js` uses `actionLabel:` (not `confirmText:`), zero `Less Discount` in `view-soa.php`, and zero `(float)` casts in `view-soa.php`.

---

## 5. Database Migration, Service-Account Grants & Rollback Strategy

### 5.1 Database Schema Impact
- **ZERO new tables and ZERO schema ALTERs are required for Batches 1–5!** All required tables (`payment_concern_workflows`, `bank_statement_rows`, `bank_statement_row_concerns`, `billing_adjustments`, `billing_allocation_reversals`, `student_credit_ledger`, `student_credit_requests`, `payment_notifications`) already exist in Production `payment_db` and `staging_payment_schema.sql`.
- **Stale Seed Cleanup (`Batch 4`):** Remove legacy `('accounting_officer', 'payment.discount', 1)` line from `modules/payment/database/migrations/payment_accounting_officer_grants.sql:10` so fresh seed runs never grant the removed discount capability.

### 5.2 Least-Privilege Service-Account Grants (`Batch 4`, `database/migrations/d4-ten-service-db-users.sql`)
- Add **only** the exact missing privilege:
  ```sql
  GRANT INSERT ON `payment_db`.`payment_notifications` TO 'svc_financial_core'@'%';
  ```
- Verify via real MariaDB 11.8.8 `svc_financial_core` connection that notification inserts from `ready-to-bill.php`, `billing-corrections.php`, and `student-credit-requests.php` succeed while V-01 (`payments`/`payment_allocations`/`payment_posting_keys` owned solely by `svc_financial_core`) and zero-DDL invariants remain 100% intact.
- **Architectural Boundary Note (`svc_evidence`):** Do NOT grant `svc_evidence` direct write privileges to `payments` or `payment_allocations` (which would violate V-01!). Document clearly in `d4-ten-service-db-users.sql` that `PaymentConcernWorkflowService::applyToBilling()` runs inside the monolith/Financial Core write path until Phase 7's internal HTTP call to `svc-financial-core` replaces in-process `InProcessPaymentLedger`.

### 5.3 Rollback Strategy (Zero Data Loss)
- Because Batches 1–5 introduce **zero destructive DDL and zero schema changes**, rolling back any batch or the merged release is an instantaneous `git revert -m 1 <merge-sha>` on `main` with zero database downtime and zero data loss.

---

## 6. Exact File-Level Change Inventory (Across All 5 Batches)

| Batch | Files Modified / Created | Purpose |
|---|---|---|
| **Batch 1 — P0 Security & RBAC** (`feat/officer-batch-1-rbac-security`) | `modules/payment/api/accounting/published-schedule-billing.php`<br>`modules/payment/api/accounting/payment-concern-workspace.php`<br>`modules/payment/api/cashier/school-sales-daily-closing.php`<br>`tests/helpers/published-billing-api-checks.php`<br>`tests/phase16a-accounting-officer-batch1-mariadb-regression.php` *(new)*<br>`scripts/run-phase-gate.php` | Lock `published-schedule-billing.php` to `scope='student'` (`409 USE_OR05_READY_TO_BILL_FOR_BULK` for bulk scopes) while preserving individual student billing; remove `payment.concern.review` fallback on `confirm_bank_checked_no_match`; guard `verify_closing` with `payment.reconciliation.process`. |
| **Batch 2 — P0 Broken Flows & SOA Integrity** (`feat/officer-batch-2-soa-credits`) | `modules/payment/includes/BillingService.php`<br>`modules/payment/pages/accounting/view-soa.php`<br>`modules/payment/assets/js/billing-correction-request.js`<br>`modules/payment/api/accounting/student-credit-requests.php`<br>`modules/payment/assets/js/officer-student-credits.js`<br>`modules/payment/pages/accounting/student-billing-invoicing.php` *(cache-buster)*<br>`tests/phase16b-accounting-officer-batch2-mariadb-regression.php` *(new)*<br>`scripts/run-phase-gate.php` | Wire `StudentBalanceReadModelService::billingSummary()` into `BillingService` & `view-soa.php`; remove `Less Discount`; add `evidence_reference` + `evidence_file_ref` + `min="0.00"` + updated copy to OR-03 SOA form; fix swapped `(int, string)` args in `student-credit-requests.php:260,300`; fix `confirmText → actionLabel` + stable retry idempotency key in `officer-student-credits.js`. |
| **Batch 3 — P1 Payment Concern Phase 3B Unification** (`feat/officer-batch-3-concerns-3b`) | `modules/payment/pages/accounting/payment-concern-portal.php`<br>`modules/payment/assets/js/payment-concern-workspace.js`<br>`modules/payment/api/accounting/payment-concern-workspace.php`<br>`modules/payment/api/view-receipt.php`<br>`tests/phase16c-accounting-officer-batch3-mariadb-regression.php` *(new)*<br>`scripts/run-phase-gate.php` | Retire legacy `verifyConcern()` POST path; stop OCR pre-filling verified fields; wire full Phase 3B workspace actions (`request_information`, `mark_waiting_bank`, `confirm_bank_checked_no_match`, `bank_search`, `link_bank_transaction`, `record_verified_details`, `apply_to_billing`, `reassign`, `escalate`, `resolve`, `reject`, `reopen`); notify Managers on concern-originated OR-03; replace unbounded `SELECT * FROM billing` with lazy `billing_preview`; fix `$activePage`, KPI double-counting, live availability badge init, OR-03 billing-item picker + auto-attached receipt ref, `view-receipt.php?download=1`, and 9 `(float)` casts → `PaymentMoney::formatPeso()`. |
| **Batch 4 — P1 Bank Recon, Reporting & D-4 Grants** (`feat/officer-batch-4-recon-grants`) | `modules/payment/includes/AccountingReportingPageService.php`<br>`modules/payment/pages/accounting/bank-reconciliation.php`<br>`modules/payment/assets/js/bank-reconciliation-workspace.js`<br>`database/migrations/d4-ten-service-db-users.sql`<br>`modules/payment/database/migrations/payment_accounting_officer_grants.sql`<br>`tests/phase16d-accounting-officer-batch4-mariadb-regression.php` *(new)*<br>`scripts/run-phase-gate.php` | Accept Phase 3C statement statuses (`In Progress`, `Completed`, `Reopened`, `Processed`) in `AccountingReportingPageService.php:67`; add transaction pagination controls, `investigate_exception` + `evaluate_row` UI, actual centavo discrepancy check on manual payment search, and granular client capability gating in `bank-reconciliation.php`/JS; grant `INSERT ON payment_notifications` to `svc_financial_core`; remove stale `payment.discount` seed. |
| **Batch 5 — P2 Dashboard, Deep-Links, Zero-Float & Dark Mode** (`feat/officer-batch-5-dashboard-polish`) | `modules/payment/includes/AccountingOfficerDashboardService.php`<br>`modules/payment/pages/accounting/dashboard-integrated.php`<br>`modules/payment/assets/js/accounting-officer-dashboard.js`<br>`modules/payment/assets/js/billing-invoicing.js`<br>`modules/payment/api/search-student.php`<br>`modules/payment/api/accounting/ready-to-bill.php` *(notif URL)*<br>`modules/payment/api/accounting/billing-corrections.php` *(notif URL)*<br>`modules/payment/pages/accounting/view-soa.php` *(breadcrumb, dark mode, `@media print`, remove stray comment)*<br>`modules/payment/pages/accounting/payment-history-ledger-system.php`<br>`modules/payment/api/export-history.php`<br>`tests/phase16e-accounting-officer-batch5-mariadb-regression.php` *(new)*<br>`scripts/run-phase-gate.php` | Wire `run_id` & `bulk_status` URL deep-links (using canonical OR-05 statuses); fix Dashboard `OPEN` term default, Individual assessment trend (`billing` table), `attention()` workflow concern count, and `Summer Term` labels; filter `search-student.php` `existing_billing_id` by open term; eliminate remaining `(float)` casts in `export-history.php` & `AccountingReportingPageService.php`; fix `view-soa.php` 404 breadcrumb, dark mode & `@media print`; clean light-only classes & `fas` sort icons in `payment-history-ledger-system.php`; dark-mode Chart.js theme colors. |

---

## 7. Optional Minimal Features (High-ROI, Zero Bloat — Opt-In Only)

Per your question (*"ano pa yung maiimproved natin and yung pwede nating mailagay na minimal features jan?"*), these 4 lightweight additions require **zero new tables**, **zero new financial rules**, and **zero workflow bloat** — strictly operational quality-of-life improvements for Accounting Officers (we will include ONLY the ones you approve):

1. **SOA "Print Statement" Clean Print Mode (`@media print` + Print Header) in `view-soa.php` (already in Batch 5):** One-click clean print layout that automatically hides sidebar, topbar, breadcrumbs, and the internal OR-03 correction form while printing a crisp Bestlink College SOA with Effective Total, Paid, Credit Applied, and Balance Due.
2. **Notification Deep-Link Precision (`ready-to-bill.php` & `billing-corrections.php` → Batch 5):** When Manager approves/returns a Bulk Billing Run or OR-03 Correction, clicking the Officer's bell notification jumps straight to `?tab=bulk&run_id={id}` or `view-soa.php?id={billing_id}` instead of landing on a bare page.
3. **Payment Concern Queue Quick Filter Pills (`Assigned to Me` / `Unassigned Queue` / `SLA At-Risk` — 10 lines on `payment-concern-portal.php`, Batch 3):** Uses existing `GET ?action=overview&mine=1&status=...` backend filters so an Officer can immediately isolate their own assigned concerns or SLA-approaching cases without scrolling the whole queue.
4. **Bank Reconciliation Quick CSV Export of Unmatched Exceptions (optional tiny add-on in Batch 4):** Lets an Officer download only the currently filtered Unmatched/Exception bank rows as CSV for AUB bank follow-up (client-side CSV from loaded rows or read-only query, zero new backend mutations).

---

## 8. Independent Review & Final Release Gate

- **Per-Batch Gate:** Every batch (`Batch 1` → `Batch 5`) commits on its own stacked feature branch, passes targeted live MariaDB 11.8.8 regression + full Unified CI Gate (`scripts/run-phase-gate.php --with-mariadb`), and passes an independent **Spec Compliance + Code Quality Task Reviewer** (`Spec ✅` + `Approved`, 0 Critical/Important) before starting the next batch.
- **Final Release Gate (Post-Batch 5):**
  1. Full Unified MariaDB 11.8.8 CI Gate (`48 PASSED, 0 SKIPPED, 0 FAILED`) + dedicated Phase 7 (`payment-concern`), Phase 8 (`bank-reconciliation`), Phase 11C/11E (`UI`), Phase 13B/13C (`OR-03`/`G-3`), and `billing-published-schedule-writer` (`172/172` with CGI RBAC).
  2. Independent Adversarial Whole-Branch Code Review (`pro` model) over `main..HEAD` verifying RBAC, zero floats, Maker-Checker integrity, Phase 3B/3C compliance, D-4 grants, dark mode, and protected-file isolation (`APPROVED` required).
  3. Explicit user sign-off via `finishing-a-development-branch` before merging `--no-ff` into `main`, re-verifying the full gate on merged `main`, and pushing to `origin/main`.
