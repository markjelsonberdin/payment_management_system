# M0: Deployment Constraints

This document covers what the repository shows about deployment and what is still unknown about HostForge. Nothing here was verified on HostForge itself.

- **ACTUAL** means it was read from the repository at `87ba39a`.
- **UNKNOWN** means it is not in the repository, so it becomes a question for the owner.
- Facts the owner reported in earlier sessions are marked **REPORTED (unverified)**. They stay UNKNOWN until the owner confirms them again.

## What the repository shows (ACTUAL)

| Item | Evidence | What it means for splitting |
|---|---|---|
| One image for the whole SMS2 application | `Dockerfile`: `FROM php:8.4-apache-bookworm`, `COPY . /var/www/html/`, Apache on port 8000, `CMD ["apache2-foreground"]` | Payment, Core, and Student Portal ship as one container image. A separate service needs its own image, or a second entry point in the same image. |
| PHP versions differ | Image: PHP 8.4. CI regression step: `php:8.3-cli` (`validate-release-image.yml`). Local tests: PHP 8.2 (XAMPP). | Tests do not run on the production PHP version. |
| Health check has no dependencies | `health.php` and `welcome/health.php` return `{"status":"ok","service":"SMS2"}` with no DB and no session. The HostForge audit calls port 8000 and `/health.php` "the existing Hostforge runtime contract". | Each extracted service needs its own health endpoint. The current one cannot detect a broken database or dependency. |
| CI builds and inspects; it does not deploy | `.github/workflows/validate-release-image.yml`: two PayMongo regressions, `docker buildx build`, image size and layers, dependency checks, excluded-artifact scan. Triggers: two `codex/*` branches, PRs to `main`, manual. | No pipeline deploys a second service. Deployment is done by HostForge. |
| Secrets and dumps kept out of the image | `.dockerignore` excludes `.env`, keys, service-account JSON, and SQL dumps | Good base. Each service needs the same rules. |
| Configuration through environment variables | `config/database.php`: `SMS2_DB_*` (fallback `DB_*`, default database `sms2_db`, port 3307). `modules/payment/database/db_connect.php:12`: `PAYMENT_DB_*` (fallback `DB_DATABASE`, then `payment_db`). Others: `REGISTRAR_API_BASE_URL`, `REGISTRAR_API_TOKEN`, `GOOGLE_APPLICATION_CREDENTIALS`, `GOOGLE_CLOUD_PROJECT`, `PAYMENT_PRIVATE_RECEIPT_ROOT`, `PAYMENT_APP_ENV`, `PAYMENT_BULK_BILLING_ENABLED`, `PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED`, `PAYMENT_FEE_SETUP_TABS_ENABLED` | Two database connections already exist (Core and Payment). Per-service variables are possible, but whether HostForge can scope secrets per app is UNKNOWN. |
| A CLI worker exists, but no scheduler is defined | `modules/payment/dispatch-managed-billing-notifications.php` is CLI-only (`--limit`, `--run-id`). No crontab, supervisor, or scheduler file is in the repository. | Outbox delivery, retries, and reconciliation need a durable worker (CLAUDE.md §3). Nothing in the repository runs one. |
| Deployment speed is set by the provider | `docs/deployment/hostforge-deployment-and-cleanup-audit.md`: 24 min 29 s total; 14 min 22 s waiting for two image copies; 8 min 50 s transfer; provider cache, concurrency, and queue "unverified" | More services may mean more images to queue and copy. The cost per service is UNKNOWN. |
| Writable runtime paths | `Dockerfile` creates `storage/keys`, `storage/uploads`, `storage/backups`, `uploads/receipts` inside the image | Without persistent volumes, files written there are lost on redeploy (see Q-7). This is why receipts moved to the Payment DB on `main` (`6d054609`). |
| Target database version | CLAUDE.md §10: MariaDB 11.8.8, "subject to fresh production verification". Local: 10.4.32. | The production version is UNKNOWN. |

## REPORTED by the owner on 2026-11-03 (partly superseded on 2026-11-16)

These must be confirmed again; they are not in the repository.
- Production logins use the Core identity database; the older SMS2 database is kept as a rollback copy.
- The Payment database is live.
- The HostForge console is read-only, with no database-user or external-connection UI.
- The app has an empty release command and auto-deploy on push. The 2026-11-03 report also said "no volumes, no cron". On 2026-11-16 the owner marked scheduler, worker, and volume as **UNKNOWN** (see below), so that report is no longer relied on.

## Owner answers, 2026-11-16 (ACTUAL, verified by the owner from the HostForge dashboard)

These are recorded from the owner's answer. They are not in the repository. Hostnames, database names, and URLs are placeholders; real values are never copied into this repository.

| Item | Owner answer | Placeholder used in docs |
|---|---|---|
| Build | Dockerfile build, PHP 8.2, port 8000, health check `/health.php`, auto-deploy on push, restart policy "always" | — |
| Apps per repository | The "Root directory" setting supports monorepo apps, one per subdirectory | `<payment-app>`, `<service-app>` |
| Database servers | **Three separate MariaDB instances** with `*.internal` hosts: a general DB, a Payment DB, and an SMS2 DB | `<general-db-host>.internal`, `<payment-db-host>.internal`, `<sms2-db-host>.internal` |
| Configuration | Environment variables per app, with a secret flag and environment tags | — |

**Discrepancy to resolve (ACTUAL).** The dashboard shows PHP 8.2, but the repository `Dockerfile` uses `php:8.4-apache-bookworm` on this branch and on `origin/main` (`80dcc2b1`). With a Dockerfile build, the image normally decides the runtime, so it is not clear what the dashboard value controls. Until this is confirmed, CI and local tests (8.3 and 8.2) do not match production. This is Q-11 below.

