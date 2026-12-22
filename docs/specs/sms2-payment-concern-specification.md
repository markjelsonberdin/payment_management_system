# SMS2 — Payment Concern Business Rules and Review Workspace Specification

**Version:** 1.1  
**Date:** 2026-12-20  
**Status:** Owner-Approved Business Rules (Aligned with OR-03 Option A Posted-Record Controls)  
**System:** SMS2 Payment Management System  
**Institution:** Bestlink College of the Philippines  
**Owning Service:** Evidence & OCR Service (coordinated with Payment & Ledger and Bank Reconciliation)  
**Related Specifications:**
- [Overall Billing Process](sms2-billing-process.md)
- [Accounting Authority and RBAC Decision Record](accounting-authority-and-rbac-decisions.md)
- [OR-03 Financial Adjustment Technical Specification](or03-financial-adjustment-technical-specification.md)
- [Google OCR REST Migration Boundary](google-ocr-rest-migration-boundary.md)

---

# 1. Objective and Guardrails

This specification establishes the authoritative, auditable, workload-based **Payment Concern** workflow integrated with **AUB Bank Reconciliation**, while preserving financial record immutability and enforcing granular capability-based permissions.

**Mandatory Architectural and Control Principles:**
- Preserve existing modular service boundaries (`Evidence & OCR` vs `Payment & Ledger` vs `Bank Reconciliation`).
- Never silently overwrite or delete original payment transactions.
- **Approval Boundary (Owner-Approved Option A — 2026-12-20):**
  - Routine Payment Concern workflows (investigation, manual OCR scan, information requests, bank verification, linking an **unposted** bank-verified payment via `Apply to Billing`, resolution, and rejection) require **no second-person approval** and are handled by authorized Accounting Staff/Officers.
  - Any financial correction, reallocation, reversal, or adjustment affecting an **already-posted financial record** (even when initiated from the Payment Concern Review Workspace Correction Modal) must follow **OR-03 Maker-Checker Controls**: authorized Accounting Staff/Officer submits the compensating adjustment request with evidence, and **Accounting Manager (`accounting_manager`)** independently reviews and approves before posting.

---

# 2. Payment Concern Categories

Support exactly these seven concern categories:
1. `Payment Not Reflected`
2. `Incorrect Payment Amount`
3. `Duplicate Payment`
4. `Incorrect Payment Allocation`
5. `Missing or Invalid Payment Reference`
6. `Bank Transfer Verification`
7. `Other Payment-Related Concerns`

---

# 3. Student Submission Requirements

The student submission form must capture:
- Student number (automatically retrieved from the authenticated student account; never client-editable).
- Concern category (from the 7 supported categories).
- HelloMoney reference number.
- Optional AUB bank transaction reference number.
- Payment date.
- Claimed payment amount.
- Concern description.
- Supporting proof of payment (when applicable).

**Reference Distinction:** HelloMoney reference numbers and AUB bank transaction reference numbers are separate identifiers. Never assume they are identical.

## 3.1 Source of Truth
- **AUB bank records and imported bank CSV data** are the authoritative source for bank-side payment verification.
- Uploaded receipts and Google Vision OCR outputs are **supporting evidence only**.
- An uploaded receipt alone must never automatically establish that a payment has been received.

---

# 4. Staff Availability Management

Availability statuses:
- `Available`
- `Busy`
- `Offline`

**Rules:**
- Each Accounting Staff member can control their own `Available` / `Busy` status.
- `Accounting Admin` can override staff availability.
- Logout or session expiration automatically sets the staff member to `Offline`.
- Only `Available` staff receive new automatic concern assignments.
- `Busy` and `Offline` staff do not receive new assignments.
- Existing assignments remain with their current handler when that staff member switches to `Busy` or `Offline` (never silently auto-transferred on logout).

---

# 5. Workload-Based Automatic Assignment

