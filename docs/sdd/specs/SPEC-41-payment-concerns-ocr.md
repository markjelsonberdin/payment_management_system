# SPEC-41 — Payment Concerns, Evidence, and Google OCR

| Field | Value |
|---|---|
| Spec ID | SPEC-41 |
| Status | **APPROVED** by the project owner on 2026-11-23 (revision 4); revision 5 (2026-11-24) is a fact update; **revision 6 (2026-11-24): PC-7a superseded by the owner** (bank transfers are HelloMoney Pay Bills or AUB branch walk-in only). All decisions PC-1 to PC-9 answered. Open conditions: retention (§12.1) to confirm with Accounting and Bestlink's DPO before go-live; Verify BLOCKED until SPEC-42's AUB statement import exists |
| Owning service | Evidence & OCR (SPEC-00 §7, service 7). Posting and allocation stay with Payment & Ledger (SPEC-30); the receipt with Collections & Cashier (SPEC-31); the PayMongo check with the Payment Gateway (SPEC-40 PG-8) |
| Revision | 6 — 2026-11-24 |
| Task | SDD-T10 (documentation only; no code, schema, or database changed; **no Google Vision call made**) |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. No production change, no real student evidence processed, no live posting |
| Sources read | `rebuild/future-payment-system` @ `c8168cb`: `modules/payment/includes/PaymentConcernService.php`, `PaymentConcernVerificationService.php`; `includes/ocr/ReceiptOcrProcessor.php`, `ReceiptParserService.php`, `ReceiptEvidenceService.php`, `PrivateReceiptStorageService.php`, `OcrUsageGuardService.php`, `GoogleVisionOcrService.php`; `api/accounting/ocr-scan-concern.php`; `pages/accounting/payment-concern-portal.php`; `modules/student-portal/pages/student-concern-portal.php`; `docs/google-ocr-rest-migration-boundary.md`; `mis5b-ocr-foundation-schema-impact.md`; BPA `docs/bpa/README.md` @ `3404bd6` (process 6.0, Level 1 flows); SPEC-00 rev 5, SPEC-02 rev 4 (§5.4, SoD-4), SPEC-21 rev 5, SPEC-30 rev 4 (L-14, LD-3, §5, §7), SPEC-31 rev 3 (K-13), SPEC-40 rev 6 (PG-1, PG-8, DP-5); public sources read 2026-11-22 for PC-7 and PC-9: AUB HelloMoney and InstaPay pages, NIRC Section 235 as amended by RA 11976 (EOPT), Data Privacy Act Section 11 and IRR Section 19 |

---

## 1. Purpose and scope

SPEC-41 defines how a student reports a payment problem to Accounting, how they send proof of a **bank transfer**, how **Google Cloud Vision OCR** reads that proof, and how an **Accounting Officer** decides. Only the Officer's verification can lead to a posted payment.

**In scope:** concern types and routing; the student's submission (selection, reference, image); private evidence storage; OCR (when it runs, the monthly limit, what it extracts); duplicate and mismatch indicators; the Officer's review (verify, hold, reject); posting a verified bank transfer through the Ledger; notices to the student; MIS Admin's OCR settings (technical only).

**Out of scope, owned elsewhere:**
- Allocation and the posting contract: SPEC-30 (`postPayment`, `SELECTED_ITEMS`, LD-3).
- Online QR Ph payments and the "Check with PayMongo" button: SPEC-40 (PG-8).
- Wrong billing amounts and corrections: SPEC-21 (adjustments).
- The digital receipt after posting: SPEC-31 (K-13).
- Matching bank statement rows to payments: SPEC-42 (AUB reconciliation).
- Where the Student Portal runs: SPEC-00 and G-40.9.

## 2. Rules that already bind this spec (APPROVED)

