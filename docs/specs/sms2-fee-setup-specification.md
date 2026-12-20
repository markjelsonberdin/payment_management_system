# SMS2 — Fee Setup Master Specification
## Business Rules, Workflow, Permissions, UI/UX, Validation, and Audit Baseline

**Version:** 1.1  
**Date:** 2026-12-20  
**Project:** SMS2 Payment Management System  
**Institution:** Bestlink College of the Philippines  
**Module:** Accounting — Fee Setup (Fee Catalogue & Policy Service)  
**Specification Status:** Approved and Locked Business Rules  
**Related Specifications:**
- [Overall Billing Process](sms2-billing-process.md)
- [Accounting Authority and RBAC Decision Record](accounting-authority-and-rbac-decisions.md)
- [J5 Master Register (Academic Year & Term)](payment-rebuild/01-decisions/J5_Master_Register_J5.1-J5.50.md)
- [Fee Setup Decisions FS-01 to FS-09 (Historical Technical Register)](payment-rebuild/01-decisions/FS_Fee_Setup_Decisions_FS-01_to_FS-09.md)

---

# 1. Objective

The Fee Setup module provides Accounting Admin with a controlled, auditable way to configure mandatory student fees for specific Academic Years and Semesters.

The module ensures that:

- Fee configuration is structured and consistent.
- Fee Versions preserve historical configuration.
- Only valid Active Fee Versions are available for new billing.
- Fee activation does not automatically create student assessments.
- Historical assessments remain unchanged when fee configurations change.
- Accounting Officer can use applicable Active Fee Versions for billing.
- Unauthorized roles cannot create, modify, or activate fee configurations.
- All configuration changes are traceable.

---

# 2. Approved Fee Setup Hierarchy

The approved hierarchy is:

`Academic Year + Semester -> Fee Category -> Fee Group -> Fee Type -> Fee Version`

Each level has a clearly defined responsibility.

## 2.1 Academic Year and Semester

Fee Versions are associated with a specific Academic Year and Semester. The system must identify the applicable academic period when configuring a fee.

## 2.2 Fee Category

Only two top-level Fee Categories are allowed:
1. `Academic`
2. `Non-Academic`

No additional top-level Fee Categories may be introduced without explicit authorization.

## 2.3 Fee Group

Fee Groups organize related Fee Types.

Approved Non-Academic Fee Groups include:
- `Miscellaneous`
- `Supplementary`
- `Laboratory Fee`
- `RFID Fee`
- `SSC Membership`

`Laboratory Fee`, `RFID Fee`, and `SSC Membership` must remain Fee Groups under `Non-Academic`. `Miscellaneous` and `Supplementary` are also Fee Groups and may contain multiple fee breakdowns/types. Academic Fee Groups may be configured as appropriate without introducing additional top-level categories.

## 2.4 Fee Type

Fee Type represents the actual fee item charged to students under its appropriate Fee Group. Do not confuse Fee Type with Fee Group or Fee Version.

## 2.5 Fee Version

Fee Version represents the specific configuration of a Fee Type for a particular Academic Year and Semester and must preserve its historical configuration.

Required information:
- Fee Type reference
- Academic Year
- Semester
- Amount
- Behavior (`Standard` or `One-Time`)
- Requirement (`Mandatory`)
- Applicability
- Lifecycle status (`DRAFT`, `ACTIVE`, `SUPERSEDED`, `ARCHIVED`)

A change in amount or applicable configuration must never silently overwrite an existing historical Fee Version.

---

# 3. Fee Requirement Rules

All fees in the current SMS2 operational scope are **Mandatory**.

**Rules:**
- No Optional fees and no active Optional fee configuration.
- Do not introduce optional-fee selection during student billing.
- Do not add discount functionality or scholarship functionality.
- Do not reactivate removed discount or scholarship business rules.
- Historical discount information must remain preserved in legacy financial records only; this does not authorize new discount or scholarship assessments.

---

# 4. Fee Behavior

Only two fee behaviors are supported:

## 4.1 Standard
Standard fees follow their applicable Academic Year and Semester configuration and may be assessed according to their configured applicability.

## 4.2 One-Time
One-Time fees may only be assessed once per student lifetime.

