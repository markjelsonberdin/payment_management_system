> **2026-12-20 Business Rules Alignment Notice:** Technical ledger invariants in this file (`PaymentLedgerPosting`, `S0-2a`/`S0-2b`/`S0-2c`, centavo precision, idempotency) remain active engineering references. **Authority Update:** Rule `L-15` (earlier "second Accounting Officer" proposal for reversals/refunds) is **superseded** by OR-01/OR-03/OR-04: **`accounting_manager`** is the active, mandatory independent approval authority for all reversals, refunds, Cashier/School Sales voids, and posted financial corrections across all modules (including Payment Concern posted-record adjustments under Option A). Student Credit never automatically expires. Refer to [`docs/sms2-billing-process.md`](../../sms2-billing-process.md), [`docs/or03-financial-calculation-foundation.md`](../../or03-financial-calculation-foundation.md), and [`docs/accounting-authority-and-rbac-decisions.md`](../../accounting-authority-and-rbac-decisions.md).

# SPEC-30 — Payment History and Ledger

| Field | Value |
|---|---|
| Spec ID | SPEC-30 |
| Status | **APPROVED by the owner, 2026-11-19 (revision 4).** Open conditions: Accounting confirms Officer staffing for reversals (SPEC-02 R-2) and the BIR treatment of receipt numbers (LD-8) |
| Owning service | Payment & Ledger (SPEC-00 §7, service 6) |
| Revision | 4 — 2026-11-19 |
| Task | SDD-T03 (documentation only; no code, schema, or database changed). Title matches the "Payment History & Ledger" module in the PMS sidebar (LD-6). Earlier file name: `SPEC-30-payment-posting-and-ledger.md` |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. Unchanged |
| Unblocks | FS-T14 (allocation by snapshot), FS-T15 (online tuition), S0-2b to S0-2e (moving the remaining payment writers onto the contract) |
| Sources read | `rebuild/future-payment-system` @ `c8168cb`: `modules/payment/includes/ledger/PaymentLedgerPosting.php`, `InProcessPaymentLedger.php`, `PaymentAllocationService.php`, `PaymentSecurityService.php`, `CashierWalkInPaymentService.php`, `PaymentConcernService.php`, `api/paymongo/create-qr-payment.php`; `03-tests/S0-2a_LEDGER_POSTING_CONTRACT_REPORT.md`; `03-tests/D-1b_CASHIER_OR_RACE_REPORT.md` (via `PROGRESS.md`); FS-05, FS-09; J5 D.2, D.4; SPEC-00 rev 5; SPEC-02 rev 4; BPA ALLOC, PAY, SET, REV, CR; Project instructions §4 |

---

## 1. Purpose and scope

SPEC-30 covers both sides of the ledger. The **write side**: how money that has been received becomes a **posted payment**, how it is **split across billing items** (allocation), how balances follow from it, and how a posted payment is **undone** (reversal). The **read side**: the **Payment History & Ledger** page, where Accounting sees every payment, what was asked, and where the money went (§9). It is the single owner of the rule "a payment is posted exactly once."

**In scope:** the posting contract; idempotency; payment states; allocation modes and order; balance rules; payment reversal; the Payment History & Ledger page and the student ledger view; the events the Ledger publishes; ownership of `payments` and `payment_allocations`.

**Out of scope, owned elsewhere:**
- How each channel receives money: Cashier (SPEC-31), PayMongo (SPEC-40), bank-transfer concerns (SPEC-41).
- What a student owes (assessment, billing items, EJA grant line): SPEC-20.
- Billing adjustments and the **student credit ledger**: SPEC-21. The credit ledger is owned by Payment & Ledger (G-3), but its rules are written in SPEC-21 because they only arise from adjustments.
- Official receipt numbering: SPEC-31.
- The processing fee added to online payments: SPEC-12.

## 2. Rules that already bind this spec (APPROVED)

| ID | Rule | Source |
|---|---|---|
| L-1 | Money is integer centavos or exact DECIMAL. Never float | Project invariant 1 |
| L-2 | A payment is posted **exactly once** | Project invariant 3 |
| L-3 | Allocations never exceed the posted payment | Project invariant 4 |
| L-4 | Balances reconcile with assessments, payments, adjustments, and reversals | Project invariant 5 |
| L-5 | Posted records are **append-only**. Errors are corrected by reversal or adjustment, never by editing or deleting | Project invariants 6, 8 |
| L-6 | Idempotency key for PayMongo postings is `payments.reference_number` | S0-2a, APPROVED 2026-11-17 |
| L-7 | The PayMongo charge must match **exactly in centavos** | S0-2a, APPROVED 2026-11-17 |
| L-8 | Allocation order: oldest term first → Fee Group priority → breakdown order | FS-05 |
| L-9 | Enrollment payments: at the Cashier only, allocated by enrollment priority, **tuition excluded**; minimum ₱1,000 or the exact remaining balance if lower. **Superseded by TU-1 (2026-12-03), tuition part only:** schedule tuition participates in priority/minimum scope; TU-2 keeps legacy category-1 tuition excluded | FS-09 rules 10–11; PAY-1; SPEC-00 B-2; TU decision record |
| L-10 | Cashier excess: applied **in the same transaction** (credit) or returned (change); never stored. **During enrollment, credit continues the enrollment priority, so Miscellaneous is paid first** (owner, 2026-11-19: at enrollment the fees are Miscellaneous; other fees appear only once the term is running) | FS-09 rule 12; SDD-00 C-1; LD-7 |
| L-11 | After enrollment, the student chooses which items to pay (Cashier and online) | FS-09 rules 13–14 |
| L-12 | Online amount = **exactly** the outstanding balance of the selected items; never enrollment priority | FS-09 rule 15 |
| L-13 | A redirect or provider acceptance is not proof of payment. Only a verified webhook posts | Project instructions §5 |
| L-14 | OCR output never posts; an Accounting Officer verifies a concern first | Project invariants 11–12 |
| L-15 | Reversals and refunds need a **second, different Accounting Officer** to confirm | SPEC-02 R-2 (Accounting to confirm staffing) |
| L-16 | Collection on Closed and Archived terms continues; the original billing is never edited | J5 D.2, D.4 |
| L-17 | Every money change commits in one transaction of one owning service; no distributed transactions | ADR-001 |
| L-18 | A notification failure never undoes a posted payment | Project invariant 13 |

