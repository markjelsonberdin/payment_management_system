# SPEC-42 — AUB Bank Reconciliation

| Field | Value |
|---|---|
| Spec ID | SPEC-42 |
| Status | **APPROVED** by the project owner on 2026-11-24 (revision 9). All decisions BR-1 to BR-7 and Q-1 to Q-5 answered by the owner and the client (2026-11-23/24). Open condition (not a decision): a **redacted AUB sample** for the exact column names (§4 step 1b). Owner assumption (2026-11-24): the Accounting office has several staff, so a second Officer is always available for BR-5 |
| Owning service | Evidence & OCR (SPEC-00 §7, service 7; S-12). Posted payments are read from Payment & Ledger (SPEC-30); concerns are SPEC-41 |
| Revision | 9 — 2026-11-24 |
| Task | SDD-T11 (documentation only; no code, schema, or database changed; no real bank statement used) |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. No real AUB statement or student data is imported before both gates |
| Sources read | `rebuild/future-payment-system` @ `c8168cb`: `modules/payment/includes/bank_recon/BankReconciliationService.php`; `api/accounting/import-bank-statement.php`; `pages/accounting/bank-reconciliation.php`; migrations `update_ocr_bank_reconciliation.sql`, `add_aub_matching_review.sql`, `add_unique_constraint_bank_statement_rows.sql`; `database/migrations/payment_reconciliation_permissions.md`; `includes/PaymentTermCloseBlockerReader.php` (UNFINISHED_RECONCILIATION); `includes/AccountingReportingPageService.php` line 67; `tests/payment-aub-matching-regression.php`; SPEC-00 rev 5 (F-7, S-12), SPEC-02 rev 3 (RB-5, R-2, R-7, §5.4), SPEC-30 rev 4 (§10 contracts), SPEC-41 rev 4 (PC-6, PC-7, PC-7a, §7 timing) |

---

## 1. Purpose and scope

SPEC-42 defines how Accounting brings **AUB bank statement** records into the PMS and matches them to student payments. The bank statement is the school's own proof that money arrived. SPEC-41 requires an AUB match before a bank-transfer concern can be verified (PC-6), so this spec unblocks that Verify.

**In scope:** statement import (format, checks, duplicates); bank row states; matching rows to concerns (SPEC-41) and to posted payments; rows that belong to no concern; what "reconciled" means for term close; roles and separation of duties; screens; acceptance criteria.

**Out of scope, owned elsewhere:**
- The concern itself, OCR, and the Verify decision: SPEC-41.
- Posting and allocation: SPEC-30. A match never posts by itself (SPEC-00 F-7).
- Online QR Ph payments and PayMongo status checks: SPEC-40.
- Reversing a posted payment: SPEC-21 (R-2 option B).

## 2. Rules that already bind this spec (APPROVED)

| ID | Rule | Source |
|---|---|---|
| B-1 | A reconciliation match is **evidence for Accounting review, not a payment**. It never posts, verifies, or allocates by itself | SPEC-00 F-7 and glossary |
| B-2 | A bank-transfer concern can be verified **only** with a matched AUB statement row | SPEC-41 PC-6 |
| B-3 | Bank-transfer channels are **AUB HelloMoney Pay Bills** and **AUB branch walk-in** only; other banks and e-wallets pay online by QR Ph (SPEC-40) | SPEC-41 PC-7 (rev 6), BR-7 |
| B-4 | AUB emails the day's payments **every business day** by the end of the bank's day (around 5 PM), and never more than 7 days apart. The payment then shows in the school's records **2–3 business days** later. A student usually waits 2–3 business days, and at most about 7 days | SPEC-41 §7 (owner, 2026-11-23); client Q-1 (2026-11-24) |
| B-5 | One bank row matches **at most one** payment | SPEC-41 AC-41.20 |
| B-6 | Reconciliation is Accounting Officer work: `payment.reconciliation.view/import/process` | SPEC-02 §5.4; SPEC-00 roles |
| B-7 | **Accounting Admin approves nothing** (RB-5). Where a second person must confirm, it is a second, different Accounting Officer (R-2 option B) | SPEC-02 RB-5, R-2 |
| B-8 | Money is integer centavos or exact DECIMAL; no float | Project invariant 1 |
| B-9 | Messages to the user are pop-up dialogs, never banners | Project preferences |
| B-10 | **Only Accounting Officers** see statement files and rows (ACTUAL: Admin has no view grant) | Client, 2026-11-24 (§11.2 F) |