The system must:
- Check canonical student identity.
- Check historical assessment records.
- Prevent duplicate One-Time assessments.
- Preserve assessment evidence.
- Hold the affected student if historical evidence is incomplete; never assume missing historical evidence means the fee has never been assessed.

No additional fee behavior types may be introduced without explicit approval.

---

# 5. Fee Version Lifecycle

The approved Fee Version lifecycle is:

`DRAFT -> ACTIVE -> SUPERSEDED -> ARCHIVED`

## 5.1 Draft
- Accounting Admin may create and edit Draft Fee Versions.
- Draft Fee Versions cannot be used for new billing.
- Accounting Admin may save changes without activating the Fee Version.
- Draft configuration must be validated before activation.

## 5.2 Active
- Only Accounting Admin can activate a Fee Version (OR-02).
- Only Active Fee Versions can be used for new billing, subject to applicability.
- Activation does not automatically assess students, create billing records, or trigger Bulk Billing.
- Existing assessments remain unchanged.

## 5.3 Superseded
- A Fee Version becomes Superseded when replaced by a newer applicable configuration.
- Preserve the original Fee Version and its historical assessment references.
- Never overwrite historical amounts; prevent inappropriate reuse for new billing.

## 5.4 Archived
- Archived Fee Versions remain available for historical reference and audit.
- Never delete archived Fee Versions and never use them for new billing.

---

# 6. Fee Setup Authority Matrix

Fee Setup configuration is owned exclusively by Accounting Admin.

| Role | View | Create/Edit | Activate |
|---|---|---|---|
| `accounting_admin` | Yes | Yes | Yes |
| `accounting_officer` | Authorized viewing/use for billing | No | No |
| `accounting_manager` | No Fee Setup authority by default | No | No |
| `cashier` | No Fee Setup management | No | No |
| `student` | No Fee Setup management | No | No |
| `mis_admin` | Technical administration only | No financial configuration authority | No |

**Key Controls:**
- Accounting Manager does not have Fee Version activation authority (activation stays with Accounting Admin under OR-02; Manager approves Bulk Billing under OR-05).
- Accounting Officer cannot manage Fee Categories, Fee Groups, Fee Types, or Fee Versions.
- MIS Admin cannot override Accounting Admin financial configuration permissions.
- Do not introduce a separate Manager approval workflow for Fee Version activation.
- Server-side permissions restricted to Accounting Admin: `fee.view`, `fee.manage`, `fee.activate`, `academic_term.manage`.
- Accounting Officer accesses only authorized published fee data needed for billing workflows.

---

# 7. Fee Setup Operational Workflow

1. **Select Academic Period:** Accounting Admin selects the applicable Academic Year and Semester.
2. **Select Fee Category:** Select `Academic` or `Non-Academic`.
3. **Select or Create Fee Group:** Select or create the appropriate Fee Group under the selected Fee Category.
4. **Select or Create Fee Type:** Select or create the actual Fee Type under its Fee Group.
5. **Configure Fee Version:** Define Academic Year, Semester, Amount, `Standard` or `One-Time` behavior, `Mandatory` requirement, Applicability, and `DRAFT` status.
6. **Validate Configuration:** Server validates required fields, hierarchy relationships, academic period, amount, behavior, mandatory requirement, applicability, conflicts, and lifecycle transitions.
7. **Save Draft:** Save without making available for billing.
8. **Activate Fee Version:** Deliberate Accounting Admin action (no separate Manager approval step).
9. **Make Active Fee Version Available to Billing:** Published Active Fee Versions become readable by Individual and Bulk Billing workflows without automatically creating assessments.

---

# 8. Fee Applicability

Fee applicability determines which students are covered by a Fee Version:
- Preserve configured applicability and validate against authorized student and enrollment information.
- Prevent unauthorized modification of applicability and preserve applicability used in historical assessments.
- Registrar remains the sole authority for enrollment eligibility and official student cutoff decisions; SMS2 must never invent or assume Registrar eligibility rules.

---

# 9. Academic Year and Semester Management

Academic Year and Semester lifecycle:

`UPCOMING (preparation) -> OPEN -> CLOSED -> ARCHIVED` *(core operational lifecycle: `OPEN -> CLOSED -> ARCHIVED`)*

**Rules:**
- Required academic period dates must be configured and validated.
- Overlapping academic period configurations are prohibited.
- A Closed academic period cannot be reopened.
- Archived academic periods remain available for historical reference and cannot be deleted when historical financial records depend on them.

