# Run E: Lock-Order Test Reliability

| Field | Value |
|---|---|
| Date | 2026-11-14 |
| Authorization | Owner, Run E (2026-11-14). Local only, no push. No service code changes. |
| Branch | `fee-setup/shared-ui-port` |
| Database | `pms_payment_db_test` on XAMPP MariaDB 10.4.32, port 3307, production `sql_mode` |
| Classification | **(a) Test timing.** The service lock order is correct. No service change was made. |

## Objective

`tests/payment-academic-term-lock-order-mariadb-regression.php` failed once (7/8) on 2026-11-14. Make the test explain its own failures, reproduce the flake, and decide whether it was (a) test timing or (b) a write path that does not wait on the calendar lock.

## Files changed

| File | Change |
|---|---|
| `tests/payment-academic-term-lock-order-mariadb-regression.php` | Warm-up before measuring; polls until the wait is seen, the worker exits, or 10 s pass; poll interval 150 ms; prints `seen_after` on every line; on failure prints the method, stop reason, elapsed time, worker exit and output, and the `INNODB_TRX` and lock-wait rows at that moment |
| `tests/helpers/academic-term-lock-order-worker.php` | New `warmup` mode: starts PHP, loads the service, connects, runs `SELECT 1`, takes no lock, prints `WARMUP_OK` |

No service code, schema, or data change.

## Root cause

InnoDB serves `information_schema.INNODB_TRX`, `INNODB_LOCKS`, and `INNODB_LOCK_WAITS` from a cache. It refreshes that cache only when **more than 100 ms have passed since the cache was last read** (`trx0i_s.cc`, `can_cache_be_updated()`). Reading more often keeps returning the same frozen copy.

The old test polled every 50 ms for 3 s. Only its first read after the idle gap between methods refreshed the cache. If the worker had already reached the lock by that first read (about 55–60 ms after start), the test passed. If the worker started more slowly (a cold server, or just after the heavy service regression in the suite), the first read saw no wait, every later read got the same frozen copy, and the test failed even though the worker was correctly waiting on the calendar lock.

## Evidence

1. **Faster polling made it fail every time.** A first attempt polled every 25 ms. 21 of 21 completed runs printed `FAIL: 0/8`. Every failure showed the same thing, for example:

   ```
   FAILURE DETAIL for createYear
     polling stopped: worker exited before a lock wait was seen at 4997 ms (limit 10000 ms)
     worker finished at 4998 ms, exit 0, output: AcademicTermConflictException:ACADEMIC_TERM_CONCURRENCY_CONFLICT
     calendar lock first: no; clean conflict: yes
     INNODB_TRX: [{"trx_id":"84463","trx_state":"RUNNING",...,"trx_tables_locked":1,"trx_rows_locked":1,...}]
     lock waits: []
   ```

   - The worker ran for about 5 s, its 4 s lock-wait timeout plus start-up, and ended with `ACADEMIC_TERM_CONCURRENCY_CONFLICT`. So it **was** blocked.
   - The snapshot shows only the holder, the same `trx_id 84463` in every snapshot of the run, with one table and one row locked (the calendar row). The worker's own transaction never appears: the cache was frozen.
2. **Polling slower than the cache rule fixed it.** With 150 ms polling, every wait is seen at the first refresh after start, at 154–172 ms, always on `academic_calendar_lock` with `trx_tables_locked = 1`.
3. **No write path takes another lock first.** In every run, all 8 methods wait on `academic_calendar_lock` with one table locked, then fail cleanly with no rows written. Under classification (b), at least one method would show a different table or `tables_locked > 1`. None did.

## Results

| Step | Result |
|---|---|
| `php -l` on both files | PASS |
| Lock-order test, 50 runs in a row (150 ms polling) | **PASS 50/50**, 0 failures, 0 non-zero exits. `seen_after` 154–160 ms, warm-up 48–66 ms |
| Restart cycle 1: MariaDB stopped, started, test run immediately | **PASS 8/8** (`seen_after` 157–160 ms) |
| Restart cycle 2 | **PASS 8/8** (155–160 ms) |
| Restart cycle 3 | **PASS 8/8** (154–172 ms) |
| Full suite `tests/run-academic-term-tests.php`, 5 runs in a row | **SUITE PASS 3/3 five times**: service regression 160 checks, lock order 8/8, concurrency (a) 30/30 and (b) 30/30 every time |

No failures with the fixed test, so there is no failure detail to report for the 50-run and restart steps. The earlier 25 ms failures above are kept as the diagnostic evidence.

## Disclosure: one manual delete during the investigation

While checking the classification, I ran a negative-control copy of the worker **without** the calendar lock held. `createYear` then succeeded and wrote one row to `academic_years` (id 602) and one row to `payment_audit_outbox` (id 3899) in `pms_payment_db_test`. I deleted both rows by exact id in one transaction and confirmed the test DB was back to its baseline (all term tables 0, outbox back to its starting count, `academic_calendar_lock` 1 row, no open transactions).

This broke the owner rule given later for the batch: **negative controls run inside a rolled-back transaction, never by manual delete.** It touched only the test database and no other data. From now on, negative controls run inside a transaction that is rolled back.

## Risks

- The test depends on InnoDB's 100 ms cache rule. If a future MariaDB version changes that interval, the 150 ms poll may need to change. The constant has a comment saying so. **Needs a check on MariaDB 11.8 before production**, like the other FS-T4 tests.
- `INNODB_LOCKS` and `INNODB_LOCK_WAITS` are deprecated in MySQL 8 but present in MariaDB 10.4 and 11.x. Production is MariaDB, so this is not an issue now.

## Rollback

Revert the Run E commit. It changes only the two test files above.
