# SMS2 Payment Management System — Master Rebuild Vision & Execution Blueprint

**Version:** 3.1 (Phases 1–7 Completed & Live on Isolated HostForge Staging Preview)  
**Date:** 2026-12-21  
**Active Branch:** `full-fcking-rebuild-deadline-before-january` (pushed to `origin`, auto-deploying to HostForge Staging `payment-staging`)  
**Production Main Baseline (DO NOT MODIFY UNTIL OWNER APPROVES):** `origin/main` (`6b8cdf3b` / HostForge deployment `#179`, Auto-Deploy ON)  
**Target Milestone:** Complete functional rebuild, canonical rules lock, live HostForge Staging UAT preview, and microservices-ready boundaries prior to cross-group integration before January — **READY FOR OWNER STAGING SIGN-OFF & STEP 3 CUTOVER AUTHORIZATION**.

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
| **Canonical Baseline** | [SMS2_CANONICAL_BUSINESS_RULES_BASELINE.md](../specs/SMS2_CANONICAL_BUSINESS_RULES_BASELINE.md) | Owner-locked `Finalized` / `Implementation` / `Pending` classification across all 6 business domains (`accounting_manager` active, Billing, Fee Setup, School Sales, Payment Concern, Bank Reconciliation). |
| **Accounting Authority & RBAC** | [accounting-authority-and-rbac-decisions.md](../specs/accounting-authority-and-rbac-decisions.md) | OR-01..OR-05: 6 canonical roles, `accounting_manager` owns Bulk Billing approval (`billing.bulk.approve`), Cashier void/refund approval, and OR-03 posted corrections. |
| **Overall Billing Process** | [sms2-billing-process.md](../specs/sms2-billing-process.md) | Separate Individual vs Bulk Billing; automatic Registrar retrieval + 24h configurable freshness; frozen submission snapshots; run-level Manager approval; 7-day expiration; atomic all-or-nothing posting; Supplemental runs; OR-03 controls; Student Credit never auto-expires; as-of reporting (`Asia/Manila`). |
| **Fee Setup** | [sms2-fee-setup-specification.md](../specs/sms2-fee-setup-specification.md) | Hierarchy: `AY + Semester -> Fee Category (Academic/Non-Academic) -> Fee Group -> Fee Type -> Fee Version`; all fees Mandatory; Standard & One-Time only; Accounting Admin exclusively manages & activates (no Manager approval); activation never auto-bills. |
| **School Sales** | [school-sales-business-rules.md](../specs/school-sales-business-rules.md) | Cash-only (PayMongo excluded, no partial payments); Admin owns flexible categories/catalog/effective-dated pricing/inventory config; Cashier owns checkout/receipts/closing; Officer verifies daily cash reconciliation; Accounting Manager approves voids/refunds and escalated discrepancies. |
| **Payment Concerns & OCR** | [sms2-payment-concern-specification.md](../specs/sms2-payment-concern-specification.md) | 7 concern categories; AUB CSV is source of truth; Manual Google Vision OCR only; Staff availability (`Available`/`Busy`/`Offline`) + on-duty routing & lowest-workload/FIFO tie-breaker; Allow+Flag duplicates; 3-business-day SLA with pause/resume; `Apply to Billing` for unposted bank-verified payments (no 2nd-person approval); OR-03 Manager approval for already-posted record corrections (Option A). |
| **OR-03 Money & Adjustments** | [or03-financial-calculation-foundation.md](../or03/or03-financial-calculation-foundation.md) & [or03-financial-adjustment-technical-specification.md](../or03/or03-financial-adjustment-technical-specification.md) | Exact centavos, effective assessed amount, net allocations, separate Student Credit ledger, immutable posting events, as-of snapshots. |
| **UI/UX & Responsive System** | [SMS2_MASTER_UI_UX_DESIGN_SYSTEM.md](../specs/SMS2_MASTER_UI_UX_DESIGN_SYSTEM.md) | Preserves official SMS2 institutional palette; aligns all roles to Production MIS Admin rounded-header & `3px` top-accent KPI system; tabular numerals; zero inline banners (`smsPopup` only per `CLAUDE.md §14`). |
| **Architecture & APIs** | [LOGICAL_SYSTEM_ARCHITECTURE.md](../payment-rebuild/05-architecture/LOGICAL_SYSTEM_ARCHITECTURE.md), [API_CONTRACT_CATALOGUE.md](../payment-rebuild/05-architecture/API_CONTRACT_CATALOGUE.md), [DATA_OWNERSHIP_MATRIX.md](../payment-rebuild/05-architecture/DATA_OWNERSHIP_MATRIX.md), [SECURITY_ARCHITECTURE.md](../payment-rebuild/05-architecture/SECURITY_ARCHITECTURE.md) | 10 target services + API Gateway, HMAC-signed S0-7 service identity, `/api/v1` external contracts, `/internal/v1` service contracts, strict table ownership. |

