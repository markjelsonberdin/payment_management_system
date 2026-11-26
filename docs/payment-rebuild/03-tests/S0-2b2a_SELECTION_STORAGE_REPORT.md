# S0-2b2a: Stored Selection, Several Fees, Enrollment Minimum (Cashier, backend only) — Report

| Field | Value |
|---|---|
| Date | 2026-11-25 |
| Authorization | Owner (Jay), 2026-11-25: B2-1 to B2-5 = A. One task; dev-only migration on local `_test` databases only; one local commit; no push |
| Branch / base | `ledger/s0-2b2a-selection-storage` from `origin/rebuild/future-payment-system` **`6fe5506`** (S0-2b merged; checked with `git ls-remote` and an explicit fetch of that branch). Nothing to `main` |
| Owner decisions | **B2-1 = A** backend only, today's screen and legacy items (Fee Group, snapshot order, new screen, automatic mode = S0-2b2b). **B2-2 = A** new Ledger-owned append-only tables; `payments.allocation_context` not changed. **B2-3 = A** no backfill. **B2-4 = A** enrollment minimum only. **B2-5 = A** no multi-term payments. **Test clean-up (2026-11-25, asked during the run):** only the test kit, only on `pms_payment_db_test`, swaps the append-only triggers to remove its own fixture rows; the migration has no bypass |
| Schema | **Two new tables** (`payment_allocation_selections`, `payment_selection_items`) with five triggers. No change to `payments`, `billing`, `billing_items`, `payment_allocations` |
| Servers | MariaDB **11.8.8** (`innodb_snapshot_isolation` ON, production `sql_mode`, `+08:00`) and XAMPP MariaDB **10.4.32**, both on 127.0.0.1:3307, one at a time. PHP 8.2.12 CLI |
| Dev DB `pms_payment_db` | **Read only** (§3.6 `SELECT` counts in a `READ ONLY` transaction). Not written |

Labels: **ACTUAL** = seen in the code or database. **NOT TESTED** = not run. Specs: SPEC-30 rev 4 (§7.1, §7.1.1, §7.2 steps 4–6, §7.3, L-9), SPEC-31 rev 3 (K-4, K-10, WK-2), SPEC-20 §8 (PAY-1), SPEC-A1 rev 4 (C-1, C-2). Owning service: **Payment & Ledger** (tables, contract, Ledger); Collections & Cashier (form input only).

## 1. Pre-flight (§1)

