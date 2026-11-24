# SPEC-40 — Online Payment (PayMongo QR Ph)

| Field | Value |
|---|---|
| Spec ID | SPEC-40 |
| Status | **APPROVED** by the project owner on 2026-11-22, revision 6. All decisions PG-1 to PG-8 answered. Live calls stay blocked until G0 and P1 (O-9) |
| Owning service | Payment Gateway (SPEC-00 §7, service 5). Posting and allocation stay with Payment & Ledger (SPEC-30); the receipt with Collections & Cashier (SPEC-31) |
| Revision | 6 — 2026-11-22 |
| Task | SDD-T09 (documentation only; no code, schema, or database changed; **no PayMongo call made**) |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. **No live PayMongo call, no live payment** until both are approved (SPEC-00 O-8) |
| Sources read | `rebuild/future-payment-system` @ `c8168cb`: `api/paymongo/create-qr-payment.php`, `create-checkout.php`, `webhook.php`, `status.php`; `api/payment-webhook.php` (deprecated); `includes/paymongo/PayMongoService.php`, `PayMongoWebhookSecurityService.php`; `includes/PaymentValidationService.php`; `config/paymongo.php`; `student-portal/api/check-payment-status.php`, `cancel-payment.php`; migration `enable_paymongo_live_qrph.sql`; `docs/payment-rebuild/BR04_WEBHOOK_AND_JOB_VERIFICATION.md`; test names `tests/payment-paymongo-*`; PayMongo public developer documentation (QR Ph API, QR expiry, payment intent statuses, cancel a payment intent), read 2026-11-22; BPA `docs/bpa/README.md` @ `3404bd6` (PAY-3, PAY-6, SET-4, SET-9); FS-09 rules 10, 14, 15; SPEC-00 rev 5, SPEC-02 rev 4, SPEC-30 rev 4 (L-6, L-7, L-11, L-12, §5.1, §6), SPEC-31 rev 3 (K-13, K-14, pool F of DG-08.1) |

---

## 1. Purpose and scope

SPEC-40 defines how a student pays online with **QR Ph through PayMongo**: creating the payment attempt and its QR code, waiting for PayMongo's signed webhook, posting the payment exactly once, and what happens when a QR expires, a webhook is late or missing, or the same fees are paid twice.

**In scope:** the online payment attempt and its states; QR Ph creation; the webhook (signature, environment, idempotency, amount check); late and missing webhooks; test and live separation; the student's pay, status, and cancel screens (as PMS API behaviour); MIS Admin's PayMongo configuration (keys and webhook, technical only).

**Out of scope, owned elsewhere:**
- Allocation rules and the posting contract: SPEC-30 (this spec calls `postPayment`).
- The processing fee (passed to the student or absorbed by the school): SPEC-12.
- The digital receipt after posting: SPEC-31 (K-13, K-14).
- Bank-transfer evidence and OCR: SPEC-41. AUB bank reconciliation: SPEC-42.
- Refunding money through PayMongo: not done by the PMS. A wrong online posting is reversed in the PMS (SPEC-30 §8, RV-7); returning money is SPEC-21 or done by Accounting in the PayMongo dashboard.
- How the external Student Portal authenticates the student to the PMS: SPEC-90 (contract). This spec states only what the PMS must check.

## 2. Rules that already bind this spec (APPROVED)

