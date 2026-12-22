# SMS2 Payment Management System — Canonical Business Rules Baseline

**Version:** 1.0 (Owner-Locked via Reconciliation Review)  
**Date:** 2026-12-20  
**Branch:** `full-fcking-rebuild-deadline-before-january`  
**Status:** Authoritative Canonical Baseline  
**Governance Rule:** Every rule across all SMS2 Payment Management System modules is explicitly classified into one of three tiers so developers, panelists, and coding agents never confuse technical safeguards or pending items with approved institutional business rules:

| Classification | Definition |
|---|---|
| **Finalized** | Explicitly approved institutional business rule locked by the repository owner. |
| **Implementation** | Technical engineering safeguard or internal mechanism supporting a Finalized business rule. |
| **Pending** | Deferred policy, external dependency, or proposed future capability awaiting separate approval. |

---

## 1. Core Role Authority Matrix (6 Canonical Roles)

| Role | Canonical Scope | Status |
|---|---|---|
| **`mis_admin`** | Technical administration (users, RBAC matrix, PayMongo/OCR credentials, security monitoring); **zero financial authority**. | **Finalized** |
| **`accounting_admin`** | Fee Setup v2 (`fee.view`, `fee.manage`, `fee.activate`), Academic Terms, Payment Fee Policy, School Sales Categories/Catalog/Inventory, Payment Concern Availability Override; **cannot approve Bulk Billing**. | **Finalized** |
| **`accounting_manager`** | Active, required independent Checker across **OR-05 Bulk Billing approval**, **OR-03 Posted Billing Corrections**, **OR-04 Cashier School Sale Voids/Refunds**, and **SS-BR-11 Escalated Cash Closing Discrepancies**; read-only access to reports, ledger, and payment concerns; **no self-approval or maker authority**. | **Finalized** |
| **`accounting_officer`** | Billing Maker (Individual & Bulk Billing), Payment Concern investigation/OCR/AUB matching, Bank Reconciliation, OR-03 correction maker, School Sales Daily Cash Closing verification, Financial & As-Of Reporting. | **Finalized** |
| **`cashier`** | Walk-in fee collection, gapless OR issuance, Cash-Only School Sales POS checkout, void request & post-approval cash refund execution, damage reporting, physical return inspection, Daily Cash Closing submission. | **Finalized** |
| **`student`** | External consumer via `/api/v1/me/*` (`student:self` + HMAC-signed `X-Student-Ref`): balances, SOA, payment history, Student Credit, payment intents, Payment Concerns. | **Finalized** |

---

## 2. Module-by-Module Canonical Rules Classification

### A. Fee Setup v2 & Academic Terms
| Rule / Capability | Classification | Notes |
|---|---|---|
| Hierarchy: `Academic Year + Semester -> Fee Category (Academic/Non-Academic) -> Fee Group -> Fee Type -> Fee Version` | **Finalized** | Non-Academic groups include Miscellaneous, Supplementary, Laboratory Fee, RFID Fee, SSC Membership. |
| All fees Mandatory (no Optional fees, no active Discounts/Scholarships; historical discounts preserved read-only) | **Finalized** | |
| Supported behaviors: `Standard` and `One-Time` only | **Finalized** | |
| **`One-Time` charged once per student lifetime** (canonical student ID check; hold student if historical evidence is incomplete) | **Finalized** | Owner-verified 2026-12-20. |
| Lifecycle `Draft -> Active -> Superseded / Archived`; exclusively managed & activated by `accounting_admin` (no Manager approval); activation never auto-bills | **Finalized** | |
| Academic period lifecycle `OPEN -> CLOSED -> ARCHIVED` (no reopening Closed terms, no overlapping dates) | **Finalized** | |
| `PublishedFeeScheduleReader` contract, `one_time_fee_ledger` append-only constraint (`CHECK charge_no = 1`), snapshot-isolation lock ordering | **Implementation** | Technical enforcement supporting Fee Setup immutability. |
| Exceptional `One-Time` re-charge after OR-03 reversal or program-shift/transferee policy (`FS-03`) | **Pending** | Requires explicit institutional policy before enabling. |
| Per-unit tuition (`FS-T16`) & Departmental Fees (`DEP-2..4`) | **Pending** | Awaits external Curriculum Dept units contract & departmental rollout. |

