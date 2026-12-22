# Shared UI Port from `main` 80dcc2b1

| Field | Value |
|---|---|
| Date | 2026-11-14 |
| Authorization | Owner, Run D (2026-11-14), Option 1. Local only, no push. |
| Branch | `fee-setup/shared-ui-port`, from `fee-setup/fs-t3-academic-terms` |
| Source | `origin/main` at `80dcc2b1` (production tip, fetched 2026-11-14) |
| Method | **File-level copy with provenance**, reviewed before copying. Not a cherry-pick or merge: every cherry-pick of the source commits conflicted (simulated with `git merge-tree`), because `main`'s cleanup commits rewrote `includes/header.php` and `includes/scripts.php`. |

## Files copied unchanged

Each blob below is identical to `80dcc2b1` (checked with `git hash-object` against `git rev-parse 80dcc2b1:<path>`).

| File | Blob | Added on `main` in |
|---|---|---|
| `assets/css/sms-popup.css` | `dbb4aca10ee1aeb9d4aa513dbe5eea9d1e43f0ae` | `a4982b53`, later `e32b3ab8`, `e02478fc` |
| `assets/js/sms-popup.js` | `3bc3ea7eb312bac3182464933fd9e30b79fc1fcb` | `a4982b53`, later `7c41ccba`, `e32b3ab8`, `e02478fc` |
| `assets/css/pms-ui.css` | `62d2d82f11af0a12d4ee5531fa3a86a2499cf079` | `e32b3ab8`, later `e02478fc`, `daa40d11` |
| `assets/js/pms-ui.js` | `3b2d2cfd6d446fed455eab7cca51d73b6b11db08` | `e32b3ab8` |
| `includes/ui-components.php` | `a11b7b0349b40af49c2cc1fcfd736f90dc08c917` | `e32b3ab8` |
| `assets/css/app-redesign.css` | `af4f2178b8328f37e955bd8d14925c984181d066` | Branch copy equalled `4447a59`. The diff to `main` is exactly the hunks of `1dfe44c8` (dark form text) and `a4982b53` (title style, dark outline buttons) |

## Files edited by hand (shell lines only)

| File | Change | Result |
|---|---|---|
| `includes/header.php` | `app-redesign.css?v=4` → `?v=7`; added `sms-popup.css?v=3` and `pms-ui.css?v=4` after it, as on `main` | Differs from `main` elsewhere (main's cleanup commits are not ported) |
| `includes/scripts.php` | Added `sms-popup.js?v=4` and `pms-ui.js?v=1` before `sms-security-ui.js`, inside the same `$omitAppChromeJs` block as on `main` | Same |
| `includes/layout-start.php` | `$bodyClass` adds `pms-staff` for every role except `student` (from `daa40d11`) | Now identical to `main` (blob `b8b97c38…`) |

## Test

`tests/payment-shared-ui-port-regression.php` replaces `main`'s `tests/payment-popup-regression.php` for kit-only scope. It holds **7 assertions copied verbatim** from `main`'s test (lines 12–17 and 34–36):

1. Every page loads the pop-up script.
2. Every page loads the pop-up styles.
3. Pop-up text cannot add markup (no `innerHTML`).
4. A click outside cannot answer a confirmation (`backdrop: 'static'`).
5. Only success closes by itself by default.
6. App pages do not use the serif title font.
7. Every page title shares one style.

> **Count correction.** The Run D report said "9 pass, 10 fail" and called the 9 kit-level. The correct count on this branch is **11 of 21 pass, 10 fail**. The 11 passes are the 7 kit checks above plus 4 "does not claim PIN authentication / cash station / cluster / terminal" checks. Those 4 read `accounting-user-management.js` (an MIS page) and pass only because the words are absent there, so they are MIS-page checks and are listed below as not ported.

## Not ported: MIS-page assertions from `main`'s `payment-popup-regression.php`

**14 assertions** in `main`'s test check MIS page changes made in `a4982b53`. On this branch, 10 of them fail and 4 pass only by accident. None are ported.

| `main` test line | Assertion | File it reads | On this branch |
|---|---|---|---|
| 21 | No browser confirm dialogs remain | `accounting-user-management.js`, `payment-security-monitoring.js` | FAIL |
| 22 | Result banners became pop-ups | same | FAIL |
| 23 | Deactivation sends the chosen reason | `accounting-user-management.js` | FAIL |
| 24–26 | The pop-up does not claim PIN authentication / cash station / cluster / terminal controls (4 checks) | `accounting-user-management.js` | pass (words absent) |
| 29 | Security Settings results use pop-ups | `account/module-security.php` | FAIL |
| 30 | The message is escaped in the attribute | `account/module-security.php` | FAIL |
| 31 | PayMongo errors use a pop-up | `mis_admin/online-payment-integration.php` | FAIL |
| 32 | The empty red dashboard bar is gone | `payment-admin-dashboard.js` | FAIL |
| 40 | The security record uses the new layout | `mis_admin/security-monitoring.php` | FAIL |
| 41 | The security record has its own dark colors | `assets/css/mis/security-monitoring.css` | FAIL |
| 42 | The record marks masked addresses and invents no actor label | `payment-security-monitoring.js`, `security-monitoring.php` | FAIL |

**Why not ported:** these changes live in `a4982b53` ("Harden MIS Admin security and align its pages"). That commit mixes the page changes with security code: authentication, crypto, TOTP, CAPTCHA, the PayMongo webhook security service, OCR, personnel, and password history. Porting the pages safely means separating them from that security work, which is outside Fee Setup scope. They belong in a separate, owner-approved MIS UI task.

## Not ported: dark-mode fixes from `e32b3ab8`

Seen on this branch (and identically on the base branch before the port) on Payment History & Ledger in dark mode:

- Payment channel pills render as blank light pills.
- The ledger table does not fill the page; the right columns are cut.

`main` fixed both in `e32b3ab8` (`modules/payment/assets/css/accounting/payment-history.css` and the Payment History page). That commit also rebuilds the Collection Report and changes reporting services, so it is not ported here. These are pre-existing issues, not caused by this port.

## Verification (2026-11-14)

| Check | Result |
|---|---|
| `php -l` on every PHP file changed | PASS |
| `tests/payment-shared-ui-port-regression.php` | PASS (7 checks) |
| `tests/run-academic-term-tests.php` on `pms_payment_db_test` (10.4.32, production `sql_mode`) | PASS 3/3 |
| Dependency check | Every CSS token (`--sms-*`) used by `pms-ui.css` and `sms-popup.css` exists in `theme.css` and `app-redesign.css`; `--bs-font-monospace` comes from Bootstrap; `pms-ui.js` needs `window.smsPopup`, which loads first; `sms-popup.js` needs `window.bootstrap` and Tabler icons, both loaded on every page; `ui-components.php` has no includes. No page on this branch calls `smsPopup` or `pmsUi*` yet |
| Page loads (Run D): Fee Setup, Payment History & Ledger, Cashier Collection Portal, MIS Security Monitoring; light and dark | HTTP 200; all four new includes present; `pms-staff` body class present; 0 console errors. Dark: `btn-outline-primary` readable (dim before the port), `form-select` readable. Served locally with `php -S` against `sms2_core_test` and `payment_db_test` using a scratch-only test session; nothing from that setup is in the repository |