| Step | Result |
|---|---|
| 1. One session; no leftover `php` / `mariadbd` | **PASS** (none running; nothing listening on 3306/3307) |
| 2. `git status --porcelain` empty | **PASS** |
| 3. `origin/rebuild/future-payment-system` = `6fe5506…` | **PASS** (`git ls-remote`). The worktree's fetch refspec covers one other branch only, so the local tracking ref was stale (`c8168cb`); it was refreshed with an explicit `git fetch origin +refs/heads/rebuild/future-payment-system:refs/remotes/origin/rebuild/future-payment-system` before the branch was made. No config changed |
| 4. `git switch -c ledger/s0-2b2a-selection-storage origin/rebuild/future-payment-system` | **PASS** (branch did not exist locally or on the remote) |
| 5. Backups before the first run | `D:\Payment-Rebuild-Lab\backups\pms_payment_db_test-11.8.8-pre-S0-2b2a-20261125.sql`, `…\pms_payment_db_test-10.4.32-pre-S0-2b2a-20261125.sql` |
| 6. Baseline on 11.8.8 (6fe5506) | **PASS**, S0-2b counts: walk-in parity **71**, cashier contract **75**, GATEWAY contract **71**, webhook **37**, D-1b race **18**, no-float **27**, allocation **24** (`logs\s0-2b2a-baseline-11.8.8\`) |
| 7. `SHOW CREATE TABLE` (`payments`, `billing`, `billing_items`, `payment_allocations`) | Recorded in `logs\s0-2b2a-baseline-11.8.8\show-create-4-tables.txt`. `payments.payment_id` and `billing_items.billing_item_id` = `int(10) unsigned` (confirmed); `fee_categories.category_id` and `fee_catalog_groups.fee_catalog_group_id` = `int(10) unsigned`; all InnoDB `utf8mb4_unicode_ci` |

## 2. Migration (`modules/payment/database/migrations/payment-allocation-selection-*`)

Files: `-preflight.sql`, `-migration.sql`, `-validation.sql`, `-rollback.sql`, `-schema-impact.md`. Guard (FS-T12 C pattern): refuses unless `DATABASE()` is `pms_payment_db` or `pms_payment_db%_test`, unless from localhost, and when already applied; the migration also refuses unless both referenced keys are `INT UNSIGNED`.

| Table | Rules |
|---|---|
| `payment_allocation_selections` | PK `payment_id` (one row per payment), `fk_pas_payment` → `payments` RESTRICT, `posting_source` ENUM(GATEWAY, CASHIER, CONCERN), `selection_type` ENUM(ENROLLMENT_PRIORITY, ALL_OUTSTANDING, LEGACY_CATEGORY, SPECIFIC_ITEMS, FEE_GROUP), `chk_pas_targets` (category only for LEGACY_CATEGORY, Fee Group only for FEE_GROUP, both NULL otherwise), `created_at` |
| `payment_selection_items` | PK (`payment_id`, `billing_item_id`), UNIQUE (`payment_id`, `position`), `fk_psi_selection` and `fk_psi_billing_item` RESTRICT, `chk_psi_position` ≥ 1, trigger `trg_psi_before_insert` (items only for SPECIFIC_ITEMS) |
| Append-only | `trg_pas_no_update`, `trg_pas_no_delete`, `trg_psi_no_update`, `trg_psi_no_delete` SIGNAL 45000 (AC-30.12; same style as the One-Time fee ledger) |

No FK on `category_id` / `fee_catalog_group_id` on purpose: those tables belong to Fee Catalogue & Policy (SPEC-A1 C-2). Validation: 7 structure checks + 28 accept/reject tests in one rolled-back transaction + 1 "nothing left" check + setup = **37 checks**.

| Step | 11.8.8 | 10.4.32 |
|---|---|---|
| 1 preflight | READY (tables 0, trigger names 0, both keys `int(10) unsigned`, InnoDB, blocking rows 0) | READY (same) |
| 2 migration | APPLIED | APPLIED |
| 3 validation | **37/37 PASS** | **37/37 PASS** |
| 4 rollback (tables empty) | ROLLED BACK, 0 tables left | ROLLED BACK, 0 tables left |
| 5 migration again | APPLIED | APPLIED |
| 6 validation again | **37/37 PASS** | **37/37 PASS** |

Logs: `logs\s0-2b2a-migration-11.8.8\`, `logs\s0-2b2a-migration-10.4.32\`. Both `_test` databases are left **with** the migration applied (the S0-2b2a code needs it), with 0 selection rows and all five triggers.

## 3. Contract diff (`ledger/PaymentLedgerPosting.php`)

| Change | Detail |
|---|---|
| `AllocationSelection::SPECIFIC_ITEMS` | One **or more** items (at most `MAX_ITEMS` = 50). Still refused: empty, duplicate, non-positive, non-integer (`INVALID_COMMAND`). The old `SELECTION_NOT_SUPPORTED` for several items is removed. `FEE_GROUP` stays `SELECTION_NOT_SUPPORTED` |
| `toAllocationContext()` | Unchanged for one item (`SPECIFIC_ITEM`, id), so that path behaves as before. Several items → (`SPECIFIC_ITEMS`, null) |
| `allocationItemIds()`, `categoryId()`, `feeCatalogGroupId()` | New: the item list for several items; the stored targets. No allocation logic in the contract |
| `PostPaymentCommand::RECEIPT_NUMBER_PATTERN` | **R-3**: the pattern moved here (same text `/^OR-[0-9]{4}-[0-9]{6}$/D`). The contract file no longer `require`s `OfficialReceiptService.php`; `OfficialReceiptService::RECEIPT_NUMBER_PATTERN = PostPaymentCommand::RECEIPT_NUMBER_PATTERN` |
| `PostPaymentCommand::ENROLLMENT_MINIMUM_CENTAVOS` | 100000 (PHP 1,000.00, B2-4) |
| `LedgerPostingResult::$selectionCompared` | New optional last field (CASHIER replay only: true / false; null otherwise). **Not in `toArray()`**, so the GATEWAY result and the first-result comparison are unchanged |
| New error code | `BELOW_ENROLLMENT_MINIMUM` (422) |

## 4. Behaviour changes (exactly two)

**(1) Stored selection** (B2-2). `InProcessPaymentLedger::postCashier` writes one `payment_allocation_selections` row (`posting_source = 'CASHIER'`) right after the payment insert and before the allocation, plus one `payment_selection_items` row per item, in the order given, for SPECIFIC_ITEMS. Replay compares the stored selection (type, target, item list in order): same → the first result (`selectionCompared = true`); different → `IDEMPOTENCY_CONFLICT` 409. A Cashier row posted before S0-2b2a has no selection row (B2-3): compared on the body only, `selectionCompared = false`, no selection invented. The selection is read after the payment row is locked, so it is visible whenever that row is (same commit). Remarks are still not compared at the Ledger (the claim fingerprint guards them).

**(2) Enrollment minimum** (B2-4, AC-30.09, AC-31.07). For a CASHIER `ENROLLMENT_PRIORITY` posting the Ledger asks `PaymentAllocationService::enrollmentPriorityScopeCentavos()` (the **same scope query** the allocation uses: enrollment items of the billing, tuition excluded, `FOR UPDATE` on rows the Cashier already locked) before anything is written:

| Scope | Amount | Result |
|---|---|---|
| ≥ ₱1,000.00 | < ₱1,000.00 | `BELOW_ENROLLMENT_MINIMUM`: "Enrollment payment must be at least ₱1,000.00." |
| < ₱1,000.00 | < scope | `BELOW_ENROLLMENT_MINIMUM`: "Enrollment payment must be exactly the remaining enrollment balance of ₱750.00." (amount from `formatCentavos`) |
| any | > scope | refused by the allocation as before ("exceeds the payable balance in the selected scope") |
| 0 | any | refused by the allocation as before ("No eligible billing items found") |

GATEWAY and CONCERN are not affected. The Cashier service turns `BELOW_ENROLLMENT_MINIMUM` into a `RuntimeException` with the same message, so the Cashier sees it as a validation pop-up (a `LedgerPostingException` would otherwise show the generic error). The refusal happens after the OR lock and is rolled back: **no receipt number is used** (AC-31.05).

### Supporting changes (no other behaviour)

- **Allocation** (`PaymentAllocationService`): context `SPECIFIC_ITEMS` with an item list, **Cashier walk-in only**. Every listed item must belong to the payment's billing, be unpaid and have `remaining_amount > 0`; one invalid item refuses the whole posting ("One or more selected billing items are not payable for this billing."). The amount may be less than the items' total (the last item partly paid), never more. Order inside the selection: `fc.priority_order`, then `billing_item_id` (the GENERAL_PRIORITY order), with a code comment that **FS-T14 replaces it with the snapshot order**. The single-item `SPECIFIC_ITEM` path (portal QR flow, webhook) is unchanged.
- **Cashier service**: optional `item_ids[]` for `SPECIFIC_ITEM`. Refused before any database work, with the existing message style: mixed with `item_id`, another context, empty or not a list, non-integer / 0 / negative, duplicate, more than 50. Without `item_ids` the fingerprint fields are **byte-identical to S0-2b**; with `item_ids` one canonical field (`item_ids`, integers in the order sent) is added. Billing-level checks for several items use the same messages as `validatePaymentContext` ("Must be greater than zero", "cannot exceed the outstanding balance"). **The Cashier screen is not changed.**
- **R-3**: receipt pattern moved into the contract (see §3).
- **Test kits**: `tests/helpers/ledger-selection-test-kit.php` (new). Owner decision 2026-11-25: on `pms_payment_db_test` only, it reads the four append-only triggers with `SHOW CREATE TRIGGER`, drops them, deletes the selection rows of its own test payments, re-creates them from the exact text in `finally`, and checks they exist. Every cashier test refuses to start when a trigger is missing. The D-1b kit and the S0-2b kit call it before deleting their payments.
  **Follow-up (2026-11-25):** the start-of-test check now compares all **five** triggers (timing, event, table, body) with the migration file and fails closed on a missing, changed or extra trigger (before: only the four append-only names were counted). The restore runs in `finally` **and** from a shutdown handler, which also covers a fatal error and `exit()` during a swap (proven by `tests/helpers/ledger-selection-swap-crash-worker.php`). A killed process (`kill -9`, timeout kill, power loss) cannot be covered: up to four triggers stay dropped in `pms_payment_db_test` and the rows already deleted stay deleted; the next test run fails closed at its start. Repair: re-create the triggers from the migration, or rollback + migration, or the backup.

## 5. Parity vs `6fe5506` (allowed differences only)

The S0-2b parity scenarios were run with the `6fe5506` versions of `CashierWalkInPaymentService.php`, `PaymentSecurityService.php`, `InProcessPaymentLedger.php`, `PaymentLedgerPosting.php`, `PaymentAllocationService.php` and `OfficialReceiptService.php` (`git show 6fe5506:…`, 0 "S0-2b2a" markers) with `--legacy-parts-only --record`; the new files were copied back (`cmp` identical, 27 markers again), then the new code ran with `--compare`. The record now also holds the stored selections, compared separately.

| Server | Old code (6fe5506) | New code | Unmapped differences | Allowed |
|---|---|---|---|---|
| 11.8.8 (snapshot isolation ON) | PASS 71 | PASS 96 (95 + the comparison) | **0** | 7 × (1), 0 × (2) |
| 10.4.32 | PASS 71 | PASS 96 | **0** | 7 × (1), 0 × (2) |

Every difference, mapped:

| Payment | Difference | Mapping |
|---|---|---|
| P1 (p01 enrollment priority 1,200.00, scope 1,500.00) | new selection row CASHIER / ENROLLMENT_PRIORITY | (1) |
| P2 (p02 general priority, category sent) | new selection row CASHIER / ALL_OUTSTANDING (no category: general takes no target, as before) | (1) |
| P3 (p03 category A) | new selection row CASHIER / LEGACY_CATEGORY / A | (1) |
| P4 (p04 specific item B2) | new selection row CASHIER / SPECIFIC_ITEMS / [B2] | (1) |
| P5 (p05 general) | new selection row CASHIER / ALL_OUTSTANDING | (1) |
| P6 (p06 specific item T) | new selection row CASHIER / SPECIFIC_ITEMS / [T] | (1) |
| P7 (p07 general) | new selection row CASHIER / ALL_OUTSTANDING | (1) |

No parity scenario breaks the ₱1,000 rule: p01 pays 1,200.00 on a 1,500.00 scope; o01 (400.00 on 300.00 left) and o02 (nothing left) are above or outside the scope and are refused by the allocation exactly as before. So (2) does not occur in the 46 scenarios; it is proven by the new tests (§6).

**One existing check changed by (2)** (cashier contract test, §6): it posted ENROLLMENT_PRIORITY **400.00** on a **500.00** enrollment scope. That is now refused (`BELOW_ENROLLMENT_MINIMUM`, "exactly … ₱500.00"); the check now asserts the refusal and posts 500.00 instead (still: nothing to tuition).

## 6. Tests (real counts)

| Test | 11.8.8 | 10.4.32 | What changed |
|---|---|---|---|
| `payment-allocation-selection-migration-mariadb-regression` (**new**) | **PASS 29** (validation 37/37); follow-up: **PASS 35** | **PASS 29** (validation 37/37); follow-up: not run (11.8.8 only) | Follow-up adds 6 checks: the kit's start check accepts the migration triggers, fails closed on a missing (`trg_psi_before_insert`) and a changed (`trg_psi_no_update`) trigger, and a swap interrupted by a fatal error or `exit()` is restored by the shutdown handler. Guard refuses `information_schema` for all four scripts; already-applied refused, nothing changed; rollback refuses with a row, works when empty; preflight → migration → validation from the files; AC-30.12 UPDATE/DELETE refused on both tables; FK RESTRICT; CHECKs; items-only-for-SPECIFIC_ITEMS; end state clean |
| `payment-ledger-cashier-contract-mariadb-regression` (extended) | **PASS 112** (was 75) | **PASS 112** | Stored selection per type; rollback leaves none; replay same selection → first result (AC-30.01); other selection / item order / fewer items → 409 (AC-30.02); pre-S0-2b2a row → body only; 2 and 3 items (priority order, last partly paid, sum = amount, AC-30.05); other billing / paid item / above total refused, nothing written; minimum 999.99 / 1,000.00 at scope 5,000.00 and 500.00 / 750.00 / 750.01 at scope 750.00 with exact messages (AC-30.09, AC-31.07); tuition untouched (AC-30.10); GATEWAY not affected and writes no selection; R-3 source checks |
| `payment-cashier-walkin-ledger-mariadb-regression` (extended) | **PASS 95**; **96** with `--compare` | **PASS 95** / **96** | Selections recorded; Part 4: 11 `item_ids` input refusals (AC-31.13), several items through the service, fingerprint with `item_ids`, same form twice (AC-31.03), minimum as a validation pop-up with no OR number used and the next posting getting the next number (AC-31.05), same-form race with `item_ids` **20/20** |
| `payment-ledger-posting-contract-mariadb-regression` (GATEWAY) | **PASS 71** (same) | **PASS 71** | unchanged |
| `payment-paymongo-webhook-ledger-mariadb-regression` | **PASS 37** (same) | **PASS 37** | unchanged |
| `payment-cashier-or-race-mariadb-regression` (D-1b) | **PASS 18**: walk-in 20/20, sale 20/20, **0 busy, 0 other**, 40 OR numbers unique and gapless | **PASS 18** (same) | kit cleanup uses the selection helper |
| `payment-cashier-ledger-no-float-regression` (extended) | **PASS 40** (was 27) | **PASS 40** | + the scope total and the several-items branch of the allocation service (AC-30.06, AC-31.13) |
| `payment-allocation-integrity-regression` | **PASS 24** (same count) | **PASS 24** | the "target identifier" source check follows the new mapping (one item → legacy pair; several → list) |

**1020 / deadlocks:** none on 11.8.8 in any run. The two `driver=1020` log lines in the D-1b log are the test's own injected fault (`OrFaultPdo`), present in the baseline too. D-1b lock order unchanged: OR → claim → billing/items → validation → `consume()` → `postPayment` (minimum read on already-locked rows, insert, selection, allocation) → claim completed → commit.

**Full suite on 11.8.8** (`logs\s0-2b2a-after-11.8.8\`, 90 test files = the 89 of S0-2b + the new migration test): **79 PASS, 0 FAIL, 11 NOT RUN (environment)**. The 11 are the same as in S0-2b and are never counted as PASS: the 4 payment-history export tests (BLOCKED: `payment_history_test` DSN), accounting reporting (NOT EXECUTED: no DSN), managed-billing-run (Phase 5 migration not on the test DB), personnel deployment preflight (BLOCKED: Core DB), OCR probe `payment-mis5-production-preflight` (not configured, OCR paused), rendered-markup (no snapshots given), School Sales catalog concurrency (no Core/Payment test DSNs), the standalone academic-term service test (no `ACADEMIC_TERM_DEV_DSN`; its 165 checks run inside `run-academic-term-tests`, SUITE PASS 11/11). Several of them exit non-zero (BLOCKED / refused); they are mapped to NOT RUN by their reason, as in S0-2b. FS-T10b concurrency passed in this run. Fee Setup backend (55) and xlsx (6, XAMPP PHP for ZipArchive) ran in the scripted run.

**10.4.32:** the required set and the new tests above (8 files) all PASS. Full suite on 10.4.32: **NOT RUN** (not required).

### Mutations (each applied, run, restored, `cmp` identical, 0 markers left)

| Mutation | Test | Result |
|---|---|---|
| M1 remove the selection insert | cashier contract | **FAILS**: "AC-30.01 the replay compared the stored selection" |
| M2 remove the minimum check | cashier contract (minimum) | **FAILS**: "AC-30.09 ENROLLMENT_PRIORITY 400.00 on a 500.00 enrollment scope is refused (nothing was refused)" |
| M3 skip the selection comparison on replay | cashier contract | **FAILS**: "AC-30.02 same receipt number with another selection -> 409 (nothing was refused)" |
| M4 drop `trg_pas_no_delete` from the migration file | migration test | **FAILS**: validation 34/37 when the file is re-applied. Repair afterwards: the trigger re-created from the restored file (`logs\s0-2b2a-mutations-11.8.8\M4-repair.sql`), validation 37/37, 5 triggers |

## 7. R-1: read-only data check (§3.6)

Run in a `START TRANSACTION READ ONLY` … `ROLLBACK`, `SELECT COUNT(*)` only, no row data.

| Database | `billing` NULL or negative `remaining_balance` | `billing_items` NULL or negative `remaining_amount` |
|---|---|---|
| `pms_payment_db` (dev copy on 11.8.8; 3 billings, 93 items) | **0** | **0** |
| `pms_payment_db` (dev, XAMPP 10.4.32; 3 billings, 93 items) | **0** | **0** |
| `pms_payment_db_test` (11.8.8 and 10.4.32; empty after the runs) | **0** | **0** |

The production check stays for G0.

## 8. Known gaps

| Gap | Where it goes |
|---|---|
| Fee Group selection and the fee-schedule snapshot order inside a selection | S0-2b2b, after FS-T13 / FS-T14 |
| New Cashier screen and automatic mode choice ("still at the enrollment Payment step", PAY-1) | S0-2b2b, Figma frame first |
| GATEWAY and CONCERN store no selection yet | S0-2d (GATEWAY), S0-2c (CONCERN) |
| History page label "mode not recorded (before S0-2b2)" for pre-S0-2b2a rows | history-page task |
| Several terms in one payment (LD-1) | B2-5: not in S0-2b2 |
| `payments.allocation_context` still keeps the column default on Cashier rows | unchanged on purpose (B2-2); the stored selection is the record of the mode |
| Items whose fee has no `fee_categories` row cannot be paid through several-items (the GENERAL_PRIORITY join), so such a list is refused whole | FS-T14 (snapshot order replaces this join) |
| R-1 nit (S0-2b review): a NULL / negative stored balance now gives `STORED_AMOUNT_INVALID` instead of a business message | dev/test data checked: 0 rows; production check for G0 |
| The full suite on 10.4.32 | not run (not required) |

## 9. Files changed

| File | Change |
|---|---|
| `modules/payment/includes/ledger/PaymentLedgerPosting.php` | several items, `MAX_ITEMS`, `allocationItemIds()`, targets, `RECEIPT_NUMBER_PATTERN` (R-3), `ENROLLMENT_MINIMUM_CENTAVOS`, `selectionCompared`; no `require` of `OfficialReceiptService.php` |
| `modules/payment/includes/ledger/InProcessPaymentLedger.php` | minimum, store selection, replay comparison |
| `modules/payment/includes/PaymentAllocationService.php` | `enrollmentPriorityScopeCentavos()`, SPECIFIC_ITEMS branch |
| `modules/payment/includes/CashierWalkInPaymentService.php` | `item_ids[]`, fingerprint field, minimum message |
| `modules/payment/includes/OfficialReceiptService.php` | refers to the contract's pattern |
| `modules/payment/database/migrations/payment-allocation-selection-{preflight,migration,validation,rollback}.sql`, `-schema-impact.md` | **new** |
| `tests/payment-allocation-selection-migration-mariadb-regression.php`, `tests/helpers/ledger-selection-test-kit.php` | **new** |
| `tests/payment-ledger-cashier-contract-mariadb-regression.php`, `tests/payment-cashier-walkin-ledger-mariadb-regression.php`, `tests/payment-cashier-ledger-no-float-regression.php`, `tests/payment-allocation-integrity-regression.php` | extended / adjusted (§5, §6) |
| `tests/helpers/cashier-ledger-test-kit.php`, `tests/helpers/cashier-or-race-kit.php`, `tests/helpers/cashier-ledger-race-worker.php` | selection clean-up helper; 3 more fixture students; optional `item_ids` for the race worker |
| `docs/payment-rebuild/03-tests/S0-2b2a_SELECTION_STORAGE_REPORT.md`, `docs/payment-rebuild/PROGRESS.md` | this report; one progress line |

## 10. Rollback

1. On each `_test` database: `payment-allocation-selection-rollback.sql` (refuses if any selection row exists; it never deletes ledger facts. The test databases are left with 0 rows, so it runs).
2. `git revert <S0-2b2a commit>`.
Both together: the S0-2b2a Ledger writes the new tables and fails without them; the S0-2b code (6fe5506) runs without them.

## 11. Not done / limits

- **NOT TESTED:** the Cashier page in a browser (the screen is unchanged; the service is covered); HostForge; PHP 8.3/8.4; the full suite on 10.4.32.
- No production, HostForge, live PayMongo key or real student data. Writes only to `pms_payment_db_test` (11.8.8 and 10.4.32), both backed up first. The dev DB `pms_payment_db` was only read (§7).
- One local commit; **not pushed**, no PR, no merge.

## Addendum: review fixes (bf5c072, 2026-11-25)

Code review: reviews/S0-2b2a_code_review.md (APPROVE after fixes).

| ID | Fix | Evidence on MariaDB 11.8.8 |
|---|---|---|
| S2A-1 | storedSelection() reads payment_allocation_selections and payment_selection_items with FOR UPDATE, so a replay sees the latest committed selection under REPEATABLE READ or snapshot isolation; comment corrected; source check added | Cashier contract PASS 113 |
| S2A-2 | Strict parity compare (tests/helpers/cashier-parity-compare.php): no bulk acceptance of the state; each type-(2) posting is taken out of the old state by scenario id and every state part must then be equal; 7 self-test checks | Walk-in parity PASS 103; --compare vs 6fe5506: 0 unmapped, 7 x (1), 0 x (2) |

Other counts on bf5c072 (11.8.8): migration test 35 (validation 37/37), D-1b race 18, no-float 40, GATEWAY contract 71, webhook 37. 10.4.32 was not re-run for bf5c072; its S0-2b2a counts (f09738b) are in the tables above.
