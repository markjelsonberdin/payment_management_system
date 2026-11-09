# To-Be: Fee Setup Configuration and Management (BPMN)

- **Diagram:** [`to-be-fee-setup.bpmn`](to-be-fee-setup.bpmn) is BPMN 2.0. Open it in Camunda Modeler, at bpmn.io, or in any BPMN 2.0 tool.
- **Preview:** [`to-be-fee-setup.png`](to-be-fee-setup.png)
- **BPA level:** Level 1 process *Fee Setup Configuration and Management*. The main flow below is its Level 2 detail.

**Scope:** preparing, configuring, validating, activating and publishing fees for each academic term.
**Out of scope:** student billing, Billing Adjustment and payment collection. Those are separate business processes.
Fee Setup **never changes an existing student bill**, and activating a fee **does not bill any student**.

## Pools and lanes

| Pool / lane | Role |
|---|---|
| Fee Setup → **Accounting Admin** | Process owner. Prepares the term fee schedule, configures fee details, saves drafts, reviews, activates, replaces incorrect versions and closes terms. |
| Fee Setup → **Payment Management System** | Copies schedules, generates fee codes, validates configurations, checks billing usage, keeps every version for history, locks closed terms, and publishes the Active fee schedule. |
| **Student Billing and Assessment** (collapsed pool) | Separate process run by the Accounting Officer. It receives the Active fee schedule and the "term closed" notice. **Billing Adjustment lives here, not in Fee Setup.** |

## 1. Main flow

| Step | Activity | Responsible |
|---|---|---|
| 1 | Initiate fee schedule preparation | Accounting Admin |
| 2 | ◇ New schedule or copy existing? **New** → configure from scratch. **Copy** → PMS copies the previous schedule into **new Draft versions** (the source is never modified) | Accounting Admin / PMS |
| 3 | Configure fee details: category, group, fee type (PMS auto-generates the fee code), Standard / One-Time, Required / Optional, Fixed / Per Unit, applicability | Accounting Admin |
| 4 | Save fee version as Draft | Accounting Admin |
| 5 | Validate fee configuration. ◇ Valid? **No** → back to step 3 | PMS |
| 6 | Review fee configuration | Accounting Admin |
| 7 | ◇ Activation type? **Individual** → activate one eligible version. **Batch** → activate multiple eligible versions (only if supported by the business process) | Accounting Admin |
| 8 | Publish Active fee schedule for Student Billing (message flow) | PMS |

## 2. Supporting: Fee Version Replacement

1. Accounting Admin selects the existing fee version and initiates the replacement.
2. PMS checks the billing usage of that version. ◇ Already used in Student Billing?
   - **Yes** → replacement is blocked in Fee Setup and existing billing records are preserved. Already-billed students are handled by the Accounting Officer through **Billing Adjustment** in Student Billing.
   - **No** → PMS creates a **new Draft version** with the copied details.
3. Accounting Admin corrects the fee details → PMS validates (◇ Valid? **No** → correct again).
4. Accounting Admin reviews and activates the replacement. The old version stays for history.

Rules: never overwrite an existing fee version; the correction is always a new version; there is no separate approval step.

## 3. Supporting: Close Academic Term

1. Accounting Admin initiates term closure.
2. PMS checks for pending Draft fee versions. ◇ Pending drafts? **Yes** → Accounting Admin activates or archives them, then the check runs again.
3. **No** → PMS closes the academic term → PMS locks the fee schedule → Term closed.
4. PMS notifies Student Billing that **no new billing is allowed for the closed term** (message flow).

The term cannot close while any Draft fee version is unresolved.

## Business rules

| Rule | Expected behavior |
|---|---|
| Draft | Not available for student assessment |
| Active | Available for student assessment |
| Superseded | Replaced by a newer version; kept for history |
| Archived | Kept, but not available for new assessment |
| Standard | Follows its configured recurring/application rules |
| One-Time | Must not be charged again if previously assessed |
| Required | Automatically included when applicable |
| Optional | Included only when selected by the authorized billing user |
| Fixed | Uses the configured fixed amount |
| Per Unit | Uses enrolled units × configured rate |
| Copy existing schedule | Creates new Draft versions for the new term; never modifies the source schedule |
| Fee replacement | Always a new version, never an overwrite; blocked in Fee Setup if the version was already used in billing |
| Historical billing | Previously billed amounts and payments never change when the fee configuration changes |
| Billed with a wrong fee | Corrected by the Accounting Officer through Billing Adjustment in Student Billing |
| Closed term | Fee schedule is locked and Student Billing cannot create new assessments for that term, including late enrollees |

## Open decision

**Replacing a fee version that was already used in billing.** The current diagram follows the written flow: such a replacement is **blocked**. The alternative is to still allow a new version for future assessments, leave old assessments untouched, and fix already-billed students through Billing Adjustment. If we choose that, the "Yes" branch changes from *blocked* to *continue with a new Draft version, plus a notice to Student Billing*.

## Differences from the current (as-is) system

These To-Be items do not exist in the code yet:

- An **academic term schedule** with copy-existing and term closure. Today versions are only tagged with an academic year and semester.
- **Replacement versions** and the **Superseded** status. Today each fee can have only one version per term, even archived.
- **System-generated fee codes**. Today the Admin types the code.
- **Per Unit** calculation (units × rate). Today every amount is fixed.
- **Batch activation**. Today versions are activated one at a time.
- **Term closure that blocks billing**. Today nothing stops a billing run for an old term.
- **Billing Adjustment** in Student Billing. Today there is no void, reversal or adjustment flow.
