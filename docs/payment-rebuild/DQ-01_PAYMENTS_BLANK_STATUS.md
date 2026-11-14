# DQ-01: Payments With a Blank `payment_status`

| Field | Value |
|---|---|
| Type | Data-quality task (separate from Fee Setup). **Logged only; no data was changed.** |
| Found | 2026-11-13, during FS-T4 (read-only inspection of local `pms_payment_db`) |
| Owner decision | 2026-11-13: do not touch; log as a separate task (FS-T4 finalization item 7) |
| Status | OPEN, not investigated. Production cancellation risk **PENDING the owner's production query** (see "Production risk", 2026-11-14) |

## Finding

5 rows in `payments` have `payment_status = ''`. The column is
`ENUM('Pending','Verified','Rejected','Failed','Cancelled','Expired')`, so `''` is not a valid value.
MariaDB stores `''` when an invalid ENUM value is written while strict mode is off. The local server's
`sql_mode` is `NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION` (no `STRICT_TRANS_TABLES`), so a
write with an unknown status would be silently stored as `''` instead of failing.

Observed counts on 2026-11-13 (local `pms_payment_db`):

| payment_status | rows | rows without billing |
|---|---|---|
| `''` (blank) | 5 | 0 |
| Pending | 7 | 0 |
| Verified | 50 | 0 |
| Cancelled | 6 | 0 |
| Expired | 6 | 0 |

## Effect today

- These rows are not treated as Pending, so they do not block closing a term (FS-T4 close blockers).
- Reports that filter by status will not see them in any status bucket.

## Read-only queries

```sql
-- 1. Status distribution (as run on 2026-11-13).
SELECT payment_status, COUNT(*) AS n, SUM(billing_id IS NULL) AS no_billing
FROM payments
GROUP BY payment_status;

-- 2. The blank rows, without student data.
SELECT payment_id, billing_id, transaction_type, payment_method, payment_channel,
       gateway_environment, created_at, verified_at
FROM payments
WHERE payment_status = ''
ORDER BY payment_id;

-- 3. Are they allocated? (allocations are a source of truth for collections)
SELECT pa.payment_id, COUNT(*) AS allocations, SUM(pa.allocated_amount) AS allocated
FROM payment_allocations pa
JOIN payments p ON p.payment_id = pa.payment_id
WHERE p.payment_status = ''
GROUP BY pa.payment_id;

-- 4. Server mode that allowed it.
SELECT @@GLOBAL.sql_mode, @@SESSION.sql_mode;
```

## Code path (read-only search, 2026-11-13)

The 5 blank rows are payments 45–49. All five are Online, `ENROLLMENT_PRIORITY`, created 2026-09-02 between 20:47 and 21:37. Channels: Visa, QRPh, and GCash ×3. None has a receipt, a verifier, or an allocation.

**Likely writer:** `modules/student-portal/api/cancel-payment.php:76` as of commit `246498ba` (2026-08-29):

```php
UPDATE payment_db.payments SET payment_status = 'Cancelled', payment_date = NOW() WHERE payment_id = :payment_id
```

At that time the column was `ENUM('Pending','Verified','Rejected','Failed')`, with no `'Cancelled'`. `'Cancelled'` and `'Expired'` were added on 2026-09-12 (`f4721d44`, `ea87d42`, "Complete QR payment lifecycle and success flow"). Under the local non-strict `sql_mode`, writing `'Cancelled'` stored `''` with only a warning. The insert paths of that time (`modules/payment/api/paymongo/create-checkout.php:212` and `create-qr-payment.php:112`) write `'Pending'`, which was valid. No other writer of a non-ENUM status literal was found in the code at that commit or today. This makes the cancel path the most likely source, but it is **inferred from code and history, not proven per row**.

**Under strict mode today:** the same line is now `modules/student-portal/api/cancel-payment.php:130`. It writes `'Cancelled'`, which is in the current ENUM, so it will **not** error against the current schema. It would error, instead of storing `''`, only against a schema that lacks `'Cancelled'`, such as a database last migrated before 2026-09-12. That is the case to check before switching any old database to strict mode. Not fixed, as instructed.

**Likely intended status of rows 45–49:** Cancelled (student-cancelled pending online checkouts). Any correction needs an approved, audited change.

## Production risk: payment cancellation (owner note, 2026-11-14)

**Status: PENDING the owner's production query. Read-only. Not fixed.**

Production runs with `STRICT_TRANS_TABLES` (`PRODUCTION_DB_FACTS.md`). Under strict mode, an `UPDATE` that writes a value not in the ENUM is **rejected with error 1265** ("Data truncated for column 'payment_status'"), instead of storing `''` as the local server did.

`modules/student-portal/api/cancel-payment.php:128-130` writes `payment_status = 'Cancelled'`. So `cancel-payment.php` **may fail in production** with error 1265, and student payment cancellation would be unusable there, if the production `payments.payment_status` ENUM does not contain `'Cancelled'`. That is the case when production never received `modules/payment/database/migrations/complete_qr_payment_lifecycle.sql` (which adds `'Cancelled'` and `'Expired'`).

Against the current repository schema, the write is valid (see "Under strict mode today" above). Whether production matches is **not verified**. Only the production ENUM definition decides it.

Query for the owner to run on production (read-only):

```sql
-- P1. Does production's ENUM include 'Cancelled'?
SELECT COLUMN_TYPE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = 'payment_db'
  AND TABLE_NAME = 'payments'
  AND COLUMN_NAME = 'payment_status';

-- P2. Session mode the Payment connection actually uses (run from the app's DB user if possible).
SELECT @@GLOBAL.sql_mode, @@SESSION.sql_mode;

-- P3. Blank or Cancelled rows on production (counts only).
SELECT payment_status, COUNT(*) AS n
FROM payments
WHERE payment_status IN ('', 'Cancelled')
GROUP BY payment_status;
```

Reading the result:
- `COLUMN_TYPE` includes `'Cancelled'`: the 1265 risk does not apply to this write. Close this risk item.
- `COLUMN_TYPE` lacks `'Cancelled'`: cancellation fails on production under strict mode. Raise as a production defect; the fix (an approved schema migration under G0 and §11) is a separate task.
- P3 also shows whether production holds blank rows like local payments 45–49.

`cancel-payment.php` catches `Exception` (`:145`), so a 1265 failure would most likely reach the student as a generic error rather than a crash. That is inferred from code, not tested.

## Next steps (need approval; none started)

1. Run queries 2–4 on local `pms_payment_db`, and the same read-only queries on production only if the owner authorizes it.
2. Find the code path that wrote an unknown status (search writers of `payments.payment_status` for values outside the ENUM).
3. Decide with Accounting what each row really is. Correct only through an approved, audited correction; never by a silent UPDATE.
4. Consider strict `sql_mode` for the Payment connection, after checking the effect on existing writes.
