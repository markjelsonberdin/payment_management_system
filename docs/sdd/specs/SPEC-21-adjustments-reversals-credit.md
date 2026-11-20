# SPEC-21 — Billing Adjustments, Student Credit, and Refunds

| Field | Value |
|---|---|
| Spec ID | SPEC-21 |
| Status | **APPROVED** by the project owner on 2026-11-20, revision 5. All decisions AJ-1 to AJ-12 answered |
| Owning services | Billing & Assessment (adjustments); Payment & Ledger (student credit ledger, refunds; G-3) |
| Revision | 5 — 2026-11-20 |
| Task | SDD-T05 (documentation only; no code, schema, or database changed) |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. Unchanged |
| Unblocks | ISS-15 (adjustment workflow: required before any real term is closed), FS-03 open item (re-charge), J5 U-4, BPA REP-4, REP-5, CR-6, CR-7, CLS-5 |
| Sources read | `rebuild/future-payment-system` @ `c8168cb`: `billing-schedule-snapshot-migration.sql` (migration C), `03-tests/FS-T12_REVIEW_CHECKS_REPORT.md` and `fs-t12-review-adjustment-probe.sql`, `includes/authentication.php` (permission bundles), `includes/module-security-catalog.php`, `PaymentHistoryService.php`; J5 Master Register (ISS-15, ISS-16), J5 term lifecycle revision (J5.31, J5.32, U-3, U-4); FS-02, FS-03, FS-09; BPA `docs/bpa/README.md` @ `3404bd6` (REV-1 to REV-7, REP-1 to REP-6, CR-1 to CR-8, CLS-1 to CLS-5); SPEC-00 rev 5, SPEC-02 rev 4, SPEC-20 rev 5, SPEC-30 rev 4 |

---

## 1. Purpose and scope

Once a student is billed, nothing on the billing is ever edited (SPEC-20 B-3). And once a term is Closed, it never reopens (J5.31). SPEC-21 defines the **one** way to correct what a student owes after that point, the **adjustment**, and what happens to money a student overpaid because of a correction.

**In scope:**
- **Billing adjustment:** raise or lower the amount of one billing item, with a reason and a notice to the student, without touching the original. This covers price corrections **and** fees billed by mistake (lowered to ₱0.00).
- **Student credit ledger:** money the PMS owes a student because an adjustment lowered an item below what was already paid.
- **Using credit** on the student's other unpaid items.
- **Refunds** of credit.
- Adjustments on **Closed and Archived** terms (no reopening).
- Applying a price change from a replaced fee version to students already billed (BPA REP).

**Out of scope, owned elsewhere:**
- Reversal of a posted payment (wrong student, duplicate, bounced transfer): SPEC-30 §8. A payment reversal raises the balance again; it never creates credit.
- Cashier excess at the counter: applied in the same transaction or returned as change, **never stored** (FS-09 rule 12, SPEC-30 L-10). Not credit.
- Adding fees that were missing while the term is Open: "add new fees" (SPEC-20 §6).
- Scholarships and discounts: removed (SPEC-20 B-20). **An adjustment is never used as a discount.**
- Student clearance for transferring to another school: outside the PMS. The PMS only shows the balance (§8.1).
- Voiding a school-item sale: SPEC-32. Refunding a PayMongo payment through PayMongo: SPEC-40.

## 2. Rules that bind this spec