## 3. What exists today (ACTUAL)

| Area | ACTUAL | Evidence |
|---|---|---|
| Import | Officer uploads a CSV (max 5 MB, `.csv`, MIME checked, CSRF). Only **AUB** is supported | `import-bank-statement.php` |
| CSV shape | Exactly `Date, Time, Reference, Description, Amount` (BOM removed). Any other header rolls the whole import back | `BankReconciliationService::importAUBStatement` |
| Row checks | Invalid date, time, empty reference, or amount ≤ 0 rolls the whole import back. Empty lines skipped | Same |
| Duplicates | Same file (SHA-256) refused. A row with the same reference, date, time, and amount as an earlier AUB row is skipped. Unique index on those four columns | Same; `add_unique_constraint_bank_statement_rows.sql` |
| Storage | `bank_statements` (file name, hash, uploader, status, row count) and `bank_statement_rows` (date, time, reference, description, DECIMAL(10,2) amount, raw row JSON, status `Unmatched/Matched/Ignored`, `matched_concern_id`, `matched_payment_id`, `matched_by`, `matched_at`). The original file is not kept | Migrations |
| Matching logic | `reconcileConcern(ocrResultId)`: finds AUB rows with the same reference (normalized uppercase), then compares amount in cents and date. Results: `PERFECT_MATCH`, `POSSIBLE_MATCH`, `MISMATCH`, `NO_MATCH`, `OCR_INCOMPLETE`, `SOURCE_UNSUPPORTED` | `BankReconciliationService.php` lines 128–264 |
| HelloMoney | Treated as **Pay Bills**: the receipt must show a **Student Number**, and it must equal the concern's student, or the result is `MISMATCH` "Do not credit this student" | Same, lines 140–170; test receipt "Pay Bills / hellomoney / Student Number" |
| Other channels | Any detected bank other than AUB or HelloMoney → `SOURCE_UNSUPPORTED` | Same, line 138 |
| Who calls matching | **Nothing in the application.** `reconcileConcern` is called only by the regression test. No code ever sets a row to Matched or Ignored, or fills `matched_concern_id` | `git grep` at `c8168cb` |
| Page | Shows imported statements and the latest 100 rows, "review evidence only". Success message is an inline alert | `bank-reconciliation.php` lines 164, 205 |
| Term close | Any `Unmatched` row dated inside the term blocks closing (`UNFINISHED_RECONCILIATION`) | `PaymentTermCloseBlockerReader.php` lines 66–72 |
| Reporting | A payment counts as "bank evidenced" when a Matched AUB row points to it | `AccountingReportingPageService.php` line 67 |
| Permissions | Officer: view, process, import (strict, explicit rows). Admin: `exception.approve` ceiling only; no endpoint exists | `payment_reconciliation_permissions.md` |
| Money | Amount compared in integer cents (`amountInCents`) | Line 266 |

### 3.1 Gaps between ACTUAL and the approved rules

