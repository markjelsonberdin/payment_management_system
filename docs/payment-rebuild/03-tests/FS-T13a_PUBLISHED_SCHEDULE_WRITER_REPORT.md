# FS-T13a — Published-schedule billing writer final report

| Field | Resulta |
|---|---|
| Petsa | 2026-12-01, Asia/Singapore |
| Status | **ACTUAL: implemented; required compatibility checks PASS sa 11.8.8 at 10.4.32. Local completion; awaiting owner report/push approval** |
| Branch | billing/fs-t13a-published-schedule-writer |
| Base | origin/rebuild/future-payment-system = a0a68a503c4935bdfb547f0db020062d59baebf5; unchanged matapos ang final fetch |
| Owning service | Billing & Assessment; SPEC-20, SPEC-02 rev 5, SPEC-30, SPEC-A1 |
| Governance | G0 NO-GO; P1 UNAUTHORIZED; local commits lamang, walang push o merge |

## 1. Ininspeksyon at authority

ACTUAL: nabasa ang owner handoff sa C:\Users\Jay\Documents\SDD\CLAUDE_CODE_HANDOFF_FS-T13a_published_schedule_writer.md, CLAUDE.md, published-schedule contract, schema-impact note, term/context contracts, legacy writers, accounting API pattern, FS-T1 gap analysis, tests, at GitHub SDD branch sdd/specs-wave-1-2 @ 9ebf986. Reviewed ang sampung SDD specs, CH4 plan, READMEs at reviews. GitHub SPEC-02 rev 4 pa; local rev 5 ang ginamit ayon sa handoff. Mas luma rin ang local FS-T13 scope kaysa sa approved T13-1/2/3 decisions; handoff ang sinunod.

APPROVED na owner follow-ups: reuse ng existing clean task branch/base, hiwalay na local baseline/environment repairs, at synthetic tuition/Core permission fixtures matapos ireport ang naunang blockers. Walang ibang active Claude session ayon sa owner. Hindi nito ina-authorize ang production release o arbitrary schema changes.

APPROVED 2026-12-01 follow-up: matapos ireport ang missing migration C sa 10.4.32, owner explicitly approved backup, apply ng existing migration C sa local pms_payment_db_test lamang, synthetic Core fixture setup, at pagpapatuloy ng compatibility tests. Walang bagong migration design o production/dev writes na kasama sa authorization.

Walang production, HostForge, live PayMongo/Registrar, o real student data. Dev pms_payment_db ay read-only aggregate inspection lamang. External settings/evidence ay nasa D:\Payment-Rebuild-Lab\config\ at D:\Payment-Rebuild-Lab\evidence\fs-t13a\; walang credentials sa repository.

## 2. ACTUAL implementation at files

Walang Billing folder rule na nahanap sa docs/payment-rebuild; modules/payment/includes/billing/ ang ginamit ayon sa handoff fallback.

| Files | Resulta |
|---|---|
| includes/billing/BillingContracts.php | Safe exception/error contract, term reader interface, correlation ID |
| includes/billing/PublishedBillingTermResolver.php | Shared read-only AcademicTermService + PublishedFeeScheduleReader mapping at legacy guard |
| includes/billing/PublishedScheduleBillingWriter.php | Preview/generate/run; canonical billing lock bago items; isang transaction bawat student-term |
| includes/billing/PublishedBillingCategoryMap.php | Shared snapshot-to-legacy category mapping |
| includes/billing/PublishedScheduleBillingApiController.php | Permission/CSRF/action/scope checks, per-student results at sanitized audits |
| api/accounting/published-schedule-billing.php | Internal POST endpoint; safe 403/409/422/500; correlation ID |
| includes/BillingService.php | Generate at append refuse published terms |
| includes/FeeBillingWorkflow.php | Submit/start/chunk/retry guards bago writes |
| includes/ManagedStandardAssessmentWriter.php | Commit guard, compatible legacy exception path |
| api/fetch_collection_billing.php | LEFT JOIN category; snapshot group/category mapping; existing order retained |
| includes/OnlinePaymentValidationService.php | Shared category balance mapping; exact centavos, existing validation messages/policy |
| tests/billing-published-schedule-writer-mariadb-regression.php | Bagong 156-check suite |
| tests/helpers/published-billing-{test-db,race-worker,races,api-checks}.php | Guarded synthetic scratch DBs, real concurrent workers, real PHP-CGI endpoint checks |
| tests/payment-cashier-ledger-no-float-regression.php | Coverage ng lahat ng bagong billing PHP files, endpoint at online validator |
| tests/managed-billing-run-mariadb-regression.php | Dalawang invalid year-99 fixture ginawang valid year-4; authoritative provider year-1 retained; third run ID tracked para sa cleanup |

