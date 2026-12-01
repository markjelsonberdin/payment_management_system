# T-SUITE-2: Uncaught Exceptions Must Fail in the CLI (false-PASS fix) — Report

| Field | Value |
|---|---|
| Task | T-SUITE-2 (review `reviews/RBAC-EV_code_review.md`, finding RV-1), with Amendment A1 (owner, 2026-11-30 19:14) |
| Branch | `tests/t-suite-2-cli-exit-code`, from `origin/rebuild/future-payment-system` @ **`02824e2574e1b1b8c6f6c8416710f982d3d16157`** (reused as A1 step 5 says; it had no commits) |
| Servers | MariaDB **11.8.8** (`innodb_snapshot_isolation` ON, production `sql_mode`, `+08:00`) and XAMPP MariaDB **10.4.32**, 127.0.0.1:3307, one at a time. PHP 8.2.12 CLI (lab) and PHP 8.2.12 (XAMPP, CLI and CGI) |
| Databases | Local `_test` databases only, as in the existing suites. No migration. `pms_payment_db` and `pms_core_db` (dev) not touched |
| Governance | G0: **NO-GO**, P1: **UNAUTHORIZED** — unchanged. No production, no HostForge, no live PayMongo, no real data |

## 1. The defect (RV-1)

`config/config.php:42` installs the application exception handler. Its CLI branch printed "An unexpected system error occurred." and then reached the final `exit;`, which is **exit code 0**. `tests/run-suite.sh` counts exit 0 as PASS, so a test that loads `config.php` and dies on an uncaught exception was reported as **PASS**. RBAC-EV mutations M1 and M3 showed it on the role-matrix test.

## 2. The fix

`config/config.php`, exception handler only: the CLI branch keeps the same log call (`sms2_secure_log_error`, full detail to the error log) and the same one-line message on stdout, then calls **`exit(1)`**, with a comment saying why the exit code matters (test runner, scheduled jobs). The web branch is unchanged (HTTP 500, same generic message, `exit`). The shutdown function and the rest of `config.php` are unchanged.

## 3. CLI callers that read a PHP exit code (they now see 1 instead of 0 on an uncaught exception; not changed)

| Caller | What it runs | Loads `config.php`? |
|---|---|---|
| `tests/run-suite.sh` | every `tests/*.php`; 0 = PASS, 77 = NOT RUN, other = FAIL | 18 tests do (§4) |
| `tests/run-academic-term-tests.php` | the academic-term sub-tests, checks each exit code | sub-tests: no (§4) |
| Tests that start workers with `proc_open` and check the worker's exit code (academic-term concurrency and lock order, billing schema C, cashier OR race, cashier walk-in, concern Verify, fee catalogue, fee schedule, published schedule, ledger posting contract, posting keys, selection migration, snapshot isolation, school sales catalog concurrency, webhook, RBAC-EV API and migration tests) | `tests/helpers/*-worker.php`, `php-cgi`, the mariadb client | Only `cashier-ledger-race-worker.php` and `cashier-or-race-worker.php` load it (through `cashier-ledger-test-kit.php` / `cashier-or-race-kit.php`) |
| `docs/qa/start-local-uat.ps1`, `tests/uat-launcher-invocation-regression.ps1` | `docs/qa/uat-database-guard.php`, checks `$LASTEXITCODE` | yes (through `config/database.php`) |
| `modules/payment/dispatch-managed-billing-notifications.php` | CLI notification worker; catches `Throwable` itself and exits 1 | yes; no scheduler is defined in the repository (`05-architecture/DEPLOYMENT_CONSTRAINTS.md`) |
| `database/backup-encrypted.php` | manual CLI backup; exits 1 on its own errors | yes |
| `Dockerfile` build | `php -r` extension check and `require vendor/autoload.php` | no |

No cron, scheduler, `.bat` or `.sh` job of the application calls PHP (`vendor/bin/google-cloud-batch.bat` and `vendor/.../codegen.sh` are third-party).

## 4. Which tests load `config.php` at run time (probe)

