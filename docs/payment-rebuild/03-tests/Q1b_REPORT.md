# Q1-b: Merge the Production Baseline into the Rebuild Line (Report)

| Field | Value |
|---|---|
| Date | 2026-11-16 |
| Authorization | Owner approvals 2026-11-16: C-1..C-5 with conditions (C-2 proof, C-4 main changes listed first, C-5 DEV SETUP ONLY), D-4 local revoke |
| Branch | `merge/baseline-80dcc2b`, created from `origin/arch/m0-service-boundaries` |
| Merge | `886ec7f` = `git merge --no-ff origin/main`; parents `bfe3a5a` (rebuild line) and `80dcc2b` (production deployment #172) |
| Follow-up commits | `3b55ded` (Core migration sets), this report |
| Not touched | `rebuild/future-payment-system` (still `4447a59`), `main`, production, `payment_db`. No rebase, no force-push, no PR. |

**Base note.** The task named `83f0889`. When the branch was created, `origin/arch/m0-service-boundaries` was at `bfe3a5a`: the Q1-a addendum, which is a docs-only commit directly on `83f0889`. The branch was taken from `bfe3a5a`, so the §6b findings are included. Code is identical to `83f0889`.

## Conflict resolutions (as approved)

### C-1 `.gitignore`: both lines kept

Resolved file vs our side (`bfe3a5a`):

```diff
 # FS-T5a mockup screenshots: kept on disk for review, not committed (about 4 MB)
 /docs/payment-rebuild/04-ui/screenshots/
+
+# Machine-specific settings
+/config/local.php
```

### C-2 `includes/scripts.php`: main's version; our lines kept (proof)

- The resolved file is **identical to `origin/main`** (`git diff origin/main -- includes/scripts.php` is empty).
- Our two lines are present at lines 20–21.
- Resolved file vs our side:

```diff
 <script src="<?= BASE_URL ?>/assets/js/app.js"></script>
+<?php if (strpos($_SERVER['REQUEST_URI'] ?? '', '/student-portal/') !== false): ?>
+<script>document.body.classList.add('student-portal');</script>
+<?php endif; ?>
+<script src="<?= BASE_URL ?>/assets/js/sms-confirm.js"></script>
 <script src="<?= BASE_URL ?>/assets/js/sms-popup.js?v=4"></script>     <- ours, kept
 <script src="<?= BASE_URL ?>/assets/js/pms-ui.js?v=1"></script>        <- ours, kept
 <script src="<?= BASE_URL ?>/assets/js/sms-security-ui.js?v=5"></script>
...
-(research progress live-polling block, 35 lines; removed by main 379c3de)
```

`assets/js/sms-confirm.js` exists in the merged tree.

### C-3 `includes/authentication.php`: role bundles

Resolved lines 1819–1820:
- `accounting_officer` is **main's line exactly**: `payment.discount` removed (count 0).
- `accounting_admin` is **main's line plus `academic_term.manage`**, inserted after `fee.activate`: `[..., 'fee.activate','academic_term.manage', ...]`.

The rest of the file equals `main`, plus our auto-merged FS-T5b parts: the explicit-grant entry and the `academic_term` prefix in `userCanAccessModule`.

### C-4 `modules/payment/pages/accounting/fee-setup-configuration.php`

**`main`'s changes to this page, listed first.**
- Exactly **one** commit touched it: `e02478f` ("Trim the Collection Report and give Accounting pages one header card").
- The diff from `4447a59` to `80dcc2b` is 4 insertions and 3 deletions, all in the header:
  1. Breadcrumb `Fee Setup` → `Fee Setup Configuration`.
  2. Container class `+ pms-ui`.
  3. New badge `RBAC scoped: fee.view · Fee catalog`.
  4. `<h2>` "Fee Configuration" → `<h1>` "Fee Setup Configuration".
- **No bugfix or behaviour change** was found. `main` also did not change `fee-setup.js`, `api/accounting/fee-setup.php`, `FeeSetupService.php`, or `fee-setup.css`.

**Resolution.** Our FS-T10 view-only page, plus all four changes. Resolved vs our side:

```diff
-    ['label' => 'Fee Setup', 'url' => null],
+    ['label' => 'Fee Setup Configuration', 'url' => null],
-<div class="container-fluid py-4 fee-setup payment-page" id="feeSetupApp"
+<div class="container-fluid py-4 fee-setup payment-page pms-ui" id="feeSetupApp"
-            <h2 class="payment-page-title"><i class="ti ti-receipt me-2" aria-hidden="true"></i>Fee Configuration <span class="payment-status is-muted ms-1"><i class="ti ti-eye" aria-hidden="true"></i>View-only</span></h2>
+            <?php /* Q1-b merge: main's header card (e02478f: badge, h1, title) + FS-T10 view-only pill and lede. */ ?>
+            <span class="pms-head__badge"><i class="ti ti-shield-lock" aria-hidden="true"></i>RBAC scoped: fee.view · Fee catalog</span>
+            <h1 class="payment-page-title">Fee Setup Configuration <span class="payment-status is-muted ms-1"><i class="ti ti-eye" aria-hidden="true"></i>View-only</span></h1>
             <p class="payment-page-lede">Earlier fee setup, kept as history. It can no longer be changed...</p>   (ours, kept)
```

### C-5 `database/install.php`: deletion accepted; seed moved

- **Deletion.** `git rm database/install.php`, which is `main`'s deletion (`c2a1386`). `main`'s `payment-user-bootstrap-security-regression.php` requires it to stay deleted (PASS).
- **Seed moved to `database/pms_core_schema.sql`.** It now follows the `role_permissions` seed and is marked **DEV SETUP ONLY**:

```diff
+-- DEV SETUP ONLY (Q1-b merge, owner-approved 2026-11-16): FS-T5b explicit grant so a freshly
+-- created development core database can use the Academic Terms tab. ... PRODUCTION: this grant is NOT
+-- applied by this file; it is the Core owner's change (checklist A-9), applied with
+-- database/migrations/payment_academic_term_manage_grant.sql and its preflight, validation, and rollback files.
+INSERT INTO `role_permissions` (`role_key`, `module_key`, `granted`) VALUES
+('accounting_admin', 'academic_term.manage', 1);
```

- **Test update.** `tests/payment-fee-setup-tabs-regression.php:45` used to read the deleted `install.php`. It now checks the seed and the DEV SETUP ONLY marker in `pms_core_schema.sql`. The check count is unchanged (39). This is the only test edit, and it is required by the deletion.

### Auto-merged files reviewed

| File | Result |
|---|---|
| `config/config.php` | `paymentFeeSetupTabsEnabled()` and the menu swap are kept; slug `accounting/fee-setup-configuration` still exists, titled "Fee Setup Configuration" |
| `includes/header.php` | `main`'s pinned Tabler icons with SRI and research CSS removal, plus our `sms-popup.css` and `pms-ui.css` links |
| `includes/nav-icons.php` | Our `accounting/fee-setup` icon kept; `main` removed the old-module icons |
| `modules/payment/index.php` | Both Fee Setup cards kept |
| `includes/layout-start.php` | Lint clean |

Every changed PHP file passes `php -l`. No conflict markers remain.

## Local dev database (never `payment_db` or production)

**Backup first.** `D:\Payment-Rebuild-Lab\backups\pms_core_db-pre-Q1b-20261116-155621.sql`: `mysqldump --single-transaction --routines --triggers`, 12 tables.

| Step | Files | Result |
|---|---|---|
| 3a. `password_history` | `database/migrations/pms_core_password_history{_preflight,,_validation,_rollback}.sql` (DDL copied unchanged from `pms_core_schema.sql`) | Preflight: Core DB, `users` present, no Payment tables, table absent. Migration OK, and a re-run is a no-op. **Validation 5/5 PASS.** |
| 3a. Append-only triggers | Preflight, validation, and rollback written under `database/migrations/pms_core_activity_logs_append_only_*.sql`; migration = **`main`'s `database/pms_core_audit_append_only.sql`, used as is**. Doc: `pms_core_q1b_alignment.md` | Preflight: no existing triggers, 30 log rows. Migration OK. **Validation 4/4 PASS.** Behaviour, in a rolled-back transaction: `UPDATE` refused (45000) **PASS**, `DELETE` refused (45000) **PASS**, `INSERT` allowed **PASS**, log rows and checksum unchanged after rollback **PASS**. |
| 3b. D-4 revoke `payment.discount` | `UPDATE role_permissions SET granted = 0 WHERE module_key = 'payment.discount' AND granted = 1` (one transaction, production `sql_mode`, `+08:00`) | 1 row (`accounting_officer`, 1 → 0). `cashier` was already 0. Remaining granted rows: 0. The row is kept, so the revocation stays on record; it was not deleted. |

Session settings: production `sql_mode` and `time_zone '+08:00'` on every session. GLOBAL settings were not changed.

## Tests (all on the merged tree; DB tests on `pms_payment_db_test`, production `sql_mode`, `+08:00`)

| Suite | Result |
|---|---|
| Academic-term suite `run-academic-term-tests.php` | **SUITE PASS 7/7**: service 165, lock order 8/8, concurrency PASS (truly parallel 30/30, 30/30), API 60, Fee Catalogue 47, Fee Schedule 50, Copy Schedule 22 |
| Fee Setup backend, 3 runs | **PASS 55 / 55 / 55**; seed unchanged (idempotent) |
| Legacy Fee Setup view-only | PASS 26 |
| Fee Setup tabs (RBAC, flag, UI) | PASS 39 |
| Role matrix | PASS 226 (`main`'s updated test; it was 231 on the rebuild line before `main` removed the discount checks) |
| RBAC enforcement remediation | PASS 24 |
| Permission management | PASS 25 |
| Allocation integrity | PASS 24 |
| PayMongo webhook signature | PASS 5 |
| PayMongo hardening (MIS-5A) | PASS 78 |
| Receipts in the database | PASS 27 |
| Password history (reuse block) | PASS 37 |
| Login hardening | PASS 47 |
| Shared UI port | PASS 7 |
| Pop-up kit | PASS 21 |
| Discount removal (`main`) | PASS 15 (confirms C-3) |
| User bootstrap security (`main`) | PASS 12 (confirms C-5) |

**No FAIL.** No fixes were made beyond the merge resolutions above.

## Open items

- **Production.** Not touched. Production still needs:
  - the Core owner to apply `password_history`, the triggers, and the `academic_term.manage` grant (A-9);
  - a decision on the `payment.discount` revoke there;
  - each with approval and a MariaDB 11.8 check.
- **Next merge step.** `fee-setup/fs-t5b-t10-batch` → `rebuild/future-payment-system` (B-5) was not done in this task. The branch was not moved, as instructed.
- **Still open from Q1-a.**
  - F-1: count of lost legacy receipts.
  - F-2: `SMS2_APP_KEY`.
  - Q-12: complete the `SMS2_DB_*` and `PAYMENT_DB_*` values.
  - Q-6 and Q-7: worker and volume.
