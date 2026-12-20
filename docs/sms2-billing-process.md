# SMS2 — Overall Billing Process
## Operational Business Rules and Workflow Specification

**Version:** 1.1  
**Date:** 2026-12-20  
**Status:** Owner-Approved Business Rules (Consolidated Baseline)  
**System:** SMS2 Payment Management System  
**Institution:** Bestlink College of the Philippines  
**Related Specifications:**
- [Fee Setup Master Specification](sms2-fee-setup-specification.md)
- [School Sales Business Rules](school-sales-business-rules.md)
- [Payment Concern Business Rules and Review Workspace Specification](sms2-payment-concern-specification.md)
- [Accounting Authority and RBAC Decision Record](accounting-authority-and-rbac-decisions.md)
- [OR-03 Financial Calculation Foundation](or03-financial-calculation-foundation.md)
- [OR-03 Financial Adjustment Technical Specification](or03-financial-adjustment-technical-specification.md)

---

# 1. Purpose and Scope

The SMS2 Billing Process establishes the operational rules for creating, validating, reviewing, approving, posting, and monitoring student billing assessments.

The process is designed to:

- Standardize individual and bulk student billing.
- Ensure accurate assessment of mandatory fees.
- Establish independent Maker-Checker controls.
- Prevent duplicate and incorrect assessments.
- Preserve historical financial records.
- Maintain accurate student balances and Student Credit.
- Support reliable financial reporting and reconciliation.
- Maintain traceability across all billing operations.

SMS2 is responsible for payment and billing operations. Registrar/Enrollment remains the authoritative source of student enrollment information and eligibility decisions.

---

# 2. Roles and Responsibilities

## 2.1 Accounting Officer (`accounting_officer`)

The Accounting Officer is the Billing Maker.

**Responsibilities:**
- Prepare Individual Billing.
- Create and configure Bulk Billing Drafts.
- Review automatically retrieved student lists.
- Review fee applicability and assessment calculations.
- Exclude ineligible records with documented reasons.
- Correct returned billing runs and assessments.
- Submit Bulk Billing for Manager approval.
- Monitor billing execution and posting results.
- Prepare OR-03 posted financial correction requests with supporting evidence.

**Restrictions:**
- Cannot approve their own Bulk Billing.
- Cannot modify submitted snapshots without the authorized return-and-resubmit correction process.
- Cannot override duplicate assessment prevention.
- Cannot directly overwrite posted financial records.
- Cannot modify Registrar-owned enrollment information.

## 2.2 Accounting Manager (`accounting_manager`)

The Accounting Manager is the independent Billing Checker and financial approval authority. This is an active, required canonical role across SMS2.

**Responsibilities:**
- Review submitted Bulk Billing runs.
- Review financial summaries and fee breakdowns.
- Review individual student assessments.
- Review exclusions and duplicate reports.
- Return incorrect or questionable billing runs with mandatory remarks.
- Approve or return corrected assessments.
- Approve the entire Bulk Billing run in one action (`billing.bulk.approve`).
- Review and approve OR-03 posted financial correction requests (including posted adjustments initiated from Payment Concerns).
- Review and approve authorized refund, void, and reversal requests.
- Monitor billing approval and posting history.

**Restrictions:**
- Cannot approve their own submitted work.
- Cannot directly edit the Officer's submitted billing configuration.
- Cannot bypass validation requirements.
- Cannot delegate Manager approval authority merely through staff training.

## 2.3 Accounting Admin (`accounting_admin`)

**Responsibilities:**
- Manage Fee Categories, Fee Groups, Fee Types, and Fee Versions.
- Configure applicability and activate applicable Fee Versions (`fee.activate`).
- Manage Academic Years and Semesters (`academic_term.manage`).

**Restrictions:**
- Cannot approve Bulk Billing under OR-05.
- Cannot override Accounting Manager approval.
- Cannot directly modify posted financial records.

## 2.4 Cashier (`cashier`)

**Responsibilities:**
- Process walk-in payments and issue official receipts.
- Verify student identity and payment details.
- Initiate authorized refund or void requests under the approved workflow.
- Monitor assigned payment transactions.

**Restrictions:**
- Cannot approve their own refund or void requests.
- Cannot approve Bulk Billing.
- Cannot independently alter posted financial records.

