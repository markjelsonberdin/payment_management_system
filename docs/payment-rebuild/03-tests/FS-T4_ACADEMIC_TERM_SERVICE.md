# FS-T4: AcademicTermService — Implementation and Test Report

| Field | Value |
|---|---|
| Date | 2026-11-13 (finalized the same day) |
| Authorization | Owner: FS-T4 (service + tests, no UI), local only. G0 stays NO-GO. No push. Finalization approvals 1–8 of 2026-11-13. |
| Status | Implemented. Tested on the isolated `pms_payment_db_test`: **158/158 PASS**. Earlier version: 150/150 on `pms_payment_db`. The final version was **not re-run on `pms_payment_db`** (see "Not verified"). |

## Files

| File | Side | Role |
|---|---|---|
| `modules/payment/includes/AcademicTermService.php` | Fee Setup | AY and term lifecycle. Reads and writes only `academic_*` tables and the shared audit outbox |
| `modules/payment/includes/AcademicTermContracts.php` | Contract | `TermActivityReader`, `TermCloseBlockerReader` (read-only interfaces) |
| `modules/payment/includes/BillingTermActivityReader.php` | Billing | I4 date lock: any billing row with the term's AY code + semester |
| `modules/payment/includes/PaymentTermCloseBlockerReader.php` | Payment | J5.25, J5.26, I1, I2 close blockers, each naming its records |
| `modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php` | Shared | New optional `$acquireLocks` hook (see "Lock order fix") |
| `tests/payment-academic-term-service-mariadb-regression.php` | Test | Single-connection regression, rolled back |

## Boundary (FS-06, owner item 2)

`AcademicTermService` calls only the two interfaces. It contains no SQL on billing, payment, concern, or reconciliation tables; the regression checks this by scanning the source. Fee Setup never writes those tables; both readers only read.

## Owner-approved rules (2026-11-13)

| Item | Rule as implemented |
|---|---|
| D1–D6 | Approved as implemented (migration A) |
| I1 | Reconciliation blocker: a bank row dated within the term that is Unmatched, or that belongs to a statement still Pending |
| I2 | A concern with no payment, a missing payment, or a payment without billing blocks closing **every** term until resolved. No term is inferred from dates. Each such concern is named (`concern_id`, status, `issue`, `link_problem`) |
| J5.26 | A Rejected concern without a recorded `[Review]` reason is a blocker |
| I4 | Billing for the term's AY code + semester locks the term dates, AY, semester, and the AY label. Term Name and description stay editable |
| I6 | `end_date > start_date` in the service and, through migration A D7, in the table CHECKs |

Blocker shape: `{code, count, message, items (max 100), items_truncated}`. Codes: `PENDING_PAYMENT_VERIFICATION`, `UNRESOLVED_PAYMENT_CONCERNS`, `UNPLACED_PAYMENT_CONCERNS`, `UNFINISHED_RECONCILIATION`. Items carry ids only, no student data.

## Lock order fix (found by FS-T4b)

Real parallel requests deadlocked in about 44% of races (11/25 for each test). The shared envelope took an outbox gap lock (`find … FOR UPDATE`) before the calendar lock. The waiting request held that gap lock, and the winner's outbox insert needed it. Fix: `execute()` takes an optional `$acquireLocks` callable that runs first in the transaction. The term service passes the calendar lock there. Lock order is now calendar → outbox → AY/term rows. School Sales does not pass it, so its behaviour is unchanged. After the fix: 25/25 and 30/30 for both races (FS-T4b report).

## Test method

One outer transaction, rolled back at the end; the service's transactions become savepoints. Refuses unless connected from localhost to `pms_payment_db` or `pms_payment_db_test` with empty term tables; aborts if the outer transaction is lost.

On `pms_payment_db_test` it also inserts **synthetic** Payment rows (a test student, billing, payments, concerns, bank rows) inside the same rolled-back transaction, so I1, I2, I4, and J5.26 are checked against known data. The test inserts them, never the service.

## Results

| Run | Result |
|---|---|
| `pms_payment_db_test`, final code | **PASS 158**. Synthetic fixtures: four blocker types with exact items; unrelated term blocked only by unplaced concerns; I4 locks on dates, semester, AY association, AY label; Term Name editable |
| `pms_payment_db`, earlier code (before items 2–6) | PASS 150; DB left unchanged (50 tables identical, outbox 24) |
| School Sales regressions after the shared change | 12 PASS; 1 NOT RUN (needs its own `_test` DSNs, unchanged) |
| Test DB afterwards | All 54 tables empty except the calendar lock row |

## Findings

| # | Finding |
|---|---|
| F1 | `academic_term_status_history.correlation_id` is `utf8mb4_general_ci`; `payment_audit_outbox.correlation_id` is `utf8mb4_unicode_ci`. Joins need `COLLATE` |
| F2 | Dev data: 3 unplaced concerns (2 Pending, 1 Rejected without a reason) block closing any term (I2, approved) |
| F3 | Dev data: 5 payments with a blank status. Logged as `docs/payment-rebuild/DQ-01_PAYMENTS_BLANK_STATUS.md`; not touched |
| F4 | Dev data: 2026-2027 1st has 7 pending payments |
| F5 | `academic_term.manage` is not yet granted to any role (FS-T5) |
| F6 | The shared envelope's lock order caused deadlocks; fixed with the optional hook |

## Not verified

- Final code against `pms_payment_db` (stopped: the FS-T4b message said not to touch it).
- `pms_payment_db` still has migration A without D7.
- MariaDB 11.8.8. Core delivery of audit rows.
