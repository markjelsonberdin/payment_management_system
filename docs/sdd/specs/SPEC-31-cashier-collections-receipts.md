# SPEC-31 — Cashier Collections and Receipts

| Field | Value |
|---|---|
| Spec ID | SPEC-31 |
| Status | **APPROVED** by the project owner on 2026-11-20, revision 3. Open condition with Accounting: BIR treatment of the printed receipt (SPEC-30 LD-8, RC-7) |
| Owning service | Collections & Cashier (receipts merged in, SPEC-00 C-2). Posting and allocation stay with Payment & Ledger (SPEC-30) |
| Revision | 3 — 2026-11-20 |
| Task | SDD-T06 (documentation only; no code, schema, or database changed) |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. Unchanged |
| Sources read | `rebuild/future-payment-system` @ `c8168cb`: `CashierWalkInPaymentService.php`, `OfficialReceiptService.php`, `CashSaleService.php` (receipt use only), `pages/cashier/print-receipt.php`, `pages/cashier/payment-collection-portal.php`, migrations `cashier-payment-idempotency-migration.sql`, `add_cashier_receipt_print_tracking.sql`, `cashier-transaction-migration.sql` and its schema-impact note, `phase5b-cashier-fail-closed-contract.md`; `03-tests/D-1b_CASHIER_OR_RACE_REPORT.md`; BPA `docs/bpa/README.md` @ `3404bd6` (PAY-1 to PAY-8, REC-3); SPEC-00 rev 5, SPEC-02 rev 4 (R-3, R-5, §6), SPEC-20 rev 5 (§10 Cashier pop-up), SPEC-21 rev 5 (A-11, CR-a), SPEC-30 rev 4 (L-9, L-10, §7.3, §8 RV-8, LD-7, LD-8) |

---

## 1. Purpose and scope

SPEC-31 defines what happens at the Cashier counter: taking a walk-in payment on a student's billing, issuing and printing the receipt, reprinting it, what the Cashier sees, and how the Cashier's day is checked.

**In scope:**
- Walk-in fee payment at the counter (the screen and its checks; the posting and allocation rules themselves are SPEC-30).
- The receipt: number, content, printing, reprint, and "cancelled" when its payment is reversed.
- The Cashier's own history, dashboard, and end of day.
- Shifts (deferred by SPEC-02 R-3; decided here, CS-3).

**Out of scope, owned elsewhere:**
- Allocation modes, minimums, excess cash as change or credit: SPEC-30 §7 (this spec only puts them on the screen).
- Payment reversal (including a Cashier's own mistake): SPEC-30 §8.
- Using a student's stored credit at the counter: SPEC-21 §7.2 (the Cashier can use it on the student's request; refunds are never at the counter, SPEC-21 RF-4).
- School-item sales: SPEC-32. They share the receipt number series (§5).
- Online and bank-transfer payments: SPEC-40 and SPEC-41 (their receipts: CS-1).

## 2. Rules that bind this spec (APPROVED)

