> **2026-12-20 Business Rules Alignment Notice:** Technical data-model invariants in this file (immutable `billing_items` snapshots, `one_time_fee_ledger`, `FS-T12`/`FS-T13`/`FS-T14`) remain valuable engineering references. For authoritative operational business rules—including Bulk Billing run-level approval by the active **`accounting_manager`** role (OR-05), 24-hour configurable Registrar freshness, frozen submission snapshots, 7-day approval expiration, atomic all-or-nothing posting, Supplemental Bulk Billing runs, and OR-03 posted financial corrections—refer to [`docs/sms2-billing-process.md`](../../sms2-billing-process.md) and [`docs/accounting-authority-and-rbac-decisions.md`](../../accounting-authority-and-rbac-decisions.md). Where this November 2026 spec conflicts with the 2026-12-20 baseline, the 2026-12-20 baseline governs.

# SPEC-20 — Billing and Assessment

| Field | Value |
|---|---|
| Spec ID | SPEC-20 |
| Status | **APPROVED** by the project owner on 2026-11-20, revision 5. All decisions BD-1 to BD-13 answered. Rev 5 only aligns §7.1 with SPEC-21 AJ-1 |
| Owning service | Billing & Assessment (SPEC-00 §7, service 3) |
| Revision | 5 — 2026-11-20 |
| Task | SDD-T04 (documentation only; no code, schema, or database changed) |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. Unchanged |
| Unblocks | FS-T13 (assessment reads the new schedule; mid-term append), FS-T16 (per-unit tuition, after DEF-11), the Enrollment adapter (G-4) |
| Sources read | `rebuild/future-payment-system` @ `c8168cb`: `BillingService.php`, `ManagedStandardAssessmentService.php`, `ManagedStandardAssessmentWriter.php`, `ManagedBillingRunService.php`, `BillingStudentContextProvider.php`, `pages/accounting/view-soa.php`; `03-tests/FS-T12_MIGRATION_C_REPORT.md`; `ROADMAP_CHECKLIST_2026-11.md` (FS-T13 requirements); BPA `docs/bpa/README.md` (BILL, SET, ENR, REC, REV, REP, CLS) on `3404bd6`; FS-02, FS-03, FS-04, FS-05, FS-07, FS-09; J5 D.2, D.4; SPEC-00 rev 5; SPEC-02 rev 4; SPEC-30 rev 4 |

---

## 1. Purpose and scope

SPEC-20 defines how the PMS works out **what a student owes for a term** (assessment), how that is recorded (billing and billing items with a frozen snapshot), how fees are added during the term, how the student's **Statement of Account (SOA)** is produced, and how the enrollment **Payment step** is reported back.

**In scope:**
- the assessment trigger and the single per-student generation operation;
- billing and billing items, and their snapshot;
- One-Time fees;
- tuition and the EJA grant line;
- mid-term additions;
- the SOA;
- "payment step complete";
- student intake, student type, and the Ready to bill screen (bulk generation by course and year level);
- billing exceptions (Needs attention);
- the read contracts other services use.

**Out of scope, owned elsewhere:**
- What fees exist and their prices: SPEC-11 (Fee Catalogue and Schedule).
- How payments are split across items: SPEC-30.
- Billing adjustments (including bringing a wrongly billed item down to ₱0.00), the student credit ledger, refunds, and post-closure corrections: SPEC-21.
- Scholarships and discounts: **removed from the system** by the owner (BD-3). No SPEC-22. The EJA grant line is not a discount and stays (B-9).
- **Summer terms:** no billing for now (BD-11).
- Departmental fees: SPEC-13.
- Student, program, year level, and units: owned by the Registrar and Enrollment Department (SPEC-00 O-2 to O-4).

## 2. Rules that already bind this spec (APPROVED)