## 3. What exists today (ACTUAL)

### 3.1 The posting contract (S0-2a)

`PaymentLedgerPosting` (interface) and `InProcessPaymentLedger` (implementation) exist on the rebuild line.

| Aspect | ACTUAL behaviour |
|---|---|
| Operations | `postPayment(PostPaymentCommand)`; `changePendingStatus(PendingStatusChangeCommand)` (Failed, Expired, test note, attach provider intent) |
| Transaction | Runs **inside the caller's transaction**; refuses with `NO_ACTIVE_TRANSACTION` otherwise; never begins, commits, or rolls back |
| Money | Amount is a DECIMAL string, `^\d{1,8}(\.\d{1,2})?$`, held as centavos; a float is a `TypeError` |
| Idempotency | Locks the payment row by `reference_number`; a replay returns the first result; same key with a different body → `IDEMPOTENCY_CONFLICT` (409) |
| Allocation | Delegates to `PaymentAllocationService::allocatePayment()`, then re-checks that stored allocations do not exceed the payment |
| Sources | Only `SOURCE_GATEWAY` is accepted. `CASHIER` and `CONCERN` exist in the command but are **refused** until S0-2b and S0-2c |
| Errors | `INVALID_AMOUNT` 422, `INVALID_COMMAND` 422, `NO_ACTIVE_TRANSACTION` 500, `SOURCE_NOT_MOVED` 422, `PAYMENT_NOT_FOUND` 422, `IDEMPOTENCY_CONFLICT` 409, `INVALID_STATE` 409, `POSTING_MISMATCH` 422, `ALLOCATION_EXCEEDS_PAYMENT` 422 |

### 3.2 Who still writes `payments` directly

S0-2a counted **18 writers**; the PayMongo webhook moved onto the contract (0 direct writes left there). **13 remain**:
- the Gateway's QR creation (`create-qr-payment.php`);
- two dead-code writers in `InternalPendingPaymentService.php` (no caller);
- the cashier walk-in service (`CashierWalkInPaymentService.php`);
- concern verification (`PaymentConcernService.php`);
- four writers in the frozen `modules/student-portal`.

They move in S0-2b to S0-2e. `payment_allocations` has one writer, `PaymentAllocationService`.

### 3.3 Allocation today

| Mode (`allocation_context`) | What it does (ACTUAL) | Used by |
|---|---|---|
| `ENROLLMENT_PRIORITY` | Items of the enrollment billing whose `source_context` is Enrollment, **tuition category excluded**, ordered by legacy `fee_categories.priority_order` then item id | Online QR **default** (`create-qr-payment.php:64`); concern posting default (`PaymentConcernService.php:195`) |
| `GENERAL_PRIORITY` | All unpaid items of the billing, same legacy order | Cashier **default** (`CashierWalkInPaymentService.php:49`) |
| `SPECIFIC_ITEM` | One item; online excludes tuition | Cashier, online |
| `CATEGORY_PRIORITY` | Items of one legacy category | Cashier |

Facts that matter for the TARGET:
- **One payment pays one billing** (`payments.billing_id`). An allocation that touches another billing is refused.
- A payment above the payable amount in the chosen scope is refused (allocation service). The earlier validation (`PaymentSecurityService::validatePaymentContext`) compares **floats** and skips the "above outstanding" check for enrollment priority. The allocation service still blocks it, in centavos.
- After an allocation is inserted, a trigger updates `billing_items.paid_amount`, and the service updates the billing summary. **Balances are stored, not derived** (J5 ISS-16).
- **No reversal exists.** No status, table, or code path undoes a posted payment.
- Statuses used in code: `Pending`, `Verified`, `Failed`, `Expired`, `Cancelled`, `Rejected` (the same set appears in the test fixture `tests/fixtures/accounting-reporting-test-schema.sql`). The deployed ENUM was not checked in this task (see DQ-01).

### 3.4 Gaps between ACTUAL and the approved rules