| Gap | Rule | Fix |
|---|---|---|
| G-42.1 Matching is never used; no row is ever Matched | B-2 | Build: match during concern review (§6) |
| G-42.2 Because no row is ever Matched or Ignored, **any imported row blocks term close forever** | J5.25 | §7: every row ends Matched or Excluded (BR-4) |
| G-42.3 Non-AUB sources are refused (`SOURCE_UNSUPPORTED`) | B-3 | **Kept** (BR-7): other sources are not supported channels. The Officer sees a clear reason, and the concern is answered "not a supported channel" (SPEC-41 AC-41.26) |
| G-42.4 Rows that are not student payments (cash deposits, interest, other credits) have no way out of Unmatched | Term close | `Excluded` with a category and reason (BR-1, BR-4) |
| G-42.5 One Officer can import a statement **and** verify the concern it matches. A fake CSV could "prove" a fake transfer | Separation of duties | BR-5 |
| G-42.6 Date must match exactly for a perfect match; real postings can land on a later day | B-4 | Date window (BR-6) |
| G-42.7 `matched_payment_id` is a foreign key into `payments`; term close and reporting read `bank_statement_rows` directly | Service data ownership | Ledger and Evidence exchange ids through contracts (§9) |
| G-42.8 Success shown as an inline alert | B-9 | Pop-up |
| G-42.9 The real AUB file layout is unconfirmed; the five-column CSV is the repository's own format. AUB sends **CSV or Excel**; the import accepts CSV only | Correct import | Accept CSV and Excel (.xlsx); fix the column map once the redacted sample arrives (§11.2) |
| G-42.10 The import needs the columns in one exact order and refuses anything else. The client says the AUB file is **one mixed file, not arranged** | Correct import | Read columns by header name, accept rows in any order, skip and count recognized non-payment lines (§4 steps 1a–1c) |

## 4. Statement import (TARGET)

1. **AUB emails the file to Accounting** (client, 2026-11-24). The Officer with `payment.reconciliation.import` saves the attachment and uploads it to the PMS. The PMS does **not** read the Accounting mailbox. Accepted types: **CSV or Excel (.xlsx)**. The file is parsed in one transaction: all rows or none. Timing: B-4.
1a. **One file holds HelloMoney and walk-in payments, in no fixed order** (client, 2026-11-24). Columns are read **by header name**, not by position. Row order in the file never matters: after import, rows are sorted by payment date and time.
1b. The import finds the header row. Lines that are clearly not payments (blank lines, titles, a repeated header, "Total" or "Subtotal" lines) are skipped and **counted** in the result pop-up. Any other line that cannot be read (missing amount, unreadable date) **refuses the whole file**, and the pop-up names the line number, so no payment is ever dropped silently. The exact rules are fixed when the redacted sample arrives (Q-2).
1c. If the file shows a total, it must equal the sum of the imported rows to the centavo; otherwise the file is refused.
2. Each row needs a date, an amount above zero (credits only), and a reference, a student number, or a description. Amounts are stored as DECIMAL and compared in centavos.
2a. **Both dates are kept when the file has them** (Q-4, APPROVED 2026-11-24): the **payment date** (when the student paid) and the **posting date** (when the bank recorded it). Matching uses the payment date (§6.1 M-3); term placement uses the posting date (§7). If the file has only one date, it is stored as the bank date and BR-6's 3-business-day window absorbs the difference.
3. Duplicate file (same SHA-256) is refused. A row already imported (same reference, date, time, amount) is skipped and counted in the result.
4. The result pop-up shows: rows imported, rows skipped as duplicates, **total amount**, and the statement's date range.
5. **Import confirmation by a second Officer (BR-5 APPROVED):** after upload, the statement is **Waiting for confirmation** and its rows are not offered for matching. A **different** Accounting Officer opens it, compares the row count and total with AUB's email, and confirms (or rejects with a reason). The Officer who uploaded can never confirm their own upload. **Owner assumption (2026-11-24):** the Accounting office has several staff, so a second Officer is always available; there is **no one-Officer fallback**. An upload simply waits until a different Officer confirms it.
6. Statements and rows are never deleted once any row is matched (the ACTUAL `ON DELETE CASCADE` is not used by any delete feature; keep it that way). Rows are accounting records: retained 5 years, like SPEC-41 RT-1.

## 5. Bank row states (TARGET)

```mermaid
stateDiagram-v2
    [*] --> Unmatched : imported and confirmed
    Unmatched --> Suggested : system finds a likely concern
    Suggested --> Unmatched : Officer says not this concern
    Suggested --> Matched : concern verified (SPEC-41)
    Unmatched --> Matched : Officer matches during concern review
    Unmatched --> Excluded : not a student payment (reason, BR-4)
    Matched --> Unmatched : only when the payment is reversed (SPEC-21)
    Excluded --> Unmatched : Officer reopens (reason)
```