### B. Overall Billing & Unified OR-05 Bulk Billing
| Rule / Capability | Classification | Notes |
|---|---|---|
| Separate Individual Billing (Officer) vs Bulk Billing (Officer Maker -> Manager Checker) | **Finalized** | |
| Bulk Billing lifecycle: `DRAFT -> SUBMITTED -> RETURNED_FOR_CORRECTION -> RESUBMITTED -> APPROVED_PENDING_POSTING -> POSTED` | **Finalized** | Run-level single-action Manager approval; no permanent rejection. |
| Returned individual assessments hold the entire run until Officer resolves and Manager re-approves | **Finalized** | |
| Supplemental Bulk Billing runs for subsequently eligible students (multiple allowed, each separately Manager-approved) | **Finalized** | |
| **7-calendar-day approval expiration** from submission timestamp | **Finalized** | Owner-verified 2026-12-20. |
| **Mandatory cancellation reason** for Draft / Submitted run cancellations | **Finalized** | Owner-verified 2026-12-20. |
| **Configurable 24-hour Registrar freshness guard** (hold run if stale) | **Finalized** | Owner-verified 2026-12-20; Registrar owns official eligibility & cutoffs. |
| Duplicate student automatic exclusion report & duplicate assessment blocking (no Officer override) | **Finalized** | |
| **OR-03 Posted Financial Corrections** (Officer maker -> Manager checker, zero monetary threshold, mandatory evidence, immutable compensating adjustments) | **Finalized** | |
| **`G-3` Student Credit Ledger** (separate from outstanding balance, never auto-expires, never auto-applied, FIFO aging & unclaimed reports) | **Finalized** | |
| Historical As-Of Financial Reporting in `Asia/Manila` (`+08:00`) | **Finalized** | |
| `POSTING_FAILED` atomic all-or-nothing retry/recovery, frozen submission snapshot hash, `ready_billing_run_revisions`, legacy `409 LEGACY_BILLING_RETIRED` guards | **Implementation** | Technical safeguards supporting atomic posting & auditability. |
| Live Registrar & Enrollment external feed wiring (`DEF-11`) | **Pending** | Awaits external group integration in January via `/api/v1`. |

### C. Payment Concern & Manual-Only OCR
| Rule / Capability | Classification | Notes |
|---|---|---|
| 7 concern categories & 7 workflow statuses (`Submitted`, `Under Review`, `Waiting for Student`, `Waiting for Bank Verification`, `Needs Manual Verification`, `Resolved`, `Rejected`) | **Finalized** | |
| AUB bank records are authoritative source of proof; HelloMoney reference != AUB bank reference; uploaded receipts & OCR are supporting evidence only | **Finalized** | |
| **Manual Scan Only** Google Vision OCR (never auto-runs on upload; never auto-approves or updates financial records) | **Finalized** | |
| **On-Duty Staff Availability Routing:** Concerns route to designated Accounting Officer(s) marked `Available`; `Busy`/`Offline` receive no new assignments; logout/timeout auto-sets `Offline`; Admin can override; existing assignments stay put | **Finalized** | Owner-verified 2026-12-20. |
| **3-Business-Day SLA (Mon–Fri, excludes weekends)** with automatic pause while `Waiting for Student` or `Waiting for Bank Verification` | **Finalized** | Owner-verified 2026-12-20. |
| **Option A Correction Boundary:** Unposted bank-verified payment -> `Apply to Billing` (authorized staff, no 2nd-person approval, posts via Ledger source `CONCERN`); Already-posted financial record -> `Record Financial Correction` Modal (OR-03 Manager approval) | **Finalized** | |
| Allow+Flag duplicate HelloMoney detection (link & investigate; never auto-reject/delete) | **Finalized** | |
| 10 granular `payment_concern.*` permissions + mandatory reasons for Rejection, Escalation, Reassignment, Reopening | **Finalized** | |
| **Lowest active workload tie-breaker** (applies only when 2+ officers are `Available` simultaneously) + FIFO Unassigned Queue when 0 officers are `Available` | **Implementation** | Technical routing rule supporting fair on-duty dispatch (Owner-verified 2026-12-20). |
| Separate `waiting_student_seconds` / `waiting_bank_seconds` tracking, `OcrUsageGuardService`, append-only timeline triggers | **Implementation** | |
| Enabling live Google Vision OCR in HostForge production | **Pending** | Owner operational toggle (currently paused by default). |

