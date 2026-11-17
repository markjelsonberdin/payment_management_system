# D-1b: Cashier and School-Sale OR Race, Plus Safe Errors (Report)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Authorization | Owner, 2026-11-16: D-1b (one task, rebuild line only; production only through a later approved deploy) |
| Branch / base | `fix/d1b-or-race` from `rebuild/future-payment-system` `69fd397`. That branch was fast-forwarded first from `48ab28e` to `69fd397` (D-1); no force, nothing to `main`. |
| Test server | Portable MariaDB 11.8.8, port 3307, **`innodb_snapshot_isolation` ON** for every run, production `sql_mode`, `time_zone +08:00`. |

## 1. One lock order for every money posting

```
OR sequence  ->  cashier idempotency claim  ->  billing  ->  billing items  ->  payments / allocations
```

The order is written at the top of `OfficialReceiptService.php` and repeated in `CashierWalkInPaymentService.php`.

| Path | New order inside its one write transaction |
|---|---|
| **Cashier walk-in payment** (new `CashierWalkInPaymentService`, used by `pages/cashier/payment-collection-portal.php`) | 1. OR sequence `FOR UPDATE`.<br>2. Idempotency claim (insert, then `FOR UPDATE`). A replay commits here without using a number.<br>3. Billing and **all** its items `FOR UPDATE` (new `PaymentAllocationService::lockBillingForPosting()`).<br>4. Validation reads (`PaymentSecurityService`).<br>5. **OR number used** (`consume()`).<br>6. Payment insert, then allocation, then the claim is completed. |
| **School-item sale** (`CashSaleService::create`) | 1. OR sequence `FOR UPDATE`.<br>2. Catalogue rows `FOR UPDATE`.<br>3. Applicability rows `FOR UPDATE` (loaded once; they used to be locked per item later).<br>4. Student `FOR UPDATE`, as a lock-only statement.<br>5. Plain reads: replay check and student details. A replay commits without using a number.<br>6. **OR number used**.<br>7. Inserts. |
| **Concern approval** (`PaymentConcernService::verifyConcern`, Verify) | Concern, reference, and payment locks (unchanged).<br>Then **billing and all its items `FOR UPDATE`**.<br>Then the allocations read **as a locking read** (`SELECT allocation_id … FOR UPDATE`; it was a plain `COUNT(*)`).<br>Then the update and the allocation. No OR number on this path. |

**OR numbers.**
- `OfficialReceiptService` now has `lock()`, which locks and reads the next number, and `consume()`, which uses it with a guarded `UPDATE … WHERE next_number = ?`.
- Both posting paths take the number **only inside the transaction**. Any failure rolls back the whole transaction, so no number is used and no gap is left. `reserve()` (lock and use in one step) is kept but no longer used by any posting path.
- New `ensureSequence()` creates this year's sequence row **before** the transaction, in autocommit. It uses no number; a new row starts at 1.
  - **Why (found by the race test):** on the first receipt of a year, two cashiers both found no row, both inserted it, and **deadlocked** (1213). The safety net turned that into a clean 409, but `ensureSequence()` removes it.
  - `lock()` no longer runs `INSERT IGNORE` every time. On an existing row it took a shared lock that two postings then tried to upgrade, which can deadlock.

## 2. Safe errors on the three pages

New `PaymentSafeError`:
- **Busy.** `1020`, `1205`, `1213` (or SQLSTATE `40001`) show exactly: **"Someone else is saving at the same time. Nothing was saved. Please try again."**
- **Never raw text.** Raw SQL, driver, or PHP exception text is never shown. It goes to the server log as `[payment:<context>] correlation_id=… class=… driver=… message=… at file:line`, and the user gets a generic message with a short reference.
- **Validation messages.** A plain validation message our own code wrote for users is shown as is. It must be a plain `Exception`, `RuntimeException`, `InvalidArgumentException`, or `DomainException`, at most 300 characters, with no SQL, driver, or file text.
- **Delivery.** The message travels as a one-time **session flash**, not in the URL. The page shows it as an **icon pop-up** (`smsPopup.notify`). The text is JSON-encoded, so it cannot inject HTML.

| Page | Before | After |
|---|---|---|
| `pages/cashier/payment-collection-portal.php` (walk-in and school-item sale) | `?error=` + raw `$e->getMessage()`, shown as a red banner | Flash plus pop-up. `?error=` is no longer read at all. |
| `pages/accounting/payment-concern-portal.php` | Same; also `catch (Exception)` let PHP `Error`s become a 500 | Flash plus pop-up; `catch (Throwable)` |

## 3. Tests on MariaDB 11.8.8 (snapshot isolation ON)