| ID | Rule | Source |
|---|---|---|
| A-1 | A billing item's snapshot (name, amount, group, behaviour, priority) is **never edited**. Corrections are separate adjustment records beside it | SPEC-20 B-3; FS-02 rule 6; migration C trigger ("Use an adjustment") |
| A-2 | Activating a new fee version **never reprices** existing billing. Moving a billed student to the new price is a separate, explicit, append-only adjustment | FS-02 rule 6; SPEC-20 B-4; BPA REP-1, REP-2 |
| A-3 | A term is never reopened. Corrections to Closed and Archived terms use adjustments; **no new billing items** are created under them | J5.2, J5.31, J5.32, ATL-BR-07, ATL-BR-09; BPA CLS-1 to CLS-3a |
| A-4 | No real term may be closed until this adjustment workflow exists and is tested | J5 ISS-15 |
| A-5 | **The adjustment is the only correction tool. Items are never cancelled or deleted.** A fee billed by mistake is adjusted down to ₱0.00. **Replaces** BPA REV-2 and REV-3 (controlled reversal of unpaid items) | **APPROVED 2026-11-20 (AJ-1)** |
| A-6 | Every adjustment sends the student a notice ("the price of this fee was changed" or "this fee was removed") | **APPROVED 2026-11-20 (AJ-1)** |
| A-17 | **Items at ₱0.00 are hidden from the student.** The Student Portal SOA and balance views leave them out; staff views (SOA, ledger, history) always show them with their adjustments. Refines SPEC-20 §9 for student-facing views | **APPROVED 2026-11-20 (AJ-12)** |
| A-18 | **Refunds exist because the school made the mistake.** Only credit from a correction can be refunded, after it has paid any unpaid balance, and Accounting Officers conduct the whole refund | **APPROVED 2026-11-20 (AJ-11)** |
| A-7 | Adjustments belong to **Student Billing** (Accounting Officer), not Fee Setup | BPA REV-6, REP-2 |
| A-8 | Stored student credit arises **only** from adjustments (an item lowered below what was paid). Cashier excess is never stored | FS-09 rule 12 and price-correction note; SPEC-00 glossary; SPEC-30 L-10 |
| A-9 | Student credit is a **separate ledger**, owned by Payment & Ledger. Every entry traces to its source; the balance is derived from the entries | BPA CR-2 to CR-5; SPEC-30 §1, G-3 |
| A-10 | **Refunds** need a second, different Accounting Officer to confirm. **Adjustments** need one Officer with a mandatory reason | SPEC-02 R-2 (option B); SPEC-30 L-15 |
| A-11 | Accounting Admin: view only. Cashier: sees the credit balance, but makes no adjustments and handles no refunds | SPEC-02 §5; **AJ-6** |
| A-12 | Money in integer centavos or exact DECIMAL; never float | Project invariant 1 |
| A-13 | Failed bulk runs are retried, never fixed with an adjustment | BPA REV-1, REV-7; SPEC-20 §10 |
| A-14 | Tuition and the EJA grant line move **together**: the grant line always equals the smaller of tuition and the snapshotted cap | FS-09 rules 4–8; SPEC-20 B-9 |
| A-15 | **No refund when a student drops or withdraws.** What was paid stays with the school, and dropping never lowers what the student owes | **APPROVED 2026-11-20 (AJ-10)**, Bestlink policy as stated by the owner |
| A-16 | No banners. Results and errors are pop-up dialogs | Owner UI rule |

## 3. What exists today (ACTUAL)

| Area | ACTUAL | Evidence |
|---|---|---|
| Adjustment workflow | **None.** No adjustment table, service, page, or permission | J5 ISS-15; repo search at `c8168cb` |
| `billing.billing_type` | ENUM `Enrollment`, `Assessment`, `Adjustment`. The `Adjustment` value has **no writer** | migration C preflight; 2026-11-04 audit |
| One-Time fee ledger | `one_time_fee_ledger` with `CHARGE` and `REVERSAL` rows; a REVERSAL needs a reason and points at its CHARGE; a charge is reversed at most once; append-only. **A second CHARGE after a REVERSAL is refused** (`charge_no = 1`), left open on purpose (FS-03). **Local dev only** | migration C; FS-T12 report |
| Probe of adjustment shapes | A **separate adjustment row** with a + or − amount pointing at the original item is accepted (P08–P10). A second billing item of the same breakdown is refused (P05, P06). A legacy-shaped item is accepted but unacceptable as a design (P07) | `FS-T12_REVIEW_CHECKS_REPORT.md` |
| Negative amounts | Billing items must be > 0 (migration C CHECK); the legacy trigger also refuses them | P06 |
| Student credit | **None.** No credit table, no refund record | SPEC-30 §3 |
| Permissions | `ar.manage` exists (to be retired from Admin, SPEC-02 RB-5). No adjustment or refund permission | `authentication.php:1797–1820` |
| Payment status values | `Pending`, `Verified`, `Rejected`, `Failed`, `Cancelled`, `Expired`. No `Refunded` | `PaymentHistoryService::STATUSES` |
| Module security text | "Void/adjust actions must leave an audit reason" (catalogue text only, no enforcement) | `module-security-catalog.php:22` |