## 2.5 Student (`student`)

**Responsibilities:**
- View assessed fees.
- View outstanding balances by term.
- View consolidated outstanding balances.
- View payment history.
- View Student Credit.
- Review digital receipts and applicable payment information.

## 2.6 MIS Admin (`mis_admin`)

**Responsibilities:**
- Technical administration and authorized staff account management.
- System configuration and technical maintenance.
- Infrastructure, security monitoring, and integration configuration (PayMongo, Google Vision OCR).

**Restrictions:**
- No financial approval authority.
- No direct authority to modify financial records outside authorized technical controls.

---

# 3. Fee Setup and Billing Configuration

The Billing Process uses the approved Fee Setup hierarchy:

`Academic Year + Semester -> Fee Category -> Fee Group -> Fee Type -> Fee Version`

## 3.1 Fee Categories

Only two top-level Fee Categories exist:
- Academic
- Non-Academic

## 3.2 Fee Groups

Examples:
- Miscellaneous
- Supplementary
- Laboratory Fee
- RFID Fee
- SSC Membership

`Laboratory Fee`, `RFID Fee`, and `SSC Membership` belong under `Non-Academic`.

## 3.3 Fee Types

Fee Types represent the actual fee items assessed to students.

## 3.4 Fee Versions

A Fee Version contains:
- Academic Year
- Semester
- Amount
- Behavior (`Standard` or `One-Time`)
- Requirement (`Mandatory`)
- Applicability
- Lifecycle status

All applicable fees are Mandatory. No active Optional, Discount, or Scholarship assessment rules are included in the current operational scope.

## 3.5 Fee Version Lifecycle

`DRAFT -> ACTIVE -> SUPERSEDED -> ARCHIVED`

Only Accounting Admin can manage and activate Fee Versions.

**Rules:**
- Save Draft and Activate are separate actions.
- Activation does not automatically assess students.
- Only Active Fee Versions can be used in new billing.
- Existing assessments preserve their original Fee Version references.
- Fee Version changes during Draft require recalculation of affected assessments before submission.
- Fee Version changes after submission do not alter the submitted snapshot.

---

# 4. Billing Workflow Overview

SMS2 supports two separate billing workflows:

1. Individual Billing
2. Bulk Billing (including Supplemental/Additional Bulk Billing runs)

Accounting Officer is responsible for billing preparation. Accounting Manager approval is mandatory for all Bulk Billing runs.

---

# 5. Individual Billing Process

## 5.1 Student Selection

1. Accounting Officer selects an individual student.
2. SMS2 retrieves the student's authorized enrollment and billing information.
3. SMS2 identifies applicable Active Fee Versions.
4. SMS2 checks Academic Year, Semester, and applicability.

## 5.2 Eligibility and Validation

The system validates:
- Student identity.
- Registrar eligibility information.
- Applicable Fee Versions.
- Existing assessments.
- One-Time fee history.
- Duplicate assessment restrictions.
- Financial calculation consistency.

Incomplete historical One-Time fee evidence places the affected student on hold pending verification.

## 5.3 Assessment Calculation

The system calculates the applicable mandatory fee items using the approved decimal-safe financial calculation rules. Accounting Officer reviews the generated assessment.

The Individual Billing workflow is separate from Bulk Billing. Bulk Manager approval is not automatically imposed on every individual assessment.

---

# 6. Bulk Billing Process

## 6.1 Create Bulk Billing Draft

Accounting Officer creates a new Bulk Billing Draft and selects:
- Academic Year
- Semester
- Applicable billing configuration

The system retrieves applicable Active Fee Versions.

## 6.2 Automatic Student Retrieval

SMS2 automatically retrieves student records from authorized Registrar/Enrollment data. Student retrieval is automatic with manual review by Accounting Officer.

Registrar remains responsible for:
- Enrollment information.
- Official eligibility decisions.
- Eligibility cutoff dates.
- Corrections to enrollment records.

SMS2 must not invent eligibility rules or modify Registrar-owned records.

## 6.3 Registrar Data Freshness

The system must evaluate the freshness of the latest successfully retrieved authorized Registrar data.