| ID | Rule | Source |
|---|---|---|
| K-1 | **Only the Cashier collects money.** The Accounting Officer, Accounting Admin, and MIS Admin never take payments | SPEC-02 R-5; `payment.collection` Cashier-only |
| K-2 | The Cashier sees and acts on **own transactions only** (history, dashboard, exports, reprints) | SPEC-02 §6, SC-1 |
| K-3 | **No full shifts.** The Cashier closes the day with a cash count instead ("Close my day", §6) | SPEC-02 R-3; **CS-3, APPROVED 2026-11-20** |
| K-4 | Enrollment payment: enrollment priority, tuition excluded, at least ₱1,000 or the exact remaining enrollment balance if lower. After enrollment: the student picks the fees, any amount above ₱0 | SPEC-30 L-9, §7.3; BPA PAY-1, PAY-2 (PAY-8 answered by L-9) |
| K-5 | Excess cash: asked only when the cash handed over is more than the student wants to pay. **Change** is returned, or **credit** is added to the same payment (enrollment priority continues during enrollment). Nothing is stored | SPEC-30 L-10, LD-7; FS-09 rule 12 |
| K-6 | **One transaction = one payment = one receipt.** The receipt lists one line per fee the payment reached | SPEC-30 §7.3 |
| K-7 | The PMS uses **its own receipt numbering**. Open with Accounting: Bestlink's BIR-registered pre-printed "INVOICE (EXEMPT)" series | SPEC-30 LD-8 |
| K-8 | A receipt is **never edited, deleted, or renumbered**. When its payment is reversed, it is marked **Cancelled** | SPEC-30 RV-8; BPA REC-3 |
| K-9 | Not billed yet: the Cashier sees a pop-up, "Not billed yet. Please ask Accounting." The Cashier cannot create billing | SPEC-20 §10, AC-20.20 |
| K-10 | A payment is posted **exactly once**; a resubmitted form returns the first receipt | Project invariant 3; SPEC-30 |
| K-11 | Money in integer centavos or exact DECIMAL, never float | Project invariant 1 |
| K-12 | No banners. Results and errors are icon pop-ups; database or PHP text is never shown | Owner UI rule; D-1b `PaymentSafeError` |
| K-13 | **Every Verified payment gets one receipt from the same series:** walk-in, online (PayMongo), and verified bank transfers | **CS-1, APPROVED 2026-11-20** |
| K-14 | **Two forms of the same receipt:** walk-in payments get a **printed (hard copy)** receipt at the counter plus a digital copy; online and bank-transfer payments get a **digital** receipt the student can download and print. The printed layout follows Bestlink's existing invoice (§5.1) | **CS-6, APPROVED 2026-11-20** |
| K-15 | **The Cashier never voids.** A Cashier mistake is corrected by the Officer payment reversal (two Officers, reason "Cashier error") | **CS-4, APPROVED 2026-11-20**; SPEC-30 §8 |
| K-16 | **Cash only at the counter** | **CS-5, APPROVED 2026-11-20** (ACTUAL) |
| K-17 | **School fees and school items never share a receipt.** Paying fees and buying an item in one visit gives two receipts | **CS-7, APPROVED 2026-11-20**; SPEC-32 |

## 3. What exists today (ACTUAL)

| Area | ACTUAL | Evidence |
|---|---|---|
| Walk-in posting | `CashierWalkInPaymentService::post()`: one transaction; lock order **OR sequence → idempotency claim → billing and all items → validation → OR used → payment insert → allocation**. Any failure rolls back everything, including the OR number | `CashierWalkInPaymentService.php`; D-1b report |
| Payment channel | **Cash only.** The channel is fixed to `Cash`; channel and OR data from the browser are ignored | `CashierWalkInPaymentService.php:56` |
| Idempotency | `cashier_payment_idempotency`: unique (cashier, 64-hex key) plus a request fingerprint. A replay with the same details returns the first payment and uses no OR number; different details with the same key are refused | idempotency migration; service lines 92–111 |
| Receipt number | `OfficialReceiptService`: one row per calendar year in `official_receipt_sequences`; format **`OR-YYYY-NNNNNN`** (for example `OR-2026-000042`). Taken **inside** the posting transaction, so it is unique and **gapless**. Shared by walk-in payments and school-item sales | `OfficialReceiptService.php`; D-1b race test: 40 numbers, unique and gapless |
| Which payments get a receipt | **Cashier payments and school-item sales only.** Online (PayMongo) and verified bank-transfer payments get **no** receipt number, only their provider or bank reference | repo search: only `CashierWalkInPaymentService` and `CashSaleService` call `consume()` |
| Receipt document | `pages/cashier/print-receipt.php`: A4 page, "Print Student Copy". The code calls it an "internal physical cashier payment receipt (**not a BIR invoice**)" | `print-receipt.php:2` |
| Reprints | Every render is logged in `cashier_receipt_print_events`; renders after the first are logged and audited as reprints | `add_cashier_receipt_print_tracking.sql`; `print-receipt.php:49–57` |
| Allocation modes | Still the four legacy values `GENERAL_PRIORITY`, `ENROLLMENT_PRIORITY`, `CATEGORY_PRIORITY`, `SPECIFIC_ITEM` | `CashierWalkInPaymentService.php:71` |
| Money | Amounts are parsed with a strict 2-decimal pattern, then handled as **float** (`(float) $raw`, `round(... , 2)`) | service lines 133, 172–179 |
| Excess cash | The excess is returned as change; there is **no credit choice** | BPA PAY-7; `change_amount` |
| Shifts, day close, cash count | **None** | SPEC-02 R-3 |
| Errors | Pop-up with a safe message; "Someone else is saving at the same time. Nothing was saved." for lock conflicts | D-1b §2 |
| `cashier_transactions` (C4) | A designed "checkout" header that can join a fee payment and a school sale under one OR, with refund slips for sales. Its preflight **fails on purpose** (catalogue foundation missing); not applied | `cashier-transaction-schema-impact.md` |

