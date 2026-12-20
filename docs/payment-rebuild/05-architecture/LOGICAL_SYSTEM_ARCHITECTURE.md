# Logical System Architecture (PROPOSED)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Branch / base | `arch/logical-system-architecture` from `rebuild/future-payment-system` (`38b91bd`) |
| Status | **PROPOSED**, except the gap decisions G-1 to G-4 (section 8), which the owner **APPROVED on 2026-11-17**. The points restated from ADR-001 are also APPROVED. |
| Inputs | ADR-001 (APPROVED 2026-11-16); M0 documents in this folder (`SERVICE_INVENTORY.md`, `DATA_OWNERSHIP_MATRIX.csv`, `BOUNDARY_VIOLATIONS.md`, `DEPLOYMENT_CONSTRAINTS.md`, `EXTRACTION_PLAN.md`); the BPA Level 1 (To-Be) in `docs/bpa/` on branch `claude/adoring-shannon-5re0km` (commit `33cdf67`, draft PR #21) |
| Changes made | Documentation only. No code, schema or production change. |

**Labels.** **ACTUAL**: verified in `rebuild/future-payment-system` at `38b91bd`. **APPROVED**: decided by the owner. **PROPOSED**: this document's recommendation.

## 1. What this document adds

Three documents describe the system from different sides:

| Document | Question it answers |
|---|---|
| BPA Level 1 (`docs/bpa/`) | Which **business modules** exist, who we integrate with, and what data flows between them |
| M0 (`SERVICE_INVENTORY.md` and the rest of this folder) | Which **code and tables** exist today, which future service owns them, and where boundaries are violated |
| **This document** | **How the business modules map to services**, which service owns each external integration, which contracts connect the services, and what the BPA needs that M0 has no owner for yet |

It does not redo M0. The service list, the merges (Receipt into Collections and Cashier; the gateway as an edge component), the table owners and the extraction order are M0's and stay PROPOSED there.

## 2. Diagram

**[`logical-system-architecture.png`](logical-system-architecture.png)**, editable as [`.drawio`](logical-system-architecture.drawio) · [`.svg`](logical-system-architecture.svg)

- **White boxes** are services. Today they all run in one Payment application (ADR-001 Hybrid, APPROVED). Each one is a future deployable service that owns its own tables.
- **The grey box** is the Financial Core. Billing and Assessment and Payment and Ledger stay co-deployed until the balance is an event-fed projection (ADR-001, M0 rule 7).
- **Dashed boxes** are external systems.
- **Solid arrows** are contracts: a PHP interface in-process today, `REST /internal/v1` or an outbox event after extraction (EXTRACTION_PLAN.md, rule 2).
- **Dashed arrows** are external integrations.
- **Audit** is not drawn as one arrow per service. Every service writes audit events to its own outbox (S0-5), and Audit and Operations consumes them.

## 3. Services (from M0; PROPOSED)

| # | Service | Responsibility | Status (ACTUAL) |
|---|---|---|---|
| 1 | Identity and Access | Staff login, MFA, RBAC, service tokens, delegated student identity | Partial: permission management is in Payment; login and session are in Core |
| 2 | Fee Catalogue and Policy | AY and Term, Fee Catalogue, Fee Schedule Versions, school-sale catalogue, Payment Fee Policy | Exists: newest code, with contracts and an outbox |
| 3 | Billing and Assessment | Assessments, billing adjustments, enrollment and curriculum adapters (PROPOSED) | Exists (legacy and managed billing) |
| 4 | Collections and Cashier (+ Receipt) | Walk-in collection, school sales, official receipts | Exists |
| 5 | Payment Gateway | QR Ph intents, webhook intake | Exists; writes `payments` directly (V-01) |
| 6 | Payment and Ledger | Posting, allocation, balances, student credit (PROPOSED), reversals | Partial: allocation is centralized; posting is not (V-01) |
| 7 | Evidence and OCR | Payment concerns, OCR, AUB bank reconciliation | Exists; OCR paused by the owner |
| 8 | Notification | Email and in-app notices | Partial |
| 9 | Reporting and Analytics | Read models; school sales reported separately | Exists as direct queries (V-13) |
| 10 | Audit and Operations | Audit events, jobs, alerts | Partial: one shared outbox today (V-08) |
| — | API Gateway (edge, not a business service) | `/api/v1` and `/internal/v1` routing, one owner per path | `/api/v1` exists only as drafts |

Table owners are listed per table in `DATA_OWNERSHIP_MATRIX.csv` (M0 evidence). The target rules (only the owner writes, how others read, what breaks the rules today, and the fix) are in [`DATA_OWNERSHIP_MATRIX.md`](DATA_OWNERSHIP_MATRIX.md) and `DATA_OWNERSHIP_TARGET.csv`.

## 4. BPA Level 1 modules mapped to services (PROPOSED)

| BPA Level 1 module | Owning service | Notes |
|---|---|---|
| Academic Year and Term Management | Fee Catalogue and Policy | ACTUAL: `AcademicTermService` and the `academic_*` tables |
| Fee Setup Configuration | Fee Catalogue and Policy | ACTUAL: `FeeCatalogService`, `FeeScheduleVersionService`; published to Billing through `PublishedFeeScheduleReader` |
| Payment Fee Policy | Fee Catalogue and Policy | ACTUAL: `PaymentFeePolicyService`. Its setting lives in the shared `payment_gateway_settings` table (V-09); S0-6 splits settings by owner |
| Departmental Fees | **Fee Catalogue and Policy** (price list) | **G-2, APPROVED 2026-11-17.** No code exists yet. Who records and collects the charge is pending (BPA DEP-2 to DEP-4) |
| Student Billing and Assessment | Billing and Assessment | ACTUAL |
| Billing Adjustment and Student Credit | **Split:** billing adjustments in Billing and Assessment; the Student Credit Ledger in Payment and Ledger | **G-3, APPROVED 2026-11-17.** No code exists yet. Credit is money owed to a student, so it belongs with posted money |
| Student Account Portal | **External:** Student Portal (other department), through `/api/v1` | **G-1, APPROVED 2026-11-17.** The BPA now draws it as an external box (PR #21, commit `5f8a4ce`) |
| Online Payment (QR Ph) | Payment Gateway | Posts through the Ledger contract after S0-2 |
| Walk-in Payment Collection | Collections and Cashier | Posts through the Ledger contract after S0-2 |
| School Item Sales | Collections and Cashier (sales); Fee Catalogue and Policy (catalogue and prices) | ACTUAL: `CashSaleService`; `SchoolSalesCatalog*` |
| Payment Verification and Allocation | Payment and Ledger | The single posting path is S0-2 (PROPOSED) |
| Payment Concern and Receipt Verification | Evidence and OCR | Concern approval posts through the Ledger contract after S0-2 |
| AUB Bank Reconciliation | Evidence and OCR | Bank matches go to Accounting review; a match never posts by itself |
| Collection Reports and Analytics | Reporting and Analytics | Read-only |
| Audit Logs | Audit and Operations | Per-service outbox (S0-5) |
| User Accounts and Role Management | Identity and Access | |
| Cross-cutting controls (BPA band) | Identity and Access (authN, authZ, RBAC) and Audit and Operations (audit events) | Every service enforces authorization itself; the gateway is not the only check |

## 5. External integrations: owner and contract (PROPOSED)

Inbound calls enter through the API Gateway. Outbound calls are made by an adapter inside the service that uses the data (M0: "each adapter belongs to the service that uses it").

| External system | Direction | Data | Owning service | Contract status (ACTUAL) |
|---|---|---|---|---|
| Student Portal (other department) | In and out | Balances, payments, pay requests, concern uploads | Billing, Ledger, Gateway, Evidence (per path) | `/api/v1` drafts only. `modules/student-portal` is FROZEN (APPROVED 2026-11-16) |
| SMS2 / Core | In and out | Staff identity today; MIS reads | Identity and Access | In-process today (V-06, V-07) |
| Registrar | In | Students, program, year level | Billing (the `students` read model) | `RegistrarStudentClient`, `RegistrarCohortClient`; not connected (DEF-11) |
| Registrar | In | Program and year-level codes | Fee Catalogue and Policy | Admin-maintained `fee_program_codes` until Registrar is connected (FS-T1 OD-2) |
| Registrar | In | Document requests (Departmental Fees) | Fee Catalogue and Policy (price list); charge owner pending | None. Process not confirmed (BPA DEP-2, DEP-3) |
| Enrollment Department | In and out | Students at the Payment step; "payment step complete" | **Billing and Assessment** (G-4, APPROVED 2026-11-17) | None. Today the Registrar client supplies term and status (ENR-7) |
| Curriculum Department | In | Subjects and units per program, year level and term | Billing and Assessment | None. Needed by FS-T16 (per-unit tuition) |
| PayMongo | Out and in | QR Ph request; signed webhook | Payment Gateway | ACTUAL |
| Google Cloud Vision | Out and in | Receipt images; extracted text for human review | Evidence and OCR | ACTUAL (paused by the owner) |
| AUB Bank | In | Bank statement file | Evidence and OCR | ACTUAL (file import) |
| Email (SMTP) | Out | Confirmations, receipts, login emails | Notification | Today through Core `includes/mail.php` |

## 6. Contracts between services

**Already in code (ACTUAL in `38b91bd`).** In-process PHP interfaces, as ADR-001 requires:

| Contract | Provider | Consumer | Purpose |
|---|---|---|---|
| `PublishedFeeScheduleReader` | Fee Catalogue and Policy (`FeeSchedulePublishedReader`) | Billing and Assessment | Active fee schedule for one term (FS-T11) |
| `TermActivityReader` | Billing and Assessment (`BillingTermActivityReader`) | Fee Catalogue and Policy (`AcademicTermService`) | Whether a term has billing activity |
| `TermCloseBlockerReader` | Payment and Ledger (`PaymentTermCloseBlockerReader`) | Fee Catalogue and Policy (`AcademicTermService`) | Close-term checks |
| `TermDraftArchiver` | Fee Catalogue and Policy, Fee Schedule Versions module (`FeeScheduleVersionService`) | Fee Catalogue and Policy, AY and Term module (`AcademicTermService`) | Term close handles the open Drafts (between two modules of one service) |
| `FeeApplicabilityScopeProvider` | Fee Catalogue and Policy (`AdminProgramListScopeProvider`; a Registrar-backed provider later) | Fee Catalogue and Policy (`FeeScheduleVersionService`) | Valid program codes and year levels |

**Needed by this architecture (PROPOSED, from M0 Stage 0 unless marked new).**

| Contract | Provider | Consumers | Idempotency key | Source |
|---|---|---|---|---|
| `postPayment`, `changePendingStatus` | Payment and Ledger | Payment Gateway, Collections and Cashier, Evidence and OCR, Student Portal (through `/api/v1`) | PayMongo event id, cashier transaction id, concern id | S0-2 |
| Student balance read | Billing and Assessment | Collections and Cashier | n/a (read) | M0 |
| School-sale catalogue read | Fee Catalogue and Policy | Collections and Cashier | n/a (read) | EXTRACTION_PLAN.md, step 3 |
| Processing fee policy read | Fee Catalogue and Policy | Payment Gateway | n/a (read) | **New** (follows S0-6) |
| Posted payments read | Payment and Ledger | Evidence and OCR (reconciliation) | n/a (read) | **New** |
| `payment.posted` event | Payment and Ledger | Billing (payment step), Notification, Reporting | event id | **New** |
| `billing.notification_requested` event | Billing and Assessment | Notification | event id | EXTRACTION_PLAN.md, step 1 |
| Audit events | Every service | Audit and Operations | correlation id | S0-5 |

Every money change still commits in **one** transaction of **one** owning service, with no distributed transactions (ADR-001, financial-invariant rules 1 to 7). This document adds no exception.

## 7. Key flows (PROPOSED)

1. **Enrollment billing.** Enrollment sends "student at Payment step" → gateway → Billing. Billing reads the published fee schedule, the term status and the student context, then creates the assessment in one transaction. If the fee schedule is unavailable, billing fails closed and creates nothing (FS-T11 failure rule).
2. **Online payment.** The Student Portal asks to pay → Payment Gateway reads the processing fee policy and creates the QR Ph intent → PayMongo sends the signed webhook → Gateway verifies the signature and calls `postPayment` with the PayMongo event id → the Ledger posts and allocates once → `payment.posted` → Billing checks whether the payment step is met and tells Enrollment; Notification emails the receipt.
3. **Walk-in payment.** The cashier reads the student balance from Billing → collects → `postPayment` with the cashier transaction id → the official receipt number is taken in the same Collections transaction (M0 Receipt merge).
4. **Payment concern.** The Student Portal submits a concern (7 categories) and uploads a receipt -> Workload/FIFO auto-assignment routes it to an `Available` staff member -> Staff manually runs Google Vision OCR when needed (Manual Scan Only, evidence only) and matches against authoritative AUB CSV records -> For an unposted bank-verified payment, authorized staff applies it via `Apply to Billing` (`postPayment` with `concern:{id}`, no second-person approval) -> For any adjustment to an already-posted financial record, staff submits an OR-03 Correction Modal request requiring independent `accounting_manager` approval (Option A). OCR and bank matches never post automatically.
5. **Bank reconciliation.** AUB statement file → Evidence imports it and reads posted payments from the Ledger → matches go to Accounting review. A match never posts by itself.
6. **Term close.** Fee Catalogue checks term activity with Billing (`TermActivityReader`) and close blockers with the Ledger (`TermCloseBlockerReader`). A closed term cannot be reopened; collection on closed-term balances continues.

## 8. Gaps found when mapping the BPA to M0

| ID | Gap | Decision | Status |
|---|---|---|---|
| G-1 | The BPA Level 1 draws **Student Account Portal** as a PMS module, but the owner's scope decision (2026-11-16) makes the Student Portal an **external consumer** of `/api/v1` | Redraw it in the BPA as a dashed external box, with the same data flows going through the API | **APPROVED 2026-11-17.** Done in the BPA (PR #21, `5f8a4ce`, AD-8) |
| G-2 | **Departmental Fees** has no code and no owner in M0 | Price list owned by Fee Catalogue and Policy, the same pattern as the school-sale catalogue. The charge and payment owner waits for DEP-2 to DEP-4 | **APPROVED 2026-11-17** (price-list owner). DEP-2 to DEP-4 still open |
| G-3 | **Billing Adjustment and Student Credit** has no code (no `student_credit` anywhere) | Adjustments in Billing and Assessment; the Student Credit Ledger in Payment and Ledger | **APPROVED 2026-11-17** |
| G-4 | **Enrollment Department** has no adapter. The Registrar clients mix term, cohort and enrollment status (ENR-7) | Billing owns the Enrollment adapter both ways. It receives "student at Payment step" and sends "payment step complete" after consuming `payment.posted`, because PAY-1 is a rule about the student's obligations | **APPROVED 2026-11-17.** Done in the BPA (posted payments → Billing → Enrollment). Enrollment process questions Q1 to Q7 are still open |
| G-5 | **Curriculum Department** is not in M0 | Billing owns the Curriculum adapter, used only by FS-T16 | None now; blocked by the Curriculum data contract |
| G-6 | M0 lists 12 candidates from the project rules; the BPA adds modules that M0 had no row for (AY and Term, Payment Fee Policy, Departmental Fees) | Map them inside existing services (section 4). **No new service is proposed.** | None |

## 9. What this document does not decide

- **The extraction order and timing** stay in `EXTRACTION_PLAN.md` (Notification first, OCR second, Fee Catalogue third; Billing and Ledger last). This document does not change them.
- **The baseline branch (Q-1) is decided:** Option A, baseline `80dcc2b` (owner, 2026-11-16). The merge into the rebuild line is a separate approved task (`00-baseline/MAIN_RECONCILIATION.md`). The HostForge questions Q-2 to Q-13 stay open.
- **API paths** shown here are logical owners, not approved endpoints. The proposed `/api/v1` and `/internal/v1` contracts and the gateway route table are in [`API_CONTRACT_CATALOGUE.md`](API_CONTRACT_CATALOGUE.md); they wait for G0-12. Service identity and the security controls at each boundary are in [`SECURITY_ARCHITECTURE.md`](SECURITY_ARCHITECTURE.md).

## 10. Open decisions for the owner

1. Approve or change the rest of this document: the BPA-to-service mapping (section 4), the integration owners (section 5), and the needed contracts (section 6).

G-1 to G-4 were **APPROVED by the owner on 2026-11-17** and are recorded in the BPA README as AD-8.

---

## 11. 2026-12-20 Consolidated Business Rules Alignment

Subsequent owner-approved business specifications (`docs/accounting-authority-and-rbac-decisions.md`, `docs/sms2-billing-process.md`, `docs/sms2-fee-setup-specification.md`, `docs/school-sales-business-rules.md`, and `docs/sms2-payment-concern-specification.md`) refine operational ownership across these services without altering the 10-service target topology:

- **Six Canonical Roles:** `accounting_manager` is an active, required canonical role (OR-01..OR-05) owning Bulk Billing run-level approval (`billing.bulk.approve`), OR-03 posted financial correction approval across all modules (Option A), refunds/reversals, Cashier/School Sales void & refund approval, and escalated cash reconciliation discrepancies.
- **School Sales Domain:** Strictly Cash-Only (PayMongo QR Ph excluded; no partial payments); Accounting Admin owns flexible non-hardcoded categories, catalog, effective-dated pricing, and inventory configuration (`Fee Catalogue & Policy` + inventory context); Cashier owns checkout, receipts, and daily cash closing (`Collections & Cashier`); Accounting Officer verifies daily cash reconciliation; Accounting Manager approves voids/refunds and escalated discrepancies.
- **Payment Concern & Bank Reconciliation:** Strictly Manual Scan Only for Google Vision OCR; AUB CSV is the authoritative source of truth; separate ownership maintained using a stable internal bank transaction ID; staff availability (`Available`/`Busy`/`Offline`) with lowest-workload and FIFO queue assignment; Allow+Flag duplicate HelloMoney detection; 3-business-day SLA with pause/resume; Option A boundary separating unposted `Apply to Billing` (no second-person approval) from already-posted OR-03 corrections (Accounting Manager approval).
