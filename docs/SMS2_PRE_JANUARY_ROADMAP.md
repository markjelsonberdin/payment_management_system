# SMS2 Payment Management System — Pre-January Execution Roadmap (Dec 20 – Dec 31, 2026)

**Branch:** `full-fcking-rebuild-deadline-before-january`  
**Target Deadline:** December 31, 2026 (Ready for cross-group SMS2 integration and controlled `main` merge review)  
**Window:** 11 Calendar Days (Dec 20 – Dec 31, 2026)  
**Production Safety Rule:** `main` and HostForge production remain untouched until Day 11 verification passes and the owner grants explicit merge/deploy authorization.

---

# 1. Mission & Non-Negotiable Outcomes Before January

By **December 31, 2026**, this branch must deliver:
1. **One Unified Codebase:** All scattered branches (`s0-7-service-identity`, `feat/or03-money-core-2026-12-14`, `features/accounting-manager-bulk-approval-2026-12-14`, and local `fs-t13b-ready-to-bill`) cleanly merged and passing tests on MariaDB 11.8.8.
2. **All 6 Canonical Roles Enforced Server-Side:** `mis_admin`, `accounting_admin`, `accounting_manager`, `accounting_officer`, `cashier`, and `student` — with OR-01..OR-05 and Option A Maker-Checker locked in code and DB.
3. **All 4 Core Business Domains Aligned with Finalized Specs:**
   - **Fee Setup:** `AY + Semester -> Fee Category -> Fee Group -> Fee Type -> Fee Version` (Mandatory, Standard/One-Time, Admin-only activation).
   - **Billing & OR-03 Adjustments:** Individual + Bulk Billing (24h Registrar freshness, frozen snapshot hash, duplicate exclusion, Manager 1-action approval, 7-day expiry, atomic posting, Supplemental runs) + exact-centavo OR-03 adjustments + separate non-expiring `student_credit` + as-of reporting (`Asia/Manila`).
   - **School Sales:** Strictly Cash-Only, flexible non-hardcoded categories & attributes, effective-dated pricing, inventory stock ledger, daily cash closing + Officer reconciliation verification, Manager void/refund approval.
   - **Payment Concerns & Bank Reconciliation:** 7 categories, `Available`/`Busy`/`Offline` + lowest-workload/FIFO auto-assignment, Manual-Only Google Vision OCR, AUB CSV auto/manual match + CSV retry notifications, Allow+Flag duplicates, 3-day SLA pause/resume, 10 `payment_concern.*` permissions, Option A (`Apply to Billing` vs OR-03 Manager-approved Correction Modal).
4. **Microservices-Ready External `/api/v1` Integration Contracts:** HMAC-SHA256 authenticated endpoints (`S0-7`) ready for Student Portal, Registrar, Enrollment, and SMS2 Core teams to integrate immediately in January.

---

# 2. Day-by-Day Execution Schedule

## Phase 1 — Foundation, Docs & Branch Consolidation (Days 1–2: Dec 20–21)

### Day 1 — Dec 20 (Today): Baseline Lock + S0-7 + Accounting Manager & Money Core Merge — **COMPLETED**
- [x] Create `full-fcking-rebuild-deadline-before-january` from `origin/rebuild/future-payment-system` (`7271b102`).
- [x] Delete 17 truly obsolete legacy `.md` docs; consolidate & update all authoritative English business specs + `CLAUDE.md` + `docs/README.md` + `docs/SMS2_REBUILD_MASTER_VISION.md`.
- [x] Merge `origin/security/s0-7-service-identity` (`ServiceRequestAuthentication.php`) and pass `payment-service-identity-regression.php` (`110/110 PASS`).
- [x] Merge `origin/feat/or03-money-core-2026-12-14` (`PaymentMoney.php`, `accounting_manager` role/dashboard, `BillingCorrectionRequestService.php`, `CashierSaleVoidService.php`, draft revisions) — resolved all 5 conflicts cleanly while preserving RBAC-EV (`report.admin_dashboard.view`) and Fee Setup v2 (`academic_term.manage`).
- [x] Integrate `origin/features/accounting-manager-bulk-approval-2026-12-14` (`bulk-billing-approvals.php`, `APPROVAL_AUTHORITY_PROTECTED` revocation guard, guarded rollback SQL).
- [x] Full PHP lint across `modules/payment/` (`169/169 files, 0 syntax errors`) + 10 targeted regression suites (`808/808 checks PASS`).