### 3.1 Gaps

| Gap | Rule | Fixed by |
|---|---|---|
| G-21.1 No adjustment records | A-1 to A-7 | New `billing_item_adjustments` (§4) |
| G-21.2 No credit ledger or refund | A-8 to A-10 | New credit and refund records (§4) |
| G-21.3 Real terms cannot be closed safely | A-4 | This spec, built and tested |
| G-21.4 `Adjustment` billing type has no use | A-5 | Stays in the schema, unused. Never deleted (no destructive migration) |
| G-21.5 One-Time re-charge after a REVERSAL is refused by the schema | AD-9 | Schema change: allow a new CHARGE after a REVERSAL (migration to plan) |

## 4. Data owned (TARGET)

| Record | Owner | Holds | Rules |
|---|---|---|---|
| `billing_item_adjustments` | Billing | One row per adjustment: the item, `INCREASE` or `DECREASE`, signed amount in centavos, reason category and explanation, linked request (for example a price change), Officer, time, idempotency key | Append-only. Never deleted. The item can never go below ₱0.00 |
| One-Time ledger `REVERSAL` row | Billing | Written in the **same transaction** when a One-Time item is adjusted to ₱0.00 (AD-9) | Already exists (migration C) |
| `student_credit_entries` | Payment & Ledger | `CREDIT` (source: the adjustment that created the excess), `APPLY` (to which item), `REFUND` (to which refund) | Append-only. Credit balance = CREDIT − APPLY − REFUND, never below zero (BPA CR-5) |
| Allocation release | Payment & Ledger | When a decrease leaves an item paid above its new amount, a **negative allocation** on that item, linked to the adjustment, moves the excess out of the item and into credit | Same rules as SPEC-30 reversing entries: linked, never edits the original allocation |
| Credit allocations | Payment & Ledger | Allocations whose source is a credit `APPLY` entry, not a payment | Counted in balances like any allocation (SPEC-30) |
| `student_refunds` | Payment & Ledger | Request, confirmation by a second Officer, release by an Accounting Officer (method and reference), states (§7.3) | Same maker-checker rules as payment reversal (SPEC-30 RV-2 to RV-5) |

**Derived values (never typed in):**
- **Item amount now** = snapshot amount + sum of its adjustments.
- **Item paid** = sum of its allocations (payments, credit applications, releases, and payment reversals).
- **Item outstanding** = amount now − paid. Never below zero: any excess has already moved to credit.
- **Item status:** Unpaid, Partially Paid, Paid, or **₱0.00, adjusted** (leaves the allocation order). See SPEC-20 §7.1 rev 5.

## 5. The adjustment

```mermaid
flowchart TD
    Q1{"What is wrong?"} -->|"Billed by mistake"| Z["Decrease to ₱0.00<br/>(anything paid becomes credit)"]
    Q1 -->|"Amount too high"| D["Decrease<br/>(excess over paid becomes credit)"]
    Q1 -->|"Amount too low"| P{"Item fully paid?"}
    P -->|No| I["Increase<br/>(item becomes unpaid or partially paid;<br/>Open term only, AJ-8)"]
    P -->|Yes| X["No increase<br/>(AJ-2)"]
    Q1 -->|"A fee is missing"| Q3{"Term Open?"}
    Q3 -->|Yes| ADD["'Add new fees'<br/>(SPEC-20 §6)"]
    Q3 -->|"No"| NONE["Not billed<br/>(A-3)"]
    Q1 -->|"A payment went to the wrong place"| REV["Payment reversal<br/>(SPEC-30 §8)"]
```

