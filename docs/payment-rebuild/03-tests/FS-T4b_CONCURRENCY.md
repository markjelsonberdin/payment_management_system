# FS-T4b: AcademicTermService Real Concurrency Tests

| Field | Value |
|---|---|
| Date | 2026-11-13 |
| Authorization | Owner: FS-T4b only, local only, no push. Do not touch `pms_payment_db`. Commit scripts, not the test DB. |
| Status | **PASS.** Both races 30/30 on the final code (25/25 in the run before). |

## Test database

| Item | Value |
|---|---|
| Name | `pms_payment_db_test` (localhost, MariaDB 10.4.32) |
| Built by | `tests/setup-academic-term-test-db.php --schema-file=PATH` |
| Legacy schema | 50 tables and 4 triggers from a schema-only file. The file was produced from the pre-I6 backup by removing every data line (0 `INSERT`, 0 `VALUES`). `pms_payment_db` itself was not read or changed |
| Migration A | Applied from the repository files with the guard literal rewritten to the test DB in memory (exactly one replacement, checked). Validation 46/46 |
| Data | None copied. Test preflight refuses if billing, payments, concerns, or bank rows hold data |
| Preflight | `tests/fixtures/academic-term-test-db-preflight.sql`: refuses any DB other than `pms_payment_db_test`, any non-local session, missing tables, or date CHECKs that are not `end_date > start_date` |
| Not committed | The database and the schema-only file |

## Method

Each race starts two PHP processes (`tests/helpers/academic-term-concurrency-worker.php`), each with its own PDO connection, released at the same instant. Before each iteration, the runner empties the term tables and the outbox **of the test DB only** and creates fresh fixtures through the service.

| Race | Setup | Requests |
|---|---|---|
| (a) | Two Upcoming terms in one AY | Open term A and open term B |
| (b) | Term A Jun 1–Sep 30, term B Dec 1–Mar 31 | A's end → Nov 15 and B's start → Oct 15. Each is valid alone; together they overlap |

Checks per iteration (a): exactly one success; loser gets `TERM_OPEN_BLOCKED` naming the winner (or `ANOTHER_TERM_IS_OPEN`); exactly one Open term; loser row unchanged (`UPCOMING`, no opened data, `row_version` 1); one opening in history; winner audited once; loser audited once as `ACADEMIC_TERM_OPEN_REJECTED` with its attempt correlation id; nothing stored under the loser's own correlation id.

Checks per iteration (b): exactly one success; loser gets `TERM_DATES_OVERLAP` naming the winner; no overlapping pair exists; loser row unchanged; winner saved (`row_version` 2); exactly one audited edit.

"Truly parallel" means each request started before the other finished.

## Results

| Run | (a) parallel Open | (b) overlapping date edits |
|---|---|---|
| Before the lock order fix, 25 iterations | 14/25. 11 losers failed with `ACADEMIC_TERM_CONCURRENCY_CONFLICT` (deadlock), not audited | 14/25. 11 deadlocks |
| After the fix, 25 iterations | **25/25**, all `TERM_OPEN_BLOCKED`, 25/25 truly parallel | **25/25**, all `TERM_DATES_OVERLAP`, 25/25 truly parallel |
| After the fix, 30 iterations (final) | **30/30**, 30/30 truly parallel | **30/30**, 30/30 truly parallel |

No run ever produced two Open terms or an overlap. Before the fix the failure mode was a safe rollback with a generic error. The fix gives the specific error and an audit row every time.

## Cause and fix

The shared envelope looked up the correlation id with `SELECT … FOR UPDATE` on `payment_audit_outbox` before the term service took the calendar lock. Both requests took an outbox gap lock, then one waited for the calendar lock. The winner's outbox insert then waited for the loser's gap lock, which is a deadlock. Fix: the envelope accepts an optional `$acquireLocks` callable that runs first; the term service takes the calendar lock there. See the FS-T4 report.

## Guards checked

- Test preflight against `pms_core_db`: refused.
- Helpers with a non-local host: refused.
- Concurrency runner without settings: NOT RUN, no DB access.
- Test DB after the runs: all 54 tables empty except the calendar lock row.

## Not verified

MariaDB 11.8.8. More than two concurrent writers.