**Rules:**
- Default freshness period: 24 hours (must be configurable).
- If the latest available source data is within the configured freshness period, it may be used subject to the official Registrar cutoff.
- If the source data is older than the configured freshness period and cannot be refreshed, hold the Bulk Billing run.
- No fabricated, manually invented, or unverified eligibility information may be used.
- Record source retrieval timestamp and cutoff information.

## 6.4 Student Eligibility Validation

The system checks student eligibility using official Registrar data.

**Handling:**
- Incomplete Registrar records: hold the affected student only.
- Ineligible records: exclude with mandatory documented reason.
- Duplicate student records: automatically exclude duplicate entries and continue processing remaining valid students.
- Unresolved historical One-Time fee records: hold the affected student pending verification.
- Incorrect assessments: return the affected assessment for correction.

SMS2 does not correct Registrar-owned records.

## 6.5 Duplicate Student Handling

Duplicate student records within a Bulk Billing run must be automatically excluded.

Example: 100 retrieved student records, 3 duplicate records -> 97 remaining valid records processed.

Accounting Officer reviews the duplicate report. Accounting Manager must be able to inspect the duplicate report before approving the run.

## 6.6 Assessment Calculation

For each eligible student, SMS2 calculates the applicable mandatory fees using the selected Active Fee Versions.

The system must:
- Calculate applicable fee items.
- Check Standard and One-Time behavior.
- Prevent duplicate assessments.
- Preserve fee breakdowns.
- Validate the calculated amounts.
- Generate student-level assessment records for review.

No artificial zero-value assessment workflow is introduced. A valid included student with applicable mandatory fees must have a valid calculated assessment.

---

# 7. Bulk Billing Preview

Before submission, Accounting Officer must review the complete billing preview containing:

## 7.1 Overall Financial Summary
- Total student count, total valid assessments, total assessed amount, fee breakdown, and overall billing amount.

## 7.2 Student-Level Assessment Details
- Student name, student number, applicable Fee Versions, individual fee breakdown, assessment amount, and validation result.

## 7.3 Exclusion Report
- Excluded student name, student number, mandatory exclusion reason, and related validation result. Every exclusion requires an audit trail.

## 7.4 Duplicate Report
- Student name, student number, existing assessment reference, original Bulk Billing run reference, fee reference, and duplicate reason.

## 7.5 Validation Report
- Incomplete student records, eligibility issues, historical One-Time verification holds, calculation errors, duplicate assessments, and other validation warnings.

---

# 8. Bulk Billing Submission and Snapshot Freeze

Once Accounting Officer submits the Bulk Billing run, the system freezes its submitted revision.

The snapshot must preserve:
- Student IDs, inclusion decisions, exclusion decisions, and exclusion reasons.
- Relevant Registrar source-data values and official eligibility cutoff information.
- Fee Version references and student-level assessment calculations.
- Financial summary, duplicate report, and validation results.
- Revision number, submission timestamp, and snapshot hash.

After submission:
- Billing configuration becomes read-only.
- Student list cannot be silently modified, and new students cannot be inserted into the submitted run.
- Submitted Fee Versions and calculations remain preserved.
- Any authorized correction must follow the return-and-resubmit workflow.

---

# 9. Accounting Manager Review and Approval

## 9.1 Manager Review

Accounting Manager reviews:
- Overall financial summary, total student count, and fee breakdown.
- Individual student assessments.
- Excluded students and reasons.
- Duplicate report, validation warnings, and calculation results.

## 9.2 Manager Approval Authority

Accounting Manager approves the entire Bulk Billing run in one action. Individual Manager approval for each student is not required.

The Manager:
- May approve the entire run.
- May return the entire run for correction with mandatory remarks.
- Cannot directly edit the submitted billing configuration.

Permanent rejection is not part of this workflow.

## 9.3 Return for Correction

1. Manager returns the entire run with mandatory remarks.
2. Accounting Officer receives the returned run and corrects the configuration or affected records.
3. Officer generates a new revision and resubmits the run.
4. Manager reviews the revised submission.

Multiple return-and-resubmit cycles are allowed.

---

# 10. Returned Assessment Handling

An incorrect individual assessment may be returned separately.

