# Payment Management System: Business Process Architecture (To-Be)

**Status:** working draft. Items marked *pending* are waiting for answers from Accounting, the Enrollment Department, or the Registrar (see [Open questions](#open-questions)).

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

Level 0 is the Payment Management System. Level 1 processes are grouped as Management, Core and Support, each with its Level 2 sub-processes. Green items are new in the To-Be, and dashed items are supporting (run as needed).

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

A focused BPA of 1.0 and 2.0 only is in [`bpa-fee-setup-and-billing.png`](bpa-fee-setup-and-billing.png) ([`.drawio`](bpa-fee-setup-and-billing.drawio)).

## BPMN process models (detail behind the BPA)

| Model | Diagram | Status |
|---|---|---|
| Overview of 1.0 → 2.0, with the Enrollment Department, Registrar and Student | [`level-1-fee-setup-and-billing.bpmn`](level-1-fee-setup-and-billing.bpmn) · [PNG](level-1-fee-setup-and-billing.png) | Draft |
| 1.0 Fee Setup Configuration and Management | [`level-2-fee-setup.bpmn`](level-2-fee-setup.bpmn) · [PNG](level-2-fee-setup.png) · [notes](level-2-fee-setup.md) | Draft, ready for review |
| 2.0 Student Billing and Assessment | — | Pending (needs answers to Q1–Q5) |
| Context: payments, Billing Adjustment and Student Credit, enrollment hand-off | [`context-payment-landscape.bpmn`](context-payment-landscape.bpmn) · [PNG](context-payment-landscape.png) | Draft; detail pending (needs answers to Q10–Q12) |

The BPMN models are BPMN 2.0 and open in Camunda Modeler or at bpmn.io.

## BPMN overview: Fee Setup and Student Billing

| Element | Lane | What it does |
|---|---|---|
| **Main Process 1:** Fee Setup Configuration and Management | Accounting Admin | Configures categories, amounts and parameters, and applicability rules; validates, activates and publishes ([Level 2](level-2-fee-setup.md)) |
| Supporting **A.** Fee Version Replacement | Accounting Admin | Corrects a fee with a new version, even after billing; affected assessments go to Student Billing |
| Supporting **B.** Close Academic Term | Accounting Admin | Locks the term's fee schedule; no new billing for that term |
| Publish active fee configurations | PMS | Writes the **Active Fee Configurations** data store |
| **Main Process 2:** Student Billing and Assessment | Accounting Officer (PMS computes) | Starts when the Enrollment Department reports a student at the **Payment step**; uses Registrar student information and the active configurations to check eligibility, apply fees and calculate amounts |
| Post assessments and balances | PMS | Writes **Financial Records (student ledger)** and sends the assessment and payable balance to the **Student Portal** |

## Context: full payment process catalog

| # | Process | Owner (lane) | Trigger | Output |
|---|---|---|---|---|
| 1 | Fee Setup Configuration and Management | Accounting Admin | A fee schedule is needed for an academic term | Active Fee Schedule (data store) |
| 2 | Student Billing and Assessment | Accounting Officer (PMS computes) | Enrollment Department: student reached the **Payment step** | Assessment / Statement of Account in the Student Ledger |
| 3 | Walk-in Payment Collection | Cashier | Student pays at the cashier | Payment record; the student chooses **change or credit** for any excess |
| 4 | Online Payment (PayMongo QR Ph) | PMS | Student pays online | Payment record; never above the balance |
| 5 | Payment Verification and Allocation | PMS | A payment from 3 or 4 | Payment applied to assessment items in the Student Ledger |
| 6 | Complete Enrollment Payment Step | PMS | The verified payment is the enrollment down payment | "Payment step complete" sent to the Enrollment Department |
| 7 | Billing Adjustment and Student Credit | Accounting Officer | Wrong fee found after billing, or an overpayment | Adjustment or credit entry; the original assessment is kept |

## Participants and the data they provide

| Participant | Provides | Receives |
|---|---|---|
| **Enrollment Department** | Enrollment steps and status, academic year and semester, the "student at Payment step" signal, enrolled units | "Payment step complete" |
| **Registrar** | Student information: student number, name, program, year level | — |
| **Student** | Walk-in or online payment | Assessment / Statement of Account |

Enrollment is a sequence of steps with no skipping. A student is **not officially enrolled** until every step, including Payment, is complete. So billing must happen **when the student reaches the Payment step**, not after enrollment.

## Business rules

### Fee setup (process 1)
- Fee configurations are version-controlled. A correction is always a new version and never an overwrite.
- Only validated configurations can be activated. Activation does **not** bill students.
- A replacement is allowed even if the previous version was already used in billing. Fee Setup never edits existing assessments; the affected assessments are handed to Student Billing.
- A closed term locks the fee schedule and blocks new billing for that term.

### Payment rules (processes 3–6)

| Situation | Rule |
|---|---|
| **Enrollment down payment** (student not yet officially enrolled) | Minimum **₱1,000**, or the exact balance if it is lower |
| **During the semester** (student officially enrolled) | Any amount; no minimum |
| **Online** | Partial payments allowed, **never above the balance**; no change or credit |
| **Cashier** | If the cash given is more than the balance, the **student chooses**: change, or Student Credit applied to the next assessment |

### Billing correction and credit (process 7)
- Original assessments and payments are never edited. Corrections are separate adjustment entries.
- Wrong fee, **unpaid** assessment: roll back and re-assess. Rollback is allowed only when the assessment has no transactions.
- Wrong fee, **already paid**: Billing Adjustment. Any resulting overpayment becomes Student Credit (refund rules pending).
- Each assessment item stores its fee version, calculation parameters (for example rate × units) and the assessed amount. Balances are computed from the ledger entries (items, payments, adjustments, credits) rather than stored as a fixed total, so a rollback recomputes them automatically.

## Differences from the current system

| Area | Today | To-Be |
|---|---|---|
| Who gets billed | Bulk billing only takes students already **"Enrolled"** (`RegistrarCohortClient.php`) | Students who reached the **Payment step**; otherwise a student can never be billed, pay, or enroll |
| Data sources | One "Registrar" client supplies both the term or cohort and the enrollment status | Split: the **Enrollment Department** provides term, status, steps and units; the **Registrar** provides student information |
| ₱1,000 minimum online | Applied to **every** online payment ("Universal Minimum Rule", `PaymentValidationService.php`, `student-portal/pages/account-balance.php`) | Enrollment down payment only; no minimum during the semester |
| Cashier excess | Always returned as change | Student chooses change or credit |
| Student Credit | Does not exist | Credit ledger, applied automatically to the next assessment |
| Billing correction | No void, reversal, or adjustment | Rollback (unpaid) or Billing Adjustment (paid) |
| Fee applicability | Inclusion scopes only (course × year level) | Inclusions **and exclusions** |
| Fee versions | One version per fee per term, even archived | Replacement versions with the Superseded status |
| Calculation | Fixed amounts only | Fixed or Per Unit (units × rate) |
| Balances | Stored totals (`billing.total_amount`, `remaining_balance`) | Computed from ledger entries |
| Enrollment hand-off | None | "Payment step complete" sent to the Enrollment Department |

## Open questions

**Enrollment Department**
1. How many enrollment steps are there, which one is Payment, and what are the steps just before and after it?
2. How does the PMS learn that a student reached the Payment step: does Enrollment push it, or does the PMS pull it?
3. What completes the Payment step: a down payment of ₱1,000 or more, or the full enrollment fees?
4. Who marks the step complete: the PMS automatically, or Enrollment after checking the receipt?
5. Where do enrolled units come from? They are needed for per-unit tuition.
6. How does the PMS learn about adds and drops after enrollment, so tuition can be adjusted?
7. What are the possible enrollment statuses?

**Registrar**

8. Which student fields are available, and how: API or export?
9. How does the PMS learn about a program or year-level change, for example a shiftee?

**Accounting**

10. For an overcharge that was already paid (₱800 billed, ₱500 correct): is the ₱300 credited or refunded? What happens for graduating or dropping students?
11. Who approves refunds, and does credit expire?
12. At the cashier, can an excess be split between change and credit?
13. What is the final list of fee categories (Tuition, Miscellaneous, Supplementary, Departmental)? Where do Laboratory, Uniform and Regalia go?
14. After a term is closed, can fees still be edited? If so, by whom?
