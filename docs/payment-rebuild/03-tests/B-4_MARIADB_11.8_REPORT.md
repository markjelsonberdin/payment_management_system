# B-4: MariaDB 11.8 Test of Migrations A, B, and the `academic_term.manage` Grant (Report)

| Field | Value |
|---|---|
| Date | 2026-11-16 |
| Authorization | Owner, 2026-11-16: B-4 (one task) |
| Branch | `test/b4-mariadb-11.8` from `rebuild/future-payment-system` `48ab28e` (code under test = FS-T11 tip) |
| Server | **Portable MariaDB 11.8.8** (`mariadb-11.8.8-winx64.zip` from `archive.mariadb.org`; SHA256 `20871a79…5ff1` matched the published `sha256sums.txt`), extracted to `D:\Payment-Rebuild-Lab\server\mariadb-11.8.8-winx64`, own data folder `D:\Payment-Rebuild-Lab\data\mariadb-11.8.8`, config `D:\Payment-Rebuild-Lab\config\mariadb-11.8.8.ini` (all outside the repository) |
| Settings | Port 3307, bind 127.0.0.1; `sql_mode` = production (`STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`); `time_zone` `+08:00`; `collation_server` `utf8mb4_uca1400_ai_ci`; `REPEATABLE-READ`; `innodb_snapshot_isolation` = **ON** (11.8 default) |
| Not touched | XAMPP's MariaDB and its data folder, production, HostForge |

**Port note (ACTUAL).**
- On this machine **XAMPP's MariaDB 10.4 listens on 3307, not 3306** (`C:\xampp\mysql\bin\my.ini`, `port=3307`). Nothing listens on 3306.
- The 11.8 server therefore used 3307 only while XAMPP's server was stopped; the two never ran together.
- Every step checked `VERSION() = 11.8.8-MariaDB` first and would have stopped otherwise.

## 1. Migration cycles (apply → validate → rollback → re-apply → validate)

Source data:
- **Payment:** the dev backup taken before migration A (`pms_payment_db-pre-FS-T3-20261113-194916.sql`: 50 tables, real dev rows, 4 triggers), loaded into a new 11.8 database `pms_payment_db`. The database default collation is `utf8mb4_uca1400_ai_ci`, as on a native 11.8 server.
- **Core:** the backup taken before the grant (`pms_core_db-pre-FS-T5b-grant-20261114-201117.sql`), loaded as `pms_core_db`.

Every step ran with production `sql_mode` and `+08:00`.

| Migration | Preflight | Apply | Validate | Rollback | Validate after rollback | Re-apply | Validate |
|---|---|---|---|---|---|---|---|
| **A** (`fee-setup-v2-terms-*`) | OK | OK | **47/47 PASS** (summary row PASS) | OK | Fails as expected (`1146`: `academic_calendar_lock` is gone) | OK | **47/47 PASS** |
| **B** (`fee-setup-v2-catalog-*`) | OK | OK | **60/60 PASS** | OK | Fails as expected (validation probes missing objects) | OK | **60/60 PASS** |
| **Grant** (`payment_academic_term_manage_grant*`) | OK | OK | Row `accounting_admin / academic_term.manage / 1`; other roles with the key: 0 | OK | Row removed | OK | Same row again; other roles 0 |

**Legacy data intact (ACTUAL).**
- After both cycles, all **50 original Payment tables** were compared on their original columns (row count plus CRC32 of every row) against a fresh copy of the same backup loaded into a scratch 11.8 database.
- Result: **50/50 identical**. The 4 legacy triggers are still present. The scratch database was dropped.

**Test database.**
- `tests/setup-academic-term-test-db.php` built `pms_payment_db_test` on 11.8 from the schema-only file, using the 11.8 client.
- It reported: legacy schema 50 tables; A 47/47; B 60/60; preflight PASS on `11.8.8-MariaDB`; 60 tables.
- The Fee Setup seed (FS-T10c) inserted its fixtures.

## 2. Full suite on 11.8.8

| Part | 10.4.32 (FS-T11 run) | **11.8.8** |
|---|---|---|
| AcademicTermService | PASS 165 | **PASS 165** |
| Lock order | PASS 8/8 | **PASS 8/8** |
| Concurrency (FS-T4b) | PASS | **PASS** (truly parallel 30/30, 30/30) |
| Academic Terms API | PASS 60 | **PASS 60** |
| Fee Catalogue (incl. 20 rename races) | PASS 47 | **PASS 47** |
| **Fee Schedule (incl. 10 activation races)** | PASS 50, races 10/10 | **FAIL**: 50 checks pass; races **3/10** (suite run), **0/10** (re-run) |
| Copy Schedule | PASS 22 | **PASS 22** |
| Published schedule (FS-T11) | PASS 45, race 4,214/4,214 | **PASS 45**, race **2,918/2,918** consistent |
| Fee Setup backend ×3 | PASS 55 ×3 | **PASS 55 ×3** |
| **Suite** | **8/8** | **7/8** |

## 3. Difference from 10.4 (the finding)

