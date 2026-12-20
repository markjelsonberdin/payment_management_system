# SMS2 Payment Management System — Master Rebuild Vision & Execution Blueprint

**Version:** 2.0  
**Date:** 2026-12-20  
**Active Branch:** `full-fcking-rebuild-deadline-before-january` (cut from `rebuild/future-payment-system` @ `7271b102`)  
**Production Main Baseline (DO NOT MODIFY UNTIL READY):** `origin/main` (`6b8cdf3b` / HostForge deployment `#172`–`#173`)  
**Target Milestone:** Complete functional rebuild, polished business logic, and microservices-ready boundaries prior to cross-group integration before January.

---

# 1. Strategic Vision

The SMS2 Payment Management System (PMS) rebuild transitions the system from a legacy PHP monolith with inconsistent calculation paths and outdated role assumptions into a **high-integrity, microservices-first financial platform** (ADR-001 Hybrid) ready for reliable integration with:
- **SMS2 Core** (staff portal integration & notifications)
- **Registrar System** (authoritative student master data, program/year-level codes, eligibility cutoffs)
- **Enrollment System** (students at Payment step, enrollment completion callbacks)
- **Student Portal** (external consumer via authenticated `/api/v1/me/...` REST endpoints)
- **External Providers** (PayMongo QR Ph webhooks, Google Cloud Vision OCR, AUB Bank CSV imports, SMTP)

**Core Engineering & Governance Principles:**
1. **Six Canonical Roles:** `mis_admin`, `accounting_admin`, `accounting_manager`, `accounting_officer`, `cashier`, and `student`. (`accounting_manager` is an active, required role across Billing, OR-03 Adjustments, Refunds/Reversals, and School Sales Voids/Refunds.)
2. **Exact-Centavo / Decimal-Safe Money:** Zero PHP floating-point arithmetic in any financial calculation, validation, allocation, or reporting path.
3. **Immutable Append-Only Financial Records:** Posted billings, payments, allocations, and receipts are never overwritten or deleted; all corrections to posted records use append-only compensating adjustments under OR-03 Maker-Checker controls (Accounting Officer/Staff maker -> Accounting Manager checker, zero monetary threshold).
4. **Microservices-First Bounded Contexts (ADR-001 Hybrid):** Every bounded context owns its tables and exposes explicit contracts (`PHP interface` in-process during transition -> `/internal/v1` REST or outbox events upon extraction).
5. **Production Safety:** `main` remains untouched and deployed on HostForge until all features, migrations, and regression tests pass in isolated MariaDB 11.8.8 environments.

---

# 2. Authoritative Business Specifications

All development on this branch is governed by these English specifications:

