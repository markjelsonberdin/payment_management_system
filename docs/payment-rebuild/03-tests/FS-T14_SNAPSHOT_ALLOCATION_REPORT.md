# FS-T14 — Snapshot allocation final report

| Field | Resulta |
|---|---|
| Petsa | 2026-12-03, Asia/Singapore |
| Status | **ACTUAL: implementation complete; required checks PASS sa 11.8.8 at 10.4.32. Awaiting review; local commits only** |
| Handoff | Owner FS-T14 handoff rev 2, plus explicit owner-approved FT-2 SQLite test amendment |
| Branch / base | ledger/fs-t14-snapshot-allocation / ee62c68629407310bdfef333eed0d74994adb0eb |
| Original branch | demo/thursday-readiness @ 78bd362b2ac38a63a3f321dbdb33a16ecee81e0e |
| Governance | G0 NO-GO, P1 UNAUTHORIZED. Walang push, merge, production, HostForge, live provider o real student data |

## 1. Parity evidence first — ACTUAL PASS

Sa parehong MariaDB versions, zero legacy-only parity differences:

- Seven scope/query cases compare the copied ee62c68 SQL oracle with the actual new private scope query: GENERAL_PRIORITY, ENROLLMENT_PRIORITY, SPECIFIC_ITEMS, SPECIFIC_ITEM walk-in/online, online legacy-tuition refusal, CATEGORY_PRIORITY. Fixtures include several categories, equal priorities, paid/partly-paid items, Enrollment/Enrollment Assessment/Mid-term, at legacy tuition.
- CASHIER, GATEWAY at CONCERN each post through both actual Ledger versions in separate PHP processes against the same committed synthetic legacy fixture. Every parity process rolls back.
- Item/amount/order, resulting header/item balances at stored selection records are identical. Existing cashier/concern parity helpers report zero differences; an additional exact record comparison prevents any historical allowed-difference category from hiding a change.
- The baseline code root is the retained local FS-T13a-M review tree, verified byte-equal to ee62c68 before final runs. Hindi ang abandoned unfinished FS-T14 worktree ang oracle.
- Thirteen of the new 50 checks are direct query/Ledger parity checks. Walang waived parity difference, edited oracle to accommodate a difference, o parity retry.

Primary evidence under D:\Payment-Rebuild-Lab\evidence\fs-t14-rev2-20261203\: final-allocation-11.8.8/payment-snapshot-allocation-mariadb-regression.log and final-10.4.32/payment-snapshot-allocation-mariadb-regression/payment-snapshot-allocation-mariadb-regression.log.

## 2. Inspected at authority

ACTUAL: handoff rev 2, TU record, SPEC-30 rev 4, SPEC-20 rev 5, FS-05/FS-09, allocation queries/locks, Ledger selection/minimum paths, Cashier fetch/JS, billing classes, FS-T13a report, D-1b section 1, existing parity helpers, at CLAUDE.md. Both legacy writers store gross total_amount; discounts are separate. Walang gross/net disagreement.

Owner confirmed tapos na ang Thursday demo at walang ibang session. Clean ang prescribed worktree; no leftover DB/PHP/demo server before the initial run. Recorded original demo branch; created the instructed ledger branch from exact approved base. The older unfinished codex/fs-t14-snapshot-allocation worktree remains untouched and unmerged; its earlier policy is superseded.

The referenced standalone FS-T14_Scope.md / FS-T13a_code_review.md were unavailable in the supplied local folder/current SDD tree. Explicit FT-1/2/3 requirements in the supplied handoff governed the implementation; hindi claim na nabasa ang unavailable files.

Historical STOP: checkpoint 375d7c2 retained the failed MariaDB alias fixture. Actual billing.semester is ENUM('1st','2nd','Summer'), so '1st Semester' cannot be inserted. Owner explicitly approved the test-only amendment: alias reuse on isolated SQLite; real posting, parity and concurrency remain on MariaDB. Walang MariaDB schema alteration, SQL-mode relaxation o invalid ENUM coercion.

## 3. Ordering at scope changes

One private orderedScopeSql builder owns the joins and ordering. Cashier obtains the same order through a read-only accessor.

Order: legacy rows first -> legacy category priority -> snapshot priority NULL-last -> snapshot priority -> snapshot group id -> line order -> item id. Legacy snapshot fields are NULL, so a pure legacy scope retains category priority/item-id order.

Example: legacy category priorities 2 and 5 are paid before a schedule group with priority 1; that schedule group precedes a NULL-priority group. Within a schedule group, its immutable breakdown order controls the fill. Real Accounting priorities are data; no financial group ranking was hardcoded.