| State | Meaning | Counts as reconciled for term close? |
|---|---|---|
| Unmatched | Money arrived; no concern or payment linked yet | **No** |
| Suggested | The system found one likely concern (§6.2); waiting for the Officer | **No** |
| Matched | Linked to exactly one verified concern and its posted payment | Yes |
| Excluded | Not a student payment (category: cashier cash deposit, PayMongo payout, bank interest, other), with a reason | Yes (BR-4) |

## 6. Matching (TARGET)

### 6.1 Match rules

| ID | Rule |
|---|---|
| M-1 | **Amount** must be equal to the centavo. A different amount is never a match |
| M-2 | **Reference** equal after normalization (uppercase, spaces and dashes removed), when the statement shows the sender's reference. **Not usable for HelloMoney:** the HelloMoney receipt reference and the AUB file reference are different numbers (client, Q-2). The receipt reference is still kept and checked for duplicates inside the PMS (SPEC-41 §5 step 5, §7.1-3) |
| M-3 | **Date**: the row's **payment date** compared with the date on the student's receipt. Same day = strong; within the BR-6 window = possible, Officer confirms with a reason. If the row has only one date, that date is used |
| M-3a | **Time** is a tie-breaker only: when one student has two rows with the same amount on the same day, the time on the receipt picks the row. Time alone never makes a match, because the receipt clock and the bank clock can differ by minutes |
| M-4 | **Bills payment to Bestlink** (HelloMoney Pay Bills, and AUB walk-in: form, kiosk, then the AUB teller): **every AUB row carries the student number the payer typed** (client, Q-2). It must equal the concern's student. This, with M-1 amount and M-3 date, is the **main matching key**; M-3a time breaks ties. A different student number is never matched |
| M-5 | **Withdrawn 2026-11-24 (BR-7).** Other banks and e-wallets are not bank-transfer channels; they never appear in the AUB file |
| M-6 | A row already Matched or Excluded is never offered again (B-5) |
| M-7 | Two or more equally good rows, or two concerns for one row: no suggestion; the Officer must choose and give a reason |

### 6.2 Two directions

- **From a concern (SPEC-41):** while reviewing a bank-transfer concern, the Officer presses **"Find in AUB statement"**. The system lists candidate rows with the M-rules marked. The Officer links one row; Verify then runs SPEC-41 §7.1. If no row exists yet, the concern goes to **Waiting for bank match**.
- **What the student sees while waiting:** "Waiting for bank confirmation. This usually takes 2–3 business days." (pop-up and status text, no banner).
- **From an import:** after a statement is confirmed, the system checks every concern in Waiting for bank match. If exactly one row fits (M-1, M-2 or M-4, same day), the row becomes **Suggested** and the concern returns to the Officer's queue (SPEC-41 transition "System"). Nothing is verified automatically.

### 6.3 Rows that belong to no concern (BR-3)

Money that arrived with no concern stays **Unmatched** and appears in an **"Unclaimed transfers"** list (BR-3 APPROVED: A). Every row carries the student number (Q-2), so the Officer sends that student a message (portal pop-up on next login, and email): "We received ₱X on <date>. Please submit a payment concern and choose which fees it was for." When the student submits, the concern finds the row at once (§6.2). **Nothing is posted from the row alone**, because the student chooses the fees (SPEC-30 LD-3). At term close, an unclaimed row is carried to the next term's list by one Officer with a reason (BR-4).

## 7. Term close (TARGET)

A term can close only when every AUB row dated in the term is **Matched** or **Excluded** (ACTUAL blocker kept, J5.25). "Dated in the term" uses the row's **posting date** when the file has one (the day the money is in Bestlink's account), otherwise its payment date (Q-4, APPROVED 2026-11-24). The blocker list shows each open row with its date, amount, and state, so the Officer can clear them. Unclaimed student money: BR-3 and BR-4.

## 8. Screens (TARGET; Figma frame before the build task)

