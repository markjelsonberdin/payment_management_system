# DQ-01: Payments With a Blank `payment_status`

| Field | Value |
|---|---|
| Type | Data-quality task (separate from Fee Setup). **Logged only; no data was changed.** |
| Found | 2026-11-13, during FS-T4 (read-only inspection of local `pms_payment_db`) |
| Owner decision | 2026-11-13: do not touch; log as a separate task (FS-T4 finalization item 7) |
| Status | OPEN, not investigated |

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

## Next steps (need approval; none started)

1. Run queries 2–4 on local `pms_payment_db`, and the same read-only queries on production only if the owner authorizes it.
2. Find the code path that wrote an unknown status (search writers of `payments.payment_status` for values outside the ENUM).
3. Decide with Accounting what each row really is. Correct only through an approved, audited correction; never by a silent UPDATE.
4. Consider strict `sql_mode` for the Payment connection, after checking the effect on existing writes.