---

# 3. Current System Status (Updated 2026-12-21 — Post-Phase 7 Staging Preview)

## 3.1 Completed & Verified on `full-fcking-rebuild-deadline-before-january`

| Phase | Domain / Workstream | Verified Status & Key Deliverables |
|---|---|---|
| **Phase 1** | Baseline Lock & Branch Consolidation (`96dff5be`) | Consolidated `s0-7-service-identity`, `or03-money-core-2026-12-14`, `accounting-manager-bulk-approval-2026-12-14`, `FS-T13b Ready-to-Bill`, and `APP_ENV=test` isolation guard. |
| **Phase 2A** | Zero-Float Cleanup & `S0-2d` (`95332c02`) | Exact integer-centavo `ConvenienceFeeService`, `FeeSetupService`, `PayMongoService`; `create-qr-payment.php` moved onto `PaymentLedgerPosting`; dead writer removed. |
| **Phase 2B** | Close `V-01` Repo-Wide (`S0-2e` / `S0-8`, `828c9677`) | All remaining direct `payments` writes in frozen `modules/student-portal/api/` moved onto `InProcessPaymentLedger::changePendingStatus`; locked by permanent static gate `payment-s02e-v01-closed-regression.php`. |
| **Phase 2C** | Unified OR-05 Bulk Billing & `S0-3` (`V-10` Closed, `2c968e42`) | Additive `ready-billing-or05-*` migration; Officer & Manager UIs on canonical `ready-to-bill.php`; 24h Registrar freshness, duplicate exclusion report, 7-day expiration, supplemental runs; legacy direct-billing paths retired (`409 LEGACY_BILLING_RETIRED`), locked by `payment-s03-v10-billing-closed-regression.php`. |
| **Phase 2D** | OR-03 Adjustments, `G-3` Student Credit & As-Of Read Model (`7f991220`) | Additive `or03-ledger-credit-*` migration (6 append-only triggers); atomic idempotent `BillingCorrectionRequestService`, `StudentCreditLedgerService`, `StudentBalanceReadModelService` (`Asia/Manila`), Manager UI (`billing-correction-approvals.js`). |
| **Phase 3A** | School Sales Cash-Only Rebuild (`9aa8cea5` + UI polish) | Additive `school-sales-inventory-closing-*` migration (6 append-only triggers); flexible Category CRUD, Inventory Ledger, physical return inspection, Cash-Only zero-float `CashSaleService`, Daily Cash Closing (`Cashier -> Officer -> Manager`), 4 RBAC APIs, and full 4-role frontend UIs (Admin Categories/Inventory Ledger, Cashier Daily Closing/Damage/Return Inspection, Officer Verification & Separated Report, Manager Escalated Discrepancy Queue). |
| **Phase 3B** | Payment Concern Rebuild (`9a85115b`) | Additive `payment-concern-rebuild-*` migration (7 tables, 6 append-only triggers) + 10 granular `payment_concern.*` permissions; availability + auto-offline on logout, lowest-workload+FIFO auto-assign, Manual Scan Only OCR, Allow+Flag duplicates, 3-business-day SLA pause/resume, Split Review Workspace UI (`Apply to Billing` vs Option A OR-03 Correction Modal). |
| **Phase 3C** | Bank Reconciliation Rebuild (`d8ec1d21`) | Additive `bank-reconciliation-rebuild-*` migration (`row_fingerprint` dedup, near-duplicate flags, 1-to-many `bank_statement_row_concerns`, exceptions, append-only audit events, 4 immutability triggers); multi-attribute matching vs official & pending payments (no auto-confirm/post/allocate), Rule B.1 OCR boundary, statement completion/reopen UI (`bank-reconciliation-workspace.js`). |
| **Phase 4A** | Stage 0 Decoupling (`S0-6` & `S0-5`, `be90d8b1`) | Service-owned settings tables (`V-09` closed), durable `service_event_outbox` + delivery log + worker heartbeats (`V-08`/`V-12` closed), `scripts/outbox-worker.php`, and `/health.php?mode=ready`. |
| **Phase 4B** | Strangler API Gateway (`/api/v1` & `/internal/v1`) + `S0-7` (`c8b63076`, `39e147e4`) | HMAC-SHA256 `ServiceGatewayMiddleware` + `429` rate limiting + `X-Student-Ref`; dedicated REST controllers under `api/v1/controllers/` & `internal/v1/controllers/`; external REST routes for Student Portal, Registrar, Enrollment, SMS2 Core notifications (`V-07` closed); `/internal/v1` HTTP adapters; published [SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md](../api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md). |
| **Phase 5** | Low-Risk Extraction Packages & Security Hardening (`5d78438f`) | Container-ready `services/notification/`, `services/ocr-worker/`, `services/fee-catalogue/` (`Dockerfile` + `/health.php`); `RB-7` denial logging closed; `.htaccess` denies `services/` & `scripts/`; `D-4` least-privilege DB user split scripts & runbook. |
| **Phase 6** | Full MariaDB 11.8.8 + 10.4.32 UAT & Cutover Runbook (`22002ed3`, `c9cb404b`) | **35/35 suites PASS (2,599+ assertions)** on MariaDB 11.8.8 (`snap=ON`) + **8/8 suites PASS (382/382 assertions)** on MariaDB 10.4.32; verified HostForge `G0` platform facts (`Q-2`, `Q-6`, `Q-11`, `Q-12`) in [SMS2_PRODUCTION_CUTOVER_RUNBOOK.md](SMS2_PRODUCTION_CUTOVER_RUNBOOK.md) v2.0. |
| **Phase 7** | Canonical Baseline Lock, Live HostForge Staging Preview, UI/RBAC Alignment & Pre-Cutover Fixes (`24394821`..`995bb2fc`) | Locked [SMS2_CANONICAL_BUSINESS_RULES_BASELINE.md](../specs/SMS2_CANONICAL_BUSINESS_RULES_BASELINE.md); provisioned isolated HostForge Staging Preview (`payment-staging`, `97` tables / `43` triggers, 6 synthetic UAT accounts); hardened strict role-scoped sidebar RBAC; added Cashier School Sales Portal; moved Financial Insights & stacked Digital/Cash Collection Movement bar chart to Accounting Manager; rebuilt Admin Term Readiness & Officer Billing Operations dashboards aligned to Production MIS Admin UI; fixed `period=year` (`cal_days_in_month`) 500 bug, fixed `MisOverviewService` 4-role SQL placeholder bug, and removed inline alert banners (`smsPopup` only per `CLAUDE.md §14`). |

