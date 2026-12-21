# PHASE 0 — Repository Audit

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Audit Date:** 2026-12-21  
**Audit Scope:** Read-only repository structure, Git provenance, module inventory, runtime dependencies, test harness, and deployment configuration.  
**Owner Decisions Applied:** Branch `full-fcking-rebuild-deadline-before-january` (Option B), ADR-001 10-service architecture + Edge Gateway, Canonical Business Rules Baseline, existing SMS2 institutional color palette with zero top inline banners (`smsPopup` only), MariaDB Transactional Outbox + PHP Worker (no Redis/RabbitMQ).

---

## 1. Git & Repository State (`Verified`)

| Attribute | Verified Value | Status |
|---|---|---|
| **Official Remote** | `https://github.com/markjelsonberdin/payment_management_system` (`origin`) | **Verified** |
| **Local Workspace** | `c:\xampp\htdocs\SMS2_system` (Windows PowerShell 5.1) | **Verified** |
| **Active Rebuild Branch** | `full-fcking-rebuild-deadline-before-january` @ `fcbbbabe` | **Verified** |
| **Production Branch (`main`)** | `origin/main` @ `6b8cdf3b` (HostForge Deployment `#179`, **Auto-Deploy ON**, untouched) | **Verified** |
| **Untracked Local Files** | 6 local QA helper files under `docs/qa/` (must remain uncommitted) | **Verified** |
| **Staging Preview Target** | HostForge `payment-staging` (`https://payment-staging-payment-bestlinksms2portal-com.hostforgeplatforms.com`) synced to `fcbbbabe` | **Verified** |

---

## 2. Top-Level Repository Structure (`Verified`)

| Directory | Purpose & Scope | Rebuild Classification |
|---|---|---|
| `api/v1/` | Versioned external REST Strangler Gateway (`5` PHP files: `index.php` + 4 separated controllers under `api/v1/controllers/`) | **In Scope — Edge Gateway** |
| `internal/v1/` | Internal service-to-service REST contract adapters (`2` PHP files: `index.php` + `InternalContractsRestController.php`) | **In Scope — Inter-Service Contracts** |
| `services/` | 3 container-ready low-risk extraction packages (`fee-catalogue/`, `notification/`, `ocr-worker/`, `10` PHP files, each with `Dockerfile` + `/health.php`) | **In Scope — Microservices Extraction** |
| `modules/payment/` | Core Payment Management module (`30` pages, `49` portal APIs, `115` service/repository classes, `118` SQL migration files) | **In Scope — Core PMS Rebuild Target** |
| `modules/student-portal/` | Legacy Student Portal views & APIs (**FROZEN**; direct `payments` writes already routed through `InProcessPaymentLedger`) | **Frozen External Consumer (Retire post-`/api/v1` cutover)** |
| `modules/user-management/` | Legacy non-payment user management module | **Out of Scope (`Q-13` Open Decision)** |
| `login/`, `account/`, `dashboard/`, `welcome/` | Institutional authentication, MFA/Passkey security settings, post-login dispatcher, landing page | **In Scope — Identity & Web Shell** |
| `includes/` | Shared authentication, RBAC (`authentication.php`), security headers (`security.php`), layout shell (`header.php`, `sidebar.php`), UI helpers (`ui-components.php`) | **In Scope — Identity & Shared UI Kit** |
| `config/` | Application config (`config.php`), Core PDO connection (`database.php`), session policy (`session.php`) | **In Scope — Platform Config** |
| `database/` | Core identity schema (`pms_core_schema.sql`), append-only audit SQL, `27` Core RBAC/security migrations, `D-4` DB user split scripts | **In Scope — Identity & Audit DB** |
| `assets/` | Local vendor assets (`bootstrap` 5.3.3, `chartjs` 4.4.3, `fontawesome`, `fonts`/Inter), shared SMS2 CSS/JS (`theme.css`, `app-redesign.css`, `pms-ui.css`, `sms-popup.css`, `pms-master-design-system.css`) | **In Scope — Existing Frontend Stack** |
| `scripts/` | CLI workers & staging tools (`outbox-worker.php`, `bootstrap-staging-db.php`; web-blocked via `.htaccess`) | **In Scope — Async Workers & Ops** |
| `tests/` | `123` automated PHP regression, RBAC, security, concurrency, and MariaDB migration test suites | **In Scope — Verification Harness** |
| `docs/` | Organized English specs (`docs/roadmap/`, `docs/specs/`, `docs/api/`, `docs/or03/`, `docs/payment-rebuild/`, `docs/clean-rebuild/phase-0/`) | **In Scope — Documentation** |
| `vendor/` | Tracked Composer vendor directory (no runtime network download needed in HostForge Docker builds) | **Verified Dependency** |
| `storage/`, `uploads/`, `secure-config/` | Runtime private receipts, backups, keys (must remain outside public web access) | **In Scope — Private Storage** |