| ID | Rule | Source |
|---|---|---|
| O-1 | **Online payment is post-enrollment only.** The student pays through the Student Portal account, issued after official enrollment | FS-09 rule 14; SPEC-00 actors |
| O-2 | The student **chooses the items** to pay, including the tuition excess above the EJA grant | FS-09 rule 14; SPEC-30 L-11 |
| O-3 | The online amount equals **exactly** the outstanding balance of the selected items: never more, never less, never enrollment priority. A student who can pay only part selects fewer items. The backend enforces it; the Portal UI is not trusted | FS-09 rule 15; SPEC-30 L-12, AC-30.07, AC-30.08 |
| O-4 | PayMongo's charge must match the attempt **exactly in centavos**, in PHP | SPEC-30 L-7 |
| O-5 | The idempotency key for posting is the attempt's `reference_number`; a payment is posted **exactly once** | SPEC-30 L-6; project invariant 3 |
| O-6 | A redirect or PayMongo "accepted" is **not** proof of payment. Only a verified signed webhook (or a server-side provider check, PG-6) can lead to posting | Project instructions §5 |
| O-7 | Webhook signatures are verified on the **raw request body**; duplicate, replayed, delayed, and out-of-order events are handled | Project instructions §5 |
| O-8 | **Strict test and live separation**: keys, webhook secrets, and attempts carry their environment; an event can only affect an attempt of the same environment | Project instructions §5 |
| O-9 | **No live PayMongo call** and no live processing until G0 and P1 are approved | SPEC-00 O-8; Project instructions §10 |
| O-10 | Every Verified online payment gets a receipt number from the shared series and a digital receipt. An email failure never undoes a posted payment | SPEC-31 K-13, K-14, RC-4; project invariant 13 |
| O-11 | Billing never demands payment: every online payment is student-initiated | BPA SET-4, SET-9; SPEC-20 B-12 |
| O-12 | MIS Admin configures PayMongo (keys, webhook, channels) and has **no financial authority** | SPEC-02 RB-6 |
| O-13 | No banners. Errors and results are pop-up dialogs with safe messages | Owner UI rule |
| O-14 | **QR Ph is the only online channel.** The student pays by scanning the QR with any bank or e-wallet app that supports QR Ph (for example BPI, BDO, AUB, GCash, Maya). The PMS does not choose or limit the bank | **PG-1, APPROVED 2026-11-22** |
| O-15 | **The same fees are never paid twice.** Idempotency stops one PayMongo payment from posting twice; §4.1 stops two different payments for the same fees | **PG-4, APPROVED 2026-11-22** (owner: double payment is not allowed) |

## 3. What exists today (ACTUAL)