| Gap | Rule broken | Fixed by |
|---|---|---|
| G-30.1 Online payments default to enrollment priority and accept partial amounts | L-11, L-12 | SPEC-40 + this spec's `SELECTED_ITEMS` mode |
| G-30.2 Allocation order is the legacy category order, not the FS-05 snapshot order | L-8 | FS-T14 |
| G-30.3 One payment = one billing, so "oldest term first" cannot happen inside one payment | L-8 | Decision LD-1 |
| G-30.4 Concern posting passes a float and defaults to enrollment priority | L-1, L-9 | S0-2c + decision LD-3 |
| G-30.5 Amount validation in `PaymentSecurityService` uses float | L-1 | S0-2b |
| G-30.6 Balances are stored and updated by trigger | L-4, J5 D.4 | Decision LD-4 |
| G-30.7 No reversal | L-5, L-15 | §8 of this spec |
| G-30.8 Cashier and concern postings bypass the contract | L-2 | S0-2b, S0-2c |
| G-30.9 Tuition is excluded online by a hard-coded `TUITION_CATEGORY_ID = 1` | FS-09 rules 10, 14 (online tuition excess is allowed) | FS-T15 |

## 4. Data owned (TARGET)

| Table | Holds | Rule |
|---|---|---|
| `payments` | One row per payment attempt or receipt: source, student, billing, amount, status, channel, reference | Status changes only along §6. A Verified row is never edited or deleted |
| `payment_allocations` | How a posted payment is split across billing items | Insert-only. The sum per payment never exceeds the payment |
| `payment_reversals` (new, PROPOSED) | A request to undo a posted payment, its confirmation, and the reversing entries | Insert-only plus the request's own status (§8) |
| Student credit ledger (new, owned here, rules in SPEC-21) | Credit owed to a student from adjustments only | See SPEC-21 |

Other services read these through the Ledger's contracts (§10), never by SQL (ADR-001). **Known boundary crossing (ACTUAL):** the trigger on `payment_allocations` writes `billing_items.paid_amount`, which Billing owns (boundary violation V-02, allowed for now by data-ownership rule R6).

## 5. The posting contract (TARGET)

One contract, used by every source. The Ledger is the only writer of a Verified payment.

| Operation | Called by | Idempotency key | Result |
|---|---|---|---|
| `postPayment` | Gateway (PayMongo webhook), Cashier (walk-in fee payments, SPEC-31), Evidence (verified concern, SPEC-41). School item sales use their own sale records (SPEC-32), not `payments` | Gateway: `payments.reference_number` (L-6). Cashier: the cashier transaction id. Concern: the concern id | The posted payment and its allocations. A replay returns the first result |
| `changePendingStatus` | Gateway; Student Portal through `/api/v1` | The payment id + target status | Number of rows changed (0 when no longer Pending) |
| `requestReversal` (new) | Accounting Officer A | The reversal request id | A reversal request, status Requested |
| `confirmReversal` (new) | Accounting Officer B (≠ A) | The reversal request id | Reversing entries posted; status Confirmed |
| `rejectReversal`, `withdrawReversal` (new) | B, or A | The reversal request id | Request closed; nothing posted |

**Command rules (TARGET, extending the ACTUAL contract):**
1. The command carries: source, idempotency key, student, billing, amount (DECIMAL string), allocation mode, selected items (when the mode needs them), actor (null = system).
2. Validation happens **before** any write, in centavos.
3. The caller owns the transaction. The Ledger refuses to run outside one.
4. Each source checks its own evidence before calling (signature for PayMongo, cashier provenance, Officer verification for a concern). The Ledger re-checks provenance (`assertEligibleSource`, ACTUAL).
5. Every post writes one audit event and one `payment.posted` event to the outbox **in the same transaction** (S0-5, deferred).

### 5.1 Posting sequence (PayMongo example)

```mermaid
sequenceDiagram
    autonumber
    participant PM as PayMongo
    participant GW as Payment Gateway (webhook)
    participant L as Payment & Ledger
    participant DB as Ledger tables
    participant OB as Outbox
    PM->>GW: signed webhook (raw body)
    GW->>GW: verify signature, de-duplicate event id
    GW->>DB: BEGIN, lock payment row
    GW->>L: postPayment(gateway, reference_number, amount, provider total)
    L->>DB: lock by reference_number
    alt already Verified with the same body
        L-->>GW: first result (replayed = true)
    else amount or body differs
        L-->>GW: 409 IDEMPOTENCY_CONFLICT or 422 POSTING_MISMATCH
    else first time
        L->>DB: Pending → Verified
        L->>DB: insert allocations (mode, FS-05 order)
        L->>DB: re-check sum of allocations ≤ amount
        L->>OB: payment.posted + audit event
        L-->>GW: posted result
    end
    GW->>DB: COMMIT
    Note over OB: Notification and Billing read the event after commit.<br/>Email failure never undoes the payment (L-18)
```

## 6. Payment states

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Pending : online attempt created (Gateway)
    [*] --> Verified : cashier or verified concern posts directly
    Pending --> Verified : verified webhook, postPayment
    Pending --> Failed : provider failure
    Pending --> Expired : QR or session expired
    Pending --> Cancelled : student cancels (Student Portal API)
    Pending --> Rejected : concern rejected (SPEC-41)
    Verified --> Reversed : reversal confirmed by a second Officer (§8)
    Failed --> [*]
    Expired --> [*]
    Cancelled --> [*]
    Rejected --> [*]
    Reversed --> [*]
    note right of Verified : Posted. Append-only from here
    note right of Reversed : PROPOSED (LD-5) - derived from a confirmed reversal, the row itself is not edited