### Day 2 — Dec 21: FS-T13b Preservation + Local MariaDB 11.8.8 Unified Schema Verification — **COMPLETED (2026-12-20)**
- [x] Safely preserved and integrated uncommitted `FS-T13b Ready-to-Bill` services, API controller, migrations, CSS, canonical writer hooks, and 5 test suites from `D:\Payment-Rebuild-Lab\workspace\fs-t13b-ready-to-bill` without breaking Dec 14 OR-05 Accounting Manager approval workflows.
- [x] Fixed `APP_ENV=test` isolation guard in `config/config.php` so machine-local `config/local.php` never overrides isolated `_test` databases during CGI/API tests.
- [x] Verified **10 real MariaDB 11.8.8 (`innodb_snapshot_isolation = ON`) suites** + **11 non-DB suites**: `ready-billing-migration` (29), `ready-billing-workflow` (54), `ready-billing-intake` (29), `ready-billing-recovery` (35), `billing-published-schedule-writer` (171), `payment-fee-schedule` (50), `payment-published-fee-schedule` (45), `payment-ledger-posting-contract` (71), `payment-cashier-walkin-ledger` (102), `payment-concern-verify-ledger` (90), plus 969 non-DB/no-float/RBAC checks — **1,645/1,645 checks PASS**. *(Note: `ready-billing-api-render-regression.php` line 22 awaits Day 4 legacy endpoint retirement after OR-05 Manager approval is wired onto `ReadyBillingService`.)*

---

## Phase 2 — Financial Core, Billing & Fee Setup Completion (Days 3–5: Dec 22–24)

### Phase 2A (Target Dec 22) — Fee Setup Alignment + Remaining Float Elimination + S0-2d Gateway Ledger — **COMPLETED (2026-12-20)**
- [x] Verified Fee Setup v2 alignment (`Academic`/`Non-Academic`, Mandatory only, Standard/One-Time, `Draft -> Active -> Superseded -> Archived`, Accounting Admin exclusive `fee.activate`, zero auto-billing, `FS-UI-R1` 173/173 + `tabs` 39/39 + `legacy-readonly` 26/26 PASS).
- [x] Eliminated floating-point arithmetic in `ConvenienceFeeService.php` (verified 0 diffs across 795,208 points `PHP 1.00..50,000.00` x 4 channels x 2 policies), `FeeSetupService.php` (exact DECIMAL strings via `PaymentMoney`), and `PayMongoService.php` (`toCentavos()`).
- [x] Completed `S0-2d`: moved all 4 direct `payments` writes in `api/paymongo/create-qr-payment.php` onto `PaymentLedgerPosting` (`createPendingGatewayAttempt`, `ATTACH_CHECKOUT_SESSION`, `ATTACH_QR_INTENT`, `MARK_INIT_FAILED`) and deleted dead-code `InternalPendingPaymentService.php`.
- [x] Verified **12 suites (1,204 checks PASS)** including 5 native MariaDB 11.8.8 suites (`paymongo-webhook` 37, `ledger-contract` 71, `cashier-walkin` 102, `concern-verify` 90, `fee-setup-backend` 55) + `s02d-gateway-convenience-fee` (27) + `no-float` (176).

### Day 4 — Dec 23: Complete Bulk Billing Lifecycle
- [ ] Implement configurable Registrar data freshness check (default 24 hours; hold run if stale/unavailable).
- [ ] Implement automatic duplicate student exclusion report + incomplete Registrar/One-Time hold handling.
- [ ] Implement frozen submission snapshot hash, returned individual assessment hold, 7-calendar-day approval expiration, and Officer cancellation (Draft/Submitted with mandatory reason).
- [ ] Wire Accounting Manager one-action approval (`APPROVED_PENDING_POSTING` -> atomic all-or-nothing posting with idempotent retry -> `POSTED`) and Supplemental Bulk Billing runs linked to parent runs.
- [ ] Add automated MariaDB regression tests covering expiration, duplicates, returned assessments, atomic rollback/retry, and Supplemental runs.