| Area | ACTUAL | Evidence |
|---|---|---|
| Who can pay | Only a logged-in user with role `student` and the `student_portal` module. The student is resolved from the session (`students.user_id`); a submitted `student_id` that differs is refused (403). CSRF required; 5 attempts per minute per user | `create-qr-payment.php` §1 |
| Channels | **QR Ph** through a Payment Intent with a QR payment method (test and live). **GCash, Maya, Card** through PayMongo Hosted Checkout, **test mode only**; live refuses them | `create-qr-payment.php`; `PaymentChannelService` |
| QR lifetime | **10 minutes** (`expiry_seconds = 600`), stored as `payments.expires_at`. Hosted checkout sessions have no expiry and must be expired explicitly | `create-qr-payment.php:12` |
| Attempt record | A `payments` row with `transaction_type = 'Online'`, status `Pending`, `reference_number = PM-<time>-<random>`, `gateway_environment`, amount, processing fee, `checkout_total`. The row is committed **before** calling PayMongo; if PayMongo fails, the row is marked `Failed` | `create-qr-payment.php` §4–6 |
| One active attempt | A second Pending, unexpired attempt for the **same billing target** returns 409 "You already have an active payment attempt for this fee" | `create-qr-payment.php` §3 |
| Amount rules | Allocation modes `ENROLLMENT_PRIORITY` (default) and `SPECIFIC_ITEM`; **partial amounts allowed**; ₱1,000 minimum when the balance is ₱1,000 or more; tuition category **refused** online; float comparisons | `PaymentValidationService::validatePaymentRequest` |
| Provider idempotency | `Idempotency-Key: <reference_number>` sent when creating the Payment Intent. Amount converted with `(int) round($amount * 100)` (float) | `PayMongoService::createPaymentIntent` |
| Webhook endpoint | `api/paymongo/webhook.php`. The old `api/payment-webhook.php` returns **410 Gone** | both files |
| Signature | HMAC-SHA256 of `timestamp + "." + raw body` with the environment's secret; `te=` for test, `li=` for live; constant-time compare; timestamps more than 300 s in the future refused; old timestamps accepted (PayMongo retries keep the original) | `PayMongoWebhookSecurityService::verifySignature` |
| Environment | The event's `livemode` picks the secret; the attempt's `gateway_environment` must equal the event's environment | `webhook.php` |
| Events handled | `payment.paid` (by Payment Intent id), `checkout_session.payment.paid` (test only; session id and reference must match), `payment.failed` (test QR: noted, attempt stays payable; otherwise Failed), `qrph.expired` / `qr.expired` (Pending → Expired). Others: acknowledged and ignored | `webhook.php` |
| Posting | One DB transaction: lock the attempt row; already Verified → acknowledge; status must be Pending **or Expired**; reference present; channel and environment checked; amount equal in centavos and currency PHP; event id inserted into `paymongo_transactions` (unique, `INSERT IGNORE`: duplicate → acknowledge); then `InProcessPaymentLedger::postPayment` (S0-2a) | `webhook.php`; SPEC-30 §5.1 |
| Test vs live | A **test** payment becomes Verified **without allocation** (technical only). Only a **live** payment is allocated, audited (`PAYMONGO_LIVE_PAYMENT_SETTLED` via the audit outbox), and notified | `webhook.php` |
| Late payment | A `payment.paid` after the QR's expiry is **still posted**; the late arrival is only logged | `webhook.php` (expiry block) |
| Missing webhook | No job asks PayMongo about attempts that never got a webhook. `getPaymentIntent()` exists but nothing calls it for this | repo search |
| Status poll | `student-portal/api/check-payment-status.php` reports the attempt status and **writes** `payment_status = 'Expired'` directly when the QR passed its expiry | lines 74–91 |
| Cancel | `student-portal/api/cancel-payment.php` marks a Pending attempt `Cancelled` **in the PMS only**. For QR Ph it does **not** cancel the Payment Intent at PayMongo, so the QR stays payable until its 10 minutes end. (For a test hosted checkout it expires the session first) | lines 124–146 |
| Receipt | Online payments get **no** receipt number today | SPEC-31 G-31.4 |
| Config | Keys and webhook secrets from `.env` (`PAYMONGO_PK/SK/WHSEC_TEST/LIVE`); the mode (`test`/`live`) and live channels from `payment_gateway_settings`; MIS Admin pages for credentials and status | `config/paymongo.php`; `api/mis_admin/paymongo-credential.php` |
| Deployed evidence | Webhook registration, secrets mapping, and duplicate-event behaviour **in a deployed environment are PENDING** (no evidence) | BR-04 note |
| Tests | Regression scripts exist for QR Ph, channel status, hardening, webhook signature, and webhook-to-ledger on MariaDB. **Not run** for this spec | `tests/payment-paymongo-*`, `tests/payment-mis4i-paymongo-qrph-regression.php` |

### 3.1 Gaps between ACTUAL and the approved rules

| Gap | Rule | Fixed by |
|---|---|---|
| G-40.1 Online defaults to enrollment priority and accepts partial amounts | O-1, O-3 | Build: `SELECTED_ITEMS` only, exact total (SPEC-30 G-30.1) |
| G-40.2 Tuition cannot be paid online | O-2 | FS-T15 (SPEC-30 G-30.9) |
| G-40.3 Float in validation and in the centavo conversion for PayMongo | Project invariant 1 | Build: centavos end to end |
| G-40.4 The status poll writes `payments` directly | SPEC-30 "one writer" (S0-2e) | Build: expiry through the Ledger's Pending-status command |
| G-40.5 QR creation writes `payments` directly | SPEC-30 (S0-2d) | Build: the Gateway owns attempts; the Ledger owns posted payments |
| G-40.6 No check for a webhook that never arrives | O-6 | Decision PG-6 |
| G-40.7 No receipt for online payments | O-10 | SPEC-31 build (G-31.4) |
| G-40.8 Paying the same fees twice (late QR plus a new QR) is not handled | O-3, O-5 | Decision PG-4 |
| G-40.9 The student pages live inside this repository (`modules/student-portal`), while SPEC-00 puts the Student Portal outside the PMS | SPEC-00 O-1 | SPEC-90 contract; until then the in-repo pages act as the Portal's client |
| G-40.10 Cancelling a QR (or starting a new one) leaves the old QR payable at PayMongo: the same fees can be paid twice | O-15 | §4.1 DP-2 (cancel the Payment Intent at PayMongo first) |

