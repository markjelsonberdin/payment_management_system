# Capstone Chapter 4 — Documentation Plan (SDD rebuild)

| Field | Value |
|---|---|
| Status | **APPROVED** as the working plan by the project owner, 2026-11-24 |
| Purpose | Map every Chapter 4 section to what the SDD rebuild already has or will produce, so no section is written from scratch or from stale material |
| Rule | Every section is derived from approved specs and real evidence. Nothing is invented: no elicitation that did not happen, no measured improvement without real numbers |
| Diagrams | draw.io, black and white (owner preference); BPMN 2.0 files pass bpmnlint |
| Stale inputs | The earlier capstone SRS (82 FR, 29 NFR), Context Diagram, DFD L0, and ERD are stale (SDD-00 C-5). They are reconciled against the specs, never copied as they are |

Legend: ✅ exists · 🟡 partial material exists · ⬜ to do

## 4.1 Requirements Engineering

| Section | Status | Content | Source |
|---|---|---|---|
| 4.1.1 Stakeholder Analysis | 🟡 | Stakeholder table (Accounting Admin, Accounting Officer, Cashier, MIS Admin, Student, Registrar/Enrollment, Student Portal department, PayMongo, AUB, Google), interests, influence, power/interest grid | SPEC-00 actors, SPEC-02 roles |
| 4.1.2 Elicitation Techniques | 🟡 | Only techniques actually used: interviews with Accounting (relayed Q&A, e.g. SPEC-42 §11.1–11.2), document and legacy-code analysis, prototype feedback | Specs' "Sources read" and client-answer sections |
| 4.1.3 Functional Requirements | 🟡 | FR list grouped by service; each FR links to its spec rule ID | SPEC-01 (SRS v2), derived from the approved specs |
| 4.1.4 Non-Functional Requirements | 🟡 | Security (OWASP ASVS 5.0.0 L2 target), integrity (centavos, idempotency, one transaction per money change), availability and fail-closed, privacy (Data Privacy Act, retention), performance | Project rules; SPEC-A1 C-1 to C-8, J-1 to J-6; SPEC-41 RT-1 to RT-6 |
| 4.1.5 User Stories, Acceptance Criteria, Use Cases | ✅/🟡 | User stories per role; Given/When/Then acceptance criteria; use-case diagram | AC-xx.xx in every spec; DG-04 (APPROVED) |

## 4.2 High-Level System Design

| Section | Status | Content | Source |
|---|---|---|---|
| 4.2.1 System Context Diagram | ✅ | PMS and its external systems | DG-01 (APPROVED) |
| 4.2.2 Overview of the Integrated System | 🟡 | The system, its 10 services and gateway, and how it connects to Core, Registrar, Student Portal, PayMongo, Google Vision, AUB, and email | SPEC-00, SPEC-A1 |

## 4.3 Business Process Architecture (BPMN 2.0)

| Section | Status | Content |
|---|---|---|
| 4.3.1 As-Is Process Model | ✅ | **Done by the team** (owner, 2026-11-24). Outside the SDD folder; not changed by this plan |
| 4.3.2 To-Be Process Model | 🟡 | ✅ DG-06 (Fee Setup and Billing), DG-07 (Adjustments, Credit, Refunds), DG-08 (Cashier, Receipts, Close my day). ⬜ QR Ph payment (SPEC-40), Payment Concerns and OCR (SPEC-41), AUB Reconciliation (SPEC-42) |
| 4.3.3 Analysis of Improvements | ⬜ | As-Is vs To-Be table: steps, who acts, controls added (bank match, second Officer, idempotency, OCR assist), manual work removed. Qualitative unless the client provides real time or error figures |

## 4.4 Application Architecture

| Section | Status | Content | Source |
|---|---|---|---|
| 4.4.1 Component Diagram | 🟡 | UML component diagram: 10 services + gateway, provided and required interfaces (`postPayment`, `payment.posted`, readers), Financial Core boundary, external systems | SPEC-A1 §3–4 |
| 4.4.2 Detailed UML for Key Services | ⬜ | **Sequence:** QR Ph payment to webhook, `postPayment`, receipt; walk-in to Ledger; concern to OCR, AUB match, Verify; AUB file import and matching. **State machines:** QR attempt, concern, bank row, billing item. **Class:** Ledger contract (`PaymentLedgerPosting`, `PostPaymentCommand`, `LedgerPostingResult`, ACTUAL from S0-2a) | SPEC-30, SPEC-31, SPEC-40, SPEC-41, SPEC-42, SPEC-A1 |

## 4.5 Data Architecture and Design

| Section | Status | Content | Source |
|---|---|---|---|
| 4.5.1 Logical Data Model (ERD) | 🟡 | ERD grouped by owning service; cross-service foreign keys marked for replacement by contracts | DATA_OWNERSHIP_MATRIX (72 tables) → SPEC-A2 |
| 4.5.2 Physical Data Model (Schema) | 🟡 | Actual MariaDB schema: tables, columns, types, keys, indexes, triggers | Extracted from the local test database (11.8.8) by Claude Code; real output only |
| 4.5.3 Data Dictionary | ⬜ | Per column: type, null, meaning, owning service, sensitive (Data Privacy Act) or not | From 4.5.2 plus spec meanings |
| 4.5.4 Data Flow Diagrams | ⬜ | Level 0 (from the context), Level 1 per service, Level 2 for Payment & Ledger | SPEC-A1, SPEC-A2, specs |

## Order of work

| Step | Work | Sections | Depends on |
|---|---|---|---|
| 1 | SPEC-A1 approved | 4.2.2, 4.4.1 | Owner "go" |
| 2 | To-Be BPMN for QR Ph, Concerns, AUB | 4.3.2 | Approved SPEC-40, 41, 42 |
| 3 | Component diagram, sequence, state, and class UML | 4.4.1, 4.4.2 | SPEC-A1 |
| 4 | SPEC-A2 logical ERD per service | 4.5.1 | SPEC-A1 |
| 5 | Physical schema and data dictionary | 4.5.2, 4.5.3 | SPEC-A2; Claude Code run on the test DB |
| 6 | DFD Level 0, 1, 2 | 4.5.4 | SPEC-A1, SPEC-A2 |
| 7 | SPEC-01 (FR/NFR), stakeholders, user stories | 4.1.1, 4.1.3–4.1.5 | All specs |
| 8 | Analysis of improvements | 4.3.3 | The team's As-Is and the To-Be |

Documentation tasks can run alongside coding (S0-2b onward), one task per run.

## Revision history

| Rev | Date | Change |
|---|---|---|
| 1 | 2026-11-24 | Plan approved by the owner; 4.3.1 As-Is recorded as done by the team |