```

| From | To | Who | Guard | Status |
|---|---|---|---|---|
| — | Pending | Gateway | Valid QR request | ACTUAL |
| Pending | Verified | Ledger (via Gateway) | Signature, exact centavos, not already posted | ACTUAL (S0-2a) |
| — | Verified | Ledger (via Cashier, Evidence) | Cashier provenance / Officer verification | ACTUAL behaviour, not yet through the contract |
| Pending | Failed / Expired | Ledger (via Gateway) | Still Pending | ACTUAL |
| Pending | Cancelled | Ledger (via Student Portal API) | Still Pending; the student owns the payment | ACTUAL in the frozen module; TARGET via `/api/v1` |
| Pending | Rejected | Ledger (via Evidence) | Officer rejects the concern | ACTUAL value; flow owned by SPEC-41 |
| Verified | Reversed | Ledger | Confirmed reversal (§8) | **TARGET** (none exists) |
| any other | — | — | Refused (`INVALID_STATE`, 409) and audited | TARGET |

## 7. Allocation (TARGET)

### 7.1 Modes

| Mode | When | Items covered | Amount rule | Order inside the items |
|---|---|---|---|---|
| `ENROLLMENT_PRIORITY` | **Cashier only**, during enrollment (L-9) | Enrollment items of the enrollment billing; **tuition excluded** | ≥ ₱1,000, or exactly the remaining enrollment balance if that is lower; never above it | FS-05: Fee Group priority, then breakdown order (from the billing snapshot) |
| `SELECTED_ITEMS` (new; **merges** `SPECIFIC_ITEM`, `CATEGORY_PRIORITY`, and `GENERAL_PRIORITY`, see §7.1.1) | After enrollment: Cashier, online, and verified bank-transfer concerns (L-11, LD-3). Cashier credit after enrollment is added to the same selection; anything above the selection is returned as change (L-10) | What the payer chose, in one of three ways (§7.1.1). **Tuition excess allowed** (FS-09 rules 12, 14). Items from more than one term in one payment are allowed (LD-1) | **Online: exactly** the outstanding balance of the selection (L-12). **Cashier and concern:** any amount above zero and not above that balance (PAY-2) | Oldest term first (LD-1), then FS-05 Fee Group priority, then breakdown order |
| `GENERAL_PRIORITY` | **Not deleted; becomes the "all outstanding items" selection** of `SELECTED_ITEMS` (LD-2, APPROVED) | — | — | — |
| `CATEGORY_PRIORITY` | **Not deleted; becomes the "whole Fee Group" selection** of `SELECTED_ITEMS`. A group replaces the old category because categories are now fixed (Academic, Non-Academic) and groups such as Miscellaneous are what students pay for (LD-2, APPROVED) | — | — | — |

#### 7.1.1 The three ways to select (LD-2, APPROVED 2026-11-19)

| Selection | Example | Replaces | Order inside the selection |
|---|---|---|---|
| **Specific items** | "Library fee and RFID only" | `SPECIFIC_ITEM` (which allowed one item; now several) | Oldest term first, then FS-05 order |
| **Whole Fee Group** | "Miscellaneous" | `CATEGORY_PRIORITY` (now by Fee Group, not category) | Oldest term first, then breakdown order inside the group |
| **All outstanding items** | "Apply it to my balance" | `GENERAL_PRIORITY` | Oldest term first, then Fee Group priority, then breakdown order |

The selection is stored with the payment, so history shows what the payer asked for. Legacy payments keep their stored mode unchanged.

**Bank-transfer concerns (LD-3, APPROVED 2026-11-19):** the student's submission already says what is being paid, a Fee Group such as Miscellaneous or a specific fee. That becomes the concern's selection. The Accounting Officer verifies the amount; it may not exceed the selection's outstanding balance. Enrollment payments stay at the Cashier only (FS-09 rule 11).

Common rules for every mode:
- Allocation runs in the same transaction as the posting. A payment is never left partly allocated: allocated sum = payment amount (ACTUAL check).
- An item's allocation never exceeds its outstanding amount. The payment never exceeds the scope's total (ACTUAL check, in centavos).
- Billing items on Closed or Archived terms can be allocated to (L-16). The original billing is not edited.
- The order uses the **snapshot** stored on the billing item (FS-T12), never the live catalogue.

### 7.2 How allocation is decided (TARGET)

```mermaid
flowchart TD
    A["Payment received<br/>(cashier, online, or verified bank transfer)"] --> B{"Cashier AND student<br/>still at the enrollment<br/>Payment step?"}
    B -- yes --> E["Mode: ENROLLMENT PRIORITY<br/>scope = enrollment fees of this term<br/>tuition excluded"]
    B -- no --> S["Mode: SELECTED ITEMS<br/>the payer chooses what to pay"]
    S --> S1{"How was it chosen?"}
    S1 -- "specific fees" --> P1["Scope = those fees"]
    S1 -- "a whole Fee Group" --> P2["Scope = unpaid fees of that group"]
    S1 -- "all my balance" --> P3["Scope = every unpaid fee"]
    E --> O["Sort the scope<br/>1. oldest term first<br/>2. Fee Group priority<br/>3. breakdown order"]
    P1 --> O
    P2 --> O
    P3 --> O
    O --> C{"Amount check"}
    C -- passes --> F["Fill in order: each fee gets<br/>min(money left, fee balance)"]
    C -- fails --> X["Refused, nothing saved"]
    F --> G["Save in ONE transaction<br/>payment, mode, selection, allocations, receipt number"]