| ID | Rule | Source |
|---|---|---|
| E-1 | **OCR output is evidence, never authorization.** OCR never verifies, rejects, holds, or posts | Project invariants 11–12; SPEC-30 L-14; OCR boundary note |
| E-2 | Only an **Accounting Officer** reviews evidence and decides (`payment.concern.evidence.review/decision/verify`, explicit grant) | SPEC-02 §5.4 |
| E-3 | The student who submits is never the person who verifies | SPEC-02 SoD-4 |
| E-4 | A verified bank transfer is allocated by **what the student indicated** (a Fee Group or specific fees), as a `SELECTED_ITEMS` selection. The verified amount is above zero and **not above** that selection's outstanding balance | SPEC-30 LD-3, AC-30.19 |
| E-5 | Enrollment payments (the student still at the enrollment Payment step) are **Cashier only**, never through a concern | FS-09 rule 11; SPEC-30 LD-3 |
| E-6 | Posting goes through the Ledger contract `postPayment` with source `CONCERN`. No service writes `payments` directly | SPEC-30 §5, S0-2c |
| E-7 | Every Verified payment gets one receipt from the single series, digital for bank transfers | SPEC-31 K-13, CS-1 |
| E-8 | Online payments are **QR Ph only**. A missing online payment is checked with PayMongo, not posted from a screenshot | SPEC-40 PG-1, PG-6, PG-8 |
| E-9 | Money is integer centavos or exact DECIMAL. No float | Project invariant 1 |
| E-10 | Messages to the user are pop-up dialogs, never banners. Figma frame before any UI build | Project preferences |
| E-11 | Email is sent after commit; a failed email never undoes a verified payment | Project invariant 13 |

## 3. What exists today (ACTUAL)

| Area | ACTUAL | Evidence |
|---|---|---|
| Student submission | The Student Portal page resolves the student from the session (`students.user_id`), checks CSRF, and accepts an issue type, an optional reference number, remarks, and one image | `student-concern-portal.php` lines 15–24, 49–90 |
| Issue types | `missing_payment` ("Paid via GCash/Maya but still Pending"), `wrong_amount`, `bank_transfer`, `other` | `student-concern-portal.php` lines 151–156 |
| What is being paid | **Not asked.** The student does not choose fees | Same page |
| Evidence storage | Private storage outside the web root (or the database): 5 MB maximum, MIME checked with `finfo`, re-checked with `getimagesize`, random 48-character file name, path traversal blocked with `realpath` | `PrivateReceiptStorageService.php` lines 10, 55–103 |
| Concern record | `payment_concerns`: `verification_status` Pending, `ocr_status` **Processing** at creation, remarks stored as `[issueType] remarks`. If the reference matches one of the student's payments, `payment_id` is linked | `PaymentConcernService::submitConcern` line 52 |
| When OCR runs | **Only when the Officer presses "Run Google Vision OCR"** in the review pop-up. Nothing runs at submission | `payment-concern-portal.php` line 242; `ocr-scan-concern.php` (POST, CSRF, `payment.concern.evidence.review`) |
| OCR call | `DOCUMENT_TEXT_DETECTION`; service-account credential from `GOOGLE_APPLICATION_CREDENTIALS`, refused if it sits inside the public application; project id must match | `GoogleVisionOcrService.php` lines 27–55 |
| Monthly limit | MIS Admin sets 1–900 (default 900). A unit is reserved before the call; at the limit: "Monthly OCR limit reached. Manual review remains available." The same image is served from cache, not billed twice | `OcrUsageGuardService.php` lines 25–69 |
| Parser | `receipt_parser_v1`: regex for reference (6–40 characters), amount, date, time, channel keywords (GCash, Maya, PayMongo, AUB, BDO…). Confidence = 100 − 20 per missing item | `ReceiptParserService.php` |
| Indicators | `REFERENCE_DUPLICATE`, `EXACT_IMAGE_DUPLICATE` (same SHA-256), `AMOUNT_MISMATCH`, `TRANSACTION_DATE_MISMATCH`, similar amount and date, `FUTURE_TRANSACTION_DATE`, `OLD_TRANSACTION_DATE` (over 6 months), `NON_POSITIVE_AMOUNT`, `LOW_OCR_QUALITY`, `MANUAL_REVIEW_REQUIRED`. Classified `REVIEW_INDICATORS_ONLY` | `ReceiptEvidenceService.php` |
| Officer decision | Verify, Hold, Reject on Pending or On Hold concerns. Verify needs a ticked "I reviewed" box, amount, reference, date (not future), and channel (GCash, Maya, PayMongo, Bank Transfer, Other). A reference already Verified elsewhere is refused | `PaymentConcernService::verifyConcern` lines 123–200 |
| Posting | Verify either flips a linked Pending payment to Verified or **inserts into `payments` directly**, then calls `allocatePayment` with a **float** | Lines 165, 190 |
| Receipt | None for a concern-verified payment | SPEC-31 G-31.4 |