**New:** `tests/payment-cashier-or-race-mariadb-regression.php`, with `tests/helpers/cashier-or-race-kit.php` and `tests/helpers/cashier-or-race-worker.php`. Added as part 10 of the suite. On 11.6+ the test refuses to report PASS if snapshot isolation is OFF.

| Check | Result |
|---|---|
| **Source order** | Walk-in: OR lock → claim → billing and items → validation → OR used. Sale: OR lock → catalogue → applicability → student lock → plain reads → OR used. No posting path uses `reserve()`. Concern approval: billing and items locked before the allocation read. Both pages: no `?error=`, no raw message, `PaymentSafeError` used. |
| **Part 1** (rolled back; error 1020 forced right after the OR lock) | Walk-in and sale: failure → busy message, **no OR number used, nothing posted**, and the next posting gets the **very next number**.<br>A replay returns the first receipt and uses no number.<br>An over-balance error shows the plain message and uses no number.<br>An internal SQL error shows only "Something went wrong… Reference: XXXXXXXX".<br>The pop-up escapes `</script>`. |
| **Part 2: two cashiers at the same moment, walk-in, 10 rounds** (odd rounds: two students; even rounds: same billing) | **20/20 posted**, 0 busy, **0 other (never a 500)** |
| **Part 2: two cashiers at the same moment, school-item sale, 10 rounds** | **20/20 posted**, 0 busy, 0 other |
| **OR numbers across both races** | **40 issued, unique and gapless**; the final sequence equals start + 40 |
| **Money reconciliation** | Walk-in paid 2,000.00 = allocated 2,000.00; billing remaining 20,000.00 − 2,000.00 = 18,000.00; 20 school sales recorded |
| **Before the `ensureSequence()` fix** (first run, no sequence row yet) | 1 posting failed with deadlock 1213 at `OfficialReceiptService.php:39`, shown as the clean 409. 39 numbers, still gapless. **This is why the fix exists.** |
| D-1b test total | **PASS 18** |
| **Full suite** `run-academic-term-tests.php` | **SUITE PASS 10/10** on 11.8.8: service 165, lock order 8/8, concurrency PASS, API 60, catalogue 47, schedule 50 (races 10/10), copy 22, published schedule 45 (5,242/5,242), D-1 16 (API race 10/10), D-1b 18 |
| Fee Setup backend ×3 | PASS 55 ×3 |
| **Static regressions** | Allocation integrity 24 (its source check now also reads the new service; the logic moved, behaviour unchanged), school-sales checkout 12, school-sales guard 35, role matrix 226, RBAC 24, permission management 25, receipts in DB 27, Fee Setup tabs 39, legacy view-only 26, shared UI 7, pop-up 21, webhook signature 5, security fixes 26, security hardening 96, production hotfix 41: all PASS |

Fixtures are synthetic (`D1B-TEST…`). The race rows are removed by the kit's clean-up in foreign-key order, and the OR sequence is restored (`CLEAN: 0 left`).

## 4. Other production pages that still show raw error text (scan only, nothing changed)

Found with `git grep getMessage()` on the merged production code, minus logging-only uses.

| Risk | Where | What the user sees |
|---|---|---|
| **HIGH** | `modules/student-portal/api/cancel-payment.php:147–152` | `catch (Exception)` → HTTP 500 JSON with `'message' => $e->getMessage()`: raw PDO text can reach students (module FROZEN) |
| **HIGH** | `modules/student-portal/api/resume-payment.php:225–226` | `die("Error processing resume payment: " . $e->getMessage())`: raw text on the student screen |
| **MEDIUM** | `modules/payment/api/accounting/import-bank-statement.php:78–80` | Any non-PDO `Exception` from the import is returned as `message` (PDO errors are already masked at `:74–77`) |
| LOW (domain messages only) | `api/accounting/managed-assessment.php:24`, `managed-billing-runs.php:35–36`, `officer-dashboard.php:6`, `mis_admin/payment-users.php:117`, `mis_admin/security-monitoring.php:56`, `pages/accounting/collection-reporting-integrated.php:67`, `pages/accounting_admin/dashboard.php:36` | Messages of our own validation/domain exceptions; database errors go to fixed text |
| OK | `api/accounting/fee-setup.php:119` (fixed messages; DB text used only to match constraint names), `api/accounting/ocr-scan-concern.php:62` (domain codes only), `pages/accounting/bank-reconciliation.php:41`, `payment-concern-portal.php:86` (logged; fixed text shown) | — |

The same `PaymentSafeError` approach fits the HIGH and MEDIUM rows (separate approved task). Student Portal is frozen, so its two rows need an owner decision.

## 5. Observations