| Screen | Who | Main parts |
|---|---|---|
| Bank Reconciliation — Import | Officer (import) | Upload, result pop-up (rows, duplicates skipped, total, date range), status Waiting for confirmation / Confirmed / Rejected; **Confirm** button shown only to a different Officer (BR-5) |
| Bank Reconciliation — Rows | Officer (view, process) | Filters: Unmatched, Suggested, Matched, Excluded, Unclaimed; amount and date search; Exclude with category and reason |
| Concern review pop-up (SPEC-41) | Officer | "Find in AUB statement" with candidate rows and M-rule checks; link row |
| Bank Reconciliation — Unclaimed transfers | Officer | Rows with no concern; student number, amount, date; **Send message to student**; message history |
| Officer dashboard | Officer | Uploads waiting for a second Officer's confirmation |
| Term close blockers | Officer | Open rows in the term |

## 9. Contracts and events

| Contract | Caller → owner | Notes |
|---|---|---|
| Find candidate rows for a concern | Evidence (concern) → Evidence (reconciliation) | Same service; §6 |
| Mark row Matched (row id, concern id, payment id) | Evidence → Evidence | In the same transaction as the SPEC-41 Verify; the payment id comes back from `postPayment` |
| Payment reversed | Ledger → Evidence (event) | Releases the row to Unmatched (SPEC-21) |
| Open reconciliation rows for a term | Fee Catalogue (term close) → Evidence (API) | Replaces the direct read in `PaymentTermCloseBlockerReader` (G-42.7) |
| Bank-evidenced payment ids | Reporting → Evidence (read model) | Replaces the direct read in reporting (G-42.7) |

## 10. Acceptance criteria

| ID | Criterion |
|---|---|
| AC-42.01 | **Given** a statement file already imported (same SHA-256), **then** it is refused with a pop-up |
| AC-42.02 | **Given** a file with one invalid row, **then** nothing from that file is imported |
| AC-42.03 | **Given** a row equal to an earlier row (reference, date, time, amount), **then** it is skipped and counted as a duplicate |
| AC-42.04 | **Given** an import, **then** the pop-up shows rows imported, duplicates skipped, total amount, and date range |
| AC-42.05 | **Given** a row matched to concern A, **then** it cannot be matched to concern B |
| AC-42.06 | **Given** a row for ₱2,100.00 and a concern for ₱2,100.01, **then** they are never matched (M-1) |
| AC-42.07 | **Given** a HelloMoney receipt with a student number different from the concern's student, **then** no match is allowed (M-4) |
| AC-42.08 | **Withdrawn 2026-11-24 (BR-7).** Replaced by SPEC-41 AC-41.26 |
| AC-42.09 | **Given** a confirmed import and one concern in Waiting for bank match with an exact fit, **then** the row becomes Suggested and the concern returns to the queue, and nothing is verified |
| AC-42.10 | **Given** any match, **then** no payment, allocation, or receipt is created by reconciliation itself (B-1) |
| AC-42.11 | **Given** a Matched row whose payment is reversed (SPEC-21), **then** the row returns to Unmatched with the history kept |
| AC-42.12 | **Given** an Unmatched or Suggested row dated in the term, **then** the term cannot close; Matched and Excluded rows do not block |
| AC-42.13 | **Given** an Exclude without a category or reason, **then** it is refused |
| AC-42.14 | **Given** an Accounting Admin or Cashier, **then** they cannot import, match, or exclude rows (B-6, B-7) |
| AC-42.15 | **Given** any amount on this path, **then** it is compared in centavos, never float |
| AC-42.16 | **Given** the import and matching logs, **then** they contain no full statement text, account number, or student personal data |
| AC-42.17 | **Given** Officer A uploaded a statement, **then** Officer A cannot confirm it; before Officer B confirms, its rows are never offered for matching (BR-5). There is no one-Officer fallback (owner assumption, 2026-11-24) |
| AC-42.18 | **Given** the same AUB rows in two different orders, or with the columns in a different order, **then** both imports give the same rows |
| AC-42.19 | **Given** a file with a "Total" line, **then** that line is skipped and counted; if the total differs from the sum of the rows by even ₱0.01, the file is refused |
| AC-42.20 | **Given** a line that is neither a readable payment nor a recognized non-payment line, **then** the whole file is refused and the pop-up names the line number |
| AC-42.21 | **Given** two rows of ₱2,100.00 on the same day, **then** the one closest in time to the receipt is listed first and nothing is matched without the Officer (M-3a) |
| AC-42.22 | **Given** a HelloMoney receipt whose reference does not appear in the AUB file, **when** the student number, amount, and payment date match one row, **then** that row is offered as a strong candidate (M-4); a different reference is never a reason to refuse it |
| AC-42.23 | **Given** an AUB row with no concern, **then** it is listed under Unclaimed transfers, the Officer can message the student with that student number, and nothing is posted until the student submits a concern with a fee selection (BR-3) |
| AC-42.24 | **Given** a payment made on the last day of a term and posted by the bank the next day, **then** matching uses the payment date and the row belongs to the term of its posting date (Q-4) |

