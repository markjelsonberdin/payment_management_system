# FS-T3 Migration A: `fee-setup-v2-terms` — Schema Impact

| Field | Value |
|---|---|
| Task | FS-T3 (FS-T1 section 7, migration A) |
| Authorization | Owner, 2026-11-13: FS-T3 only, local dev DB `pms_payment_db` only. **G0 stays NO-GO for production.** No HostForge, no push. |
| Status | **Current file (with D7)** applied to local `pms_payment_db` (2026-11-13, owner-approved) and to the isolated `pms_payment_db_test`. Validation 46/46 on both. Not applied anywhere else. |
| Module owner | Fee Catalogue & Policy service → Academic Year & Term (FS-06) |
| Decisions | J5 Master Register Rev 4 (OR-01 to OR-15), FS-02, FS-T1 section 6.2 |

## Files

| File | Purpose |
|---|---|
| `fee-setup-v2-terms-preflight.sql` | Read only. Refuses unless DB is `pms_payment_db`, the session is from localhost, MariaDB ≥ 10.4, the four tables are absent, `payment_audit_outbox` exists, and `utf8mb4_general_ci` is available. Prints a legacy row-count baseline. |
| `fee-setup-v2-terms-migration.sql` | Same DB and host guard, then creates the four tables and seeds the lock row. |
| `fee-setup-v2-terms-validation.sql` | 8 structure checks and 36 accept/reject tests in one transaction that is rolled back. Exits non-zero on any failure. |
| `fee-setup-v2-terms-rollback.sql` | Same guard. Refuses if any year, term, or history row exists. Drops the four tables, child first. Safe on a partial apply. |

Run each with the `mysql` client connected to `pms_payment_db` (the files use `DELIMITER` and anonymous `BEGIN NOT ATOMIC` blocks). No `USE` statement.

## Tables created (additive only)

| Table | Purpose | Key rules enforced by the database |
|---|---|---|
| `academic_calendar_lock` | One row (`lock_id = 1`) that the service locks so date checks run one at a time | CHECK `lock_id = 1` |
| `academic_years` | AY master. Only `archived_at` is stored; other AY states are derived | Unique `ay_code`; `YYYY-YYYY` format; end ≥ start; archive needs who, when, and a non-blank reason |
| `academic_terms` | Term lifecycle UPCOMING → OPEN → CLOSED → ARCHIVED | Unique AY + semester in any status; **only one OPEN term** (`open_marker` + unique key); end ≥ start; non-blank name; required fields per status; ARCHIVED only from never-opened (OR-12) or CLOSED (J5.28); FK to AY is RESTRICT |
| `academic_term_status_history` | Append-only status history (UI frame 7) | FK to term is RESTRICT; from ≠ to; 36-character correlation id |

No legacy table is altered. `payment_audit_outbox` already exists and is not touched. Collation is `utf8mb4_general_ci` to match the fee tables (no `uca1400`, which 10.4 lacks).

## Differences from the FS-T1 section 6.2 proposal

| # | Change | Why |
|---|---|---|
| D1 | Reason checks now include `IS NOT NULL` (`archive_reason`, `close_reason`) | **Defect in the proposal.** A CHECK passes when it evaluates to NULL. `CHAR_LENGTH(TRIM(NULL)) > 0` is NULL, so the proposed CHECK **accepted a NULL reason**. Demonstrated on 10.4.32 with a temporary table: 1 row accepted. |
| D2 | `chk_academic_terms_state` also requires `archived_at IS NULL` for UPCOMING, OPEN, CLOSED | A non-archived term could otherwise carry archive data |
| D3 | ARCHIVED must be never-opened (OR-12) or closed with a reason (J5.28) | The proposal allowed archiving an OPEN term at the DB level |
| D4 | Added `chk_academic_terms_name` (non-blank) and pair checks (`opened_at`/`opened_by`, `closed_at`/`closed_by`, `archived_at`/`archived_by`) | J5 OR-10c makes Term Name required; actor and time must be recorded together |
| D5 | Added `chk_term_status_history_change` and `chk_term_status_history_correlation` | History rows must record a real change and a usable correlation id |
| D6 | `payment_audit_outbox` is not created by this migration | It already exists in `pms_payment_db`; preflight requires it instead |