### 3.1 Gaps between ACTUAL and the approved rules

| Gap | Rule | Fix |
|---|---|---|
| G-41.1 Verify writes `payments` directly | E-6 | S0-2c: Evidence calls `postPayment(CONCERN)` |
| G-41.2 Float in verification, allocation, parser, and mismatch check | E-9 | Build: centavos end to end; parser returns DECIMAL text |
| G-41.3 The student does not say what is being paid; allocation is general | E-4 | Submission asks for a Fee Group or specific fees (§5) |
| G-41.4 "Paid via GCash/Maya but still Pending" leads to manual posting with channels GCash, Maya, PayMongo | E-8 | Online concerns go to the PayMongo check, never to manual posting (§4, PC-1) |
| G-41.5 `ocr_status` is set to Processing at submission although nothing runs | Honest status | OCR runs automatically (PC-2); status starts at `Queued` |
| G-41.6 No receipt after verification | E-7 | SPEC-31 build (G-31.4) |
| G-41.7 An enrollment-step student can submit a bank-transfer concern | E-5 | Refused at submission (§5) |
| G-41.8 A verified screenshot is not compared with the bank's own records | Risk of edited screenshots | PC-6: AUB statement match required before Verify |
| G-41.9 No way to answer the student or ask for a clearer image on the same concern | Usability, audit | PC-5: the student adds information to the same concern |
| G-41.10 No retention rule; proof images are kept forever | Data Privacy Act §11(e) | PC-9 (§12.1) |

## 4. Concern types and routing (TARGET, PC-1 APPROVED)

| Type (student sees) | What happens | Can it post money? |
|---|---|---|
| **Bank transfer** — "I sent money to the school's bank account" | Evidence review (§6). After verification, posted through the Ledger | **Yes**, only after Officer verification |
| **Online payment not showing** — "I paid with QR Ph but it still says pending" | The Officer opens the attempt in Payment History & Ledger and presses **"Check with PayMongo"** (SPEC-40 PG-8). PayMongo's answer decides. The screenshot is only a pointer to the attempt | Only through the Gateway, never from the screenshot |
| **Billing question** — "My bill amount looks wrong" | The Officer answers, or corrects through an adjustment (SPEC-21) | No |
| **Other** | The Officer answers | No |

## 5. Student submission (TARGET)

1. The student is taken from the session, never from a submitted id (SPEC-40 AC-40.04 pattern).
2. **Bank transfer only:** the student picks what was paid: a Fee Group (for example Miscellaneous) or specific fees, from their own outstanding items (E-4). Enrollment-step students are refused with a pop-up: "Enrollment payments are made at the Cashier" (E-5).
3. Amount paid (centavos), transfer date, bank reference number, the channel used (**AUB HelloMoney Pay Bills** or **AUB branch walk-in** at the kiosk and teller, PC-7; no other choice, PC-7a superseded), and one image (**JPG, PNG, WEBP only**, max 5 MB; PC-8).
3a. Before submitting, the student sees a short privacy notice: why the image is collected, who sees it (Accounting Officers), and how long it is kept (PC-9).
4. The concern is saved as **Submitted** with `ocr_status = Queued`; the image goes to private storage (ACTUAL behaviour kept), then OCR starts (OC-2).
5. **One open bank-transfer concern per reference number** per student; a second one with the same normalized reference is refused (uppercase, spaces and dashes removed, ACTUAL normalization).
6. The student sees a pop-up "Concern #N submitted. Accounting will review it." and can follow its status.

