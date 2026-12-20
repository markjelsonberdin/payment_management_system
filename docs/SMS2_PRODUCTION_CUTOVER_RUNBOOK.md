# SMS2 Payment Management System — Production Cutover, Backup & Rollback Runbook

**Version:** 1.0  
**Source Branch:** `full-fcking-rebuild-deadline-before-january`  
**Target Branch / Environment:** `main` -> HostForge Production (`Asia/Manila`, MariaDB 11.8.x / 10.4.x compatible)  
**Last Updated:** 2026-12-20  
**Approval Gate:** **Do NOT execute any step in Section 3 or Section 4 against production until the repository owner grants explicit merge and deployment authorization.**

---

## 1. Pre-Cutover Readiness & HostForge `G0` Parity Checklist

Verify every read-only item below before scheduling the cutover maintenance window:

| Check ID | Verification Target | Command / Evidence | Expected State |
|---|---|---|---|
| **G0-01** | Git merge baseline | `git log --oneline origin/main..HEAD` | All Phase 1–6 commits present; working tree clean; zero debug/test-only files in release commit |
| **G0-08** | Production DB version, SQL mode & timezone | `SELECT VERSION(), @@sql_mode, @@time_zone, @@innodb_snapshot_isolation;` | MariaDB 10.4.32+ or 11.8.8+; `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION`; `+08:00` (`Asia/Manila`) |
| **G0-09** | Existing production tables & triggers | `SHOW FULL TABLES;` and `SHOW TRIGGERS;` on both `pms_core_db` and `pms_payment_db` | No conflicting table/trigger names; every `-preflight.sql` script returns zero blocking rows |
| **G0-16** | Binary logging status (`@@log_bin`) | `SELECT @@log_bin;` | Expected `0` on HostForge shared DB -> **mandatory full consistent logical backups required before any DDL** |
| **Q-2** | Multi-app hosting capacity (Phase 5 optional) | HostForge workspace quota check | Confirm whether `services/notification`, `services/ocr-worker`, and `services/fee-catalogue` deploy immediately as separate containers or remain routed in-process behind the Strangler Gateway |
| **Q-6** | Background worker / cron availability | HostForge scheduler / worker config | Confirm execution mechanism for `php scripts/outbox-worker.php --once` (1-minute cron or supervised `--daemon`) |
| **Q-11** | PHP runtime version | `php -v` in HostForge container | Confirm PHP 8.2+ with `pdo_mysql`, `mbstring`, `openssl`, `curl`, `json`, `intl` |
| **Q-12** | Database instance topology | HostForge env `DB_HOST`, `PAYMENT_DB_HOST` | Confirm exact hosts/schemas for `pms_core_db` and `pms_payment_db` |

---

## 2. Mandatory Pre-Migration Full Backups (`@@log_bin = 0`)

Because HostForge MariaDB runs without binary logs (`@@log_bin = 0`), point-in-time recovery is unavailable. **Both databases must be dumped cleanly with single-transaction consistency and verified before running any migration SQL.**

```bash
export TS=$(date +%Y%m%d_%H%M%S)
mkdir -p ./backups/${TS}

# 1. Backup Core DB (RBAC, Users, Audit Logs, Sessions)
mariadb-dump \
  --host="${DB_HOST}" --port="${DB_PORT:-3306}" --user="${DEPLOY_DB_USER}" --password \
  --single-transaction --routines --triggers --events --hex-blob \
  "${DB_NAME}" > "./backups/${TS}/pms_core_db_${TS}.sql"

# 2. Backup Payment DB (Financial Ledger, Billing, Fee Setup, School Sales, Concerns, Bank Recon)
mariadb-dump \
  --host="${PAYMENT_DB_HOST}" --port="${PAYMENT_DB_PORT:-3306}" --user="${DEPLOY_DB_USER}" --password \
  --single-transaction --routines --triggers --events --hex-blob \
  "${PAYMENT_DB_NAME}" > "./backups/${TS}/pms_payment_db_${TS}.sql"

# 3. Verify non-empty dumps and generate SHA-256 checksums
sha256sum "./backups/${TS}/pms_core_db_${TS}.sql" "./backups/${TS}/pms_payment_db_${TS}.sql" > "./backups/${TS}/SHA256SUMS.txt"
cat "./backups/${TS}/SHA256SUMS.txt"
```

Do not proceed if either dump is empty or exits non-zero.

---

## 3. Ordered Additive Database Migration Sequence

Run every migration using the **deploy/DDL database credential** (`D-4`), strictly in the order below. For every migration pack that includes `-preflight.sql`, `-migration.sql`, and `-validation.sql`, run them in that exact 3-step sequence and halt immediately if preflight or validation fails.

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

### Stage B — Payment Database (`pms_payment_db`)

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

Follow `database/migrations/d4-least-privilege-db-users-runbook.md` and execute `database/migrations/d4-least-privilege-db-users.sql` (with strong rotated passwords substituted for placeholders) so the web runtime connects with DML-only grants (`SELECT`, `INSERT`, `UPDATE`, `DELETE` — no `DROP`, `ALTER`, `TRIGGER`, or `GRANT OPTION`).

---

## 4. Application Deployment, Environment Configuration & Workers

