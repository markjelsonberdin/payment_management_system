# D-1: Snapshot-Isolation Conflicts on MariaDB 11.8 (Report)

| Field | Value |
|---|---|
| Date | 2026-11-16 |
| Authorization | Owner, 2026-11-16: D-1 fix approved. Production was verified read-only by the owner: MariaDB 11.8.8, `innodb_snapshot_isolation = 1`, `REPEATABLE-READ`. |
| Branch / base | `fix/d1-snapshot-isolation` from `rebuild/future-payment-system` `48ab28e` |
| Test server | Portable MariaDB 11.8.8 (B-4), port 3307, `innodb_snapshot_isolation` **ON** for every run, production `sql_mode`, `time_zone +08:00`, `utf8mb4_uca1400_ai_ci`. It was never turned off. |

## Background (B-4 finding D-1)

On 11.8, with snapshot isolation ON, a transaction that first does a **plain read** (this opens its snapshot) and then **locks** a row that another request changed in between, gets error `1020 Record has changed since last read`. The new services translated only `1205` and `1213`, so `1020` became **HTTP 500**.

## 1. Locks first, no peek before the lock (new services)

| Service | Change |
|---|---|
| `FeeScheduleVersionService` | **Duplicate, update Draft, activate, archive Draft:** the "peek" read of the version (`fetchVersion(..., false)`) was removed from inside the write transaction. It now runs **before** the transaction starts, in autocommit, through a new `write(..., $beforeTransaction)` hook. Inside the transaction the first statements are the locks, in the documented order (term `LOCK IN SHARE MODE`, group `FOR UPDATE`, version `FOR UPDATE`). The new `assertSameParents()` then checks that the locked version still has the hinted term and group; if not, 409. A version's term and group never change after creation, so this is only a guard. |
| `FeeScheduleVersionService` | **Copy Schedule:** the list of groups with an Active version in the source term is read before the transaction. Inside it, both terms are locked (shared, id order), then every such group (`FOR UPDATE`, id order), and only then is the copy plan read. A plan that needs an unlocked group gives 409. |
| `FeeScheduleVersionService` | **`archiveDraftsOfTerm`** (called inside the term service's archive transaction): the Drafts are now found with a **locking** read (`FOR UPDATE`) before their groups are locked. This is safe because the term service already holds that term `FOR UPDATE`, so no schedule writer can be waiting on those Drafts. |
| `FeeCatalogService` | **Update breakdown, archive/restore breakdown:** same pattern. The breakdown hint is read before the transaction; inside it, group `FOR UPDATE`, then breakdown `FOR UPDATE`, then `assertSameGroup()` (a breakdown's group is fixed, FS-01). |
| `AcademicTermService` | **No change needed.** Every write already takes the calendar lock first (`acquireLocks`, before the outbox lookup), then locks its AY or term row before any plain read. |

The envelope (`SchoolSalesCatalogMutationInfrastructure::execute`) was checked as well: its first statement is the optional caller lock, then the outbox lookup with `FOR UPDATE`. It opens no snapshot before the business locks.

## 2. Safety net: 1020 → 409, never 500

- **Translation.** `FeeScheduleVersionService::write`, `FeeCatalogService::translate`, and `AcademicTermService::translate` now treat `1020` exactly like `1205` and `1213`. They map it to `SCHEDULE_CONCURRENCY_CONFLICT`, `CATALOG_CONCURRENCY_CONFLICT`, and `ACADEMIC_TERM_CONCURRENCY_CONFLICT`, each **HTTP 409**.
- **Message.** The three API messages now say: *"Someone else changed this … at the same time. Nothing was saved. Reload the page and try again."*

## 3. Tests on MariaDB 11.8.8 (snapshot isolation ON)

**New:** `tests/payment-snapshot-isolation-conflict-mariadb-regression.php` with worker `tests/helpers/fee-schedule-activate-api-worker.php`, added to the suite as part 9. On 11.6+ the test refuses to report PASS if snapshot isolation is OFF.

| Test | Result |
|---|---|
| **Static** | No `$peek = $this->fetch...` inside a write closure (Schedule, Catalogue); 1020 translated in all three services |
| **Error 1020 forced at the row lock** (test-only PDO, rolled back) | Fee Schedule activate → **409** `SCHEDULE_CONCURRENCY_CONFLICT`, reload message, still Draft, no audit row; the same request then succeeds. Fee Catalogue rename → **409** `CATALOG_CONCURRENCY_CONFLICT`, name unchanged, no audit row. Academic Term update → **409** `ACADEMIC_TERM_CONCURRENCY_CONFLICT`, unchanged, no audit row. |
| **Activation race through the API** (two processes, same Draft, same moment) | **10/10 rounds: exactly one 200 and one 409, never a 500**; one Active version and one audit row each round |
| D-1 regression total | **PASS 16** |
| FS-T8 Fee Schedule race (service level) | **10/10** (B-4 before the fix: **0/10** and 3/10) |
| **Full suite** `run-academic-term-tests.php` | **SUITE PASS 9/9** on 11.8.8: service 165, lock order 8/8, concurrency PASS (30/30, 30/30), API 60, catalogue 47 (rename races), schedule 50 (races 10/10), copy 22, published schedule 45 (race 4,634/4,634), D-1 16 |
| Fee Setup backend ×3 | PASS 55 ×3 |
| Static regressions (no database) | Fee Setup tabs 39, legacy view-only 26, role matrix 226, RBAC 24, permission management 25, allocation integrity 24, webhook signature 5, receipts in DB 27, shared UI 7, pop-up 21: all PASS |

These concurrency results count as PASS because they passed on 11.8 with snapshot isolation ON (owner rule). The suite was not re-run on XAMPP 10.4 in this task; production is 11.8.

## 4. Read-only scan of the production money paths (legacy code from `80dcc2b`; nothing changed)

**Rule checked.** Does a write transaction do a plain (non-locking) read before a later lock or update? How does it handle error 1020?

| Path | Transaction | Plain read before a later lock? | How 1020 is handled | Risk on 11.8 |
|---|---|---|---|---|
| **Cashier collection** `pages/cashier/payment-collection-portal.php` | `:166` to commit `:257` | **Yes.** Claim row and billing are locked first (`:170–174`, `:193` `FOR UPDATE`). Then `PaymentSecurityService::validatePaymentContext()` (`:204`) does **plain** reads (`PaymentSecurityService.php:55, 67, 72, 77, 123`). Then the OR number is locked: `OfficialReceiptService::reserve()` (`:223`) → `OfficialReceiptService.php:18` `SELECT … FOR UPDATE` on `official_receipt_sequences`, **a row that every collection updates**. Then `allocatePayment()` (`:249`) runs locking reads on billing items. | No code handles 1020. `catch (Throwable)` (`:284–289`) rolls back and redirects with `?error=` + **the raw exception text**, shown on the cashier page. | **HIGH.** Two cashiers posting at the same moment can make one of them fail with the raw SQL message `…1020 Record has changed since last read in table 'official_receipt_sequences'…`. Money stays correct (full rollback; the OR number is not consumed; the idempotency claim is rolled back so the retry works). |
| **School-item sale** `includes/CashSaleService.php` | `:25` to commit `:72` | **Yes.** Plain reads first: duplicate check `:27`, student `:34`. Then catalogue `FOR UPDATE` (`:40`), applicability `FOR UPDATE` (`:79`), and **OR number `reserve()` `:57`**. | `catch (Throwable)` `:74` rolls back and rethrows. The caller `payment-collection-portal.php:73` redirects with **the raw message**. | **HIGH**, same as above (shared OR sequence row) |
| **Concern approval** `includes/PaymentConcernService.php` | `:114` to commit `:195` | **Yes**, in the linked-payment branch: concern, reference, and payment are locked (`:116`, `:155`, `:162` `FOR UPDATE`); then **plain** `COUNT(*)` of allocations (`:167`); then `allocatePayment()` (`:190`) runs locking reads on the billing rows. | `catch (Exception)` in `pages/accounting/payment-concern-portal.php:51–52` redirects with **the raw message**. | **MEDIUM.** It fails only if the same student's billing changed between `:167` and the allocation. Money stays correct (rollback). |
| **PayMongo webhook** `api/paymongo/webhook.php` | `:193` to commit `:361` | **No.** The first statement is the payment `FOR UPDATE` (`:197`); no plain read before `allocatePayment()` (`:309`). | `catch (Exception)` `:378–384` → HTTP 400. PayMongo retries non-2xx deliveries; posting is idempotent. | LOW |
| **Allocation** `includes/PaymentAllocationService.php` | inside the caller's transaction, or its own `:30` | **No.** Payment, billing, allocations, and items are read `FOR UPDATE` (`:36–70`, `:202–243`). Plain reads only in `updateBillingSummary()` (`:257`, `:263`), after the locks, followed by an update of the already-locked billing row (`:276`). | Rethrows to the caller (`:156`) | LOW by itself; inherits the caller's snapshot (see cashier and concern) |
| **OR numbering** `includes/OfficialReceiptService.php` | caller's transaction | `INSERT IGNORE` (`:13`), `FOR UPDATE` (`:18`), `UPDATE` (`:27`): correct by itself | none | Exposed by any caller that reads first (cashier, school sale) |
| **QR payment start** `api/paymongo/create-qr-payment.php` | `:105` to commit `:192` | Student `FOR UPDATE` first (`:122`); plain reads after it (`:129/:135` pending payment, `:155` fee setting); then only an `INSERT` (`:169`), no later locking read | `catch (Throwable)` `:319` → 400 / `:343` → 500 | LOW |
| **Student cancel** `modules/student-portal/api/cancel-payment.php` (frozen) | `:90` | No: the first statement is `FOR UPDATE` (`:94–98`) | explicit 404/403/400/409 responses | LOW |
| **Bank statement import** `includes/bank_recon/BankReconciliationService.php` | `:31` to commit `:111` | Inserts plus a plain duplicate check (`:61`); the only update is the statement row it just inserted (`:110`) | `api/accounting/import-bank-statement.php:74` → 500 with a safe message for `PDOException` | LOW |

**Not scanned (outside the listed paths):** billing and assessment writers (`BillingService`, `ManagedStandardAssessmentWriter`, `ManagedBillingRunService`, `FeeBillingWorkflow`), `OcrUsageGuardService`, and personnel/permission services.

**Recommended next task (PROPOSED, needs approval; legacy code was not changed here).**
- **Cashier collection and school-item sale:** reserve the OR number (and take the other locks) **before** any plain read, or move the validation reads after all locks.
- **All three money pages:** map `1020`, `1205`, and `1213` to a plain "Someone else saved at the same time. Nothing was posted. Try again." pop-up, instead of showing the raw exception text. Showing raw text is also a CLAUDE.md §6 issue: it exposes internal SQL details.
- **Proof:** add a two-cashier race test on 11.8 (two collections at the same moment, the shared OR sequence) to prove the fix.

## Files

| File | Change |
|---|---|
| `modules/payment/includes/FeeScheduleVersionService.php` | Locks-first rewrite of 5 write paths plus `archiveDraftsOfTerm`; `write(..., $beforeTransaction)`; `assertSameParents()`; 1020 mapping |
| `modules/payment/includes/FeeCatalogService.php` | Locks-first for 3 breakdown writes; `write(..., $beforeTransaction)`; `assertSameGroup()`; 1020 mapping |
| `modules/payment/includes/AcademicTermService.php` | 1020 mapping only |
| `modules/payment/includes/{FeeSchedule,FeeCatalog,AcademicTerm}ApiController.php` | Conflict message now says "reload" |
| `tests/payment-snapshot-isolation-conflict-mariadb-regression.php`, `tests/helpers/fee-schedule-activate-api-worker.php` | New |
| `tests/run-academic-term-tests.php` | D-1 added as part 9 |

No schema change, no migration, no change to dev or production data.