| Domain | Authoritative Document | Key Locked Rules |
|---|---|---|
| **Accounting Authority & RBAC** | [accounting-authority-and-rbac-decisions.md](accounting-authority-and-rbac-decisions.md) | OR-01..OR-05: 6 canonical roles, `accounting_manager` owns Bulk Billing approval (`billing.bulk.approve`), Cashier void/refund approval, and OR-03 posted corrections. |
| **Overall Billing Process** | [sms2-billing-process.md](sms2-billing-process.md) | Separate Individual vs Bulk Billing; automatic Registrar retrieval + 24h configurable freshness; frozen submission snapshots; run-level Manager approval; 7-day expiration; atomic all-or-nothing posting; Supplemental runs; OR-03 controls; Student Credit never auto-expires; as-of reporting (`Asia/Manila`). |
| **Fee Setup** | [sms2-fee-setup-specification.md](sms2-fee-setup-specification.md) | Hierarchy: `AY + Semester -> Fee Category (Academic/Non-Academic) -> Fee Group -> Fee Type -> Fee Version`; all fees Mandatory; Standard & One-Time only; Accounting Admin exclusively manages & activates (no Manager approval); activation never auto-bills. |
| **School Sales** | [school-sales-business-rules.md](school-sales-business-rules.md) | Cash-only (PayMongo excluded, no partial payments); Admin owns flexible categories/catalog/effective-dated pricing/inventory config; Cashier owns checkout/receipts/closing; Officer verifies daily cash reconciliation; Accounting Manager approves voids/refunds and escalated discrepancies. |
| **Payment Concerns & OCR** | [sms2-payment-concern-specification.md](sms2-payment-concern-specification.md) | 7 concern categories; AUB CSV is source of truth; Manual Google Vision OCR only; Staff availability (`Available`/`Busy`/`Offline`) + lowest-workload/FIFO auto-assignment; Allow+Flag duplicates; 3-business-day SLA with pause/resume; `Apply to Billing` for unposted bank-verified payments (no 2nd-person approval); OR-03 Manager approval for already-posted record corrections (Option A). |
| **OR-03 Money & Adjustments** | [or03-financial-calculation-foundation.md](or03-financial-calculation-foundation.md) & [or03-financial-adjustment-technical-specification.md](or03-financial-adjustment-technical-specification.md) | Exact centavos, effective assessed amount, net allocations, separate Student Credit ledger, immutable posting events, as-of snapshots. |
| **Architecture & APIs** | [LOGICAL_SYSTEM_ARCHITECTURE.md](payment-rebuild/05-architecture/LOGICAL_SYSTEM_ARCHITECTURE.md), [API_CONTRACT_CATALOGUE.md](payment-rebuild/05-architecture/API_CONTRACT_CATALOGUE.md), [DATA_OWNERSHIP_MATRIX.md](payment-rebuild/05-architecture/DATA_OWNERSHIP_MATRIX.md), [SECURITY_ARCHITECTURE.md](payment-rebuild/05-architecture/SECURITY_ARCHITECTURE.md) | 10 target services + API Gateway, HMAC-signed S0-7 service identity, `/api/v1` external contracts, `/internal/v1` service contracts, strict table ownership. |

---

# 3. Current System Inventory: What Is Built vs. What Remains

## 3.1 Already Built on This Branch (`rebuild/future-payment-system` @ `7271b102`)

| Area | Implemented Components & Verified Work |
|---|---|
| **Fee Setup v2 (Backend + UI)** | Academic Term lifecycle service & API (`FS-T4`, `FS-T5b`), Fee Catalogue service & API (`FS-T6`, `FS-T7`), Fee Schedule Versions & Copy Schedule (`FS-T8`, `FS-T9`), read-only legacy Fee Setup guard (`FS-T10`), `PublishedFeeScheduleReader` (`FS-T11`), full Fee Setup UI redesign (`FS-UI-R1` parts 1–3, WCAG AA contrast, responsive light/dark). |
| **Billing Snapshot & Allocation** | Migration C (`FS-T12`: immutable `billing_items` snapshots, append-only `one_time_fee_ledger`, `RESTRICT` FK), Published Schedule Writer (`FS-T13a`), Snapshot Allocation Order & TU-1/TU-2 tuition priority rules (`FS-T14` / `FS-T14-R`). |
| **Ledger Posting Contract** | `PaymentLedgerPosting` / `InProcessPaymentLedger` (`S0-2a` PayMongo webhook centavo-exact idempotent posting, `S0-2b` Cashier walk-in posting, `S0-2b2a` stored allocation selections + PHP 1,000 enrollment minimum, `S0-2c` Payment Concern posting via `concern:{id}`). |
| **Concurrency & Error Safety** | MariaDB 11.8.8 snapshot-isolation lock ordering (`D-1`, `D-1b` gapless OR sequence under concurrent cashiers), `PaymentSafeError` correlation-ID error sanitization (`D-1c`). |
| **RBAC Baseline** | `RBAC-EV` regression suite, `report.admin_dashboard.view`, CLI exit-code test hardening (`T-SUITE-2`). |

## 3.2 Built on Other Unmerged Branches / Worktrees (Must Be Audited & Integrated Into This Branch)