## 6. OCR and evidence (TARGET)

| ID | Rule |
|---|---|
| OC-1 | OCR runs on the private copy, server-side, with `DOCUMENT_TEXT_DETECTION`. Credentials never leave the server or appear in logs (ACTUAL) |
| OC-2 | **OCR runs automatically after submission** (PC-2 APPROVED). `ocr_status`: Queued → Completed / Failed / Skipped (limit reached). It runs after the concern is saved, never inside the student's request, so a slow or failed Vision call never loses the concern |
| OC-3 | The monthly limit (MIS Admin, 1–900) is checked **before** the call. At the limit, review continues manually; nothing is blocked (ACTUAL) |
| OC-4 | The same image (SHA-256) is never billed twice; cache hit reused (ACTUAL) |
| OC-5 | OCR fills **suggestions only**: amount, reference, date, time, bank. The Officer's form shows the student's value, the OCR value, and a mismatch mark side by side |
| OC-6 | Indicators (ACTUAL list in §3) are shown to the Officer. None of them decides; `POSSIBLE_DUPLICATE` makes the Verify button ask for a written reason |
| OC-7 | Every scan attempt is kept (ACTUAL `ocr_scan_attempts`); the latest is shown. A failed scan can be retried once by the Officer; a Skipped scan stays Skipped (manual review) |
| OC-8 | OCR text is never sent to the student, email, or logs. The raw provider response is not stored in logs |

## 7. Officer review and states (TARGET)

```mermaid
stateDiagram-v2
    [*] --> Submitted : student submits
    Submitted --> InReview : Officer opens it
    InReview --> OnHold : Hold (reason required)
    OnHold --> InReview : student adds information (PC-5)
    InReview --> WaitingForBankMatch : evidence fine, no AUB statement row yet (PC-6)
    WaitingForBankMatch --> InReview : AUB statement row matched (SPEC-42)
    InReview --> Verified : Verify (bank transfer, matched row only)
    InReview --> Rejected : Reject (reason required)
    InReview --> Answered : billing question or other, reply sent
    InReview --> ForwardedToGateway : online payment not showing
    ForwardedToGateway --> Answered : PayMongo check done (SPEC-40 PG-8)
    Verified --> [*]
    Rejected --> [*]
    Answered --> [*]
```

| From | To | Who | Condition |
|---|---|---|---|
| Submitted | In review | Officer | Opens the concern (records who and when) |
| In review | On Hold | Officer | Reason required; student notified (pop-up in portal, email) |
| In review | Waiting for bank match | Officer | Evidence looks right, but no matching row in the imported AUB statement yet. Student sees "Waiting for bank confirmation" |
| Waiting for bank match | In review | System | A newly imported AUB statement row matches (SPEC-42); the concern returns to the Officer's queue |
| In review | Verified | Officer (`…verify`) | Bank transfer only; checks in §7.1 pass, including the bank match; "I reviewed the evidence" ticked |
| In review | Rejected | Officer (`…decision`) | Reason required; nothing posted; student notified |
| In review | Answered | Officer | Billing question, other, or the PayMongo check result |

**Timing (owner, 2026-11-23):** transfers by InstaPay reach Bestlink's AUB account in real time, but the PMS only sees them when Accounting imports the AUB statement (SPEC-42), which is available **2–3 business days** later. A concern therefore normally waits in Waiting for bank match for that long. Import frequency is decided in SPEC-42.

