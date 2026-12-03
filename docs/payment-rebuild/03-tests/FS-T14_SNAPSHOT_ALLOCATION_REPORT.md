# FS-T14 — Snapshot allocation checkpoint (BLOCKED)

| Field | Resulta |
|---|---|
| Petsa | 2026-12-03, Asia/Singapore |
| Status | **BLOCKED — FT-2 alias fixture requires a value absent from the actual semester ENUM. Partial implementation only; hindi ready for review approval/push/merge** |
| Handoff | Owner file `C:\Users\Jay\Documents\SDD\CLAUDE_CODE_HANDOFF_FS-T14_snapshot_allocation.md`, rev 2 |
| Branch / base | `ledger/fs-t14-snapshot-allocation` / `ee62c68629407310bdfef333eed0d74994adb0eb` |
| Original branch | `demo/thursday-readiness` @ `78bd362b2ac38a63a3f321dbdb33a16ecee81e0e` |
| Governance | G0 NO-GO, P1 UNAUTHORIZED. Walang production, HostForge, live provider o real student data |

## 1. STOP condition at parity status

**BLOCKED, ACTUAL:** required FT-2 fixture insert ng `semester='1st Semester'` failed with MariaDB 1265 (Data truncated for column semester). Read-only information_schema inspection confirmed sa parehong dev `pms_payment_db` at local `pms_payment_db_test`:

`billing.semester = ENUM('1st','2nd','Summer') NOT NULL`, maximum length 6.

Hindi puwedeng i-store ang required alias sa actual MariaDB fixture schema. Ang §2.4 / §3 ng handoff ay humihingi ng actual alias billing na ma-reuse; ang §6 ay nagsasabing stop kapag ang change ay tatama sa schema. Walang ALTER, SQL-mode relaxation, invalid ENUM coercion, alternate-schema fixture o SQLite substitute na ginawa para lampasan ito. Huminto sa conflict na ito bago new parity/compatibility runs.

**Parity evidence: NOT TESTED sa modified code.** Walang parity difference na na-observe o itinuring na acceptable; hindi pa umabot sa required new oracle/Ledger parity checks. Hindi pinalitan ng baseline PASS ang missing new parity evidence.

Evidence: `D:\Payment-Rebuild-Lab\evidence\fs-t14-rev2-20261203\FT-2_SCHEMA_STOP.log` at `development-writer-1/billing-published-schedule-writer-mariadb-regression.log`.

## 2. Ininspeksyon at pre-flight

ACTUAL: nabasa ang handoff rev 2, TU decision record (flat owner file `SDD\TU_Tuition_Enrollment_Priority_2026-12-03.md`), SPEC-30 rev 4, FS-05 / FS-09, allocation scopes/locks, Ledger selection/enrollment-minimum paths, Cashier fetch/JS, billing classes, FS-T13a report, D-1b §1, cashier/concern parity helpers at CLAUDE.md. Confirmed bago coding: parehong legacy BillingService at ManagedStandardAssessmentWriter ang nag-i-store ng **gross** sa total_amount; discount is separate. Walang gross/net disagreement.

Ang referenced standalone `plans/FS-T14_Scope.md` / `reviews/FS-T13a_code_review.md` ay hindi nahanap sa supplied local folder o current SDD branch tree; FT-1 to FT-3 details sa supplied handoff ang ginamit. Hindi claim na nabasa ang unavailable review file.

Owner explicitly confirmed tapos na ang Thursday demo at walang ibang session. Walang leftover PHP/MariaDB/demo web-server process bago magsimula. Clean ang prescribed worktree; remote base matched matapos explicit fetch. Bagong instructed branch ang ginawa; hindi nireuse ang lumang unfinished `codex/fs-t14-snapshot-allocation` worktree. Untouched at unmerged ang lumang work na iyon, na may superseded mixed-hold/tuition-exclusion behavior.

Portable 11.8.8 lamang ang sinimulan ng session: 127.0.0.1:3307, data directory `D:\Payment-Rebuild-Lab\data\mariadb-11.8.8`, innodb_snapshot_isolation ON, production sql_mode, time zone +08:00. Settings nasa external `SUITE_ENV_FILE` (`fs-t13a-11.8.8.env`), walang credential sa repository.

## 3. ACTUAL baseline counts bago edits