Each test ran once with `php -d auto_prepend_file=<probe>`; the probe (outside the repository, `D:\Payment-Rebuild-Lab\evidence\t-suite-2\probe\`) records `yes` when `config/config.php` is in `get_included_files()` at shutdown. **18 of 94 tests: yes; 76: no.**

`payment-accounting-role-matrix-regression`, `payment-cashier-or-race-mariadb-regression`, `payment-cashier-walkin-ledger-mariadb-regression`, `payment-fee-setup-tabs-regression`, `payment-ledger-cashier-contract-mariadb-regression`, `payment-login-hardening-regression`, `payment-mis-admin-management-regression`, `payment-mis-role-permissions-regression`, `payment-mis9-final-hardening-regression`, `payment-page-load-request-cache-regression`, `payment-password-history-regression`, `payment-permission-management-regression`, `payment-personnel-security-regression`, `payment-production-hotfix-regression`, `payment-rbac-enforcement-remediation-regression`, `payment-rbac-matrix-spec02-regression`, `payment-school-sales-guard-regression`, `payment-security-hardening-regression`.

Notes: the probe covers the test process only (worker children do not inherit `-d`; see §3 for the two workers that load it). The 7 NOT RUN tests stop before loading anything, so they show `no` in this environment. The review's text count (≥24) includes files that only name or read these files.

**The probe changed no result.** The first probe run differed in two files, neither caused by the probe: `payment-academic-term-concurrency-mariadb-regression` failed only its "every round truly parallel" check (24/25; functional 25/25) = TF-1; and `payment-rbac-api-spec02-mariadb-regression` printed SKIP because the probe's PHP wrapper replaced `SUITE_PHP_ZIP`, which that test uses to find `php-cgi` (a probe-harness setting). With `RBAC_EV_PHP_CGI` / `RBAC_EV_PHP_ZIP` set in the probe settings, both ran again under the probe and matched the baseline (PASS 114; PASS).

## 5. Baseline (Amendment A1)

| Run | Result | Use |
|---|---|---|
| Baseline 1 (before A1) | 94 tests: 86 PASS, **1 FAIL** (`run-academic-term-tests`: FS-T4b concurrency case (b) truly parallel 29/30, functional 30/30), 7 NOT RUN | stopped; archived as `baseline-run1-summary.tsv` |
| Baseline 2 (A1 step 1) | **94 tests: 87 PASS, 0 FAIL, 7 NOT RUN** | the baseline (`D:\Payment-Rebuild-Lab\evidence\t-suite-2\baseline-summary.tsv`) |

**TF-1** (known timing flake, A1 step 2): the FS-T4b "every round truly parallel" count (`tests/payment-academic-term-concurrency-mariadb-regression.php:189`). Seen in baseline 1 and in the first probe run, never in a functional check. Not changed here (T-SUITE-3).

Backups: the earlier pre-T-SUITE-2 backups were **reused** (`pms_payment_db_test-11.8.8-pre-T-SUITE-2-20261130.sql`, `pms_core_db_ui_test-11.8.8-pre-T-SUITE-2-20261130.sql`; nothing but self-cleaning test runs touched the `_test` databases since). Added for 10.4.32: `pms_payment_db_test-10.4.32-pre-T-SUITE-2-20261130.sql`. The baseline-1 summary was **replaced** by baseline 2 and kept as `baseline-run1-summary.tsv`.

## 6. Re-run and false PASSes (§4)

Full suite on 11.8.8 after the fix: **95 tests: 88 PASS, 0 FAIL, 7 NOT RUN** (the new test is the 95th).

| File | Before → after | Group | Action |
|---|---|---|---|
| `cli-uncaught-exception-exit-code-regression` (new) | — → PASS 23 | — | new test |

**No file changed status**: there was **no false PASS** in the current suite. Every result line is the same as the baseline (counts compared per file after removing timings and ids), and no test log, before or after, contains the handler's message "An unexpected system error occurred." So no test was relying on the exit-0 behaviour; the defect was latent (it would have hidden the next failure, as RBAC-EV M1 and M3 showed). No test was changed under group (a) or (b), and there is no group (c) finding.

Unchanged: all other 94 files. NOT RUN (environment, unchanged): `cashier-history-export-reliability-regression`, `managed-billing-run-mariadb-regression`, `payment-accounting-reporting-regression`, `payment-history-export-concurrency-regression`, `payment-history-export-limit-regression`, `payment-history-export-reliability-regression`, `payment-school-sales-catalog-concurrency-mariadb-regression`. TF-1 did not occur in this run.

**10.4.32:** the 18 probe `yes` files and the new test: **19 tests: 19 PASS, 0 FAIL, 0 NOT RUN**, same counts as on 11.8.8 (role matrix 242, cashier OR race 18, walk-in 102, cashier contract 113, RBAC matrix 894, …).

## 7. The new test and the mutation

`tests/cli-uncaught-exception-exit-code-regression.php` (no database): **PASS 23** in the 11.8.8 suite run and the 10.4.32 run, and run directly with both the lab PHP and XAMPP PHP. Checks: (1) a CLI child that loads `config.php` and throws exits 1, and its stdout is exactly "An unexpected system error occurred.\n" — no class, message, file, path or stack trace; (2) a child that ends normally exits 0; (3) the web branch through `php-cgi` answers `Status: 500` with exactly the generic web message and no detail (php-cgi found; otherwise `SKIP: php-cgi not found` makes only check 3 NOT RUN).

Mutation: `exit(1);` replaced by `exit;` in the CLI branch → the test **FAILS** (2 of 23: exit 0 instead of 1). Restored; `cmp` identical; 0 markers left.

## 8. For the owner

1. No false PASS existed in the current suite; the fix closes the gap for future failures.
2. After this change, `docs/qa/uat-database-guard.php` and `database/backup-encrypted.php` return 1 (not 0) if they ever die on an uncaught exception; their callers treat non-zero as failure, which is the intended behaviour.
3. TF-1 remains; T-SUITE-3 is the follow-up.
4. Uncaught-exception detail still goes to the error log (`sms2_secure_log_error`): in the CLI that is stderr plus `C:\xampp\sms2_logs\error.log` (unchanged behaviour).

## 9. Files

`config/config.php` (exception handler, CLI branch), `tests/cli-uncaught-exception-exit-code-regression.php` (new), this report, `docs/payment-rebuild/PROGRESS.md`.