| Source Branch / Worktree | Unmerged Assets to Integrate |
|---|---|
| **`origin/feat/or03-money-core-2026-12-14`** *(+170 commits)* | `PaymentMoney.php` (exact-centavo Money core), `BillingCorrectionRequestService.php` (OR-03 correction workflow), `CashierSaleVoidService.php` (OR-04 Cashier void approval), `ManagedBillingRunService.php` draft revision history & bulk approval, `pages/accounting_manager/dashboard.php`, `pages/cashier/school-sale-void-requests.php`, 4 SQL migrations, 4 regression suites. |
| **`origin/features/accounting-manager-bulk-approval-2026-12-14`** *(+63 commits)* | `pages/accounting_manager/bulk-billing-approvals.php` (Manager approval queue UI), revocation-protection guard for `billing.bulk.approve` in permission editor, guarded rollback SQL & regression tests. |
| **`origin/security/s0-7-service-identity`** | `ServiceRequestAuthentication.php` (426-line HMAC-SHA256 inter-service & external API authentication library) + `tests/payment-service-identity-regression.php`. |
| **`D:\Payment-Rebuild-Lab\workspace\fs-t13b-ready-to-bill`** *(UNCOMMITTED LOCAL WORK!)* | FS-T13b Ready-to-Bill intake API (`ready-to-bill.php`), `includes/billing/ready/`, migrations, CSS, `FS-T13b_READY_TO_BILL_REPORT.md`, and 5 regression suites — **must be committed/preserved before any folder cleanup**. |
| **`origin/sdd/specs-wave-1-2`** & **`origin/claude/adoring-shannon-5re0km`** | BPMN / Draw.io diagrams (`DG-07`, `DG-08`, To-Be Fee Setup & Billing BPMN) and Chapter 4 capstone documentation plan. |

## 3.3 Remaining Rebuild Work Before Merging to `main` & Group Integration

### A. Backend Functions & Financial Engine
1. **Merge & Reconcile `accounting_manager` + `PaymentMoney` + OR-03/OR-04 Core:** Integrate `feat/or03-money-core-2026-12-14` and `features/accounting-manager-bulk-approval-2026-12-14` onto this branch and run full MariaDB 11.8.8 regression tests.
2. **Bulk Billing Complete Lifecycle:** Frozen snapshot hash, 24h configurable Registrar freshness check, automatic duplicate student exclusion report, returned individual assessment hold, 7-day approval expiration, atomic all-or-nothing posting with idempotent retry, and Supplemental Bulk Billing runs.
3. **OR-03 Adjustment Posting & Student Credit Engine:** Full compensating adjustment ledger, separate non-expiring `student_credit` ledger with aging/unclaimed reporting, and shared exact-centavo balance read model across SOA, Cashier, Online Payment, and Historical As-Of Reports (`Asia/Manila`).
4. **School Sales Rebuild:** Flexible non-hardcoded product categories & category-specific product attributes, effective-dated pricing, eligibility rules, inventory stock-in/deduction/manual adjustment/low-stock movement ledger, strict Cash-Only checkout, daily cash closing & Officer reconciliation verification (`Expected = Opening + Cash Sales - Approved Refunds`), and Accounting Manager void/refund approval + resellable inspection restock.
5. **Payment Concern Rebuild:** 7 concern categories, `Available`/`Busy`/`Offline` staff availability + Admin override + logout auto-offline, lowest-workload + FIFO queue auto-assignment, manual-only Google Vision OCR scan/rerun, AUB CSV automatic matching + `Needs Manual Verification` + CSV-import retry notifications, Allow+Flag duplicate HelloMoney detection, 3-business-day SLA pause/resume, `Apply to Billing` (unposted) vs OR-03 Manager-approved Correction Modal (posted), and 10 `payment_concern.*` capabilities.
6. **Remaining Ledger Writers (`S0-2d`/`S0-2e`):** Move remaining direct `payments` writers (online QR creation, frozen student-portal endpoints) onto `PaymentLedgerPosting` and eliminate remaining legacy floats (`FeeSetupService`, `PaymentSecurityService`, `ConvenienceFeeService`).

