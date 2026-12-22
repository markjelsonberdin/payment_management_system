# Production Database Facts and Pre-Production Requirement

| Field | Value |
|---|---|
| Source | Owner, from the HostForge read-only console, 2026-11-13 |
| Scope | Payment production database server. Read-only facts; nothing was changed in production. |

## Production server (owner-captured 2026-11-13)

| Setting | Production | Local XAMPP (`pms_payment_db`, checked 2026-11-13) |
|---|---|---|
| Version | **MariaDB 11.8.8-MariaDB-ubu2404** | 10.4.32-MariaDB |
| `sql_mode` | **`STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`** | `NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION` |
| `time_zone` | **SYSTEM** (system offset not yet captured) | SYSTEM; `@@system_time_zone` = Asia/Singapore (+08:00, no DST) |
| `collation_server` | **utf8mb4_uca1400_ai_ci** | utf8mb4_general_ci and utf8mb4_unicode_ci on existing tables |
| Storage engine | **InnoDB** | InnoDB |

### Added 2026-11-13 (owner, HostForge read-only console)

| Fact | Value |
|---|---|
| Production Payment DB name | **`payment_db`** (not `pms_payment_db`, which is the local dev DB) |
| `@@system_time_zone` | **UTC** |
| `TIMEDIFF(NOW(), UTC_TIMESTAMP())` | **00:00:00**: a production session that does not set its own time zone runs on UTC |

**Migration guard and production.** Every migration A script (preflight, migration, validation, rollback) refuses any database other than `pms_payment_db`, and any non-local session. They therefore **cannot target production (`payment_db`) by accident**. A production run will need its own approved guard configuration later (database name, host, and approval reference), together with the MariaDB 11.8 requirement below.

## sql_mode differences and what they change

| Mode flag | Production | Local | Effect |
|---|---|---|---|
| `STRICT_TRANS_TABLES` | yes | no | Production **rejects** an invalid ENUM value, a too-long string, or a bad number. Local stores a coerced value with a warning. Demonstrated on `pms_payment_db_test`: inserting `'Paid'` into an ENUM stored `''` under the local mode and failed with error 1265 under the production mode. This is how the 5 blank `payment_status` rows (DQ-01) can exist locally; in production the same write would fail. |
| `ERROR_FOR_DIVISION_BY_ZERO` | yes | no | Division by zero in a write fails in production |
| `NO_AUTO_CREATE_USER` | yes | no | Account management only; no effect on Payment code |
| `NO_ZERO_IN_DATE`, `NO_ZERO_DATE` | no | yes | Neither server rejects `'0000-00-00'` in these modes (production stores it silently; local stores it with a warning) |

## Fee Setup test results under the production sql_mode (2026-11-13)

All FS-T3, FS-T4, and FS-T4b test runs now set the session `sql_mode` to the production value (`ACADEMIC_TERM_TEST_SQL_MODE=SERVER` keeps the server default). The migration A validation script sets it itself.

| Run | Database | Result |
|---|---|---|
| Test DB rebuild (legacy schema + migration A) | `pms_payment_db_test` | Loaded; validation **47/47** (S9 confirms the production mode) |
| Migration A validation | `pms_payment_db` | **47/47**; 50 other tables unchanged |
| AcademicTermService regression | `pms_payment_db` | **157/157**, rolled back; legacy tables and outbox unchanged |
| AcademicTermService regression | `pms_payment_db_test` | **158/158** |
| Lock order | `pms_payment_db_test` | **8/8** |
| Concurrency races | `pms_payment_db_test` | **30/30** and **30/30** |

**Differences found: none.** Every result matched the earlier runs under the local mode.

## Collation note

Production's server default is `utf8mb4_uca1400_ai_ci`, which MariaDB 10.4 does not have. Migration A names `utf8mb4_general_ci` explicitly, so its tables get the same collation on both versions. Joins between tables with different collations need `COLLATE` (already seen locally between the term history and the audit outbox, FS-T4 F1). Production table collations must be checked before migration B.

## Pre-production requirement (owner, 2026-11-13)

**Every migration must be tested on MariaDB 11.8 before any production use, not only on 10.4.** This includes its preflight, validation, rollback, and the apply → rollback → apply cycle, under the production `sql_mode`. Migration A has so far been tested on 10.4.32 only, so it is **not yet cleared** for production. The 11.8.8 rehearsal server (Fee Setup build plan step 1.9) is the expected place to do this.

## Time zone

Captured above: production SYSTEM is UTC. The decided convention and its scope are in `TIMEZONE_PROPOSAL.md`.
