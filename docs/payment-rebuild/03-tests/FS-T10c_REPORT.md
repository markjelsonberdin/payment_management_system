# FS-T10c: Fee Setup Backend Regression, Runnable and Trustworthy

| Field | Value |
|---|---|
| Date | 2026-11-16 |
| Authorization | Owner task FS-T10c (one task). Local test DB only; push to the same branch authorized. |
| Branch / base | `fee-setup/fs-t5b-t10-batch`, base `7f4be51` (verified clean) |
| Database | `pms_payment_db_test` only (MariaDB 10.4.32, port 3307). `pms_payment_db`, `payment_db`, `pms_core_db` not touched. |

## Background

FS-T10b: the backend regression could not run on the schema-only test DB (no taxonomy, no legacy fees), and earlier runs needed a GLOBAL time-zone change. This task fixes the test setup only. `FeeSetupService` is not changed.

## Changes

| File | Change |
|---|---|
| `tests/seed-fee-setup-backend-test-db.php` (new) | Seeds the test DB: the 2 groups and 8 types are read from the two `INSERT` statements in `add_fee_setup_database_foundation.sql` (not retyped; refuses if the migration no longer defines 2 and 8), plus 2 test-only legacy rows (`TEST ONLY - legacy fee A/B (FS-T10c fixture)`, Inactive, no code, type, or identity, amounts bound as strings). Guard: the DSN dbname **and** the server's `DATABASE()` must end in `_test`, from localhost, before any write. Idempotent; refuses a taxonomy that is neither empty nor exactly the migration's rows. One transaction. |
| `tests/payment-fee-setup-backend-regression.php` | See below. |

### Backend test changes

1. **Re-runnable:** the run uses the shared `ScheduleRollbackOnlyPdo` (FS-T8 kit). The whole run is one outer transaction that is always rolled back; the service's own begin/commit/rollBack become savepoints, so the "failed classification rolls back" checks keep their meaning. New closing checks prove the run left no trace (fees, versions, scopes, legacy counts equal before and after) and both fixtures are still unclassified.
2. **No float in the test:** `versionInput()` takes a string amount; every call passes strings (`'1200.00'`, `'1350.50'`, `'1400.00'`, `'1500.00'`, `'777.77'`). `default_amount` is compared as exact text `'0.00'`. The edited amount is checked twice: stored DECIMAL `=== '1350.50'` (new, exact) and the returned value's string form `=== '1350.5'` (the service returns a float; see finding below).
3. **Session:** `academicTestApplySession()` sets production `sql_mode` and `time_zone '+08:00'` on the test's own session. GLOBAL settings are not changed (checked before and after: `sql_mode` = production value, `time_zone` = `SYSTEM`). The success line prints the session values.
4. **Second guard:** besides the DSN name, the connected `DATABASE()` must end in `_test`, from localhost.

### Two stale assertions found (test defects, not service defects)

The test was written on 2026-09-26 (`2859d47`) and never ran after later changes, because no `_test` DB existed:

| Old assertion | Why it could not pass | Replaced with (not weaker) |
|---|---|---|
| Create version 2 in the **same term** while version 1 is Active, then activation fails with `ACTIVE_VERSION_EXISTS` | Commit `0af6665` (2026-09-28) added one version per fee per term: service check `assertVersionTermAvailable` and unique key `uq_fee_versions_term` (documented in FS-T1 gap analysis L5/L6, where it hides the L5 double-charge bug). A same-term v2 can no longer be created, so the `ACTIVE_VERSION_EXISTS` path is unreachable. | (a) same-term v2 refused by the service with `VERSION_TERM_EXISTS`; (b) a direct SQL `UPDATE` that moves v2 into v1's term is refused by `uq_fee_versions_term` (SQLSTATE 23000) and leaves v2 unchanged; (c) v2 is created in `2098-2099 / 2nd` and the numbering check (`version_no === 2`) is kept. The rest of the lifecycle (archive Draft, `VERSION_IMMUTABLE`, `IDENTITY_HAS_OPEN_VERSIONS`, archive Active, archive identity) is unchanged. |
| API source contains `requirePaymentPermission('payment.fee_setup')` | The single permission was split on 2026-10-03 (`5d6b6cd`) into `fee.view`, `fee.manage`, `fee.activate`. | Asserts `fee.view` for every request, `fee.manage` for writes and `fee.activate` for activation, and the FS-T10 `LEGACY_FEE_SETUP_READ_ONLY` refusal. |