---

# 10. Historical Data Preservation

- Never overwrite a Fee Version referenced by posted assessments.
- Never delete historical Fee Versions.
- Preserve historical amounts, Academic Year/Semester references, Fee Type and Fee Group relationships, applicability snapshots, assessment evidence, and legacy discount records.
- New Fee Versions must never silently alter existing student balances or automatically recalculate historical assessments.

---

# 11. Integration with Billing Process

Fee Setup is a configuration service (`Fee Catalogue & Policy`); Billing (`Billing & Assessment`) is a separate operational service:

`Fee Setup -> Active Fee Versions (Published Contract) -> Individual / Bulk Billing -> Student Assessments`

- **Individual Billing:** Accounting Officer uses applicable Active Fee Versions to prepare an individual student's assessment.
- **Bulk Billing:** Accounting Officer prepares Bulk Billing using applicable Active Fee Versions; Accounting Manager reviews and approves the entire Bulk Billing run.
- **Fee Version Changes During Draft Billing:** If a newer applicable Active Fee Version becomes available while Bulk Billing is still `DRAFT`, use the latest applicable Active Fee Version before submission and recalculate affected assessments.
- **Fee Version Changes After Submission:** Preserve the submitted Fee Version snapshot; never silently replace or recalculate submitted assessments. Corrections require the return-and-resubmit workflow.

---

# 12. UI/UX Requirements

The Fee Setup interface must be simple, clear, low-click, consistent, and suited for desktop accounting operations, using plain English labels.

Approved desktop terminology mapping:

| Internal / Technical Table Name | UI Label |
|---|---|
| `fee_groups` | Fee Category |
| `fee_categories` | Fee Group |
| `fees` | Fee Type |

*(Note: In Fee Setup v2 catalogue tables, maintain consistent user-facing labels across Academic Year/Semester, Fee Category, Fee Group, Fee Type, and Fee Version regardless of underlying legacy or v2 table names.)*

The UI must clearly distinguish `Draft`, `Active`, `Superseded`, and `Archived`, expose deliberate `Save Draft` and `Activate` actions, and avoid adding Manager activation-approval screens.

---

# 13. Validation and Business Rule Enforcement

All rules must be enforced server-side (not only in frontend forms), preventing:
- Unsupported Fee Categories or invalid Fee Group / Fee Type relationships.
- Missing Academic Year, Semester, or amounts, or invalid monetary precision.
- Invalid fee behaviors or Optional fees.
- Unauthorized Fee Version creation, editing, or activation.
- Duplicate or conflicting Fee Versions and invalid lifecycle transitions.
- Use of Draft or Archived Fee Versions in new billing.
- Unauthorized mutation of historical configurations.
- Reopening Closed academic periods or deleting historical academic periods.
- Duplicate One-Time assessments.

---

# 14. Audit Trail

Fee Setup must record tamper-resistant audit entries capturing: user identity, role, action performed, timestamp, previous and new values, and mandatory reasons across Fee Category, Fee Group, Fee Type, Fee Version (create, edit, save draft, activate, supersede, archive, applicability change), and Academic Year/Semester lifecycle events.

---

# 15. Final Acceptance Criteria

Fee Setup is aligned with this specification only when:
1. The hierarchy (`Academic Year + Semester -> Fee Category -> Fee Group -> Fee Type -> Fee Version`) is correctly implemented.
2. Only `Academic` and `Non-Academic` categories exist, with `Laboratory Fee`, `RFID Fee`, and `SSC Membership` as Non-Academic Fee Groups.
3. Fee Groups and Fee Types are clearly distinguished.
4. Only `Standard` and `One-Time` behaviors are supported, and all applicable fees are `Mandatory`.
5. Accounting Admin exclusively manages and activates Fee Versions with no separate Manager activation approval.
6. Draft and Archived Fee Versions cannot be used for new billing; Active Fee Versions are exposed through a read-only published contract without auto-assessing students.
7. Historical Fee Versions and assessments remain preserved and immutable.
8. One-Time lifetime duplicate prevention and Academic Period lifecycle rules are enforced.
9. Server-side RBAC, complete audit trails, Billing integration rules, and automated tests verify all critical invariants.