**Assignment Algorithm:**
1. Student submits a concern.
2. System retrieves Accounting Staff currently marked `Available`.
3. If only one staff member is `Available`, assign the concern to that person.
4. If multiple staff members are `Available`, assign to the staff member with the **lowest active workload**.
5. If no staff member is `Available`, place the concern in the **Unassigned Queue**.
6. When a staff member becomes `Available`, automatically assign the oldest eligible queued concern first using **FIFO**.
7. Authorized personnel may manually reassign a concern (`payment_concern.reassign`) with a **mandatory recorded reason**.

**Assignment History Requirements:**
Preserve previous handler, new handler, assignment timestamp, and reassignment reason (when applicable).

---

# 6. Payment Concern Status Model

Authoritative statuses:
- `Submitted` — Student successfully submitted the concern.
- `Under Review` — Assigned Accounting Staff is investigating.
- `Waiting for Student` — Additional information or clearer proof has been requested from the student.
- `Waiting for Bank Verification` — Authoritative bank CSV/transaction data is unavailable or pending verification.
- `Needs Manual Verification` — Multiple or ambiguous possible AUB bank transaction matches exist.
- `Resolved` — Investigation, required verification, and any required billing application or approved OR-03 correction have been completed and verified.
- `Rejected` — Concern cannot be accepted, with a mandatory rejection reason.

Actions such as `Reassign`, `Escalate`, `Request Information`, and `Reopen` are controlled workflow actions recorded in the activity timeline and do not automatically become separate statuses unless explicitly required for controlled state representation. Enforce valid server-side state transitions.

---

# 7. Review Workspace UI/UX

Preserve the split-layout Review Workspace:

## 7.1 Left Panel — Receipt and Evidence
- Uploaded receipt and evidence attachments.
- Image preview with zoom functionality.
- Authorized download functionality where permitted.