Lahat ng application paths sa table ay relative sa modules/payment/. Test paths ay repository-relative. Documentation: report na ito, S0-2c inventory cross-reference, at PROGRESS.md checkpoint.

Writer amounts ay galing lamang sa published reader contract. Group/line applicability follows provider program/year. Tuition flag skips bawat line na UNITS_UNAVAILABLE. OPEN non-Summer lamang; production context provider fails closed. Database guard permits pms_payment_db o *_test lamang hanggang FS-T14.

New header/item source = Enrollment; append source = Mid-term. Lahat ng snapshots isinulat; integer-centavo totals sa parehong transaction; zero new discount at walang scholarship lookup. Existing amounts/allocations untouched. Existing fee IDs are skipped across replacement schedule versions, kaya hindi nire-reprice o nadodoble ang parehong fee kapag nagbago ang breakdown-line ID. One-Time CHARGE at item atomic; duplicate ledger charge skips safely. Retry returns NO_CHANGE. Per-student failure does not undo ibang students. MariaDB 1062/1020/1205/1213 map to safe BILLING_CONFLICT_RETRY 409.

## 3. Writer inventory bago/pagkatapos at mapping

ACTUAL bago: BillingService::generateBilling / appendFeesToBilling; ManagedStandardAssessmentWriter::commitStudentAssessment; FeeBillingWorkflow submit/start/runChunk/retry na kumokontrol sa legacy writes.

ACTUAL pagkatapos: parehong legacy entry points, pero refuse published terms with TERM_USES_PUBLISHED_SCHEDULE at eksaktong handoff message. Bagong PublishedScheduleBillingWriter ang published-term billing writer. API controller ang internal entry point nito. Unmapped/legacy terms retain legacy behavior; dependency/read failures fail closed. Walang bagong payments writer. Hindi binago ang PaymentAllocationService o Ledger contract.

Mapping: academic_term_id uses AcademicTermService::term. Legacy academic_year trims at exact ay_code comparison. Trimmed case-insensitive 1st / 1st Semester -> 1st; 2nd / 2nd Semester -> 2nd; Summer -> Summer. Unknown pair returns unmapped. Published status/amounts come through PublishedFeeScheduleReader only.

L4 category mapping: ACADEMIC -> legacy ID 1 ayon sa handoff. NON_ACADEMIC -> nag-iisang Active category na Non-Academic o Non-Academic Fees matapos alisin spaces/hyphens at i-lowercase. Missing/ambiguous category maps NULL, fail closed. Legacy items retain fees.category_id. Parehong helper ang Cashier fetch at OnlinePaymentValidationService.

## 4. Read-only preflight counts at schema

ACTUAL 11.8.8: migration C columns, canonical unique keys, One-Time ledger, snapshot trigger at tatlong trg_otfl_* triggers present. billing_type ENUM Enrollment/Assessment/Adjustment. source_context VARCHAR(50) NOT NULL, accepts Enrollment/Mid-term.

managed_assessment_headers exact columns: managed_header_id, student_id, academic_year, semester, billing_id, created_by, created_at, updated_at. Existing key = student_id + academic_year + semester; walang academic_term_id. Hindi binago; bagong writer uses canonical billing student/assessment_term_key.

| Aggregate bago synthetic fixture proof | Dev pms_payment_db | 11.8.8 pms_payment_db_test |
|---|---:|---:|
| Terms na may Active group version | 0 | 0 |
| Legacy billings sa published terms | 0 | 0 |
| Unmapped academic_year/semester pairs | 1 | 0 |
| Groups na may tuition exclusion flag | 0 | 0 |

Counts only, walang student identifiers. Aggregate mapping used canonical ay_code/semester_type bytewise comparison para sa legacy collation differences. Runtime mapper accepts aliases na documented sa §3.

APPROVED synthetic proof: real ScheduleKit at published reader identified exactly one flagged tuition group at ibang billable group; rollback leaves no persistent schedule seed. New canonical pms_core_db_test has five roles, ten explicit process grants: Officer only = 1; Admin/Cashier/MIS/student = 0. Zero accounts imported. API synthetic sessions verified server-side behavior.