| D7 | `chk_academic_years_dates` and `chk_academic_terms_dates` are `end_date > start_date` (was `>=`). Validation adds T37 (AY) and T38 (term) equal-date rejects | Owner I6 (2026-11-13): align the DB with J5.19 and J5.20, "End later than Start" |

These tighten the proposal; none relaxes an approved rule. D1–D6 approved by the owner on 2026-11-13 as implemented; D7 added the same day.

### D7 rollout

| Database | State |
|---|---|
| `pms_payment_db_test` | Built from this file (schema only, FS-T4b). Validation **46/46 PASS**, including T37 and T38. The FS-T4b preflight confirms both CHECK clauses read `end_date > start_date`. |
| `pms_payment_db` | **Updated 2026-11-13** after owner approval. Term tables confirmed empty (0 years, 0 terms, 0 history). Backup `D:\Payment-Rebuild-Lab\backups\pms_payment_db-pre-I6-20261113-211051.sql` confirmed current: a fresh dump was identical apart from its timestamp line. Rollback → preflight PASS → migration → validation **46/46**. Both CHECK clauses read `end_date > start_date`. The 50 other tables were identical (row counts and `CHECKSUM TABLE`) before and after. |

**Production sql_mode (2026-11-13, later):** the validation script now sets the production session `sql_mode` (`STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`) and adds check S9, which confirms the mode. Result: **47/47** on `pms_payment_db` and on `pms_payment_db_test`. Production is MariaDB 11.8.8, and every migration must also pass there before production use (`docs/payment-rebuild/02-db-and-security/PRODUCTION_DB_FACTS.md`).

## Rules left to the service (FS-T4), as FS-T1 planned

No date overlap between terms (inclusive dates, OR-08); term dates inside AY dates (J5.20); allowed transitions only and no reopen; field edit allow-list per status; date lock after financial activity (OR-09); AY derived status; audit outbox row in the same transaction. A CHECK cannot compare rows or tables, so these cannot be database constraints.

## Evidence (local, 2026-11-13)

| Check | Result |
|---|---|
| Backup before any change | `D:\Payment-Rebuild-Lab\backups\pms_payment_db-pre-FS-T3-20261113-194916.sql`, 50/50 tables, ends with "Dump completed", SHA-256 `5749e5f01079d225c02d566a26ca5d3b6ea4d3a0f1f21195f55db3774efc5d69` |
| Preflight | PASS |
| Validation | **44/44 PASS** (S1–S8 structure, T01–T36 behaviour) |
| Rejections caused by the intended constraint | Spot-checked: `chk_academic_years_archive`, `chk_academic_terms_state`, `uq_academic_terms_single_open` |
| Guard: preflight and migration against `pms_core_db` | Refused (SQLSTATE 45000); no table created there |
| Guard: preflight on an already-migrated DB | Refused |
| Rollback with one AY row present | Refused; test row then removed |
| Rollback on empty tables | Succeeded; second run also succeeded (idempotent) |
| Apply → rollback → apply | `SHOW CREATE TABLE` identical for all four tables (ignoring AUTO_INCREMENT) |
| Legacy tables | All 50 pre-existing tables: identical row counts and `CHECKSUM TABLE` before and after |
| Final state | Migration A applied; 1 lock row; 0 years, 0 terms, 0 history rows |

## Not verified

| Item | Why |
|---|---|
| MariaDB 11.8.8 | Only 10.4.32 is available locally. Needed before any production use (plan step 1.9). |
| Host guard refusing a non-local session | No remote server was available to test against. The DB-name guard was tested. |
| Concurrent "open term" requests | DB uniqueness is tested; parallel requests are an FS-T4 service test. |

## Recovery

1. Preferred: run `fee-setup-v2-terms-rollback.sql`. It only drops the four new tables and only when they hold no year, term, or history rows.
2. If it refuses because real term data exists, **do not delete rows to force it**. Confirm with the owner, then restore from the backup above.
3. Never disable `FOREIGN_KEY_CHECKS` to work around the order; the rollback drops child tables first.