---

## 3. Runtime & Dependency Inventory (`Verified`)

- **Composer (`composer.json`):**
  - PHP requirement: `>=8.1`
  - Required extensions: `ext-pdo`, `ext-pdo_mysql`, `ext-mbstring`, `ext-json`, `ext-openssl`, `ext-fileinfo`
  - External package: `google/cloud-vision: 1.0`
- **Container Build (`Dockerfile`):**
  - Base image: `php:8.4-apache-bookworm` listening on port `8000`
  - Compiled extensions: `pdo_mysql`, `zip`, `opcache`, `bcmath` (plus base `mbstring`, `curl`, `openssl`, `json`, `fileinfo`)
  - Note: `ext-calendar` is NOT compiled into the Docker image (which caused the historical `cal_days_in_month()` 500 bug fixed in `AccountingReportingPeriod.php` at `6f447944`).
  - Security ini: `display_errors=Off`, `expose_php=Off`, `upload_max_filesize=5M`, `post_max_size=8M`, `headers` & `rewrite` Apache modules enabled.
- **Web Access Hardening (`.htaccess`):**
  - Blocks direct web access to `services/`, `scripts/`, `api/v1/controllers/`, `internal/v1/controllers/`, `.env`, `storage/`, `secure-config/`.

---

## 4. Existing Test Coverage Inventory (`Verified`)

- Total automated test scripts in `tests/`: **`123` PHP files**.
- Latest consolidated verification baseline on this branch:
  - **MariaDB 11.8.8 (`innodb_snapshot_isolation = ON`):** `35/35` core/rebuild suites PASS (`2,599+` assertions).
  - **MariaDB 10.4.32 cross-version compatibility:** `8/8` rebuild migration/service suites PASS (`382/382` assertions).
  - **Active security suites:** `22/22` PASS.
  - **Static architecture gates:** `payment-s02e-v01-closed-regression.php` (`V-01` ledger write gate) and `payment-s03-v10-billing-closed-regression.php` (`V-10` billing writer gate) permanently prevent boundary regression.

---

## 5. Key Repository Findings & Open Items

1. **Dual-Era Code Coexistence (`Verified`):** Legacy monolith pages and newly rebuilt Phase 1–7 domain services coexist in `modules/payment/`. Clean Rebuild Phase 1+ must establish clean per-service directories so legacy shims do not bleed into new services.
2. **Frozen & Out-of-Scope Modules (`Requires User Approval`):** `modules/student-portal/` remains frozen until the external Student Portal group completes `/api/v1/me/*` integration. Legacy non-payment items (`modules/user-management/`, research/thesis notices) remain governed by Open Decision **`Q-13`**.
3. **Zero External Broker Dependencies (`Verified`):** No Redis, RabbitMQ, or Node.js build pipeline is required at runtime; `node_modules/` in local workspace is non-production dev tooling and excluded from Docker runtime execution.