### Day 5 — Dec 24: OR-03 Adjustment Posting Engine, Student Credit Ledger & As-Of Reporting
- [ ] Upgrade `BillingCorrectionRequestService` from approval-intent-only to full atomic append-only compensating adjustment posting upon `accounting_manager` approval.
- [ ] Add `student_credit` append-only ledger (separate from outstanding balances, never auto-expires, aging & unclaimed credit report, no automatic cross-bill application).
- [ ] Implement shared exact-centavo balance read model consumed consistently by Student Account/SOA, Cashier, Online Payment, and Historical As-Of Reports (`Asia/Manila`).
- [ ] Run financial invariant and reconciliation test suites (zero float, negative-balance impossible, immutable originals).

---

## Phase 3 — School Sales & Payment Concern Rebuilds (Days 6–8: Dec 25–27)

### Day 6 — Dec 25: School Sales Catalog, Inventory Ledger & Cash-Only Enforcement
- [ ] Additive migration (MariaDB 11.8.8): flexible non-hardcoded product categories, dynamic category attributes/variants, effective-dated product prices, and append-only `school_sales_inventory_movements` ledger (initial stock, stock-in, sale deduction, manual adjustment, resellable return restock, low-stock threshold).
- [ ] Enforce strict **Cash-Only** settlement (hard-block PayMongo/online/partial payments), automatic stock deduction inside checkout transaction, and immutable digital receipts.
- [ ] Wire Accounting Admin catalog/inventory UI and Cashier POS checkout UI.

### Day 7 — Dec 26: School Sales Refunds/Voids & Daily Cash Reconciliation
- [ ] Complete `CashierSaleVoidService` refund/void workflow: Cashier submits with reason -> `accounting_manager` approves/returns -> Cashier executes -> physical inspection flag required before resellable stock restoration.
- [ ] Implement daily cash closing (`Expected Cash = Opening + Cash Sales - Approved Cash Refunds`, `Variance = Actual - Expected`): Cashier closing submission -> Accounting Officer independent verification -> Accounting Manager discrepancy escalation.
- [ ] Add School Sales sales/inventory/reconciliation reports (strictly separated from academic fee collections) + full regression tests.

### Day 8 — Dec 27: Payment Concern Rebuild & Bank Reconciliation Integration
- [ ] Additive migration: 7 concern categories, staff availability table (`Available`/`Busy`/`Offline` + Admin override + session-logout auto-offline), assignment history + FIFO queue, 7 statuses, Allow+Flag duplicate HelloMoney links, 3-business-day SLA pause/resume tracking, 10 granular `payment_concern.*` permissions.
- [ ] Backend services: lowest-workload + FIFO automatic assignment, **Manual Scan Only** Google Vision OCR trigger/rerun, AUB CSV automatic matching + `Needs Manual Verification` + CSV-import retry notifications, stable internal bank transaction ID linkage.
- [ ] Split Review Workspace UI + **Option A Financial Correction Modal**:
  - `Apply to Billing` for unposted bank-verified payments (Officer/Staff with `payment_concern.verify`, no second-person approval).
  - `Record Financial Correction` for already-posted financial records (creates OR-03 request requiring `accounting_manager` approval).
- [ ] Run full Payment Concern + Bank Reconciliation test matrix (all 20 required scenarios).

---

## Phase 4 — Microservices APIs, Security Hardening & Final Verification (Days 9–11: Dec 28–31)