**Rules:**
- Only the affected assessment is returned.
- Accounting Officer corrects the affected assessment.
- Manager must review and approve the corrected assessment again.
- The entire Bulk Billing run remains on hold while any returned assessment is unresolved.
- No posting is allowed while unresolved returned assessments exist.

**Distinction:**
- Excluded student = not assessed in the run.
- Returned assessment = requires correction and renewed Manager approval.

---

# 11. Bulk Billing Approval Expiration

A submitted Bulk Billing approval request expires after **7 calendar days**.

**Rules:**
- The expiration period starts from the submission timestamp.
- Expired requests cannot be approved and cannot proceed to posting.
- Accounting Officer must verify the current authorized source data and submit a new revision.
- The expired submission remains preserved in audit history.

---

# 12. Bulk Billing Posting

After successful Manager approval:
1. Set run status to `APPROVED_PENDING_POSTING`.
2. Automatically initiate posting.
3. Execute the approved student assessments.
4. Ensure all approved assessments are posted successfully.
5. Mark the run `POSTED` only after successful completion.

## 12.1 All-or-Nothing Posting

Bulk Billing posting must use an atomic or equivalently recoverable all-or-nothing execution process. Either all designated assessments post successfully or none are considered posted. Partial financial posting is prohibited.

## 12.2 Posting Failure

- Automatically retry recoverable failures using idempotency controls.
- Enforce unique assessment constraints.
- Record execution attempts and failures.
- Require authorized technical/accounting intervention for unresolved failures.
- Prevent duplicate posting during retry or recovery.

Approval is not equivalent to successful posting.

---

# 13. Bulk Billing Status Lifecycle

Primary states:

`DRAFT -> SUBMITTED -> RETURNED_FOR_CORRECTION -> RESUBMITTED -> APPROVED_PENDING_POSTING -> POSTED`

Additional state transitions and exception statuses (such as `EXPIRED`, `CANCELLED`, `POSTING_FAILED`) must be explicitly controlled.

- **Draft cancellation:** Accounting Officer may cancel a Draft with a mandatory cancellation reason recorded in audit history.
- **Submitted cancellation:** Accounting Officer may directly cancel before Manager approval and before posting, with a mandatory cancellation reason, preserving the submitted snapshot and cancellation history.
- **Approved or posted runs:** Cannot simply be cancelled; use the OR-03 financial correction, adjustment, or reversal workflow.

---

# 14. Supplemental / Additional Bulk Billing

Supplemental Billing handles students who become eligible after the original Bulk Billing submission (e.g., newly eligible students or previously excluded students whose Registrar records are corrected).

**Rules:**
1. Create a separate Supplemental/Additional Bulk Billing run.
2. Retrieve currently eligible students and revalidate eligibility and Fee Version applicability.
3. Enforce duplicate assessment checks.
4. Automatically consider previously excluded students who are now eligible.
5. Link the Supplemental run to the original run when applicable while preserving the original run unchanged.
6. Allow multiple Supplemental runs, each requiring separate Accounting Manager approval.

---

# 15. Duplicate Assessment Prevention

The system must automatically prevent duplicate assessments. Accounting Officer cannot override duplicate assessment blocking.

- **Standard fees:** Check applicable Academic Year, Semester, fee identity, and existing assessment evidence.
- **One-Time fees:** Check across the student's lifetime using canonical student identity and historical assessment evidence.
- **Incomplete historical One-Time evidence:** Hold the affected student pending historical verification; do not automatically assume the fee was never assessed.
- **Duplicate exception reports:** Preserve student, assessment, fee, and original run references.

---

# 16. Financial Calculation Rules

The system must follow the approved [OR-03 Financial Calculation Foundation](or03-financial-calculation-foundation.md):

- **Gross Assessed Amount:** Sum of applicable mandatory fee items.
- **Effective Assessed Amount:** `Gross Assessed Amount + Posted Debit Adjustments - Posted Credit Adjustments`.
- **Net Payment Allocations:** Verified payment allocations after accounting for reversals and replacements. Credit applications are tracked separately.
- **Outstanding Balance:** `Effective Assessed Amount - Net Payment Allocations - Posted Credit Applications`. Cannot be negative.
- **Student Credit:** Maintained separately from student outstanding balances with traceable source transactions; never automatically applied to unrelated bills.
- **Money Precision:** Authoritative monetary calculations must use integer centavos or decimal-safe calculations (never PHP floating-point arithmetic) with appropriate `DECIMAL` database storage, rounding only at the defined final centavo boundary, consistent across billing, allocation, validation, Student Account, SOA, and reports.