| ID | Rule | Source |
|---|---|---|
| B-1 | New assessments and billing happen **only in the Open term**. Closed and Archived terms get no new billing; payments on their balances continue | J5.1, J5.7, J5 D.2, D.4 |
| B-2 | **One billing per student per term** (Enrollment or Assessment type). Later fees are **added** to that billing, each keeping its own Standard or One-Time behaviour | FS-T12 rule 4 (owner 2026-11-17); BPA BILL-5 |
| B-3 | Every billing item stores an **immutable snapshot** of the fee data used: group version, breakdown, category, group, behaviour, allocation priority, line order, and the "excluded from enrollment priority" flag | FS-T12 item 1; FS-02 rule 6; REC-2, REC-4 |
| B-4 | **Activating a new fee version never reprices** existing billing. Moving a billed student to a new price is a separate, append-only adjustment (SPEC-21) | FS-02 rule 6; REP-1, REP-2 |
| B-5 | A One-Time fee is charged **once per student over their whole stay**, by breakdown identity; retries never charge twice | FS-03; FS-T12 item 2 |
| B-6 | No ₱0 billing lines | FS-04 |
| B-7 | A fee applies only when the student's **program and year level** match its applicability. Nothing is applied by default | FS-07 |
| B-8 | **Tuition** = billable units × rate per unit. Units come only from the Registrar/Enrollment contract; **until it exists, tuition is not assessed**. Other fees are assessed normally | FS-09 rules 1–3; DEF-11 |
| B-9 | **EJA grant line**: an automatic line equal to the smaller of tuition and the cap (₱10,500 per student per semester today; the cap is configuration and is snapshotted). Tuition and the EJA line ship together | FS-09 rules 4–8 |
| B-10 | Tuition is **excluded from enrollment priority** (snapshotted flag). **Superseded by TU-1 (2026-12-03):** schedule tuition is included in Fee Group priority order; TU-2 preserves the old exclusion for legacy category-1 items only | FS-09 rule 10; TU decision record |
| B-11 | **Students enter the PMS and the "Ready to bill" list by themselves; billing is generated in bulk by the Accounting Officer.** A student enrolled for the Open term appears in Ready to bill automatically, tagged New, Transferee, Returning, or Continuing and grouped by course and year level. The Officer previews a group (or all) and generates. Fees come from Fee Setup applicability; staff never pick fees by hand | Owner decision 2026-11-19 (BD-7, BD-8). **Replaces** BPA BILL-1/BILL-2 (automatic billing per student); BILL-3 (Officer monitors and handles exceptions) stays |
| B-12 | Billing **never demands payment**. It publishes obligations and the balance to the Student Portal; payment is always student-initiated | BPA SET-1 to SET-4, SET-8 |
| B-13 | **Generation is idempotent:** the same event or a reprocess gives the same result. Each student is processed in its own transaction | BPA BILL-5a, BILL-6, BILL-8 |
| B-14 | Group generate, "Generate all", reprocessing from Needs attention, and "add new fees" all use the **same per-student generation operation** | BPA BILL-10. **PROPOSED** in the BPA; approved together with this spec |
| B-15 | Mid-term additions: (1) the billing total never gets out of step with its items; (2) only while the term is Open; (3) new items join the allocation order for **future** payments only; (4) added fees appear on the SOA | FS-T13 owner requirements (2026-11-17) |
| B-16 | Balances: stored totals are a cache, checked nightly against the entries (SPEC-30 LD-4) | SPEC-30 LD-4; REC-6 |
| B-17 | Accounting Officer: processes billing and exceptions. Accounting Admin: view only. Cashier: view a student's billing to collect | SPEC-02 §5.2 |
| B-18 | All user messages are pop-up dialogs or a muted line inside a card; **no banners** | Owner UI rule |
| B-19 | **One writer of billing:** only the per-student operation (§5.2) creates or adds billing items. The legacy `BillingService::generateBilling()` and `appendFeesToBilling()` stop writing; legacy billings stay readable | Owner decision 2026-11-19 (BD-2) |
| B-20 | **No scholarships or discounts.** The new path never writes a discount; legacy `discount_amount` values stay as history only | Owner decision 2026-11-19 (BD-3) |
| B-21 | **No Summer billing for now.** Ready to bill, Generate, and "add new fees" are not offered for a Summer term, and Summer is ignored when working out Returning or Continuing | Owner decision 2026-11-19 (BD-11) |

## 3. What exists today (ACTUAL)

