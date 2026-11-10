# Level 2: Fee Setup Configuration and Management (To-Be)

- **Diagram:** [`level-2-fee-setup.bpmn`](level-2-fee-setup.bpmn) · [PNG](level-2-fee-setup.png)
- **Parent:** process 1.0 in the [BPA](README.md). Requirement IDs (FS, REC, REV, REP) and their classifications are in the README's [requirements register](README.md#requirements-register).

**Scope:** defining fee configurations per academic term: the four mandatory categories, amounts and calculation parameters, applicability rules, versions, validation, activation and publication.
**Out of scope:** evaluating students, distributing fees, calculating amounts, generating assessments, reversals, billing adjustments, Student Credit, and payments. Those belong to **Student Billing and Assessment**, a separate process shown as a collapsed pool (FS-2, FS-3).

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
| 3 | Configure the **four mandatory fee categories**: Tuition, Miscellaneous, Supplementary, Departmental. PMS auto-generates fee codes | Admin | CONFIRMED BUSINESS RULE (FS-1, FS-7) |
| 4 | Define amounts and parameters: Fixed amount, or Per Unit rate (enrolled units × rate) | Admin | CONFIRMED BUSINESS RULE (FS-4) |
| 5 | Define applicability rules: all eligible students, program, year level, enrollment conditions, plus **exclusions** | Admin | CONFIRMED BUSINESS RULE (FS-5) |
| 6 | Save as Draft fee versions | PMS | CONFIRMED BUSINESS RULE |
| 7 | Validate: required fields, amounts and parameters, duplicate fee codes, applicability rules, conflicting or overlapping configurations. ◇ Invalid → back to step 3 | PMS | CONFIRMED BUSINESS RULE (FS-7) |
| 8 | Review fee schedule | Admin | CONFIRMED BUSINESS RULE |
| 9 | ◇ Activation type: individual (CONFIRMED, FS-8) or batch, only if supported (PROPOSED, FS-9) | Admin | see step |
| 10 | Publish Active fee configurations to Student Billing (message flow). Activation and publication do not bill students | PMS | CONFIRMED BUSINESS RULE (FS-7) |
| 11 | End: fee schedule ready for student assessment | — | — |

## Supporting: Fee Version Replacement

1. Admin selects the existing fee version and starts the replacement.
2. PMS creates a new Draft from the previous version. Admin corrects the amount or applicability.
3. PMS validates the Draft. ◇ Invalid → correct again.
4. Admin reviews and activates the replacement. PMS marks the previous version **Superseded** and keeps it for history (REC-1).
5. PMS checks the previous version's billing usage. ◇ Already used in Student Billing?
   - **Yes:** the affected assessments are sent to Student Billing (REP-2). Fee Setup never edits assessments, snapshots, or payments. Student Billing handles each affected item by its state (REP-3, proposed):
     - **Unpaid:** controlled reversal, then re-assessment with the new version.
     - **Partially paid:** billing adjustment for the difference. Any excess goes to the Student Credit Ledger or is refunded (REP-4, unresolved). An increase is REP-5 (unresolved).
     - **Fully paid:** billing adjustment. Same excess and increase rules as partially paid.
   - **No:** done.

Replacement is allowed even after billing (REP-1, CONFIRMED BUSINESS RULE). Replacing or adjusting a **closed** term is unresolved (REP-6).

## Supporting: Close Academic Term

1. Admin initiates term closure.
2. PMS checks for pending Draft versions. ◇ Pending → Admin completes them (through validation and review) or archives them, then the check runs again.
3. PMS closes the term and locks the fee schedule.
4. PMS notifies Student Billing that the term is closed, so no new billing is allowed for it.

All four steps are CONFIRMED BUSINESS RULE (FS-10).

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
| Map the existing fee taxonomy to the four categories (FS-12) | TECHNICAL IMPLEMENTATION REQUIREMENT |