## 5. Database changes at backups

Walang application migration/schema file o production/dev permissions na binago sa implementation. May hiwalay na APPROVED local test-environment changes; hindi dapat tawaging zero database changes ang buong session.

- 11.8.8: existing Phase 5 migration sa empty billing_run_assignments, limang missing snapshot columns; existing run audit columns untouched. May pre-DDL full backup at exact type/nullability validation.
- 11.8.8: isang failed-teardown synthetic set transactionally cleaned matapos backup/reference guards; zero payments/allocations/One-Time references; zero scoped residue afterward. Walang FK disable.
- 11.8.8: bagong pms_core_db_test mula canonical repository Core DDL, limang synthetic roles at sampung grants; zero users/student imports. Hindi binago ang existing Core UI DB.
- Tests: tatlong allowlisted *_test scratch DB clones para sa race/API, guarded creation at cleanup. Source schedule fixtures rollback.
- 10.4.32: full backup muna; existing Phase 5 migration applied sa empty assignment table, exact five columns verified. Existing run audit columns untouched. Pagkatapos nito nakita ang missing migration C at huminto.
- 10.4.32 initial checkpoint: huminto sa missing migration C bago writer tests. Pagkatapos ng explicit owner approval: fresh backup, read-only migration preflight PASS (zero violations), existing migration C applied unchanged, SQL validation 65/65 PASS. Financial row counts/checksums unchanged, walang FK checks na dinisable.
- 10.4.32 approved follow-up: bagong canonical pms_core_db_test mula repository Core DDL, five roles/ten Officer-only grants/zero users; backed up bago tests. Real reader tuition proof rolled back cleanly. Walang pagbabago sa dev o existing Core DB.

External backup directory: D:\Payment-Rebuild-Lab\backups\fs-t13a\.

| Backup | SHA-256 |
|---|---|
| pms_payment_db_test-11.8.8-before-phase5-repair.sql | f3825d33e0ce364076bcb949a901e62a2586d5d2c6d32a5604080cc1ad359b52 |
| pms_payment_db_test-11.8.8-before-synthetic-cleanup.sql | 82a72054b0cc1136d73c537379d849f98e777057ca9c018a412e019dd4a54de0 |
| baseline-run2/pms_payment_db_test-11.8.8-before-fs-t13a.sql | 54fad421997acc1ca3183abeb5bdaf3efa5ad057b7fb9073c062f5a4d4808f13 |
| baseline-run2/pms_core_db_ui_test-11.8.8-before-fs-t13a.sql | 36fc0eb31d85a21d3d83511ad3a9f0cbca255c7cdcfca5ade9f7ac0040317f51 |
| pms_core_db_test-11.8.8-before-first-writer-tests.sql | 4fca90bf6d2db250f950cdb3f3119dd04f25dd91d21411cb577d4eecdedd6833 |
| pms_payment_db_test-10.4.32-before-fs-t13a.sql | cd01e5ebc547b2bf59ee6584a2f76fe4c92787a199b103681efa930809d3aaf7 |
| pms_payment_db_test-10.4.32-before-approved-migration-c.sql | 8b4972d700f0979f896440e9470c421323ba205a18587b53aa7bf3ca11cf8647 |
| pms_core_db_test-10.4.32-before-first-writer-tests.sql | e6da843f9076da8fcf89d5bddf2f84025050dff617266c07c0a6e3bc8eb2f6ce |

Backups retained; walang automatic restore/drop ng repaired source tables.

## 6. ACTUAL tests sa 11.8.8 at 10.4.32

Environment: 127.0.0.1:3307, snapshot isolation ON; STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION; +08:00.

Required baseline after approved repairs: 15 PHP suites PASS, zero FAIL/NOT RUN; FS-T12 SQL 65/65 PASS. Hindi tinanggal ang archived earlier failures (missing Phase 5 fields, invalid year, cleanup residue).

Final broad run: 96 PHP suite entries, **90 PASS / 6 NOT RUN / 0 unresolved FAIL**. Known TF-1 parallel-edit count flaked in run-academic-term-tests; original functional/concurrency output retained, one allowed rerun passed 11/11. Walang ibang baseline rerun exception. Deployment preflights excluded as gates.