| Area | ACTUAL behaviour | Evidence |
|---|---|---|
| Two billing paths | **Legacy:** `BillingService::generateBilling()` creates a billing from fee ids picked by staff, with a header discount; `appendFeesToBilling()` adds fees. **Managed:** `ManagedStandardAssessmentService` (preview) + `ManagedStandardAssessmentWriter` (commit) + `ManagedBillingRunService` (batch runs) | `BillingService.php:60, :159`; managed services |
| Fee source | Both paths read the **legacy** `fees` / `fee_versions` tables, not the new Fee Schedule published by `PublishedFeeScheduleReader` (FS-T11) | `ManagedStandardAssessmentService.php:73` |
| Money | Totals are computed with **float** in both paths (`(float)$fee['default_amount']`, `(float)$totals[...]`, `(float)` discount) | `BillingService.php:81, :224–226`; `ManagedStandardAssessmentWriter.php:53–55` |
| Canonical billing | Managed path keeps one canonical billing per student-term (`managed_assessment_headers`) and **refuses** when a legacy billing exists for the same term (`REVIEW_REQUIRED_LEGACY_TERM_BILLING`). FS-T13 must **append** instead | `ManagedStandardAssessmentWriter.php:24` |
| Student context | Production provider **fails closed** (`AcademicContextUnavailableException`): no assessment without authoritative Registrar data. A development provider takes manual input only when `PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true` in a dev environment | `BillingStudentContextProvider.php` |
| Registrar clients | `RegistrarStudentClient`, `RegistrarCohortClient` exist, not connected (DEF-11). Cohort client filters on `enrollment_status = Enrolled`, which BPA ENR-6 says to remove | SPEC-00 §5; BPA ENR-6 |
| Schema (migration C) | Snapshot columns on `billing_items`; append-only `one_time_fee_ledger`; `billing_items → billing` FK changed to RESTRICT; `UNIQUE (student_id, assessment_term_key)`; NULL-reason REVERSAL refused. **Local dev only** | FS-T12 report §1 |
| Header | `billing` stores `total_amount`, `discount_amount`, `remaining_balance`, `billing_status` (values seen: `Unpaid`, `Paid`) | `BillingService.php:99` |
| SOA page | `pages/accounting/view-soa.php`, gated by `billing.individual.review`; shows fee lines and status with a coloured `alert` box | `view-soa.php:13, :136` |

### 3.1 Gaps between ACTUAL and the approved rules

| Gap | Rule | Fixed by |
|---|---|---|
| G-20.1 Assessment reads the legacy fee tables | B-3, B-4, B-7 | FS-T13 |
| G-20.2 Float in totals | Project invariant 1 | FS-T13 |
| G-20.3 Legacy same-term billing is refused instead of appended | B-2, B-15 | FS-T13 |
| G-20.4 Two writers of billing (legacy and managed) | B-19 | FS-T13: the legacy write paths are switched off |
| G-20.5 No Registrar or Enrollment adapter: students do not enter Ready to bill by themselves | B-11, B-13 | Registrar adapter (DEF-11) and Enrollment adapter (G-4), BLOCKED on ENR-8/ENR-9 |
| G-20.6 Tuition and EJA line not built | B-8, B-9 | FS-T16, after DEF-11 |
| G-20.7 SOA uses a banner-style alert | B-18 | SOA change (§9) |
| G-20.8 Migration C exists only on local dev | B-2, B-3, B-5 | Approval of FS-T12 items 1 and 5, then deploy under G0 |
| G-20.9 Legacy discount and scholarship code still in the repo at `c8168cb` (owner reports the feature is removed) | B-20 | Confirm in code during FS-T13; the new path never calls it |

## 4. Data owned (TARGET)

| Table | Holds | Rule |
|---|---|---|
| `billing` | One row per student per term (Enrollment or Assessment type) | Unique per student-term; never deleted (RESTRICT) |
| `billing_items` | One line per fee charged, with its snapshot | Snapshot columns immutable (trigger); amount > 0 |
| `one_time_fee_ledger` | One CHARGE per student per One-Time breakdown | Append-only |
| `managed_assessment_headers` | Link from student-term to its canonical billing | One per student-term |
| `billing_runs`, `billing_run_assignments`, `billing_run_fee_versions` | Batch runs and their per-student results | Each assignment goes through the per-student operation |
| Enrollment event inbox (new) | Every Enrollment notification, its processing status, and failures | Unique event id (B-13) |
| `students` (read model) | A copy of Registrar student data | Written only by the Registrar adapter |
| `billing_notification_outbox` | Events for Notification | Written in the same transaction as the billing change |

