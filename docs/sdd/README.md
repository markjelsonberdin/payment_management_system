# SDD — Spec-Driven Development for the SMS2 Payment Management System

This folder holds the **specs**: the source of truth for what the Payment Management System (PMS) must do. Code, tests, and diagrams are derived from them. If behaviour changes, the spec changes first.

- **Plan and method:** `SDD-00_Spec_Driven_Development_Plan.md` (revision 2, PROPOSED). It is kept in the claude.ai Project under `plans/`, and a copy can be placed in this folder once approved.
- **Decisions stay where they are.** J5 and FS-01–FS-09 remain in `docs/payment-rebuild/01-decisions/`, and the BPA in `docs/bpa/`. Specs link to them and never copy their rules.

## Folder layout

| Path | Holds |
|---|---|
| `specs/` | One file per spec: `SPEC-<nn>-<name>.md` |
| `diagrams/` | `.drawio` and `.bpmn` sources and their exports, named `DG-<nn>-<name>` |
| `traceability/` | `TRACEABILITY_MATRIX.csv`: rule ID → acceptance criterion → task → test → status (added in wave 5) |

## Spec map

Statuses: DRAFT (written, awaiting owner review) · APPROVED · PLANNED (not written yet). The full catalogue, with inputs and waves, is in SDD-00 §4.

| Spec | Title | Status |
|---|---|---|
| SPEC-00 | System Overview | **APPROVED** (rev 5, 2026-11-19) |
| SPEC-01 | Requirements Baseline (SRS v2) | PLANNED |
| SPEC-02 | Roles, Permissions, Separation of Duties | **APPROVED** (rev 3, 2026-11-19); R-2 staffing to be confirmed by Accounting |
| SPEC-10 | Academic Year and Term (wrapper for J5) | PLANNED |
| SPEC-11 | Fee Catalogue and Schedule Versions (wrapper for FS-01–FS-09) | PLANNED |
| SPEC-12 | Payment Fee Policy | PLANNED |
| SPEC-13 | Departmental Fees | PLANNED (blocked: DEP-2–DEP-4) |
| SPEC-20 | Billing and Assessment | **APPROVED** (rev 5, 2026-11-20; rev 5 aligns item states with SPEC-21) |
| SPEC-21 | Billing Adjustments, Student Credit, Refunds | **APPROVED** (rev 5, 2026-11-20) |
| SPEC-22 | Scholarships and Discounts | **Dropped** (owner removed the feature, SPEC-20 BD-3) |
| SPEC-30 | Payment History and Ledger | **APPROVED** (rev 4, 2026-11-19) |
| SPEC-31 | Cashier Collections and Receipts | **APPROVED** (rev 3, 2026-11-20); BIR treatment open with Accounting |
| SPEC-32 | School Item Sales | PLANNED |
| SPEC-40 | Online Payment (PayMongo QR Ph) | **APPROVED** (rev 6, 2026-11-22) |
| SPEC-41 | Payment Concerns, Evidence, OCR | **APPROVED** (rev 4, 2026-11-23; rev 6 2026-11-24: PC-7a superseded, channels HelloMoney Pay Bills and AUB walk-in only); retention to confirm with Accounting and DPO; Verify needs SPEC-42 |
| SPEC-42 | AUB Bank Reconciliation | **APPROVED** (rev 9, 2026-11-24); open condition: redacted AUB sample for column names |
| SPEC-50 | Notifications | PLANNED |
| SPEC-60 | Reporting and Dashboards | PLANNED |
| SPEC-70 | Audit and Operations | PLANNED |
| SPEC-80 | Identity and Access | PLANNED |
| SPEC-90 | External Integration Contracts | PLANNED |
| SPEC-A1 | Architecture and Service Boundaries | **APPROVED** (rev 3, 2026-11-24; rev 4 records the S0-2b / S0-2b2 split); A1-4a scheduler choice deferred to go-live |
| SPEC-A2 – SPEC-A6 | Data, security, deployment, migration, test strategy | PLANNED |

## Diagrams

| ID | Diagram | File | Status |
|---|---|---|---|
| DG-01 | System context | `diagrams/DG-01-system-context.drawio` (open at app.diagrams.net), `diagrams/DG-01-system-context-preview.png`, and the Mermaid version in SPEC-00 §8 | APPROVED with SPEC-00 |
| DG-04 | Use cases by role | `diagrams/DG-04-use-cases.drawio`, `diagrams/DG-04-use-cases-preview.png` | APPROVED with SPEC-02 |
| DG-06 | Fee Setup → Billing, one term from start to close (swimlanes) | `diagrams/DG-06-fee-setup-to-billing.drawio`, `diagrams/DG-06-fee-setup-to-billing-preview.png` | DRAFT (with SPEC-20); Phase C redrawn for bulk billing (2026-11-19) |
| DG-06.1 to DG-06.3 | **BPMN 2.0 (To-Be):** Fee Setup (prepare and activate, change a fee mid-term, close the term); Student Billing (intake, bulk billing by course and year level, Cashier check); Billing during the term (add new fees, payment step complete) | `diagrams/DG-06-bpmn-fee-setup-and-billing.drawio` (3 pages), `diagrams/DG-06.1-bpmn-fee-setup.bpmn`, `diagrams/DG-06.2-bpmn-student-billing.bpmn`, `diagrams/DG-06.3-bpmn-billing-during-term.bpmn`, and a `-preview.png` for each | DRAFT (2026-11-20). Follows SPEC-20 rev 3; replaces the automatic per-student billing in the BPA's `docs/bpa/bpmn-to-be-student-billing.bpmn`. `.bpmn` files pass bpmnlint (recommended rules) |
| DG-07.1, DG-07.2 | **BPMN 2.0 (To-Be):** billing adjustments and price changes; student credit and refunds | `diagrams/DG-07-bpmn-adjustments-credit-refunds.drawio` (2 pages), `diagrams/DG-07.1-bpmn-adjustments.bpmn`, `diagrams/DG-07.2-bpmn-credit-refunds.bpmn`, and a `-preview.png` for each | DRAFT (2026-11-22). Follows SPEC-21 rev 5. bpmnlint clean |
| DG-08.1, DG-08.2 | **BPMN 2.0 (To-Be):** walk-in payment and receipts (with online receipts); Close my day | `diagrams/DG-08-bpmn-cashier-receipts-day-close.drawio` (2 pages), `diagrams/DG-08.1-bpmn-walk-in-receipts.bpmn`, `diagrams/DG-08.2-bpmn-close-my-day.bpmn`, and a `-preview.png` for each | DRAFT (2026-11-22). Follows SPEC-31 rev 3. bpmnlint clean |

## Rules for every spec

1. Use the template in SDD-00 §6.
2. Give every rule and acceptance criterion an ID. Tests cite the acceptance-criterion IDs.
3. Label every statement ACTUAL, TARGET, PROPOSED, APPROVED, BLOCKED, or NOT TESTED.
4. One owner per fact: link to the owning spec or decision, never copy it.
5. Never edit silently. Add a revision-history row; keep superseded rules visible.