- SPECIFIC_ITEMS: listed items only; new order; existing whole-selection validation unchanged.
- GENERAL_PRIORITY: new order and LEFT JOIN, preserving category-less schedule items.
- ENROLLMENT_PRIORITY: same Enrollment/Enrollment Assessment source filter. Schedule tuition is included (TU-1); legacy category-1 tuition remains excluded (TU-2). Allocation never reads the marker flag (TU-3). The existing minimum calculation uses this same scope query.
- Online SPECIFIC_ITEM: schedule items accepted, including synthetic tuition; old legacy filter retained. Non-online single-item behavior unchanged.
- CATEGORY_PRIORITY: legacy items only; no schedule group matches a legacy category.
- Billing -> items lock order / FOR UPDATE clauses, amount/excess checks and updateBillingSummary are unchanged. Ledger contract and implementation sources are unchanged.

## 4. FT fixes at Cashier behavior

FT-1: schedule items map to NULL legacy category, never category 1. Legacy items retain f.category_id. Cashier returns the snapshot group id, snapshot display name and display-only tuition marker per item. Numeric legacy categories alone are offered in the category dropdown; specific items/all outstanding remain available.

The Cashier query and visible fee sequence use allocation order. Contiguous display sections prevent equal-priority legacy categories from regrouping A1/B1/A2 into A1/A2/B1. Category dropdown totals remain aggregated by category. Server sums/formatting use integer centavos and DECIMAL text. Existing JS display converts text for presentation; no posting amount policy moved into the browser.

Cashier validation is actual SQL + the trusted endpoint's pure grouping block + DOM-free execution of the actual JS predicate/render-data selection. Walang Registrar call, live browser/UI end-to-end claim, bagong screen, o banner.

OnlinePaymentValidationService itself is unchanged; only the shared map changes its schedule-category behavior. Real online pre-validation remains a known limitation.

FT-2: one semester canonical/alias helper is used by the term resolver and writer lookup. Four SQLite checks run the actual writer against a TEXT alias fixture: reuses the header, no duplicate, original semester text retained, exact totals. The SQLite-only PDO fixture strips unsupported FOR UPDATE; it proves alias behavior, not MariaDB locking. Canonical MariaDB append and native locking are tested separately.

FT-3: after header/items locks and before append writes, legacy items must reconcile: stored gross = sum amounts; balance = max(0, gross - discount - paid). Matching gross/paid/discount appends pass. Gross or remaining-balance mismatch returns exact REVIEW_REQUIRED_LEGACY_TOTALS message, HTTP 422; header/items/One-Time rows remain byte-equal.

Temporary database-name gate removed. An exact allowlisted non-_test scratch DB proves writer operation; production context provider still refuses. Tuition assessment is still skipped by the billing writer until DEF-11/FS-T16; synthetic allocation tuition fixtures do not enable real tuition assessment.

## 5. Files

| Files | Purpose |
|---|---|
| modules/payment/includes/PaymentAllocationService.php | Shared ordering/joins, scopes, Cashier order accessor and TU comments |
| modules/payment/api/fetch_collection_billing.php | Correct category/group identity, exact server money, ordered display sections |
| modules/payment/assets/js/payment-collection.js | Numeric legacy category options, ordered fee display |
| modules/payment/includes/billing/BillingContracts.php | Shared semester helper |
| modules/payment/includes/billing/PublishedBillingTermResolver.php | Reuses shared semester mapping |
| modules/payment/includes/billing/PublishedBillingCategoryMap.php | NULL for schedule legacy-category mapping |
| modules/payment/includes/billing/PublishedScheduleBillingWriter.php | Alias lookup, legacy reconciliation, guard removal |
| tests/payment-snapshot-allocation-mariadb-regression.php | New 50-check parity/snapshot/mixed/minimum/Cashier/concurrency suite |
| tests/helpers/snapshot-allocation-{test-kit,worker,races}.php | Synthetic fixtures, real old/new Ledger workers, actual overlapping postings |
| tests/helpers/published-billing-semester-alias-sqlite.php | Explicitly approved isolated alias proof |
| tests/helpers/published-billing-test-db.php | Adds only the exact non-_test scratch name to clone/drop allowlists |
| tests/helpers/cashier-category-options-check.js | DOM-free check of actual Cashier JS |
| tests/billing-published-schedule-writer-mariadb-regression.php | FT-1/2/3 tests, guard replacement, canonical native fixture |
| tests/payment-allocation-integrity-regression.php | Nullable snapshot fields in existing SQLite fixture, original 24 assertions retained |
| tests/payment-cashier-ledger-no-float-regression.php | Shared order/Cashier source coverage |
| docs/payment-rebuild/01-decisions/FS_Fee_Setup_Decisions_FS-01_to_FS-09.md | TU-1 supersession note; lecture + lab closed by TU-4 |
| docs/payment-rebuild/01-decisions/TU_Tuition_Enrollment_Priority_2026-12-03.md | Exact copy of owner record |
| docs/sdd/specs/SPEC-20-billing-and-assessment.md; SPEC-30-payment-history-and-ledger.md | Approved SDD copies with only requested TU annotations |
| This report; docs/payment-rebuild/PROGRESS.md | Final evidence and task status |

