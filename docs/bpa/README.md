# Payment Management System: Business Process Architecture (To-Be)

**Status:** working draft, reviewed against the latest consolidated business understanding. Every requirement is classified with one of four labels (see [Classification](#classification)). Nothing in this folder changes application code.

## Classification

| Label | Meaning |
|---|---|
| **CONFIRMED BUSINESS RULE** | Stated by the client, Accounting, or the project owner |
| **PROPOSED SYSTEM SOLUTION** | Our recommended design. It needs sign-off before it becomes a rule |
| **UNRESOLVED BUSINESS POLICY** | A decision the business still has to make. Not answered here |
| **TECHNICAL IMPLEMENTATION REQUIREMENT** | Something the system must do or change to support the rules |

## BPA Level 1: module interaction (main deliverable)

**[`bpa-level-1-payment-management-system.png`](bpa-level-1-payment-management-system.png)**, editable as [`.drawio`](bpa-level-1-payment-management-system.drawio) (open at app.diagrams.net) · [`.svg`](bpa-level-1-payment-management-system.svg)

Solid boxes are PMS modules. Dashed boxes are external parties: the Enrollment Department, Registrar, PayMongo, Google Cloud Vision OCR, AUB Bank and the email service. Each arrow is a labeled data flow; dashed arrows touch an external party.

| From | Data | To |
|---|---|---|
| Enrollment Department | Students at the Payment step | Student Billing and Assessment |
| Registrar | Student information | Student Billing and Assessment |
| Fee Setup Configuration | Active fee configurations and term status | Student Billing and Assessment |
| Fee Setup Configuration | Affected assessments (fee version replacement) | Billing Adjustment and Student Credit |
| Billing Adjustment and Student Credit | Credits and adjustments | Student Billing and Assessment |
| Student Billing and Assessment | Assessments and payable balances | Student Account Portal |
| Student Billing and Assessment | Student balances | Walk-in Payment Collection |
| Walk-in Payment Collection | Excess cash as Student Credit | Billing Adjustment and Student Credit |
| Student Account Portal | Pay online request | Online Payment (QR Ph) |
| Online Payment (QR Ph) | QR Ph payment request | PayMongo |
| PayMongo | Payment status webhook | Payment Verification and Allocation |
| Online Payment / Walk-in / Payment Concern | Pending QR payments, walk-in payments, verified concern payments | Payment Verification and Allocation |
| Payment Verification and Allocation | Payment step complete | Enrollment Department |
| Payment Verification and Allocation | Payment history and updated balance | Student Account Portal |
| Payment Verification and Allocation | Collections | Collection Reports and Analytics |
| Payment Verification and Allocation | Recorded payments | AUB Bank Reconciliation |
| Payment Verification and Allocation / School Item Sales / User Accounts | Confirmations and receipts, sale notifications, login and password-reset emails | Email service |
| Student Account Portal | Payment concern and receipt upload | Payment Concern and Receipt Verification |
| Payment Concern and Receipt Verification ↔ Google Cloud Vision OCR | Receipt images → extracted receipt text | — |
| AUB Bank | Bank statement file | AUB Bank Reconciliation |
| AUB Bank Reconciliation | Matched bank records | Payment Concern and Receipt Verification |
| AUB Bank Reconciliation / User Accounts | Reconciliation decisions, logins and account changes | Audit Logs (every module records its actions) |
| School Item Sales | School item sales | Collection Reports and Analytics |

## Process hierarchy (decomposition of the Level 1 modules)

**[`bpa-payment-management-system.png`](bpa-payment-management-system.png)**, editable as [`.drawio`](bpa-payment-management-system.drawio) (open at app.diagrams.net) · [`.svg`](bpa-payment-management-system.svg)

Level 0 is the Payment Management System. Level 1 processes are grouped as Management, Core and Support, each with its Level 2 sub-processes. Green items are new in the To-Be; dashed items are supporting (run as needed).

| Group | Level 1 process | Owner |
|---|---|---|
| Management | 9.0 Collection Reporting and Analytics | Accounting Officer / Admin |
| Management | 10.0 System Administration and Security | MIS Admin |
| Core | 1.0 Fee Setup Configuration and Management | Accounting Admin |
| Core | 2.0 Student Billing and Assessment | Accounting Officer |
| Core | 3.0 Payment Collection | Cashier / Student |
| Core | 4.0 Payment Verification and Student Ledger | Payment Management System |
| Core | 5.0 School Sales | Accounting Admin / Cashier |
| Support | 6.0 Payment Concern Handling | Student / Accounting Officer |
| Support | 7.0 AUB Bank Reconciliation | Accounting Officer / Admin |
| Support | 8.0 Billing Adjustment and Student Credit (new) | Accounting Officer |

A focused hierarchy of 1.0 and 2.0 only is in [`bpa-fee-setup-and-billing.png`](bpa-fee-setup-and-billing.png) ([`.drawio`](bpa-fee-setup-and-billing.drawio)).

## BPMN process models (detail behind the BPA)

| Model | Diagram | Status |
|---|---|---|
| Overview of 1.0 → 2.0, with the Enrollment Department, Registrar and Student | [`level-1-fee-setup-and-billing.bpmn`](level-1-fee-setup-and-billing.bpmn) · [PNG](level-1-fee-setup-and-billing.png) | Draft |
| 1.0 Fee Setup Configuration and Management | [`level-2-fee-setup.bpmn`](level-2-fee-setup.bpmn) · [PNG](level-2-fee-setup.png) · [notes](level-2-fee-setup.md) | Draft, ready for review |
| 2.0 Student Billing and Assessment | — | Pending (needs answers in [Unresolved business policies](#unresolved-business-policies)) |
| Context: payments, Billing Adjustment, the Student Credit Ledger, and the enrollment hand-off | [`context-payment-landscape.bpmn`](context-payment-landscape.bpmn) · [PNG](context-payment-landscape.png) | Draft; detail pending |

The BPMN models are BPMN 2.0 and open in Camunda Modeler or at bpmn.io.

## BPMN overview: Fee Setup and Student Billing

| Element | Lane | What it does |
|---|---|---|
| **Main Process 1:** Fee Setup Configuration and Management | Accounting Admin | Defines configurations: the four fee categories, amounts and parameters, and applicability rules; validates, activates and publishes ([Level 2](level-2-fee-setup.md)) |
| Supporting **A.** Fee Version Replacement | Accounting Admin | Corrects a fee with a new version, even after billing; affected assessments go to Student Billing |
| Supporting **B.** Close Academic Term | Accounting Admin | Locks the term's fee schedule; no new billing for that term |
| Publish active fee configurations | PMS | Writes the **Active Fee Configurations** data store |
| **Main Process 2:** Student Billing and Assessment | Accounting Officer (PMS computes) | Evaluates eligibility, distributes applicable fees, calculates amounts, and generates assessments for students at the enrollment **Payment step** |
| Post assessments and balances | PMS | Writes the student ledger and sends the assessment and payable balance to the **Student Portal** |

## Context: full payment process catalog

| # | Process | Owner (lane) | Trigger | Output |
|---|---|---|---|---|
| 1 | Fee Setup Configuration and Management | Accounting Admin | A fee schedule is needed for an academic term | Active Fee Schedule (data store) |
| 2 | Student Billing and Assessment | Accounting Officer (PMS computes) | Enrollment Department: student reached the **Payment step** | Assessment in the Student Ledger |
| 3 | Walk-in Payment Collection | Cashier | Student pays at the cashier | Payment record; the student chooses **change or credit** for any excess |
| 4 | Online Payment (PayMongo QR Ph) | PMS | Student pays online | Payment record; never above the balance |
| 5 | Payment Verification and Allocation | PMS | A payment from 3 or 4 | Payment applied to assessment items in the Student Ledger |
| 6 | Complete Enrollment Payment Step | PMS | The verified payment satisfies the down-payment rule | "Payment step complete" sent to the Enrollment Department |
| 7 | Billing Adjustment and Student Credit | Accounting Officer | Affected assessments from a fee version replacement, or an excess or overpayment | Reversal or adjustment entries, and Student Credit Ledger entries; originals are kept |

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
| FS-1 | Exactly **four mandatory fee categories**: **Tuition, Miscellaneous, Supplementary, Departmental**. | CONFIRMED BUSINESS RULE |
| FS-2 | **Fee Setup defines configurations only**: categories, amounts and calculation parameters, applicability rules, versions. It never evaluates students and never creates, edits, or reverses an assessment. | CONFIRMED BUSINESS RULE |
| FS-3 | **Student Billing** evaluates student eligibility, distributes the applicable fees, calculates amounts, and generates assessments. | CONFIRMED BUSINESS RULE |
| FS-4 | Fee rules: Standard or One-Time (never charged twice); Required (included automatically when applicable) or Optional (included when the authorized billing user selects it); Fixed amount or Per Unit (enrolled units × rate). | CONFIRMED BUSINESS RULE |
| FS-5 | Applicability supports all eligible students, program, year level and enrollment conditions, **plus exclusions**. | CONFIRMED BUSINESS RULE |
| FS-6 | Create a new schedule or copy an existing one. A copy creates new Draft versions and never modifies the source schedule. | CONFIRMED BUSINESS RULE |
| FS-7 | The PMS generates fee codes, validates configurations before review, and only validated versions can be activated. Activation does not bill students. | CONFIRMED BUSINESS RULE |
| FS-8 | Individual activation. | CONFIRMED BUSINESS RULE |
| FS-9 | Batch activation, only if the business process supports it. | PROPOSED SYSTEM SOLUTION |
| FS-10 | A term cannot close while Draft versions remain. Closing locks the term's fee schedule and blocks new billing for that term. | CONFIRMED BUSINESS RULE |
| FS-11 | The four categories are configuration data with these four seeded and required. They are not hard-coded logic, so names can be maintained without code changes. | PROPOSED SYSTEM SOLUTION |
| FS-12 | Map the existing taxonomy (fee groups and types such as Laboratory, Curriculum, Culinary, Uniform and Gear, Graduation Regalia) and `fee_categories` (used by payment-allocation priority) onto the four categories. | TECHNICAL IMPLEMENTATION REQUIREMENT |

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
| REP-2 | Fee Setup hands the affected assessments to Student Billing and never edits them itself. | CONFIRMED BUSINESS RULE |
| REP-3 | Handling by assessment state: see the table below. | PROPOSED SYSTEM SOLUTION, except where marked |

| State of the affected assessment item | Handling | Classification |
|---|---|---|
| **Not yet assessed** with the old version | Future assessments use the new version. Nothing to correct. | CONFIRMED BUSINESS RULE |
| **Unpaid** (no payment transactions) | Controlled reversal (REV-2) of the affected item, then re-assessment with the new version. | Precondition CONFIRMED (REV-3); mechanism PROPOSED SYSTEM SOLUTION |
| **Partially paid** | No reversal. A billing adjustment for the difference between the old and new amounts. If the corrected amount is **below what was already paid**, the excess goes to the Student Credit Ledger, or is refunded (REP-4). If the corrected amount is **higher**, see REP-5. | PROPOSED SYSTEM SOLUTION |
| **Fully paid** | No reversal. A billing adjustment. A decrease creates an excess for the Student Credit Ledger, or a refund (REP-4). An increase: see REP-5. | PROPOSED SYSTEM SOLUTION |
| REP-4 | Whether an excess caused by a fee correction is credited or refunded, and the rule for graduating or dropping students. | UNRESOLVED BUSINESS POLICY |
| REP-5 | Whether an **increase** from a corrected fee may be charged to students who already paid or are partially paid, and when it is due. | UNRESOLVED BUSINESS POLICY |
| REP-6 | Whether a replacement and its adjustments are allowed for a **closed** term (see [Contradictions](#contradictions-that-need-a-decision)). | UNRESOLVED BUSINESS POLICY |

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

### ENR: Enrollment Payment Step integration

| ID | Requirement | Classification |
|---|---|---|
| ENR-1 | Enrollment is handled by the **Enrollment Department**. The **Registrar** provides student information only. | CONFIRMED BUSINESS RULE |
| ENR-2 | Payment is a **mandatory enrollment step**, with no skipped steps. A student is not officially enrolled until the Payment step is complete. | CONFIRMED BUSINESS RULE |
| ENR-3 | Students must be **assessable while awaiting enrollment completion**, at the Payment step, and not only after reaching Enrolled status. | CONFIRMED BUSINESS RULE |
| ENR-4 | Billing for a student is triggered when the Enrollment Department reports that the student reached the Payment step. | PROPOSED SYSTEM SOLUTION |
| ENR-5 | After a verified payment that satisfies the down-payment rule (PAY-1), the PMS sends "Payment step complete" to the Enrollment Department. | PROPOSED SYSTEM SOLUTION |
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
| Fee categories | Seeded groups and types (Academic or Non-Academic, Tuition, Laboratory, …) and `fee_categories` | Four mandatory categories (FS-1, FS-12) |
| Fee applicability | Inclusion scopes only (course × year level) | Inclusions **and exclusions** (FS-5) |
| Fee versions | One version per fee per term, even archived | Replacement versions with the Superseded status (REP-1) |
| Calculation | Fixed amounts only | Fixed or Per Unit (FS-4) |
| Balances | Stored totals (`billing.total_amount`, `remaining_balance`) | Derived from ledger entries (REC-5, REC-6) |
| Enrollment hand-off | None | "Payment step complete" (ENR-5) |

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
16. Can a closed term's fees be replaced or adjusted? If so, by whom? (REP-6)
17. Where do existing fees such as Laboratory, Curriculum, Culinary, Uniform and Gear, and Graduation Regalia belong among the four categories, or do some move to School Item Sales? (FS-12)

## Contradictions that need a decision

1. **"Mandatory" categories vs applicability.** FS-1 calls all four categories mandatory, but applicability rules and exclusions (FS-5) mean a category such as Departmental may not apply to some students. Our reading: every term schedule must configure all four, but each student is charged only what applies. Please confirm.
2. **Closed term vs replacement and adjustment.** FS-10 says a closed term is locked and blocks new billing, while REP-1 allows replacement after billing. A correction discovered after closure would need either a replacement on a locked schedule or an adjustment that may count as "new billing" (REP-6).
3. **Who starts billing.** An earlier flow says the Accounting Officer initiates Student Billing. ENR-4 proposes that billing starts automatically when the Enrollment Department reports a student at the Payment step. The diagrams place Student Billing in the Accounting Officer lane, triggered by the Enrollment message. Choose: automatic per student, Officer-initiated batches, or automatic with Officer review.
4. **Four categories vs the current taxonomy.** The system has seeded fee groups and types, plus a `fee_categories` table whose priority order drives payment allocation (Tuition has ID 1). Moving to exactly four categories changes allocation priorities (FS-12, Q17).