The trigger on `payment_allocations` that writes `billing_items.paid_amount` is owned by the Ledger side (boundary violation V-02, SPEC-30 §4).

## 5. Assessment (TARGET)

### 5.0 Student intake and student type (BD-7, BD-8)

**Two ways a student enters the PMS** (both automatic, through the Registrar and Enrollment adapters):

| Event | From | What the PMS does |
|---|---|---|
| New student number created, or course or year level updated | Registrar | Creates or updates the student in the PMS student list (read model). **No billing yet** |
| Student enrolled for the Open term (or at its Payment step) | Enrollment Department | Puts the student in **Ready to bill** for that term, unless the student already has a billing for it |

**Student type** is worked out by the PMS. Staff never type it:

| Type | Rule | Data needed |
|---|---|---|
| **New** | First term at Bestlink, admitted as a freshman | Admission type from the Registrar (the Registrar can provide it, owner 2026-11-19) |
| **Transferee** | First term at Bestlink, admitted as a transferee | Admission type from the Registrar |
| **Returning** | Has an earlier billing at Bestlink, but none in the immediately previous regular semester (1st or 2nd; Summer is not counted, B-21) | PMS billing history |
| **Continuing** | Has a billing in the immediately previous regular semester | PMS billing history |

- The Registrar will send the admission type. If one record arrives without it, that first-term student is shown as **"New (type not given)"** and can still be billed.
- The type is for **sorting and checking only**. It never changes which fees apply: fees come from course and year-level applicability (FS-07), and One-Time fees are never charged twice (FS-03). Most "new students only" fees are One-Time fees.
- **Earlier unpaid balances** (Returning and Continuing) are shown as an information tag. They do **not** block billing or enrollment (BD-9).

**Whole-term picture:** `diagrams/DG-06-fee-setup-to-billing.drawio` (preview `DG-06-fee-setup-to-billing-preview.png`) shows Fee Setup and Billing together, from preparing the term to closing it, in swimlanes by actor. Steps 6 to 13 are the detail of this section.

### 5.1 Trigger and flow

```mermaid
sequenceDiagram
    autonumber
    participant REG as Registrar
    participant EN as Enrollment Department
    participant B as Billing & Assessment
    participant AO as Accounting Officer
    participant FC as Fee Catalogue & Policy
    participant DB as Billing tables
    REG->>B: new student number / updated course or year level
    B->>DB: create or update the student (no billing)
    EN->>B: student enrolled for the Open term (event id)
    B->>DB: inbox (duplicate event id = acknowledge, stop)
    B->>DB: add to Ready to bill, tag the student type
    AO->>B: open a course + year group, preview
    B->>FC: term Open? Active fee schedule
    B-->>AO: preview (students, fees, total per student)
    AO->>B: Generate
    loop each student in the group, one transaction each
        B->>DB: create the term billing, fees frozen
        alt problem with this student
            B->>DB: move to Needs attention, others continue
        end
    end
    B-->>AO: result (billed, needs attention)
    Note over B: SOA is published to the Student Portal.<br/>No payment is demanded (B-12)
```

### 5.2 The per-student generation operation (B-14)

Input: student, term, and the reason (group generate, "Generate all", reprocess from Needs attention, or "add new fees"). Steps, all in one transaction per student:

1. **Check the term** is Open (B-1). If not: fail, no write.
2. **Read the student context** (program, year level, enrollment status, units if known) from the Registrar read model. If missing: fail to the exception queue (fail closed, as today).
3. **Read the Active schedule** for the term through `PublishedFeeScheduleReader` (FS-T11; amounts as DECIMAL strings).
4. **Pick applicable fees:** each Active breakdown whose program and year-level applicability matches (B-7).
5. **Skip** a fee already on the student-term billing (same breakdown) and a One-Time fee already charged in an earlier term (B-5).
6. **Tuition:** only if units are known; tuition line = units × rate; EJA grant line = min(tuition, cap), linked to the tuition line (B-8, B-9). Showing it as a negative line is a PROPOSED representation; FS-09 fixes only its amount. If units are unknown: no tuition line, and the SOA shows "Tuition will be assessed when enrolled units are received" (BD-5).
7. **Write** to the student-term billing: create it if absent, else append (B-2, B-15). Every new item gets its snapshot (B-3).
8. **Totals:** recompute in centavos in the same transaction (B-15 rule 1).
9. **Outbox:** `billing.assessed` (and a notification request) in the same transaction.

