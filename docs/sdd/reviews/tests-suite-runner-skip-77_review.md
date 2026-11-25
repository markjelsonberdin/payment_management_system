# Review — `tests/suite-runner-skip-77`

| Field | Value |
|---|---|
| Branch | `tests/suite-runner-skip-77` @ `517ebd88e0a13712e12bad51971510ea9716f9e6` (remote, verified 2026-11-24) |
| Commits on top of S0-2b | `cee0f26` (exit 77 = SKIP; `tests/run-suite.sh`), `1ed1f57` (`.gitattributes`: LF for `run-suite.sh`), `4bfab75` (same patch as `c2bece6` on the S0-2b branch), `517ebd8` (`.gitattributes` comment fix) |
| Diff vs S0-2b head `c2bece6` | 32 files, +145 / −51: 30 test files, `tests/run-suite.sh` (new), `.gitattributes` (new) |
| Origin | Made from a second follow-up message in a parallel Claude Code session; not part of the S0-2b handoff. Kept on its own branch on 2026-11-24 |
| Verdict | **CHANGES REQUESTED** (one finding, RR-1). Everything else can be approved |

## What it does (ACTUAL)

- **Exit-code contract for tests:** `0` = PASS, `77` = NOT RUN (prints `SKIP: <reason>`), anything else = FAIL. Tests that used to print "NOT RUN" and exit `0` now exit `77`, so a runner can no longer count them as PASS.
- **Stricter in two places:** `payment-accounting-reporting-regression` with a DSN that is set but not `_test` used to exit `0` ("NOT EXECUTED"); it now exits `2` (REFUSED). The DSN-guarded tests split "not set" (SKIP 77) from "set but unsafe" (exit 2).
- **`tests/run-suite.sh`:** runs every `tests/*.php` (skips `setup-*` and `seed-*`), writes one log per test and `summary.tsv`. Settings come from `SUITE_ENV_FILE`, which must live outside the repository (checked). No DSN or credential is in the file.
- **`.gitattributes`:** one rule, `tests/run-suite.sh text eol=lf`, so Git Bash can run it on Windows checkouts (`core.autocrlf=true`).
- No production code changed. No assertion removed.

## Findings

| ID | Severity | Finding | Requested change |
|---|---|---|---|
| **RR-1** | **important** | Two **deployment gates** now report SKIP instead of FAIL: `payment-personnel-deployment-preflight` (Core DB unavailable: was `BLOCKED`, exit 2 → now SKIP, exit 77) and `payment-mis5-production-preflight` (Payment DB settings or Google credentials `NOT_CONFIGURED`: was exit 1 → now SKIP, exit 77). On a real deployment host, an unreachable Core DB or missing OCR credentials is a gate failure. Any check that treats 77 as "not a failure" would let a blocked gate pass silently | Restore the failing exit codes in both preflights (BLOCKED → exit 2; not configured → exit 1). Treat preflights as **gates, not tests**: `run-suite.sh` skips `*-preflight.php` like `setup-*` / `seed-*`, and the report lists them separately |
| RR-2 | nit | `run-suite.sh`: if `SUITE_ENV_FILE` points to a missing file, the script continues without settings (every DB test then SKIPs). It should stop with exit 2 | Check `[ -f "$SUITE_ENV_FILE" ]` before sourcing |
| RR-3 | nit | `run-suite.sh` relies on empty arrays under `set -u`; this needs bash 4.4 or newer (Git Bash 5.x is fine) | Write the requirement in the header comment |
| RR-4 | note | `4bfab75` and `c2bece6` are the same patch on two commits. Merging this branch after S0-2b applies cleanly (identical change on both sides), but the history shows the commit twice | No action; note it in the merge report |

## Merge order

1. S0-2b (`ledger/s0-2b-cashier-posting`) into `rebuild/future-payment-system` first.
2. RR-1 to RR-3 fixed as **new commits** on this branch (no rebase, no force-push).
3. This branch into `rebuild/future-payment-system` in its own merge task, with the full suite run through `run-suite.sh` on 11.8.8.
