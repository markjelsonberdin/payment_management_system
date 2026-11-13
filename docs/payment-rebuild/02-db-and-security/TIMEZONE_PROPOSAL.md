# Database Time Zone: Decision and Scope

| Field | Value |
|---|---|
| Date | 2026-11-13 |
| Status | **DECIDED by the owner (2026-11-13)** for Payment-owned data. The other connections are recorded as known and out of scope. Backend only, no UI. |
| Production facts | `@@time_zone` = SYSTEM, `@@system_time_zone` = UTC, `TIMEDIFF(NOW(), UTC_TIMESTAMP())` = 00:00:00 |

## 1. Decision

1. **Payment-owned DATETIME columns store Asia/Manila time (+08:00, no DST).** This matches `modules/payment/database/db_connect.php`, which already runs `SET time_zone = '+08:00'` (since `ea87d42`, also on the main line).
2. **AcademicTermService uses one clock: the database.** Every time it stores (`opened_at`, `closed_at`, `archived_at` on terms and years) is written with `NOW()` on the `+08:00` Payment connection. It no longer formats times in PHP (`gmdate()` removed). TIMESTAMP defaults (`created_at`, `updated_at`) come from the same session clock.
3. **Every test connection sets `time_zone = '+08:00'`**, together with the production `sql_mode`: the test helper, the test DB setup script, and the migration A validation script.

## 2. payment_audit_outbox

The Phase 5B contract (`modules/payment/database/migrations/phase5b-catalog-audit-outbox-contract.md`) is **silent on time zones**. It sets identity, lifecycle, and retry cadence, but no clock rule.

What AcademicTermService writes to the outbox:
- On insert (`insertPending`), it writes **no DATETIME value**. `created_at` is a TIMESTAMP set by the database, so it follows the session clock (Manila on the Payment connection).
- The delivery columns (`last_attempt_at`, `next_attempt_at`, `delivered_at`) are written only by the shared delivery code, `PaymentAuditOutboxService` in `SchoolSalesCatalogMutationInfrastructure.php`, using `gmdate()` (UTC). That code is used for every module's rows. Its retry query compares `next_attempt_at` with a UTC "now".

**Result:** nothing in AcademicTermService needed aligning. The delivery columns stay **UTC for all rows, including academic-term rows**. Writing Manila times there for term rows only would make the shared retry query wait 8 extra hours for those rows, and changing that code would change School Sales, which is out of scope. **Explicit exception:** `payment_audit_outbox.last_attempt_at`, `next_attempt_at`, and `delivered_at` are UTC. Revisit this when the outbox gets its own owner and tests.

## 3. Known connections, out of scope (not changed)

These do not set a session time zone, so in production they run on UTC:

| Connection | File | Used by |
|---|---|---|
| Core DB | `config/database.php` `getDatabaseConnection()` / `db()` | 43 files (identity, sessions, Core pages) |
| Payment DB, notifications | `includes/notifications.php` (own PDO) | Notification reads/writes on the Payment DB |
| Payment DB, MIS overview | `modules/payment/api/mis_admin/overview.php` (own PDO) | MIS technical status (read only) |
| Student Portal DB | `modules/student-portal/config/config.php` | Student Portal |
| User management DB | `modules/user-management/config/config.php` | User management |
| Installer / QA guard | `database/install.php`, `docs/qa/uat-database-guard.php` | Setup tools |

Consequences to keep in mind:
- `includes/notifications.php` writes to the **Payment DB** on UTC. Any DATETIME it fills with `NOW()` is UTC, unlike the rest of Payment. Raise this when notifications are next changed.
- Core times (sessions, throttling, lockout) are UTC in production and Asia/Singapore (+08:00) locally, so local testing hides the difference.

## 4. Existing data

| Type (local `pms_payment_db`) | Columns | Tables | Note |
|---|---|---|---|
| TIMESTAMP | 85 | 47 | Stored in UTC, shown per session; not affected by this decision |
| DATETIME | 29 | 17 | Not converted. Rows written through `db_connect.php` are Manila. Rows written by code that uses `gmdate()` or the UTC connections above are UTC |
| DATE | 10 | 8 | `CURDATE()` differs between UTC and Manila from 00:00 to 08:00 Manila time |

Academic term tables hold no rows yet, so the clock change needs no data conversion. No existing data was changed.

## 5. Verification (2026-11-13)

- FS-T4 regression checks that the test session is `+08:00`, and that a term's `opened_at` (DATETIME, `NOW()`) agrees with its `created_at` (TIMESTAMP) and with `NOW()`.
- Mutation check: writing `UTC_TIMESTAMP()` for `opened_at` made that check fail with a −28800 s gap; the service was then restored.
- Full suite under the production `sql_mode` and `+08:00`: service regression 160/160, lock order 8/8, races 30/30 and 30/30 (test DB); 159/159 on `pms_payment_db`; legacy tables and outbox unchanged.