Pagkatapos ng broad run, final safe-error/refusal-audit patch verified through six targeted suites, all PASS: new writer 156, managed service 32, managed writer 24, managed run 15, no-float 91, legacy payment-assessment regression. Broad run writer had 148 checks; final eight checks verify dependency failure safety at refused-request audits. Hindi claim na lahat ng 96 suites ay rerun pagkatapos ng final patch.

10.4.32 final compatibility run: **18 required/targeted PHP suites PASS, 0 FAIL, 0 NOT RUN**, through tests/run-suite.sh. New writer 156; FS-T12 SQL validation 65/65. Parehong final application code ng six targeted 11.8.8 checks; documentation lamang ang nagbago pagkatapos. Full 96-suite run sa 10.4.32: NOT TESTED; walang ganoong claim o requirement sa handoff. innodb_snapshot_isolation is unavailable sa 10.4.32 (n/a), expected; strict sql_mode at +08:00 verified.

| Required suite/check | Baseline 11.8.8 | Final 11.8.8 | 10.4.32 |
|---|---:|---:|---|
| FS-T12 SQL validation | 65 | 65 PASS | 65 PASS |
| Published schedule | 45 | 45 PASS | 45 PASS |
| Fee schedule | 50 | 50 PASS | 50 PASS |
| Managed assessment service | 32 | 32 PASS | 32 PASS |
| Managed writer | 24 | 24 PASS | 24 PASS |
| Managed run | 15 | 15 PASS | 15 PASS |
| Managed notification outbox | — | 17 PASS | 17 PASS |
| Snapshot conflict | 16 | 16 PASS | 16 PASS |
| Cashier Ledger contract | 113 | 113 PASS | 113 PASS |
| Walk-in Ledger | 102 | 102 PASS | 102 PASS |
| Allocation selection migration | 35 | 35 PASS; internal 37/37 | 35 PASS; internal 37/37 |
| D-1b OR race | 18 | 18 PASS | 18 PASS |
| No-float | 56 | 91 PASS | 91 PASS |
| GATEWAY Ledger contract | 71 | 71 PASS | 71 PASS |
| Webhook Ledger | 37 | 37 PASS | 37 PASS |
| Allocation integrity | 24 | 24 PASS | 24 PASS |
| Concern Ledger contract | 67 | 67 PASS | 67 PASS |
| New published writer | — | 156 PASS | 156 PASS |

Additional legacy payment-assessment suite: PASS sa parehong server; fee ID validation, direct Tuition rejection, ownership, historical label snapshot (walang numeric check-count claim).

No-float handoff count 40 predates S0-2c's 16 existing checks: actual baseline 56. Dagdag na 35 checks cover this task's new files/changed validator; final 91. Walang existing money assertion na tinanggal. Other required counts unchanged.

New 156 cover: term status/Summer, database guard, production provider refusal, applicability/narrowing, tuition skips, exact snapshots/totals, immutability, zero discount, one-time history/retry, group idempotency/isolation, version replacement, Mid-term/legacy append and byte-equal allocations, all legacy guards plus legacy behavior, safe reader errors, synthetic 1062/1020/1213 and real 1205, rollback after item/charge insertion failure, real overlapping worker SQL requests/final-state invariants, real direct API role/CSRF/action tests/audits, actual Cashier item query, online category balances.

Race scratch database proved one billing, two items, one One-Time charge; no duplicate charge or partial result. Real timeout returned safe 409; retry NO_CHANGE. Overlap evidence uses non-Sleep worker process-list activity plus final state, hindi claim ng observed dual InnoDB row-wait state.

Six NOT RUN, existing external DSN configuration missing:
- cashier-history-export-reliability-regression
- payment-accounting-reporting-regression
- payment-history-export-concurrency-regression
- payment-history-export-limit-regression
- payment-history-export-reliability-regression
- payment-school-sales-catalog-concurrency-mariadb-regression

Walang NOT RUN na ginawang PASS. No live provider calls.

Evidence under D:\Payment-Rebuild-Lab\evidence\fs-t13a\: baseline-11.8.8-run2/required-summary.tsv, final-11.8.8/summary.tsv, final-11.8.8/fs-t12-validation.log, final-11.8.8/run-academic-term-tests/first-run.log and retry/, final-safe-errors-11.8.8/summary.tsv, approved-repair-104/ (backup hashes, preflight/apply/validation/Core/tuition proof), final-10.4.32-required/summary.tsv and post-test-inventory.log.