```

Steps:
1. **Choose the mode.** Cashier + student still at the enrollment Payment step → enrollment priority. Everything else → selected items (§7.1.1).
2. **Build the scope.** The unpaid fees covered by the mode or the selection, taken from the billing **snapshot** (never the live Fee Setup).
3. **Sort.** Oldest term first → Fee Group priority → breakdown order.
4. **Check the amount.** Online: exactly the scope total. Cashier or concern: above zero and not above the scope total. Enrollment: at least ₱1,000, or exactly the remaining enrollment balance if that is lower.
5. **Fill in order.** Each fee gets the smaller of the money left and its balance; the last fee may be partly paid.
6. **Save once.** Payment, mode, selection, allocations, and receipt number in one database transaction. Any failure saves nothing.

The payment stores **what was asked** (mode and selection); the allocations store **where the money went**. The Payment History & Ledger page shows both (§9).

### 7.3 Cashier summary (TARGET)

| Situation | Mode | Who chooses the fees | Minimum | Maximum |
|---|---|---|---|---|
| Student still at the enrollment Payment step | Enrollment priority | Nobody; the system follows the priority order. Tuition excluded | ₱1,000, or the exact remaining enrollment balance if lower (PAY-1) | Total of the enrollment fees |
| Student officially enrolled | Selected items | The student: specific fees, a whole Fee Group, or all outstanding | Any amount above ₱0 (PAY-2) | Total of the selected fees |

**Excess cash (L-10, LD-7).** Asked only when the cash handed over is more than the student wants to pay. The student chooses:
- **Change:** the excess is returned.
- **Credit:** the excess is added to the accepted amount **in the same transaction**.
  - During enrollment it **continues the enrollment priority** (Miscellaneous first). There is no separate choice of fees.
  - If every enrollment fee is already paid and money is still left, the rest is returned as change. Credit can never exceed what is owed (FS-09 rule 12).
- Nothing is ever stored as credit.

**One transaction = one payment = one receipt.** The receipt lists one line per fee the payment reached. Enrollment payments and payments on older balances are separate transactions, each with its own receipt, as Bestlink does today.

**Receipt number:** see LD-8 (§12).

**Cashier shifts:** not in scope now (SPEC-02 R-3); to be planned later in SPEC-31.

### 7.4 Examples from real Bestlink invoices (2026-10-30, shared by the owner)

Personal data on the invoices is not reproduced here.

| Invoice | Situation | Accepted | Allocation (in order) | Check |
|---|---|---|---|---|
| A (enrollment) | Down payment ₱1,000; the student chose to **credit** the ₱375 excess | ₱1,375 | Miscellaneous ₱1,125 → School RFID Validation ₱200 → SSC Membership ₱50 | ₱1,375 ✔. The credit continued the enrollment priority (LD-7) |
| B (older balances) | Paying outstanding balances; a separate transaction | ₱4,625 | Miscellaneous ₱1,475 · Student Handbook ₱250 · Digital Upskilling ₱700 · Stageplay College ₱350 · Global Classroom 2026-2027A ₱1,500 · Sportsfest ₱350 | ₱4,625 ✔ |

Observations used by other specs:
- Both documents are **"INVOICE (EXEMPT)"** on a pre-printed, **BIR-registered** series (BIR permit, ATP, serial range). See LD-8 and SPEC-31.
- Each paid fee is printed as its own line, which matches one allocation per fee.
- "Student Handbook ₱250" also appears in the FS-T12 review item about a possible double charge (Accounting to check).

## 8. Reversal of a posted payment (TARGET; nothing exists today)

A reversal undoes the effect of a Verified payment **without editing or deleting it** (L-5).

| ID | Rule |
|---|---|
| RV-1 | Only a **Verified** payment can be reversed, and only once |
| RV-2 | **Officer A** requests the reversal with a mandatory reason category (wrong student, duplicate posting, bounced or recalled transfer, cashier error, other) and a free-text explanation |
| RV-3 | **Officer B, a different user**, confirms or rejects it. The same person can never both request and confirm (L-15; AC-02.11). Officer A may withdraw a request that is still open |
| RV-4 | On confirmation, **in one transaction**: one reversing entry per original allocation (same item, negative amount, linked to the original), the reversal marked Confirmed, the payment shown as Reversed, an audit event, and a `payment.reversed` event |
| RV-5 | The original payment row and its allocations are **never** edited or deleted. "Reversed" is derived from the confirmed reversal (LD-5) |
| RV-6 | Balances go back up by exactly the reversed allocations. If the billing's term is Closed or Archived, the reversal is still allowed; it is a controlled correction, not a reopening (J5 D.2) |
| RV-7 | A reversal is **not** a refund. Money handed back to a student is a refund, handled through the credit ledger (SPEC-21). Reversing a PayMongo payment in the PMS does not refund the student through PayMongo; that is a separate, manual action recorded in SPEC-40 |
| RV-8 | The official receipt of a reversed payment is marked cancelled, never deleted or renumbered (SPEC-31) |
| RV-9 | **Open condition:** Accounting confirms enough Accounting Officers are on duty for RV-3 (SPEC-02 R-2) |

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Requested : Officer A, reason required
    Requested --> Confirmed : Officer B (not A) confirms, entries posted
    Requested --> Rejected : Officer B rejects with reason
    Requested --> Withdrawn : Officer A withdraws
    Confirmed --> [*]
    Rejected --> [*]
    Withdrawn --> [*]
```