---

# 17. Payment Allocation Rules

## 17.1 Enrollment / Down Payment

- Minimum payment: PHP 1,000 (or exact remaining enrollment balance if lower).
- Payment must be face-to-face (Cashier).
- Legacy allocation priority sequence:
  1. Miscellaneous
  2. RFID Validation
  3. SSC Membership
  *(See `TU_Tuition_Enrollment_Priority_2026-12-03.md` for schedule tuition scope alignment.)*

## 17.2 During the Academic Term

- Students may pay any amount at Cashier (online payments settle selected item balances per gateway rules).
- Students choose their payment allocation.
- Full term balance must be settled before term end.
- Default Miscellaneous fee reference: PHP 4,975 per term.

These payment rules do not replace Bulk Billing approval requirements.

---

# 18. Student Account and Balance Presentation

The Student Account must display:
- All eligible open terms separately.
- Outstanding balance for each term.
- Consolidated outstanding balance.
- Student Credit separately.

Old balances remain attached to their original Academic Year and Semester. Example: Previous term PHP 3,000 + Current term PHP 4,975 = Consolidated outstanding PHP 7,975. The system must not automatically transfer previous-term balances into new terms.

---

# 19. Student Credit Aging and Unclaimed Credit

Student Credit must never automatically expire.

- Preserve unused Student Credit; never automatically forfeit or delete credit.
- Provide Student Credit aging reports and unclaimed credit monitoring.
- Credit application requires an authorized workflow; refunds require an authorized refund workflow (no automatic refund).
- Any future expiration or forfeiture policy requires an officially approved institutional policy before implementation.

---

# 20. Legacy Financial Data Reconciliation

- **Historical Discounts:** Preserve historical discount records and original calculations; no active discounts or scholarships apply to new billing; never delete, zero, or silently reinterpret historical discount records.
- **Legacy Verified Payments:** Legacy records marked `Verified` without required verification metadata must undergo reconciliation review; preserve original records, inspect supporting evidence, count in official balances only after verification, record decisions, and keep unresolved records in exception reports.
- **Historical One-Time Fees:** Incomplete historical evidence holds the affected student pending verification; never silently create a duplicate One-Time assessment.

---

# 21. Refund and Reversal Workflow

Refund and reversal workflows are separate from ordinary billing and payment allocation.

## 21.1 Refund Authority
- Cashier initiates the refund request.
- Accounting Manager independently reviews and approves.
- Cashier cannot approve their own request.
- Refund execution is performed by authorized personnel, recording execution results and supporting references.

## 21.2 Refund Requirements
Each request requires: student reference, original payment reference, refund amount, reason, supporting document, and transaction reference where applicable. Full and partial refunds must be traceable.

## 21.3 Reversal
Reversal is a controlled correction of an invalid or erroneous financial transaction or allocation:
- Separate reversal from refund.
- Preserve original financial records and maintain references to original transactions.
- Require Accounting Manager approval and prevent duplicate execution.
- No automatic refund or automatic credit application is permitted.

---

# 22. OR-03 Financial Correction Controls

Posted financial records must never be directly overwritten or deleted.

**Rules:**
- Accounting Officer (or authorized Accounting Staff initiating a posted adjustment from Payment Concerns) is the correction maker.
- Accounting Manager is the independent checker.
- **Every financial correction affecting an already-posted financial record requires Accounting Manager approval across all SMS2 workflows (including Billing, Ledger, and Payment Concern posted-record adjustments).**
- No monetary threshold.
- No Accounting Admin override.
- Manager cannot approve their own maker request.
- Mandatory evidence document, reference number, and explanation.
- Use append-only compensating adjustments and preserve original posted records.
- Student overpayment remains separate Student Credit with no automatic application to unrelated bills.

---

# 23. Historical As-Of Reporting

