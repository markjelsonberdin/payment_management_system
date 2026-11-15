# FS-T10: Legacy Fee Setup Editor Read-Only

| Field | Value |
|---|---|
| Date | 2026-11-15 |
| Authorization | Owner, autonomous batch (2026-11-14). Local only, no push. G0 stays NO-GO. |
| Branch | `fee-setup/fs-t5b-t10-batch` |

## Objective

Retire the legacy Fee Setup editor (FS-T1 section 9, OD-1 keep and freeze): remove Optional, Manual, Required, the free-text Academic Year, and the Legacy button; old endpoints read-only; legacy data frozen. The new tabs stay behind the feature flag.

## Files

| File | Change |
|---|---|
| `modules/payment/api/accounting/fee-setup.php` | Every POST is refused with `409 LEGACY_FEE_SETUP_READ_ONLY` right after the method check, before CSRF, permissions, or the service. GET reads unchanged. The old write handlers stay in the file (unreachable), so `FeeSetupService`'s own regression and the RBAC source checks are unchanged |
| `modules/payment/pages/accounting/fee-setup-configuration.php` | Rewritten as view-only: list, version history, archives, search, "View-only" label, and an "Open Fee Setup" link when the flag is on. Removed: Add Fee, Legacy Classification, the identity, version, legacy-list, classification, and confirm dialogs (with Optional/Manual, Required?, free-text AY). No write permission is passed to the script. Banners removed (pop-ups and an empty-state card instead) |
| `modules/payment/assets/js/fee-setup.js` | `readOnly` path: binds only search, version history, and archives, then stops; hides edit/archive/classify after every render; ignores any click except "view versions"; messages via `smsPopup.notify` |
| `CLAUDE.md` (worktree) | Section 14 "Known item" marked resolved |
| `tests/payment-fee-setup-legacy-readonly-regression.php` | New. 26 checks |
| `tests/payment-fee-setup-tabs-regression.php` | Legacy check updated to the read-only page |

## Decisions applied (from docs)

OD-1 (keep and freeze: legacy rows unchanged and visible); J4 and FS-T1 section 5.6 (no Optional, Manual, Required, free-text AY, Legacy button in any editor); CLAUDE.md section 14 (no banners); FS-T1 section 12 (new tabs behind the flag until FS-T10).

**Consequence to note:** the legacy editor is read-only whether or not the flag is on. With `PAYMENT_FEE_SETUP_TABS_ENABLED` off (the default), Fee Setup is view-only for everyone: fees can be changed only after the flag is turned on. That matches "legacy data frozen"; turning the flag on (or retiring it) is the owner's call.

## Results

| Test | Result |
|---|---|
| Legacy read-only regression (new) | **PASS 26**: 14 removed controls absent; read-only and no-permission bootstrap; list, versions, archives kept; "View-only" shown; no alert markup; new Fee Setup link; script stops before any editor binding; click guard; pop-ups; API refuses before CSRF and permissions; plain message; reads kept |
| HTTP (local `php -S`) | Legacy page 200 with "View-only"; `create_identity` with a valid CSRF token → **409** `LEGACY_FEE_SETUP_READ_ONLY`; `activate_version` without CSRF → **409** (refused first) |
| Browser, legacy page on dev `pms_payment_db` (read only) | **PASS 9**: View-only shown; 18 legacy rows listed; edit/archive/classify hidden; Add Fee and Legacy buttons gone; Open Fee Setup link; version history opens with actions hidden; archives open; 0 console errors; 0 alert elements |
| Dev legacy data before → after | `fees` 49 rows, checksum `94670280669` → same; `fee_versions` 2 rows, checksum `2762022741` → same |
| Suite `run-academic-term-tests.php` | **SUITE PASS 7/7** |
| Other regressions | Fee Setup tabs 39, role matrix 231, RBAC remediation 24, permission management 25, allocation integrity 24, webhook signature 5, shared UI port 7: PASS |

`tests/payment-fee-setup-backend-regression.php` was not run: it needs `FEE_SETUP_TEST_DSN` pointing at a separate `_test` database that is not set up here; it tests `FeeSetupService` directly, which this task does not change.

Screenshots (2, gitignored): `docs/payment-rebuild/04-ui/screenshots/fs-t10/`.

## Rollback

Revert the FS-T10 commit: the legacy editor and its API writes come back as before. No schema or data change.