## 4. Flow (TARGET)

```mermaid
sequenceDiagram
    autonumber
    actor S as Student
    participant SP as Student Portal
    participant GW as Payment Gateway
    participant PM as PayMongo
    participant L as Payment & Ledger
    participant R as Collections & Cashier (receipt)
    S->>SP: pick the fees to pay
    SP->>GW: create attempt (student from the session, items)
    GW->>GW: check: enrolled, items outstanding, total = exact sum, no other active attempt
    GW->>GW: save attempt Pending (reference number, environment, total in centavos)
    GW->>PM: Payment Intent + QR Ph method (Idempotency-Key = reference)
    PM-->>GW: QR image
    GW-->>SP: QR, amount, expiry
    S->>PM: scans and pays in the banking or e-wallet app
    PM->>GW: signed webhook payment.paid
    GW->>GW: verify signature (raw body), environment, event id, amount in centavos
    GW->>L: postPayment (reference = idempotency key)
    L-->>GW: posted (or the first result, if replayed)
    L->>R: payment.posted
    R-->>SP: digital receipt and notice
    SP-->>S: "Payment received" pop-up and receipt
```

| ID | Rule |
|---|---|
| FL-1 | The Portal sends the selected items; the PMS computes the total from the items' outstanding balances (centavos) and never takes an amount from the browser as truth (O-3) |
| FL-2 | The student is taken from the authenticated session or delegated identity, never from a submitted student id (ACTUAL check kept) |
| FL-3 | The attempt is saved before calling PayMongo, and marked `Failed` (with the failing step) if PayMongo cannot create the QR (ACTUAL kept) |
| FL-4 | The Portal shows the QR with a countdown and polls status; the poll only **reads**, it never changes the attempt (G-40.4) |
| FL-5 | The processing fee, if any, is shown before the QR is created; `checkout_total` = items total + fee (SPEC-12). Allocation uses the items total only |
| FL-6 | On posting, the receipt number is taken and the digital receipt sent (O-10); the email is sent after the commit |

### 4.1 One payable QR at a time: no double payment (O-15)

| ID | Rule |
|---|---|
| DP-1 | A student has **at most one payable QR** at any time, whatever fees it covers (PG-5) |
| DP-2 | To cancel a QR, or before making a new one, the PMS first **cancels the Payment Intent at PayMongo** (server-side, secret key). Only when PayMongo confirms does the attempt become `Cancelled`. If PayMongo says it is already paid, the payment is posted instead; if PayMongo cannot be reached, the student sees the existing QR again and nothing new is created |
| DP-3 | An **expired QR cannot be paid**: PayMongo refuses payment after the expiry, so the student makes a new QR (PG-3) |
| DP-4 | While a QR is payable, its fees are **locked at the Cashier**: the Cashier sees a pop-up "This fee has a pending online payment until hh:mm" and cannot collect those fees until the QR is paid, expired, or cancelled. Other fees can still be paid at the counter |
| DP-5 | **Safety net (APPROVED 2026-11-22):** if, despite DP-1 to DP-4, PayMongo confirms a payment for fees that are already paid, the PMS posts only what is still owed and puts the rest on **"Needs attention"** for the Accounting Officer, who returns it under the SPEC-21 refund rules. The money is never left unrecorded |

Why idempotency alone is not enough: the `reference_number` and the webhook event id stop **the same** PayMongo payment from being posted twice (O-5). They cannot stop **two different** payments (two QRs, or a QR plus cash at the Cashier) for the same fees. DP-1 to DP-4 close those paths.

## 5. Attempt states

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Pending : attempt saved, QR created
    [*] --> Failed : PayMongo could not create the QR
    Pending --> Verified : signed payment.paid, checks pass, posted
    Pending --> Expired : QR lifetime over (or qrph.expired)
    Pending --> Cancelled : PayMongo confirms the intent is cancelled (DP-2)
    Pending --> Failed : payment.failed (live)
    Expired --> Verified : paid before expiry, webhook late (flagged late, PG-3)
    Verified --> Reversed : Officer reversal (SPEC-30 §8)