**Timing update (client, 2026-11-24):** AUB emails the day's payment file to Accounting **every business day** by about 5 PM, never more than 7 days apart, and the payment shows in the school's records **2–3 business days** later. A concern usually waits 2–3 business days, at most about 7 days. The student sees that expectation while the concern waits (SPEC-42 §6.2, B-4). No rule changed.

**Overdue (PC-3 APPROVED):** a concern not decided **3 working days** after submission (or after the student's last added information) is highlighted in the Officer's queue. Time spent in Waiting for bank match is shown separately and does not count as overdue. Nothing is decided automatically.

**On Hold (PC-5 APPROVED):** the student may add one message and one new image to the **same** concern per Hold. Every version is kept with its own hash; OCR runs on the new image (OC-2).

### 7.1 Verify checks (all server-side, in one transaction)

1. Concern is In review and of type Bank transfer; the Officer is not the submitting student (E-3).
2. Verified amount in centavos, above zero, **not above the outstanding balance of the student's selection** (E-4). If the transfer is larger (PC-4 APPROVED): the Officer puts the concern **On Hold** and asks the student to widen the selection; only if the student has **nothing else outstanding** is the excess posted to "Needs attention" (as SPEC-40 DP-5), never silently to credit.
3. Reference not used by any Verified or Pending payment, nor by another Verified concern (normalized).
4. Date not in the future; older than 6 months needs a written reason.
5. **AUB statement match required (PC-6 APPROVED):** one imported AUB statement row (SPEC-42) with the same amount, a date within the allowed window, and the reference where the statement shows it; the row is not already matched to another payment. The match is saved with the payment. **Until SPEC-42's statement import exists, Verify is BLOCKED.**
6. Evidence calls `postPayment(source=CONCERN, selection, amount_centavos, reference, idempotency_key = "concern:{id}")`. The Ledger allocates by `SELECTED_ITEMS` in the same transaction (SPEC-30 §7).
7. Concern → Verified with the returned payment id. After commit: event `PaymentPosted` → receipt (SPEC-31) → email (Notification).

A retried Verify with the same idempotency key returns the same payment; it never posts twice.

## 8. Flow (TARGET)

```mermaid
flowchart TD
    A["Student submits concern<br/>(type, selection, amount, reference, image)"] --> B{"Type?"}
    B -- "Online not showing" --> G["Officer: Check with PayMongo<br/>(SPEC-40 PG-8)"]
    G --> Z1["Answered"]
    B -- "Billing question / Other" --> Q["Officer replies or adjusts<br/>(SPEC-21)"]
    Q --> Z1
    B -- "Bank transfer" --> C["Image to private storage"]
    C --> D["Google Vision OCR, automatic<br/>(monthly limit)"]
    D --> E["Indicators: duplicate, mismatch, quality"]
    E --> F{"Officer decision"}
    F -- "No bank row yet" --> W["Waiting for bank match"]
    W -- "AUB statement row matched<br/>(SPEC-42)" --> F
    F -- "Hold" --> H["On Hold, student notified"]
    H --> F
    F -- "Reject" --> R["Rejected, nothing posted"]
    F -- "Verify" --> V["Checks 7.1<br/>(incl. AUB match)"]
    V --> P["Ledger postPayment(CONCERN)<br/>SELECTED_ITEMS allocation"]
    P --> S["Receipt (SPEC-31) + email after commit"]
```

## 9. Screens (TARGET; Figma frame before the build task)

| Screen | Who | Main parts |
|---|---|---|
| Submit a Concern | Student (Student Portal) | Type, fee selection (bank transfer), amount, date, reference, channel (HelloMoney Pay Bills or AUB branch walk-in), image; privacy notice; pop-up confirmation |
| My Concerns | Student | List with status and the Officer's reply; add information when On Hold (PC-5) |
| Payment Concerns queue | Officer | Filters by status and type; indicator badges; age of each concern; overdue highlight after 3 working days |
| Review pop-up | Officer | Image viewer; student values vs OCR values; indicators; Verify / Hold / Reject; link to "Check with PayMongo" for online concerns |
| OCR settings and usage | MIS Admin | Enabled, project id, monthly limit, usage this month, test connection. No secrets shown |

## 10. Contracts and events

| Contract | Caller → owner | Notes |
|---|---|---|
| `postPayment(CONCERN)` | Evidence → Ledger | S0-2c; refused today (SPEC-30 §5) until built |
| Outstanding items of a student | Evidence → Ledger (read) | For the selection list and check 7.1-2 |
| `ConcernVerified`, `ConcernRejected`, `ConcernOnHold` | Evidence → Notification | Async, idempotent per concern and status |
| `PaymentPosted` | Ledger → Receipt | SPEC-31 K-13 |
| Attempt lookup for an online concern | Officer UI → Gateway | SPEC-40 PG-8 |
| AUB statement row lookup and "mark matched" | Evidence → Reconciliation (SPEC-42) | PC-6; one row matches at most one payment |
| Evidence retention job | Evidence (scheduled) | PC-9; deletes images and OCR text only, never concern or payment records |

## 11. Acceptance criteria

| ID | Criterion |
|---|---|
| AC-41.01 | **Given** a submitted student id different from the session's student, **then** the concern is saved for the session's student only, or refused |
| AC-41.02 | **Given** a student at the enrollment Payment step, **when** they submit a bank-transfer concern, **then** a pop-up refuses it (E-5) |
| AC-41.03 | **Given** a file that is not a real JPG, PNG, or WEBP, or is over 5 MB, **then** it is refused and nothing is stored |
| AC-41.04 | **Given** OCR extracts ₱5,000.00, **then** no payment, allocation, or status change happens until an Officer verifies (E-1) |
| AC-41.05 | **Given** the monthly OCR limit is reached, **then** no Vision call is made and the Officer can still review and decide |
| AC-41.06 | **Given** the same image scanned twice, **then** one unit is used and the second scan reuses the result |
| AC-41.07 | **Given** an image already used in another concern, **then** `EXACT_IMAGE_DUPLICATE` shows and Verify asks for a written reason |
| AC-41.08 | **Given** a reference already on a Verified payment, **then** Verify is refused |
| AC-41.09 | **Given** a selection with ₱3,000.00 outstanding, **when** the Officer verifies ₱3,000.01, **then** it is refused (E-4); handling per PC-4 |
| AC-41.10 | **Given** a verified ₱2,109.00 for Miscellaneous, **then** exactly ₱2,109.00 is allocated to Miscellaneous items, in the same transaction |
| AC-41.11 | **Given** Verify pressed twice (double click or retry), **then** one payment and one receipt number exist |
| AC-41.12 | **Given** an "online payment not showing" concern, **then** the Officer has no Verify button; only the link to "Check with PayMongo" |
| AC-41.13 | **Given** a Cashier, MIS Admin, or Accounting Admin, **then** they cannot verify, hold, or reject a concern (SPEC-02 §5.4) |
| AC-41.14 | **Given** a rejected concern, **then** no payment exists for it and the student sees the reason |
| AC-41.15 | **Given** a verified concern, **when** the email fails, **then** the payment, allocation, and receipt stay committed |
| AC-41.16 | **Given** any amount on this path, **then** it is handled in centavos or DECIMAL text, never float |
| AC-41.17 | **Given** any log line, **then** it has no credential, OCR full text, image content, or student personal data |
| AC-41.18 | **Given** a new bank-transfer concern, **then** OCR starts automatically with status `Queued`; if the monthly limit is reached it becomes `Skipped` and the Officer still reviews (PC-2) |
| AC-41.19 | **Given** good evidence but no matching AUB statement row, **then** Verify is refused and the concern can only go to Waiting for bank match (PC-6) |
| AC-41.20 | **Given** one AUB statement row already matched to a payment, **then** it cannot be matched to a second concern |
| AC-41.21 | **Given** a concern undecided for 3 working days (time in Waiting for bank match excluded), **then** it is highlighted as overdue and nothing else changes (PC-3) |
| AC-41.22 | **Given** a concern On Hold, **when** the student adds a new image, **then** both images are kept and OCR runs on the new one (PC-5) |
| AC-41.23 | **Given** a PDF file, **then** it is refused with a pop-up "Please upload a JPG, PNG, or WEBP image" (PC-8) |
| AC-41.24 | **Given** the retention period has passed (PC-9), **then** the image and OCR text are deleted, while the concern record, image hash, decision, and payment remain |
| AC-41.25 | **Given** a transfer larger than the selection, **then** Verify is refused and the Officer can only Hold and ask the student to widen the selection, unless the student has nothing else outstanding (PC-4) |
| AC-41.26 | **Given** a bank-transfer concern whose proof is from GCash, BDO, or any channel other than HelloMoney Pay Bills or AUB branch walk-in, **then** the Officer can only answer "not a supported channel; pay online by QR Ph" and nothing is posted (PC-7a superseded) |

## 12. Decisions

| ID | Question | Answer |
|---|---|---|
| PC-1 | Concern types | **APPROVED 2026-11-22:** the four in §4 (Bank transfer, Online payment not showing, Billing question, Other). Online ones are never posted from a screenshot |
| PC-2 | When does OCR run? | **APPROVED 2026-11-22: automatically after submission** (OC-2); the Officer can retry a failed scan once |
| PC-3 | When is a concern overdue? | **APPROVED 2026-11-22: after 3 working days**, highlighted only (§7) |
| PC-4 | Transfer larger than the selected fees' balance | **APPROVED 2026-11-22:** Hold and ask the student to widen the selection first; excess to "Needs attention" only if nothing else is outstanding (§7.1-2) |
| PC-5 | Can the student add information to the same concern when On Hold? | **APPROVED 2026-11-22: yes**, one message and one image per Hold, all versions kept |
| PC-6 | Must a bank transfer match the AUB statement before Verify? | **APPROVED 2026-11-22: yes, required** (§7.1-5). Verify is BLOCKED until SPEC-42's statement import exists |
| PC-7 | Which channels may students use? | **APPROVED 2026-11-22, clarified 2026-11-24:** bank transfers are **AUB HelloMoney Pay Bills** or **AUB branch walk-in** (kiosk, then teller), both bills payments to Bestlink, which is Bestlink's only bank partner. Students using other banks or e-wallets pay **online by QR Ph** (SPEC-40) |
| PC-7a | A student sends from another bank or e-wallet (for example GCash by InstaPay) and the money **does arrive** in Bestlink's AUB account | **SUPERSEDED 2026-11-24 by the owner (SPEC-42 BR-7).** The AUB file never contains such transfers, and other banks and e-wallets are already covered by QR Ph (SPEC-40). The "Other bank or e-wallet" choice is removed; such proof is answered "not a supported channel" (AC-41.26). Previous answer, kept for history: APPROVED 2026-11-23: the form shows a third choice "Other bank or e-wallet (InstaPay into Bestlink's AUB account)" with a pop-up that AUB or HelloMoney is the official way. The concern is still reviewed and verified once the AUB statement shows the money, because the school already holds it; refusing it would leave real money unmatched |
| PC-8 | Accept PDF proofs? | **APPROVED 2026-11-22: images only** (JPG, PNG, WEBP) |
| PC-9 | How long are proof images kept? | **APPROVED 2026-11-23 as the default: RT-1 to RT-6 (§12.1).** Bestlink had no rule before (no concern system). Condition: confirm with Accounting and Bestlink's Data Protection Officer before go-live; their records policy replaces these periods if different |

