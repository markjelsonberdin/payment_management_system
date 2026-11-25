# S0-2b: Cashier Walk-in Posts through the Ledger Contract (Report)

| Field | Value |
|---|---|
| Date | 2026-11-24 |
| Authorization | Owner (Jay), 2026-11-24: one task (S0-2b); local `_test` databases only; commit locally; push only after the owner approves this report |
| Branch / base | `ledger/s0-2b-cashier-posting` from `origin/rebuild/future-payment-system` **`c8168cb`** (checked against the remote before the branch was made). Nothing to `main`. |
| Owner decisions | **S2B-1 = A** (move the Cashier writer onto `postPayment(CASHIER)` without changing behaviour; no float on the walk-in path; `AllocationSelection` with today's modes), **S2B-2** (Ledger key = receipt number, in `payments.reference_number`, already `UNIQUE`), **S2B-3 = A** (keep the inserted row identical; `allocation_context` default is a known gap for S0-2b2) |
| Schema | **No change.** No new table, column, key, trigger or data change. |
| Servers | MariaDB **11.8.8** (`innodb_snapshot_isolation` ON, production `sql_mode`, `+08:00`) and XAMPP MariaDB **10.4.32**. PHP 8.2.12 CLI. |

Labels: **ACTUAL** = seen in the code or the database. **PROPOSED** = needs your OK. **NOT TESTED** = not run.

## 1. Pre-flight (handoff §1)

| Step | Result |
|---|---|
| 1. `git status --porcelain` empty | **PASS** (the worktree was on `merge/fs-t12-into-rebuild`, clean) |
| 2. `origin/rebuild/future-payment-system` = `c8168cb…` | **PASS** (checked with `git ls-remote` and a fetch of that branch) |
| 3. `git switch -c ledger/s0-2b-cashier-posting origin/rebuild/future-payment-system` | **PASS** (branch did not exist locally or on the remote) |
| 4. Test databases | 11.8.8: portable server on 127.0.0.1:3307, `innodb_snapshot_isolation` = 1, global `sql_mode` = production, `+08:00`; `pms_payment_db_test` as recreated on 2026-11-18 (migrations A, B, C). Backed up first: `D:\Payment-Rebuild-Lab\backups\pms_payment_db_test-11.8.8-pre-S0-2b-20261124.sql`. 10.4.32: see §7.4. Every test keeps its `_test` guard (`academicTestPdo()` refuses anything but `pms_payment_db_test` on localhost). |
| 5. Baseline (every test in `tests/*.php` once on 11.8.8, before any change) | 86 test files (`tests/*.php` holds 88 files; the other 2 are set-up scripts, not tests, and were not run: `setup-academic-term-test-db.php`, `seed-fee-setup-backend-test-db.php`): **74 PASS, 0 money failures**, 1 FAIL (the known FS-T10b flake), 11 NOT RUN (environment). Details below. |
| 6. `SHOW COLUMNS FROM payments LIKE 'allocation_context'` | `enum('ENROLLMENT_PRIORITY','SPECIFIC_ITEM')`, `NOT NULL`, default **`ENROLLMENT_PRIORITY`** (evidence for S2B-3, see §8) |

Baseline details (logs: `D:\Payment-Rebuild-Lab\logs\s0-2b-baseline-11.8.8\`):
- 72 PASS in the scripted run, plus 2 that need a setting the script did not give: `payment-xlsx-failure-regression` PASS 6 with XAMPP PHP (the lab PHP has no ZipArchive), `payment-fee-setup-backend-regression` PASS 55 with `FEE_SETUP_TEST_DSN` set.
- Three files exit 0 but run nothing, so they are counted as NOT RUN: `payment-accounting-reporting-regression` ("NOT EXECUTED", needs `payment_history_test`), `payment-school-sales-catalog-concurrency-mariadb-regression` (needs the School Sales Core test DSNs), and the standalone `payment-academic-term-service-mariadb-regression` (needs `ACADEMIC_TERM_DEV_DSN`; its 165 checks do run inside `run-academic-term-tests`).
- `payment-academic-term-concurrency-mariadb-regression`: FAIL in the full run (check (b) "loser finished after winner" 1/25), rerun alone **PASS, FAIL, PASS**. Known FS-T10b timing flake, not a money test.
- NOT RUN, 11 (environment, same as earlier tasks): 4 payment-history export tests (`payment_history_test`), `payment-accounting-reporting`, `managed-billing-run` (Phase 5 migration not on the test DB), `payment-personnel-deployment-preflight` (Core), OCR probe `payment-mis5-production-preflight` (OCR paused), `payment-fee-setup-ui-r1-rendered-markup` (needs browser snapshots), School Sales catalog concurrency, the standalone academic-term service test.

## 2. Writer inventory after S0-2b (ACTUAL)

Same search as S0-2a §1 (`INSERT INTO` / `UPDATE` / `DELETE FROM` on `payments`, vendor, tests and docs excluded).

| # (S0-2a) | Where now | Status |
|---|---|---|
| 12 | `CashierWalkInPaymentService.php:141` (base) `INSERT` Verified walk-in | **Gone.** The service has **0** `INSERT`/`UPDATE`/`DELETE` on `payments` or `payment_allocations` and no `allocatePayment(` call (checked by the D-1b source-order check). The insert now runs in the Ledger: `InProcessPaymentLedger.php:145` (`postCashier`). |
| 1–4 | `create-qr-payment.php:169, 231, 289, 325` | left (S0-2d) |
| 10, 11 | `InternalPendingPaymentService.php:34, 75` (no caller, dead code) | left (clean-up task) |
| 13, 14 | `PaymentConcernService.php:178, 190` | left (S0-2c) |
| 15–18 | `cancel-payment.php:130`, `check-payment-status.php:85`, `resume-payment.php:78, 210` (Student Portal, frozen) | left (S0-2e) |

- **12 writers left** outside the Ledger (4 + 2 + 2 + 4), for S0-2c..e and the clean-up.
- `payment_allocations` still has **one** writer: `PaymentAllocationService.php:154`.
- **Remaining boundary read (not a writer, later task):** the Cashier replay path reads `payments` directly (`CashierWalkInPaymentService.php:113`, `SELECT payment_id, receipt_number FROM payments WHERE payment_id = ? AND verified_by = ? …`) when a form key already has a payment. Left as it is, per the handoff; it crosses the Collections → Ledger boundary and should become a Ledger read (e.g. `getPayment`) later.

## 3. Contract changes (`modules/payment/includes/ledger/PaymentLedgerPosting.php`)

Every S0-2a class, constant, error code and the GATEWAY behaviour are unchanged. The webhook's named-argument call is unchanged and passes all 37 webhook checks.

| Change | Detail |
|---|---|
| `AllocationSelection` (new, final) | Types `ENROLLMENT_PRIORITY`, `ALL_OUTSTANDING`, `LEGACY_CATEGORY` (one legacy `fee_categories.category_id`; replaced by `FEE_GROUP` in S0-2b2, SPEC-30 LD-2), `SPECIFIC_ITEMS` (exactly one `billing_item_id` in S0-2b), `FEE_GROUP` (refused). Named constructors `enrollmentPriority()`, `allOutstanding()`, `legacyCategory(int)`, `specificItems(list<int>)`, `feeGroup(int)`. Constructor refuses an unknown type, a missing or non-positive target, a target on a type that takes none, items on a non-item type, an empty, non-integer or duplicate item list → `INVALID_COMMAND`; `FEE_GROUP` and more than one item → **`SELECTION_NOT_SUPPORTED` (422)** (new error code). `toAllocationContext()` returns the legacy pair: `ENROLLMENT_PRIORITY`/null, `GENERAL_PRIORITY`/null, `CATEGORY_PRIORITY`/category, `SPECIFIC_ITEM`/item. No allocation logic was copied. Commented as the start of G-A1.1. |
| `CashierTender` (new, final) | `cashReceived` DECIMAL string validated with `LedgerMoney::toCentavos` (float = `TypeError` under `strict_types`); also `cashReceivedCentavos`. |
| `PostPaymentCommand` | New parameters **at the end, with defaults**: `?AllocationSelection $selection = null`, `?CashierTender $tender = null`, `?string $remarks = null`. GATEWAY: all three must be null, else `INVALID_COMMAND`. CASHIER: selection and tender required; `actorUserId` required and > 0; key must match `OfficialReceiptService::RECEIPT_NUMBER_PATTERN` (`/^OR-[0-9]{4}-[0-9]{6}$/D`, a new constant next to `consume()`, which produces `sprintf('%s-%06d', 'OR-'.date('Y'), n)`); provider total must be null; cash < amount → `INVALID_AMOUNT`; remarks must be trimmed, valid UTF-8 text that fits TEXT. CONCERN unchanged (still `SOURCE_NOT_MOVED` at `postPayment`). |
| `LedgerPostingResult` | Optional last field `?string $changeAmount = null`. `toArray()` adds `change_amount` only when it is set, so the GATEWAY result is byte for byte the same (the S0-2a replay test still compares it). |
| `LedgerMoney::formatCentavos(int)` | New display helper: centavos → `"1,234.56"` without float; same text as `number_format($x, 2)` (checked for 15 values from 0.00 to 99,999,999.99). `toCentavos`, `storedToCentavos`, `fromCentavos` unchanged. |
| `OfficialReceiptService::RECEIPT_NUMBER_PATTERN` | New constant only; no behaviour change. |

## 4. Ledger implementation (`InProcessPaymentLedger::postCashier`, source CASHIER)

Runs only inside the caller's transaction (the file still has no `beginTransaction`/`commit`/`rollBack`; checked), no `$_POST`, no float.
1. `requireCallerTransaction()`.
2. `SELECT … FROM payments WHERE reference_number = :key FOR UPDATE` (a missing key is gap-locked on the UNIQUE index until the caller commits).
3. Row exists → replay rules: it must be `Walk-in` / `Walk-in` / `Cash` / `Verified` with the same `student_id`, `billing_id`, `verified_by` = actor, `amount` and `cash_received` (centavos). Same → the first result rebuilt from the stored rows (`replayed = true`, change from the stored `change_amount`), nothing written. Otherwise → `IDEMPOTENCY_CONFLICT` 409, nothing written.
   - **Limit (written in the code comment too):** the selection and the remarks are not stored on the payment row (S2B-3), so a Ledger replay cannot compare them. They stay protected by the Collections claim fingerprint. The contract test shows it on purpose (a replay with another selection and remarks returns the first result).
4. No row → change = cash − amount in centavos; then the **same `INSERT` statement** as `CashierWalkInPaymentService.php:141–148` at `c8168cb` (same columns, same literals, `CURDATE()`, `CURRENT_TIMESTAMP`; amounts as DECIMAL strings). **No `allocation_context`** (S2B-3; a source check in the contract test guards it).
5. `PaymentAllocationService::allocatePayment()` with the DECIMAL string and `toAllocationContext()`.
6. Defence check: allocations of the payment = amount exactly, else `ALLOCATION_EXCEEDS_PAYMENT`.

**Lock order (D-1b) kept:** OR sequence → claim → billing → all items → validation reads → `consume()` → **`postPayment`** (key lock, insert, allocation) → claim completed → commit. The Ledger is called exactly where the old `INSERT` ran. The race tests on 11.8.8 show **0** error 1020 and **0** deadlocks (§7).

## 5. Caller changes

| File | Change | Same behaviour? |
|---|---|---|
| `CashierWalkInPaymentService.php` | `money()` returns integer centavos (same pattern `^\d{1,8}(\.\d{1,2})?$`, same messages). Fingerprint built from `LedgerMoney::fromCentavos()`: **byte-identical** to `number_format($float, 2, '.', '')` (parity test checks every stored fingerprint against the `c8168cb` formula, and 12 sample values). Cash and amount checks in centavos; the "Cash received (₱…)" text uses `formatCentavos`. The `INSERT` and the direct `allocatePayment` are replaced by **one `postPayment(CASHIER)`** at the same point; `payment_context` (+ category / item) is mapped to `AllocationSelection`. Replay path unchanged. Return `amount` is now a DECIMAL string (PHPDoc updated). Input checks, messages, claim and lock order unchanged. | yes (parity: 0 differences) |
| `PaymentSecurityService::validatePaymentContext` | Signature `(string, int $amountCentavos, int $outstandingBalanceCentavos, …)`; stored `remaining_amount` and the category sum read with `storedToCentavos`; messages with `formatCentavos`. Only caller: the Cashier. | yes (parity covers every message) |
| `PaymentNotificationService::notifyVerifiedPayment` | `string\|float $amount`; a string is formatted without float. Float kept for the concern caller until S0-2c. | yes (same text) |
| `pages/cashier/payment-collection-portal.php` | Passes the DECIMAL string; the `logActivity` text uses `formatCentavos`. | yes (same text) |
| `api/paymongo/webhook.php` | Audit `after_state.amount` and the notification amount are DECIMAL strings from the stored value (no `(float)`). | The audit JSON now holds `"500.00"` instead of `500` (on purpose, S0-2a decision 5). |

**Readers of `after_state.amount` (searched before the change):** none reads the amount.
- `PaymentAuditOutboxService::insertPending` stores the array as JSON; the dispatcher (`SchoolSalesCatalogMutationInfrastructure.php` ~:152–198) passes the JSON text through to `StructuredActivityAuditWriter`, which writes it to Core `activity_logs.after_state` as text.
- `PaymentSecurityMonitoringService` reads `after_state` only for `sessions_revoked` and `reason` (staff events).
- Tests: `payment-paymongo-webhook-ledger-mariadb-regression` counts the outbox row by action only; `payment-paymongo-hardening-regression` reads `after_state.fee_policy` of the fee-policy history only.
- No SQL `JSON_EXTRACT`/`JSON_VALUE` on `after_state` anywhere. **No reader needs a number**, so no stop.
- `notifySchoolSale(float)` and `CashSaleService` are untouched (SPEC-32).

## 6. Behaviour parity (the "same behaviour" proof)

New test `tests/payment-cashier-walkin-ledger-mariadb-regression.php` drives `CashierWalkInPaymentService::post()` through **46 fixed scenarios** and records, for each: accepted or refused, exception class, message text, the `PaymentSafeError` kind, the OR number used (offset from the sequence start), and how many numbers were used. After the scenarios it records every inserted `payments` row (all columns except `payment_id`, `created_at`; `verified_at` as set/not set; `payment_date` as "today"), all allocations, billing and item balances, the claim rows, and the OR sequence.

| Group | Scenarios |
|---|---|
| Bad input (refused before the transaction) | 15: cashier 0; billing missing; student not a number / 0; amount `10.001`, `1e3`, `-5.00`, 9 digits, array, missing; cash `12.345`, array; remarks array; expired form key; unknown context `FEE_GROUP` |
| Refused after the OR lock (no number used, AC-31.05) | 17: amount `0` / `0.00`; unknown billing; above the outstanding balance (twice); cash below the amount (`₱50.00`/`₱100.00`, `₱1,000.00`/`₱1,500.00`, `₱0.00`/`₱10.00`); enrollment mode on an assessment billing; category missing / with no balance / above its balance; item missing / `0` / of another billing / above its balance; a fully paid billing |
| Postings | 7: enrollment priority with change (tuition untouched); general priority with change 375.00 (reaches tuition); category with cash left empty; one item with a leading zero (`0300.00`); float and int input with unicode remarks; next posting after failures (gapless); general paying the billing in full |
| Above the selected scope (rolled back, no number) | 2: enrollment above the non-tuition balance ("exceeds the payable balance in the selected scope"); enrollment with nothing left ("No eligible billing items") |
| Same form key | 5: replay (first receipt, no number, AC-31.03); other amount / other student / other remarks (fingerprint message); other cashier (a new claim, refused by scope) |
| Not applicable | "Not-yet-billed billing": the `billing` table has no draft or not-billed state, so the fixture cannot build it |

**Run on the old code.** `CashierWalkInPaymentService.php` and `PaymentSecurityService.php` were replaced by their `c8168cb` versions (`git show c8168cb:…`; 0 "S0-2b" markers), the test was run with `--record`, the new files were copied back (`cmp` identical to the saved copies), then the new code was run with `--compare`.

| Server | Old code (c8168cb) | New code | Differences |
|---|---|---|---|
| 11.8.8 (snapshot isolation ON) | PASS 59 | PASS 60 (59 + the comparison) | **0** (46 scenarios, state, race) |
| 10.4.32 | PASS 59 | PASS 60 | **0** |

- **Approved difference, kept outside the comparison:** the returned `amount` was a `float`, now a DECIMAL `string` (handoff §5.1). Recorded as normalized text in both runs.
- **Claim fingerprints:** the first comparison showed only one difference: the raw fingerprint hashes. They contain the fixture's auto-increment `student_id`/`billing_id`, which are new in every run, so raw hashes cannot match across runs. The test now checks, in each run, that every stored fingerprint is **byte-identical to the `c8168cb` formula** (`number_format((float) …, 2, '.', '')`) for the same form: **7/7 identical** on both servers. This is a test-design fix, not a behaviour difference.

## 7. Tests and results (real counts)

### 7.1 New tests

| Test | 11.8.8 (snapshot isolation ON) | 10.4.32 |
|---|---|---|
| `payment-ledger-cashier-contract-mariadb-regression` (new): command validation, no transaction, valid post per selection type, columns, change, replay, 409s, scope, source rules (AC-30.01, 30.02, 30.05, 30.06, 30.10, 31.03, 31.06, 31.13) | **PASS 75** | **PASS 75** |
| `payment-cashier-walkin-ledger-mariadb-regression` (new): 46-scenario parity + same-form race 20 rounds (AC-30.03, 31.03, 31.05, 31.13) | **PASS 59** standalone; **PASS 60** with `--compare` | **PASS 59** / **PASS 60** |
| Same-form race (part of the test above): two processes, same cashier, key and body, 20 rounds | **20/20**: one payment, one receipt, the other a replay; allocated once; gapless; paid 200.00 = allocated 200.00 | **20/20** |
| `payment-cashier-ledger-no-float-regression` (new, source only; `string\|float` on `notifyVerifiedPayment` allowed until S0-2c) | **PASS 27** | **PASS 27** |

### 7.2 Changed existing tests (no check dropped)

| Test | Change | 11.8.8 | 10.4.32 |
|---|---|---|---|
| `payment-ledger-posting-contract-mariadb-regression` | The one CASHIER check ("not accepted until S0-2b") now checks CONCERN ("until S0-2c"). Same count. All GATEWAY checks unchanged. | **PASS 71**; race 20/20 | **PASS 71**; race 20/20 |
| `payment-cashier-or-race-mariadb-regression` (D-1b) | The walk-in source-order check also requires `consume()` < `->postPayment(` and no `INSERT`/`UPDATE`/`DELETE` on `payments`/`payment_allocations` and no `allocatePayment(` in the service (AC-31.04). Folded into the same check, so the count stays 18. | **PASS 18**: walk-in 20/20, sale 20/20, **0 busy, 0 other**, 40 OR numbers unique and gapless | **PASS 18** (walk-in 20/20, 0 busy) |
| `payment-allocation-integrity-regression` | "Cashier passes the correct target identifier" now checks where the rule lives: the service maps SPECIFIC_ITEM → `specificItems([item])`, CATEGORY_PRIORITY → `legacyCategory(category)`; the contract maps them to the same pair; the Ledger passes it to `allocatePayment`. | **PASS 24** | **PASS 24** |

**1020 / deadlocks:** none on 11.8.8 in any race (D-1b walk-in 0 busy and 0 other; contract race 20/20; same-form race 20/20). The D-1b lock order was kept; no lock was reordered.

### 7.3 Full suite on 11.8.8 after the change (89 test files: 91 files in `tests/*.php` minus the same 2 set-up scripts)

Logs: `D:\Payment-Rebuild-Lab\logs\s0-2b-after-11.8.8\`. **78 PASS, 0 FAIL, 11 NOT RUN** (the 74 baseline PASS + the FS-T10b test, which passed this time, + the 3 new tests; xlsx and Fee Setup backend run the same way as at baseline; the same 11 NOT RUN as at baseline). Every money suite from the S0-2a report §5 has the **same count as at baseline**:

| Suite | Baseline | After |
|---|---|---|
| Ledger contract (GATEWAY) | 71 | 71 |
| Webhook through the Ledger | 37 | 37 |
| D-1b cashier OR race | 18 | 18 |
| Allocation integrity | 24 | 24 |
| D-1 snapshot isolation | 16 | 16 |
| D-1c safe errors (AC-31.12) | 41 | 41 |
| PayMongo signature / hardening / mis4i / channel status | 5 / 78 / 38 / 13 | 5 / 78 / 38 / 13 |
| Security fixes / security hardening / production hotfix | 26 / 96 / 41 | 26 / 96 / 41 |
| Receipts / collection report / school-sales checkout / school-sales guard | 27 / 34 / 12 / 35 | 27 / 34 / 12 / 35 |
| Role matrix / RBAC enforcement (AC-31.01) | 226 / 24 | 226 / 24 |
| Managed-billing writer | 24 | 24 |
| `run-academic-term-tests` | SUITE PASS 11/11 | SUITE PASS 11/11 |
| `payment-academic-term-concurrency` (FS-T10b flake, not money) | FAIL; reruns PASS, FAIL, PASS | PASS |

NOT RUN (environment, same 11 as baseline): 4 payment-history export tests, accounting reporting, managed-billing-run, personnel deployment preflight, OCR probe, rendered-markup snapshots, School Sales catalog concurrency, standalone academic-term service test (its checks run inside `run-academic-term-tests`).

### 7.4 MariaDB 10.4.32 (XAMPP)

Test DB = the S0-2a set-up (no migration C), backed up first (`…\backups\pms_payment_db_test-10.4.32-pre-S0-2b-20261124.sql`). Run: contract 71, cashier contract 75, webhook 37, D-1b race 18, allocation 24, parity 59/60 (0 differences), no-float 27: **all PASS**. 10.4 has no snapshot isolation; the concurrency proof that counts is the 11.8.8 run. The full suite was **NOT RUN** on 10.4.32 (not required by the handoff).

### 7.5 Mutation checks (each applied, run, restored; `cmp` identical; 0 markers left)

| Mutation | Test | Result |
|---|---|---|
| M1: remove the Ledger CASHIER replay branch | cashier contract | **FAILS** (as expected): the replay hits `1062 Duplicate entry 'OR-1999-…' for key 'reference_number'` instead of returning the first result |
| M2: remove the claim fingerprint check in the service | parity | **FAILS**: "r02 same form key, other amount" was replayed as P1 instead of refused |
| M3: compute change with float (`(int) round(((float) … - (float) …) * 100)`) | no-float | **FAILS**: `(float)` cast and `round()` found in `InProcessPaymentLedger.php` |
| M4: call `postPayment` before `consume()` | D-1b race | **FAILS** at the source-order check (0 races run) |

The test DB was checked after the mutations: 0 students, payments, claims, categories, sequences left.

## 8. Known gaps (not fixed here, on purpose)

| Gap | Evidence / reason | Where it goes |
|---|---|---|
| **S2B-3: `allocation_context` keeps the column default on every Cashier row** (ACTUAL bug) | `SHOW COLUMNS FROM payments LIKE 'allocation_context'` on the 11.8.8 and 10.4.32 test DBs: `enum('ENROLLMENT_PRIORITY','SPECIFIC_ITEM')`, `NOT NULL`, default `ENROLLMENT_PRIORITY`. The enum cannot even hold `GENERAL_PRIORITY` or `CATEGORY_PRIORITY`. The parity test shows all 7 walk-in rows store `ENROLLMENT_PRIORITY`, including general, category and specific-item posts, both before and after S0-2b. Fixing it needs a migration. | S0-2b2 (with storing the selection) |
| Selection and remarks are not compared on a Ledger replay | Not stored on the row (same cause as S2B-3). Guarded by the Collections claim fingerprint; shown on purpose in the contract test. | S0-2b2 |
| Cashier replay reads `payments` directly | `CashierWalkInPaymentService.php:113` (boundary read, Collections → Ledger) | later task (Ledger read API) |
| Fee Group, several items, the ₱1,000 enrollment minimum, change-or-credit (SPEC-31 K-5), the new screen after its Figma frame | Out of scope (S2B-1 = A). `FEE_GROUP` and several items are refused with `SELECTION_NOT_SUPPORTED`. | S0-2b2 or later |
| `notifySchoolSale(float)`, `CashSaleService` floats | School sales are SPEC-32 | SPEC-32 |
| `notifyVerifiedPayment` still accepts `float` | The payment-concern caller (`PaymentConcernService.php`) still passes `(float)`; also `allocatePayment(…, (float)$amount)` at `PaymentConcernService.php:195` | S0-2c |
| Receipt-number format limit | The key pattern requires exactly 6 digits, matching `consume()`'s `%06d`. After OR number 999,999 in one year, `%06d` gives 7 digits and the Ledger would refuse the posting (rolled back, no number used). Safe (fails closed), but it is a limit. The OR format itself is still an open Accounting item (D-1b report: yearly reset, OR vs AR, BIR series). | owner/Accounting OR-format decision |
| Negative stored balances | `validatePaymentContext` now reads `remaining_balance`, `remaining_amount` and the category sum with `storedToCentavos`, which refuses a negative value (500, generic message) where the float code compared it. Not reachable from the application: the billing insert trigger uses `GREATEST(0, …)`, `updateBillingSummary` uses `max(0, …)`, and the item trigger keeps `remaining = amount − paid` with `paid ≤ amount`. | — (noted only) |
| Gap lock on the new receipt number | The Ledger's `FOR UPDATE` on a missing `reference_number` takes a gap lock on the UNIQUE index until commit. The old `INSERT` needed the same gap (insert intention), so this adds no new wait class. The wide concern-approval reference scan (D-1b report §5) can still make a cashier posting wait; unchanged. | — (observation) |

## 9. Files changed

| File | Change |
|---|---|
| `modules/payment/includes/ledger/PaymentLedgerPosting.php` | `AllocationSelection`, `CashierTender`, `PostPaymentCommand` selection/tender/remarks + CASHIER rules, `LedgerPostingResult::$changeAmount`, `LedgerMoney::formatCentavos` |
| `modules/payment/includes/ledger/InProcessPaymentLedger.php` | CASHIER branch (`postCashier`, `sameCashierBody`); `resultFor` takes the change |
| `modules/payment/includes/OfficialReceiptService.php` | `RECEIPT_NUMBER_PATTERN` constant only |
| `modules/payment/includes/CashierWalkInPaymentService.php` | centavos; one `postPayment(CASHIER)` instead of the insert and the allocation; selection mapping |
| `modules/payment/includes/PaymentSecurityService.php` | `validatePaymentContext` in centavos |
| `modules/payment/includes/PaymentNotificationService.php` | `notifyVerifiedPayment(string\|float)` |
| `modules/payment/pages/cashier/payment-collection-portal.php` | audit text from centavos |
| `modules/payment/api/paymongo/webhook.php` | audit `after_state.amount` and notification amount as DECIMAL strings |
| `tests/payment-ledger-cashier-contract-mariadb-regression.php`, `tests/payment-cashier-walkin-ledger-mariadb-regression.php`, `tests/payment-cashier-ledger-no-float-regression.php` | **new** |
| `tests/helpers/cashier-ledger-test-kit.php`, `tests/helpers/cashier-ledger-race-worker.php` | **new** (fixtures "S02B-TEST", clean-up, race worker) |
| `tests/payment-ledger-posting-contract-mariadb-regression.php`, `tests/payment-cashier-or-race-mariadb-regression.php`, `tests/payment-allocation-integrity-regression.php` | source checks follow the moved code (§7.2) |
| `docs/payment-rebuild/03-tests/S0-2b_CASHIER_LEDGER_POSTING_REPORT.md`, `docs/payment-rebuild/PROGRESS.md` | this report; one progress line |

## 10. Rollback

Revert the branch commit (`git revert <commit>`). No schema, migration or data change to undo. Payments posted by the new code have exactly the same row shape as the old code (parity), so the old code reads them unchanged.

## 11. Not done / limits

- **NOT TESTED:** the cashier page in a browser (the page change is two text expressions; the service it calls is covered); HostForge; PHP 8.3/8.4; the full suite on 10.4.32 (only the required set was run there).
- No production, no HostForge, no live PayMongo key, no real student data. Only local `pms_payment_db_test` (11.8.8 and 10.4.32), both backed up first; both left with 0 fixture rows and no OR sequence row (as found). Dev `pms_payment_db` not touched.
- One local commit; **not pushed**, no PR, no merge.
- Next task (not started): S0-2b2.
