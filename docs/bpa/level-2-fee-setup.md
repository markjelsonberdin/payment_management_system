# Level 2: Fee Setup Configuration and Management (To-Be)

- **Diagram:** [`level-2-fee-setup.bpmn`](level-2-fee-setup.bpmn) · [PNG](level-2-fee-setup.png)
- **Parent:** process 1 in the [Level 1 BPA](README.md)

**Scope:** preparing, configuring, validating, activating and publishing fees for each academic term.
**Out of scope:** applying fees to students, rollback, Billing Adjustment, and payments. Those belong to Student Billing and Assessment, which is a separate process shown as a collapsed pool.

## Lanes

| Lane | Responsibilities |
|---|---|
| **Accounting Admin** | Prepares the schedule, configures categories, amounts and applicability, reviews, activates, replaces incorrect versions, closes the term |
| **Payment Management System** | Copies schedules, generates fee codes, saves drafts, validates, supersedes versions, checks billing usage, locks closed terms, publishes Active configurations |

## Main flow

| Step | Activity | Lane |
|---|---|---|
| 1 | Fee schedule preparation (academic year and semester) | Admin |
| 2 | ◇ Create new or copy existing? **Copy:** PMS creates new Draft configurations and never changes the source schedule | Admin / PMS |
| 3 | Configure fee categories: Tuition, Miscellaneous, Supplementary, Departmental (final list pending). PMS auto-generates fee codes | Admin |
| 4 | Define amounts and parameters: Fixed amount, or Per Unit rate (enrolled units × rate) | Admin |
| 5 | Define applicability rules: all eligible students, program, year level, enrollment conditions, plus **exclusions** | Admin |
| 6 | Save as Draft fee versions | PMS |
| 7 | Validate: required fields, amounts and parameters, duplicate fee codes, applicability rules, conflicting or overlapping configurations. ◇ Invalid → back to step 3 | PMS |
| 8 | Review fee schedule | Admin |
| 9 | ◇ Activation type: individual, or batch (if supported) | Admin |
| 10 | Publish Active fee configurations to Student Billing (message flow) | PMS |
| 11 | End: fee schedule ready for student assessment | — |

## Supporting: Fee Version Replacement

1. Admin selects the existing fee version and starts the replacement.
2. PMS creates a new Draft from the previous version. Admin corrects the amount or applicability.
3. PMS validates the Draft. ◇ Invalid → correct again.
4. Admin reviews and activates the replacement. PMS marks the previous version **Superseded** and keeps it for history.
5. PMS checks the previous version's billing usage. ◇ Already used in Student Billing?
   - **Yes:** the affected assessments are sent to Student Billing, which rolls back unpaid ones or applies Billing Adjustment and Student Credit to paid ones.
   - **No:** done.

Replacement is allowed even after billing, but Fee Setup never edits an existing assessment.

## Supporting: Close Academic Term

1. Admin initiates term closure.
2. PMS checks for pending Draft versions. ◇ Pending → Admin completes them (through validation and review) or archives them, then the check runs again.
3. PMS closes the term and locks the fee schedule.
4. PMS notifies Student Billing that the term is closed, so no new billing is allowed for it.

## Version states

| State | Meaning |
|---|---|
| Draft | Not available for assessment |
| Active | Available for assessment |
| Superseded | Replaced by a newer version; kept for history |
| Archived | Kept; not available for new assessment |

## Fee rules

| Rule | Behavior |
|---|---|
| Standard | Follows its configured application rules |
| One-Time | Never charged again once assessed |
| Required | Automatically included when applicable |
| Optional | Included only when selected by the authorized billing user |
| Fixed | Uses the configured amount |
| Per Unit | Enrolled units × configured rate |
