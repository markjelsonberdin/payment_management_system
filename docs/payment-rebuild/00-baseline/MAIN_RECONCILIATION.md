# Main Reconciliation: Rebuild Line vs Production `main` (Q1-a)

| Field | Value |
|---|---|
| Date | 2026-11-16 |
| Decision | Q-1 Option A (owner, 2026-11-16): new baseline = `origin/main` **`80dcc2b`**, the commit HostForge deployment #172 runs (owner-verified). Merge only: never rebase, never force-push, nothing to `main`. |
| Common base | `4447a59` (= `rebuild/future-payment-system` tip, = merge-base with `main`) |
| Rebuild tips | `fee-setup/fs-t5b-t10-batch` `87ba39a`; `arch/m0-service-boundaries` `9ecf075` (docs only on top of `87ba39a`) |
| Method | Read-only. `git fetch` of `main`, `rebuild/future-payment-system`, and the two rebuild branches; `git log`, `git diff`, `git grep` on `origin/main`; `git merge-tree --write-tree` (writes objects only; no worktree, index, or ref change); `information_schema` reads on local dev. **No merge was made.** |

Labels: ACTUAL (verified here), PROPOSED (needs owner approval).

## 1. Commits in `4447a59..origin/main` (36, ACTUAL)

Categories: security, money (money behaviour), receipts, OCR, auth (auth and login), UI, docs, config (configuration, scope, or performance), merge.