1. **Merge & Deploy Release:**
   - Merge `full-fcking-rebuild-deadline-before-january` into `main` only after explicit owner approval.
   - Deploy `main` on HostForge.
2. **Required Environment Variables:**
   - `APP_ENV=production`
   - `PAYMENT_REGISTRAR_FRESHNESS_HOURS=24`
   - `PAYMENT_SERVICE_KEYS` — JSON key map issuing distinct HMAC-SHA256 secrets and scopes per external caller (`student-portal`, `registrar`, `enrollment`, `sms2-core`, and internal service adapters) as documented in `docs/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md`.
   - Existing PayMongo (`PAYMONGO_SECRET_KEY`, `PAYMONGO_WEBHOOK_SECRET`), Google Vision OCR, and SMTP mail variables remain configured via environment / service-owned config tables.
3. **Health Probes:**
   - **Liveness Probe (HostForge default):** `GET /health.php` — fast zero-DB HTTP `200`.
   - **Readiness Probe (post-deploy verification):** `GET /health.php?mode=ready` — verifies Core DB, Payment DB, `service_event_outbox` backlog health, and worker heartbeat freshness.
4. **Outbox Worker Activation (`S0-5`):**
   - Configure a 1-minute cron or background worker executing:
     ```bash
     php scripts/outbox-worker.php --once
     ```
     *(or supervised `php scripts/outbox-worker.php --daemon --sleep=3` if HostForge supports dedicated workers per `Q-6`).*
5. **Phase 5 Microservice Container Rollout (Optional / Post-Cutover Strangler Switch):**
   - `services/notification/`, `services/ocr-worker/`, and `services/fee-catalogue/` each ship with a standalone `Dockerfile`, `/health.php`, and contract-parity endpoints.
   - Until HostForge `Q-2`/`Q-6` multi-container routing is switched on, all routes run cleanly in-process behind `/api/v1` and `/internal/v1` with zero downtime. Switching a service out—or rolling it back—requires only a Strangler Gateway route toggle.

---

## 5. Post-Cutover Production Smoke Verification (6-Role Matrix)

Execute read-only / controlled smoke checks immediately after deployment:

1. **Health & Security:** `GET /health.php` -> `200`; `GET /health.php?mode=ready` -> `200`; direct HTTP request to `/services/notification/worker.php` or `/scripts/outbox-worker.php` -> `403 Forbidden`.
2. **MIS Admin (`mis_admin`):** Login succeeds; Personnel Management lists all 5 staff roles including `accounting_manager`; Permission Matrix loads with `billing.bulk.approve` protected for `accounting_manager`.
3. **Accounting Admin (`accounting_admin`):** Fee Setup v2 loads Academic Terms, Fee Catalogue, and Schedule Versions; Admin cannot approve Bulk Billing runs.
4. **Accounting Officer (`accounting_officer`):** Ready-to-Bill workspace loads; Payment Concern split workspace loads with Availability toggle (`Available`/`Busy`/`Offline`) and Manual Scan Only OCR; Bank Reconciliation workspace loads Statement Overview and row review modal.
5. **Accounting Manager (`accounting_manager`):** Financial Oversight dashboard loads Bulk Billing approval queue (OR-05), Billing Correction approval queue (OR-03), and Cashier Void approval queue (OR-04); Manager cannot self-create or process Officer runs.
6. **Cashier (`cashier`):** Walk-in Payment Collection, Cash-Only School Sales checkout, and Daily Cash Closing load with exact `₱` formatting (`SMS2MoneyFormat`) and `smsPopup` notifications.
7. **External REST Gateway (`/api/v1` & `/internal/v1`):**
   - Unsigned request to `/api/v1/notifications` -> `401 SERVICE_AUTH_REQUIRED`.
   - Valid HMAC-signed request with `notifications:read` -> `200 OK` (confirms `V-07` closure).
   - Valid HMAC-signed Student Portal request to `/api/v1/me/billing` with `X-Student-Ref` -> `200 OK`.

---

## 6. Rollback Procedure

### Scenario 1 — Application Defect Only (Schema Healthy)
1. Redeploy the previous `main` commit (`6b8cdf3b`) on HostForge.
2. Because all Phase 2–4 migrations are strictly **additive** (no dropped production columns or destructive table renames), the previous release continues reading existing tables safely while the issue is investigated.

### Scenario 2 — Full Schema & Application Rollback Required
1. Put the application in maintenance mode and stop `scripts/outbox-worker.php`.
2. Redeploy previous `main` commit (`6b8cdf3b`).
3. Either:
   - **Preferred (Cleanest under `@@log_bin = 0` when no post-cutover financial transactions occurred):** Restore the verified pre-cutover logical backups `./backups/${TS}/pms_core_db_${TS}.sql` and `./backups/${TS}/pms_payment_db_${TS}.sql`.
   - **Targeted Additive Rollback (if post-cutover traffic must be preserved):** Run each `-rollback.sql` script strictly in **reverse order** (`B-14` down to `B-01`, then `A-11` down to `A-01`), verifying zero orphaned triggers or foreign keys after each step.
4. Verify `GET /health.php?mode=ready` returns `200` and re-open application traffic.