### 3.1 Gaps

| Gap | Rule | Fixed by |
|---|---|---|
| G-31.1 Float in walk-in amounts and change | K-11 | Build: centavos end to end |
| G-31.2 Four legacy allocation modes on the screen | SPEC-30 LD-2 | Build: the two modes and three selection types of SPEC-30 §7 |
| G-31.3 No credit choice for excess cash | K-5 | Build: change-or-credit dialog (BPA PAY-7) |
| G-31.4 Online and bank-transfer payments have no receipt | K-13, K-14 | Build: issue the number when the payment is posted as Verified; digital receipt in the Student Portal |
| G-31.5 No end-of-day check of the cash drawer | K-3 | Build: "Close my day" (§6) |
| G-31.6 C4 "one OR for fee payment plus school sale" contradicts K-6 and K-17 | K-17 | The C4 combined checkout stays unapplied |

## 4. Walk-in payment (TARGET)

```mermaid
sequenceDiagram
    autonumber
    actor C as Cashier
    participant UI as Collection screen
    participant CS as Collections & Cashier
    participant L as Payment & Ledger
    C->>UI: search the student
    UI->>CS: student, term billing, balance, credit balance
    alt not billed yet
        CS-->>UI: pop-up "Not billed yet. Please ask Accounting."
    else billed
        C->>UI: amount (at least ₱1,000 at enrollment, or the chosen fees later) and cash handed over
        opt cash is more than the amount
            UI-->>C: pop-up: change or credit?
        end
        C->>UI: confirm
        UI->>CS: post (idempotency key)
        CS->>L: one transaction: receipt number, payment, allocation
        L-->>CS: posted (or the first result, if replayed)
        CS-->>UI: receipt number, lines, change
        UI-->>C: print the receipt
    end
```

| ID | Rule |
|---|---|
| WK-1 | The screen shows the student's billing for the term, outstanding per fee, the credit balance (SPEC-21), and whether the student is still at the enrollment Payment step (which decides the mode, K-4) |
| WK-2 | Enrollment: the Cashier enters only the amount; the system allocates by enrollment priority. After enrollment: the Cashier ticks what the student wants to pay (specific fees, a whole Fee Group, or all outstanding) |
| WK-3 | Cash handed over is entered separately. If it is more than the amount, a pop-up asks **change or credit** (K-5). Change is shown in large figures on the result pop-up |
| WK-4 | **Use credit** (SPEC-21 CR-a): on the student's request, the Cashier can pay with the student's stored credit, alone or together with cash. A credit use is not cash and appears separately on the receipt and in the day's totals |
| WK-5 | One confirm = one posting = one receipt (K-6). The confirm button is disabled while saving; a second click or a refresh never posts twice (K-10) |
| WK-6 | Errors: pop-up with a safe message (K-12). Lock conflicts show "Someone else is saving at the same time. Nothing was saved. Please try again." |
| WK-7 | Payment channel at the counter: **cash only** (K-16) |