### B. Frontend UI/UX
1. **Accounting Manager Portal:** Unified dashboard, Bulk Billing Approval Queue (financial summary, student breakdown, exclusion/duplicate/validation reports, approve/return with mandatory remarks), OR-03 Posted Correction Approval Queue, School Sales Refund/Void Approval Queue.
2. **Fee Setup Alignment:** Align desktop terminology (`Academic Year + Semester -> Fee Category -> Fee Group -> Fee Type -> Fee Version`), explicit `Laboratory Fee` / `RFID Fee` / `SSC Membership` Non-Academic Fee Groups, deliberate `Save Draft` vs `Activate`.
3. **Payment Concern Split Review Workspace:** Left panel (zoomable receipt/evidence viewer), Right panel (separated Student-Submitted vs Accounting-Verified fields, manual OCR button, AUB match selector, contextual action bar, chronological timeline, separate Financial Correction Modal).
4. **School Sales & Cash Closing UI:** Admin flexible catalog & inventory stock movement screens; Cashier Cash-Only POS checkout, refund/void request screen, and daily cash closing form; Officer cash reconciliation verification screen.
5. **Design System Consistency:** Keep `pms-ui` standards, light/dark WCAG AA contrast, pop-up dialogs instead of alert banners, and responsive layouts.

### C. Security & RBAC
1. **Unified 6-Role Server-Side RBAC:** Enforced on every web route and REST endpoint; zero UI-only guards; immutable `billing.bulk.approve` lock to `accounting_manager`.
2. **S0-7 Service Identity:** Integrate `ServiceRequestAuthentication.php` (HMAC-SHA256 signed requests, `X-Client-Id`, `X-Timestamp`, `Idempotency-Key`, `X-Student-Ref` delegated assertions) across `/api/v1` and `/internal/v1`.
3. **Security Hardening Backlog:** Remove CSP `'unsafe-inline'` (nonces/external scripts), verify HSTS on HostForge, split production deploy vs runtime MariaDB users (`D-4`), and close the 6 RB-7 audit-denial logging gaps.

### D. Integrations, APIs & Microservices Architecture
1. **External `/api/v1` REST Contracts (Ready for Other Capstone Groups):**
   - **Student Portal (`/api/v1/me/...`):** Balances by term + consolidated total + Student Credit, SOA, payment history, PayMongo QR Ph intent creation, Payment Concern submission & status.
   - **Registrar (`/api/v1/registrar/...` & outbound client):** Canonical student profiles, program/year-level codes, official enrollment eligibility & cutoffs (24h freshness tracking).
   - **Enrollment (`/api/v1/enrollment/payment-step-events`):** Intake of students at Payment step and `payment.posted` completion callback.
   - **SMS2 Core (`/api/v1/notifications`):** Staff/student notifications and transitional identity bridge.
2. **Internal Service Boundaries (`/internal/v1` & Outbox Events):** Per-service audit outbox (`S0-5`), settings split (`S0-6`), and clean service contracts so lower-risk services (`Notification`, `Evidence/OCR`, `Fee Catalogue & Policy`) can extract independently without breaking the Financial Core (`Billing & Assessment` + `Payment & Ledger`).

### E. Database Architecture
1. **Additive, Preflighted MariaDB 11.8.8 Migrations:** Every schema change ships with preflight, forward migration, validation SQL, rollback SQL, and schema-impact doc.
2. **Strict Data Ownership:** No cross-service direct table writes; replace legacy `payment_allocations -> billing_items` trigger boundary violation (`V-02`) during projection rollout; preserve all historical financial rows, discounts, and audit logs.
3. **Production Cutover Gate (`G0`):** Read-only HostForge DB audit, full pre-migration backup (`@@log_bin = 0`), staging rehearsal on MariaDB 11.8.8, and explicit owner approval before touching `main` or production.