## Production changes made by the owner, 2026-11-16 (ACTUAL, owner-reported from HostForge)

These are recorded from the owner's report. No real values (keys, hosts, names) are recorded here.

| # | Change | Details | Verification by the owner |
|---|---|---|---|
| P-1 | **F-2 done: `SMS2_APP_KEY` set** as a production secret variable | **New key.** No live data depended on the old container-generated key: there were no encrypted `system_settings` rows, and the only TOTP row was disabled and last changed 2026-09-21. Applied with "Apply config": **deployment #173**, same image `80dcc2b`, no rebuild. | Health check, HTTP, HTTPS, and the login page all OK |
| P-2 | **Stale `DB_*` and `DATABASE_URL` variables removed** (same deployment #173) | They are in the HostForge trash and can be restored. This removes the silent per-variable fallback risk from MAIN_RECONCILIATION.md §6, as long as all `SMS2_DB_*` and `PAYMENT_DB_*` values stay set. If one is ever missing, the code now falls back to its built-in default and fails, instead of reaching the unknown instance. | As P-1 |
| P-3 | **`DB_CONNECTION` and `DB_DRIVER` kept** | Kept until the code confirms they are unused. **Repo check (ACTUAL, 2026-11-16):** `git grep` finds **no reference** to `DB_CONNECTION` or `DB_DRIVER` anywhere in the merged tree (`06a19fb`, which contains `origin/main` `80dcc2b`), outside `vendor/`. The app does not read them. | — |
| P-4 | **`sms2_db` and `crad_db` stopped** | Exports are held by the owner, encrypted and outside the repository. The databases will be deleted after about one week. Code impact: none for normal operation (MAIN_RECONCILIATION.md §6b). Do not re-run the `phase4b-catalog-foundation-*` migration set (S-4). | — |

**Effects on F-2 and Q-12.**
- **F-2 is closed.** The app key no longer depends on container disk.
- **Side effect now active in production (ACTUAL, code on `80dcc2b`).** `includes/authentication.php` adds `mis_admin` to the MFA-required roles once `smsCryptoEnvKeyValid()` is true ("This starts once the key is set").
  - From deployment #173, every MIS Admin without an authenticator app or passkey is sent to MFA enrollment (`MFA_ENROLLMENT_REQUIRED`, `account/module-security.php`) on their next request.
  - They are not locked out, because enrollment pages stay reachable.
  - The owner reported that the only TOTP row is disabled, so every MIS Admin will have to enroll.
  - Other roles follow the `mfa_required_roles` setting as before.
- **Q-12 is partly closed.** The `DB_*` fallback variables are gone in production. The open part is which DB instance holds which database.
- **The key must not be changed later.** Rotating `SMS2_APP_KEY` makes every secret encrypted with it unreadable (TOTP, SMTP password, Turnstile secret). Any rotation needs a planned re-encryption.

## Questions for the owner (they decide when the first extraction can happen)

| # | Question | Status after 2026-11-16 | Why it matters |
|---|---|---|---|
| Q-1 | Which branch is the extraction baseline: `main` (`80dcc2b1`) or the rebuild branch? `main` has 36 commits that are not in `87ba39a` (BOUNDARY_VIOLATIONS.md, V-00). | **OPEN.** Nothing is merged until it is answered. | Boundary work on the wrong baseline is lost or conflicts. |
| Q-2 | Can HostForge run **more than one app or container** for this project? | **Likely yes.** "Root directory" supports apps per subdirectory. Adding a second app is **not yet confirmed**. | It decides whether a service can be deployed alone and whether the gateway is its own app. |
| Q-3 | Is there **one database server or several**? Can we create another database and a user with limited grants? | **Several: three MariaDB instances.** Whether we can create a database or a limited user ourselves is **UNKNOWN** (Q-3b). | A service's data needs its own user with limited grants, at least. |
| Q-4 | Is there **internal networking** between apps? | **Yes for databases** (`*.internal` hosts). App-to-app internal networking is **UNKNOWN** (Q-4b). | If apps must call each other over the public internet, TLS, service tokens, and rate limits are needed from day one. |
| Q-5 | Can **secrets be set per app**? | **Yes** (per-app variables with a secret flag and environment tags). | Least privilege per service is possible. |
| Q-6 | Is there a **scheduler or worker process**? | **UNKNOWN.** | Outbox delivery, notification dispatch, retries, and reconciliation need one. |
| Q-7 | Is `/data` (or any path) a **persistent volume**? | **UNKNOWN.** No code in this branch or on `origin/main` uses `/data`. | Uploaded files on local disk are lost on redeploy. |
| Q-8 | What is the **production MariaDB version**, and the global `sql_mode` and `time_zone`? | OPEN | Migrations target 11.8; tests run on 10.4. |
| Q-9 | Does each extra app add to the **deployment queue and image copy time**? | OPEN | It decides whether services share one image or need their own. |
| Q-10 | What do **logs and monitoring** look like per app? | OPEN | Each service needs health, logs, and correlation IDs before it is extracted. |
| Q-11 | Which PHP version actually runs in production, 8.2 (dashboard) or 8.4 (`Dockerfile`)? | **NEW**, OPEN | Tests must run on the production version. |
| Q-12 | Which of the three DB instances holds each current database (Core identity, Payment, SMS2 and legacy)? Is the "general DB" used by this app? | **NEW**, OPEN | It is needed for the data ownership map per instance, and for the `DB_*` fallback found in `config/database.php`. |