### D. Bank Reconciliation
| Rule / Capability | Classification | Notes |
|---|---|---|
| AUB CSV is current import source; HelloMoney ref != AUB bank ref; original bank records remain traceable | **Finalized** | |
| **Matching against both official (`Verified`) and `Pending` SMS2 payments**; unique match is suggested only (never auto-confirmed, never auto-posts or auto-allocates) | **Finalized** | Owner-verified 2026-12-20. |
| Unmatched transactions create Reconciliation Exceptions (never auto-create Payment Concerns); unrelated rows may be marked `Not Applicable` with mandatory reason; unresolved discrepancies block completion | **Finalized** | |
| **One shared bank transaction linkable to multiple Payment Concerns** (`bank_statement_row_concerns`) + automatic notification to assigned staff on match | **Finalized** | Owner-verified 2026-12-20. |
| Staff confirmation of "Statement Checked — No Match" moves concern `Waiting for Bank Verification -> Needs Manual Verification` | **Finalized** | |
| Statement completion guards & authorized **reopening with mandatory reason** (no 2nd-person approval required) | **Finalized** | Owner-verified 2026-12-20. |
| **SHA-256 duplicate file rejection, `row_fingerprint` exact duplicate row skipping, and near-duplicate row flagging** + append-only `bank_reconciliation_events` triggers | **Implementation** | Technical integrity safeguards supporting clean overlapping imports (Owner-verified 2026-12-20). |
| Direct AUB Bank API integration | **Pending** | Future scope beyond CSV import. |

### E. School Sales
| Rule / Capability | Classification | Notes |
|---|---|---|
| Accounting Admin owns flexible non-hardcoded Categories, Catalog, Effective-Dated Pricing, Activation, Eligibility & Inventory config; Cashier owns transactions | **Finalized** | |
| **Strict Cash-Only POS** (PayMongo/online excluded, no partial payments) | **Finalized** | Owner-verified 2026-12-20. |
| **Manager-approved full-line Voids/Refunds (`OR-04`)** (Cashier requests -> Manager approves -> Cashier executes cash refund) | **Finalized** | Owner-verified 2026-12-20. |
| **Inventory Tracking, Low-Stock Alerts & Physical Return Inspection** (`RESELLABLE` vs `NON_RESELLABLE` before restock) | **Finalized** | Owner-verified 2026-12-20. |
| **Daily Cash Closing (`SS-BR-11`):** `Expected = Opening + Cash Sales - Approved Refunds`, `Variance = Actual - Expected`, Officer independent verification, Manager discrepancy escalation | **Finalized** | Owner-verified 2026-12-20. |
| **Separated School Sales & Reconciliation Reports (`SS-BR-12`)** (strictly separated from Student Tuition/Assessment collections) | **Finalized** | Owner-verified 2026-12-20. |
| Append-only `school_sales_inventory_movements` / `school_sales_return_inspections` / `school_sales_closing_events` triggers & UUID-v4 idempotency keys | **Implementation** | |
| Supplier management / procurement / purchase orders | **Pending** | Explicitly out of current operational scope. |

### F. Architecture, Security & Production Operations
| Rule / Capability | Classification | Notes |
|---|---|---|
| ADR-001 Hybrid Microservices-First (Financial Core co-deployed; Strangler Gateway `/api/v1` & `/internal/v1`; zero-float exact centavos; immutable append-only ledgers) | **Finalized** | |
| 6-role server-side RBAC, `S0-7` HMAC-SHA256 service identity, `D-4` deploy vs runtime DB user split, `RB-7` denial logging, `PaymentSafeError`, `.htaccess` defense-in-depth | **Implementation** | Verified across 22/22 active security suites & 35/35 MariaDB 11.8.8 suites. |
| HostForge `G0` production cutover (`Q-2`, `Q-6`, `Q-11`, `Q-12`, live backups `@@log_bin = 0`, Stage A/B/C migrations, multi-container `services/*` switch) | **Pending** | Awaits explicit owner cutover authorization via `docs/roadmap/SMS2_PRODUCTION_CUTOVER_RUNBOOK.md`. |
| BIR/Accounting confirmation on OR series format (`OR-<year>-NNNNNN`), `Q-13` disposition of legacy research/thesis pages & `modules/user-management`, additional MFA roles | **Pending** | Governance sign-off items. |