## 9. Payment History & Ledger page (read side)

The page where Accounting reads the ledger. It **never changes money**: it shows payments, what was asked, where the money went, and what was reversed.

### 9.1 Who sees what

| Role | Access | Permission | Status |
|---|---|---|---|
| Accounting Admin | View all payments and student ledgers; export | `ledger.view`; export needs an explicit `ledger.export` grant | ACTUAL (SPEC-02 §5.3) |
| Accounting Officer | View all payments and student ledgers; export; **request** a reversal (§9.4 H-4) | `ledger.view`; `ledger.export` (explicit); reversal permission (new) | View and export ACTUAL; reversal TARGET |
| Cashier | The same page in **cashier mode**, titled "My Walk-in Transactions": **own** collections only, own export | `payment.walkin_history` | ACTUAL (SPEC-02 SC-1) |
| MIS Admin | None | — | ACTUAL |
| Student | Own payment history only, through the Student Portal and `/api/v1` | Delegated student identity (SPEC-80, SPEC-90) | TARGET |

### 9.2 What the page does today (ACTUAL)

Verified in `modules/payment/pages/accounting/payment-history-ledger-system.php` and `modules/payment/assets/js/payment-history-ledger.js` on `c8168cb`.

| Part | ACTUAL content |
|---|---|
| Title | "Payment History & Ledger" (cashier mode: "My Walk-in Transactions") |
| Search | Student, OR, or reference |
| Filters | Date range (all, today, this week, this month, this year; Philippine time), payment channel, transaction status |
| Table columns (sortable) | OR / Ref No. · Student Details · Payment Channel · Applied Allocation Amount · Processing Fee · Checkout Total · Status · Reporting Date · Actions (View) |
| Detail panel ("Transaction & Ledger Details") | Payment transaction, payment amount breakdown (cash received, change returned, processing fee, checkout total), **applied allocation breakdown**, official receipt (with "Print receipt"), billing (assessed billing, billing type, academic year, semester or term, course or program), **current student ledger snapshot** (opening balance, discounts, applied to balance), remarks, gateway environment |
| Export | Excel of the filtered rows; disabled with a note when the result is larger than one worksheet allows |
| Error display | `div.alert.alert-danger` banner for a database error (line 212) — **breaks the owner's no-banner rule** |

### 9.3 Reading rules (TARGET)

| ID | Rule |
|---|---|
| HR-1 | **Read-only.** No edit or delete control for payments or allocations anywhere on the page (L-5). The only action that leads to a money change is "Request reversal" (H-4), which goes through §8 |
| HR-2 | Amounts are shown from the stored DECIMAL values as text. The page never recomputes money with floating point (L-1) |
| HR-3 | A reversed payment keeps its original amount and allocations on screen and is labelled **Reversed** (derived, LD-5) |
| HR-4 | Every view of a student ledger and every export is written to the audit log (who, what filter, when) |
| HR-5 | All messages (errors, empty results, confirmations) are pop-up dialogs or one muted line inside the card; **no banners** (owner rule) |

### 9.4 Changes to the page (TARGET)

| ID | Change | Why |
|---|---|---|
| H-1 | Status filter and badge include **Reversed**; the detail panel shows the reversal: reason, who requested, who confirmed, and when | LD-5, §8 |
| H-2 | Detail panel shows **"What was asked"** (mode and selection: enrollment priority, specific fees, a whole Fee Group, or all outstanding) next to **"Where the money went"** (one line per fee and term) | §7.2: the payment stores both |
| H-3 | **Student ledger view**: one student, all terms, oldest first. Per term: charges (from the billing snapshot), adjustments (SPEC-21), payments and their allocations, reversals, and the running balance. The balance is computed from these entries; if it differs from the stored balance, the view shows a muted "Balance check pending" note and the nightly check reports it (LD-4) | J5 D.4; LD-4 |
| H-4 | **"Request reversal"** in the detail panel of a Verified payment, for the Accounting Officer only. Requests waiting for confirmation appear in a "Reversal requests" card on the same page, where **another** Officer confirms or rejects | §8, SPEC-02 R-2 |
| H-5 | New filters: term, allocation mode, and reversed or not | Finding payments by what was asked |
| H-6 | The "OR / Ref No." column shows the **PMS receipt number**, and later the linked school invoice number once Accounting decides (LD-8) | LD-8 |
| H-7 | The database-error banner (line 212) becomes a pop-up dialog with a Retry action | HR-5 |
| H-8 | "Print receipt" in the detail panel is shown only to the Cashier (reprint) and is audited; Accounting Admin and Officer see the receipt read-only | SPEC-02: issuing and reprinting receipts is the Cashier's |
| H-9 | Export follows the active filters and adds the status (including Reversed) and the allocation mode | Same view on screen and in the file |

