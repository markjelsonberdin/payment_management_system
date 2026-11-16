# Q1-a: Baseline Reconciliation Analysis (Report)

| Field | Value |
|---|---|
| Date | 2026-11-16 |
| Task | Q1-a, one task, read-only, **no merge** |
| Authorization | Owner decision Q-1 Option A: new baseline `origin/main` `80dcc2b`, the commit production deployment #172 runs. Merge only; never rebase or force-push; nothing to `main`. |
| Branch | `arch/m0-service-boundaries`, verified clean at `9ecf075` before the task |

## What was done

| Step | Result |
|---|---|
| Fetch | `origin/main` = `80dcc2b`, `rebuild/future-payment-system` = `4447a59`, `fee-setup/fs-t5b-t10-batch` = `87ba39a`, `arch/m0-service-boundaries` = `3f3888a` on the remote, `9ecf075` local. The remote fetch refspec covers only one branch, so these refs were fetched explicitly; git config was not changed. |
| 1. Commits | 36 in `4447a59..origin/main`, classified with files touched (MAIN_RECONCILIATION.md §1). Money-behaviour changes: webhook environment check tightened; Discount and Scholarship removed; reporting aligned. |
| 2. Overlap | 16 files changed on both lines (§2) |
| 3a. Dry-run: batch into rebuild | **No conflicts** (fast-forward possible; result tree = `87ba39a`) |
| 3b. Dry-run: `main` into the result | **5 conflicts**, each with a proposed resolution (§3): `.gitignore`, `includes/scripts.php`, `includes/authentication.php`, `fee-setup-configuration.php`, `database/install.php` (modify/delete). The same 5 for `9ecf075`. |
| 4. DB changes | Payment: none (`payment_receipt_files` already present). Core: `password_history` missing (no standalone migration exists on `main`), the 2 append-only triggers missing, and the `payment.discount` grant still present locally (§4) |
| 5. Disk writes | New receipts go to the DB. **Older receipts with file references may already be lost.** **`storage/keys` app key is lost on every deploy unless `SMS2_APP_KEY` is set** (TOTP, SMTP, and Turnstile secrets). Backups and the log path are not durable (§5). |
| 6. `DB_*` / `DATABASE_URL` | `DATABASE_URL` is unused. `DB_*` is a per-variable fallback in four connectors (Core: 34 files; Payment: 50 files plus two copies), so one missing `SMS2_DB_*` or `PAYMENT_DB_*` value silently uses the unknown instance (§6). |
| 7. Baseline record | `CLAUDE.md` §2 and `00-baseline/SOURCE_BASELINE.md` updated: `4447a59 → 80dcc2b` |

## Safety

- **No merge, rebase, reset, or checkout.** `git merge-tree --write-tree` only writes git objects; worktree, index, and branch refs are unchanged.
- **Database.** Only `information_schema`, `SHOW CREATE TABLE`, and one `SELECT` on local `pms_core_db.role_permissions` were run. No writes. Production was not touched.
- **No secrets** in any file; environment variable **names** only.

## Open items (owner)

1. Approve the conflict resolutions C-1 to C-5 and start the merge task.
2. **D-4:** revoke the `payment.discount` grant on local dev? Production too, as a separate approved change?
3. **F-1:** read-only count of `payment_concerns` with a non-`db-receipt:` `receipt_path` in production (possible lost evidence).
4. **F-2:** set `SMS2_APP_KEY` as a secret variable in HostForge. Changing it later makes existing encrypted secrets unreadable, so set it once and keep it.
5. **Q-12:** confirm that all `SMS2_DB_*` and `PAYMENT_DB_*` variables are set and non-empty in HostForge.

## Addendum (2026-11-16): `SMS2_DB_*`, `sms2_db`, `crad_db` (findings only, no configuration changed)

Details are in MAIN_RECONCILIATION.md §6b.

- **`SMS2_DB_*`** is read by the Core connector (`config/database.php`). The frozen Student Portal connector also reads it, but that connector has **no callers on `main`**.
- **`sms2_db` on `main`:**
  - A last-resort default name in two connectors. It is reached only if every database-name variable is missing.
  - One historical migration set (`phase4b-catalog-foundation-*`) that must not be re-run after the retirement.
  - Two ignore rules and a UAT guard, which should be kept.
  - Documentation mentions.
- **`crad_db` on `main`:** no reference at all; only CSS class names remain. On the rebuild line, `cradDb()` is a stub that returns `null`, and `main` already removed it and its callers.
- **Retiring both databases** needs no code change for normal operation, as long as the `SMS2_DB_*` variables are set (owner check above).
