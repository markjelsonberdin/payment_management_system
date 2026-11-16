# M0: Microservices Transition Baseline (Report)

| Field | Value |
|---|---|
| Date | 2026-11-16 |
| Task | M0, one task, docs and read-only analysis only |
| Authorization | Owner task M0 (2026-11-16): branch `arch/m0-service-boundaries` from the branch holding `87ba39a`; push that branch and `arch/m0-service-boundaries`; no PR to `main` |
| Branch / base | `arch/m0-service-boundaries` from `87ba39a`, which was verified as HEAD of `fee-setup/fs-t5b-t10-batch` with a clean tree. `fee-setup/fs-t5b-t10-batch` was pushed (`ce1873c..87ba39a`). |

## Deliverables

| # | File | Content |
|---|---|---|
| 1 | `05-architecture/SERVICE_INVENTORY.md` | The 12 candidates from project §3. For each: responsibility, actual files, tables owned, status, and merge recommendation. Proposed result: 10 business services, 1 edge gateway, and Receipt merged into Collections and Cashier. Billing and Ledger co-deployed. |
| 2 | `05-architecture/DATA_OWNERSHIP_MATRIX.csv` | 72 rows: 60 tables in `pms_payment_db` and 12 in `pms_core_db`. Columns: owner, writers and readers with file:line, triggers, foreign keys to other owners. Student Portal tables read by Payment: **none found**. Student Portal reads and writes Payment tables instead (V-04). |
| 3 | `05-architecture/BOUNDARY_VIOLATIONS.md` | V-00 to V-14, ranked by financial risk, plus the outbound-call timeout table |
| 4 | `05-architecture/DEPLOYMENT_CONSTRAINTS.md` | What the repository shows (Dockerfile, health check, CI, configuration, CLI worker, deploy timings), plus owner questions Q-1 to Q-10 |
| 5 | `05-architecture/EXTRACTION_PLAN.md` | PROPOSED: Stage 0 items S0-1 to S0-7, candidate evaluation with measured coupling, extraction order, per-step preconditions, approach, rollback and tests, `/api/v1` stability rules, and where FS-T11 fits |
| 6 | `01-decisions/ADR-001_MICROSERVICES_FIRST_HYBRID.md` | Decision unchanged. Appended section "M0 findings (PROPOSED), 2026-11-16": findings, seven financial-invariant protections, and impact on the Nov 30 checklist |

## Method

- **Source scan.** A read-only PHP script (in the session scratchpad, not committed) read the 270 PHP files outside `vendor/`, `tests/`, `docs/`, `scratch/`, `storage/`, and `uploads/`. It matched `INSERT`, `REPLACE`, `UPDATE`, `DELETE`, `TRUNCATE`, `FROM`, and `JOIN` line by line and recorded file:line.
  - Files were mapped to the proposed services by name and folder, plus 25 explicit overrides.
  - The four files at the centre of findings (`check-payment-status.php`, `cancel-payment.php`, `payment-collection-portal.php`, `PaymentAllocationService.php`) were read by hand to confirm what they do.
- **Database metadata.** Read-only `information_schema` queries on local dev `pms_payment_db` and `pms_core_db`: tables, foreign keys, and triggers, including trigger bodies.
  - No `INSERT`, `UPDATE`, `DELETE`, or DDL was run.
  - `payment_db` (production name) was not queried.
- **Git.** Read-only comparison of `87ba39a` with `origin/main` (`80dcc2b1`) and with `986c6485` (local `main` line).

## Key results

| Result | Value |
|---|---|
| SQL references | 951. 391 cross a proposed owner (49 writes, 342 reads). |
| Foreign keys between different owners | 27 |
| Payment classes loaded by another context | 27 |
| Most critical findings | Five write paths into `payments`, none owned by the Ledger (V-01). Ledger-to-Billing writes in one transaction through a trigger and a direct update (V-02). |
| Cleanest first candidate | Notification (no crossing FK). Next: the OCR worker, then Fee Catalogue and Policy (no other context writes its tables). |
| Outbound calls without a timeout | None found. No retry or circuit-breaker policy exists. |

## Labels

Every statement in the deliverables is labelled ACTUAL, TARGET, PROPOSED, or APPROVED. APPROVED is used only for what ADR-001 already approved. Facts the owner reported earlier but that are not in the repository are marked "REPORTED (unverified)" and listed as owner questions.

## Not done or limits

- **Scan limits.** No application code, schema, or migration was changed (hard limit). The scan cannot see table names built at run time, so counts are close, not exact; `payment_receipt_files` was checked by hand.
- **Baseline.** The inventory describes the rebuild branch. `origin/main` has 36 more commits (V-00); the analysis must be repeated on the chosen baseline (Q-1).
- **HostForge.** No HostForge facts were verified. Q-2 to Q-10 are open.
- **FS-T11.** Paused, with no code written. It resumes after M0 approval, following EXTRACTION_PLAN.md.

## Checks

- Secrets scan of the changed files: no credentials, tokens, or passwords (environment variable **names** only).
- Changed files are documentation only (`docs/` and the CSV).

## Rollback

Delete the branch `arch/m0-service-boundaries`, or revert its commit. No code, schema, or data was changed.