### 12.1 Evidence retention (PC-9, APPROVED default from research; not legal advice)

What the research found (read 2026-11-22):
- The **Data Privacy Act** (RA 10173, §11(e)) and its IRR (§19(d)) say personal data must be kept only as long as necessary for its purpose, or as required by law, and then disposed of securely.
- The **Tax Code §235, as amended by the Ease of Paying Taxes Act** (RA 11976, 2024), requires books of accounts and other accounting records to be kept for **5 years**. It was 10 years under the older RR 17-2013.
- A proof image supports a posted payment, so for a **Verified** concern it is treated as a supporting accounting record. For a **Rejected** or **Answered** concern no money was posted, so the tax period does not apply.

| ID | Rule (APPROVED default, 2026-11-23) |
|---|---|
| RT-1 | **Verified concern:** the image(s) and OCR text are kept **5 years**, counted from the filing of the school's annual return for the year the payment was posted (Tax Code §235 as amended). Example: posted in 2026, return filed in April 2027, kept until April 2032 |
| RT-2 | **Rejected or Answered concern:** kept **1 year** after the decision, for disputes, then deleted |
| RT-3 | **Legal hold:** an open audit, dispute, or fraud case stops deletion until it is closed |
| RT-4 | Deletion removes **only** the image and OCR text, securely. The concern record (who, when, decision, reason), the image SHA-256 hash, the AUB match, and the payment stay; payments are never deleted (invariant 8) |
| RT-5 | A scheduled job does the deletion and writes an audit entry with counts only, no content |
| RT-6 | The privacy notice on the submit screen (§5 step 3a) states RT-1 and RT-2 |