## 5. Receipts (TARGET)

| ID | Rule |
|---|---|
| RC-1 | **Number:** taken inside the posting transaction from the PMS series (K-7), unique and gapless (ACTUAL D-1b). Format **`OR-YYYY-NNNNNN`**, reset every calendar year (CS-2, APPROVED; ACTUAL) |
| RC-2 | **One series for every receipt:** walk-in payments, online and bank-transfer payments (K-13), and school-item sales (separate receipts, K-17) |
| RC-3 | **Content:** school name, receipt number, date and time, student number and name, term, each fee reached and its amount (from the billing snapshot), total paid, cash received, change, credit used (if any), Cashier name, and a payment reference. No banner text, no internal IDs |
| RC-4 | **Walk-in:** printed right after posting ("Print Student Copy") on the §5.1 layout; the same receipt is also available as a digital copy. **Online and bank transfer:** a digital receipt (PDF) is created when the payment is posted, shown in the Student Portal and emailed; the student can print it. An email failure never affects the payment or the receipt (Project rule 13) |
| RC-5 | **Reprint:** the Cashier who issued it can reprint it; the printout is marked **"REPRINT"** and every reprint is logged (ACTUAL tracking). Accounting Admin and Officer can view it, not reprint (SPEC-02) |
| RC-6 | **Cancelled:** when the payment is reversed (SPEC-30 §8), the receipt shows **CANCELLED** with the reversal date and reason category, on screen and on any later printout. The number is never reused (K-8) |
| RC-7 | **BIR caution (open with Accounting, LD-8):** the PMS receipt copies the **layout** of Bestlink's invoice, not its registration. Until Accounting confirms the PMS series is BIR-registered, the printout carries **no** BIR permit, ATP, serial range, or "INVOICE (EXEMPT)" title; it is titled **"PAYMENT RECEIPT"**. Accounting can switch the title and add the registration details later without changing any number |

### 5.1 Printed receipt layout (follows Bestlink's existing invoice)

| Part | Content |
|---|---|
| Header | School logo, name, and address; title "PAYMENT RECEIPT" (RC-7); receipt number and date |
| Received from | Student number, student name, program and year level, term |
| Lines | One line per fee reached: fee name (from the billing snapshot) and amount. School-item receipts list items, quantity, price (SPEC-32) |
| Totals | Total paid; for walk-in also cash received and change; credit used, if any |
| Footer | Received by (Cashier name, or "Online: PayMongo" / "Bank transfer: verified by Accounting"), payment reference, "Student copy"; **REPRINT** or **CANCELLED** mark when it applies |
| Size | A4 portrait (ACTUAL). The Figma frame decides the final look before the build |

The digital receipt has the same content and the same number. Online and bank-transfer receipts have no cash received or change.

### 5.2 Receipt states

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Issued : payment posted
    Issued --> Issued : reprinted (marked REPRINT, logged)
    Issued --> Cancelled : payment reversed (SPEC-30 §8)
    Cancelled --> Cancelled : reprinted (shows CANCELLED)