## 11. Decisions

| ID | Question | Options | Answer |
|---|---|---|---|
| BR-1 | What does reconciliation cover? | A. Student bank transfers only; every other credit is Excluded with a category / B. Also match Cashier cash deposits and PayMongo payouts | **APPROVED 2026-11-23: A.** Student bank transfers only. Cashier cash deposits, PayMongo payouts, bank interest, and other credits are **Excluded** with a category. B can be added later |
| BR-2 | How does Accounting receive the AUB statement? Format, how often, and who downloads it | CSV / Excel / PDF; daily / weekly / monthly | **Partly answered 2026-11-24 (§11.2):** AUB emails the file to Accounting every business day (at most 7 days apart), as CSV or Excel, one unordered file for all channels, bills payments only (Q-3), every row with the student number (Q-2). **Only the exact column names remain:** a redacted sample is still wanted. Until then the ACTUAL five-column CSV stays a placeholder and the import is NOT TESTED against a real AUB file |
| BR-3 | Money arrived but the student never filed a concern | A. Stays Unmatched in "Unclaimed transfers"; if the student is identifiable (HelloMoney student number), the Officer sends a message asking them to file a concern / B. Officer posts it directly from the row | **APPROVED 2026-11-24: A** (§6.3). Posting needs the student's fee selection (SPEC-30 LD-3) |
| BR-4 | A term cannot close while rows are open. Who may mark a row Excluded (or carry unclaimed money forward)? | A. One Officer with category and reason / B. A second Officer confirms (R-2 option B) | **APPROVED 2026-11-23: A, one Officer** for both Excluded and carrying unclaimed money forward. Category and reason are mandatory; every action is audited |
| BR-5 | Separation of duties: the same Officer imports the statement and verifies the concern it proves | A. Allowed, audit only / B. A second Officer confirms each import (row count and total) before rows can be matched / C. The importer cannot verify a concern matched to their own import | **APPROVED 2026-11-24: B** (§4 step 5). A different Officer confirms each upload. No one-Officer fallback: the owner assumes the Accounting office always has a second Officer (2026-11-24) |
| BR-6 | How far apart may the transfer date and statement date be? | Same day only / up to 3 business days / up to 5 | **APPROVED 2026-11-23: up to 3 business days** as Possible; the Officer confirms with a reason |
| BR-7 | The AUB file **never** contains InstaPay transfers from GCash, BDO, or other banks (client, Q-3). Bestlink's only partner channel is AUB (HelloMoney Pay Bills and the AUB branch kiosk). But SPEC-41 **PC-7a (APPROVED)** accepts such transfers once they show on the AUB file, which can never happen | A. Revise PC-7a: remove the "Other bank or e-wallet" choice; students pay only by **HelloMoney Pay Bills** or **AUB branch walk-in**; a concern with any other proof is answered "not a supported channel" with no posting / B. Keep PC-7a and also import the full AUB account statement | **APPROVED 2026-11-24: A.** The "Other bank or e-wallet" choice is removed (SPEC-41 rev 6). Bank transfers are HelloMoney Pay Bills or AUB branch walk-in; other banks and e-wallets pay by QR Ph |

### 11.1 Questions for Accounting about the AUB statement (BR-2)

To ask the client (Bestlink Accounting). Bring back a **redacted sample**: 1–2 pages with names and account numbers covered.

**A. Where the statement comes from**
1. Who receives or downloads the AUB statement today?
2. How: AUB online banking download, email from the bank, or a printed statement?
3. Does Bestlink have AUB business online banking access that can download any date range on demand?
4. Is there one AUB account for student payments, or several?