- **Concern approval: wide reference check.** The duplicate-reference check (`PaymentConcernService.php:155`, `… WHERE UPPER(TRIM(reference_number)) = ? … FOR UPDATE`) cannot use an index, so it locks every payment row it scans. Under load it can make a cashier posting wait or deadlock (shown as the clean 409). Not changed here. A normalized, indexed reference column would remove it (needs a migration and approval).
- **Banners remain.** Generic "temporarily unavailable" banners remain on `payment-concern-portal.php:129` and `bank-reconciliation.php:76`. They show no raw text, but they still use banners (CLAUDE.md §14). Not changed.
- **Production.** Not touched. This reaches production only through a later approved deploy.

## Owner questions after approval (2026-11-17)

**a) `ensureSequence()`: idempotent under concurrency, never consumes a number, and starts at the OR format's first value.**

- **Idempotent (ACTUAL).**
  - It runs one autocommit statement: `INSERT IGNORE INTO official_receipt_sequences (sequence_key, next_number) VALUES ('OR-<year>', 1)`.
  - `sequence_key` is the table's **PRIMARY KEY** (`add_cashier_school_sales.sql:6–11`, `cashier-transaction-migration.sql:35–40`).
  - When two requests run it at once, one inserts and the other waits on that key, sees the duplicate, and changes nothing.
  - Each call is a single statement that holds only that one lock, so it cannot form a deadlock cycle, with another `ensureSequence()` or with a posting that holds the row `FOR UPDATE` (it simply waits until that posting commits).
  - Inside a caller's transaction it does nothing.
- **Never consumes a number (ACTUAL).**
  - It never updates an existing row: `INSERT IGNORE` leaves it untouched.
  - Only `consume()`, inside the posting transaction, advances `next_number`.
  - The race test proved it. The second run started with **no** sequence row; `ensureSequence()` created it, and the 40 receipts were exactly `…-000001` to `…-000040`, gapless.
- **Starting value and format (ACTUAL).**
  - It starts at `next_number = 1`, so the first receipt is `OR-<year>-000001`.
  - This is the same as the production migration seed (`add_cashier_school_sales.sql:13`: `CONCAT('OR-', YEAR(CURDATE())), 1`) and the unchanged production format `sprintf('%s-%06d', 'OR-<year>', n)` (`OfficialReceiptService`, as on `80dcc2b`).
  - The year comes from PHP `date('Y')` with `Asia/Manila` (`config/config.php:142`), matching the `+08:00` database session.
  - **Note:** no separate OR-format decision document exists in `docs/`. The format is the one already in production; the owner should confirm it is the approved format.
  - **Status (owner, 2026-11-17): ACTUAL, not APPROVED.** The format stays as it is until Accounting confirms it. This is an open owner/Accounting item, recorded in `ROADMAP_CHECKLIST_2026-11.md` section A. Accounting must answer:
    1. **Yearly reset:** does the series restart at 000001 every January? That is the current behaviour (key `OR-<year>`).
    2. **Official receipt vs acknowledgment receipt:** which document do cashier collections and school-item sales issue?
    3. **BIR-registered series:** is there a registered OR range or prefix that the numbers must follow?

    No code or data change is made until these are answered.

**b) Does concern approval issue an OR? No (ACTUAL).**
- `PaymentConcernService` has no reference to `OfficialReceiptService`, `reserve`, `receipt_number`, or `official_receipt_sequences`.
- A verified concern posts a payment without an OR number; these are online or bank payments verified by Accounting.
- So it takes no OR lock. Its locks follow the same order without that step: concern, reference, payment, then billing, billing items, allocations.
- If concern approval ever starts issuing ORs, it must lock the OR sequence first, as the cashier paths do.

## Files

| File | Change |
|---|---|
| `modules/payment/includes/OfficialReceiptService.php` | `ensureSequence()`, `lock()`, `consume()`; `reserve()` kept; lock-order doc |
| `modules/payment/includes/CashierWalkInPaymentService.php` | New: walk-in posting moved out of the page, lock-first |
| `modules/payment/includes/CashSaleService.php` | Lock-first order; applicability locked once; OR lock and use split |
| `modules/payment/includes/PaymentConcernService.php` | Billing and items locked before the allocation read; locking allocation read |
| `modules/payment/includes/PaymentAllocationService.php` | `lockBillingForPosting()` |
| `modules/payment/includes/PaymentSafeError.php` | New: safe user errors, server log with correlation id, flash, pop-up |
| `modules/payment/pages/cashier/payment-collection-portal.php` | Uses the service; safe errors; pop-up; no `?error=` |
| `modules/payment/pages/accounting/payment-concern-portal.php` | Safe errors; pop-up; `catch (Throwable)` |
| `tests/payment-cashier-or-race-mariadb-regression.php`, `tests/helpers/cashier-or-race-{kit,worker}.php` | New |
| `tests/payment-allocation-integrity-regression.php` | Source check also reads the new service |
| `tests/run-academic-term-tests.php` | D-1b added as part 10 |

No schema change, no migration, no change to dev or production data.