Re-running the operation for the same student-term with an unchanged schedule adds nothing (B-13).

### 5.3 Worked example: tuition and EJA (FS-09 rule 7)

Student with 21 billable units, rate ₱529 per unit, cap ₱10,500.

| Line | Amount |
|---|---|
| Tuition (21 × ₱529) | ₱11,109.00 |
| EJA Foundation grant | −₱10,500.00 |
| **Tuition the student pays** | **₱609.00** |

Tuition is excluded from enrollment priority (B-10), so this ₱609 is paid later through selected items (SPEC-30 §7).

**Superseded by TU-1 (2026-12-03):** the schedule tuition share of ₱609 participates in enrollment priority, after higher-priority groups, and counts toward the ₱1,000 minimum scope. EJA calculations above are unchanged. Legacy tuition retains the TU-2 exception.

## 6. Mid-term additions (B-15)

A fee that becomes applicable during the term (for example a newly activated fee version, or a fee that applies from mid-term) is **appended** to the existing student-term billing:

- Allowed only while the term is **Open**.
- The new item has its own snapshot and keeps its own behaviour (Standard or One-Time).
- Totals change in the same transaction as the insert.
- **Existing allocations are never touched.** The new item takes its place in the allocation order for **future** payments only.
- It appears on the SOA immediately, and the student is notified (Notification, SPEC-50).
- A price change to a fee already billed is **not** an append; it is an adjustment (SPEC-21, B-4).

## 7. States

### 7.1 Billing item

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Unpaid : assessed or appended
    Unpaid --> PartiallyPaid : allocation, less than the amount
    Unpaid --> Paid : allocation, full amount
    PartiallyPaid --> Paid : more allocations
    Paid --> PartiallyPaid : payment reversed (SPEC-30 §8)
    PartiallyPaid --> Unpaid : payment reversed
    Unpaid --> Zero : decreased to ₱0.00 (SPEC-21)
    PartiallyPaid --> Zero : decreased to ₱0.00, the paid part becomes credit
    Paid --> Zero : decreased to ₱0.00, the paid part becomes credit
    Zero --> Unpaid : increased again (SPEC-21)