## 7.2 Right Panel — Review Details
- Relevant student identity and contact details for follow-up (do not unnecessarily expose the student's entire academic/financial profile).
- Concern details and submitted payment information.
- HelloMoney reference and optional AUB reference.
- Google Vision OCR results (when manually triggered).
- AUB bank transaction matching results.
- Accounting-verified payment information (clearly separated from student-submitted values).
- Investigation notes and related previous concerns.

## 7.3 Contextual Actions
Display only actions allowed by the staff member's permissions and the concern's current status:
- `Request Information`
- `Waiting for Bank Verification`
- `Reassign`
- `Escalate`
- `Apply to Billing` (for unposted bank-verified payments)
- `Record Financial Correction` (opens Correction Modal; routes to OR-03 Accounting Manager approval for already-posted financial records)
- `Link Bank Transaction`
- `Resolve`
- `Reject`

---

# 8. Google Vision OCR (Manual Scan Only)

**OCR is strictly Manual Scan Only:**
- Do **not** automatically scan receipts upon upload or concern submission.
- Accounting Staff manually clicks `Run Google Vision OCR Scan` when needed and may rerun the scan when necessary.
- Display extracted text and parsed candidate payment details while preserving the original uploaded receipt.
- OCR output is supporting evidence only and must never automatically approve, reject, resolve, populate Accounting-verified fields, or financially update a concern.
- Accounting Staff must compare OCR output against the original receipt image and authoritative AUB bank records.
- Respect existing `OcrConfigurationService` (MIS Admin owned), `OcrUsageGuardService` monthly limits, `DOCUMENT_TEXT_DETECTION` mode, private receipt storage, and credential security controls.

---

# 9. AUB Bank Transaction Matching

Implement automatic matching with manual verification fallback using available attributes: student number, payment amount, payment date, HelloMoney reference, bank transaction reference, and other transaction metadata.

**Expected Behavior:**
- **Unique match:** Display the matching AUB transaction for staff verification.
- **Multiple / ambiguous matches:** Set status to `Needs Manual Verification` and allow Accounting Staff to search and manually select the correct transaction. Never auto-select an ambiguous match.
- **No match:** Keep under investigation (or move to `Waiting for Bank Verification`).
- **Newly imported AUB CSV:** Automatically retry eligible pending matches and notify the assigned staff when a relevant match is found.
- Never automatically resolve a Payment Concern or post money solely because a bank match exists.

---

# 10. Separation of Student-Submitted vs. Accounting-Verified Values

Keep student-claimed data strictly separated from Accounting-verified data:

| Student-Submitted Information | Accounting-Verified Information |
|---|---|
| Claimed payment amount | Verified amount (exact centavos/DECIMAL) |
| Claimed payment date | Verified payment date |
| HelloMoney reference | AUB bank transaction reference |
| Optional bank reference | Linked internal bank transaction ID |
| Uploaded receipt | Payment channel and verification notes |

Only authorized Accounting Staff (`payment_concern.verify`) may record or modify verified values. OCR results must never auto-populate verified financial fields without explicit staff confirmation.

---

# 11. Billing Record Selection (`Apply to Billing`)

When an **unposted**, bank-verified payment needs to be applied to a student's billing:
1. Allow authorized Accounting Staff to select the applicable billing record.
2. Before posting, display: billing record, Academic Year, Semester, fee/billing breakdown, outstanding balance, existing allocations, and relevant payment history.
3. Validate the selected allocation server-side before posting through the Ledger posting contract (`postPayment`, source `CONCERN`, idempotent by `concern:{id}`).
4. Use clear action labels such as `Apply to Billing` or `Record Billing Adjustment` (replacing ambiguous legacy labels like *"Billing to credit after approval"*).
5. Applying an unposted, bank-verified payment to billing does not require second-person approval.

---

# 12. Investigation Notes and Contextual Documentation

| Action | Documentation Requirement |
|---|---|
| Routine investigation | Notes as useful |
| Request Information | Mandatory message to student |
| Rejection | Mandatory rejection reason |
| Financial Correction | Mandatory reason, reference, and supporting details |
| Escalation | Mandatory escalation reason |
| Reassignment | Mandatory reassignment reason |
| Resolution | Mandatory resolution summary |
| Bank Verification | Recorded verification result and linked internal bank transaction ID |

Supporting attachments are required only where applicable.

---

# 13. Financial Correction Modal and OR-03 Approval Boundary

Financial corrections open in a dedicated modal/panel from the Review Workspace displaying:
- **Original Transaction (Read-Only):** Original amount, original allocation, original transaction reference.
- **Correction Details:** Correction type, corrected amount or allocation, mandatory reason, supporting evidence (where applicable), linked billing record.
- **Audit Information:** Maker staff member, Checker (`Accounting Manager`, for posted-record adjustments), timestamps, original transaction reference, new compensating adjustment reference, linked Payment Concern, and linked internal bank transaction ID.

**Financial Correction Rules (Owner-Approved Option A):**
- Only Accounting Staff with `payment_concern.financial_correction` can initiate a financial correction from a Payment Concern.
- **Already-Posted Financial Records:** Any adjustment, reallocation, amount fix, or reversal touching an **already-posted payment or billing record** creates an OR-03 compensating adjustment request that **must be independently reviewed and approved by Accounting Manager (`accounting_manager`)** before posting. Zero monetary threshold; no self-approval.
- **Unposted Bank-Verified Payments:** Posting a newly verified, previously unposted payment via `Apply to Billing` (Section 11) does not require Manager approval.
- Never overwrite or silently replace original payment transactions; always preserve original records and create linked append-only adjustment records.
- Validate all corrections server-side, prevent duplicate execution via idempotency keys, and record the complete audit trail.

---

# 14. Duplicate Concern Detection

When a student submits a new concern referencing an already-seen HelloMoney reference:
- **Allow** the new submission (do not automatically reject or delete either concern).
- **Flag** it as a possible duplicate and link it to the existing concern(s).
- Let Accounting Staff investigate whether it is genuinely a duplicate or a separate underlying issue.

---

# 15. Chronological Activity Timeline

Maintain an append-only, chronological activity timeline per concern recording: student submission, automatic/manual assignments and reassignments, investigation notes, information requests and student responses, manual OCR scans/reruns and results, bank matching attempts and manual selections, `Apply to Billing` postings, OR-03 financial correction requests and Accounting Manager decisions, notifications, escalations, resolutions, rejections, and reopenings. Historical events must never be altered or deleted.

---

# 16. Capability-Based Permissions

Enforce granular server-side permissions aligned with existing SMS2 RBAC conventions:

| Permission Key | Description |
|---|---|
| `payment_concern.view` | View assigned/scoped Payment Concerns |
| `payment_concern.review` | Investigate concern details, evidence, and trigger manual OCR scan |
| `payment_concern.verify` | Record Accounting-verified payment fields and apply unposted verified payments |
| `payment_concern.request_information` | Send information requests to students (`Waiting for Student`) |
| `payment_concern.resolve` | Mark verified concerns as `Resolved` |
| `payment_concern.reject` | Reject invalid concerns with mandatory reason |
| `payment_concern.reassign` | Reassign concerns between staff with mandatory reason |
| `payment_concern.escalate` | Escalate complex/overdue concerns |
| `payment_concern.financial_correction` | Initiate financial correction modal / OR-03 adjustment request linked to a concern |
| `payment_concern.bank_link` | Search and manually link authoritative AUB bank transactions |

- **Accounting Admin** manages staff availability overrides (and coordinates access policy with MIS Admin).
- **Accounting Staff / Officer** controls own `Available`/`Busy` status and handles concern investigation/verification within granted permissions.
- **Accounting Manager** independently approves OR-03 posted financial corrections initiated from Payment Concerns.

---

# 17. Resolution and Reopening

A concern may transition to `Resolved` only after:
1. Investigation is completed.
2. Required AUB bank verification is completed (when applicable).
3. Required `Apply to Billing` posting or Accounting Manager–approved OR-03 financial correction is completed (when applicable).
4. Resolution summary is recorded and outcome verified.

**Reopening:** Requires explicit authorization, mandatory reopening reason, preserves the previous resolution and complete timeline, and returns the concern to an appropriate active review status (`Under Review`).

---

# 18. SLA, Notifications, and Escalation

- **Resolution Target:** 3 business days.
- **SLA Pause Conditions:** Automatically pause SLA clock while status is `Waiting for Student` or `Waiting for Bank Verification`; resume when required information arrives; track waiting durations separately for operational monitoring.
- **Notifications:** Support staff assignment/bank-match notices, student status updates, information request alerts, overdue monitoring, and manual escalation.
- Never automatically resolve or reject a concern solely because the SLA expires.

---

# 19. Bank Reconciliation Integration Boundary

Maintain strict module/service ownership:
- **Payment Concern owns:** Student-submitted concerns, investigation workflow, student communication, concern statuses, SLA tracking, resolution, and concern-initiated billing application / OR-03 correction requests.
- **Bank Reconciliation owns:** AUB CSV imports, imported bank transaction records, bank transaction identification, reconciliation matching, reconciliation exceptions, and bank-side reconciliation status.

Cross-module references must use a **stable internal bank transaction identifier** (never rely exclusively on external reference strings or duplicate bank transaction ownership inside Payment Concern). A bank reconciliation exception must never automatically spawn a Payment Concern; Accounting Staff may explicitly create a linked Payment Concern when student investigation is required.

---

# 20. Verification and Testing Requirements

Automated tests must cover:
- Student submission and 7 concern categories.
- Staff availability (`Available`/`Busy`/`Offline`), session-expiry auto-offline, Admin override, and preservation of existing assignments.
- Automatic assignment (single available, lowest active workload, Unassigned Queue FIFO wakeup, audited manual reassignment).
- Manual-only OCR scan and rerun (confirming zero auto-scan on upload and OCR never populates verified fields).
- Unique and ambiguous AUB matching (`Needs Manual Verification`) plus CSV-import retry/notification.
- Duplicate HelloMoney reference allow-and-flag linking.
- `Apply to Billing` allocation validation and Ledger idempotency (`concern:{id}`).
- Financial Correction Modal: enforcing OR-03 Accounting Manager approval for already-posted records, original transaction preservation, duplicate correction prevention, and no self-approval.
- 3-business-day SLA pause/resume tracking, resolution guards, reopening, timeline immutability, and server-side RBAC enforcement.