"exactly two groups" and "exactly eight types" are unchanged. Check count went from 51 to 55.

## Read-only check: float in `FeeSetupService` (not fixed in this task)

File: `modules/payment/includes/FeeSetupService.php`

| Line | Function | What happens |
|---|---|---|
| 146 | `fee()` | Returned version `amount` cast to `(float)` |
| 198 | `archives()` | Returned version `amount` cast to `(float)` |
| 564 | `version()` | Returned version `amount` cast to `(float)` |
| 729 | `versionPayload()` | Input parsed with `round((float) $input['amount'], 2)`: float conversion, and more than 2 decimals are **silently rounded** instead of refused |
| 730 | `versionPayload()` | Range check on the float; `0.00` is **accepted** (the batch rule is amount > 0) |
| 740 | `versionPayload()` | The value written to `fee_versions.amount` is `number_format()` of that float |
| 894 | `castCatalogRow()` | `active_amount` cast to `(float)` |

Impact today: writes through the legacy service are unreachable over HTTP since FS-T10 (the API refuses every POST), so lines 729 to 740 only run in this test. Reads (146, 198, 564, 894) still feed the view-only legacy page, so amounts reach the browser as floats. Fixing this is a separate task.

## Results

| Test | Result |
|---|---|
| Seed guard: DSN `pms_payment_db` | **REFUSED** (exit 2), nothing written |
| Seed guard: DSN `payment_db` | **REFUSED** (exit 2), nothing written |
| Seed, first run | inserted 2 groups and 8 types, 2 legacy rows |
| Seed, second run | unchanged (idempotent) |
| Backend regression run 1 | **PASS 55** |
| Backend regression run 2 | **PASS 55** |
| Backend regression run 3 | **PASS 55** |
| DB state before → after the 3 runs | fees 2 (checksum `6132212975`), versions 0, scopes 0 → identical |
| Session reported by the test | `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`, `+08:00` |
| GLOBAL settings before → after | production `sql_mode`, `time_zone SYSTEM` → unchanged |
| Legacy read-only static | PASS 26 |
| Fee Setup tabs static | PASS 39 |
| Suite `run-academic-term-tests.php` | **SUITE PASS 7/7** (service 165, lock order 8/8, concurrency PASS with truly parallel 30/30 and 30/30, API 60, Fee Catalogue 47, Fee Schedule 50, Copy Schedule 22) |

The run prints `Fee Setup audit logging failed: Simulated Core audit outage.` on stderr. That is expected: it is the test's own simulated audit outage.

Fee Catalogue shows 47 instead of 46: its OD-1 check "a legacy fee is not a catalogue breakdown" only runs when a legacy fee exists, so it was skipped on the empty test DB before and now runs and passes.

The concurrency harness was not changed (out of scope). It passed in this run; the FS-T10b flake is still open as a separate task.

## How to run

```
FEE_SETUP_TEST_DSN="mysql:host=127.0.0.1;port=3307;dbname=pms_payment_db_test;charset=utf8mb4" \
FEE_SETUP_TEST_USER=root FEE_SETUP_TEST_PASS=<session only> \
php tests/seed-fee-setup-backend-test-db.php && php tests/payment-fee-setup-backend-regression.php
```

## Rollback

Revert the FS-T10c commit. To remove the seeded rows, rebuild the test DB with `tests/setup-academic-term-test-db.php --recreate`. No schema change; dev and production untouched.
