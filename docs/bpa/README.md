# Payment Management System: Business Process Architecture (To-Be)

**Status:** working draft, reviewed against the latest consolidated business understanding. Every requirement is classified with one of four labels (see [Classification](#classification)). Nothing in this folder changes application code.

## Classification

| Label | Meaning |
|---|---|
| **CONFIRMED BUSINESS RULE** | Stated by the client, Accounting, or the project owner |
| **PROPOSED SYSTEM SOLUTION** | Our recommended design. It needs sign-off before it becomes a rule |
| **UNRESOLVED BUSINESS POLICY** | A decision the business still has to make. Not answered here |
| **TECHNICAL IMPLEMENTATION REQUIREMENT** | Something the system must do or change to support the rules |

## Architecture decisions applied

| ID | Decision | Effect on this documentation |
|---|---|---|
| AD-1 | ~~**Four canonical fee categories.**~~ **SUPERSEDED by AD-6 (2026-11-15).** Originally: Tuition, Miscellaneous, Supplementary and Departmental must all be supported. Still valid: category, applicability and requirement are separate concepts, and a term does not need a fee in every category. | FS-1 to FS-3a; Level 2 step 3; hierarchy item 1.3 |
| AD-2 | **Closed term and exceptional corrections.** Ordinary modifications and new billing stay blocked after closure. Exceptional financial corrections remain possible through controlled reversal or billing adjustment, without reopening the term. | CLS-1 to CLS-5 (CLS-3a student-level, CLS-3b fee configuration); "Term closed?" gateway in both replacement flows; Close Term annotations; hierarchy item 8.8 |
| AD-3 | **Automatic per-student billing.** The PMS generates the assessment when it receives and validates the Enrollment Department's Payment-step notification. The Accounting Officer monitors and handles exceptions. Controlled batch operations are kept for administrative use. | BILL-1 to BILL-11; Student Billing moved to the PMS lane in the BPMN models; hierarchy items 2.1 to 2.9 |
| AD-4 | **Fee category is separate from payment allocation priority.** Categories describe the nature of a fee. Allocation priority decides how payments are distributed. Existing allocation rules are preserved until Accounting confirms the allocation policy. | ALLOC-1 to ALLOC-5; FS-12 |
| AD-5 | **Billing is separate from balance settlement.** Generating or updating an assessment publishes the obligations and outstanding balance to the Student Portal. It does not demand immediate full payment. Payment is a separate, student-initiated event, and students may settle progressively during the term, subject to approved payment policies, deadlines and enrollment requirements. | SET-1 to SET-11; context BPMN payment flow redrawn (no billing-to-channel link, student-initiated payment events, partial vs full settlement); hierarchy 2.6, 3.0, 4.4 |
| AD-6 | **Two fixed fee categories and a separate Departmental Fees price list** (project owner, 2026-11-15; J1). The only fee categories are **Academic Fee** and **Non-Academic Fee**, organised as Category → Fee Group → Fee Breakdown (for example Non-Academic → Miscellaneous Fee → Registration). Miscellaneous and Supplementary are Fee Groups, not categories. **Departmental fees are the fees for documents a student requests from the Registrar.** They are kept in a **separate price list** (not in Fee Setup, not in enrollment assessment). How they are paid and released is not yet confirmed (DEP-2, DEP-3). | Replaces AD-1's four categories; FS-1, FS-1a, FS-4a, FS-11, FS-12, ALLOC-1, ALLOC-2; new DEP requirements; BPA Level 1 |
| AD-7 | **Microservices target** (project owner decision, 2026-11-15). The target architecture is microservices with REST APIs. The current PHP application is a legacy modular monolith, migrated incrementally. The modules in the BPA describe business processes; they are not automatically one deployable service each. | Resolves the microservices vs modular-monolith contradiction; `modules/payment/.agents/rules/payment-system.md` and `.agents/skills/payment-architecture/SKILL.md` updated to match |
| AD-8 | **Logical architecture gaps G-1 to G-4 approved** (project owner, 2026-11-17; `docs/payment-rebuild/05-architecture/LOGICAL_SYSTEM_ARCHITECTURE.md`, PR #24). **G-1:** the Student Portal belongs to another department and is an external consumer of the PMS `/api/v1`, so it is drawn as an external box. **G-2:** the Departmental Fees price list is owned by the Fee Catalogue and Policy service. **G-3:** billing adjustments belong to Billing and Assessment; the Student Credit Ledger belongs to Payment and Ledger. **G-4:** Student Billing and Assessment owns the Enrollment Department integration in both directions, so it sends "payment step complete" after it receives the posted payment. | BPA Level 1 (Student Portal external; posted payments to Billing; payment step complete from Billing); ENR-5; Level 1 flow table and module mapping |

## BPA Level 1: module interaction (main deliverable)

**[`bpa-level-1-payment-management-system.png`](bpa-level-1-payment-management-system.png)**, editable as [`.drawio`](bpa-level-1-payment-management-system.drawio) (open at app.diagrams.net) · [`.svg`](bpa-level-1-payment-management-system.svg)

Title: **BPA Payment Management System, Level 1 (To-Be)**. Revised 2026-11-15 after the FS-T1 fee-setup decisions and an architecture review.

Solid boxes are PMS modules. Dashed boxes are external groups or systems we integrate with: the Student Portal (other department), the Enrollment Department, Registrar, Curriculum Department, PayMongo, Google Cloud Vision OCR, AUB Bank and the email service. Each arrow is a labeled data flow; dashed arrows carry data exchanged with an external group. The grey band at the bottom is a **cross-cutting control** that applies to every PMS module, so it is not drawn as one arrow per module.

All flows are **To-Be**. Not yet implemented (verified against the code on 2026-11-15): Academic Year and Term Management, the Curriculum and Registrar integrations, Departmental Fees, per-unit tuition, and School Sales voids and reversals (the tables exist, but no code writes to them).

| From | Data | To |
|---|---|---|
| Academic Year and Term Management | Open term | Fee Setup Configuration |
| Academic Year and Term Management | Term status (Open / Closed) | Student Billing and Assessment |
| Student Billing and Assessment | Pending activity (close-term checks only; a closed term is never reopened) | Academic Year and Term Management |
| Enrollment Department | Students at the Payment step | Student Billing and Assessment |
| Registrar | Student information, program and year level | Student Billing and Assessment |
| Registrar | Program and year-level codes (an admin-maintained list until Registrar is connected) | Fee Setup Configuration |
| Registrar | Document requests (process pending confirmation) | Departmental Fees |
| Curriculum Department | Subjects and units per program, year level and term (per-unit tuition) | Student Billing and Assessment |
| Fee Setup Configuration | Active fee schedule | Student Billing and Assessment |
| Payment Fee Policy | Processing fee policy (passed to the student or absorbed by the school) | Online Payment (QR Ph) |
| Fee Setup Configuration | Affected assessments (fee version replacement) | Student Billing: Billing Adjustment (module "Billing Adjustment and Student Credit") |
| Billing Adjustment and Student Credit | Credits and adjustments | Student Billing and Assessment |
| Student Billing and Assessment | Assessments and payable balances | Student Portal (external, through the PMS `/api/v1`) |
| Student Billing and Assessment | Student balances | Walk-in Payment Collection |
| Walk-in Payment Collection | Excess cash as Student Credit | Billing Adjustment and Student Credit |
| Student Portal | Pay online request | Online Payment (QR Ph) |
| Online Payment (QR Ph) | QR Ph payment request | PayMongo |
| PayMongo | Signed payment status webhook | Payment Verification and Allocation |
| Online Payment / Walk-in / Payment Concern | Pending QR payments, walk-in payments, verified concern payments | Payment Verification and Allocation |
| Payment Verification and Allocation | Posted payments | Student Billing and Assessment |
| Student Billing and Assessment | Payment step complete (after checking posted payments against the down-payment rule, PAY-1) | Enrollment Department |
| Payment Verification and Allocation | Payment history and updated balance | Student Portal |
| Payment Verification and Allocation | Collections | Collection Reports and Analytics |
| Payment Verification and Allocation | Recorded payments | AUB Bank Reconciliation |
| Payment Verification and Allocation / School Item Sales / User Accounts | Confirmations and receipts, sale notifications, login and password-reset emails | Email service |
| Student Portal | Payment concern and receipt upload | Payment Concern and Receipt Verification |
| Payment Concern and Receipt Verification ↔ Google Cloud Vision OCR | Receipt images → extracted text, for human review only | — |
| AUB Bank | Bank statement file | AUB Bank Reconciliation |
| AUB Bank Reconciliation | Bank matches for Accounting review (a match is not a confirmed payment) | Payment Concern and Receipt Verification |
| School Item Sales | School sales, net of voids and reversals (reported separately from academic collections) | Collection Reports and Analytics |
| User Accounts and Role Management | Roles and permissions | Cross-cutting controls |
| Cross-cutting controls (every module) | Audit events | Audit Logs |

**Cross-cutting controls for every PMS module:** authentication, session management, role-based access control for `mis_admin`, `accounting_admin`, `accounting_officer`, `cashier` and `student`, and audit events.

**Verified in code for the new boxes:** Payment Fee Policy is `PaymentFeePolicyService.php` (`pass_to_student` or `absorb_by_school`), applied to QR Ph in `api/paymongo/create-qr-payment.php`. The processing-fee rates themselves are hardcoded in `ConvenienceFeeService.php`. School Item Sales records `cashier_transactions` of type `SCHOOL_SALE` with an official receipt (`CashSaleService.php`).

## Process hierarchy (decomposition of the Level 1 modules)

**[`bpa-payment-management-system.png`](bpa-payment-management-system.png)**, editable as [`.drawio`](bpa-payment-management-system.drawio) (open at app.diagrams.net) · [`.svg`](bpa-payment-management-system.svg)

Level 0 is the Payment Management System. Level 1 processes are grouped as Management, Core and Support, each with its Level 2 sub-processes. Green items are new in the To-Be; dashed items are supporting (run as needed).

| Group | Level 1 process | Owner |
|---|---|---|
| Management | 9.0 Collection Reporting and Analytics | Accounting Officer / Admin |
| Management | 10.0 System Administration and Security | MIS Admin |
| Core | 1.0 Fee Setup Configuration and Management | Accounting Admin |
| Core | 2.0 Student Billing and Assessment | PMS (automatic) / Accounting Officer (monitoring and exceptions) |
| Core | 3.0 Student Payment and Balance Settlement | Student / Cashier |
| Core | 4.0 Payment Verification and Student Ledger | Payment Management System |
| Core | 5.0 School Sales | Accounting Admin / Cashier |
| Support | 6.0 Payment Concern Handling | Student / Accounting Officer |
| Support | 7.0 AUB Bank Reconciliation | Accounting Officer / Admin |
| Support | 8.0 Billing Adjustment and Student Credit (new) | Accounting Officer |

A focused hierarchy of 1.0 and 2.0 only is in [`bpa-fee-setup-and-billing.png`](bpa-fee-setup-and-billing.png) ([`.drawio`](bpa-fee-setup-and-billing.drawio)).

**Mapping: BPA Level 1 modules to hierarchy processes**

| BPA Level 1 module | Hierarchy process(es) |
|---|---|
| Academic Year and Term Management | Term items of 1.0 (for example 1.12 Close Academic Term); the hierarchy does not yet show it as its own process |
| Fee Setup Configuration | 1.0 |
| Payment Fee Policy | Not yet in the hierarchy |
| Departmental Fees | Not yet in the hierarchy |
| Student Billing and Assessment | 2.0 |
| Billing Adjustment and Student Credit (Student Billing: Billing Adjustment) | 8.0 |
| Student Portal (external since AD-8; it uses the PMS `/api/v1`) | Student-facing parts of 2.0, 3.0, 4.0 and 6.0 (2.6, 3.1, 3.4, 4.6, 6.1) |
| Online Payment (QR Ph) | 3.0 (3.1, 3.4, 3.5, 3.6, 3.8) |
| Walk-in Payment Collection | 3.0 (3.1, 3.2, 3.3, 3.5, 3.7, 3.8) |
| School Item Sales | 5.0 |
| Payment Verification and Allocation | 4.0 (4.1 to 4.5) |
| Payment Concern and Receipt Verification | 6.0 |
| AUB Bank Reconciliation | 7.0 |
| Collection Reports and Analytics | 9.0 |
| User Accounts and Role Management | 10.0 (10.1, 10.2) |
| Audit Logs | 10.0 (10.6) |

Processes 10.3 to 10.5 (PayMongo and Google OCR configuration, security monitoring) have no separate module box in the Level 1 diagram.

**Known outdated (to update in a separate task):** the process hierarchy, the Fee Setup focused hierarchy, and the earlier Level 2 Fee Setup model (now replaced by the To-Be BPMN) still say "four canonical categories" (AD-1) and do not show Academic Year and Term Management, Payment Fee Policy or Departmental Fees.

## BPMN process models (detail behind the BPA)

| Model | Diagram | Status |
|---|---|---|
| Overview of 1.0 → 2.0, with the Enrollment Department, Registrar and Student | [`level-1-fee-setup-and-billing.bpmn`](level-1-fee-setup-and-billing.bpmn) · [PNG](level-1-fee-setup-and-billing.png) | Draft |
| **1.0 Fee Setup Configuration and Management (To-Be, planned)**: A. create and open the academic term; B. configure, validate, activate and publish the fee schedule; C. fee version replacement; D. close and archive the term | [`bpmn-to-be-fee-setup.bpmn`](bpmn-to-be-fee-setup.bpmn) · [PNG](bpmn-to-be-fee-setup.png) | Draft (2026-11-18), PROPOSED. Uses AD-6 (two categories), FS-T1 Rev 3 and the ACTUAL term and close-blocker code. Replaces the Level 2 model below |
| 1.0 Fee Setup Configuration and Management (earlier Level 2) | [`level-2-fee-setup.bpmn`](level-2-fee-setup.bpmn) · [PNG](level-2-fee-setup.png) · [notes](level-2-fee-setup.md) | **Outdated**: still uses the four categories (AD-1). Kept for history; use the To-Be model above |
| **2.0 Student Billing and Assessment (To-Be, planned)**: A. assessment generation (automatic, one student at a time, plus authorized runs and exceptions); B. enrollment payment step completion; C. Billing Adjustment and Student Credit | [`bpmn-to-be-student-billing.bpmn`](bpmn-to-be-student-billing.bpmn) · [PNG](bpmn-to-be-student-billing.png) | Draft (2026-11-18), PROPOSED. Uses AD-3, AD-5, AD-8, BILL, REV, REP and the FS-T12 owner decisions (one billing per student-term; mid-term fees appended; append-only adjustments). The open policies (REV-4, REP-4, REP-5, CR-7, CLS-5, ENR-9) are shown as notes, not decided |
| **Integration: Fee Setup and Student Billing** | [`integration-fee-setup-and-billing.png`](integration-fee-setup-and-billing.png), editable as [`.drawio`](integration-fee-setup-and-billing.drawio) · [`.svg`](integration-fee-setup-and-billing.svg) | Draft (2026-11-18). Each contract is marked ACTUAL (exists in the rebuild code) or PROPOSED, PLANNED or FUTURE. Sources: `LOGICAL_SYSTEM_ARCHITECTURE.md`, `API_CONTRACT_CATALOGUE.md`, `DATA_OWNERSHIP_MATRIX.md` (PR #24) |
| Context: Student Billing (publication only), separate student-initiated payment and balance settlement (partial or full), Billing Adjustment, the Student Credit Ledger, and the enrollment hand-off | [`context-payment-landscape.bpmn`](context-payment-landscape.bpmn) · [PNG](context-payment-landscape.png) | Draft; detail pending |

The BPMN models are BPMN 2.0 and open in Camunda Modeler or at bpmn.io.

## BPMN overview: Fee Setup and Student Billing

| Element | Lane | What it does |
|---|---|---|
| **Main Process 1:** Fee Setup Configuration and Management | Accounting Admin | Defines configurations: fee groups and breakdowns under the two fee categories (AD-6), amounts and parameters, and applicability rules; validates, activates and publishes ([Level 2](level-2-fee-setup.md)) |
| Supporting **A.** Fee Version Replacement | Accounting Admin | Open terms only: corrects a fee configuration with a new version, even after billing; affected assessments go to Student Billing: Billing Adjustment. Closed term: routed to the exceptional post-closure correction path (CLS) |
| Supporting **B.** Close Academic Term | Accounting Admin | Locks the term's fee schedule; ordinary changes and new billing are blocked; exceptional corrections only (CLS) |
| Publish active fee configurations | PMS | Writes the **Active Fee Configurations** data store |
| **Main Process 2:** Student Billing and Assessment | PMS (automatic per student) | Validates the Enrollment Department's Payment-step notification, evaluates eligibility, distributes applicable fees, calculates amounts, and generates the assessment (AD-3) |
| Monitor billing results and handle exceptions | Accounting Officer | Reviews failed or exceptional assessments, investigates missing enrollment information, reprocesses eligible failed records |
| Post assessments and balances | PMS | Writes the student ledger and sends the assessment and payable balance to the **Student Portal** |

## Context: full payment process catalog

| # | Process | Owner (lane) | Trigger | Output |
|---|---|---|---|---|
| 1 | Fee Setup Configuration and Management | Accounting Admin | A fee schedule is needed for an academic term | Active Fee Schedule (data store) |
| 2 | Student Billing and Assessment | PMS (automatic); Accounting Officer monitors exceptions | Validated Enrollment Department notification (Payment step), or an authorized billing operation (BILL-4, BILL-10) | One canonical assessment record per student and term; obligations and outstanding balance published to the Student Portal. **No payment is demanded at this point** (SET-1, SET-2) |
| 3 | Walk-in Payment Collection | Cashier | **Student-initiated:** the student presents at the cashier, at any time in the term (SET-4) | Payment record; the student chooses **change or credit** for any excess |
| 4 | Online Payment (PayMongo QR Ph) | PMS | **Student-initiated** from the Student Portal (SET-4) | Payment record; never above the balance |
| 5 | Payment Verification and Allocation | PMS | A payment from 3 or 4 | Payment applied to assessment items; remaining balance updated; ends **partially settled** (further payments allowed) or **fully settled** (SET-5, SET-6) |
| 6 | Complete Enrollment Payment Step | PMS | The verified payment newly satisfies the down-payment rule (PAY-1) | "Payment step complete" sent to the Enrollment Department. **Not full settlement**: the remaining balance stays payable (SET-7) |
| 7 | Student Billing: Billing Adjustment (Billing Adjustment and Student Credit) | Accounting Officer | Affected assessments from a fee version replacement, an exceptional post-closure correction, or an excess or overpayment | Reversal or adjustment entries, and Student Credit Ledger entries; originals are kept |

## Participants and the data they provide

| Participant | Provides | Receives |
|---|---|---|
| **Enrollment Department** | Enrollment steps and status, academic year and semester, the "student at Payment step" signal, enrolled units | "Payment step complete" |
| **Registrar** | Student information: student number, name, program, year level | — |
| **Student** | Walk-in or online payment | Assessment, balance and payment history |

---

## Requirements register

### FS: Fee Setup and its separation from Student Billing

| ID | Requirement | Classification |
|---|---|---|
| FS-1 | The PMS has exactly **two fixed fee categories**: **Academic Fee** and **Non-Academic Fee**, with no category maintenance. Fees are organised as Category → Fee Group → Fee Breakdown; a group total is always the computed sum of its breakdowns (AD-6, J1). *Replaced the earlier four categories (AD-1).* | CONFIRMED BUSINESS RULE |
| FS-1a | "Mandatory" means both categories must be **supported**. It does **not** require every category to have a fee entry in every academic term (AD-1). | CONFIRMED BUSINESS RULE |
| FS-1b | A fee item is assessed to a student **only when its applicability rules are satisfied**. Belonging to a category never causes a charge by itself (AD-1). | CONFIRMED BUSINESS RULE |
| FS-2 | **Fee Setup defines configurations only**: categories, amounts and calculation parameters, applicability rules, versions. It never evaluates students and never creates, edits, or reverses an assessment. | CONFIRMED BUSINESS RULE |
| FS-3 | **Student Billing** evaluates student eligibility, distributes the applicable fees, calculates amounts, and generates assessments. | CONFIRMED BUSINESS RULE |
| FS-4 | Fee rules: Standard or One-Time (never charged twice); Required (included automatically when applicable) or Optional (included when the authorized billing user selects it); Fixed amount or Per Unit (enrolled units × rate). **Note (2026-11-15):** the FS-T1 decisions make every breakdown mandatory (no Optional, J4), and set tuition as per unit, configured as a Fixed amount until Curriculum units are available (OD-5). The decision documents are not yet in this repository. | CONFIRMED BUSINESS RULE |
| FS-4a | Three separate attributes of a fee item, never merged (AD-1). See the table below. | CONFIRMED BUSINESS RULE |
| FS-5 | Applicability supports all eligible students, program, year level and enrollment conditions, **plus exclusions**. | CONFIRMED BUSINESS RULE |
| FS-6 | Create a new schedule or copy an existing one. A copy creates new Draft versions and never modifies the source schedule. | CONFIRMED BUSINESS RULE |
| FS-7 | The PMS generates fee codes, validates configurations before review, and only validated versions can be activated. Activation does not bill students. | CONFIRMED BUSINESS RULE |
| FS-8 | Individual activation. | CONFIRMED BUSINESS RULE |
| FS-9 | **Batch fee activation** (activating several validated fee versions at once), only if the business process supports it. Not to be confused with administrative batch billing runs (BILL-4). | PROPOSED SYSTEM SOLUTION |
| FS-10 | A term cannot close while Draft versions remain. Closing locks the term's fee schedule and blocks ordinary modifications and new billing for that term. Exceptional corrections: see CLS. | CONFIRMED BUSINESS RULE |
| FS-11 | The two categories are fixed reference data, always available. Validation must **not** reject a term schedule because a category has no fee (FS-1a). | PROPOSED SYSTEM SOLUTION |
| FS-12 | Map every existing fee record (for example the seeded types Laboratory, Curriculum, Culinary, Uniform and Gear, Graduation Regalia) to a Fee Group under one of the two categories, or to another price list (School Item Sales, Departmental Fees). The mapping must **not** change payment allocation priority (AD-4, ALLOC). | TECHNICAL IMPLEMENTATION REQUIREMENT |

**Fee category, applicability and requirement (FS-4a)**

| Attribute | Question it answers | Values | Effect |
|---|---|---|---|
| **Fee category** | What kind of fee is this? | Academic Fee or Non-Academic Fee (AD-6) | Classification and reporting only. It decides neither who is charged nor payment order |
| **Fee applicability** | Which students does it apply to? | All eligible students, program, year level, enrollment conditions, plus exclusions | Decides whether the fee is assessed to a given student |
| **Fee requirement** | Is it charged automatically when applicable? | Required or Optional | Required: included automatically. Optional: included only when the authorized billing user selects it |

### REC: Preservation of history

| ID | Requirement | Classification |
|---|---|---|
| REC-1 | **Historical fee versions are preserved.** A correction is always a new version; the previous version becomes Superseded and is never overwritten or deleted. | CONFIRMED BUSINESS RULE |
| REC-2 | **Assessment snapshots are preserved.** Previously billed amounts are never silently recalculated when a fee configuration changes. | CONFIRMED BUSINESS RULE |
| REC-3 | **Payment records are preserved.** Payments, receipts and allocations are never edited or deleted. Corrections are separate, traceable entries. | CONFIRMED BUSINESS RULE |
| REC-4 | Every assessment line stores a calculation snapshot: the fee version, parameters (for example rate and units) and the final assessed amount. | TECHNICAL IMPLEMENTATION REQUIREMENT |
| REC-5 | Store raw amounts (assessed items, payments, adjustments) so that changes recompute automatically instead of relying on stored computed totals. | CONFIRMED BUSINESS RULE |
| REC-6 | Derive balances from ledger entries (items − payments ± adjustments) rather than storing a fixed total. Any stored total is only a recomputable cache. | PROPOSED SYSTEM SOLUTION |
| REC-7 | Every reversal, adjustment and credit entry records who, when, why, and the reference it relates to, and is written to the audit log. | TECHNICAL IMPLEMENTATION REQUIREMENT |

### REV: Rollback vs reversal vs adjustment

These are three different things and must not be used interchangeably.

| ID | Term | Definition | Classification |
|---|---|---|---|
| REV-1 | **Database transaction rollback** | Technical, automatic undo of an incomplete write when an operation fails (for example, one student fails during a bulk billing run). It leaves no business record and is never a business action. | TECHNICAL IMPLEMENTATION REQUIREMENT |
| REV-2 | **Controlled financial record reversal** | A deliberate business action that cancels an unpaid assessment item by adding a **new reversing entry** with reason, actor, time and reference. The original item stays visible. | PROPOSED SYSTEM SOLUTION |
| REV-3 | Precondition for reversal: allowed only when the affected item has **no payment transactions**, and only after checks that keep data integrity. It follows a standard procedure. | CONFIRMED BUSINESS RULE |
| REV-4 | The exact standard operating procedure for reversal: who may perform it, whether approval is needed, and student notification. | UNRESOLVED BUSINESS POLICY |
| REV-5 | **Billing adjustment** | A business action by the Accounting Officer that changes the amount due on an assessment that already has payments, through a separate **adjustment entry** (increase or decrease). The original assessment and payments stay unchanged. | PROPOSED SYSTEM SOLUTION |
| REV-6 | Billing adjustment belongs to Student Billing, not Fee Setup. | CONFIRMED BUSINESS RULE |
| REV-7 | Recovery of a failed bulk billing run uses transaction rollback per student plus retry of failed students. It never uses a financial reversal. | TECHNICAL IMPLEMENTATION REQUIREMENT |

### REP: Fee Version Replacement impact on assessments

| ID | Requirement | Classification |
|---|---|---|
| REP-1 | Replacement is allowed even if the previous version was already used in billing. It creates a new version, and the previous one becomes Superseded. | CONFIRMED BUSINESS RULE |
| REP-2 | Fee Setup hands the affected assessments to **Student Billing: Billing Adjustment** and never edits them itself. | CONFIRMED BUSINESS RULE |
| REP-3 | Handling by assessment state: see the table below. | PROPOSED SYSTEM SOLUTION, except where marked |

| State of the affected assessment item | Handling | Classification |
|---|---|---|
| **Not yet assessed** with the old version | Future assessments use the new version. Nothing to correct. | CONFIRMED BUSINESS RULE |
| **Unpaid** (no payment transactions) | Controlled reversal (REV-2) of the affected item, then re-assessment with the new version. | Precondition CONFIRMED (REV-3); mechanism PROPOSED SYSTEM SOLUTION |
| **Partially paid** | No reversal. A billing adjustment for the difference between the old and new amounts. If the corrected amount is **below what was already paid**, the excess goes to the Student Credit Ledger, or is refunded (REP-4). If the corrected amount is **higher**, see REP-5. | PROPOSED SYSTEM SOLUTION |
| **Fully paid** | No reversal. A billing adjustment. A decrease creates an excess for the Student Credit Ledger, or a refund (REP-4). An increase: see REP-5. | PROPOSED SYSTEM SOLUTION |
| REP-4 | Whether an excess caused by a fee correction is credited or refunded, and the rule for graduating or dropping students. | UNRESOLVED BUSINESS POLICY |
| REP-5 | Whether an **increase** from a corrected fee may be charged to students who already paid or are partially paid, and when it is due. | UNRESOLVED BUSINESS POLICY |
| REP-6 | Fee Version Replacement as modeled applies to **open terms only**. Both replacement flows check "Term closed?" first; for a **closed** term the request is routed to the exceptional post-closure correction path (CLS-2 to CLS-5) and never reopens the term. | CONFIRMED BUSINESS RULE |

### CR: Student Credit Ledger

| ID | Requirement | Classification |
|---|---|---|
| CR-1 | At the cashier, any cash given above the balance is returned as change **or** kept as Student Credit, depending on the student's choice. | CONFIRMED BUSINESS RULE |
| CR-2 | Student Credit is a **separate ledger** from the assessment ledger. | PROPOSED SYSTEM SOLUTION |
| CR-3 | Every credit entry is traceable: student, term, **source** (cashier excess with the receipt number, or an overpayment caused by an adjustment with its adjustment reference), amount, actor, and time. | PROPOSED SYSTEM SOLUTION |
| CR-4 | Every **application** of credit to an assessment, and any refund, is a separate entry linked to its source credit. | PROPOSED SYSTEM SOLUTION |
| CR-5 | The **remaining credit balance** = sources − applications − refunds, always derivable from the entries. | PROPOSED SYSTEM SOLUTION |
| CR-6 | **Automatic** application of available credit to the student's next assessment. | PROPOSED SYSTEM SOLUTION. **Not policy until confirmed** (CR-7) |
| CR-7 | Whether credit is applied automatically or only on request, whether it expires, who approves refunds, and handling for graduating or dropping students. | UNRESOLVED BUSINESS POLICY |
| CR-8 | Whether one cash excess may be **split** between change and credit. | UNRESOLVED BUSINESS POLICY |

### CLS: Closed academic term and exceptional corrections

| ID | Requirement | Classification |
|---|---|---|
| CLS-1 | After closure, **ordinary modifications** to the term's fee schedule and **new billing** for the term stay blocked (AD-2). | CONFIRMED BUSINESS RULE |
| CLS-2 | **Exceptional financial corrections** remain possible after closure **without reopening the term** (AD-2). | CONFIRMED BUSINESS RULE |
| CLS-3a | **Student-level financial correction** (Student Billing: Billing Adjustment, Accounting Officer): after closure, affected student assessments go through controlled reversal (unpaid items) or billing adjustment (partially or fully paid items). Original fee versions, assessments and payment records are preserved (AD-2). | CONFIRMED BUSINESS RULE |
| CLS-3b | **Fee configuration correction** (Fee Setup, Accounting Admin): whether a corrective fee version may be recorded against a closed term's schedule. It is part of CLS-5 and is not decided here. | UNRESOLVED BUSINESS POLICY |
| CLS-4 | Each exceptional correction is a separately authorized, audited action. It references the closed term, the original assessment line and fee version, any affected payments, the reason, the requester and the approver. The term's lock state does not change. | PROPOSED SYSTEM SOLUTION |
| CLS-5 | The exact authorization and approval policy for post-closure corrections: who may request, who approves, which correction types are allowed, and whether a corrective fee version may be recorded against the closed schedule. | UNRESOLVED BUSINESS POLICY |

### BILL: Student Billing trigger and Accounting Officer role

| ID | Requirement | Classification |
|---|---|---|
| BILL-1 | The PMS generates the assessment **automatically per student** when it **receives and validates** an Enrollment Department notification that the student reached the Payment step (AD-3). | CONFIRMED BUSINESS RULE |
| BILL-2 | Manual billing initiation for each individual student is **not** required (AD-3). | CONFIRMED BUSINESS RULE |
| BILL-3 | Accounting Officer responsibilities: monitor billing results; review failed or exceptional assessments; investigate missing enrollment information; reprocess eligible failed records; handle billing adjustments and payment concerns (AD-3). | CONFIRMED BUSINESS RULE |
| BILL-4 | **Administrative batch billing runs** remain available for appropriate administrative purposes (AD-3). Not to be confused with batch fee activation (FS-9). | CONFIRMED BUSINESS RULE |
| BILL-5 | **Canonical assessment record.** Each student has exactly one canonical assessment record per academic year and semester. The initial assessment creates it, and a duplicate initial record is never created. Every later legitimate change is a separately recorded, traceable entry on that record: additional applicable fees, Optional fee selections, re-assessment after a controlled reversal, billing adjustments, and credit applications. No change creates a second record or edits an existing entry. | PROPOSED SYSTEM SOLUTION |
| BILL-5a | **Generation idempotency.** Generation is idempotent: the same Enrollment event, or a reprocess of the same record, gives the same result. A fee version already active on the record is not added again. Database constraints enforce this, not application checks alone. | TECHNICAL IMPLEMENTATION REQUIREMENT |
| BILL-5b | **Financial operation idempotency is separate.** Reversals, re-assessments, adjustments and credit applications are distinct operation types, each with its own idempotency key. Generation idempotency (BILL-5a) must not block them. | TECHNICAL IMPLEMENTATION REQUIREMENT |
| BILL-5c | **Constraint reconciliation (PENDING VERIFICATION).** The existing key `uq_billing_items_billing_fee_version (billing_id, fee_version_id)` allows one line per fee version per record. It must be reconciled with REV-2 and REP-3 so that a fee version reversed by a controlled reversal can be re-assessed. No migration is prescribed until the future data model is designed. | TECHNICAL IMPLEMENTATION REQUIREMENT |
| BILL-6 | **Duplicate event prevention:** every Enrollment notification has a unique event identifier. A repeated or replayed notification is acknowledged without creating a duplicate initial record or any new entry (BILL-5a). | TECHNICAL IMPLEMENTATION REQUIREMENT |
| BILL-7 | **Reliable event processing:** validate the notification (authenticity, student identity, term, required fields) before use; persist it before processing; record its processing status; retry transient failures with backoff; send records that fail validation or keep failing to an exception queue for the Accounting Officer (BILL-3). | TECHNICAL IMPLEMENTATION REQUIREMENT |
| BILL-8 | Each student is processed in its own database transaction, so one failure rolls back only that student (REV-1, REV-7). | TECHNICAL IMPLEMENTATION REQUIREMENT |
| BILL-9 | Which administrative purposes justify an administrative batch billing run, and who may start one. | UNRESOLVED BUSINESS POLICY |
| BILL-10 | **Shared generation path.** Automatic event processing, failed-record reprocessing and administrative batch billing runs all call the **same per-student generation operation**. No other operation may create assessment records directly. See the table below. | PROPOSED SYSTEM SOLUTION |
| BILL-11 | The automatic path runs under an **authenticated service identity** (service-to-service authentication), not a user session. | TECHNICAL IMPLEMENTATION REQUIREMENT |

**Billing operations and their duplicate guards (BILL-10)**

| Operation | Trigger | Actor | Scope | Duplicate guard |
|---|---|---|---|---|
| Automatic event processing (primary) | Validated Enrollment notification | PMS, authenticated service identity (BILL-11) | One student | Event ID (BILL-6) plus the canonical student-term record (BILL-5, BILL-5a) |
| Failed-record reprocessing | Exception-queue item | Accounting Officer (BILL-3) | That record | Same per-student operation and guards |
| Administrative batch billing run | Administrative purpose (BILL-9, unresolved) | Unresolved (BILL-9) | Cohort | Each student goes through the same per-student operation; a batch never bypasses it |

Existing and verified: today `accounting_officer` holds `billing.bulk.create`, `billing.bulk.process` and `billing.bulk.retry`; `billing.bulk.approve` is granted to `accounting_admin` but no API action uses it. This records the current state only and is not a To-Be permission rule.

### DEP: Departmental Fees (document requests)

| ID | Requirement | Classification |
|---|---|---|
| DEP-1 | Departmental fees are the fees for **documents a student requests from the Registrar**. They have their **own price list**, separate from Fee Setup and from enrollment assessment (AD-6). | CONFIRMED BUSINESS RULE |
| DEP-2 | How a document request is paid: cashier, online QR Ph, or both; and whether payment is required before release. | UNRESOLVED BUSINESS POLICY |
| DEP-3 | Whether the PMS must report paid requests back to the Registrar so the document can be released, and how the Registrar sends requests to the PMS. | UNRESOLVED BUSINESS POLICY |
| DEP-4 | Who maintains the Departmental Fees price list. | UNRESOLVED BUSINESS POLICY |
| DEP-5 | No code, table or API for Departmental Fees exists yet (verified 2026-11-15). | TECHNICAL IMPLEMENTATION REQUIREMENT |

### ALLOC: Fee category vs payment allocation priority

| ID | Requirement | Classification |
|---|---|---|
| ALLOC-1 | The fee categories describe the **nature** of a fee. **Payment allocation priority** decides how an incoming payment is distributed among outstanding fee items. They are separate concepts (AD-4). | CONFIRMED BUSINESS RULE |
| ALLOC-2 | Mapping existing fee records to the categories must not assume or cause a change in the existing allocation order (AD-4). | CONFIRMED BUSINESS RULE |
| ALLOC-3 | The existing allocation rules are preserved unchanged until Accounting confirms the actual allocation policy (AD-4). Today `PaymentAllocationService.php` supports Enrollment, General, Category and Specific-item allocation contexts; the Enrollment and General contexts order items by `fee_categories.priority_order`. | CONFIRMED BUSINESS RULE |
| ALLOC-4 | Store the canonical category separately from the allocation-priority attribute, so a change to one never changes the other. The exact schema is to be designed with the database owner. | TECHNICAL IMPLEMENTATION REQUIREMENT |
| ALLOC-5 | The actual payment allocation policy: order of priority, and whether it should follow the new categories. | UNRESOLVED BUSINESS POLICY |

### SET: Student payment and balance settlement

| ID | Requirement | Classification |
|---|---|---|
| SET-1 | Once an assessment is generated or updated, the PMS publishes the student's current financial obligations and outstanding balance to the Student Portal (AD-5). | CONFIRMED BUSINESS RULE |
| SET-2 | Billing generation or a balance update does **not** require immediate full payment. Students may settle progressively throughout the term, subject to the applicable payment policies, deadlines and enrollment requirements (AD-5). | CONFIRMED BUSINESS RULE |
| SET-3 | Students may review their assessment and outstanding balance without being forced into a payment transaction (AD-5). | CONFIRMED BUSINESS RULE |
| SET-4 | Payment processing starts **only** when the student initiates a payment (Student Portal) or presents at the cashier. Billing never starts a payment (AD-5). | CONFIRMED BUSINESS RULE |
| SET-5 | After successful payment verification and allocation, the PMS updates the remaining balance (AD-5). | CONFIRMED BUSINESS RULE |
| SET-6 | Students may make subsequent payments throughout the term until the balance is fully settled or the applicable payment deadline is reached (AD-5). | CONFIRMED BUSINESS RULE |
| SET-7 | **Enrollment payment-step completion** (PAY-1) is distinct from **full settlement** of all assessed fees. Completing the step leaves the remaining balance payable (AD-5). | CONFIRMED BUSINESS RULE |
| SET-8 | Student Billing is triggered by a validated Enrollment notification or an authorized billing operation (BILL-1, BILL-4, BILL-10), never by a payment. | CONFIRMED BUSINESS RULE |
| SET-9 | Model payment as separate, student-initiated events (walk-in, online) that end as **partially settled** or **fully settled**, with no sequence flow from billing to payment-channel selection. | PROPOSED SYSTEM SOLUTION |
| SET-10 | Payment deadlines (per term or period), consequences when a deadline passes (holds, penalties, access restrictions), installment schedules (for example per grading period), and whether a deadline affects enrollment status. None exist in the current code. | UNRESOLVED BUSINESS POLICY |
| SET-11 | A formal policy reference for PAY-1 and PAY-2. Both are recorded as confirmed by the project owner, but no school policy document has been cited. Diagrams therefore reference the rule IDs instead of hard-coding amounts. | UNRESOLVED BUSINESS POLICY |

Existing and verified: billing does not start a payment today. The student starts each payment from the Student Portal (`student-portal/pages/account-balance.php`) or at the cashier (`payment-collection-portal.php`), and both accept partial payments. Online payments are validated against a universal ₱1,000 minimum (PAY-6). No due dates, deadlines or installment schedules exist in the code.

### ENR: Enrollment Payment Step integration

| ID | Requirement | Classification |
|---|---|---|
| ENR-1 | Enrollment is handled by the **Enrollment Department**. The **Registrar** provides student information only. | CONFIRMED BUSINESS RULE |
| ENR-2 | Payment is a **mandatory enrollment step**, with no skipped steps. A student is not officially enrolled until the Payment step is complete. | CONFIRMED BUSINESS RULE |
| ENR-3 | Students must be **assessable while awaiting enrollment completion**, at the Payment step, and not only after reaching Enrolled status. | CONFIRMED BUSINESS RULE |
| ENR-4 | Billing for a student is triggered by a validated Enrollment Department notification that the student reached the Payment step (BILL-1). | CONFIRMED BUSINESS RULE |
| ENR-5 | After a verified payment that satisfies the down-payment rule (PAY-1), the PMS sends "Payment step complete" to the Enrollment Department. Student Billing and Assessment sends it, after it receives the posted payment (AD-8, G-4). | PROPOSED SYSTEM SOLUTION |
| ENR-6 | Remove the "Enrolled only" eligibility filter used today by bulk billing (`RegistrarCohortClient.php` requires `enrollment_status = Enrolled`). | TECHNICAL IMPLEMENTATION REQUIREMENT |
| ENR-7 | Separate integrations: the Enrollment Department (term, status, Payment-step signal, enrolled units, completion callback) and the Registrar (student information). Today one "Registrar" client does both. | TECHNICAL IMPLEMENTATION REQUIREMENT |
| ENR-8 | An integration contract with the Enrollment Department: transport (push or pull), message formats, identifiers, error handling. Build it behind an adapter with a test provider until the contract is known. | TECHNICAL IMPLEMENTATION REQUIREMENT |
| ENR-9 | What completes the Payment step, who marks it, which step is Payment, the list of enrollment statuses, the source of enrolled units, and how adds and drops are reported. | UNRESOLVED BUSINESS POLICY |

### PAY: Payment rules

| ID | Requirement | Classification |
|---|---|---|
| PAY-1 | **Enrollment down payment** (student not yet officially enrolled): minimum **₱1,000**. If the remaining balance is below ₱1,000, the student pays the exact remaining balance. | CONFIRMED BUSINESS RULE |
| PAY-2 | **During the semester** (student officially enrolled): any amount, no minimum, never above the balance. | CONFIRMED BUSINESS RULE |
| PAY-3 | **Online (PayMongo QR Ph):** partial payments allowed, **never above the balance**. Excess cannot happen online, so there is no change and no credit online. | CONFIRMED BUSINESS RULE |
| PAY-4 | **Cashier:** cash given may exceed the balance; the excess is change or Student Credit (CR-1). | CONFIRMED BUSINESS RULE |
| PAY-5 | Whether "down payment" or "during semester" applies is decided from the student's enrollment status reported by the Enrollment Department. | PROPOSED SYSTEM SOLUTION |
| PAY-6 | Replace today's universal ₱1,000 online minimum (`PaymentValidationService.php`, `student-portal/pages/account-balance.php`) with PAY-1 and PAY-2. | TECHNICAL IMPLEMENTATION REQUIREMENT |
| PAY-7 | Add the change-or-credit choice to the cashier collection screen (`payment-collection-portal.php` returns all excess as change today). | TECHNICAL IMPLEMENTATION REQUIREMENT |
| PAY-8 | Whether the ₱1,000 down-payment minimum also applies to **walk-in** payments at the cashier. Today the cashier has no minimum. | UNRESOLVED BUSINESS POLICY |

## Differences from the current system

| Area | Today | To-Be |
|---|---|---|
| Who gets billed | Bulk billing only takes students already **"Enrolled"** (`RegistrarCohortClient.php`) | Students at the **Payment step**, before Enrolled status (ENR-3) |
| Data sources | One "Registrar" client supplies the term, cohort and enrollment status | Enrollment Department and Registrar separated (ENR-7) |
| ₱1,000 minimum online | Applied to **every** online payment | Enrollment down payment only (PAY-1, PAY-2) |
| Cashier excess | Always returned as change | Student chooses change or credit (CR-1) |
| Student Credit | Does not exist | Separate traceable ledger (CR-2 to CR-5); automatic application proposed (CR-6) |
| Billing correction | No void, reversal, or adjustment | Controlled reversal for unpaid items, billing adjustment for partially or fully paid ones (REV, REP) |
| Fee categories | Seeded groups and types (Academic or Non-Academic, Tuition, Laboratory, …) and `fee_categories`, whose priority order also drives allocation | Two fixed categories (Academic, Non-Academic) with Fee Groups and Fee Breakdowns (FS-1, FS-12, AD-6), kept separate from allocation priority (ALLOC); document fees in a separate Departmental Fees price list (DEP) |
| Billing initiation | Accounting Officer previews and creates runs, then processes chunks | Automatic per student on a validated Enrollment notification; the Officer monitors and handles exceptions; administrative batch billing runs kept for administrative use (BILL) |
| Closed term | No term closure | Ordinary changes and new billing blocked; exceptional corrections only (CLS) |
| Billing vs payment | Already separate: payments are student-initiated and partial payments are accepted | Kept separate (SET-4, SET-9); settlement is tracked as partially or fully settled; payment-step completion is distinguished from full settlement (SET-7); deadlines unresolved (SET-10) |
| Fee applicability | Inclusion scopes only (course × year level) | Inclusions **and exclusions** (FS-5) |
| Fee versions | One version per fee per term, even archived | Replacement versions with the Superseded status (REP-1) |
| Calculation | Fixed amounts only | Fixed or Per Unit (FS-4) |
| Balances | Stored totals (`billing.total_amount`, `remaining_balance`) | Derived from ledger entries (REC-5, REC-6) |
| Enrollment hand-off | None | "Payment step complete" (ENR-5) |
| Academic terms | Free-text academic year and semester on each record | Academic Year and Term Management module: open, close, archive; no reopening (BPA Level 1) |
| Departmental fees | None | Separate document-request price list; Registrar sends requests (DEP) |

## Unresolved business policies

**Enrollment Department** (ENR-9)
1. How many enrollment steps are there, which one is Payment, and what are the steps before and after it?
2. How does the PMS learn that a student reached the Payment step: push or pull?
3. What completes the Payment step: a down payment of at least ₱1,000, or the full enrollment fees?
4. Who marks the step complete: the PMS automatically, or the Enrollment Department after checking the receipt?
5. Where do enrolled units come from (needed for Per Unit tuition)?
6. How are adds and drops after enrollment reported, so tuition can be adjusted?
7. What are the possible enrollment statuses?

**Registrar**

8. Which student fields are available, and how: API or export?
9. How is a program or year-level change (for example, a shiftee) reported?

**Accounting**

10. Excess caused by a fee correction (for example ₱800 billed, ₱500 correct, ₱800 paid): credit or refund? What about graduating or dropping students? (REP-4)
11. May an **increased** corrected fee be charged to students who already paid? (REP-5)
12. Credit application: automatic or on request? Does credit expire? Who approves refunds? (CR-7)
13. Can one cash excess be split between change and credit? (CR-8)
14. Does the ₱1,000 down-payment minimum also apply at the cashier? (PAY-8)
15. Reversal procedure: who may reverse, is approval needed, is the student notified? (REV-4)
16. Authorization and approval for exceptional post-closure corrections: who requests, who approves, which corrections are allowed, and whether a corrective fee version may be recorded against a closed schedule. (CLS-5)
17. Where do existing fees such as Laboratory, Curriculum, Culinary, Uniform and Gear, and Graduation Regalia belong: which Fee Group under the two categories, or School Item Sales, or Departmental Fees? (FS-12)
18. What is the actual payment allocation policy (priority order), and should it follow the new categories? (ALLOC-5)
19. Which administrative purposes justify a batch billing run, and who may start one? (BILL-9)
20. Payment deadlines, consequences of missing them, installment schedules, and whether deadlines affect enrollment status. (SET-10)
21. Which school policy document formally establishes PAY-1 (₱1,000 enrollment down payment) and PAY-2 (any amount during the semester)? (SET-11)

**Registrar: Departmental Fees** (process not yet confirmed)

22. How does the Registrar send document requests, how are they paid (cashier, online, or both), and must they be paid before release? (DEP-2)
23. Does the PMS report paid requests back to the Registrar for release? (DEP-3)
24. Who maintains the Departmental Fees price list? (DEP-4)

## Contradictions

### Resolved by the architecture decisions

| Earlier contradiction | Resolution |
|---|---|
| "Mandatory" categories vs applicability | AD-1: all four are supported, a term need not have a fee in each, and fees are assessed only when applicable (FS-1a, FS-1b) |
| Closed term vs replacement and adjustment | AD-2: ordinary changes and new billing are blocked; exceptional corrections are allowed without reopening the term (CLS); the authorization policy is unresolved (CLS-5) |
| Who starts billing | AD-3: automatic per student on a validated Enrollment notification; the Officer monitors and handles exceptions (BILL) |
| Four categories vs the current taxonomy and allocation order | AD-4: categories are mapped without changing allocation priority, which stays as-is until Accounting confirms it (ALLOC). Since AD-6 the categories are two, not four. |
| Microservices target vs "modular monolith first" (repository rules file, 2026-11-15 architecture review) | AD-7: the target is microservices; the current code is a legacy modular monolith migrated incrementally |
| AD-1 four categories vs the owner's two-category hierarchy (J1) | AD-6 supersedes AD-1: two categories; Miscellaneous and Supplementary are Fee Groups; Departmental fees are a separate document-request price list |

### Remaining

| Contradiction | Status |
|---|---|
| AD-1 / FS-1 "four categories" still appear in the process hierarchy and the Level 2 Fee Setup model | Open for the process hierarchy. The Level 2 Fee Setup model is replaced by the To-Be BPMN (2026-11-18), which uses AD-6. |
| FS-10 says a term cannot close while Draft versions remain, but `AcademicTermService::closeTerm` (rebuild branch) does not check Drafts. Its blockers come only from Payment and Ledger: pending payment verification, unresolved or unplaced payment concerns, unfinished reconciliation | Open (found 2026-11-18). Either add the Draft check to closeTerm or change FS-10. Shown as PENDING in the Fee Setup To-Be BPMN. |

The other open items are policy gaps (Q1 to Q24), not contradictions.