## 3.2 Remaining Items Outside Local Codebase (Owner, HostForge & External Group Dependencies)

1. **Owner 6-Role Live Staging Sign-Off:** Complete final visual & workflow sign-off across all 6 roles on isolated HostForge Staging (`payment-staging`).
2. **Owner-Authorized Production Cutover (`Step 3`):** Execute [SMS2_PRODUCTION_CUTOVER_RUNBOOK.md](SMS2_PRODUCTION_CUTOVER_RUNBOOK.md) Sections 3–6: live read-only `G0-08`/`G0-09` check, mandatory full `mariadb-dump` backups (`@@log_bin = 0`) of `pms_core_db` and `payment_db`, add `'payment_db'` to the 10 Stage B migration guards, run Stage A/B/C migrations, configure the 4 new env vars (`PAYMENT_SERVICE_KEYS`, `PAYMENT_SCHOOL_SALES_VOID_ENABLED=true`, `PAYMENT_FEE_SETUP_TABS_ENABLED=true`, `PAYMENT_REGISTRAR_FRESHNESS_HOURS=24`) on `payment-2`, merge into `main` (Deployment `#180`), and activate `payment-outbox-worker` (`Q-6`).
3. **External Capstone Group Integration (January):** Live Registrar student/units integration (`DEF-11`), Curriculum Dept per-unit tuition (`FS-T16`), Departmental Fees (`DEP-2..4`), and the external Student Portal team consuming `/api/v1/me/*` (after which frozen `modules/student-portal` is retired).
4. **Open Governance Decisions & Optional Hardening:** Resolve `FS-03` (Pending in Canonical Baseline), BIR/Accounting confirmation on OR series format (`OR-<year>-NNNNNN`), `Q-13` disposition of out-of-scope legacy modules, enabling OCR / additional MFA roles on HostForge, and optional full CSP `'unsafe-inline'` nonce migration across older legacy PHP views.
