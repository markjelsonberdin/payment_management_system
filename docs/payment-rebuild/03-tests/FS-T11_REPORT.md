# FS-T11: PublishedFeeScheduleReader (Report)

| Field | Value |
|---|---|
| Date | 2026-11-16 |
| Authorization | Owner, 2026-11-16: FS-T11 (one task). M0 findings approved; EXTRACTION_PLAN stays PROPOSED until after integration. |
| Branch / base | `fee-setup/fs-t11-published-reader` from `rebuild/future-payment-system` `eae4c39` |
| Database | `pms_payment_db_test` only. No schema change, no migration, and no change to the dev or production databases. |

## What it is

`PublishedFeeScheduleReader` is the read contract through which **Billing and Assessment** gets the prices it charges. It is owned by the **Fee Catalogue and Policy** service (FS-06, ADR-001). FS-T13 will switch Billing to it, which closes M0 boundary violation V-10.

| File | Content |
|---|---|
| `modules/payment/includes/PublishedFeeScheduleReader.php` (new) | The interface, the contract version `fee-schedule.published.v1`, the documented result shape, and `PublishedFeeScheduleException` with stable codes `INVALID_TERM_ID`, `TERM_NOT_FOUND`, `PUBLISHED_SCHEDULE_INVALID` |
| `modules/payment/includes/FeeSchedulePublishedReader.php` (new) | The in-process implementation. Read-only. |
| `tests/payment-published-fee-schedule-mariadb-regression.php` (new) | 45 checks plus a two-process race |
| `tests/helpers/published-schedule-reader-worker.php` (new) | Race reader process |
| `tests/run-academic-term-tests.php` | FS-T11 added as part 8 of the suite |

No existing application file was changed. No API endpoint was added: today the contract is in-process (M0 S0-3). `GET /internal/v1/terms/{termId}/published-fee-schedule` comes with the extraction, as an HTTP client that implements the same interface.

## Contract rules and how they are met

| Rule (source) | Implementation |
|---|---|
| Only Active versions of the term; never Draft, Superseded, or Archived (FS-T1 §8, FS-T11 row) | Every part of the query is filtered with `status = 'Active'` |
| Amounts as strings or centavos, never float (FS-T11 row; CLAUDE.md §7) | `amount` is the DECIMAL(10,2) text, read with `CAST(... AS CHAR)`. `amount_centavos` is the same value as an integer, computed with string handling. Totals are summed in integer centavos. The source has no `(float)`, `round`, or `number_format`. |
| Names frozen at activation (OD-9) | Returns `group_name_snapshot` and `breakdown_name_snapshot` |
| A breakdown archived after activation stays in the published version (FS-01 rule 3) | No filter on catalogue status |
| Consistent read | The whole schedule (versions, lines, group scopes, line scopes) is read in **one** `UNION ALL` statement, so it is one snapshot at any isolation level, with no row locks |
| Read-only | Plain `SELECT` only. The source has no write, DDL, lock, transaction, or `exec` statement (checked by the test). |
| Fail closed | A missing snapshot, a bad amount, an amount ≤ 0, a narrowed scope with no values, or an Active version with no lines throws `PUBLISHED_SCHEDULE_INVALID`. No partial schedule is ever returned. |
| Billing rules stay with Billing | The term is returned for any status. "Bill only in an Open term" (OR-15) is the caller's rule. `allocation_priority` and `excluded_from_enrollment_priority` are the current catalogue values; Billing snapshots them when it assesses (FS-T12 and FS-T13). |
| Group order | By `allocation_priority` (NULL last), then group id. This is not an allocation rule; FS-05 decides the order. |

`TermActivityReader`, also named in the FS-T11 row, already exists since FS-T4 (`BillingTermActivityReader`, covered by the academic-term service and API suites). Nothing changed there.

## Tests (production `sql_mode`, `time_zone '+08:00'`, MariaDB 10.4.32)

| Test | Result |
|---|---|
| FS-T11 regression, Part 1 (one rolled-back transaction) | **PASS 45**: static read-only and no-float source checks; centavo helpers (7 malformed amounts refused); `INVALID_TERM_ID`, `TERM_NOT_FOUND`; Draft-only term returns nothing; Draft in the Open term not returned; contract and term fields; priority order; snapshot name, category, priority, flag; group and line applicability (narrowed vs inherited `NULL`); line order; exact amounts (`650.5` → `650.50`) and centavos; totals (`3301.25` = 330125); no float anywhere; Draft beside Active not returned; after replacement only v2 is returned (Superseded v1 never); Archived Draft never returned; renames after activation do not change published names; a breakdown archived after activation still published; repeated reads identical; **fail closed** on three broken-data cases (each in a rolled-back savepoint, then the schedule is restored); reads write no audit rows |
| FS-T11 regression, Part 2 (race) | **4,214/4,214 reads consistent** during 12 concurrent activations: always exactly one Active version, with its own lines. 0 read errors. Earlier run: 3,606/3,606. |
| Mutation check | With the Active filter replaced by `IN ('Active','Superseded','Draft')`, the test **fails** (after 13 checks; the fail-closed snapshot check fires). The file was restored byte-for-byte (`cmp`). |
| Suite `run-academic-term-tests.php` | **SUITE PASS 8/8** (service 165, lock order 8/8, concurrency PASS, API 60, catalogue 47, schedule 50, copy 22, published schedule 45) |
| Fee Setup backend | PASS 55 |
| Fee Setup tabs / legacy view-only / shared UI / role matrix / allocation integrity | PASS 39 / 26 / 7 / 226 / 24 |
| Billing rows | Unchanged (0) before and after; test DB clean (`CLEAN` line) |

## Owner notes for FS-T13 (FS-T11 approved 2026-11-16)

1. **The term must be re-checked and locked by Billing.** Inside its own write transaction, Billing must lock the term and check its status again (Open only, OR-15; lock order: calendar, then AY, term, group, version). It must never trust `term.status` from the reader: the reader is a snapshot taken before Billing's transaction and takes no locks.
2. **`fee_breakdown_lines.fee_id` is NOT NULL (verified, ACTUAL).**
   - Migration B, `fee-setup-v2-catalog-migration.sql:145`, declares `fee_id INT UNSIGNED NOT NULL`.
   - Line 159 adds `fk_fbl_fee FOREIGN KEY (fee_id) REFERENCES fees (fee_id) ON DELETE RESTRICT`.
   - A published line therefore always has a breakdown, so no extra fail-closed check is needed in the reader.
   - `fee_code` can still be `NULL` in the contract, because `fees.fee_code` is nullable for legacy rows. Catalogue breakdowns always have one. FS-T13 must key billing items on `fee_id`, never on `fee_code` or the name.
3. **The two priority values are current catalogue values; Billing snapshots them.** `allocation_priority` and `excluded_from_enrollment_priority` are read live from `fee_catalog_groups`, not from the activation snapshot. Billing must copy them into the billing item snapshot when it assesses: `group_priority_snapshot` (FS-05) and `excluded_from_enrollment_priority_snapshot` (FS-09 rule 10), migration C, FS-T12. A later catalogue change must not move money already assessed.

## Limits

- **Platform.** The suite runs on MariaDB 10.4. `UNION ALL` with `ORDER BY` over aliases is standard, but it still needs the 11.8 check before production.
- **No consumer yet.** Billing does not use the reader until FS-T13. Until then, Billing still reads fee tables directly (V-10).
- **Applicability matching is not part of this task.** Deciding whether a line applies to one student (program, year level) belongs to FS-T13.