**D-1 (HIGH, not a data-integrity failure). Concurrent Fee Schedule writes surface as a raw database error on 11.8.**

**Symptom.**
- Two requests activate the same Draft at the same moment.
- On 11.8 the losing request fails with `SQLSTATE HY000, 1020 Record has changed since last read in table 'fee_group_versions'`. It does not get one of the expected clean outcomes (`VERSION_NOT_DRAFT`, `STALE_ROW_VERSION`, `SCHEDULE_CONCURRENCY_CONFLICT`).

**Data stayed correct in every race.** Exactly one winner, exactly **one Active** version, exactly **one audit row** (7 of 7 failing races in the suite run).

**Cause (confirmed).**
- MariaDB 11.6 and later turn on `innodb_snapshot_isolation` by default.
- Under REPEATABLE READ, a transaction that has taken a read snapshot and then tries to lock a row changed after that snapshot now gets error 1020. MariaDB 10.4 instead silently locks the newest version.

**Proof (on the portable test server only).**

| `innodb_snapshot_isolation` | Fee Schedule test races |
|---|---|
| OFF | **10/10** (PASS 50) |
| Restored to ON (default) | **0/10** |

**Where in the code.**
- `FeeScheduleVersionService` does a non-locking "peek" read (`fetchVersion(..., false)`) inside the write transaction before taking its locks, then re-reads `FOR UPDATE`:
  - duplicate: lines 241 → 246;
  - `updateDraft`: 264 → 267;
  - `activate`: 303 → 306;
  - `archiveDraft`: 344 → 347.
- The peek starts the snapshot. The later locking read then fails when another transaction changed the row in between.

**User impact.**
- The service translates only `1205` and `1213` into conflict codes (`FeeScheduleVersionService.php:732`), so `1020` escapes.
- The endpoint answers **HTTP 500 `FEE_SCHEDULE_UNAVAILABLE`** (`api/accounting/fee-schedule.php:79`), not the intended **409** "someone changed it; reload and try again".
- No internal detail leaks, but the message is wrong and the client cannot tell it is a retryable conflict.

**Same translation gap elsewhere.** `FeeCatalogService::translate` (line 449) and `AcademicTermService::translate` (line 566) also map only `1205`/`1213`. Their concurrency suites passed on 11.8, so no failing path was found there. But the gap is latent wherever a plain read precedes a locking read in the same transaction.

**Fix options (PROPOSED, not applied; needs owner approval).**
1. Map **`1020`** to the existing conflict codes in all three translators (`SCHEDULE_CONCURRENCY_CONFLICT`, `CATALOG_CONCURRENCY_CONFLICT`, `ACADEMIC_TERM_CONCURRENCY_CONFLICT`). This is small, safe, and keeps the 409 contract.
2. Remove the pre-lock peek reads: take the locks first, in the documented lock order, and read only with locking reads inside the write transaction, so no snapshot is opened first.
3. **Not recommended:** turning `innodb_snapshot_isolation` OFF in production. It hides lost-update protection that 11.8 adds.

Recommendation: do 1 and 2 together in one task, then re-run this B-4 suite on 11.8.

**Production check (Q-8).** The production value of `innodb_snapshot_isolation` is unknown. On a stock 11.8 it is ON. Read-only check for the owner: `SELECT @@GLOBAL.innodb_snapshot_isolation, @@GLOBAL.transaction_isolation;`

## 4. No difference found

- **Migrations.** A, B, and the grant run unchanged on 11.8.8, including the `SIGNAL`-based guards, the `IS NOT NULL` CHECK rules, generated columns, and the `BINARY` comparison fix from FS-T6.
- **Collation.** The server and database default `utf8mb4_uca1400_ai_ci` causes no mixed-collation error. Every migration table declares `utf8mb4_general_ci` explicitly, and the loaded legacy tables keep their own.
- **FS-T11 reader.** The one-statement `UNION ALL` read is consistent on 11.8 under concurrent activations.
- **Clean-up and sessions.** Rolled-back test transactions, savepoints, and `academicTestReset` behave the same. Production `sql_mode` and `+08:00` are accepted per session.

**Client notes (not code issues).**
- The 11.8 command-line client warns `--ssl-verify-server-cert is disabled, because of an insecure passwordless login` on this passwordless local root. With a password, 11.4+ clients verify the server certificate by default.
- PHP PDO (mysqlnd) is not affected.

## 5. Left in place

- The portable 11.8.8 server, its data folder, and its config stay on `D:\Payment-Rebuild-Lab\`. The server is stopped after the run.
- Its `pms_payment_db`, `pms_core_db`, and `pms_payment_db_test` are local test copies only.
- To use XAMPP again: stop the 11.8 server, then start XAMPP's MariaDB. Both use port 3307.

## Status

**Migrations A, B, and the grant: PASS on 11.8.8.**

**Application suite: 7/8 on 11.8.8**, because of D-1. B-4 is complete as a test. The D-1 fix is a separate task that needs approval. No code was changed in this task.