**UI reference:** a Figma frame for the changed page, the student ledger view, and the reversal-requests card is made before the build task (owner preference).

### 9.5 Acceptance criteria for the page

| ID | Given / When / Then |
|---|---|
| AC-30.21 | **Given** an Accounting Admin or Officer **without** a `ledger.export` grant, **when** they export, **then** 403 and an audit event (AC-02.03) |
| AC-30.22 | **Given** the page in cashier mode, **then** only that cashier's own transactions are listed and exported (AC-02.07) |
| AC-30.23 | **Given** a reversed payment, **then** the list and the detail panel show "Reversed" with the reversal details, and the original amount and allocations are unchanged |
| AC-30.24 | **Given** a student ledger view, **then** each term's balance equals charges + adjustments − allocations + reversals, computed from the entries shown |
| AC-30.25 | **Given** any role, **when** it calls an endpoint that would edit or delete a payment or allocation from this page, **then** no such endpoint exists or it is refused (HR-1) |
| AC-30.26 | **Given** a database error while loading, **then** a pop-up dialog with Retry is shown and no banner is rendered (HR-5) |
| AC-30.27 | **Given** "Request reversal", **when** the user is not an Accounting Officer, **then** the control is not shown and the API refuses the request |

## 10. What other services read and receive

| Contract or event | Consumer | Purpose | Status |
|---|---|---|---|
| `postPayment`, `changePendingStatus` | Gateway, Cashier, Evidence, Student Portal API | §5 | ACTUAL for the Gateway; TARGET for the rest |
| `TermCloseBlockerReader` | Fee Catalogue & Policy (term close) | Pending verifications and unfinished reconciliation block closing (J5.25) | ACTUAL |
| Posted payments read | Evidence & OCR (bank reconciliation, SPEC-42) | Match bank rows to posted payments | PROPOSED |
| Balance and history read (`ar.view`) | Billing, Cashier, Reporting, Student Portal API | Outstanding balances and payment history | TARGET (SPEC-02 R-7) |
| `payment.posted` event | Billing (payment-step check, ENR-5), Notification, Reporting | Something was posted | PROPOSED (outbox deferred to S0-5) |
| `payment.reversed` event | Billing, Notification, Reporting | A posting was undone | PROPOSED |

## 11. Acceptance criteria

| ID | Given / When / Then |
|---|---|
| AC-30.01 | **Given** a posting command, **when** it is replayed with the same key and body, **then** the first result is returned and nothing new is written |
| AC-30.02 | **Given** the same key with a different amount or student, **then** 409 `IDEMPOTENCY_CONFLICT` and nothing is written |
| AC-30.03 | **Given** two identical postings at the same time, **then** exactly one posts (race test, as in S0-2a 20/20) |
| AC-30.04 | **Given** a PayMongo charge 1 centavo below or above the attempt, **then** nothing is posted (S0-2a test kept) |
| AC-30.05 | **Given** any posting, **then** the sum of its allocations equals the payment amount exactly, in centavos |
| AC-30.06 | **Given** an amount sent as a float anywhere on a posting path, **then** it is rejected (`TypeError` or 422), never rounded |
| AC-30.07 | **Given** an online payment, **when** the amount differs from the exact sum of the selected items' outstanding balances, **then** it is refused before a QR is created (L-12) |
| AC-30.08 | **Given** an online payment, **when** the mode is `ENROLLMENT_PRIORITY`, **then** it is refused (L-11) |
| AC-30.09 | **Given** an enrollment payment at the cashier below ₱1,000, **when** the remaining enrollment balance is ₱1,000 or more, **then** it is refused; **when** the remaining balance is lower, **then** only the exact remaining balance is accepted (L-9) |
| AC-30.10 | **Given** enrollment priority, **then** no amount is allocated to tuition (L-9). **Superseded by TU-1 (2026-12-03):** schedule tuition receives money in Fee Group priority order; legacy category-1 tuition still receives none (TU-2) |
| AC-30.11 | **Given** selected items across two terms, **then** the older term's items are paid first (L-8) |
| AC-30.12 | **Given** a Verified payment, **when** any code path tries to UPDATE its amount, student, billing, or allocations, or DELETE it, **then** it is refused |
| AC-30.13 | **Given** a reversal requested by Officer A, **when** Officer A tries to confirm it, **then** it is refused; **when** Officer B confirms it, **then** reversing entries equal and opposite to every original allocation are posted in one transaction |
| AC-30.14 | **Given** a confirmed reversal, **then** the item balances rise by exactly the reversed amounts and the original rows are unchanged |
| AC-30.15 | **Given** a posted payment, **when** the email or notification step fails, **then** the payment stays posted (L-18) |
| AC-30.16 | **Given** a payment on a Closed term's billing, **then** posting and allocation succeed and the billing row is unchanged (L-16) |
| AC-30.17 | **Given** any status change outside §6, **then** 409 `INVALID_STATE` and an audit event |
| AC-30.18 | **Given** a "whole Fee Group" selection, **then** only that group's items are paid, oldest term first, then in breakdown order |
| AC-30.19 | **Given** a verified bank-transfer concern, **then** its allocation uses the selection the student indicated, and an amount above that selection's outstanding balance is refused |
| AC-30.20 | **Given** the nightly balance check, **when** a stored balance differs from the balance recomputed from allocations and reversals, **then** it is reported (never silently corrected) |