```

- Only `Pending` attempts change state through the Gateway; `Verified` is reached only through the Ledger.
- **Late** means: the student paid **before** the QR expired, but the webhook arrived **after** the PMS marked it Expired. It is posted and flagged "late" for the Officer; it is never cancelled or refused (PG-3).
- A `Cancelled` attempt cannot be paid: PayMongo already cancelled its intent (DP-2).

## 6. Webhook rules

| ID | Rule |
|---|---|
| WH-1 | Read the raw body first; verify the HMAC signature with the secret of the environment named in the event; constant-time compare; refuse timestamps far in the future (ACTUAL) |
| WH-2 | The attempt's environment must equal the event's environment; a test event can never touch a live attempt (O-8) |
| WH-3 | Find the attempt by Payment Intent id (QR Ph). Unknown attempt → reject (PayMongo retries; the event is logged for the Officer) |
| WH-4 | Currency must be PHP and the amount must equal `checkout_total` in centavos (O-4) |
| WH-5 | One transaction: lock the attempt, record the event id as unique (duplicate → acknowledge, do nothing), post through the Ledger with the reference as idempotency key, write the audit outbox row (O-5) |
| WH-6 | **Test** environment: Verified without allocation and without a receipt from the live series (technical check only). **Live**: allocated, receipt, notice |
| WH-7 | Out of order: `payment.failed` or `expired` after `paid` changes nothing (only Pending rows change) |
| WH-8 | The response to PayMongo is a short JSON; no internal detail is returned or logged (no keys, payloads, or student data in logs) |

## 7. Missing or late webhooks (TARGET, see PG-3, PG-6)

| ID | Rule |
|---|---|
| MW-1 | An attempt still `Pending` or recently `Expired` with no webhook is checked with PayMongo **server-side** (Payment Intent status, secret key, same environment). "Paid" there goes through the same posting path as WH-4 and WH-5, with the Payment Intent as evidence instead of a webhook |
| MW-2 | **Automatic check** every 15 minutes for attempts from the last 24 hours that are still Pending or Expired (PG-6) |
| MW-3a | **"Check with PayMongo" button** for the Accounting Officer, for a student who is already at Accounting saying "I paid". It runs the **same** check as MW-1, right away. The Officer never decides that a payment is paid: PayMongo's answer decides, and a screenshot is never proof (PG-6) |
| MW-3b | Button placement (PG-8, APPROVED): the detail panel of a Pending or Expired online attempt on **Payment History & Ledger**, next to "Request reversal" (SPEC-30 H-4), with a filter "Online: waiting for PayMongo". Results are pop-ups: "Paid at PayMongo: posted, receipt issued" or "Not paid at PayMongo: nothing changed" |
| MW-3c | Both run in test mode only until G0 and P1 approve live calls (O-9). Every run and every button press is audited (who, which attempt, PayMongo's answer) |
| MW-3 | Nothing posts from the student's redirect or from the Portal (O-6) |

## 8. Test and live

| ID | Rule |
|---|---|
| EV-1 | Two key sets and two webhook secrets, from the environment file, never from the database or the browser (ACTUAL) |
| EV-2 | The mode switch (`gateway_mode`) is changed only by MIS Admin, audited, and only after G0 and P1 approval for live (O-9). The `enable_paymongo_live_qrph.sql` script stays unused until then |
| EV-3 | Every attempt stores its environment; reports separate test from live; test payments never reach financial totals |
| EV-4 | **Never pay a test QR with real money.** PayMongo test QR codes are real QR Ph codes; test payments are confirmed with PayMongo's test tools and signed test webhooks only |

## 9. Screens (TARGET; Figma frame before the build task)

| Screen | Content |
|---|---|
| Pay online (Student Portal) | Outstanding items with checkboxes (including tuition excess); total updates from the selection; processing fee shown if any; "Pay with QR Ph" |
| QR | QR image, exact amount, countdown, "Cancel"; status pop-ups: "Payment received" (with receipt link), "QR expired, create a new one", "Something went wrong, nothing was charged" |
| Payment history (Portal) | Online attempts with status; Verified ones link to the receipt |
| MIS Admin: PayMongo | Key and webhook status per environment (never the secret values), channel switches, last connection test (ACTUAL page kept) |
| Accounting Officer | Online payments list with environment, status, late flag, and (PG-4) overpayments needing attention |

## 10. Contracts and events

| Contract or event | Direction | Counterpart | Status |
|---|---|---|---|
| Create attempt (student, items) | In | Student Portal (via API gateway, SPEC-90) | ACTUAL in-repo page; TARGET `/api/v1` contract |
| Attempt status (read only) | In | Student Portal | ACTUAL (writes today, G-40.4) |
| Payment Intent, QR Ph method, attach | Out | PayMongo (test only until O-9) | ACTUAL |
| Signed webhook | In | PayMongo | ACTUAL |
| Payment Intent status check | Out | PayMongo | TARGET (PG-6) |
| `postPayment` | Out | Payment & Ledger | ACTUAL (S0-2a, in-process) |
| `payment.posted` | Out (via Ledger) | Collections & Cashier (receipt), Billing (payment step complete), Notification | PROPOSED (SPEC-30 §10) |

## 11. Acceptance criteria

| ID | Given / When / Then |
|---|---|
| AC-40.01 | **Given** a student who is not yet officially enrolled for the term, **when** they ask for a QR, **then** it is refused (O-1) |
| AC-40.02 | **Given** selected items with outstanding ₱1,500.00 and ₱609.00, **then** the QR is for exactly ₱2,109.00 plus any processing fee; a request with another amount is refused (O-3) |
| AC-40.03 | **Given** the tuition excess selected, **then** it can be paid online (O-2) |
| AC-40.04 | **Given** a submitted student id different from the session's student, **then** the request is refused |
| AC-40.05 | **Given** a webhook with a bad signature, a missing signature, or a test signature for a live attempt, **then** nothing changes |
| AC-40.06 | **Given** the same `payment.paid` event delivered three times, **then** one payment is posted and one receipt number is used |
| AC-40.07 | **Given** a `payment.paid` for 1 centavo more or less than `checkout_total`, **then** nothing is posted |
| AC-40.08 | **Given** `payment.failed` arriving after `payment.paid`, **then** the payment stays Verified |
| AC-40.09 | **Given** a test-mode payment, **then** it is Verified without allocation, with no live receipt number, and excluded from financial totals |
| AC-40.10 | **Given** the status poll after the QR expired, **then** it reports Expired and writes nothing itself |
| AC-40.11 | **Given** the student's redirect or browser says "paid" but no verified webhook or provider check, **then** nothing is posted |
| AC-40.12 | **Given** a posted online payment, **when** the email fails, **then** the payment, allocation, and receipt stay committed |
| AC-40.13 | **Given** any amount on the online path, **then** it is handled in centavos or DECIMAL text, never float |
| AC-40.14 | **Given** an MIS Admin, **then** they can view key and webhook status but never secret values, and cannot post, verify, or reverse any payment |
| AC-40.15 | **Given** a webhook or log line, **then** it contains no key, secret, full payload, or student personal data |
| AC-40.16 | **Given** a payable QR, **when** the student asks for another QR, **then** the PMS cancels the first at PayMongo before creating the new one, or shows the first again if PayMongo cannot confirm |
| AC-40.17 | **Given** a cancelled QR, **then** PayMongo's Payment Intent is cancelled, so the old QR cannot be paid |
| AC-40.18 | **Given** a fee inside a payable QR, **when** the Cashier tries to collect it, **then** a pop-up says it has a pending online payment and nothing is posted |
| AC-40.19 | **Given** a payment made before expiry whose webhook arrives after the attempt was marked Expired, **then** it is posted once and flagged "late" |
| AC-40.21 | **Given** an Officer presses "Check with PayMongo" on an Expired attempt that PayMongo reports as paid, **then** it is posted once (flagged late) and the press is audited; **given** PayMongo reports not paid, **then** nothing changes |
| AC-40.20 | **Given** a test-mode QR, **then** it is never paid with real money; test confirmations use signed test webhooks only |

## 12. Decisions needed

| ID | Question | Options | Answer |
|---|---|---|---|
| PG-1 | Which online channels? | QR Ph only / also GCash, Maya, Card through Hosted Checkout | **APPROVED 2026-11-22: QR Ph only** (O-14). Any bank or e-wallet app that supports QR Ph can pay it. The test-only Hosted Checkout code is removed |
| PG-2 | How long is a QR valid? | 10 minutes (ACTUAL) / longer | **APPROVED 2026-11-22: 10 minutes** |
| PG-3 | An expired QR, and a payment whose webhook arrives after expiry | — | **APPROVED 2026-11-22 (modified):** an expired QR cannot be used; the student makes a new one (DP-3). A payment made before expiry whose webhook comes late is **posted and flagged "late"**, never cancelled |
| PG-4 | Can the same fees be paid twice? | — | **APPROVED 2026-11-22: never** (O-15). Prevented by §4.1 DP-1 to DP-4. Safety net DP-5 **APPROVED 2026-11-22** |
| PG-5 | How many payable QRs can a student have? | One per billing target (ACTUAL) / one per student | **APPROVED 2026-11-22: one per student** (DP-1), with the old one cancelled at PayMongo first (DP-2) |
| PG-6 | A webhook never arrives. How do we find out the student paid? | Automatic check / Officer button / both | **APPROVED 2026-11-22: both** (MW-2, MW-3a) |
| PG-7 | Can the student cancel a QR before paying? | Yes / no | **APPROVED 2026-11-22: yes**, through DP-2 (cancelled at PayMongo first) |
| PG-8 | Where does the Officer's "Check with PayMongo" button live? | Payment History & Ledger / Payment Concerns / Student SOA | **APPROVED 2026-11-22:** in the **detail panel of an online attempt** (status Pending or Expired) on **Payment History & Ledger** (`pages/accounting/payment-history-ledger-system.php`), next to "Request reversal" (SPEC-30 H-4), plus a filter "Online: waiting for PayMongo". When SPEC-41 is written, a payment concern about an online payment links to the same panel |

## 13. Traceability

| Item | Link |
|---|---|
| Parent specs | SPEC-00 rev 5 (S-10, O-8, F-flows); SPEC-02 rev 4 (RB-6, MIS); SPEC-30 rev 4 (L-6, L-7, L-11, L-12, §5.1, §6, §8); SPEC-31 rev 3 (K-13, K-14, DG-08.1 pool F); SPEC-21 rev 5 (A-8, if PG-4 is approved) |
| Decisions used | FS-09 rules 10, 14, 15; S0-2a (webhook on the Ledger contract) |
| BPA requirements | PAY-3 (superseded by FS-09 rule 15: exact amount, no partial online), PAY-6, SET-4, SET-9 |
| Build tasks (to plan) | `SELECTED_ITEMS` online with exact total (G-40.1); FS-T15 online tuition excess (G-40.2); centavos (G-40.3); Gateway-owned attempts and read-only poll (G-40.4, G-40.5, S0-2d, S0-2e); provider check job (PG-6); duplicate handling (PG-4); online receipt (SPEC-31) |
| Tests | NOT TESTED (documentation). Existing `tests/payment-paymongo-*` not run for this spec. AC-40.01 to AC-40.21. Deployed webhook evidence PENDING (BR-04) |

## 14. Revision history

| Revision | Date | Change |
|---|---|---|
| 6 | 2026-11-22 | **APPROVED** by the owner |
| 5 | 2026-11-22 | Owner approved PG-8 (button on Payment History & Ledger). Status READY FOR APPROVAL |
| 4 | 2026-11-22 | Owner chose PG-6 = automatic check plus the Officer button (MW-2, MW-3a to MW-3c). PG-8 (button placement) added as PROPOSED. AC-40.21 |
| 3 | 2026-11-22 | Owner approved the DP-5 safety net |
| 2 | 2026-11-22 | Owner answers PG-1 (QR Ph only), PG-2 (10 minutes), PG-3 (expired QR unusable; late webhook posted and flagged), PG-4 (no double payment), PG-5 (one QR per student), PG-7 (cancel allowed). New §4.1 DP-1 to DP-5, G-40.10 (cancel is PMS-only today), EV-4 (never pay test QRs), AC-40.16 to AC-40.20. PayMongo public docs used for expiry and cancel behaviour |
| 1 | 2026-11-22 | First draft (SDD-T09) |