The rebuild tree had no repo copies of SPEC-20/30. Copies came from sdd/specs-wave-1-2 @ 9ebf986; source worktree unchanged. Only B-10/5.3 and L-9/AC-30.10 annotations differ from those approved copies; no other business rule rewritten. Owner TU record SHA-256 matches exactly: 279d855daf786fc51ba7a3f7a25c10e989e8b605230c06da68ebcb17869a6682.

## 6. Baseline and final tests — real counts

Initial 11.8.8 baseline before edits: 17 PHP suites PASS, zero FAIL/NOT RUN; every expected handoff count matched. FS-T12 SQL 65/65 PASS. No TF-1 rerun needed.

Final required/targeted run: **20 PHP suites PASS / 0 FAIL / 0 NOT RUN on each server**, plus FS-T12 SQL 65/65 on each.

11.8.8 full required run preceded the last Cashier display refinement. The three affected suites were rerun after it (snapshot allocation 50, writer 171, no-float 102), all PASS; the final strengthened display/consistency fixture reran snapshot allocation 50 PASS once more. 10.4.32 ran all 20 against final application code. Documentation only changed afterward.

| Suite | Baseline 11.8.8 | Final 11.8.8 | Final 10.4.32 |
|---|---:|---:|---:|
| FS-T12 SQL | 65 | 65 PASS | 65 PASS |
| New snapshot allocation | — | 50 PASS | 50 PASS |
| Published schedule | 45 | 45 PASS | 45 PASS |
| Fee schedule | 50 | 50 PASS | 50 PASS |
| Managed service | 32 | 32 PASS | 32 PASS |
| Managed writer | 24 | 24 PASS | 24 PASS |
| Managed run | 15 | 15 PASS | 15 PASS |
| Managed outbox | 17 | 17 PASS | 17 PASS |
| Snapshot conflict | 16 | 16 PASS | 16 PASS |
| Cashier Ledger | 113 | 113 PASS | 113 PASS |
| Walk-in Ledger | 102 | 102 PASS | 102 PASS |
| Selection migration | 35 | 35 PASS; internal 37/37 | 35 PASS; internal 37/37 |
| D-1b race | 18 | 18 PASS | 18 PASS |
| No-float | 91 | 102 PASS | 102 PASS |
| GATEWAY contract | 71 | 71 PASS | 71 PASS |
| Webhook | 37 | 37 PASS | 37 PASS |
| Allocation integrity | 24 | 24 PASS | 24 PASS |
| Concern contract | 67 | 67 PASS | 67 PASS |
| Published writer | 156 | 171 PASS | 171 PASS |
| Concern Verify service | — | 90 PASS | 90 PASS |
| Legacy assessment | — | PASS (suite has no numeric total) | PASS (suite has no numeric total) |

No-float 91 -> 102: 5 order-builder source checks + 1 builder-location check + 5 full Cashier fetch source checks. Billing-file money coverage already existed. No new floating-point money arithmetic. The pre-existing allocation float-tolerant adapter/signature remains unchanged for legacy callers; this is not a claim that every line of that old file is float-free.

Writer 156 -> 171, exact changes:
- Replaced the old forbidden-database assertion with term refusal on a PDO without DATABASE(); temporary gate is retired. Same check count; real non-_test scratch proof lives in the new suite.
- Corrected category-1 fixture to Tuition; changed Cashier schedule category expectation from 2 to NULL; changed unused category-validator expectation to refusal. Existing float rejection remains. Same check count.
- Updated synthetic conflict query prefix for the additional locked header fields; original conflict assertions retained.
- Added shared alias helper (1), isolated SQLite alias reuse/no duplicate/history/totals (4), native canonical reuse/no duplicate/gross-paid-discount append (3), two legacy mismatch refusals plus byte-equality (4), no schedule category alias (1), unchanged legacy online category acceptance/refusal (2): +15.

The new 50 also prove: schedule/mixed ordering, NULL-last stable ties, tuition included after higher-priority groups, equivalent immutable flag variants produce identical allocations, legacy tuition excluded, online tuition accepted by Ledger, both minimum rules for mixed/schedule-only, legacy category-only and FEE_GROUP refusal, Cashier SQL/display/dropdown, scratch gate retirement, provider refusal, and real mixed concurrency.

Race: two independent Ledger postings truly overlap on one mixed billing. Exactly one 1000.00 posts against 1600.33; loser rolls back rather than over-allocating. A separate real lock timeout exercises existing PaymentSafeError and returns the safe 409 worker outcome, without SQL/driver text or extra posting. Direct Ledger/process tests, not a live HTTP/payment-provider claim.

