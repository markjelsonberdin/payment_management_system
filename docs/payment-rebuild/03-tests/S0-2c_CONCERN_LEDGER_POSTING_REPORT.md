# S0-2c: Payment Concerns Post Through the Ledger (CONCERN, backend, dev only) — Report

| Field | Value |
|---|---|
| Date | 2026-11-27 |
| Authorization | Owner (Jay), 2026-11-27: C-1 to C-7 = A. One task; dev-only migration on local `_test` databases only; one local commit; no push |
| Branch / base | `ledger/s0-2c-concern-posting` from `origin/rebuild/future-payment-system` **`3b3e3ff`**. Nothing to `main` |
| Schema | **One new table** (`payment_posting_keys`) with two triggers. No change to `payments`, `payment_concerns`, `billing`, `billing_items`, `payment_allocations` or the selection tables |
| Servers | MariaDB **11.8.8** (`innodb_snapshot_isolation` ON, production `sql_mode`, `+08:00`) and XAMPP MariaDB **10.4.32**, both on 127.0.0.1:3307, one at a time. PHP 8.2.12 CLI |
| Dev DB `pms_payment_db` | **Read only** (`SELECT` counts in a `READ ONLY` transaction, on both servers). Not written |

Labels: **ACTUAL** = seen in the code or database. **NOT TESTED** = not run. Specs: SPEC-30 (AC-30.01, .02, .05, .06, .12), SPEC-41 (AC-41.11, .15, .16, .26; PC-6), SPEC-A1 (C-1, C-2). Owning service: **Payment & Ledger** (table, contract, Ledger); Payment Concerns (the Officer's decision, the form).

## 0. Owner decisions (2026-11-27, all = A)

| ID | Decision | Where |
|---|---|---|
| C-1 | `verifyConcern` posts through `postPayment(CONCERN)` inside its own transaction; writers #13 (UPDATE) and #14 (INSERT) removed | `PaymentConcernService.php` |
| C-2 | New Ledger-owned append-only table `payment_posting_keys`; key `concern:{concern_id}` | migration, `InProcessPaymentLedger::postConcern` |
| C-3 | Allocation by `ALL_OUTSTANDING` (allocation context `GENERAL_PRIORITY`); selection stored with `posting_source = 'CONCERN'` | contract, Ledger |
| C-4 | Path (A), a concern linked to a payment: refused. A Pending `Payment Concern` payment → "This concern is linked to an unposted payment. Hold it and contact MIS."; anything else keeps today's "Linked payment is not an unposted concern payment." Nothing written | `PaymentConcernService.php` |
| C-5 | Bank Transfer only; any other channel → "Not a supported channel. Please pay online by QR Ph." (AC-41.26). The form's dropdown keeps only Bank Transfer | service, contract, page line 331 |
| C-6 | Verify is dev only until the AUB statement match (S0-2c2): code comment and G0-18 | service, `G0_BLOCKER_REGISTER.csv` |
| C-7 | Concern payment row: `payment_channel = 'Bank'`, `transaction_type = 'Payment Concern'`, `payment_method = 'Bank Transfer'` | Ledger INSERT |

## 1. Pre-flight (§1)

| Step | Result |
|---|---|
| 1. One session; no leftover `php` / `mariadbd` | **PASS** |
| 2. `git status --porcelain` empty | **PASS** |
| 3. `origin/rebuild/future-payment-system` = `3b3e3ff70023ebe4d2a36b887e71e0240775a476` | **PASS** |
| 4. `git switch -c ledger/s0-2c-concern-posting origin/rebuild/future-payment-system` | **PASS** (branch did not exist) |
| 5. Backups before the first run | `D:\Payment-Rebuild-Lab\backups\pms_payment_db_test-11.8.8-pre-S0-2c-20261127.sql`, `…\pms_core_db_ui_test-11.8.8-pre-S0-2c-20261127.sql`, `…\pms_payment_db_test-10.4.32-pre-S0-2c-20261127.sql` (10.4.32 has no `pms_core_db_ui_test`) |
| 6. Baseline on 11.8.8 (3b3e3ff) | **PASS**: cashier contract **113**, walk-in **102** (**103** with `--compare`), selection migration **35**, D-1b **18**, no-float **40**, GATEWAY contract **71**, webhook **37**, allocation **24**; aub-matching **PASS** (prints no count), mis5c **56**, role matrix **226** (`logs\s0-2c-baseline-11.8.8\`) |
| 7. Schema facts (F-9) | See §1.1. All three C-7 values exist. `payment_channel` has **no** `Bank Transfer` |
| 8. C-4 counts (read only) | See §1.2. **(b) = 0** on `pms_payment_db` on both servers |

### 1.1 Schema facts (ACTUAL, identical on 11.8.8 and 10.4.32 `pms_payment_db_test`)

| Column | Type |
|---|---|
| `payments.payment_id` | `int(10) unsigned` |
| `payments.transaction_type` | `enum('Walk-in','Online','Payment Concern')` |
| `payments.payment_method` | `enum('Walk-in','Online','Bank Transfer')` |
| `payments.payment_channel` | `enum('Cash','GCash','Maya','Visa','Mastercard','Bank','PayMongo','QRPh')` — **no `Bank Transfer`** |

`payment_concerns`: `concern_id`, `student_id` (FK students), `payment_id` (FK payments ON DELETE SET NULL), `receipt_path` NOT NULL, `verification_status` enum(Pending, On Hold, Verified, Rejected), `ocr_status`, `remarks`, `hold_reason`, `held_by`, `held_at`, `reviewed_by`, `submitted_at`, `reviewed_at`; referenced by `bank_statement_rows`, `ocr_results`, `ocr_scan_attempts`, `ocr_usage_ledger`. `SHOW CREATE TABLE` in `logs\s0-2c-preflight-11.8.8\show-create-payments-concerns.txt`.

Consequence (ACTUAL): on `3b3e3ff` the Verify path (B) inserts `payment_channel = 'Bank Transfer'` and `payment_method = <channel>`. Under strict mode that INSERT always fails (1265) for Bank Transfer (no such channel) and for GCash / Maya / PayMongo / Other (no such method). Today a concern can never be verified through path (B). This is parity type (4).

### 1.2 C-4 counts (read-only `SELECT`, counts only)

| Database | (a) open concerns linked to a payment | (b) open concerns linked to an unposted Payment Concern payment | `Payment Concern` payments | concerns |
|---|---|---|---|---|
| 11.8.8 `pms_payment_db` | 0 | **0** | 1 | 4 |
| 11.8.8 `pms_payment_db_test` | 0 | 0 | 0 | 0 |
| 10.4.32 `pms_payment_db` (XAMPP dev) | 0 | **0** | 1 | 4 |
| 10.4.32 `pms_payment_db_test` | 0 | 0 | 0 | 0 |

Existing concern payments with `payment_channel = 'Bank Transfer'`: **0** on every database (the ENUM has no such value). The one existing `Payment Concern` payment in each dev database is Verified, with `payment_channel = 'GCash'` and `payment_method = 'Bank Transfer'` (counts by channel only, no row data). It was written before this task and is **not changed** (no backfill, no key row).

## 2. Migration (`modules/payment/database/migrations/payment-posting-keys-*`)

Files: `-preflight.sql`, `-migration.sql`, `-validation.sql`, `-rollback.sql`, `-schema-impact.md`. The guard refuses unless `DATABASE()` is `pms_payment_db` or `pms_payment_db%_test`, unless the connection is from localhost, and when already applied. The migration also refuses unless `payments.payment_id` is `INT UNSIGNED`.

Table: `posting_key` VARCHAR(100) `ascii_bin` PK; `posting_source` ENUM(GATEWAY, CASHIER, CONCERN); `payment_id` INT UNSIGNED UNIQUE, FK → `payments` RESTRICT/RESTRICT; `created_at`. `chk_ppk_concern_key`: `posting_source <> 'CONCERN' OR posting_key REGEXP '^concern:[1-9][0-9]*$'`. Triggers `trg_ppk_no_update` and `trg_ppk_no_delete` SIGNAL 45000 (AC-30.12).

| Step | 11.8.8 | 10.4.32 |
|---|---|---|
| 1. Preflight | READY | READY |
| 2. Migration | APPLIED | APPLIED |
| 3. Validation | **24/24** PASS | **24/24** PASS |
| 4. Rollback (table empty) | ROLLED BACK | ROLLED BACK |
| 5. Migration | APPLIED | APPLIED |
| 6. Validation | **24/24** PASS | **24/24** PASS |

Validation: S1–S5 structure (columns, the 4 named constraints, triggers, collation), T00–T17 behaviour inside a rolled-back transaction, and R1 (nothing left). **The CHECK is enforced on both versions** (T05 `concern:0`, T06 `Concern:5`, T07 `concern:5x`, T08 `concern:05`, T09 `concern:` all rejected; T10 a GATEWAY key accepted). Logs: `logs\s0-2c-migration-11.8.8\`, `logs\s0-2c-migration-10.4.32\`. Both `_test` databases are left **with** the migration applied (the S0-2c code needs it), with 0 key rows and both triggers.

## 3. Contract diff (`ledger/PaymentLedgerPosting.php`)

- New `final class ConcernEvidence(int $concernId, string $bankReference, string $transactionDate, string $channel)`.
  - Refuses (`INVALID_COMMAND`): an id ≤ 0; a reference that is empty, not `strtoupper(trim())`, not UTF-8, has control characters or is over 100 characters; a date that is not `YYYY-MM-DD` or fails `checkdate`.
  - Refuses a channel other than exactly `Bank Transfer` with `UNSUPPORTED_CHANNEL` (422) and the AC-41.26 message.
- `PostPaymentCommand`: new last parameter `?ConcernEvidence $concern = null`. `SOURCE_CONCERN` is now accepted.
  - GATEWAY and CASHIER refuse a `concern`.
  - `assertConcernCommand()` requires:
    - the evidence, and key = `concern:{concernId}`;
    - actor > 0;
    - a selection, and only `ALL_OUTSTANDING` (otherwise `SELECTION_NOT_SUPPORTED` 422, until S0-2c2);
    - no provider total, tender or remarks.
- `InProcessPaymentLedger::postConcern()` follows the D-1b order after the caller's locks:
  1. key `SELECT … FOR UPDATE`;
  2. replay: lock the payment, then compare the body (`sameConcernBody`) and the stored selection. A match returns the first result with nothing written; a mismatch, or a key held by another source, gives 409;
  3. INSERT the C-7 row;
  4. store the selection (`CONCERN`), then the key row;
  5. `allocatePayment` with the DECIMAL string;
  6. sum = amount, otherwise 422.

  It never opens, commits or rolls back a transaction. It is the only writer of `payment_posting_keys`.

## 4. Behaviour changes (exactly four)

1. **Ledger key and selection rows:** every concern posting writes one `payment_posting_keys` row (`concern:{id}`, CONCERN) and one `payment_allocation_selections` row (CONCERN, ALL_OUTSTANDING) in the posting transaction.
2. **`ALL_OUTSTANDING`** instead of the default `ENROLLMENT_PRIORITY`. Enrollment items go first in priority order, then tuition (C-3).
3. **Refusals:**
   - non-bank channels (GCash, Maya, PayMongo, Other, empty) get the AC-41.26 message (C-5);
   - path (A) gets the C-4 message;
   - amount formats `LedgerMoney` does not accept get today's amount message: more than two decimals, an exponent, a sign, a leading zero, `.5` (AC-41.16).

   Nothing is written in any of these cases.
4. **`payment_channel = 'Bank'`** on the concern payment row (C-7), so the Verify INSERT now succeeds.

### Supporting changes (no other behaviour)

- The Verify branch is centavos end to end. The amount goes through `LedgerMoney::toCentavos`, so no `(float)`, `FILTER_VALIDATE_FLOAT` or float literal is left (AC-41.16).
- The notification amount is a DECIMAL string (`LedgerMoney::fromCentavos`). The label is "Verified payment concern (Bank Transfer)", read from `payment_method`, so it matches the old text (AC-41.15).
- The C-6 comment.
- The page dropdown has only `Bank Transfer`.
- G0-18 is added (Verify posts without an AUB statement match; blocked until S0-2c2 after the SPEC-42 import).
- D-1b order kept: concern row FOR UPDATE → reference scan FOR UPDATE → `lockBillingForPosting` → Ledger key lock → insert → selection → key → allocation (checked by the D-1b source-order test).

## 5. Parity vs `3b3e3ff` (allowed differences only)

`tests/payment-concern-verify-ledger-mariadb-regression.php --compare` runs the same 31 scenarios in a child process against the `3b3e3ff` versions of `modules/payment/includes` (`git archive` into a temp dir). Each scenario has its own fixture student, billing and concern.
- The strict compare is `tests/helpers/concern-parity-compare.php`. The initial fixture state must be identical in both runs, and every changed scenario must map to (1)–(4). Anything else fails.
- 8 synthetic self-test checks prove that the compare fails on unmapped differences.

| Server | Result | Unmapped | (1) | (2) | (3) | (4) |
|---|---|---|---|---|---|---|
| 11.8.8 | PASS 91 | **0** | 8 rows (4 selection + 4 key) | 0 | 10 | 6 |
| 10.4.32 | PASS 91 | **0** | 8 | 0 | 10 | 6 |

Mapping by scenario id:
- **(4)**: v01, v02, v03, v04, v12, o01. The old INSERT fails on the ENUM (1265, nothing written). The new code posts v01–v04, refuses v12 because the reference is already used by v01, and refuses o01 because the amount is above the outstanding total.
- **(3)**:
  - v05 `1500.505`, v06 `1e3`, v10 `+5`, v11 `0100.50` get the amount message;
  - c01 GCash, c02 Maya, c03 PayMongo, c04 Other, c05 empty get the channel message;
  - a01 (path A; the old code posted by `UPDATE payments`) gets the C-4 message.

  Nothing is written in any of these.
- **(1)**: the selection and key rows of v01–v04.
- **(2)**: 0. Not observable against base, because base path (B) never posts (§1.1). `ALL_OUTSTANDING` is proven by the contract test and the service test's standing checks (v01: M 300.00, L 200.00, T 900.00).
- Identical in both runs: v07 `-5`, v08 `0`, v09 `abc`, a02, d01, f01, b01, b02, rc01, x01, i01, h01, h02, r01, r02 (and the other fixtures).

## 6. Tests (real counts)

| Test | 11.8.8 | 10.4.32 | What changed |
|---|---|---|---|
| **New** `payment-posting-keys-migration-mariadb-regression` | PASS **43** | PASS **43** | New: guard ×4, already applied, rollback refuses with a row / works empty / refuses when absent, preflight → migration → validation from the files, AC-30.12 UPDATE/DELETE, PK, UNIQUE, FK RESTRICT (delete and renumber), CHECK ×8, ENUM, NULL, GATEWAY not bound, kit fail-closed (missing / changed trigger), crash restore (fatal, exit), end state |
| **New** `payment-ledger-concern-contract-mariadb-regression` | PASS **67** | PASS **67** | New: constructor refusals, GATEWAY/CASHIER refuse `concern`, amount formats, no transaction opened, rollback leaves nothing, C-7 row, ALL_OUTSTANDING across enrollment items and tuition (AC-30.05), selection and key rows, replay (AC-30.01), 409 on another amount / reference / date / actor / billing and on a key of another source (AC-30.02), above outstanding refused, duplicate bank reference → 1062, source order |
| **New** `payment-concern-verify-ledger-mariadb-regression` | PASS **90** (suite) / **91** (`--compare`) | PASS **90** / **91** | New: 31 scenarios through the real service, standing checks, parity, races (§7) |
| `payment-ledger-posting-contract-mariadb-regression` (GATEWAY) | PASS **71** | PASS **71** | CONCERN check now expects `INVALID_COMMAND` without evidence (was SOURCE_NOT_MOVED); count unchanged |
| `payment-paymongo-webhook-ledger-mariadb-regression` | PASS **37** | PASS **37** | Unchanged |
| `payment-ledger-cashier-contract-mariadb-regression` | PASS **113** | PASS **113** | Unchanged |
| `payment-cashier-walkin-ledger-mariadb-regression` | PASS **102** / **103** `--compare` | PASS **102** (`--compare` file is from 11.8.8; not run) | Unchanged |
| `payment-allocation-selection-migration-mariadb-regression` | PASS **35** | PASS **35** | Unchanged |
| `payment-cashier-or-race-mariadb-regression` (D-1b) | PASS **18** | PASS **18** | Concern order check: concern lock < reference scan < `lockBillingForPosting` < `->postPayment(`; no direct payment/allocation write; count unchanged |
| `payment-cashier-ledger-no-float-regression` | PASS **56** (was 40) | PASS **56** | +16: `verifyConcern` and `postConcern` have no float cast, `floatval`, `FILTER_VALIDATE_FLOAT` or float literal |
| `payment-allocation-integrity-regression` | PASS **24** | PASS **24** | Concern check now: `beginTransaction` < `->postPayment(` < `->commit()` in `verifyConcern`, and `postConcern` allocates; count unchanged |
| `payment-aub-matching-regression` | PASS (no count) | PASS | Unchanged |
| `payment-mis5c-receipt-ocr-regression` | PASS **56** | PASS **56** | Unchanged |
| `payment-accounting-role-matrix-regression` | PASS **226** | PASS **226** | Unchanged |

GATEWAY (71, webhook 37) and CASHIER (113, walk-in 102/103) counts did not change.

**Full suite on 11.8.8** (`tests/run-suite.sh`, every `tests/*.php`, `logs\s0-2c-full-11.8.8\summary.tsv`): **91 tests: 84 PASS, 0 FAIL, 7 NOT RUN.**
- The 7 NOT RUN are environment gaps, each printing `SKIP:`:
  - `ACCOUNTING_REPORTING_TEST_DSN` not set: `payment-accounting-reporting-regression`;
  - `ACCOUNTING_REPORTING_TEST_DSN` not naming `payment_history_test`: 4 history export tests and `cashier-history-export-reliability-regression`;
  - `MANAGED_BILLING_TEST_DSN` not set: `managed-billing-run-mariadb-regression`;
  - no isolated School Sales DSNs: `payment-school-sales-catalog-concurrency-mariadb-regression`.
- 2 deployment preflights were listed as gates, not run.
- The FS-T10b flake (`payment-academic-term-concurrency-mariadb-regression`) PASSED on the first run ("truly parallel 30/30"), so no re-run was needed.

**10.4.32:** the required set and the three new tests (14 files). Full suite on 10.4.32: **NOT RUN** (not required).

### Mutations (each applied, run, restored, identical, 0 markers left; 11.8.8)

| # | Mutation | Test | Result |
|---|---|---|---|
| M1 | skip the key INSERT in `postConcern` | concern contract | **CAUGHT** (exit 1): "payment, selection and key rows are written inside the posting transaction" |
| M2 | `ConcernEvidence` accepts any channel | concern contract | **CAUGHT**: "AC-41.26 channel 'GCash' is refused (nothing was refused)" |
| M3 | `postConcern` allocates with `ENROLLMENT_PRIORITY` | concern contract | **CAUGHT**: the 1,400.00 posting is refused with "Verified payment exceeds the payable balance in the selected scope." (enrollment items total 500.00). Caught by an unexpected refusal, not by the allocation-order check that follows it |
| M4 | the migration file loses `trg_ppk_no_delete` | migration test | **CAUGHT** at the start: the kit's fail-closed parse "expected the 2 key triggers in payment-posting-keys-migration.sql, found trg_ppk_no_update". The database was not touched (end state CLEAN, 2 of 2 triggers) |
| M5 | the replay skips the body comparison | concern contract | **CAUGHT**: "AC-30.02 same key with another amount -> 409 (nothing was refused)" |
| M6 | the old `UPDATE payments` path (A) restored | service test | **CAUGHT**: "a01 path A … refused with the C-4 message (got ok)" |

The mutation script lives outside the repository. Each run compared a hash of the working-tree diff plus the untracked files before and after the run: identical every time. `grep S02C-MUTATION` finds 0 files. Logs: `logs\s0-2c-mutations-11.8.8\`.

## 7. Race (AC-41.11, `helpers/concern-verify-race-worker.php`)

| Server | Same concern, two processes | Two concerns, same billing | Busy | 1020 | Deadlocks |
|---|---|---|---|---|---|
| 11.8.8 (snapshot isolation ON) | **20/20** rounds: exactly one payment, one key, one selection, allocated once; the loser got "This concern has already been processed (Status: Verified)." | **20/20** rounds: both posted; paid = allocated, remaining = 5,000.00 − paid (no over-allocation) | 0 | **0** | **0** |
| 10.4.32 | **20/20** rounds, same result | **20/20** rounds, both posted, no over-allocation | 0 | **0** | **0** |

## 8. Writer inventory (statements that write `payments`, vendor and tests excluded)

FS-T13a final (2026-12-01): walang bagong `payments` writer o Ledger contract change. Ang bagong published-schedule billing writer at legacy billing guards ay nasa [FS-T13a report](FS-T13a_PUBLISHED_SCHEDULE_WRITER_REPORT.md). Historical S0-2c inventory pa rin ang table sa ibaba. Required compatibility checks PASS sa 11.8.8 at 10.4.32 matapos ang hiwalay na approved local test-schema repair; local commits lamang, awaiting push approval.

**10** left outside the Ledger, **none** in `PaymentConcernService.php`. That file writes only `payment_concerns`: the INSERT at line 52 and the UPDATEs at lines 135, 141 and 208.

| # | File:line | Statement |
|---|---|---|
| 1 | `modules/payment/api/paymongo/create-qr-payment.php:169` | `INSERT INTO payments` (Pending QR Ph) |
| 2 | `modules/payment/api/paymongo/create-qr-payment.php:231` | `UPDATE payments SET checkout_session_id, payment_intent_id` |
| 3 | `modules/payment/api/paymongo/create-qr-payment.php:289` | `UPDATE payments SET payment_intent_id …` |
| 4 | `modules/payment/api/paymongo/create-qr-payment.php:325` | `UPDATE payments SET payment_status = 'Failed'` |
| 5 | `modules/payment/includes/InternalPendingPaymentService.php:34` | `INSERT INTO payments` |
| 6 | `modules/payment/includes/InternalPendingPaymentService.php:75` | `UPDATE payments` |
| 7 | `modules/student-portal/api/cancel-payment.php:130` | `UPDATE payments` (cancel) |
| 8 | `modules/student-portal/api/check-payment-status.php:85` | `UPDATE payments` (status) |
| 9 | `modules/student-portal/api/resume-payment.php:78` | `UPDATE payments SET payment_status = 'Expired'` |
| 10 | `modules/student-portal/api/resume-payment.php:210` | `UPDATE payments` (resume) |

## 9. Known gaps

- Student fee selection on the concern form and its screen: S0-2c2, Figma first (LD-3, G-41.3). Until then every concern pays ALL_OUTSTANDING.
- AUB statement match before Verify: S0-2c2 after the SPEC-42 import (SPEC-41 PC-6, AC-41.19, AC-41.20). **G0-18**; Verify is dev only.
- OCR changes: none in this task.
- Digital receipt and the `payment.posted` outbox: S0-5.
- GATEWAY does not use `payment_posting_keys` yet (S0-2d). CASHIER keeps its OR-based idempotency.
- `InternalPendingPaymentService` still has no caller (clean-up task).
- The wide reference scan `UPPER(TRIM(reference_number)) … FOR UPDATE` still locks many rows (D-1b report §5, unchanged).
- Existing concern payment rows: 0 with `payment_channel = 'Bank Transfer'` (impossible by the ENUM). The 1 Verified `Payment Concern` row per dev database (channel GCash) is not changed.
- Amount formats newly refused with today's amount message: more than two decimals, an exponent, a `+` or `-` sign, a leading zero, `.5` (parity type (3)). `-5`, `0` and text were already refused.
- The empty channel now gets the AC-41.26 message instead of "Select a valid payment channel." (parity type (3), c05).
- `PaymentNotificationService::notifyVerifiedPayment` still declares `string|float`. The concern path now passes a DECIMAL string; the signature is unchanged (other callers).
- **Pre-existing, unchanged:** "Select the student billing to credit before approval." is shown as the generic error with a reference, not as a validation pop-up. `PaymentSafeError::INTERNAL_TEXT` matches `\bSELECT\b` case-insensitively. It is the same on `3b3e3ff` (scenario b01, identical in both runs). Fixing the wording or the pattern is a separate task.

## 10. Files changed

| File | Change |
|---|---|
| `modules/payment/includes/ledger/PaymentLedgerPosting.php` | `ConcernEvidence`; CONCERN accepted with `assertConcernCommand` |
| `modules/payment/includes/ledger/InProcessPaymentLedger.php` | `postConcern`, `sameConcernBody` |
| `modules/payment/includes/PaymentConcernService.php` | Verify branch through the Ledger; path (A) refused; Bank Transfer only; centavos; C-6 comment |
| `modules/payment/pages/accounting/payment-concern-portal.php` | Line 331: dropdown has only Bank Transfer |
| `modules/payment/database/migrations/payment-posting-keys-{preflight,migration,validation,rollback}.sql`, `-schema-impact.md` | New |
| `docs/payment-rebuild/G0_BLOCKER_REGISTER.csv` | G0-18 row |
| `tests/payment-posting-keys-migration-mariadb-regression.php`, `tests/payment-ledger-concern-contract-mariadb-regression.php`, `tests/payment-concern-verify-ledger-mariadb-regression.php` | New |
| `tests/helpers/ledger-posting-key-test-kit.php`, `ledger-posting-key-swap-crash-worker.php`, `concern-ledger-test-kit.php`, `concern-parity-compare.php`, `concern-verify-race-worker.php` | New |
| `tests/payment-ledger-posting-contract-mariadb-regression.php`, `payment-cashier-or-race-mariadb-regression.php`, `payment-allocation-integrity-regression.php`, `payment-cashier-ledger-no-float-regression.php` | Updated for the new concern path (§6) |
| `docs/payment-rebuild/PROGRESS.md`, this report | Docs |

## 11. Rollback

1. Run `payment-posting-keys-rollback.sql` on each `_test` database. It refuses while key rows exist and never deletes ledger facts. The test kits remove their own rows, so after a clean run the table is empty.
2. Revert the S0-2c branch commit. Without the table the S0-2c Ledger cannot post a concern, so the code and the table go together.
3. If concern postings exist, restore the pre-S0-2c backups listed in §1 and ask the owner about those postings.

## 12. Not done / limits

- Not pushed. No PR, no merge. Nothing on production, HostForge or a live PayMongo key. No real student data. `pms_payment_db` was read, never written, on both servers.
- No screen work beyond the dropdown line (C-5). The Officer page still shows the other form fields as before.
- Full suite on 10.4.32 not run (not required).
