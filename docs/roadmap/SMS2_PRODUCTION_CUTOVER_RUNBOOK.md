# SMS2 Payment Management System — Production Cutover, Staging Preview, Backup & Rollback Runbook

**Version:** 2.0 (Updated with Verified Read-Only HostForge `G0` Platform Facts)  
**Source Branch:** `full-fcking-rebuild-deadline-before-january`  
**Target Branch / Environment:** `main` -> HostForge Production (`payment.bestlinkSms2portal.com` / Project `sms2-project`, `Asia/Manila`)  
**Last Updated:** 2026-12-20  
**Approval Gate:** **Do NOT merge to `main` (Auto-Deploy is ON) or execute Stage A–C against live `pms_core_db` / `payment_db` until backups pass and the repository owner grants explicit cutover authorization.**

---

## 1. Verified HostForge `G0` Platform & Parity Baseline (Read-Only Observed 2026-12-20)

| Check ID | HostForge Area | Verified Fact (Observed Read-Only) | Action / Cutover Impact |
|---|---|---|---|
| **Live App** | `payment` (`payment-2`) | Repo `markjelsonberdin/payment_management_system`, branch `main`, Deployment **`#179`** (`6b8cdf3`, `running`), Port `8000`, Health check `/health.php`, **Auto-deploy ON** | **Critical:** Merging into `main` triggers immediate Deployment `#180`. Complete full DB backups, migrations, and new app env vars **before** merging `main`. |
| **Q-2** | Multi-App Hosting Quota | **No limit on Applications** (`2` used: 1 active, 1 archived; `+ New application` & `+ Provision database` enabled). Account storage: `4.8 GB / 10 GB` (`47.81%`). | Supports both an isolated **Staging Preview App** (Section 2) and independent **Phase 5 extraction containers** (`services/notification`, `services/ocr-worker`, `services/fee-catalogue`). |
| **Q-6** | Background Worker / Cron | **No native Cron / Scheduler tab** in HostForge UI. | Run `scripts/outbox-worker.php --daemon --sleep=3` via a dedicated lightweight HostForge Worker App (`Restart policy: always`, same repo, custom Start command) enabled by `Q-2`. |
| **Q-11** | PHP / Dockerfile Runtime | Build system = **`dockerfile`** (auto-detected). Root `Dockerfile` and all 3 `services/*/Dockerfile` images consistently use **`FROM php:8.4-apache-bookworm`** on port `8000`. *(HostForge's `8.2` overview label is only the non-Dockerfile runtime preset.)* | Verified consistent across monolith and extraction packages. |
| **Q-12** | Database Instances | **Running (2):** `pms_core_db` (`mariadb-snbybduq.internal:38777`), **`payment_db`** (`mariadb-bfim0j6t.internal:32565`).<br>**Stopped Legacy (2):** `sms2_db`, `crad_db`. | **Critical DB Name Notice:** Live Payment DB is named **`payment_db`** (not `pms_payment_db`). See Section 4 Target-Database Guard Notice before running Stage B migrations. |
| **G0-08 / G0-09** | Live MariaDB Version, Triggers & Schema Parity | Exact MariaDB minor version is not shown in the HostForge UI list; must be checked via `SELECT VERSION(), @@sql_mode, @@time_zone, @@innodb_snapshot_isolation;` from the HostForge Terminal / DB client immediately prior to backup. | All rebuild migrations are verified on both MariaDB **11.8.8 (`snap=ON`)** and **10.4.32**. |
| **G0-16** | Binary Logging (`@@log_bin`) | Previously owner-verified `@@log_bin = 0` (`ALL PRIVILEGES` incl. `TRIGGER` on deploy user). | **No point-in-time recovery** -> full consistent `mariadb-dump` backups of BOTH `pms_core_db` and `payment_db` are mandatory before any DDL. |

### Observed App-Level vs Missing Cutover Environment Variables (`payment-2`)
- **Already present (33 keys):** `APP_BASE_URL`, `APP_ENV`, `GOOGLE_APPLICATION_CREDENTIALS`, `GOOGLE_CLOUD_PROJECT`, `PAYMENT_DB_*`, `PAYMENT_PRIVATE_RECEIPT_ROOT`, `PAYMENT_SCHOOL_SALES_SELLING_ENABLED`, `PAYMONGO_*` (live/test PK/SK/WHSEC), `SMS2_APP_KEY`, `SMS2_DB_*`, `SMS2_MAIL_*`, `SMS2_SMTP_*`, `SMS2_TURNSTILE_*`, `TRUSTED_PROXY_CIDRS`.
- **New keys required before cutover:**
  1. `PAYMENT_SERVICE_KEYS` — JSON HMAC-SHA256 client key map for `/api/v1` & `/internal/v1` (see `docs/api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md`).
  2. `PAYMENT_SCHOOL_SALES_VOID_ENABLED=true` — activates Cashier School Sale Void Maker-Checker queue on Manager dashboard after `cashier-sale-void-approval` migration passes.
  3. `PAYMENT_FEE_SETUP_TABS_ENABLED=true` — activates Fee Setup v2 Academic Terms / Catalogue / Schedule tabs.
  4. `PAYMENT_REGISTRAR_FRESHNESS_HOURS=24` — configurable Registrar freshness window (optional; defaults to `24`).
- **Workspace-level hygiene note (non-blocking):** Workspace `/environment-variables` still holds 23 legacy keys (`CRAD_DB_*`, `DATABASE_URL`, `DB_CONNECTION`, `DB_HOST`, old `PAYMONGO_SECRET_KEY`). Clean these up after cutover once verified unused by any other app.

---

## 2. HostForge Staging Preview Rehearsal (Zero Impact on `main` or Live Production)

Because `Q-2` confirms unlimited applications and `5.2 GB` free storage in `sms2-project`, rehearse the complete rebuild live on HostForge **before** touching `main` or production `payment_db`:

1. **Provision Isolated Staging Databases** (`/databases` -> `+ Provision database`):
   - `pms_core_db_staging_test` (MariaDB)
   - `pms_payment_db_staging_test` (MariaDB)
   *(Using `_test` suffix matches every existing dev/test migration guard cleanly without editing any SQL guard!)*
2. **Load Sanitized / Schema-Only Baseline into Staging DBs:**
   - Export schema-only (or sanitized copy) from live `pms_core_db` & `payment_db` into `pms_core_db_staging_test` & `pms_payment_db_staging_test`.
   - Execute **Stage A (`A-01`..`A-11`)** on `pms_core_db_staging_test` and **Stage B (`B-01`..`B-14`)** on `pms_payment_db_staging_test` in exact order (Section 4).
3. **Create Staging Preview App** (`sms2-project` -> `+ New application`):
   - Name: `payment-staging`
   - Repository: `markjelsonberdin/payment_management_system`
   - Branch: **`full-fcking-rebuild-deadline-before-january`** (NOT `main`)
   - Build system: `dockerfile`, Root directory: `.`, Port: `8000`, Health check: `/health.php`
   - Env vars: point `SMS2_DB_*` to `pms_core_db_staging_test`, `PAYMENT_DB_*` to `pms_payment_db_staging_test`, set `APP_ENV=staging`, `PAYMENT_SERVICE_KEYS=<staging-hmac-keys>`, `PAYMENT_SCHOOL_SALES_VOID_ENABLED=true`, `PAYMENT_FEE_SETUP_TABS_ENABLED=true`, `PAYMENT_SCHOOL_SALES_SELLING_ENABLED=true`, plus test PayMongo/SMTP keys.
4. **(Optional) Staging Outbox Worker App:**
   - Create `payment-staging-worker` pointing to the same repo/branch, Start command: `php scripts/outbox-worker.php --daemon --sleep=3`, Restart policy: `always`.
5. **Run Full 6-Role Live Browser UAT & `/api/v1` Smoke Tests** (Section 6) against `payment-staging`. Only after Staging passes 100% proceed to Section 3 (Production Cutover).

---

## 3. Mandatory Production Pre-Migration Full Backups (`@@log_bin = 0`)

Because HostForge MariaDB runs with `@@log_bin = 0`, point-in-time recovery is unavailable. **Both live databases (`pms_core_db` and `payment_db`) must be dumped cleanly with single-transaction consistency and verified before any DDL.**

```bash
export TS=$(date +%Y%m%d_%H%M%S)
mkdir -p ./backups/${TS}

# 1. Read-only G0-08/G0-09 verification on both live instances
mariadb --host="${SMS2_DB_HOST}" --port="${SMS2_DB_PORT}" --user="${DEPLOY_CORE_USER}" --password \
  "${SMS2_DB_DATABASE}" -e "SELECT DATABASE(), VERSION(), @@sql_mode, @@time_zone, @@log_bin;"

mariadb --host="${PAYMENT_DB_HOST}" --port="${PAYMENT_DB_PORT}" --user="${DEPLOY_PAY_USER}" --password \
  "${PAYMENT_DB_DATABASE}" -e "SELECT DATABASE(), VERSION(), @@sql_mode, @@time_zone, @@innodb_snapshot_isolation, @@log_bin;"

# 2. Full consistent backup of Core DB (pms_core_db)
mariadb-dump \
  --host="${SMS2_DB_HOST}" --port="${SMS2_DB_PORT}" --user="${DEPLOY_CORE_USER}" --password \
  --single-transaction --routines --triggers --events --hex-blob \
  "${SMS2_DB_DATABASE}" > "./backups/${TS}/pms_core_db_${TS}.sql"

# 3. Full consistent backup of Payment DB (payment_db)
mariadb-dump \
  --host="${PAYMENT_DB_HOST}" --port="${PAYMENT_DB_PORT}" --user="${DEPLOY_PAY_USER}" --password \
  --single-transaction --routines --triggers --events --hex-blob \
  "${PAYMENT_DB_DATABASE}" > "./backups/${TS}/payment_db_${TS}.sql"

# 4. Verify non-empty dumps and generate SHA-256 checksums
sha256sum "./backups/${TS}/pms_core_db_${TS}.sql" "./backups/${TS}/payment_db_${TS}.sql" > "./backups/${TS}/SHA256SUMS.txt"
cat "./backups/${TS}/SHA256SUMS.txt"
```

Do not proceed if either dump is empty or exits non-zero.

---

## 4. Ordered Additive Database Migration Sequence

> **Target-Database Guard Notice (`payment_db`):** As a built-in safety lock against accidental production execution, 10 Payment DB migration packs (`billing-schedule-snapshot`, `payment-allocation-selection`, `payment-posting-keys`, `ready-billing`, `ready-billing-or05`, `or03-ledger-credit`, `school-sales-inventory-closing`, `payment-concern-rebuild`, `bank-reconciliation-rebuild`, `s0-6-s0-5-decoupling`) currently allow only `pms_payment_db` and `*_test` database names.
> - On **HostForge Staging** (`pms_payment_db_staging_test`): all guards pass **as-is**.
> - On **HostForge Production (`payment_db`)**: explicitly add `'payment_db'` to those guard allow-lists **only** in the owner-approved production cutover step immediately after Section 3 backups are verified.

Run every migration using the **deploy/DDL database credential** (`D-4`), strictly in the order below. Halt immediately if any `-preflight.sql` or `-validation.sql` fails.

### Stage A — Core Database (`pms_core_db`)

| Order | Preflight | Migration | Validation | Purpose |
|---|---|---|---|---|
| **A-01** | `database/migrations/pms_core_password_history_preflight.sql` | `database/migrations/pms_core_password_history.sql` | `database/migrations/pms_core_password_history_validation.sql` | Password reuse protection (`pms_core_password_history`) |
| **A-02** | `database/migrations/pms_core_activity_logs_append_only_preflight.sql` | *(apply append-only triggers per preflight note if absent)* | `database/migrations/pms_core_activity_logs_append_only_validation.sql` | Immutable `activity_logs` audit protection |
| **A-03** | — | `modules/payment/database/migrations/payment_accounting_admin_role.sql` | — | Canonical `accounting_admin` role alignment |
| **A-04** | — | `modules/payment/database/migrations/payment_mis_admin_role_conversion.sql` | — | Canonical `mis_admin` technical boundary |
| **A-05** | — | `modules/payment/database/migrations/payment_accounting_manager_bulk_approval.sql` | — | Canonical `accounting_manager` role + OR-05 `billing.bulk.approve` |
| **A-06** | `database/preflight/fs-t5b-academic-term-manage-grant.sql` | `database/migrations/payment_academic_term_manage_grant.sql` | `database/migrations/payment_academic_term_manage_grant_validation.sql` | `academic_term.manage` grant (`accounting_admin`) |
| **A-07** | — | `database/migrations/payment_managed_billing_draft_revision_permission.sql` | — | Narrow Draft Billing revision grant (`accounting_officer`) |
| **A-08** | — | `database/migrations/payment_or03_billing_correction_permissions.sql` | — | OR-03 `billing.correction.*` maker-checker grants |
| **A-09** | — | `database/migrations/payment_concern_granular_permissions.sql` | — | Phase 3B 10 granular `payment_concern.*` + availability override grants |
| **A-10** | — | `database/migrations/payment_reconciliation_granular_permissions.sql` | — | Phase 3C `payment.reconciliation.*` explicit grants (`accounting_officer`) |
| **A-11** | `database/migrations/payment-retired-permission-grants-preflight.sql` | `database/migrations/payment-retired-permission-grants-migration.sql` | `database/migrations/payment-retired-permission-grants-validation.sql` | Retire obsolete legacy permission grants |

### Stage B — Payment Database (`payment_db` in Prod / `pms_payment_db_staging_test` in Staging)

All files below live under `modules/payment/database/migrations/`.

| Order | Migration Pack | Preflight / Migration / Validation | Purpose |
|---|---|---|---|
| **B-01** | `fee-setup-v2-terms` | `preflight` -> `migration` -> `validation` | Canonical Academic Years & Academic Terms (`FS-T3`) |
| **B-02** | `fee-setup-v2-catalog` | `preflight` -> `migration` -> `validation` | Fee Catalogue Groups, Schedule Versions & Breakdown Lines (`FS-T6`) |
| **B-03** | `billing-schedule-snapshot` | `preflight` -> `migration` -> `validation` | Immutable `billing_items` snapshot columns & update-denial triggers |
| **B-04** | `payment-posting-keys` | `preflight` -> `migration` -> `validation` | `S0-2` idempotent Ledger posting keys (`V-01` closure) |
| **B-05** | `payment-allocation-selection` | `preflight` -> `migration` -> `validation` | Explicit student/cashier allocation selection metadata |
| **B-06** | `ready-billing` | `preflight` -> `migration` -> `validation` | `FS-T13b` Ready-to-Bill intake & canonical assessment runs |
| **B-07** | `ready-billing-or05` | `preflight` -> `migration` -> `validation` | Phase 2C unified OR-05 Manager Bulk Billing approval lifecycle (`V-10` closure) |
| **B-08** | `managed-billing-draft-revision-migration.sql` & `accounting-manager-bulk-approval.sql` | `migration` only (idempotent additive) | Legacy read-only history table parity |
| **B-09** | `or03-billing-correction-workflow-migration.sql` then `or03-ledger-credit` | `or03-billing-correction-workflow-migration.sql`, then `or03-ledger-credit-{preflight,migration,validation}.sql` | Phase 2D OR-03 atomic compensating adjustments & `G-3` Student Credit Ledger (6 append-only triggers) |
| **B-10** | `cashier-sale-void-approval` | `migration` -> `validation` | OR-04 Cashier School Sale full-line void maker-checker + durable audit outbox |
| **B-11** | `school-sales-inventory-closing` | `preflight` -> `migration` -> `validation` | Phase 3A Cash-Only School Sales inventory ledger, physical return inspections & Daily Cash Closing (6 append-only triggers) |
| **B-12** | `payment-concern-rebuild` | `preflight` -> `migration` -> `validation` | Phase 3B Payment Concern 7 categories, staff availability, SLA pause/resume, duplicate HelloMoney flags (6 append-only triggers) |
| **B-13** | `bank-reconciliation-rebuild` | `preflight` -> `migration` -> `validation` | Phase 3C Bank Reconciliation `row_fingerprint` dedup, near-duplicate flags, 1-to-many `bank_statement_row_concerns`, exceptions & audit events (4 immutability triggers) |
| **B-14** | `s0-6-s0-5-decoupling` | `preflight` -> `migration` -> `validation` | Phase 4A service-owned config tables (`V-09`), durable `service_event_outbox`, delivery log & worker heartbeats (`V-08`, `V-12`) |

### Stage C — Least-Privilege Runtime DB User Split (`D-4`)

Follow `database/migrations/d4-least-privilege-db-users-runbook.md` and execute `database/migrations/d4-least-privilege-db-users.sql` (substituting strong rotated passwords and target DB `payment_db` / `pms_core_db`) so the web runtime connects with DML-only grants (`SELECT`, `INSERT`, `UPDATE`, `DELETE` — no `DROP`, `ALTER`, `TRIGGER`, or `GRANT OPTION`).

---

## 5. Production Application Deployment & Worker Activation

1. **Add Required Env Vars on HostForge `payment-2` FIRST** (Section 1: `PAYMENT_SERVICE_KEYS`, `PAYMENT_SCHOOL_SALES_VOID_ENABLED=true`, `PAYMENT_FEE_SETUP_TABS_ENABLED=true`, `PAYMENT_REGISTRAR_FRESHNESS_HOURS=24`, plus rotated `D-4` runtime DB user once Stage C completes).
2. **Merge `full-fcking-rebuild-deadline-before-january` into `main`** only after explicit owner approval -> HostForge Auto-Deploy builds Deployment `#180` automatically from root `Dockerfile` (`php:8.4-apache-bookworm`, port `8000`).
3. **Verify Health Probes:**
   - Liveness: `GET /health.php` -> `200 OK`
   - Readiness: `GET /health.php?mode=ready` -> `200 OK` (verifies `pms_core_db`, `payment_db`, outbox backlog, and worker heartbeats)
4. **Activate Outbox Worker (`Q-6`):**
   - Deploy dedicated HostForge app `payment-outbox-worker` in `sms2-project` using the same repo & `main` branch with `Start command: php scripts/outbox-worker.php --daemon --sleep=3` and `Restart policy: always`.
5. **Optional Phase 5 Microservice Container Rollout (Post-Cutover Strangler Switch):**
   - Deploy `services/notification/`, `services/ocr-worker/`, and `services/fee-catalogue/` as independent HostForge apps (`Root directory: services/<name>`, each ships with `Dockerfile` on `php:8.4-apache-bookworm` + `/health.php`). Rollback = route back in Strangler Gateway.

---

## 6. Post-Cutover Smoke Verification (6-Role Matrix + `/api/v1`)

1. **Health & `.htaccess` Security:** `GET /health.php` -> `200`; `GET /health.php?mode=ready` -> `200`; direct HTTP requests to `/services/notification/worker.php`, `/scripts/outbox-worker.php`, `/api/v1/controllers/StudentPortalRestController.php` -> `403 Forbidden`.
2. **MIS Admin (`mis_admin`):** Login succeeds; Personnel Management lists all 5 staff roles including `accounting_manager`; Permission Matrix protects `billing.bulk.approve` for `accounting_manager`.
3. **Accounting Admin (`accounting_admin`):** Fee Setup v2 tabs load; School Sales Catalog, Flexible Categories (`SS-BR-01`) & Inventory Movement Ledger (`SS-BR-06`) load; Admin cannot approve Bulk Billing.
4. **Accounting Officer (`accounting_officer`):** Ready-to-Bill workspace, Payment Concern Split Workspace (Availability toggle + Manual Scan Only OCR), Bank Reconciliation workspace, and Separated School Sales & Daily Cash Closing verification load cleanly.
5. **Accounting Manager (`accounting_manager`):** Financial Oversight dashboard loads all 4 queues: OR-05 Bulk Billing, OR-04 Cashier Voids, OR-03 Posted Billing Corrections, and SS-BR-11 Escalated Cash Discrepancies + Payment Concerns read-only view.
6. **Cashier (`cashier`):** Walk-in Payment Collection, Cash-Only School Sales POS, Void Request page, Daily Cash Closing, Damage Report & Physical Return Inspection load cleanly.
7. **External REST Gateway (`/api/v1` & `/internal/v1`):**
   - Unsigned `GET /api/v1/notifications` -> `401 SERVICE_AUTH_REQUIRED`.
   - HMAC-signed `GET /api/v1/notifications` (`notifications:read`) -> `200 OK` (`V-07` closed).
   - HMAC-signed `GET /api/v1/me/billing` (`student:self` + `X-Student-Ref`) -> `200 OK`.

---

## 7. Rollback Procedure

### Scenario 1 — Application Defect Only (Schema Healthy)
1. Redeploy Deployment `#179` (`6b8cdf3b`) directly from HostForge `Deployments` tab (or revert `main` to `6b8cdf3b`).
2. Because all Phase 2–4 migrations are strictly **additive**, Deployment `#179` continues operating safely while the defect is investigated.

### Scenario 2 — Full Schema & Application Rollback Required
1. Put the app in maintenance mode and stop `payment-outbox-worker`.
2. Roll back HostForge app to Deployment `#179` (`6b8cdf3b`).
3. Either:
   - **Preferred (Cleanest under `@@log_bin = 0` if no post-cutover financial postings occurred):** Restore `./backups/${TS}/pms_core_db_${TS}.sql` and `./backups/${TS}/payment_db_${TS}.sql`.
   - **Targeted Additive Rollback (if post-cutover transactions must be preserved):** Run each `-rollback.sql` strictly in **reverse order** (`B-14` down to `B-01`, then `A-11` down to `A-01`), verifying zero orphaned triggers/FKs.
4. Confirm `GET /health.php?mode=ready` -> `200 OK` and reopen traffic.