## 7. Historical STOP sa 10.4.32 — resolved with owner approval

ACTUAL server verified: 10.4.32-MariaDB, same 3307 port, production sql_mode, +08:00; one server at a time.

Initial read-only information_schema check confirmed absent:
- billing.academic_term_id and assessment_term_key
- all eleven required billing_items snapshot columns
- uq_billing_one_assessment_per_term and uq_billing_items_student_term_breakdown
- one_time_fee_ledger and uq_otfl_one_charge
- trg_billing_items_snapshot_immutable and all trg_otfl_* triggers

Existing billing_type and source_context are compatible. Canonical pms_core_db_test also absent. The preparation script first completed the separately approved Phase 5 repair, then its ledger count failed with missing-table 1146. This is an environment preflight failure, hindi failed writer execution.

Handoff §6: "a required column, ENUM value or trigger is missing" required stop/report. Sa initial checkpoint, hindi nag-workaround, hindi inapply ang migration C, at hindi nagpatuloy sa tests. Evidence retained: phase5-fixture-10.4.32.log and stop-104-schema.log. Owner subsequently approved the exact local repair; results nasa §5–6. Hindi binura o tinawag na PASS ang historical failure.

ACTUAL final inventory sa 10.4.32: required header columns 2; unique indexes 3; immutable/ledger triggers 4; financial rows billing/items/ledger/allocations = 0/0/0/0; term/group/version/line fixture rows = 0/0/0/0; scratch DB residue = 0. Core roles/grants/users = 5/10/0. MariaDB 10.4 shut down normally pagkatapos tests; portable 11.8.8 restored, snapshot isolation ON, strict mode, +08:00. Iisang database server process, walang naiwan na PHP worker.

## 8. Known limitations, financial/security findings

- FS-T14 OPEN: PaymentAllocationService's three category INNER JOIN queries remain unchanged. Cashier visibility/category balance PASS does not certify full payment allocation for all snapshot-only items. No production enablement.
- Existing live online route calls a different PaymentValidationService, still legacy category/Tuition logic. The handoff-specified OnlinePaymentValidationService was changed/tested; full online route readiness is NOT TESTED and needs separately scoped integration.
- Exception queue: NOT TESTED, explicitly out of scope (AC-20.01). UI/legacy screen switch-off: FS-T13b.
- Tuition/per-unit: skips until DEF-11/FS-T16; no assumed units. Scholarships/discount engine out of scope.
- Legacy appends flag has_legacy_items; existing unmapped dev pair retained. No historical One-Time backfill/migration claim.
- Production student context intentionally unavailable/fail closed; only synthetic development providers under existing flags.
- Canonical non-academic category must resolve uniquely; missing/ambiguous reference data fails closed.
- Old managed header term key remains a recorded schema discrepancy; no schema change needed by this writer.
- Five unrelated reporting/export suites plus catalog concurrency NOT RUN sa broad 11.8.8 run; full 10.4 suite NOT TESTED. Lahat ng required 10.4 compatibility suites PASS.
- Security/financial tests found no duplicate charge/partial transaction in covered paths. Missing migration C sa local 10.4 test DB was resolved by the separately approved repair; historical schema drift is documented. New endpoint denial/audit paths expose safe messages, no SQL/student names.
- G0 NO-GO and P1 UNAUTHORIZED remain. No claim na complete ang P0, production-ready, o approved for merge.

## 9. Completion at susunod na owner decision

ACTUAL: hiwalay na approved test repair complete; implementation at handoff-required checks PASS sa parehong versions. Code checkpoint c7684f5; final follow-up changes documentation lamang. PHP lint at git diff checks PASS sa code checkpoint; final documentation diff checked. Protected allocation/Ledger/schema source files remain unchanged versus approved base.

Kailangan next ang owner approval ng final report at push ng task branch. Hindi kasali ang merge sa push approval; susunod ang separate FS-T13a-M merge handoff, pagkatapos ang approved FS-T14 -> FS-T13b order. Walang push/merge/deployment na ginawa. G0 NO-GO / P1 UNAUTHORIZED remain; walang claim na tapos na ang buong P0.

Local task completion lamang ang report na ito; retained ang out-of-scope at NOT TESTED limitations sa §8.

**TASK COMPLETED — WAITING FOR USER APPROVAL TO CONTINUE.**