### 5.1 Rules

| ID | Rule |
|---|---|
| AD-1 | Done by **one Accounting Officer** with a reason category and an explanation (A-10). A preview shows old amount, new amount, paid so far, and the effect (new outstanding, or credit created) before a pop-up confirm |
| AD-2 | Written as one `billing_item_adjustments` row pointing at the original item. The item, its snapshot, and its allocations are never edited (A-1) |
| AD-3 | A decrease can bring an item down to ₱0.00, never below. **A fee billed by mistake is decreased to ₱0.00** (A-5) |
| AD-4 | **Decrease below what was paid:** in the same flow, the excess is released from the item (negative allocation) and becomes a `CREDIT` entry for the student (§7). The adjustment and its credit share one idempotency key, so a retry never creates credit twice |
| AD-5 | **Increase:** allowed only when the item is **not fully paid** (Unpaid, Partially Paid, or ₱0.00 adjusted). The extra amount becomes outstanding, so a partly or fully covered item becomes Partially Paid. **A fully paid item is never increased** (AJ-2) |
| AD-6 | **Tuition:** adjusting tuition (for example when the Registrar's units change) recomputes the EJA grant line in the same transaction, so the grant always equals min(tuition, snapshotted cap) (A-14). Tuition at ₱0.00 means the EJA line is ₱0.00 too |
| AD-7 | The student gets a notice for every adjustment and sees it on the SOA with its date and reason category (A-6, SPEC-50). An item brought to ₱0.00 then disappears from the student's SOA (A-17); the notice and any credit entry ("Lab Fee removed, credit +₱500.00") stay visible. The Officer's free-text explanation stays internal |
| AD-8 | Reason categories (AJ-9, APPROVED): **Fee price corrected · Wrong course or year level · Units changed · Billed by mistake · Other** (explanation required). "Discount" and "Student dropped" are **not** reasons (B-20, A-15) |
| AD-9 | **One-Time fees:** adjusting a One-Time item to ₱0.00 also writes the One-Time ledger `REVERSAL` in the same transaction. The fee **may be charged again later** (for example when the student comes back), because the student did not end up paying it (AJ-7). Needs the schema change in G-21.5 |

### 5.2 Applying a price change to students already billed (BPA REP)

1. Fee Setup activates a replacement version and tells Billing (DG-06.1, pool B). Already-billed students keep their old price (A-2).
2. If Accounting decides the new price must also apply to students already billed, the Accounting Officer opens **"Apply a price change"**. It lists the students billed with the old version, grouped by course and year level, with the difference per student.
3. Preview, then confirm. Each student gets one adjustment of the difference on that item, in its own transaction (same pattern as bulk billing, SPEC-20 §10). Every affected student gets a notice (A-6).

| Item state | Price went **down** | Price went **up** |
|---|---|---|
| Unpaid | Decrease; less to pay | Increase; more to pay |
| Partially paid | Decrease; if the new amount is below what was paid, the excess becomes credit | Increase; the item stays Partially Paid with more outstanding |
| Fully paid | Decrease; the difference becomes credit | **Skipped.** Listed as "fully paid, not charged" in the result (AJ-2) |

4. Always an adjustment of the difference, never cancel-and-rebill (A-5).
5. Only for the term the version belongs to. For a Closed term, see §8.

## 6. Worked examples (centavo-exact)

| # | Situation | Adjustment | Result |
|---|---|---|---|
| 1 | Miscellaneous billed ₱5,000.00, fully paid. Accounting corrects the fee to ₱4,600.00 | −₱400.00 | Item ₱4,600.00, paid ₱4,600.00 after a release of ₱400.00. **Credit +₱400.00** |
| 2 | Lab fee ₱1,200.00 billed to a student whose course has no lab. Nothing paid | −₱1,200.00 (billed by mistake) | Item ₱0.00, adjusted. Balance −₱1,200.00. No credit. Student notified; the item no longer shows on the student's SOA (A-17) |
| 3 | Same lab fee, but ₱500.00 already paid | −₱1,200.00 (billed by mistake) | Item ₱0.00. ₱500.00 released. **Credit +₱500.00** |
| 4 | Supplementary fee ₱2,000.00, ₱500.00 paid. Price corrected up to ₱2,300.00 | +₱300.00 | Item ₱2,300.00, Partially Paid, outstanding ₱1,800.00 |
| 5 | Same price change, but the student already paid the full ₱2,000.00 | None (skipped, AD-5) | Item stays ₱2,000.00, Paid |
| 6 | Tuition 21 units × ₱529 = ₱11,109.00, EJA −₱10,500.00, student paid ₱609.00. Registrar corrects to 18 units | Tuition −₱1,587.00 (to ₱9,522.00); EJA line +₱978.00 (to −₱9,522.00), same transaction (AD-6) | Student share ₱0.00. The ₱609.00 paid is released. **Credit +₱609.00** |

## 7. Student credit and refunds

### 7.1 Where credit comes from

Only from **AD-4**: an adjustment that lowers an item below what was already paid. Each `CREDIT` entry names its source adjustment, the student, the term of the item, the amount, the Officer, and the time (BPA CR-3). A correction always becomes **credit first**, never an automatic refund (AJ-3).

### 7.2 Using credit

| ID | Rule |
|---|---|
| CR-a | Credit is used **only on request**: by the Accounting Officer, or at the Cashier when the student comes to pay. Never automatically (AJ-4) |
| CR-b | It can pay the student's other unpaid items in any term. Each use is an `APPLY` entry plus an allocation on the item, linked together (BPA CR-4). Order: during enrollment, enrollment priority (Miscellaneous first, SPEC-30 LD-7); after enrollment, the items chosen |
| CR-c | Credit never makes an item negative and never exceeds the credit balance |
| CR-d | **Credit never expires.** A student who graduates or drops while still holding credit appears on a "Credit to refund" list for the Accounting Officer (AJ-5, AJ-11). Dropping students are on it too: the credit is the school's mistake, not a refund of fees paid (A-15, A-18) |
| CR-e | The SOA shows the credit balance and every credit entry. The Cashier sees the balance when serving the student |

### 7.3 Refunds

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Requested : Officer A, reason and amount
    Requested --> Confirmed : Officer B (not A) confirms
    Requested --> Rejected : Officer B rejects with reason
    Requested --> Withdrawn : Officer A withdraws
    Confirmed --> Released : Accounting Officer hands over the money, records method and reference
    Released --> [*]
    Rejected --> [*]
    Withdrawn --> [*]
```

| ID | Rule |
|---|---|
| RF-1 | A refund pays out part or all of a student's **credit balance**, never more (BPA CR-5). Credit only comes from the school's own corrections, so a refund always gives back what was overcharged (A-18). It is never a refund of fees for dropping (A-15) |
| RF-2 | Officer A requests (reason, amount). **Officer B, a different user**, confirms or rejects (A-10, AC-02.11) |
| RF-3 | On confirmation, the `REFUND` credit entry is written in one transaction with the refund record and an audit event, so the same credit cannot be used and refunded at the same time |
| RF-4 | **Accounting Officers conduct the whole refund**: request, confirmation by a second Officer, and release. The Cashier is not involved, so the counter only takes payments (AJ-6, A-18). Release records the method (cash or bank transfer), the reference, and the time |
| RF-5 | A refund is never a payment reversal, and a payment reversal never creates a refund (SPEC-30 RV-7) |
| RF-6 | **Unpaid balance first:** when Officer A prepares a refund and the student still owes money in any term, the refund screen first uses the credit on those unpaid items (an Officer action, so AJ-4 still holds), and only the rest can be refunded. Example: credit ₱500.00, unpaid ₱300.00 → ₱300.00 applied, refund ₱200.00 (AJ-11) |

## 8. Adjustments on Closed and Archived terms (BPA CLS)

| ID | Rule |
|---|---|
| PC-1 | The term stays Closed or Archived. Nothing about the term record or its fee versions changes (A-3, J5.32) |
| PC-2 | Allowed: decreases (including to ₱0.00), with the same reason and notice rules, plus the credit and refunds that follow. **Payments on balances that were already owed continue as normal** (J5 ATL-BR-08): Closed means no new charges, not "nothing left to pay" |
| PC-3 | Not allowed: new billing items under the term (ATL-BR-07) and **increases** of existing items (AJ-8). A charge missed before closing is not billed later |
| PC-4 | Each adjustment references the closed term, the original item and its fee version, any affected payments, the reason, and the Officer (BPA CLS-4). It is marked "post-closure" in reports |
| PC-5 | Archived terms: same as Closed (PROPOSED answer to J5 U-3, for adjustments only) |

### 8.1 Students who drop or withdraw (A-15)

- Dropping does not lower what the student owes. **No adjustment is made for dropping.**
- Payments already made stay with the school. No refund is computed or paid for dropping.
- Unpaid balances stay on the student's record and stay payable, including on Closed terms (J5 ATL-BR-08). The school requires students to settle them before transferring; that clearance happens outside the PMS, which only shows the balance.

## 9. Screens (TARGET; Figma frame before the build task)

| Screen | Who | Content |
|---|---|---|
| Student SOA → item row → **Adjust** | Accounting Officer | Increase or decrease (increase hidden on fully paid items), reason, explanation. Preview with old amount, new amount, paid, outstanding or credit. Pop-up confirm |
| **Apply a price change** (from a replaced fee version) | Accounting Officer | Students billed with the old version, grouped by course and year level; one group, selected groups, or all; preview (fully paid students on a price increase shown as "not charged"); confirm |
| **Student credit** (on the student page) | Accounting Officer; Cashier | Balance and entries. **Use credit** (Officer and Cashier, on the student's request). **Request refund** (Officer only) |
| **Refunds** | Accounting Officer | Requests to confirm (not the requester's own); confirmed refunds to release; the "Credit to refund" list (CR-d) |
| Messages | All | No banners: pop-up dialogs for results and errors; muted line for empty states (A-16) |

## 10. Contracts and events

| Contract or event | Direction | Counterpart | Status |
|---|---|---|---|
| `billing.adjusted` (item, increase or decrease, amount, excess if any, idempotency key) | Out | Payment & Ledger (creates release and credit), Notification (student notice), Reporting | PROPOSED |
| `credit.created`, `credit.applied`, `credit.refunded` | Out | Billing (SOA), Notification, Reporting | PROPOSED |
| Fee version replaced (with "apply to billed students?") | In | Fee Catalogue & Policy (DG-06.1) | PROPOSED |
| Units changed for a billed student | In | Registrar (DEF-11) | BLOCKED (DEF-11) |

**Consistency across the two owners:** Billing commits the adjustment and an outbox event in one transaction. Payment & Ledger consumes it and writes the release and the credit, keyed by the adjustment's idempotency key, so a redelivered event changes nothing. Until it is consumed, the SOA shows the credit as pending. No service writes the other's tables.

## 11. Acceptance criteria

| ID | Given / When / Then |
|---|---|
| AC-21.01 | **Given** a billed item, **when** any code path updates its amount or snapshot, or tries to delete it, **then** it is refused; a correction is only possible as an adjustment row |
| AC-21.02 | **Given** an unpaid item billed by mistake, **when** it is decreased by its full amount, **then** it shows "₱0.00, adjusted", leaves the allocation order, and the student gets a notice |
| AC-21.03 | **Given** an unpaid One-Time item, **when** it is adjusted to ₱0.00, **then** the adjustment and the One-Time ledger REVERSAL are written in one transaction, and the fee can be charged again in a later term |
| AC-21.04 | **Given** example 1 (₱5,000.00 paid, decrease −₱400.00), **then** item ₱4,600.00, release −₱400.00, credit +₱400.00, all in centavos |
| AC-21.05 | **Given** the same adjustment sent twice (same idempotency key), **then** one adjustment and one credit exist |
| AC-21.06 | **Given** a decrease larger than the item's current amount, **then** it is refused |
| AC-21.07 | **Given** a fully paid item, **when** an increase is attempted (single or through "Apply a price change"), **then** it is refused or skipped and listed as "not charged" |
| AC-21.08 | **Given** example 4 (₱500.00 paid on ₱2,000.00, +₱300.00), **then** the item is Partially Paid with ₱1,800.00 outstanding |
| AC-21.09 | **Given** example 6 (21 → 18 units), **then** the tuition and EJA lines change in one transaction and the student share is ₱0.00 |
| AC-21.10 | **Given** a credit balance of ₱400.00, **when** ₱500.00 is used or refunded, **then** it is refused |
| AC-21.11 | **Given** credit, **then** it is never used without an Officer or Cashier action on the student's request |
| AC-21.12 | **Given** a refund requested by Officer X, **when** Officer X confirms it, **then** it is refused; **when** Officer Y confirms it, **then** the REFUND entry is written |
| AC-21.13 | **Given** a Cashier, **when** they try to request, confirm, or release a refund, **then** it is denied |
| AC-21.14 | **Given** a Closed term, **when** a decrease is made, **then** it succeeds, the term stays Closed, and the adjustment is marked post-closure |
| AC-21.15 | **Given** a Closed term, **when** anyone tries to add a new billing item, **then** it is refused |
| AC-21.16 | **Given** an adjustment with reason "Other" and no explanation, **then** it is refused |
| AC-21.17 | **Given** an Accounting Admin, **when** they call any adjustment or refund endpoint, **then** it is denied |
| AC-21.18 | **Given** any adjustment, **then** the SOA shows it with its date and reason category, and the balance equals the entries shown |
| AC-21.19 | **Given** a payment reversal (SPEC-30 §8), **then** no credit entry is created |
| AC-21.20 | **Given** an item adjusted to ₱0.00, **then** the Student Portal SOA does not list it, the staff SOA does, and both show the same balance |
| AC-21.21 | **Given** a Closed term, **when** an increase is attempted, **then** it is refused; **when** the student pays an existing unpaid balance of that term, **then** the payment is accepted |
| AC-21.22 | **Given** credit ₱500.00 and unpaid ₱300.00, **when** Officer A prepares a refund, **then** ₱300.00 is applied to the unpaid items and the refund cannot exceed ₱200.00 |

## 12. Decisions

| ID | Question | Options | Answer |
|---|---|---|---|
| AJ-1 | How is a wrong price or a wrongly billed fee corrected? | Adjustment / cancel and re-bill / cancel unpaid items | **APPROVED 2026-11-20: adjustment only.** No cancellation. A wrongly billed fee is adjusted to ₱0.00; the student gets a notice (A-5, A-6) |
| AJ-2 | If a fee price goes **up**, is the increase charged to students who already paid? (BPA REP-5) | Yes / no / per price change | **APPROVED 2026-11-20:** yes for unpaid and partially paid items (the item becomes Partially Paid); **not** for fully paid items (AD-5) |
| AJ-3 | Overpaid because of a correction: credit or automatic refund? (BPA REP-4) | Credit / refund | **APPROVED 2026-11-20: credit first.** The student can ask for a refund |
| AJ-4 | How is credit used? (BPA CR-6, CR-7) | Automatic / on request | **APPROVED 2026-11-20: on request only**, by the Officer or at the Cashier |
| AJ-5 | Does credit expire? | Never / after N terms | **APPROVED 2026-11-20: never.** Graduating or dropping students with credit go on the "Credit to refund" list |
| AJ-6 | Who hands over refunds, and how? | Cashier / Accounting Officer | **APPROVED 2026-11-20: the Accounting Officer**, so the Cashier only takes payments. Method (cash or bank transfer) and reference recorded |
| AJ-7 | After a One-Time fee is adjusted to ₱0.00, may it be charged again later? (FS-03) | Yes / no | **APPROVED 2026-11-20: yes.** Needs a schema change (G-21.5) |
| AJ-8 | On a **Closed** term, may an item be **increased**? (BPA CLS-5) | Yes / no | **APPROVED 2026-11-20: no.** Closed terms allow decreases only. Existing unpaid balances stay payable (PC-2) |
| AJ-9 | Reason categories | List in AD-8 / other | **APPROVED 2026-11-20: the list in AD-8** (Fee price corrected, Wrong course or year level, Units changed, Billed by mistake, Other) |
| AJ-10 | A student drops or withdraws: refund? | Policy table / by hand / none | **APPROVED 2026-11-20: no refund.** Payments stay with the school; balances stay payable and must be settled before transferring (A-15, §8.1) |
| AJ-11 | A student who **drops** still holds **credit from a correction**. Refund it, or keep it? | Refund / keep / use on unpaid balance first, refund the rest | **APPROVED 2026-11-20: use the credit on any unpaid balance first, then refund the rest**, conducted by Accounting Officers, because the school made the mistake (A-18, RF-6) |
| AJ-12 | Should items at ₱0.00 show on the student's SOA? | Show / hide | **APPROVED 2026-11-20: hide them from the student**; staff still see them (A-17) |

**Already closed by earlier decisions:** BPA CR-1 and CR-8 (cashier excess as stored credit, splitting change and credit) are superseded by FS-09 rule 12. BPA REV-2 and REV-3 (controlled reversal of unpaid items) are replaced by A-5.

## 13. Traceability

| Item | Link |
|---|---|
| Parent specs | SPEC-00 rev 5 (F-8, glossary "Student credit"); SPEC-02 rev 4 (R-2, AC-02.11); SPEC-20 rev 5 (B-3, B-4, §6, §7.1); SPEC-30 rev 4 (L-10, L-15, §8, LD-7) |
| Decisions used | FS-02 rule 6, FS-03, FS-09 rules 4–8 and 12; J5.2, J5.31, J5.32, ATL-BR-07 to ATL-BR-09; ISS-15, ISS-16, U-3, U-4 |
| BPA requirements | REV-1 to REV-7 (REV-2, REV-3 replaced), REP-1 to REP-6, CR-1 to CR-8 (CR-1, CR-8 superseded), CLS-1 to CLS-5 |
| Build tasks (to plan) | Adjustments (Billing); credit ledger, release, refunds (Ledger); One-Time re-charge schema change (G-21.5); SOA rows; student notices; Figma frames |
| Tests | NOT TESTED (documentation). AC-21.01 to AC-21.22. Extends the FS-T12 probe P08–P10 |

## 14. Revision history

| Revision | Date | Change |
|---|---|---|
| 5 | 2026-11-20 | **APPROVED** by the owner |
| 4 | 2026-11-20 | Owner answers AJ-8 (no increases on Closed terms; existing balances stay payable), AJ-9 (reason list), AJ-11 detail (credit pays unpaid balance first, RF-6). AC-21.21, AC-21.22 added. Status READY FOR APPROVAL |
| 3 | 2026-11-20 | Owner answers: AJ-12 (₱0.00 items hidden from the student, A-17); AJ-11 in principle (credit from a school mistake is refunded by the Accounting Officer, including for students who drop, A-18). AC-21.20 added |
| 2 | 2026-11-20 | Owner answers AJ-1 to AJ-7 and AJ-10. Item cancellation removed: adjustment is the only tool, wrongly billed fees go to ₱0.00 with a student notice (A-5, A-6). Increases never on fully paid items. Refunds released by the Accounting Officer. No refund for dropping (A-15, §8.1). "Student dropped" removed from reasons. AJ-11 added. SPEC-20 rev 5 aligned |
| 1 | 2026-11-20 | First draft (SDD-T05) |