**17 PHP suites PASS, 0 FAIL, 0 NOT RUN**, through tests/run-suite.sh. Hiwalay na FS-T12 SQL: **65/65 PASS**. Lahat ng counts tugma sa handoff; walang TF-1 retry na kailangan.

| Suite | Baseline 11.8.8 | Modified checkpoint 11.8.8 | 10.4.32 sa task na ito |
|---|---:|---|---|
| FS-T12 SQL | 65 PASS | NOT RERUN | NOT TESTED |
| Published schedule | 45 PASS | NOT TESTED | NOT TESTED |
| Fee schedule | 50 PASS | NOT TESTED | NOT TESTED |
| Managed service | 32 PASS | NOT TESTED | NOT TESTED |
| Managed writer | 24 PASS | NOT TESTED | NOT TESTED |
| Managed run | 15 PASS | NOT TESTED | NOT TESTED |
| Managed outbox | 17 PASS | NOT TESTED | NOT TESTED |
| Snapshot conflict | 16 PASS | NOT TESTED | NOT TESTED |
| Cashier Ledger | 113 PASS | NOT TESTED | NOT TESTED |
| Walk-in Ledger | 102 PASS | NOT TESTED | NOT TESTED |
| Selection migration | 35 PASS | NOT TESTED | NOT TESTED |
| D-1b race | 18 PASS | NOT TESTED | NOT TESTED |
| No-float | 91 PASS | **102 PASS** | NOT TESTED |
| GATEWAY contract | 71 PASS | NOT TESTED | NOT TESTED |
| Webhook | 37 PASS | NOT TESTED | NOT TESTED |
| Allocation integrity | 24 PASS | **24 PASS** | NOT TESTED |
| Concern contract | 67 PASS | NOT TESTED | NOT TESTED |
| Published writer | 156 PASS | **FAIL, exit 255 — FT-2 alias fixture insert; incomplete run** | NOT TESTED |

No-float +11: shared ordering builder source coverage (5), builder-location check (1), Cashier fetch money source coverage (5). Walang existing check na tinanggal. Allocation integrity's SQLite fixture now models the four snapshot ordering columns; assertions remain 24. Walang application schema change.

Baseline evidence: `baseline-11.8.8/summary.tsv` and `fs-t12-validation.log`. Development evidence: `development-writer-1/summary.tsv`. Earlier FS-T13a compatibility results are historical, hindi results ng modified FS-T14 code.

## 4. ACTUAL read-only counts (§1.7)

| Count | Dev pms_payment_db | pms_payment_db_test |
|---|---:|---:|
| Billings with both legacy and snapshot items | 0 | 0 |
| Snapshot items with fees.category_id NULL | 0 | 0 |
| Distinct billed snapshot groups with NULL priority | 0 | 0 |

Counts only; walang row data o student identifiers. Evidence: `preflight-counts.log`.

## 5. Partial changes at files

**IMPLEMENTED BUT NOT FULLY VERIFIED:**

- `modules/payment/includes/PaymentAllocationService.php`: shared joins/order builder for SPECIFIC_ITEMS, GENERAL_PRIORITY, ENROLLMENT_PRIORITY; LEFT JOIN; legacy-first, snapshot NULL-priority last; shared order accessor for Cashier. TU-1 schedule enrollment inclusion / TU-2 legacy tuition exclusion; online SPECIFIC_ITEM accepts schedule items without reading the flag. CATEGORY_PRIORITY restricted to legacy rows. Amount checks, summary function, lock clauses at Ledger contract unchanged.
- `modules/payment/api/fetch_collection_billing.php`: shared ordering, legacy category or NULL, snapshot group id and display-only tuition marker; separate legacy/snapshot group keys; exact centavo server sums / decimal-string balances. Original display arithmetic was float; rewritten only here for the required no-float coverage.
- `modules/payment/assets/js/payment-collection.js`: category options accept positive integer legacy ids only. Existing screen retained. DOM-free behavioral check NOT TESTED; JS syntax PASS.
- `modules/payment/includes/billing/PublishedBillingCategoryMap.php`: snapshot items always NULL; legacy f.category_id retained. `OnlinePaymentValidationService` itself untouched.
- `modules/payment/includes/billing/BillingContracts.php` and `PublishedBillingTermResolver.php`: shared semester canonical/alias helper.
- `modules/payment/includes/billing/PublishedScheduleBillingWriter.php`: alias-aware legacy lookup, locked gross/discount/paid consistency check before append, safe REVIEW_REQUIRED_LEGACY_TOTALS 422; temporary database-name guard removed. Production context provider remains fail closed. Alias append / mismatch checks NOT TESTED because the fixture failed first.
- `tests/billing-published-schedule-writer-mariadb-regression.php`: category 1 corrected to Tuition; planned FT-1/2/3 checks; guard replacement; new header-select prefix in synthetic conflict PDO; new Cashier ordering interpolation; legacy online policy checks. Run is FAIL/incomplete, hindi 156 PASS sa checkpoint.
- `tests/payment-allocation-integrity-regression.php`: SQLite fixture snapshot columns, explicit INSERT column list; all 24 original assertions PASS.
- `tests/payment-cashier-ledger-no-float-regression.php`: new builder/Cashier coverage, 102 PASS.
- Report na ito.