## 13. Traceability

| This spec | Links to |
|---|---|
| E-4, §7.1, AC-41.09–41.11 | SPEC-30 LD-3, AC-30.19, S0-2c |
| §4 online type, AC-41.12 | SPEC-40 PG-1, PG-6, PG-8 |
| §4 billing question | SPEC-21 adjustments |
| §7.1-7 | SPEC-31 K-13, G-31.4 |
| PC-6, PC-7, PC-7a | SPEC-42 AUB reconciliation |
| PC-9, §12.1 | Data Privacy Act §11(e), IRR §19(d); Tax Code §235 as amended by RA 11976; SPEC-70 (audit) |
| E-2, E-3, AC-41.13 | SPEC-02 §5.4, SoD-4 |
| BPA process 6.0 | Payment Concern Handling |

## 14. Revision history

| Rev | Date | Change |
|---|---|---|
| 1 | 2026-11-22 | First DRAFT (SDD-T10). Sources read at `c8168cb`; no code or schema changed; no Vision call |
| 2 | 2026-11-22 | Owner answers PC-1 to PC-8. Added the Waiting for bank match state (PC-6), overdue and Hold rules, automatic OCR, AUB/HelloMoney channels, PC-7a, retention proposal §12.1 (PC-9) from research, AC-41.18 to AC-41.25. READY FOR APPROVAL |
| 3 | 2026-11-23 | PC-7a APPROVED (other-source transfers accepted once on the AUB statement). Added the owner's timing note: statement available 2–3 business days after transfer (§7, input to SPEC-42) |
| 4 | 2026-11-23 | **APPROVED** by the owner. PC-9 retention RT-1 to RT-6 adopted as the default, to confirm with Accounting and the DPO before go-live |
| 5 | 2026-11-24 | Fact update, no rule changed: AUB sends the file every business day, never more than 7 days apart, and payments show 2–3 business days later (client), so Waiting for bank match usually lasts 2–3 business days, at most about 7 days (§7). Still APPROVED |
| 6 | 2026-11-24 | **PC-7a SUPERSEDED** by the owner (SPEC-42 BR-7): bank transfers are HelloMoney Pay Bills or AUB branch walk-in only; other banks and e-wallets use QR Ph. §5 step 3, §9 screen, PC-7 wording; AC-41.26 added. Still APPROVED |