Historical reports must reconstruct the financial position using records officially posted or verified as of the selected date and time:
- Exclude transactions not yet officially posted or verified at the selected cutoff.
- Preserve later adjustments on their actual effective posting dates.
- Never silently rewrite previously issued historical financial positions.
- Record reporting cutoff and timezone (`Asia/Manila`).
- Keep current financial position and historical as-of position clearly distinguishable.

---

# 24. Audit Trail and Traceability

SMS2 must maintain comprehensive, tamper-resistant audit history for all billing operations, including: user identity and role, action performed, timestamp, billing run reference, student reference, Fee Version reference, original and revised assessment values, source Registrar snapshot, inclusion/exclusion decisions and reasons, duplicate detection results, calculation breakdowns, revision numbers and snapshot hashes, submission history, Manager review remarks, approval/expiration events, cancellation reasons, posting execution/retry/failure events, linked financial ledger records, Supplemental Billing relationships, refund/reversal references, and legacy reconciliation decisions.

---

# 25. Security and Authority Enforcement

All billing permissions must be enforced server-side (hiding UI buttons is never sufficient):
- Role-based access control and independent Maker-Checker validation.
- No self-approval and no unauthorized approval delegation.
- No duplicate execution or unauthorized financial modification.
- Immutable/protected posted financial records, comprehensive audit logging, and strict session/authentication controls.

---

# 26. Production Database Validation

Before implementing financial calculation and schema changes against production:
1. Perform a read-only audit of HostForge production database compatibility.
2. Inspect actual MariaDB version, financial column types, triggers, indexes, constraints, and existing financial data/legacy dependencies.
3. Validate monetary precision requirements and prepare migration, rollback, and deployment validation plans.

No production migration, financial data alteration, or production schema modification is authorized by this specification alone.

---

# 27. Final Business Decision Register

| Decision | Final Rule |
|---|---|
| Bulk Billing maker | Accounting Officer |
| Bulk Billing checker | Accounting Manager |
| Bulk approval scope | Entire run in one action |
| Individual Billing | Separate Officer workflow |
| Student retrieval | Automatic with manual review |
| Registrar cutoff authority | Registrar only |
| Registrar freshness | Configurable, 24-hour default |
| Incomplete Registrar record | Hold affected student |
| Unavailable/stale Registrar data | Hold run if no sufficiently fresh authorized data |
| Duplicate student within run | Automatically exclude duplicate |
| Duplicate assessment | Automatically block |
| One-Time fee | Once per student lifetime |
| Incomplete historical One-Time evidence | Hold affected student |
| Fee Version during Draft | Latest applicable Active version |
| Fee Version after submission | Preserve snapshot |
| Returned assessment | Hold entire run until resolved |
| Manager return | Mandatory remarks |
| Permanent rejection | Not supported |
| Approval expiration | 7 calendar days |
| Posting | Automatic after approval |
| Posting failure | All-or-nothing, retry recoverable failures |
| Supplemental runs | Multiple allowed, separately approved |
| Submitted snapshot | Frozen |
| Draft cancellation | Officer with reason |
| Submitted cancellation | Officer before approval/posting with reason |
| Historical discount records | Preserve |
| Legacy Verified payments | Reconciliation with evidence |
| Student Credit expiration | Never automatically expires |
| Student Credit monitoring | Aging and unclaimed reports |
| Refund initiator | Cashier |
| Refund approver | Accounting Manager |
| Posted financial correction (all modules, incl. Payment Concerns) | Officer/Staff maker, Accounting Manager checker (zero threshold) |
| Historical reporting | As-of selected date and time (`Asia/Manila`) |
| Production database | Read-only audit and migration plan first |

---

# 28. Implementation Principles

1. Fee Setup remains separate from Billing execution.
2. Registrar remains authoritative for enrollment and eligibility.
3. Individual Billing remains separate from Bulk Billing.
4. Accounting Officer remains the Bulk Billing maker; Accounting Manager remains the Bulk Billing approver (run-level, not per-student).
5. Submission freezes the exact revision and its source snapshot.
6. Approval and posting remain separate states.
7. Posted financial records remain immutable.
8. All monetary calculations use decimal-safe / exact-centavo methods.
9. Student Credit remains separate from outstanding balances.
10. Legacy financial records remain preserved.
11. All sensitive financial actions require server-side authorization.
12. Production database changes require a separately reviewed and authorized implementation plan.
