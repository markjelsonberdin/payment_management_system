# S0-2a: Ledger Posting Contract, with the PayMongo Webhook as First Caller (Report)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Authorization | Owner task S0-2a, 2026-11-17: one task; local `_test` database only; commit locally; push only after owner approval |
| Branch / base | `ledger/s0-2a-posting-contract` from `origin/rebuild/future-payment-system` **`38b91bd`** ("D-1c follow-up …"). Nothing to `main` (`80dcc2b`). |
| Read first | BOUNDARY_VIOLATIONS V-01, V-02, V-03; EXTRACTION_PLAN S0-2; ADR-001 financial-invariant rules 1–7; `origin/arch/logical-system-architecture` (PR #24): API_CONTRACT_CATALOGUE §4 (`postPayment`), DATA_OWNERSHIP_MATRIX R1, R4, R6 and the owner table (`paymongo_transactions` = Payment Gateway) |
| Schema | **No change.** No new table, column, key or trigger. |
| Servers | MariaDB **11.8.8** (`innodb_snapshot_isolation` ON, production `sql_mode`, `+08:00`) for all results below. PHP 8.2.12 CLI. |

Labels: **ACTUAL** = seen in the code or the database. **PROPOSED** = a design choice that needs your OK. **NOT TESTED** = not run.

## 1. Writer inventory on the base `38b91bd` (ACTUAL)

Every statement that writes `payments`, found with a repository-wide search (vendor and tests excluded). D-1b moved the cashier walk-in from the page into `CashierWalkInPaymentService`, so V-01's cashier line `payment-collection-portal.php:227` is now the service line below.

| # | File:line (base) | Statement | Context | Transaction owner |
|---|---|---|---|---|
| 1 | `modules/payment/api/paymongo/create-qr-payment.php:169` | `INSERT` Pending online attempt | Gateway | its own (`beginTransaction` :105 → `commit` :192) |
| 2 | `create-qr-payment.php:231` | `UPDATE` `checkout_session_id`, `payment_intent_id` | Gateway | none (auto-commit, after :192) |
| 3 | `create-qr-payment.php:289` | `UPDATE` `payment_intent_id` (+ `payment_method_id`) | Gateway | none (auto-commit) |
| 4 | `create-qr-payment.php:325` | `UPDATE` → `Failed` when set-up fails | Gateway | none (auto-commit, in `catch`) |
| 5 | `modules/payment/api/paymongo/webhook.php:134` | `UPDATE` remark "test attempt failed" (Pending only) | Gateway | none (auto-commit) |
| 6 | `webhook.php:147` | `UPDATE` → `Failed` (Pending only) | Gateway | none (auto-commit) |
| 7 | `webhook.php:164` | `UPDATE` → `Expired` + remark (Pending only, same environment) | Gateway | none (auto-commit) |
| 8 | `webhook.php:242` | `UPDATE` `payment_intent_id` (test hosted Checkout) | Gateway | the webhook's posting transaction (:193) |
| 9 | `webhook.php:297` | `UPDATE` → `Verified`, then allocation (:308) | Gateway | the webhook's posting transaction (:193) |
| 10 | `modules/payment/includes/InternalPendingPaymentService.php:34` | `INSERT` Pending | Gateway | none. **No caller exists in the repository (dead code).** |
| 11 | `InternalPendingPaymentService.php:75` | `UPDATE` `reference_number` | Gateway | none. **No caller (dead code).** |
| 12 | `modules/payment/includes/CashierWalkInPaymentService.php:141` | `INSERT` Verified walk-in, then allocation | Cashier | the service (`beginTransaction` :85 → `commit` :159) |
| 13 | `modules/payment/includes/PaymentConcernService.php:178` | `UPDATE` linked concern payment → `Verified` | Evidence | `verifyConcern` (:114 → :200) |
| 14 | `PaymentConcernService.php:190` | `INSERT` Verified concern payment | Evidence | `verifyConcern` (:114 → :200) |
| 15 | `modules/student-portal/api/cancel-payment.php:130` | `UPDATE` → `Cancelled` (Pending only) | Student Portal (frozen) | its own (:91 → :143) |
| 16 | `modules/student-portal/api/check-payment-status.php:85` | `UPDATE` → `Expired` (Pending, past expiry) | Student Portal (frozen) | none (auto-commit) |
| 17 | `modules/student-portal/api/resume-payment.php:78` | `UPDATE` → `Expired` (Pending only) | Student Portal (frozen) | none (auto-commit) |
| 18 | `resume-payment.php:210` | `UPDATE` session, intent, `reference_number` | Student Portal (frozen) | none (auto-commit) |

- `payment_allocations` has **one** writer: `PaymentAllocationService.php:150` (ACTUAL). The trigger `after_payment_allocations_insert` then updates `billing_items.paid_amount` (V-02, allowed by R6).
- **After S0-2a:** writers 5–9 are gone from `webhook.php`. The webhook has **0** direct `payments` writes (checked with the same search). The other 13 stay for S0-2b and later (§6).

## 2. The contract

File `modules/payment/includes/ledger/PaymentLedgerPosting.php` (interface, commands, result, error, money helper). Implementation: `modules/payment/includes/ledger/InProcessPaymentLedger.php`.

```php
interface PaymentLedgerPosting
{
    /** Post once per idempotency key. Replay = first result (replayed = true). Same key, other body = 409. */
    public function postPayment(PostPaymentCommand $command): LedgerPostingResult;

    /** Pending-only status change. Returns the rows changed (0 = nothing was still Pending). */
    public function changePendingStatus(PendingStatusChangeCommand $command): int;
}

new PostPaymentCommand(
    source: PostPaymentCommand::SOURCE_GATEWAY,   // CASHIER / CONCERN exist but are refused until S0-2b / S0-2c
    idempotencyKey: 'PM-…',                       // the attempt's payments.reference_number
    studentId: 850, billingId: 1,
    amount: '500.00',                             // DECIMAL string; float is a TypeError
    providerTotalCentavos: 51140,                 // what PayMongo charged
    actorUserId: null                             // null = the system (webhook)
);

new PendingStatusChangeCommand(MARK_FAILED | MARK_EXPIRED | NOTE_TEST_ATTEMPT_FAILED | ATTACH_PROVIDER_INTENT, …);
```

**Rules the implementation keeps (ACTUAL, tested):**

| Rule | How |
|---|---|
| Runs in the caller's transaction; never begins, commits or rolls back | Both methods refuse with `NO_ACTIVE_TRANSACTION` when `inTransaction()` is false. The file contains no `beginTransaction`, `commit` or `rollBack` (a source test checks this). |
| Explicit command, no `$_POST` or page arrays | Typed constructor; it validates before any database work |
| Money never float | The amount must be a string matching `^\d{1,8}(\.\d{1,2})?$`, > 0; it is held as integer centavos. A float is a `TypeError` (`strict_types`). Stored DECIMALs are read as strings and converted to centavos. |
| Allocation only through `PaymentAllocationService` | `postPayment` calls `allocatePayment()`; no allocation logic is copied |
| An allocation never exceeds the payment | The allocation service checks it. The Ledger checks the stored allocations again after allocating (sum ≤ amount, and = amount for a live payment), else `ALLOCATION_EXCEEDS_PAYMENT` |
| Only Pending rows change status | Every `changePendingStatus` statement has `payment_status = 'Pending'` (attach intent: `IN ('Pending','Expired')`) |

**Errors** (`LedgerPostingException::$errorCode`, `$httpStatus`): `INVALID_AMOUNT` 422, `INVALID_COMMAND` 422, `NO_ACTIVE_TRANSACTION` 500, `SOURCE_NOT_MOVED` 422, `PAYMENT_NOT_FOUND` 422, `IDEMPOTENCY_CONFLICT` **409**, `INVALID_STATE` 409, `POSTING_MISMATCH` 422, `ALLOCATION_EXCEEDS_PAYMENT` 422.

### Idempotency without a schema change (PROPOSED: please confirm)

The catalogue draft names the PayMongo **event id** as the key. It cannot be the Ledger's key without a schema change:
- the event id lives in `paymongo_transactions`, which the **Payment Gateway** owns (R1); the Ledger may not write it;
- a Ledger-owned key store would be a new table or key, which is a stop condition for this task.

So, for a gateway posting:

| Layer | Owner | What it stops | Status |
|---|---|---|---|
| **Ledger key = the attempt's `payments.reference_number`** (already `UNIQUE`). `postPayment` locks the row by it (`FOR UPDATE`): two identical posts run one after the other; the second sees `Verified` and gets the **first result** back, rebuilt from the posted rows; a different body gets 409. | Ledger | Posting one attempt twice, from any caller | new, ACTUAL |
| Event de-duplication: `INSERT IGNORE` into `paymongo_transactions` on the unique `webhook_event_id` | Gateway (stays in `webhook.php`) | The same PayMongo event processed twice | unchanged, ACTUAL |
| `Verified` check under the payment row lock, before any validation | Gateway (stays in `webhook.php`) | A second event for an already posted payment ("Already verified") | unchanged, ACTUAL |

**What this means:** "replay returns the first result" holds per payment attempt, and the event id is still de-duplicated by its owner. When the Ledger is extracted (HTTP), the request header `Idempotency-Key` will carry the same attempt reference. A separate Ledger idempotency table (event id → result) can be added then, with preflight, migration, validation and rollback, **only if you want the key to be the event id**. It is not needed for correctness today.

## 3. What changed in the webhook (behaviour kept)

| Item | Before | After | Same behaviour? |
|---|---|---|---|
| Signature on the raw body | `verifySignature($header, $rawPayload)` before any use of the event | unchanged | yes (the JSON is decoded first only to choose the test or live secret; unchanged) |
| Event de-duplication | `INSERT IGNORE paymongo_transactions` | unchanged, same place | yes |
| Lock order in the posting transaction | payment row → `paymongo_transactions` → payment update → billing → billing items → allocations | **unchanged** (the Ledger's `FOR UPDATE` re-locks the same, already locked payment row) | yes |
| Verified + allocation | SQL in the webhook | `postPayment()` | yes |
| Failed / Expired / test note | auto-committed single `UPDATE`s | `changePendingStatus()` inside a short transaction around that one statement (the Ledger refuses to run without one) | yes: one statement, committed the same way |
| New Checkout intent | `UPDATE` at :242 | `changePendingStatus(ATTACH_PROVIDER_INTENT)` at the same point | yes |
| **Amount check** | `abs((float) checkout_total - amount / 100) > 0.01` | integer centavos, **exact** | **No, on purpose (CLAUDE.md §7).** The old float check **accepted a charge 1 centavo short** (proved below). |
| Audit outbox, notification, responses | — | unchanged | yes |
| `PaymentAllocationService::allocatePayment` | `float $amountPaid` | `string\|float $amountPaid` (the Ledger passes a string; cashier and concerns still pass float until they move). Converted to centavos exactly as before. | yes |

**Proof of "same behaviour":** the new end-to-end webhook test was also run against the **old** `webhook.php` from `38b91bd` (file restored afterwards; `cmp` identical):
- With the 1-centavo check: the old code **FAILED** it. The old webhook posted a payment PayMongo charged at 511.39 for a 511.40 attempt.
- Without that one check: the old code **PASSED all 24 other checks** that existed then (the future-timestamp check was added afterwards).

## 4. Files changed

| File | Change |
|---|---|
| `modules/payment/includes/ledger/PaymentLedgerPosting.php` | **new**: interface, `PostPaymentCommand`, `PendingStatusChangeCommand`, `LedgerPostingResult`, `LedgerPostingException`, `LedgerMoney` |
| `modules/payment/includes/ledger/InProcessPaymentLedger.php` | **new**: the in-process Ledger |
| `modules/payment/api/paymongo/webhook.php` | five `payments` writes replaced by Ledger calls; exact centavo amount check; no float |
| `modules/payment/includes/PaymentAllocationService.php` | `allocatePayment` also accepts a DECIMAL string |
| `tests/payment-ledger-posting-contract-mariadb-regression.php` | **new**: contract test (57 checks incl. two-process race) |
| `tests/payment-paymongo-webhook-ledger-mariadb-regression.php` | **new**: the real webhook over HTTP on a local PHP server against `pms_payment_db_test` (26 checks) |
| `tests/helpers/ledger-posting-test-kit.php`, `tests/helpers/ledger-posting-race-worker.php` | **new**: fixtures ("S02A-TEST"), clean-up, race worker |
| `tests/payment-allocation-integrity-regression.php`, `tests/payment-mis4i-paymongo-qrph-regression.php`, `tests/payment-security-fixes-regression.php` | Source-pattern checks follow the moved code: the same rules are now checked in the Ledger file (allocation inside the caller's transaction; live-only allocation; expiry only in its own environment). No check was dropped. |

## 5. Tests and results (MariaDB 11.8.8, `innodb_snapshot_isolation` ON)

**Before the change (baseline on `38b91bd`, test DB recreated from this branch's setup).** Every `tests/*.php` was run once (81 files):
- **73 PASS**, including every money test (list below).
- `managed-billing-writer` PASS 24 when its DSN was set.
- **No money test failed before the change**, so no stop condition applied.
- Blocked, the same as in earlier tasks: 4 payment-history export tests (need a separate `payment_history_test` UAT database), `payment-personnel-deployment-preflight` (needs Core), `managed-billing-run` (needs the Phase 5 migration on the test DB; it does not touch `payments`).
- `payment-mis5-production-preflight` is the OCR environment probe (OCR paused), not a regression test.

**New tests:**

| Test | Result |
|---|---|
| Contract: invalid amounts `0`, `0.00`, `-5.00`, `10.001`, `1e3`, `' 10'`, `10.`, `.5`, empty, `+10`, `100000000.00`, `1,000.00`; float (TypeError); missing or zero provider total; bad key; unknown source | **PASS**, all refused |
| Contract: no active transaction (`postPayment`, `changePendingStatus`) | **PASS**: refused, nothing written |
| Contract: valid post | **PASS**: Verified; 300.00 + 200.00 allocated = 500.00 exactly; billing balance 500.00 Partial (R6, same transaction); no new payment row |
| Contract: replay, same key | **PASS**: returns the first result byte for byte (`toArray()` equal); counts and `verified_at` unchanged |
| Contract: same key, different body (amount, provider total, student, billing) | **PASS**: 4 × `IDEMPOTENCY_CONFLICT` 409; nothing written |
| Contract: allocation never exceeds the payment | **PASS**: 2000.00 against 500.00 payable is refused and leaves the attempt Pending with no allocation; two posts then fill the billing to exactly 1000.00 / 0.00 Paid |
| Contract: state rules | **PASS**: 1-centavo provider mismatch → `POSTING_MISMATCH`; TEST attempt → Verified, no allocation; late `Expired` → posts (as before); `Failed` → `INVALID_STATE` 409; unknown key → `PAYMENT_NOT_FOUND`; cashier → `SOURCE_NOT_MOVED` |
| Contract: `changePendingStatus` | **PASS**: failed/expired after paid → 0 rows, still Verified; other environment → 0 rows; Pending → Failed / Expired; test note written once, stays Pending; new intent only on an open attempt |
| Contract: **two concurrent identical posts** (two processes, same start time) | **PASS: 20/20 rounds**: exactly one posting and one replay with the same body; allocated once |
| **Contract total** | **PASS: 57 checks**, fixtures clean |
| Webhook: forged signature, missing signature, test signature on a live event, timestamp 10 minutes ahead, GET | **PASS**: generic 400; nothing written; no event row |
| Webhook: amount 1 centavo short; wrong currency | **PASS**: 400; nothing written |
| Webhook: a valid live `payment.paid` | **PASS**: posted **exactly once**: Verified, 500.00 allocated, one `Processed` event row, one settlement audit row, one notification |
| Webhook: duplicate event; a second paid event for the same payment | **PASS**: "Already verified"; nothing written |
| Webhook: out of order: `payment.failed` and `qrph.expired` after paid; paid after expired | **PASS**: the posted payment stays Verified; a late paid after Expired posts once |
| Webhook: Pending → Failed; expiry from the other environment ignored; Pending → Expired | **PASS** |
| Webhook: TEST failed note; TEST paid (no allocation, no settlement audit); TEST hosted Checkout with a new intent; unhandled event type | **PASS** |
| Webhook: server log holds no secret, signature or payment reference | **PASS** |
| **Webhook total** | **PASS: 26 checks**, fixtures clean. The secrets were random, generated for the run; no PayMongo API was called. |

**Mutation checks (the tests bite).** Each mutation was applied, the test run, and the file restored (`cmp` identical, no mutation marker left):

| Mutation | Result |
|---|---|
| M1: remove the Ledger idempotency check (the `Verified` → replay branch) | Contract test **FAILS** at check 32: the replay is refused ("cannot be posted in its current state") instead of returning the first result |
| M2: remove the Ledger row lock (`FOR UPDATE` on the key) | Contract test **FAILS**: race 0/10. In every round the second post hit MariaDB 1020 instead of replaying |
| M3: remove every idempotency check on the webhook path (Ledger replay + webhook `Verified` check + event de-dup) | Webhook test **FAILS**: the same event again no longer answers "Already verified" |

**Existing suites after the change** (all 83 files, 11.8.8). Every money test that touches `payments`, allocations, the cashier or the webhook:

| Test | Result |
|---|---|
| `payment-allocation-integrity-regression` | **PASS** 24 |
| `payment-cashier-or-race-mariadb-regression` (D-1b, two-process) | **PASS** 18 |
| `payment-snapshot-isolation-conflict-mariadb-regression` (D-1) | **PASS** 16 |
| `payment-paymongo-webhook-signature-regression` | **PASS** 5 |
| `payment-paymongo-hardening-regression` | **PASS** 78 |
| `payment-mis4i-paymongo-qrph-regression` | **PASS** 38 |
| `payment-paymongo-channel-status-regression` | **PASS** 13 |
| `payment-security-fixes-regression` | **PASS** 26 |
| `payment-security-hardening-regression` | **PASS** 96 |
| `payment-production-hotfix-regression` | **PASS** 41 |
| `payment-safe-error-pages-regression` (D-1c) | **PASS** 41 |
| `payment-receipt-database-storage-regression` | **PASS** 27 |
| `payment-collection-report-regression` | **PASS** 34 |
| `cashier-school-sales-checkout-regression` | **PASS** 12 |
| `payment-accounting-role-matrix-regression`, `payment-rbac-enforcement-remediation-regression` | **PASS** 226, 24 |
| `managed-billing-writer-mariadb-regression` | **PASS** 24 |
| `run-academic-term-tests` (Service, lock order, concurrency, API, Catalogue, Schedule, Copy, Published, D-1, D-1b) | **SUITE PASS 10/10** |
| `payment-accounting-reporting-regression` | **NOT RUN**: needs `ACCOUNTING_REPORTING_TEST_DSN` (`payment_history_test`); same before the change |
| 4 payment-history export tests | **NOT RUN** (BLOCKED): same as before |

- Totals: **75 PASS**. The only other differences from the baseline are the 2 new tests (PASS) and `managed-billing-writer` (DSN set for this run).
- **One failure, pre-existing:** `payment-academic-term-concurrency-mariadb-regression`.
  - Results: FAIL in the full run; rerun alone, FAIL, PASS, PASS.
  - The failing check is the timing check (b) "loser finished after winner" in academic-term date edits.
  - It loads none of the changed files (`academic-term-test-db.php` → `AcademicTermService`, `BillingTermActivityReader`, `PaymentTermCloseBlockerReader`).
  - It is the known open checklist item "Concurrency harness flake (FS-T10b)".
  - The same part passed inside `run-academic-term-tests` (10/10) in the same run.
- **MariaDB 10.4.32 (XAMPP), test DB recreated from this branch:** contract **PASS 57**, webhook **PASS 26**, cashier OR race **PASS 18**, allocation integrity **PASS 24**. 10.4 has no snapshot isolation; the concurrency proof that counts is the 11.8 run.

**Checklists** (`FINANCIAL_REGRESSION_CHECKLIST.md`, `SECURITY_REGRESSION_CHECKLIST.md`). Only the lines this task touches; the others are staging or production items and stay open.

| Line | Result |
|---|---|
| F: Allocation integrity unit regression | **PASS** (24) |
| F: Payment allocations sum exactly once; duplicate payment/webhook replay cannot post twice | **PASS** for the webhook path (contract replay + race 20/20; webhook duplicates). Cashier and concerns: NOT RUN here (their own suites pass; they move in S0-2b/c) |
| F: Concurrent allocation and retry produce no over-allocation | **PASS** for the webhook path (race 20/20, allocated once) |
| F: Webhook currency/amount/environment and provider resource identity match local pending payment | **PASS** (amount now exact; currency; environment; session and reference for Checkout) |
| F: Positive, zero, negative, overpayment edge cases | **PASS** for the Ledger command and the payable-balance limit |
| F: Billing trigger calculations on target MariaDB staging; rollback rehearsal; Accounting sign-off | NOT RUN (staging / owner items) |
| S: Webhook signature/timestamp checks reject forged, wrong-mode and malformed payloads; duplicates idempotent | **PASS** (forged, missing, wrong-mode, a timestamp 10 minutes in the future; duplicates). Old timestamps are accepted by design (PayMongo retries keep the original timestamp; `PayMongoWebhookSecurityService`), unchanged |
| S: Error/log responses contain no secrets or raw provider payloads | **PASS** for the webhook (generic 400; server log checked) |
| S: other lines (RBAC routes, CSRF, sessions, HostForge) | NOT RUN: unchanged by this task; their source suites pass (see above) |

## 6. Not moved yet (each a later task)

| Task | Writers (§1 #) | Notes |
|---|---|---|
| **S0-2b** Cashier | 12 | `CashierWalkInPaymentService` (D-1b lock order: OR sequence → idempotency claim → billing → items → payments). Needs `postPayment` with `source = CASHIER` that **inserts** the payment, keyed on the existing `cashier_payment_idempotency` claim |
| **S0-2c** Payment concerns | 13, 14 | Accounting Officer approval; key = concern id |
| **S0-2d** Gateway set-up | 1–4 | `create-qr-payment.php` creates and updates the Pending attempt (`openAttempt` / `attachProviderRefs`, or more `changePendingStatus` cases) |
| **S0-2e** Student Portal (frozen) | 15–18 | Security fixes only; `changePendingStatus` for Cancel / Expire / resume (S0-8) |
| Clean-up | 10, 11 | `InternalPendingPaymentService` has no caller. Propose deleting it in a separate small task. |

## 7. Owner decisions (2026-11-17) and the follow-up checks

| # | Item | Decision (Jay, 2026-11-17) | Follow-up result |
|---|---|---|---|
| 1 | Idempotency key = `payments.reference_number` | **APPROVED**, with condition A | A done (below) |
| 2 | Exact 1-centavo amount check | **APPROVED**, with check B | B done: the right field is compared (below) |
| 3 | Ledger outbox `payment.posted` | **Deferred to S0-5.** Must be done **before the Enrollment integration** (G-4 needs it). | Open (S0-5) |
| 4 | Short separate transactions on the failed and expired paths | **APPROVED only if check C passes** | C passes: approved (below) |
| 5 | Float in display text (audit `after_state.amount`, `notifyVerifiedPayment(float)`) | **Fix in S0-2b**, not now | Open (S0-2b) |

### A. A NULL, empty or blank reference is refused before any write (ACTUAL, fixed and tested)

**Why it matters:** MariaDB `UNIQUE` allows many NULLs. An attempt without a reference would have no idempotency key.

**Before the fix:** `PostPaymentCommand` already refused `''` and whitespace (its key pattern). But NULL reached it only through a `(string)` cast in the webhook, and `PendingStatusChangeCommand` accepted a whitespace-only reference.

**Changes:**
- `PostPaymentCommand` takes `?string $idempotencyKey` and refuses NULL, empty and whitespace-only keys explicitly (`INVALID_COMMAND`), in the constructor, before any database work.
- `PendingStatusChangeCommand` refuses a NULL, empty or whitespace-only provider reference (`trim`).
- `webhook.php` refuses an attempt whose `reference_number` is NULL or blank **right after the state check, before its first write** (the intent attach and the event row). It now passes the raw value (no `(string)` cast), so NULL stays NULL.

**Tests:**
- Contract, new section 2b. An attempt whose `reference_number` is set to NULL. For a NULL, an empty and a `"   \t"` key:
  - `postPayment` is refused;
  - `changePendingStatus` `MARK_FAILED`, `MARK_EXPIRED` and `ATTACH_PROVIDER_INTENT` are refused.
  - All run inside a transaction that is then **committed**, so any write would show. Result: **no payment row and no allocation row** were created, and the attempt is untouched (Pending, same intent).
- Webhook: a live `payment.paid` for an attempt with a NULL reference → generic 400, still Pending, no event row, counts unchanged.

**Mutation checks** (each file restored after; `cmp` identical):
- A1: remove the key guard in `PostPaymentCommand`. The contract test **FAILS** ("an empty idempotency key is refused (nothing was refused)").
- A2: remove the reference guard in `PendingStatusChangeCommand`. The contract test **FAILS** ("changePendingStatus MARK_FAILED with a NULL reference is refused (nothing was refused)").

**Remaining risk (not changed):**
- `payments.reference_number` is still nullable in the schema.
- Every online attempt gets one today (`create-qr-payment.php:163`). Dev data has 0 online payments without one.
- Making the column `NOT NULL` is a schema change for a later task, with preflight on production data.
- **Production evidence (owner, read-only, 2026-11-17):** production `payments` has **0 rows** with a NULL or blank `reference_number`.
  - Production still runs `80dcc2b`, which has no guard, so this can change before deploy.
  - **Rule for the NOT NULL task:** its preflight must re-run this count on deploy day and **stop if it is not 0**.
  - The count to re-run: `reference_number IS NULL OR TRIM(reference_number) = ''`.

### B. The amount check compares the right total (ACTUAL, no fee logic changed)

| Step | Evidence (current code, ACTUAL) |
|---|---|
| The attempt's totals | `create-qr-payment.php:159–182`: `ConvenienceFeeService::calculateFee($amount, $channel, $feePolicy)`; `payments.amount` = `amount_applied`; `payments.checkout_total` = `checkout_total` |
| `pass_to_student` | `ConvenienceFeeService.php:45–58`: `checkout_total = round((amount + fixed) / (1 − pct), 2)`, so amount + processing fee |
| `absorb_by_school` | `ConvenienceFeeService.php:59–70`: `checkout_total = amount` (the fee is the school's) |
| What PayMongo is asked to charge | `create-qr-payment.php:259` `createPaymentIntent($checkoutTotal, …)` → `PayMongoService.php:171` `(int) round($amount * 100)` |
| What the webhook compares | PayMongo's charged `amount` (centavos) **=** `payments.checkout_total` in centavos, exactly. The Ledger checks it again, and allocates `payments.amount` (not the fee). |

**Result:** the webhook compares the correct field under both policies. No fee logic was changed.

**New webhook tests, for each policy** (`checkout_total` taken from the real `ConvenienceFeeService`, 500.00 by QR Ph): a total 1 centavo short is refused; a total 1 centavo over is refused; the exact total posts and allocates 500.00; the same event again does not post twice. All **PASS**.

**Note for Jay (not changed, out of scope):** `ConvenienceFeeService` computes with float and rounds to 2 decimals. Its result is stored once, and both the PayMongo intent and the check use that stored value, so they agree. Moving the fee formula to centavos is a fee-logic change and needs your OK.

### C. The failed and expired paths were not paired with a `paymongo_transactions` update (ACTUAL)

At `38b91bd` (`git show 38b91bd:modules/payment/api/paymongo/webhook.php`):

| Path | Lines | Writes | Transaction |
|---|---|---|---|
| `payment.failed` | 109–151 | `UPDATE payments` remark (:134) **or** `UPDATE payments` → Failed (:147). One statement, then `exit` | none (auto-commit). The first `beginTransaction()` in the file is at :193 |
| `qrph.expired` / `qr.expired` | 153–177 | `UPDATE payments` → Expired + remark (:164). One statement, then `exit` | none (auto-commit) |
| `paymongo_transactions` | :263 (`INSERT IGNORE`), :321 (`UPDATE … Processed`) | Only on the paid path | inside the posting transaction :193 → :361 |

The failed and expired paths never wrote `paymongo_transactions`, so no pair of updates was ever committed together. Each path ran one auto-committed statement. The S0-2a version runs that same single statement inside its own short transaction, which commits the same way. **Change kept, per decision 4.** No forced-failure test is needed, because there is no second update to fall out of step with.

### Follow-up test results (2026-11-17)

| Test | MariaDB 11.8.8 (snapshot isolation ON) | MariaDB 10.4.32 |
|---|---|---|
| Contract (`payment-ledger-posting-contract-mariadb-regression`) | **PASS 71** (was 57; +14 for A); race **20/20** | **PASS 71**; race 20/20 |
| Webhook end to end (`payment-paymongo-webhook-ledger-mariadb-regression`) | **PASS 37** (was 26; +1 for A, +10 for B) | **PASS 37** |
| Cashier OR race (`payment-cashier-or-race-mariadb-regression`) | **PASS 18** | **PASS 18** |
| Allocation integrity | **PASS 24** | **PASS 24** |
| Mutation A1, A2 | caught (FAIL as expected), files restored | — |

**Full suite on 11.8.8 (83 files): 76 PASS, 0 money failures.** Every money suite from §5 passes again, with the same counts:

| Suite | Count |
|---|---|
| D-1 snapshot isolation | 16 |
| D-1c safe errors | 41 |
| PayMongo signature | 5 |
| PayMongo hardening | 78 |
| PayMongo mis4i | 38 |
| PayMongo channel status | 13 |
| Security fixes | 26 |
| Security hardening | 96 |
| Production hotfix | 41 |
| Receipts | 27 |
| Collection report | 34 |
| School-sales checkout | 12 |
| Role matrix | 226 |
| RBAC enforcement | 24 |
| Managed-billing writer | 24 |
| `run-academic-term-tests` | SUITE PASS 10/10 |

- `payment-academic-term-concurrency` (the FS-T10b flake) **PASSED** in this run.
- NOT RUN, the same as before (environment, not code):
  - 4 payment-history export tests and `payment-accounting-reporting` (need `payment_history_test`);
  - `payment-personnel-deployment-preflight` (needs Core);
  - `managed-billing-run` (needs the Phase 5 migration on the test DB);
  - the OCR probe `payment-mis5-production-preflight` (OCR paused).

## 8. Not done / limits

- Only the webhook moved. No cashier, concern, Student Portal or `create-qr-payment.php` change.
- **NOT TESTED:** real PayMongo deliveries (sandbox or live); HostForge; PHP 8.3/8.4.
- No production, no HostForge, no live PayMongo. `main` untouched.
- **Push (follow-up, approved by Jay 2026-11-17):** after A, B and C, the branch was pushed normally (no force) to `origin/ledger/s0-2a-posting-contract`. No PR was created; Jay's cloud session opens the draft PR into `rebuild/future-payment-system`.
- **Still open:** Ledger outbox `payment.posted` (S0-5, before the Enrollment integration, G-4); display floats (S0-2b); `reference_number NOT NULL` (later schema task; production has 0 NULL or blank rows as of 2026-11-17, and its preflight must re-count on deploy day and stop if not 0, see §7 A); fee formula in float (`ConvenienceFeeService`, needs Jay); S0-2b to S0-2e and the dead `InternalPendingPaymentService`.
- **Test databases:**
  - Both local `pms_payment_db_test` databases (11.8 and 10.4) were backed up first (`D:\Payment-Rebuild-Lab\backups\pms_payment_db_test-{11.8.8,10.4.32}-pre-S0-2a-20261117.sql`), then recreated from this branch's setup.
  - They no longer carry FS-T12 migration C. Before running FS-T12 tests again, re-run `setup-academic-term-test-db.php --recreate` on the FS-T12 branch.
  - Dev `pms_payment_db` was only read (a count of online payments without a reference: 0).