```

- The item status is **derived** from its amount (snapshot plus adjustments), allocations, and payment reversals. It is never typed in.
- **No item is cancelled or deleted.** A wrongly billed item is **adjusted down to ₱0.00** (SPEC-21 AJ-1, owner 2026-11-20). It stays visible as "₱0.00, adjusted" with its reason, and leaves the allocation order.

### 7.2 Billing (header)

The header status is derived from its items: **Unpaid** (nothing paid), **Partially Paid**, **Paid** (every item with an amount above ₱0.00 is paid). The billing itself is never deleted or reversed. It stays attached to its term forever (J5 D.4).

## 8. Enrollment "payment step complete" (G-4, PROPOSED in the BPA as ENR-5)

1. Billing consumes `payment.posted` from the Ledger (SPEC-30 §10).
2. For an Enrollment-type billing, it checks the rule: total posted on that billing ≥ ₱1,000, or the whole enrollment balance is paid if it is below ₱1,000 (PAY-1; decision BD-4).
3. The first time the rule is met, it sends "payment step complete" to the Enrollment Department, **once**, with an idempotency key (student + term).
4. A later reversal that drops the total below the rule does **not** automatically un-enroll anyone. It raises an exception for the Accounting Officer (BD-4).

Transport, message format, and enrollment statuses depend on the Enrollment Department (ENR-8, ENR-9): **BLOCKED** until they answer. Build it behind an adapter with a test provider.

## 9. Statement of Account (SOA)

| Item | Rule |
|---|---|
| Content | Per term, oldest first: each billing item (snapshot name, group, amount), the EJA line, adjustments (SPEC-21), payments and their allocations (SPEC-30), reversals, and the balance. A muted note when tuition is waiting for units |
| Balance | Computed from the entries shown; a difference from the stored cache is reported by the nightly check (B-16) |
| Who | Accounting Officer and Admin: any student. Cashier: the student being served. Student: own SOA through the Student Portal (`/api/v1`) |
| Read-only | No edit controls. Changes happen only through billing, adjustment, or payment operations |
| Messages | No banners: the status shows as a tag inside the card; errors are pop-up dialogs (B-18). Today's `alert` box in `view-soa.php:136` changes accordingly |
| Same data as the ledger view | The SOA and the student ledger view (SPEC-30 §9 H-3) read the same entries, so they always agree |

## 10. Student Billing screen: Ready to bill (TARGET)

The Accounting Officer's main billing screen (BD-6, BD-7, BD-8).

| Part | Rule |
|---|---|
| Term | The Open term only (B-1) |
| Tabs | **New** · **Transferee** · **Returning** · **Continuing** · **All** |
| Grouping | By **course and year level** inside each tab. Each group shows: number of students, how many joined since a chosen time, the Fee Groups that will apply, and the amount per student (tuition shown as "waits for units" until DEF-11) |
| Actions | Three ways, all with a preview first (BD-10): **(1) Preview and generate** one group; **(2) Generate selected groups**: tick several groups, then one preview; **(3) Generate all** in the tab. The preview lists every group, student, fee, and total before anything is written, and nothing is written until the Officer confirms in a pop-up dialog |
| Leave a student out | APPROVED (BD-12): in a group's preview, the Officer can untick a student. That student is not billed and stays in Ready to bill with the reason typed by the Officer (for example, "waiting for shift of course"). Audited |
| Generation | Each student goes through the per-student operation (§5.2) in **its own transaction**. A problem with one student moves only that student to **Needs attention**; the rest are billed |
| Needs attention | Students with missing or invalid data (no course, no year level, term not Open). The Officer fixes the cause at the source (Registrar or Fee Setup) and generates again. Every action is audited |
| Counters | Waiting to be billed · Needs attention · Already billed this term |
| Information tags | "Has unpaid balance from an earlier term" on Returning and Continuing students (BD-9). Information only |
| Mid-term | The same screen runs **"add new fees"** for one student, a group, or selected groups, with the same preview (§6; BD-13). It only adds fees that are missing. Accounting Officer only |
| Who | Accounting Officer (`billing.bulk.*`). Accounting Admin: view only (SPEC-02) |
| Messages | No banners. Results and errors are pop-up dialogs; empty states are one muted line (B-18) |
| UI reference | Figma frame before the build task (owner preference) |

**At the Cashier:** if a student comes to pay before their group is billed, the Cashier sees a pop-up, **"Not billed yet. Please ask Accounting."** The Cashier cannot create billing (SPEC-02 separation of duties).

**Batch rules (BPA REV-7):** a failed student is retried by generating again, never by a financial reversal. Running Generate twice for the same group bills nobody twice (B-13).

## 11. Contracts and events

| Contract or event | Direction | Counterpart | Status |
|---|---|---|---|
| `PublishedFeeScheduleReader` | Billing reads | Fee Catalogue & Policy | ACTUAL (FS-T11) |
| Term status read | Billing reads | Fee Catalogue & Policy | ACTUAL (in-process) |
| `TermActivityReader` | Billing provides | Fee Catalogue & Policy (term close checks) | ACTUAL |
| Student context: program, year level, enrollment status, units | Billing reads | Registrar / Enrollment, via `BillingStudentContextProvider` | Interface ACTUAL; production provider fails closed (DEF-11) |
| New student number, course or year-level update, admission type | In | Registrar | BLOCKED on DEF-11 (contract). The Registrar can provide the admission type (owner, 2026-11-19) |
| "Student enrolled for the term" event | In | Enrollment Department | BLOCKED (ENR-8, ENR-9) |
| "Payment step complete" | Out | Enrollment Department | PROPOSED (§8) |
| `payment.posted`, `payment.reversed` | In | Payment & Ledger | PROPOSED (SPEC-30 §10) |
| `billing.assessed`, `billing.item_added` | Out | Notification, Reporting | PROPOSED |
| Balance and SOA read (`ar.view`) | Billing provides | Cashier, Reporting, Student Portal API | TARGET (SPEC-02 R-7) |

## 12. Acceptance criteria

| ID | Given / When / Then |
|---|---|
| AC-20.01 | **Given** a term that is not Open, **when** assessment runs, **then** nothing is written and the event goes to the exception queue |
| AC-20.02 | **Given** the same Enrollment event twice, **then** the second is acknowledged and nothing new is written |
| AC-20.03 | **Given** a student-term that already has a billing, **when** assessment runs again with an unchanged schedule, **then** no item is added |
| AC-20.04 | **Given** a fee whose applicability does not match the student's program or year level, **then** it is not billed |
| AC-20.05 | **Given** a One-Time fee charged in an earlier term, **then** it is not charged again, even on retry |
| AC-20.06 | **Given** a newly activated fee version, **then** existing billing items keep their snapshot amounts (no repricing) |
| AC-20.07 | **Given** 21 units at ₱529 and a ₱10,500 cap, **then** tuition ₱11,109.00, EJA −₱10,500.00, payable ₱609.00, computed in centavos |
| AC-20.08 | **Given** no units from the Registrar, **then** no tuition or EJA line is created and other fees are billed |
| AC-20.09 | **Given** a mid-term addition, **then** the item and the new total are written in one transaction, and no existing allocation changes |
| AC-20.10 | **Given** a Closed term, **when** a fee is appended, **then** it is refused |
| AC-20.11 | **Given** the Registrar is unreachable, **then** assessment fails closed and nothing is written |
| AC-20.12 | **Given** a billing item, **when** any code path updates its snapshot columns, **then** it is refused (trigger) |
| AC-20.13 | **Given** an Enrollment-type billing, **when** posted payments first reach the PAY-1 rule, **then** "payment step complete" is sent exactly once |
| AC-20.14 | **Given** any amount on a billing path, **then** it is handled as DECIMAL text or centavos, never float |
| AC-20.15 | **Given** the SOA, **then** its balance equals the entries it shows and no banner is rendered |
| AC-20.16 | **Given** a student enrolled for the Open term with no billing yet, **then** they appear in Ready to bill under the right tab and course + year-level group |
| AC-20.17 | **Given** a first-term student with admission type "transferee", **then** the type is Transferee; **given** a student billed two semesters ago but not last semester, **then** the type is Returning |
| AC-20.18 | **Given** a group of 40 where one student has no year level, **when** the Officer generates, **then** 39 are billed and 1 is in Needs attention |
| AC-20.19 | **Given** Generate run twice on the same group, **then** no student gets a second billing or a duplicate fee |
| AC-20.20 | **Given** a student not yet billed, **when** the Cashier opens them, **then** a pop-up says "Not billed yet. Please ask Accounting" and no payment can be taken |
| AC-20.21 | **Given** an earlier unpaid balance, **then** it shows as an information tag and does not block generating the new billing |
| AC-20.22 | **Given** the legacy billing screens, **when** anyone tries to create or add billing through them, **then** nothing is written (one writer, B-19) |
| AC-20.23 | **Given** any billing created by the new path, **then** its discount is ₱0.00 and no scholarship is read (B-20) |
| AC-20.24 | **Given** a Summer term, **then** Ready to bill, Generate, and "add new fees" are not offered (B-21) |
| AC-20.25 | **Given** three ticked groups, **when** the Officer confirms "Generate selected groups", **then** only students in those groups are billed |

## 13. Decisions needed

| ID | Question | Options | Answer |
|---|---|---|---|
| BD-1 | Header totals (`total_amount`, `remaining_balance`, `billing_status`): stored or derived? | Follow SPEC-30 LD-4 / something else | **APPROVED 2026-11-19: follow LD-4.** Stored as a cache, recomputed in the same transaction, checked nightly (B-16) |
| BD-2 | Two billing writers exist (legacy `BillingService` and the managed path). Keep both? | Keep both / one writer | **APPROVED 2026-11-19: one writer** (B-19) |
| BD-3 | Scholarships and discounts: in scope? | In scope / frozen legacy / removed | **APPROVED 2026-11-19: removed.** The owner reports the feature was already taken out. No SPEC-22 (B-20). Closes SDD-00 conflict C-4 |
| BD-4 | What completes the enrollment Payment step, and what happens if a reversal drops below it? | ₱1,000 posted (PAY-1) / full enrollment fees | **APPROVED 2026-11-19: ₱1,000 posted, or the whole enrollment balance if it is lower.** A later reversal raises an exception for the Officer; nobody is un-enrolled automatically. The message format still depends on the Enrollment Department (ENR-8, ENR-9) |
| BD-5 | While units are unknown, how does the SOA show tuition? | No line, muted note / a "pending" line with ₱0 | **APPROVED 2026-11-19: no line, muted note** (a ₱0 line would break FS-04) |
| BD-6 | Batch billing runs: for which purposes, and who starts them? | — | **APPROVED 2026-11-19:** bulk generation by course and year level is the **main** way to bill each term (§10); also used for "add new fees" mid-term and for re-generating after fixes. Accounting Officer only |
| BD-7 | What triggers billing? | Automatic per student (BPA BILL-1) / Officer bulk generate | **APPROVED 2026-11-19: Officer bulk generate.** Students enter Ready to bill automatically; the Officer generates per group or all. Cashier pop-up when not billed yet |
| BD-8 | Which student types? | — | **APPROVED 2026-11-19: New, Transferee, Returning, Continuing** (§5.0). New vs Transferee needs the admission type from the Registrar |
| BD-9 | Do earlier unpaid balances block billing? | Block / information only | **APPROVED 2026-11-19: information only** |
| BD-10 | Generate all, or per group only? | — | **APPROVED 2026-11-19: both.** One group, selected groups, or all in the tab, always with a preview and a confirm dialog (§10) |
| BD-11 | Summer terms | — | **APPROVED 2026-11-19: excluded for now** (B-21). J5 still lets the Accounting Admin create a Summer term (J5.12); billing simply does not run in it. Revisit when Summer is planned |
| BD-12 | Can the Officer leave one student out of a group generate? | Yes, with a reason / no | **APPROVED 2026-11-20: yes, with a typed reason;** the student stays in Ready to bill. Audited |
| BD-13 | Who runs "add new fees" mid-term, and where? | — | **APPROVED 2026-11-19: Accounting Officer, on the same Ready to bill screen** |

## 14. Traceability

| Item | Link |
|---|---|
| Parent specs | SPEC-00 rev 5 (§9 F-1, F-8); SPEC-02 rev 4 (§5.2); SPEC-30 rev 4 (allocation, LD-4, §9 student ledger) |
| Decisions used | J5.1, J5.7, D.2, D.4; FS-02 to FS-05, FS-07, FS-09; FS-T12 owner decisions; FS-T13 requirements; G-4 |
| BPA requirements | BILL-1 to BILL-11, SET-1 to SET-8, ENR-1 to ENR-9, REC-1 to REC-7, REV-1 to REV-7, REP-1 to REP-6, CLS-1 to CLS-5 (corrections: SPEC-21) |
| Build tasks | FS-T13 (new schedule, append, centavos, one writer), FS-T16 (tuition + EJA, after DEF-11), Enrollment adapter (after ENR-8/ENR-9), SOA no-banner change |
| Tests | NOT TESTED (documentation). AC-20.01 to AC-20.25 extend the FS-T12 validation (65 checks) and the managed-billing tests |

## 15. Revision history

| Revision | Date | Change |
|---|---|---|
| 5 | 2026-11-20 | Alignment with SPEC-21 AJ-1 (owner, 2026-11-20): items are never cancelled; a wrongly billed item is adjusted to ₱0.00. §1 scope line, §7.1 states, and §7.2 wording updated. No other rule changed |
| 4 | 2026-11-20 | **APPROVED** by the owner, with BD-12 (hold a student out of a group generate, with a reason). BPMN DG-06.1 to DG-06.3 added |
| 3 | 2026-11-19 | Owner answers: BD-1 (LD-4), BD-2 (one writer, B-19), BD-3 (scholarships and discounts removed, B-20), BD-4, BD-5, BD-10 (one group, selected groups, or all), BD-11 (no Summer billing, B-21), BD-13 (add new fees on the same screen). Registrar can send the admission type. BD-12 PROPOSED. AC-20.22 to AC-20.25 added. Status READY FOR APPROVAL |
| 2 | 2026-11-19 | Owner decisions BD-6 to BD-9: bulk billing by course and year level (Ready to bill screen, §10); student intake and four student types (§5.0); old balances information only. B-11 replaces BPA BILL-1/BILL-2. §5.1 sequence redrawn; AC-20.16 to AC-20.21 added. DG-06 Phase C updated |
| 1 | 2026-11-19 | First draft (SDD-T04). DG-06 (Fee Setup → Billing workflow, draw.io) linked from §5.1 |