| # | Commit | Date | Subject | Category | Files touched (count, main areas) |
|---|---|---|---|---|---|
| 1 | `379c3de` | 11-02 | Remove non-Payment code from the Payment system | config (scope) | 68: `modules/student-portal/pages` (23 research pages), `includes` (18), `assets` (13), login, account. −17,807 lines |
| 2 | `5cfd667` | 11-02 | Remove other departments from the Payment system | config (scope) | 30: `includes`, `modules/user-management`, `config`, `account`. −5,451 |
| 3 | `5c7b9fe` | 11-02 | Restore the student admission links | UI | 3: `login`, `welcome` |
| 4 | `c7aeb20` | 11-02 | Cut per-page database round trips and enable OPcache | config (performance) | 13: `Dockerfile`, `config/session.php`, `includes`, MIS APIs, `PaymentPermissionManagementService.php` |
| 5 | `c76ecdd` | 11-02 | Merge page load fix into the Payment-only cleanup | merge | same as #4 |
| 6 | `bcf0420` | 11-02 | Move Student Portal and Super Admin out of the Payment system | config (scope), auth | 55: `modules/user-management`, `includes`, student-portal pages, `config/config.php`, `database/install.php`, `RegistrarStudentClient.php`. −8,851 |
| 7 | `bed6402` | 11-02 | Harden Payment security and PHP 8.4 compatibility | security (touches money paths) | 30: `Dockerfile`, `config/session.php`, `create-qr-payment.php`, `import-bank-statement.php`, `BankReconciliationService.php`, cashier collection page, SOA, concern portal, `db_connect.php` |
| 8 | `a8138a0` | 11-02 | Add centralized user database and MIS Admin security pages | auth, config (DB) | 24: adds `database/pms_core_schema.sql`, `pms_core_first_admin.example.sql`; `includes`, `login` |
| 9 | `a139377` | 11-02 | Remove Password Requests and System Settings from MIS Admin | auth, UI | 10 |
| 10 | `d4ffdee` | 11-02 | Close production security gaps without changing who can sign in | security (touches money paths) | 35: the same payment files as #7, plus `RegistrarStudentClient.php` and `login` |
| 11 | `f8389d0` | 11-02 | Harden login, sessions, MFA, and password recovery | auth, security | 21: `config/database.php`, `config/session.php`, `login`, PayMongo `channels.php`/`status.php`, MIS APIs |
| 12 | `8210b25` | 11-03 | Set the minimum password length to 8 to 12 characters | auth | 4 |
| 13 | `e513fba` | 11-03 | Correct lockout defaults in the PMS schema | auth, config (DB) | 1: `pms_core_schema.sql` |
| 14 | `4400147` | 11-03 | Limit passwords to 8 to 12 characters | auth | 4 |
| 15 | `83e92d0` | 11-03 | Merge login hardening and restore student financial pages | merge | 60 |
| 16 | `c2cbde0` | 11-03 | Give MIS Admin a full view of staff activity and behavior | security (audit), config (DB) | 32: adds `database/pms_core_audit_append_only.sql`; 12 MIS APIs |
| 17 | `64b7d80` | 11-03 | Move staff behavior review into Security Monitoring and mask IP addresses | security, UI | 25 |
| 18 | `b7f70c6` | 11-03 | Keep the top bar on one line on phones and tablets | UI | 3 |
| 19 | `cfbf4c4` | 11-03 | (same subject as #18) | UI | 3 |
| 20 | `fc981cd` | 11-03 | Adopt the email host into the PMS core settings | config (DB seed) | 2: `pms_core_schema.sql` |
| 21 | `ffcba6c` | 11-03 | Read email settings from server variables | config | 4: `includes/mail.php`, `.env.example` |
| 22 | `ec364ba` | 11-03 | Merge production into the MIS branch | merge | none vs first parent |
| 23 | `4b80790` | 11-03 | Run the email settings test without a database | docs/tests | 1 |
| 24 | `1dfe44c` | 11-03 | Remove success banners and fix form text in dark mode | UI | 5 |
| 25 | `c2a1386` | 11-03 | Make the Payment system independent of Super Admin | auth, config | 43: **deletes `database/install.php`**, `seed_accounts.php`, `perm_overrides.json`; `PaymentPersonnelService.php`; docs |
| 26 | `ad8aa5a` | 11-03 | Use one form and one table for all accounts | UI, auth | 8 |
| 27 | `6d05460` | 11-03 | Store receipts in the Payment database | **receipts** | 12: adds `add_payment_receipt_files.sql` (+ rollback); `PrivateReceiptStorageService.php`, `ReceiptOcrProcessor.php`, `view-receipt.php`, `ocr-scan-concern.php` |
| 28 | `e7bdb7a` | 11-03 | Fix OCR scans failing on the monthly usage rule | OCR | 2: `OcrUsageGuardService.php` |
| 29 | `986c648` | 11-03 | Require at least 8 characters and block reused passwords | auth | 13: adds `password_history` to `pms_core_schema.sql` |
| 30 | `a4982b5` | 11-03 | Harden MIS Admin security and align its pages | security, UI | 43 |
| 31 | `7c41ccb` | 11-03 | Protect PayMongo keys with a password and merge the MIS Admin sidebar | security (money credentials) | 6: `paymongo-credential.php`, online-payment page |
| 32 | `e32b3ab` | 11-03 | Rebuild the Collection Report and add a shared UI kit | money (reporting, read-only), UI | 24: `AccountingReportingService.php`, `AccountingReportingPageService.php`, payment-history page; adds `pms-ui` |
| 33 | `e02478f` | 11-03 | Trim the Collection Report and give Accounting pages one header card | UI | 14: includes `fee-setup-configuration.php` |
| 34 | `daa40d1` | 11-03 | Give every staff portal the MIS Admin card motion | UI | 4 |
| 35 | `9a41932` | 11-03 | Remove Discount and Scholarship | **money** | 21: deletes `ScholarshipDiscountService.php`, `fetch_unpaid_billing.php`, discount page/JS/CSS; removes `payment.discount` from roles and the core schema seed |
| 36 | `80dcc2b` | 11-03 | Show the same data on Payment History and the Collection Report | money (reporting, read-only) | 8: `PaymentHistoryService.php`, `AccountingReportingService.php`, `export-history.php` |

### Money-behaviour changes in `main` that the rebuild line does not have (ACTUAL)

- **Webhook environment check tightened (#7/#10).** The webhook's internal-payment check changed from `!empty(env) && env !== payload` to `(string) env !== payload`, and the failed-payment lookup now filters on `gateway_environment`. Result: a payment with no recorded environment can no longer be confirmed by any webhook.
- **Discount and Scholarship removed (#35).** Billing `discount_amount` stays in the schema and is only displayed when non-zero.
- **Reporting (#32, #36).** Collection Report and Payment History now read the same data (read-only change).
- **Online reference numbers (#7).** These use `random_int` instead of `rand`.

## 2. Files changed on both lines (ACTUAL)

253 paths changed on `main`; 200 on the rebuild line (`4447a59..9ecf075`); **16 overlap**:

| File | `main` | Rebuild | Merge result |
|---|---|---|---|
| `.gitignore` | M | M | **conflict** |
| `database/install.php` | **D** | M (FS-T5b grant seed) | **conflict (modify/delete)** |
| `includes/authentication.php` | M | M (FS-T5b grant) | **conflict** |
| `includes/scripts.php` | M | M (shared UI port) | **conflict** |
| `modules/payment/pages/accounting/fee-setup-configuration.php` | M (header card) | M (FS-T10 read-only rewrite) | **conflict** |
| `config/config.php` | M | M (feature flag, menu swap) | auto-merged; review |
| `includes/header.php`, `includes/layout-start.php`, `includes/nav-icons.php` | M | M | auto-merged; review |
| `modules/payment/index.php` | M | M | auto-merged; review |
| `assets/css/app-redesign.css`, `assets/css/pms-ui.css`, `assets/css/sms-popup.css`, `assets/js/pms-ui.js`, `assets/js/sms-popup.js`, `includes/ui-components.php` | A/M | A/M (shared UI port copied from `main`) | clean (same content) |

## 3. Merge dry-run (`git merge-tree --write-tree`, ACTUAL)

**a) `fee-setup/fs-t5b-t10-batch` into `rebuild/future-payment-system` (checklist B-5).**
- `rebuild/future-payment-system` (`4447a59`) is an ancestor of `87ba39a`.
- The result tree equals `87ba39a`'s tree (`06079c1c…`), so there are **no conflicts**.
- It can be a fast-forward, or a `--no-ff` merge commit if a merge record is wanted.

**b) `origin/main` into that result (`87ba39a`). Five conflicts.**
- The same five conflicts appear for `9ecf075` (the M0 docs add none).
- Merged tree with conflict markers: `746175ae…`.

| # | File | Conflict | Resolution (PROPOSED) |
|---|---|---|---|
| C-1 | `.gitignore` | Both added a line at the same place: rebuild `/docs/payment-rebuild/04-ui/screenshots/`, main `/config/local.php` | Keep **both** lines |
| C-2 | `includes/scripts.php` | Rebuild added `sms-popup.js` and `pms-ui.js`; main added the same two lines plus `sms-confirm.js` and the student-portal body class, and removed the research polling block | Take **main's** version. It already contains the rebuild's two lines. |
| C-3 | `includes/authentication.php` (role bundles, around line 1819) | `accounting_officer`: rebuild keeps `payment.discount`, main removed it (#35). `accounting_admin`: rebuild adds `academic_term.manage` (FS-T5b), main does not have it. | **accounting_officer = main's line** (no `payment.discount`). **accounting_admin = main's line + `academic_term.manage`.** `main`'s `payment-discount-removal-regression.php` will check this. |
| C-4 | `modules/payment/pages/accounting/fee-setup-configuration.php` | Rebuild rewrote the page as view-only (FS-T10); main changed the header: `pms-ui` class, RBAC badge, `<h1>`, breadcrumb "Fee Setup Configuration" | Keep the **rebuild's view-only page**, then re-apply main's four header changes. Re-run `payment-fee-setup-legacy-readonly-regression.php` and main's UI regressions. |
| C-5 | `database/install.php` | Modify/delete: main deleted the installer (#25; main's `payment-user-bootstrap-security-regression.php` requires it to stay deleted); the rebuild added the `academic_term.manage` seed to it | **Accept the deletion.** Move the seed into `database/pms_core_schema.sql` (main's new-database seed, `role_permissions` INSERT at line 205). Keep the FS-T5b migration files for existing databases. Update `tests/payment-fee-setup-tabs-regression.php:45`, which still reads `database/install.php`. |

**Other merge work (PROPOSED, same merge task).**
- **Auto-merged files to review by hand.** `config/config.php` (the merged file keeps `paymentFeeSetupTabsEnabled()` and swaps the slug `accounting/fee-setup-configuration`, which still exists on main with the title "Fee Setup Configuration"), `includes/header.php`, `includes/nav-icons.php`, and `modules/payment/index.php`.
- **Broken doc link.** `main` deleted `docs/deployment/hostforge-deployment-and-cleanup-audit.md`, which the M0 docs cite as evidence. After the merge, cite it at its last commit (`4447a59`).
- **Test runs.** After the merge, run the full suite (`run-academic-term-tests.php`), the FS-T10 and FS-T10c regressions, and every new `main` test (`payment-discount-removal-`, `payment-receipt-database-storage-`, `payment-login-hardening-`, `payment-security-*`, `payment-collection-report-`, `payment-user-bootstrap-security-regression.php`, and others).

## 4. Database changes in `main` missing from the local dev databases (ACTUAL)

Compared with `information_schema` on local `pms_core_db` and `pms_payment_db` (read-only).

| # | Database | Change in `main` | Local dev state | After the merge (PROPOSED; backup first, preflight, validation, rollback per CLAUDE.md §10) |
|---|---|---|---|---|
| D-1 | Payment | `payment_receipt_files` (`add_payment_receipt_files.sql`, #27) | **Already present.** `pms_payment_db` has identical columns and keys (`SHOW CREATE TABLE` compared); `pms_payment_db_test` has the table (built from the same schema) | Nothing |
| D-2 | Core | `password_history` table (#29), defined only inside the full `database/pms_core_schema.sql`; there is **no standalone migration** | **Missing** in `pms_core_db` | Write a migration set (preflight, `CREATE TABLE`, validation, rollback) taken from `pms_core_schema.sql:115–121`, and apply it on local `pms_core_db` |
| D-3 | Core | Append-only triggers `trg_activity_logs_no_update` and `trg_activity_logs_no_delete` (`database/pms_core_audit_append_only.sql`, #16) | **Missing** (0 triggers in `pms_core_db`) | Apply the file after a backup. They block later `UPDATE`/`DELETE` on `activity_logs`, so any local test that cleans that table must be checked first. |
| D-4 | Core (data) | `payment.discount` removed from the seed (#35) | Local `role_permissions` still has `accounting_officer / payment.discount = 1` (and `cashier = 0`). `main` has no revoke migration, and `main`'s own `payment_accounting_officer_grants.sql:9` still grants it. | Owner decision: revoke on local dev (data change), and decide whether production needs the same revoke. Production is not touched in this task. |
| D-5 | Core | Column defaults (lockout, #13) and email-host settings (#20) | Column **names** match in all 12 tables; **defaults and seed rows were not compared** | Compare `SHOW CREATE TABLE` and `system_settings` rows in the merge task |
| D-6 | Core (seed) | `academic_term.manage` for `accounting_admin` | Present locally (FS-T5b grant, applied 2026-11-14) | Add it to `pms_core_schema.sql` (C-5) |

## 5. Files written to local disk in `main` (Q-7: assume no persistent volume)

Everything a container writes to its own disk is lost on the next deploy unless a persistent volume exists (Q-7 is UNKNOWN). Found by `git grep` on `origin/main`, excluding `vendor`, `tests`, `docs`, and `scratch`.

| # | Code path | What is written | Lost on deploy? | Risk |
|---|---|---|---|---|
| F-1 | `modules/payment/includes/ocr/PrivateReceiptStorageService.php:73–80` (`store`) | Student-uploaded payment receipts | **No for new uploads.** All four callers pass a PDO (`ocr-scan-concern.php:41`, `view-receipt.php:44`, `OcrTechnicalStatusService.php:84`, `student-concern-portal.php:59`), so new receipts go to `payment_receipt_files` (`db-receipt:` references). The disk branch (`move_uploaded_file`, line 78) runs only without a PDO, and no production caller does that. | **FINANCIAL EVIDENCE: receipts uploaded before `6d05460`** have `private-receipt:` or legacy `uploads/receipts/` references (`resolve()`, lines 95–112). If a deploy happened since they were uploaded, those files are already gone, and the concern still points at them. **Owner check (read-only, production):** count `payment_concerns` rows whose `receipt_path` is not empty and does not start with `db-receipt:`. |
| F-2 | `includes/crypto.php:55–73` (`smsCryptoAppKey`) | When `SMS2_APP_KEY` is not set: a generated 32-byte key in `storage/keys` | **Yes.** A new key is generated after each deploy. | **SECURITY-CRITICAL.** The key encrypts TOTP secrets and pending secrets (`includes/totp.php:206–314`), `smtp_password` and `turnstile_secret_key` (`smsEncryptedSettingKeys()`, `security.php:246–282`), and the passkey user handle (`passkey.php:319`). After a deploy they cannot be decrypted: MFA codes fail, SMTP and Turnstile secrets are lost. Setting `SMS2_APP_KEY` as a secret variable removes this (REPORTED earlier: not yet set). Not financial evidence. |
| F-3 | `includes/backup.php:14–18, 89` (CLI `database/backup-encrypted.php`) | SQL dump and encrypted backup in `storage/backups` | **Yes.** | Backups contain financial data. Stored only in the container, they are lost on deploy and are not a real backup. CLI-only; the HostForge console has no shell (REPORTED), so it is probably unused in production. |
| F-4 | `config/config.php:28–38` (`sms2_secure_log_error`) | Error log at the hard-coded Windows path `C:\xampp\sms2_logs\error.log` (plus `error_log` to stderr) | **Yes.** On Linux this creates a relative folder named `C:\xampp\sms2_logs` | Low. stderr still reaches HostForge logs. The path should come from configuration. |
| F-5 | `modules/payment/includes/SimpleXlsxWriter.php:41–56` | Temporary XLSX files (`tempnam`) during exports | Temporary by design | None |
| F-6 | `Dockerfile` | Creates `storage/keys`, `storage/uploads`, `storage/backups`, `uploads/receipts` in the image | Yes, if anything writes there | Covered by F-1 to F-3 |

PHP session files (default save path) were not analysed. If they are on local disk, everyone is logged out on each deploy (not a data-loss issue).

## 6. `DB_*` and `DATABASE_URL` (Q-12, ACTUAL on `origin/main`)

- **`DATABASE_URL`** is not used anywhere in the code.
- **`DB_*` is only a fallback, decided one variable at a time** (`sms2_env()` and `getenv()` treat an empty value as missing):

| Connector | Reads | Used by | Tables it reaches |
|---|---|---|---|
| Core: `config/database.php:13–25` (`getDatabaseConnection()` / `db()`) | `SMS2_DB_*`, else `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` (default database name `sms2_db`) | 34 files: login, `includes/authentication.php`, `security.php`, `totp.php`, `passkey.php`, `audit.php`, `backup.php`, MIS Admin pages and APIs, PayMongo `channels.php`/`status.php`/`test-connection.php`, OCR status, `PaymentRateLimiter.php`, `RegistrarStudentClient.php`, `print-receipt.php`, collection report, fee policy | Core identity tables: `users`, `roles`, `role_permissions`, `activity_logs`, `login_throttles`, `password_resets`, `password_reset_requests`, `password_history`, `security_otps`, `user_authenticators`, `user_passkeys`, `system_settings`, `payment_rate_limits` |
| Payment: `modules/payment/database/db_connect.php:10–14` | `PAYMENT_DB_*`, else `DB_*` (default `payment_db`) | 50 files (every Payment service) | All Payment tables (`DATA_OWNERSHIP_MATRIX.csv`) |
| Payment (second copy): `includes/notifications.php:34–38` | same as above | Core notifications | `payment_notifications` |
| Payment (third copy): `modules/payment/api/mis_admin/overview.php:56–62` | same as above | MIS overview | Payment DB metadata |

**Risk.** The fallback is decided per variable. If one `SMS2_DB_*` or `PAYMENT_DB_*` value is missing or empty in HostForge, that single value silently comes from `DB_*`, which points at an instance outside the workspace list (owner-verified). The app could connect with mixed host, user, and password, or to the wrong database.

**PROPOSED.**
1. The owner confirms in HostForge that all five `SMS2_DB_*` and all five `PAYMENT_DB_*` variables are set and non-empty. Do not share the values.
2. A later code task removes the `DB_*` fallback: fail closed with a clear startup error.
3. The three copied Payment connectors are merged into one.

### 6b. `SMS2_DB_*` readers, and references to `sms2_db` and `crad_db` (addendum 2026-11-16, findings only)

**Owner intent (recorded, not acted on).** Retire `sms2_db` and `crad_db`. Payment uses `pms_core_db`, through `SMS2_DB_*`, for core data. No configuration was changed in this task.

**`SMS2_DB_*` readers on `origin/main` (ACTUAL).**

| Reader | Variables | Fallback | Tables reached |
|---|---|---|---|
| `config/database.php:13–28` (the Core connector, used by the 34 files in §6) | `SMS2_DB_HOST`, `_PORT`, `_DATABASE`, `_USER`, `_PASS`, `_CHARSET` (also `SMS2_DB_NAME` for the name) | `DB_*`, then defaults. **Default database name: `sms2_db`.** | The Core identity tables listed in §6 |
| `modules/student-portal/config/config.php:11–15` (`getStudentPortalDatabaseConnection()` / `studentPortalDb()`) | `STUDENT_PORTAL_DB_*`, falling back to `SMS2_DB_HOST`, `_USER`, `_PASS`, `_CHARSET` | **Database name does not fall back to `SMS2_DB_DATABASE`: default `sms2_db`** | None. **The connector has no callers on `main`** (only its own definition), so it is dead code in the FROZEN module. |

**References to `sms2_db` on `origin/main` (ACTUAL).**

| # | Location | What | Live at runtime? | Effect of retiring `sms2_db` |
|---|---|---|---|---|
| S-1 | `config/database.php:19` | Last-resort default database name of the Core connector | Only if `SMS2_DB_DATABASE`, `DB_DATABASE`, and `SMS2_DB_NAME` are all unset or empty | With `SMS2_DB_DATABASE` set to the core database (owner-stated), none. If that variable were ever missing, the app would try `DB_DATABASE` (unknown instance, §6) and then `sms2_db`. PROPOSED (later code task): no default; fail closed. |
| S-2 | `modules/student-portal/config/config.php:12` | Default `STUDENT_PORTAL_DB_NAME` | No (connector unused) | None today. Removed with the frozen module. |
| S-3 | `config/local.example.php:14` | Example `DB_NAME` for a developer's `config/local.php` | Only on machines that copy it | Change the example to the core database name in a later docs task |
| S-4 | `modules/payment/database/migrations/phase4b-catalog-foundation-{preflight,validation,rollback}.sql` | Historical migration that checks and changes `sms2_db.activity_logs` (rollback has `USE sms2_db;` at line 42) | Only if someone runs it | **Must not be re-run** after the retirement. Mark it historical in a docs task. Its rollback would fail or touch the wrong database. |
| S-5 | `.gitignore:14`, `.dockerignore:28` | Exclude `/database/migrations/sms2_db.sql` dumps | No | Keep: they stop an old dump from being committed or shipped |
| S-6 | `docs/qa/uat-database-guard-lib.php:12`, `tests/uat-database-guard-regression.php:15,38,46` | UAT guard that **refuses** to run against `sms2_db` | Test-time only | Keep: it is a safety guard |
| S-7 | `database/README.txt:4,8`, `database/pms_core_schema.sql:4`, `modules/payment/PAYMENT_PORTAL_IMPLEMENTATION.md:105`, `docs/qa/start-local-uat.ps1:74–76` | Documentation and local UAT script (`SMS2_DB_DATABASE=sms2_core_test`) | No | Docs mention only. The README already describes the new core schema. Update `PAYMENT_PORTAL_IMPLEMENTATION.md:105` later. |

**References to `crad_db` (ACTUAL).**
- **`origin/main`:** **none.** There is no `crad_db`, no `CRAD_DB_*`, and no `cradDb()`. Only CRAD **CSS class names** remain (`assets/css/layout.css:322–426`, `app-redesign.css:106`, `responsive.css`), plus one empty comment heading in `config/config.php:196` and one selector in `assets/js/sidebar.js:33`. None of these touch a database.
- **Rebuild line (`4447a59` base):** `config/local.example.php:20` (`CRAD_DB_NAME`), and `cradDb()` in `includes/notifications.php:17–22`. That function is a **stub that returns `null`**, so it never connects. Its callers are `navbar.php`, `sidebar.php`, `notifications/view.php`, and six research pages in `modules/student-portal`. **All of these are deleted or rewritten on `main`** (§1, #1 and #2), so the merge removes them.

**Conclusion (ACTUAL).**
- **No runtime code on `origin/main` connects to `crad_db`.**
- The only runtime path that can reach `sms2_db` is the Core connector's **last-resort default** (S-1), and only when every database-name variable is missing.
- Retiring both databases needs no code change for normal operation. It does need:
  - the `SMS2_DB_*` variables confirmed in HostForge (§6);
  - S-4 marked as historical.

## 7. Baseline record

`CLAUDE.md` §2 and `00-baseline/SOURCE_BASELINE.md` now record the baseline change `4447a59 → 80dcc2b` (owner-approved 2026-11-16; reason: it matches production deployment #172).

## Next step (PROPOSED, needs approval)

A merge task on a new branch from `9ecf075`:
1. Merge `origin/main` with `--no-ff`, never rebase.
2. Resolve C-1 to C-5 as proposed.
3. Run the full test suites.
4. Write migrations D-2 and D-3 and apply them locally after a backup.
5. Decide D-4.
6. Push only the merge branch; nothing goes to `main`.