**B. File format**
5. What file type: CSV, Excel (.xls or .xlsx), PDF, or paper only?
6. Which columns are shown: transaction date, posting date, time, reference or trace number, description, debit, credit, running balance, branch?
7. Are there extra header lines, page totals, or summary rows inside the file?

**C. Timing and frequency**
8. How often can a new statement be taken: every business day, weekly, or monthly?
9. Is the 2–3 business days counted from the transfer to when the row appears? Does the row show the transfer date or the bank's posting date?

**D. How each payment appears**
10. A transfer from **AUB to AUB**: what reference and description appear? Is the sender's name shown?
11. A **HelloMoney Pay Bills** payment to Bestlink: is Bestlink a registered biller? Does the statement show **one row per student** (with the student number), or **one lump-sum row per day** with a separate collection report? If there is a separate report, how is it received and in what format?
12. An **InstaPay transfer from another bank or e-wallet** (GCash, Maya, BDO…): does the reference on the student's receipt appear on the statement?
13. Do cash deposits from the Cashier, PayMongo payouts, and interest appear in the same account? How can each be recognized (description text)?

**E. How it is done today**
14. How does Accounting check bank transfers today, who does it, and how long does it take?
15. What happens today to money that arrived but nobody claimed?

**F. Privacy and access**
16. Who is allowed to see the full statement? May the PMS keep only date, reference, description, and credit amount, with the account number masked?

Question 11 matters most: if HelloMoney collections arrive as **one lump sum per day**, row-by-row matching (M-4) does not work, and the collection report becomes the file to import instead.

### 11.2 Client answers (relayed by the owner, 2026-11-24)

| Group | Answer | Effect on this spec |
|---|---|---|
| A. Source | **AUB itself emails** the transactions to Accounting: HelloMoney payments and walk-in payments at AUB | §4 step 1: Officer uploads the emailed file; no mailbox integration |
| B. Format | **CSV or Excel** | G-42.9: accept both |
| C. Timing | Email **every business day** by about 5 PM, never more than 7 days apart (Q-1). Both dates may be present (Q-4) | B-4; §4 step 2a; M-3 |
| D. Channels | **HelloMoney:** Pay Bills, fill in the information, submit. **AUB walk-in:** fill in a form, choose Bestlink and the amount at the kiosk, pay at the AUB teller | Both are bills payments to Bestlink; M-4 covers both |
| E. Today | No system for concerns (their system is being redone). The concern flow in the PMS is the team's **proposal**, so the Google OCR feature has a real use. **Manual as-is process (client, 2026-11-24):** the student pays by HelloMoney; the money collects in AUB; AUB emails the transactions to Bestlink; a student with a concern shows the HelloMoney digital receipt, and Accounting checks it against the AUB file by hand | The PMS digitizes this same process: receipt upload + OCR (SPEC-41), AUB file import + match (this spec). Accounting must still accept the flow before go-live (G0) |
| F. Privacy | **Only the Accounting Officer** may see the statement | B-10 |

**Follow-up questions still needed (BR-2 stays open until answered):**

| ID | Question | Why it matters |
|---|---|---|
| Q-1 | How often does AUB send the email? | **Answered 2026-11-24:** every business day by about 5 PM, never more than 7 days apart; the payment shows in the school's records 2–3 business days later. B-4 updated |
| Q-2 | **A redacted sample file** (names and account numbers covered). Does each row show the **student number**, the **reference number**, and the **channel** (HelloMoney or branch)? One row per payment, or one total per day? | **Answered in content 2026-11-24:** every row has the **student number** (the payer must type it); the HelloMoney reference and the AUB file reference are **different**. M-4 is the main key; M-2 does not apply to HelloMoney. A redacted sample is still wanted only for the exact column names and layout (§4 step 1b) |
| Q-3 | Does the email list only **bills payments** (HelloMoney, walk-in), or **also direct transfers** into the account (InstaPay from GCash, BDO, other banks)? | **Answered 2026-11-24: bills payments only.** GCash, BDO, and other InstaPay transfers were never supported; AUB (HelloMoney) is Bestlink's only partner. Raises BR-7 |
| Q-4 | Does the date on each row show the payment date or the bank's posting date? | **Client 2026-11-24: possibly both. APPROVED 2026-11-24:** keep both; match on the payment date (M-3); place the row in a term by the posting date (§7). With only one date, use it for both (§4 step 2a) |
| Q-5 | One file for both channels, or a separate file per channel? | **Answered 2026-11-24: one file for all, not in order and "messy".** Row order is ignored; non-transaction lines skipped; unreadable transaction lines refuse the file (§4 steps 1a–1c); time breaks ties (M-3a) |