### Day 9 — Dec 28: External `/api/v1` REST Gateway & Integration Contracts (For Other SMS2 Groups)
- [ ] Wire `ServiceRequestAuthentication` (S0-7 HMAC-SHA256 + `Idempotency-Key` + `X-Student-Ref`) across `/api/v1` endpoints:
  - **Student Portal (`/api/v1/me/...`):** Balances per term + consolidated + Student Credit, SOA, payment history, PayMongo QR Ph payment intent, Payment Concern submission & tracking.
  - **Registrar (`/api/v1/registrar/...` & client adapter):** Canonical student profile sync, program/year-level codes, eligibility & cutoff feed.
  - **Enrollment (`/api/v1/enrollment/payment-step-events`):** Intake to Ready-to-Bill and `payment.posted` completion callback.
  - **SMS2 Core (`/api/v1/notifications`):** Notification feed.
- [ ] Produce an OpenAPI/Postman-ready **Cross-Group Integration Handoff Guide** (exact headers, HMAC signing examples, request/response schemas, error codes) so other capstone groups can integrate immediately.

### Day 10 — Dec 29: Security Hardening, Microservices Outbox Prep & Full UI Polish
- [ ] Close RB-7 audit-denial logging gaps (managed bulk billing denials & MIS self-role-assign denials).
- [ ] Harden CSP headers (remove `'unsafe-inline'` or migrate to nonces where safe) and verify CSRF, rate limits, object-level authorization, and `PaymentSafeError` across all new endpoints.
- [ ] Implement per-service audit outbox boundary (`S0-5`) and split shared settings (`S0-6`) to keep microservices extraction clean.
- [ ] Full responsive + light/dark WCAG AA UI check across all 6 portals (MIS Admin, Accounting Admin, Accounting Manager, Accounting Officer, Cashier, Student API views) — zero inline alert banners, `smsPopup` everywhere.

### Day 11 — Dec 30–31: End-to-End UAT, MariaDB 11.8.8 Dry-Run & Merge Readiness Package
- [ ] Run complete PHP regression suite + concurrency stress tests (`innodb_snapshot_isolation = ON`) on MariaDB 11.8.8 and MariaDB 10.4.32.
- [ ] Execute end-to-end UAT walkthrough across all 6 roles (Fee Setup -> Bulk Billing -> Manager Approval -> Cashier Walk-in / PayMongo QR Ph -> Payment Concern Manual OCR + AUB Match + OR-03 Correction -> School Sales Cash Checkout + Void + Daily Cash Closing -> As-Of Reports -> `/api/v1` External Calls).
- [ ] Perform read-only HostForge production database parity check (`G0` preflight) and prepare ordered production migration + backup + rollback runbook.
- [ ] Present final Release Candidate for explicit owner approval before merging `full-fcking-rebuild-deadline-before-january` into `main`.

---

# 3. Priority Triage (If Time Gets Tight Before Dec 31)

| Priority | Must Ship Before Jan 1 | Can Follow in Early Jan (Non-Blocking) |
|---|---|---|
| **P0 (Must-Ship)** | Unified branch + `accounting_manager` + OR-03/OR-04 + exact-centavo Money core + Bulk Billing lifecycle + Fee Setup alignment + Cash-Only School Sales & Closing + Payment Concern Option A & Manual OCR + `/api/v1` S0-7 HMAC contracts for other groups. | Independent container deployment split of Notification/OCR/Fee Catalogue services on HostForge (run as strict bounded-context services inside the single deployable app during initial group integration, then extract post-integration per ADR-001). |
| **P1 (High Value)** | Per-service outbox (`S0-5`), settings split (`S0-6`), CSP nonce hardening, full as-of reporting UI. | Per-unit tuition `FS-T16` (blocked externally until Curriculum Department provides live subject-units contract), Departmental Fees billing (`DEP-2..4` pending policy). |

---

# 4. Daily Definition of Done

Every day's work on this branch must satisfy:
1. Clean `php -l` syntax check on every modified PHP file.
2. Zero PHP floating-point arithmetic in any financial calculation path.
3. Server-side RBAC verified for both authorized and unauthorized roles (including direct API calls).
4. Preflight + forward + validation + rollback SQL verified on isolated `_test` DB for any schema change.
5. Local checkpoint commit with clear test evidence recorded in `docs/payment-rebuild/PROGRESS.md`.