Historical development failures retained: original MariaDB alias ENUM stop; canonical paid fixture corrected after observing the existing billing INSERT trigger initializes gross-discount; missing test-only class imports and parity-record tuple shape corrected. Final logs have no PHP warnings/fatals. No failed baseline or parity difference was waived.

PHP lint: 15 changed/new PHP files PASS. Both changed/new JS files syntax PASS. Diff whitespace PASS. Full repository-wide suite: NOT TESTED in FS-T14; no claim that all unrelated modules were rerun.

## 7. Read-only counts, database state and backups

Preflight counts (no row data/student identifiers):

| Count | Dev pms_payment_db | pms_payment_db_test on 11.8.8 |
|---|---:|---:|
| Mixed legacy/snapshot billings | 0 | 0 |
| Snapshot items with NULL fees.category_id | 0 | 0 |
| Distinct billed groups with NULL snapshot priority | 0 | 0 |

Dev DB remained read-only. No application migration, ALTER, permission or Ledger-contract change. Test-only transient fixtures/allowlisted scratch schema clones retain actual FKs/CHECKs/triggers and are removed; no constraints disabled. Existing suite cleanup behavior is retained.

Servers ran one at a time on 127.0.0.1:3307. 11.8.8 snapshot isolation ON; production strict sql_mode and +08:00. 10.4.32 snapshot isolation n/a; same strict mode/time zone verified. External SUITE_ENV_FILE and baseline-root/Node settings only; no credentials committed.

Backups in D:\Payment-Rebuild-Lab\backups\fs-t14\rev2-20261203\:

| Backup | SHA-256 |
|---|---|
| pms_payment_db_test-11.8.8-before-baseline.sql | 9b421fc9900a5d1c98a13f4c6ebf834e9a65def4b8a0dbec037136ad76430716 |
| pms_core_db_test-11.8.8-before-baseline.sql | 5b6f08df90d590890ba4e0a60c7b90c1c88acb0128a79784c8164cd823ca398e |
| pms_payment_db_test-10.4.32-before-final.sql | 7394dabd20a4c63f7156341d75921e88c726ee45147e0877e5348cbcc66be8b3 |
| pms_core_db_test-10.4.32-before-final.sql | ad672d020b696594285c593aec0e08e45eeddcaa79ddabe327e1f72ba2e2e372 |

Final 10.4 inventory: billing/items/payments/One-Time/allocations/terms/groups = 0/0/0/0/0/0/0; scratch DBs = 0. Core roles/grants/accounts = 5/10/0. Semester ENUM unchanged. All source fixtures roll back/clean up; scratch clones removed on both versions.

Session-owned 11.8.8 was shut down normally for the switch; session-owned 10.4 was shut down normally after testing. Zero remaining DB/PHP workers; no force kill. The instructed ledger branch stays checked out, as required.

Evidence root: D:\Payment-Rebuild-Lab\evidence\fs-t14-rev2-20261203\. Main records: baseline-11.8.8/summary.tsv; final-11.8.8/summary.tsv; final-display-11.8.8/summary.tsv; final-allocation-11.8.8/summary.tsv; final-10.4.32/summary.tsv; both final fs-t12-validation.log; preflight-counts.log; FT-2_SCHEMA_STOP.log; post-test-inventory-10.log. Historical stopped checkpoint is 375d7c2.

## 8. Known limitations / financial and security risks

- FEE_GROUP remains refused; S0-2b2b. Multi-term SELECTED_ITEMS remains LD-1 and needs its own migration.
- PaymentValidationService and create-qr-payment.php are unchanged. Real online pre-validation can still block schedule items/tuition; resolve in S0-2d / SPEC-90. Ledger acceptance is not full online-payment readiness.
- Tuition/per-unit assessment, Registrar units, EJA line, and marker replacement remain FS-T16 / DEF-11. Lecture + lab approved; contract shape still open.
- One-Time re-charge after reversal remains FT-4 / SPEC-21; untouched.
- Alias stored-text behavior is SQLite-only by explicit amendment; current MariaDB ENUM cannot hold aliases. Native canonical append/transactions/parity/concurrency pass on both versions.
- Cashier read/JS checks are synthetic and DOM-free; no live Registrar/browser flow. Student portal frozen and unchanged. Production context stays closed.
- No observed duplicate/over-allocation/partial commit in covered paths. Existing legacy records are never repriced or rewritten. Historical allocations/replay behavior retained.
- G0 NO-GO / P1 UNAUTHORIZED unchanged. This task does not approve production, complete the entire P0, or authorize release.

## 9. Next approval

Ready for owner/code review of this final report and local diff. **Do not push and do not merge.** After review, explicit push approval is separate; integration requires the FS-T14-M handoff. No branch switch-back unless owner asks.

**TASK COMPLETED — WAITING FOR USER APPROVAL TO CONTINUE.**