## 12. Traceability

| This spec | Links to |
|---|---|
| B-2, §6.2 | SPEC-41 PC-6, §7, AC-41.19, AC-41.20 |
| M-4, B-3, BR-7 | SPEC-41 PC-7, PC-7a (superseded), AC-41.26 |
| §7, AC-42.12 | J5.25, `PaymentTermCloseBlockerReader` |
| B-7, BR-4, BR-5 | SPEC-02 RB-5, R-2, R-7 (`payment.reconciliation.process` defined here as match and exclude) |
| BR-1 | SPEC-31 (Cashier deposits, later), SPEC-40 (PayMongo payouts, later) |
| BPA process 7.0 | AUB Bank Reconciliation |

## 13. Revision history

| Rev | Date | Change |
|---|---|---|
| 1 | 2026-11-23 | First DRAFT (SDD-T11). Sources read at `c8168cb`; no code or schema changed; no real statement used |
| 2 | 2026-11-23 | BR-1 A, BR-4 A (one Officer), BR-6 3 business days APPROVED. BR-2 BLOCKED on Accounting; client questions added (§11.1). BR-3 and BR-5 pending owner choice |
| 3 | 2026-11-24 | Client answers for BR-2 recorded (§11.2): AUB emails CSV or Excel; HelloMoney Pay Bills and AUB walk-in kiosk + teller are both bills payments; only Officers see the statement (B-10). Import accepts CSV and Excel; M-4 extended to walk-in. Follow-up Q-1 to Q-5 added |
| 4 | 2026-11-24 | Client Q-1 (a file every business day by about 5 PM, never more than 7 days apart; 2–3 business days to show in school records) and Q-5 (one mixed, unordered file) recorded; Q-4 (both dates) answered with a proposal. Import reads columns by header, ignores row order, skips and counts non-payment lines, refuses unreadable payment lines, checks the file total (§4 1a–1c, G-42.10). M-3 uses the payment date; M-3a time as tie-breaker; term placement by posting date. Student waiting message. AC-42.18 to AC-42.21. Q-2 and Q-3 still open
| 5 | 2026-11-24 | Client Q-2 (every row has the student number; HelloMoney and AUB references differ) and Q-3 (bills payments only) recorded, plus the manual as-is process (§11.2 E). M-4 is the main key; M-2 not for HelloMoney; AC-42.22 added. New BR-7 (PROPOSED: revise SPEC-41 PC-7a); M-5 and AC-42.08 on hold |
| 6 | 2026-11-24 | **BR-7 APPROVED: A.** SPEC-41 PC-7a superseded (SPEC-41 rev 6). B-3 narrowed; G-42.3 kept as a correct refusal; M-5 and AC-42.08 withdrawn |
| 7 | 2026-11-24 | **BR-3 A, BR-5 B, Q-4 APPROVED.** Unclaimed transfers with a message to the student (§6.3); second-Officer confirmation of each upload with a one-Officer fallback (§4 step 5); payment date for matching, posting date for the term. AC-42.17 written; AC-42.23, AC-42.24 added; screens updated. READY FOR APPROVAL |
| 8 | 2026-11-24 | Owner assumption: the Accounting office has several staff, so a second Officer is always available. BR-5's one-Officer fallback removed (§4 step 5, AC-42.17, BR-5, screens); the two-Officer open condition closed. READY FOR APPROVAL |
| 9 | 2026-11-24 | **APPROVED** by the owner. Open condition: redacted AUB sample for the exact column names before the import build |
