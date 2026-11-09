# To-Be: Fee Setup Configuration and Management (BPMN)

- **Diagram:** [`to-be-fee-setup.bpmn`](to-be-fee-setup.bpmn) is BPMN 2.0. Open it in Camunda Modeler, at bpmn.io, or in any BPMN 2.0 tool.
- **Preview:** [`to-be-fee-setup.png`](to-be-fee-setup.png)
- **BPA level:** Level 1 process *Fee Setup Configuration and Management*. The main flow below is its Level 2 detail.

**Scope:** preparing, configuring, validating, and activating fees for each academic term.
**Out of scope:** student billing and payment collection. Those are separate business processes.
Activating a fee **does not bill any student**. It only makes the fee available to Student Billing.

## Pools and lanes

| Pool / lane | Role |
|---|---|
| Fee Setup → **Accounting Admin** | Process owner. Creates term fee schedules, configures classification, rules, applicability and amounts, saves drafts, reviews, activates, handles fee replacements and closes terms. |
| Fee Setup → **Payment Management System** | Generates fee codes, copies term configuration, saves and validates draft versions, activates and supersedes versions, keeps history, and makes Active fees available to Student Billing. |
| **Student Billing and Assessment** (collapsed pool) | Separate downstream process run by the Accounting Officer. It receives the Active fee versions and their applicability rules through a message flow. It does not set fee policy or activate fees. |

## Main flow (Level 2)

| # | Step | Lane | Output |
|---|---|---|---|
| 1 | Open / create academic term fee schedule. Decision: start a new schedule or copy from an existing term | Admin | Term-specific fee workspace |
| 1a | *(If copying)* Select source term → system copies its configuration into the target term as **Drafts** | Admin → PMS | Draft fees for the new term; the source term is untouched |
| 2 | Configure fee structure (category, group, fee type) → system **generates the fee code** | Admin → PMS | Organized fee classification |
| 3 | Define fee rules and applicability (behavior, requirement, calculation, coverage) | Admin | Configured fee definition |
| 4 | Decision: amount calculation. **Fixed** → enter amount. **Per Unit** → enter rate | Admin | Fee configuration ready for validation |
| 5 | Save as **Draft** fee version | PMS | Draft fee version |
| 6 | Validate configuration. Decision: valid? **No** → Admin revises the draft and it is saved again. **Yes** → Admin reviews the validated drafts | PMS → Admin | Validated draft fee schedule |
| 7 | Decision: activation mode. **Individual** or **Batch** (eligible fees) → system sets the version(s) Active and marks any replaced version **Superseded** | Admin → PMS | Active fee schedule |
| 8 | Publish Active fees and applicability rules to Student Billing | PMS | Active fees available for assessment |

## Supporting processes (not part of every run)

| Process | Flow |
|---|---|
| **Fee version replacement** | Admin requests a replacement → system checks whether any student was billed against the affected version. **Yes** → replacement blocked and billed amounts preserved. **No** → Admin creates a replacement draft, which goes through steps 6–7. On activation the old version becomes Superseded. |
| **Close academic term** | Admin requests closure → system checks for pending drafts. **Yes** → Admin activates or archives the remaining drafts and the check runs again. **No** → system closes the term, locks the fee schedule, keeps the version history, and tells Student Billing (message flow) that **no new billing is allowed for that term**. |
| **Copy from term** | Shown in the main flow as the "Copy from existing term" branch of step 1. |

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
| Fee replacement | Allowed only if no student has been billed against the affected fee version |
| Historical billing | Previously billed amounts never change when the fee configuration changes |
| Copy from Term | Creates a new term's fee configuration; never modifies the source term's records |
| Closed term | Fee schedule is locked (no add, edit or activate) and **Student Billing cannot create new assessments for that term**, including late enrollees. Existing billings, payments and history stay as they are |

## Differences from the current (as-is) system

These To-Be items do not exist in the code yet and will need design and implementation work:

- An **academic term workspace** with copy-from-term and term closure. Today versions are only tagged with an academic year and semester.
- The **Superseded** status and a **replacement** flow. Today each fee can have only one version per term, even archived, so a wrong active fee cannot be replaced within the same term.
- **System-generated fee codes**. Today the Admin types the code.
- **Per Unit** calculation (units × rate). Today every amount is fixed.
- Fee **behavior** is reduced to Standard / One-Time, and the Required/Optional flag takes over the role of the old Optional/Manual behaviors.
- **Batch activation**. Today versions are activated one at a time.
- **Term closure that blocks billing**. Today nothing stops a billing run for an old term.
