# Q1-b: Core database alignment with the production baseline (`80dcc2b`)

A Core database created before `main`'s security commits lacks two objects that the merged code relies on. New Core databases created from `database/pms_core_schema.sql` already have both.

| Object | Needed by | Preflight | Migration | Validation | Rollback |
|---|---|---|---|---|---|
| `password_history` table | `986c648` (refuse reused passwords) | `pms_core_password_history_preflight.sql` | `pms_core_password_history.sql` (DDL copied unchanged from `pms_core_schema.sql`) | `pms_core_password_history_validation.sql` | `pms_core_password_history_rollback.sql` (only with a code rollback; loses history) |
| Triggers `trg_activity_logs_no_update` and `trg_activity_logs_no_delete` | `c2cbde0` (append-only audit trail) | `pms_core_activity_logs_append_only_preflight.sql` | `database/pms_core_audit_append_only.sql` (main's file, used as is) | `pms_core_activity_logs_append_only_validation.sql` | `pms_core_activity_logs_append_only_rollback.sql` |

**Schema impact.**
- One new empty table. It has no foreign key, exactly as in `pms_core_schema.sql`.
- Two `BEFORE UPDATE`/`BEFORE DELETE` triggers that refuse every change to existing `activity_logs` rows.
- `INSERT` is unaffected. No existing data changes.

**Order.**
1. Core backup.
2. Both preflights.
3. `password_history` migration, then its validation.
4. Triggers migration, then its validation.

**Where applied.**

| Environment | Status |
|---|---|
| Local dev `pms_core_db` | Applied 2026-11-16 (Q1-b) after backup |
| Production Core database | **Not applied.** Core owner's change, with explicit approval (CLAUDE.md §11). Needs a MariaDB 11.8 check first. |

**Engine notes.** The connecting account needs the `TRIGGER` privilege. If binary logging is on, it may also need `log_bin_trust_function_creators` or `SUPER`; the preflight prints both settings.
