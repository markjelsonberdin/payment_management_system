# Level 2: Fee Setup Configuration and Management (To-Be)

- **Diagram:** [`level-2-fee-setup.bpmn`](level-2-fee-setup.bpmn) · [PNG](level-2-fee-setup.png)
- **Parent:** process 1.0 in the [BPA](README.md). Requirement IDs (FS, REC, REV, REP) and their classifications are in the README's [requirements register](README.md#requirements-register).

**Scope:** defining fee configurations per academic term: classifying fees under the four canonical categories, amounts and calculation parameters, applicability rules, requirement (Required or Optional), versions, validation, activation and publication.
**Out of scope:** evaluating students, distributing fees, calculating amounts, generating assessments, reversals, billing adjustments, Student Credit, payment allocation priority, and payments. Those belong to **Student Billing and Assessment**, a separate process shown as a collapsed pool that runs automatically per student (FS-2, FS-3, BILL-1), or to payment allocation (ALLOC).

## Lanes

| Lane | Responsibilities |
|---|---|
| **Accounting Admin** | Prepares the schedule, configures the four categories, amounts and applicability, reviews, activates, replaces incorrect versions, closes the term |
| **Payment Management System** | Copies schedules, generates fee codes, saves drafts, validates, supersedes versions, checks billing usage, locks closed terms, publishes Active configurations |

## Main flow

| Step | Activity | Lane | Classification |
|---|---|---|---|
| 1 | Fee schedule preparation (academic year and semester) | Admin | CONFIRMED BUSINESS RULE |
| 2 | ◇ Create new or copy existing? **Copy:** PMS creates new Draft configurations and never changes the source schedule | Admin / PMS | CONFIRMED BUSINESS RULE (FS-6) |
| 3 | **Classify each fee** under one of the four canonical categories: Tuition, Miscellaneous, Supplementary, Departmental. All four are supported, but a term does not need a fee in every category. The category describes the fee only; it does not decide who is charged or the payment order. PMS auto-generates fee codes | Admin | CONFIRMED BUSINESS RULE (FS-1, FS-1a, FS-4a, ALLOC-1, FS-7) |
| 4 | Define amounts and parameters: Fixed amount, or Per Unit rate (enrolled units × rate) | Admin | CONFIRMED BUSINESS RULE (FS-4) |
| 5 | Define applicability rules (all eligible students, program, year level, enrollment conditions, plus **exclusions**) and the requirement (Required or Optional). A fee is assessed only when its applicability is satisfied | Admin | CONFIRMED BUSINESS RULE (FS-5, FS-1b, FS-4a) |
| 6 | Save as Draft fee versions | PMS | CONFIRMED BUSINESS RULE |
| 7 | Validate: required fields, amounts and parameters, duplicate fee codes, applicability rules, conflicting or overlapping configurations. A category with no fee is **not** an error (FS-11). ◇ Invalid → back to step 3 | PMS | CONFIRMED BUSINESS RULE (FS-7); category rule PROPOSED SYSTEM SOLUTION (FS-11) |
| 8 | Review fee schedule | Admin | CONFIRMED BUSINESS RULE |
| 9 | ◇ Activation type: individual (CONFIRMED, FS-8) or **batch fee activation**, only if supported (PROPOSED, FS-9). Batch fee activation is not batch billing (BILL-4) | Admin | see step |
| 10 | Publish Active fee configurations to Student Billing (message flow). Activation and publication do not bill students | PMS | CONFIRMED BUSINESS RULE (FS-7) |
| 11 | End: fee schedule ready for student assessment | — | — |

## Supporting: Fee Version Replacement

1. Admin selects the existing fee version and starts the replacement.
2. ◇ **Term closed?** (REP-6)
   - **No (open term):** continue with step 3.
   - **Yes (closed term):** the request is routed to the exceptional post-closure correction path. Ordinary fee changes are not made. Student-level corrections go to Student Billing: Billing Adjustment (CLS-3a, CONFIRMED BUSINESS RULE). Whether a corrective fee version may be recorded against the closed schedule is UNRESOLVED BUSINESS POLICY (CLS-3b, CLS-5).