```

## 6. Cashier's own views and the end of day

| ID | Rule |
|---|---|
| DY-1 | **Dashboard and history:** own transactions only (K-2): today's count and total, cash vs credit used, recent receipts, reprints, cancelled receipts |
| DY-2 | **Export:** own history only (ACTUAL `export-cashier-history.php`) |
| DY-3 | **Close my day** (CS-3): at the end of the day the Cashier enters the cash counted (without the starting change fund). The PMS shows the expected cash (cash payments and school-item sales posted that day by this Cashier; credit uses are not cash) and the difference, **over** or **short**. The Cashier adds a note if there is a difference and closes |
| DY-4 | After closing, that Cashier cannot post again the same day (pop-up "Your day is closed"). A closed day is never reopened; a later correction is a payment reversal (K-15) |
| DY-5 | An **Accounting Officer** (never the same person) acknowledges each closed day, with a remark. Unacknowledged days and differences show on the Accounting dashboards |
| DY-6 | A day the Cashier forgot to close is listed as "not closed" for the Accounting Officer the next day; the Cashier closes it before posting again |

## 7. Contracts and events

| Contract or event | Direction | Counterpart | Status |
|---|---|---|---|
| Post a walk-in payment (idempotency key) | Out | Payment & Ledger | ACTUAL in-process (`CashierWalkInPaymentService`); TARGET as a Ledger contract (SPEC-30) |
| Student billing, balance, credit balance read (`ar.view`) | In | Billing, Payment & Ledger | TARGET (SPEC-02 R-7) |
| `payment.posted` | Out (via Ledger) | Billing (payment step complete), Notification (receipt email), Reporting | PROPOSED (SPEC-30 §10) |
| `payment.reversed` | In | Payment & Ledger | PROPOSED; marks the receipt Cancelled (RC-6) |

## 8. Acceptance criteria

| ID | Given / When / Then |
|---|---|
| AC-31.01 | **Given** an Accounting Officer, Accounting Admin, or MIS Admin, **when** they call the walk-in posting endpoint, **then** it is denied |
| AC-31.02 | **Given** a student not yet billed for the term, **when** the Cashier opens them, **then** a pop-up says "Not billed yet. Please ask Accounting." and no payment can be posted |
| AC-31.03 | **Given** the same form submitted twice, **then** one payment and one receipt number exist, and the second submission shows the first receipt |
| AC-31.04 | **Given** two Cashiers posting at the same moment, **then** both get different, consecutive receipt numbers and the series has no gap (extends the D-1b race test) |
| AC-31.05 | **Given** a posting that fails after the number was locked, **then** no number is used and the next posting gets the next number |
| AC-31.06 | **Given** ₱2,000.00 handed over for a ₱1,625.00 payment, **when** the student picks change, **then** change is ₱375.00; **when** the student picks credit, **then** ₱2,000.00 is posted and allocated (enrollment priority during enrollment), all in centavos |
| AC-31.07 | **Given** an enrollment payment below ₱1,000.00 while the remaining enrollment balance is ₱1,000.00 or more, **then** it is refused (SPEC-30 AC-30.09) |
| AC-31.08 | **Given** a posted payment, **then** its receipt lists one line per fee reached, and the lines add up to the total paid |
| AC-31.09 | **Given** a reprint, **then** it is marked REPRINT and a print event is logged |
| AC-31.10 | **Given** a reversed payment, **then** its receipt shows CANCELLED everywhere and its number is never issued again |
| AC-31.11 | **Given** Cashier A, **when** they open Cashier B's history, export, or receipt reprint, **then** it is denied |
| AC-31.12 | **Given** any posting error, **then** the Cashier sees an icon pop-up with a safe message and never SQL, driver, or PHP text |
| AC-31.13 | **Given** any amount on the walk-in path, **then** it is handled in centavos or DECIMAL text, never float |
| AC-31.14 | **Given** a credit use at the counter, **then** it is shown separately from cash on the receipt and in the day's totals |
| AC-31.15 | **Given** a PayMongo payment or a verified bank transfer, **when** it is posted, **then** it gets the next number from the same series and a digital receipt the student can download |
| AC-31.16 | **Given** an email failure after an online payment, **then** the payment and its receipt stay committed and the receipt is still in the Student Portal |
| AC-31.17 | **Given** a Cashier, **when** they try to void or reverse a payment, **then** it is denied |
| AC-31.18 | **Given** a student who pays fees and buys a school item in one visit, **then** two receipts with two numbers are issued |
| AC-31.19 | **Given** cash payments of ₱3,000.00 and school-item sales of ₱450.00 today, **when** the Cashier counts ₱3,400.00, **then** "Close my day" records a shortage of ₱50.00; after closing, the Cashier cannot post again that day |
| AC-31.20 | **Given** a closed day, **when** the Accounting Officer acknowledges it, **then** the acknowledgement is recorded with the Officer and a remark; the Cashier who closed it cannot acknowledge it |
| AC-31.21 | **Given** the PMS series is not confirmed as BIR-registered, **then** the printout is titled "PAYMENT RECEIPT" and carries no BIR permit, ATP, or serial range |

## 9. Decisions needed

| ID | Question | Options | Recommendation (PROPOSED) |
|---|---|---|---|
| CS-1 | Should online (PayMongo) and verified bank-transfer payments also get a PMS receipt number? | Same series / separate series / no receipt | **APPROVED 2026-11-20: same series for every Verified payment** (K-13) |
| CS-2 | Receipt number format and reset | Keep ACTUAL / per AY / never reset | **APPROVED 2026-11-20: keep `OR-YYYY-NNNNNN`, yearly reset** (RC-1) |
| CS-3 | How is the Cashier's cash checked at the end of the day? | Nothing / "Close my day" / full shifts | **APPROVED 2026-11-20: "Close my day"**, no full shifts (§6, DY-3 to DY-6) |
| CS-4 | Can a Cashier void their own mistake? | Cashier void / Officer reversal | **APPROVED 2026-11-20: no Cashier void**; Officer reversal with reason "Cashier error" (K-15) |
| CS-5 | Payment methods at the counter | Cash only / more | **APPROVED 2026-11-20: cash only** (K-16) |
| CS-6 | What receipt does the student get? | Pre-printed BIR invoice / PMS receipt / both | **APPROVED 2026-11-20: the PMS makes its own receipt, printed (hard copy) for walk-in and digital for online and bank transfer, with a layout like Bestlink's invoice** (K-14, §5.1). BIR registration stays open with Accounting (RC-7) |
| CS-7 | Fees and a school item in one visit: one receipt or two? | Two / one combined | **APPROVED 2026-11-20: two receipts** (K-17) |

## 10. Traceability

| Item | Link |
|---|---|
| Parent specs | SPEC-00 rev 5 (C-2 Receipt merged into Cashier); SPEC-02 rev 4 (R-3, R-5, §6); SPEC-20 rev 5 (§10); SPEC-21 rev 5 (A-11, CR-a, RF-4); SPEC-30 rev 4 (L-9, L-10, §7, §8, LD-7, LD-8, H-6) |
| BPA requirements | PAY-1 to PAY-8 (PAY-7 = G-31.3; PAY-8 answered by SPEC-30 L-9), REC-3 |
| Evidence | D-1b race report (40 numbers unique and gapless; suite PASS 10/10 on MariaDB 11.8.8) |
| Build tasks (to plan) | Centavos on the walk-in path; SPEC-30 modes on the screen; change-or-credit dialog; use credit at the counter; Cancelled receipt display; REPRINT mark; CS-1, CS-3, CS-6 outcomes; Figma frames |
| Tests | NOT TESTED (documentation). AC-31.01 to AC-31.21 |

## 11. Revision history

| Revision | Date | Change |
|---|---|---|
| 3 | 2026-11-20 | **APPROVED** by the owner, who confirmed the reading of CS-6: the PMS creates the receipt (printed for walk-in, digital for online and bank transfer) |
| 2 | 2026-11-20 | Owner answers CS-1 to CS-7: one series for every Verified payment; keep the yearly format; "Close my day" instead of shifts; no Cashier void; cash only; PMS receipt printed for walk-in and digital for online, laid out like Bestlink's invoice (§5.1, BIR caution RC-7); fees and school items on separate receipts. AC-31.15 to AC-31.21. Status READY FOR APPROVAL |
| 1 | 2026-11-20 | First draft (SDD-T06) |