The shared alias helper check executed and passed; FT-2 actual legacy insert failed immediately afterward. The alias-reuse assertions, FT-3 mismatch byte-equality assertions, and later FT-1/online assertions were not reached. Existing production-provider refusal checks remain in the suite; no non-_test scratch proof completed.

Ordering TARGET implemented in SQL: legacy category priority/item id first; then snapshot priority NULL-last, group id, line order, item id. Halimbawa: legacy priority 2 -> legacy priority 5 -> schedule group priority 1 -> schedule group priority NULL. Schedule tuition belongs at its group priority, never excluded by the marker. **Behavior/parity of this new order remains NOT TESTED.**

## 6. Database changes, backups at cleanup

Walang migration, ALTER, permission change, dev write o schema bypass. Tests used synthetic local _test fixtures only. Fresh full backups bago baseline, sa `D:\Payment-Rebuild-Lab\backups\fs-t14\rev2-20261203\`:

| Backup | SHA-256 |
|---|---|
| pms_payment_db_test-11.8.8-before-baseline.sql | 9b421fc9900a5d1c98a13f4c6ebf834e9a65def4b8a0dbec037136ad76430716 |
| pms_core_db_test-11.8.8-before-baseline.sql | 5b6f08df90d590890ba4e0a60c7b90c1c88acb0128a79784c8164cd823ca398e |

After the failed development test's rollback: billing/items/One-Time ledger/allocations/terms/groups = **0/0/0/0/0/0**. Session-owned MariaDB stopped normally with its admin client; zero remaining database/PHP processes. Walang force kill. Retained ang instructed ledger branch; hindi nag-switch back sa demo.

## 7. NOT TESTED, risks at outstanding work

- New required snapshot-allocation suite, copied ee62c68 query oracle and CASHIER/GATEWAY/CONCERN allocation parity: NOT TESTED / not yet implemented in this branch.
- Mixed/NULL ordering, schedule tuition flag-invariance and online SPECIFIC_ITEM, minimum scope, new mixed-billing concurrency and safe 409: NOT TESTED.
- Non-_test scratch writer proof, full modified-code money regressions, 10.4.32 compatibility: NOT TESTED.
- TU record copy and superseded notes in FS-09 / SPEC-20 / SPEC-30: NOT DONE at stop. Existing records are not silently treated as updated.
- FEE_GROUP remains refused (S0-2b2b). Online PaymentValidationService / create-qr-payment unchanged (S0-2d); multi-term LD-1, FT-4 One-Time recharge, tuition assessment/DEF-11, UI and student portal remain out of scope.
- Financial risk: partial allocation/category/append changes lack the required parity and compatibility evidence. Checkpoint must not be pushed, merged or enabled. G0 NO-GO / P1 UNAUTHORIZED unchanged.
- No change to the schema/migration sources, permissions, Ledger contract or student portal. PHP lint (9 changed PHP files), JS syntax, and diff whitespace checks PASS; syntax is not financial validation.

## 8. Owner decision needed

BLOCKED pending an amended FT-2 test instruction consistent with the actual ENUM and no-schema rule, or a separately authorized schema task. No substitute test, migration or weakened check was invented. After the owner resolves this conflict: resume under the amended handoff, finish parity/TU docs/tests on both versions, then review -> explicit push approval -> separate FS-T14-M. **Walang push o merge sa run na ito.**

Ang required closing line sa ibaba ay report format lamang; BLOCKED at incomplete ang implementation validation sa checkpoint na ito.

**TASK COMPLETED — WAITING FOR USER APPROVAL TO CONTINUE.**
