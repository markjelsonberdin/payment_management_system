# FS-T13a — Pre-flight at baseline repair report

| Field | Resulta |
|---|---|
| Petsa | 2026-12-01, Asia/Singapore |
| Status | **BLOCKED — hindi pa implemented ang published-schedule billing writer** |
| Owning service | Billing & Assessment; SPEC-20, SPEC-02, SPEC-30, SPEC-A1 |
| Branch | `billing/fs-t13a-published-schedule-writer` |
| Base | `origin/rebuild/future-payment-system` = `a0a68a503c4935bdfb547f0db020062d59baebf5`, naverify matapos ang fetch |
| Governance | G0 NO-GO; P1 UNAUTHORIZED. Walang production, HostForge, live provider, o real student data na ginamit |

## 1. Mga ininspeksyon

ACTUAL: nabasa ang owner handoff sa `C:\Users\Jay\Documents\SDD\CLAUDE_CODE_HANDOFF_FS-T13a_published_schedule_writer.md`, project `CLAUDE.md`, read contracts, schema-impact note, existing billing writers/API pattern, baseline tests, at GitHub SDD branch `sdd/specs-wave-1-2` @ `9ebf986`.

Kinumpirma ng owner na wala nang ibang active Claude Code session. Ang existing task branch ay malinis at nasa approved base bago ang test fixes. Na-shutdown ang naiwang local server at naverify na walang PHP/MariaDB processes bago ang fresh lab start. Ang isang shutdown-client exit ay nonzero; hiwalay na process at port check ang nagkumpirmang huminto talaga ang server. Walang force kill.

ACTUAL: MariaDB 11.8.8, 127.0.0.1:3307, `innodb_snapshot_isolation=ON`, `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`, time zone `+08:00`.

SDD discrepancies: rev 4 pa ang GitHub SPEC-02, samantalang rev 5 ang local copy na hinihingi ng handoff. Ang local FS-T13 scope ay mas luma rin kaysa sa approved T13-1/2/3 decisions ng handoff. Hindi sila tahimik na pinalitan.

## 2. Mga binago at files

APPROVED na follow-up ng owner ang hiwalay na local test-environment repair at ang sumunod na fixture/cleanup repair matapos ireport ang bawat baseline failure.

ACTUAL na repository change sa `tests/managed-billing-run-mariadb-regression.php`:

- Dalawang synthetic student fixture: invalid year `99` naging valid year `4`. Year `1` pa rin ang authoritative provider context, kaya sadyang conflicting pa rin ang student columns at hindi nagbago ang layunin ng test.
- Isinama ang third run ID sa cleanup list. Dati itong naiiwan at hinaharang ng restrictive FK ang cleanup ng billing.
- Walang business assertion na inalis o binago; 15 pa rin ang checks.

Ang report na ito ang pangalawang repository file. Walang application writer, API, allocation, Ledger contract, o permission code na binago. Walang push o merge.

## 3. Database changes at backups

ACTUAL, hiwalay na owner-approved environment repair lamang: inapply ang existing `managed-billing-phase5-migration.sql` sa local `pms_payment_db_test`. Eksaktong limang missing snapshot columns ang idinagdag sa `billing_run_assignments`: `student_number`, `student_full_name`, `program_code`, `year_level`, `enrollment_status`.

Bago ang DDL: present ang Phase 2 table; absent ang lahat ng limang columns; zero assignment rows. May fresh full backup. Nasa external wrapper ang hard guard sa exact local `_test` database at sa absent columns/empty table. PASS ang exact type/nullability validation. Existing na ang run audit-name columns kaya hindi sila ginalaw. Hindi ito migration ng writer implementation.

ACTUAL na synthetic cleanup: pagkatapos ng failed teardown, isang verified test set lang ang inalis sa isang transaction. Bago: 1 run, 2 assignments, 1 run-version row, 3 billings, 3 synthetic students, at tig-isang applicability/version/fee/type/group; zero allocations, payments, at One-Time ledger references sa set. Pagkatapos: zero lahat ng scoped fixture objects. May full backup bago cleanup. Hindi nag-disable ng FK.

Hindi binago ang dev `pms_payment_db`. Read-only transaction at aggregate counts lang ang ginawa roon. Walang Core permission changes.