## 12. Decisions needed

| ID | Question | Options | Recommendation (PROPOSED) |
|---|---|---|---|
| LD-1 | One payment for items in more than one term? | — | **APPROVED 2026-11-19: A.** `SELECTED_ITEMS` may span terms (oldest first). Enrollment priority stays inside the enrollment billing. Needs a schema change: its own migration task |
| LD-2 | What happens to `GENERAL_PRIORITY` and `CATEGORY_PRIORITY`? | Owner asked why they would be removed (2026-11-19) | **APPROVED 2026-11-19: modify, not retire.** Both become selection types of `SELECTED_ITEMS` (§7.1.1): specific fees, a whole Fee Group, all outstanding. No capability is lost |
| LD-3 | How is a verified bank-transfer concern allocated? | — | **APPROVED 2026-11-19:** by what the student indicated on the concern (a Fee Group or specific fees), as a `SELECTED_ITEMS` selection. Enrollment payments remain Cashier only |
| LD-4 | Stored or derived balances? | — | **APPROVED 2026-11-19: A.** Keep the stored columns as a cache; add a nightly check that recomputes balances from allocations and reports any difference. Derive on read when Billing and Ledger split |
| LD-5 | How is "Reversed" shown? | — | **APPROVED 2026-11-19: A.** Derived from a confirmed reversal; the payment row stays Verified and is never edited |
| LD-6 | Rename SPEC-30 to "Payment History and Ledger" and add the history-page section | — | **APPROVED 2026-11-19: yes.** Title changed; §9 added (access, ACTUAL page, reading rules, changes H-1 to H-9, AC-30.21 to AC-30.27) |
| LD-7 | Where does cashier credit go during enrollment? | Continue enrollment priority / let the student pick (for example tuition excess) | **APPROVED 2026-11-19: continue the enrollment priority, Miscellaneous first.** At enrollment the fees are Miscellaneous; other fees appear only once the term is running. Confirmed by a real invoice (§7.4) |
| LD-8 | Receipt numbering | Use the school's BIR-registered invoice series / PMS own numbering | **APPROVED 2026-11-19: the PMS creates its own numbering**, because Accounting has not provided the series. **Caveat, open with Accounting:** Bestlink issues BIR-registered pre-printed invoices ("INVOICE (EXEMPT)", ATP, serial range). A PMS-generated number that is not BIR-registered may not be a valid invoice, so it is recorded as the **PMS receipt number** and must be linkable to the school's invoice number. Final format and BIR compliance belong to SPEC-31, with Accounting |

## 13. Traceability

| Item | Link |
|---|---|
| Parent specs | SPEC-00 rev 5 (§9 flows F-2 to F-7); SPEC-02 rev 4 (R-2, AC-02.11) |
| Decisions used | FS-05; FS-09 rules 10–15; J5 D.2, D.4, J5.25; S0-2a owner decisions (key, exact centavos); ADR-001; SDD-00 C-1; SPEC-00 B-2 |
| BPA requirements | ALLOC-1 to ALLOC-5, PAY-1 to PAY-8 (as corrected by SPEC-00 B-1, B-2), SET-5 to SET-7, REV-1 to REV-4, CR (credit: SPEC-21) |
| Build tasks this unblocks | S0-2b (cashier onto the contract), S0-2c (concern onto the contract), S0-2d and S0-2e (Gateway QR creation, Student Portal writers), FS-T14 (snapshot order), FS-T15 (online tuition), reversal build (new) |
| Tests | NOT TESTED (documentation). AC-30.01 to AC-30.17 extend the existing S0-2a contract test (71 checks) and the allocation regression |

## 14. Revision history

| Revision | Date | Change |
|---|---|---|
| 4 | 2026-11-19 | **Approved by the owner.** LD-6: renamed "Payment History and Ledger"; new §9 for the Payment History & Ledger page (ACTUAL page verified on `c8168cb`; TARGET changes H-1 to H-9; AC-30.21 to AC-30.27). Sections 9–13 renumbered 10–14 |
| 3 | 2026-11-19 | LD-2 approved (selection types). §7.2 to-be allocation flow (diagram); §7.3 cashier summary; §7.4 examples from two real invoices. LD-7 (credit continues enrollment priority) and LD-8 (own numbering, BIR caveat) approved; LD-6 recorded as pending. Old worked example replaced |
| 2 | 2026-11-19 | Owner answers: LD-1 A, LD-3 (concern allocated by what the student indicated), LD-4 A, LD-5 A. LD-2 redesigned after owner question: legacy modes become selection types of `SELECTED_ITEMS` (§7.1.1), pending OK. AC-30.18 to AC-30.20 added |
| 1 | 2026-11-19 | First draft (SDD-T03) |