3. PMS creates a new Draft from the previous version. Admin corrects the amount or applicability.
4. PMS validates the Draft. ◇ Invalid → correct again.
5. Admin reviews and activates the replacement. PMS marks the previous version **Superseded** and keeps it for history (REC-1).
6. PMS checks the previous version's billing usage. ◇ Already used in Student Billing?
   - **Yes:** the affected assessments are sent to **Student Billing: Billing Adjustment** (REP-2). Fee Setup never edits assessments, snapshots, or payments. Student Billing: Billing Adjustment handles each affected item by its state (REP-3, proposed):
     - **Unpaid:** controlled reversal, then re-assessment with the new version.
     - **Partially paid:** billing adjustment for the difference. Any excess goes to the Student Credit Ledger or is refunded (REP-4, unresolved). An increase is REP-5 (unresolved).
     - **Fully paid:** billing adjustment. Same excess and increase rules as partially paid.
   - **No:** done.

In an open term, replacement is allowed even after billing (REP-1, CONFIRMED BUSINESS RULE). For a **closed** term, the "Term closed?" gateway routes the request to the exceptional-correction path, which never reopens the term (REP-6, CLS-2, CLS-3a, CONFIRMED BUSINESS RULE). Its authorization policy is unresolved (CLS-5).

## Supporting: Close Academic Term

1. Admin initiates term closure.
2. PMS checks for pending Draft versions. ◇ Pending → Admin completes them (through validation and review) or archives them, then the check runs again.
3. PMS closes the term and locks the fee schedule.
4. PMS notifies Student Billing that the term is closed: ordinary changes and new billing are blocked.

All four steps are CONFIRMED BUSINESS RULE (FS-10, CLS-1).

**After closure:** exceptional financial corrections remain possible without reopening the term. They preserve original fee versions, assessments and payments, and student-level corrections go through controlled reversal or billing adjustment in Student Billing: Billing Adjustment (CLS-2, CLS-3a, CONFIRMED BUSINESS RULE). A fee configuration correction on a closed schedule is unresolved (CLS-3b). Each one is a separately authorized, audited action, and the term stays locked (CLS-4, PROPOSED SYSTEM SOLUTION). The authorization and approval policy is UNRESOLVED BUSINESS POLICY (CLS-5).

## Version states

| State | Meaning | Classification |
|---|---|---|
| Draft | Not available for assessment | CONFIRMED BUSINESS RULE |
| Active | Available for assessment | CONFIRMED BUSINESS RULE |
| Superseded | Replaced by a newer version; kept for history | CONFIRMED BUSINESS RULE |
| Archived | Kept; not available for new assessment | CONFIRMED BUSINESS RULE |

## Fee rules

| Rule | Behavior | Classification |
|---|---|---|
| Standard | Follows its configured application rules | CONFIRMED BUSINESS RULE |
| One-Time | Never charged again once assessed | CONFIRMED BUSINESS RULE |
| Required | Automatically included when applicable | CONFIRMED BUSINESS RULE |
| Optional | Included only when selected by the authorized billing user | CONFIRMED BUSINESS RULE |
| Fixed | Uses the configured amount | CONFIRMED BUSINESS RULE |
| Per Unit | Enrolled units × configured rate (the source of units is unresolved, ENR-9) | CONFIRMED BUSINESS RULE |

## Technical implementation requirements for this process

| Requirement | Classification |
|---|---|
| Allow more than one version per fee and term (today a unique key on `fee_id, academic_year, semester` blocks it, even for archived versions) and add the Superseded status | TECHNICAL IMPLEMENTATION REQUIREMENT |
| Add exclusion rules to fee applicability | TECHNICAL IMPLEMENTATION REQUIREMENT |
| Add the Per Unit calculation type | TECHNICAL IMPLEMENTATION REQUIREMENT |
| Generate fee codes automatically | TECHNICAL IMPLEMENTATION REQUIREMENT |
| Add a term schedule with copy and close, and enforce the closed-term lock in Student Billing | TECHNICAL IMPLEMENTATION REQUIREMENT |
| Map the existing fee taxonomy to the four categories without changing payment allocation priority (FS-12, ALLOC-2, ALLOC-4) | TECHNICAL IMPLEMENTATION REQUIREMENT |