External evidence at settings: `D:\Payment-Rebuild-Lab\evidence\fs-t13a\`, `D:\Payment-Rebuild-Lab\config\fs-t13a-11.8.8.env`. Ang task env ay nagsa-source sa existing external suite settings at inaalis ang blank DSN override na dating nag-skip sa required managed-billing-run suite. Walang credential sa repository.

Backups sa `D:\Payment-Rebuild-Lab\backups\fs-t13a\`:

| Backup | SHA-256 |
|---|---|
| `pms_payment_db_test-11.8.8-before-phase5-repair.sql` | `f3825d33e0ce364076bcb949a901e62a2586d5d2c6d32a5604080cc1ad359b52` |
| `pms_payment_db_test-11.8.8-before-synthetic-cleanup.sql` | `82a72054b0cc1136d73c537379d849f98e777057ca9c018a412e019dd4a54de0` |
| `baseline-run2/pms_payment_db_test-11.8.8-before-fs-t13a.sql` | `54fad421997acc1ca3183abeb5bdaf3efa5ad057b7fb9073c062f5a4d4808f13` |
| `baseline-run2/pms_core_db_ui_test-11.8.8-before-fs-t13a.sql` | `36fc0eb31d85a21d3d83511ad3a9f0cbca255c7cdcfca5ade9f7ac0040317f51` |

Recovery: available ang full pre-DDL backup at repository Phase 5 rollback procedure para sa empty assignment table. Walang rollback na pinaandar. Kapag may committed audit snapshots na, kailangan ng preservation procedure; hindi basta drop ng columns.

## 4. Mga test at tunay na counts

ACTUAL: final required baseline sa 11.8.8 = **15 PHP suites PASS, 0 FAIL, 0 NOT RUN**, bawat isa sa `tests/run-suite.sh`. Hiwalay ang FS-T12 SQL validation: **65/65 PASS**. Hindi ito claim na pinatakbo ang buong 95-file suite.

| Suite/check | 11.8.8 | 10.4.32 |
|---|---|---|
| FS-T12 validation SQL | PASS 65/65 | NOT TESTED |
| payment-published-fee-schedule-mariadb-regression | PASS 45 | NOT TESTED |
| payment-fee-schedule-mariadb-regression | PASS 50 | NOT TESTED |
| managed-assessment-service-regression | PASS 32 | NOT TESTED |
| managed-billing-writer-mariadb-regression | PASS 24 | NOT TESTED |
| managed-billing-run-mariadb-regression | PASS 15, exit 0, malinis na cleanup | NOT TESTED |
| payment-snapshot-isolation-conflict-mariadb-regression | PASS 16 | NOT TESTED |
| payment-ledger-cashier-contract-mariadb-regression | PASS 113 | NOT TESTED |
| payment-cashier-walkin-ledger-mariadb-regression | PASS 102 | NOT TESTED |
| payment-allocation-selection-migration-mariadb-regression | PASS 35; internal validation 37/37 | NOT TESTED |
| payment-cashier-or-race-mariadb-regression | PASS 18 | NOT TESTED |
| payment-cashier-ledger-no-float-regression | PASS 56 | NOT TESTED |
| payment-ledger-posting-contract-mariadb-regression | PASS 71 | NOT TESTED |
| payment-paymongo-webhook-ledger-mariadb-regression | PASS 37 | NOT TESTED |
| payment-allocation-integrity-regression | PASS 24 | NOT TESTED |
| payment-ledger-concern-contract-mariadb-regression | PASS 67 | NOT TESTED |
| Bagong published-schedule writer suite | NOT IMPLEMENTED / NOT TESTED | NOT IMPLEMENTED / NOT TESTED |

Ang no-float count na 56 ay ACTUAL na baseline ng unchanged suite sa approved base; ang handoff na 40 ay mas luma kaysa sa S0-2c checks. May 16 existing concern-path checks na dagdag. Walang no-float assertion na binago sa task. Walang TF-1 flake sa mga required suites na pinatakbo; hindi pinatakbo ang academic concurrency suite.

Naka-archive ang unang failures: missing Phase 5 columns; invalid year fixture; untracked third-run cleanup. Ang final evidence ay `baseline-11.8.8-run2/required-summary.tsv`. Hindi itinuring na PASS ang mga naunang failing runs kahit may success text bago bumagsak ang finally cleanup.

## 5. Read-only schema facts at counts

ACTUAL at confirmed: `billing.academic_term_id`, generated `assessment_term_key`, `uq_billing_one_assessment_per_term`, lahat ng required item snapshot columns, `uq_billing_items_student_term_breakdown`, `one_time_fee_ledger`, snapshot-immutability trigger, at tatlong `trg_otfl_*` triggers.

`billing.billing_type` = ENUM Enrollment/Assessment/Adjustment. Ang `billing_items.source_context` ay `VARCHAR(50) NOT NULL`, hindi ENUM; kasya ang Enrollment at Mid-term nang walang schema change.

`managed_assessment_headers` exact columns: `managed_header_id`, `student_id`, `academic_year`, `semester`, `billing_id`, `created_by`, `created_at`, `updated_at`. Key pa rin nito ang `(student_id, academic_year, semester)`; wala itong `academic_term_id`. Nirecord lang ito; walang schema change sa header.

| Aggregate | Dev `pms_payment_db` | `pms_payment_db_test` |
|---|---:|---:|
| Terms na may at least one Active group version | 0 | 0 |
| Legacy billings sa mga published term | 0 | 0 |
| Unmapped `(academic_year, semester)` pairs | 1 | 0 |
| Catalogue groups na `excluded_from_enrollment_priority=1` | 0 | 0 |

Counts lang; walang student identifiers o row data sa evidence. Para sa count mapping, exact canonical `academic_year=ay_code` at `semester=semester_type` ang ginamit. Bytewise comparison ang query para hindi maapektuhan ng magkaibang legacy collations. Hindi pa implemented ang shared application term mapper.

## 6. STOP conditions at hindi pa naverify

**BLOCKED: tuition-group identification.** Zero groups ang may `excluded_from_enrollment_priority=1` sa current dev at test data. Walang tuition group na ma-identify ayon sa required flag. Ang handoff §2.2.5 at §6 ay nagsasabing huminto at ireport kapag hindi ito ma-identify sa test data. Hindi nag-seed, nag-rename, o nag-assume ng tuition group.

**BLOCKED: seeded-permission pre-flight.** Wala ang exact `pms_core_db_test` na tinutukoy ng handoff. Present ang dating suite reference DB na `pms_core_db_ui_test`, ngunit walang explicit grant rows doon para sa `billing.individual.process` o `billing.bulk.process`. Hindi nito pinatutunayang denied ang effective permission, dahil may role-bundle fallback ang application; hindi lang nito napapatunayan ang required seeded-grant pre-flight. Walang permission na idinagdag o binago.

Hindi na nagpatuloy sa writer implementation o 10.4.32 run pagkatapos makita ang blockers. NOT TESTED ang bagong writer/API RBAC, CSRF, financial concurrency, applicability, idempotency, cashier visibility, at online validation. NOT TESTED din ang exception queue, na out of scope mismo sa handoff.

## 7. Writer inventory at open items

ACTUAL bago at pagkatapos: `BillingService::generateBilling` at `appendFeesToBilling`; `ManagedStandardAssessmentWriter::commitStudentAssessment`; `FeeBillingWorkflow` na tumatawag sa BillingService. Walang bagong writer o legacy published-term guard sa checkpoint na ito.

TARGET: new classes sa `modules/payment/includes/billing/`, ayon sa SPEC-A1 F-1 at handoff fallback. Walang Billing folder rule na nahanap sa `docs/payment-rebuild/`; walang folder/class na ginawa pa.

OPEN at hindi ginalaw: FS-T14 tatlong allocation joins sa PaymentAllocationService; FS-T13b screen; exception queue; legacy-item appending; term mapper at unmapped legacy pair; tuition/EJA hanggang DEF-11; managed-header term-key discrepancy. Hindi ginalaw ang PaymentAllocationService, Ledger contract, o existing financial snapshots.

## 8. Susunod na kailangan

Kailangan ng amended pre-flight o hiwalay na owner-approved fixture setup para sa synthetic tuition group na may required flag at sa canonical seeded Core test database/grants. Dapat malinaw ang approved test source; hindi kailangan ng real student data. Pagkatapos lang nito puwedeng ipagpatuloy ang FS-T13a writer.

Local checkpoint lang ang report at test repairs; hindi pa para sa production release, push, o merge approval ang unfinished FS-T13a. Walang claim na completed ang implementation. Ang closing line sa ibaba ay prescribed report format ng handoff.

**TASK COMPLETED — WAITING FOR USER APPROVAL TO CONTINUE.**
