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

## REPORTED (unverified) by the owner on 2026-11-03

These must be confirmed again; they are not in the repository.
- Production logins use `pms_core_db`. `sms2_db` is kept as a rollback copy.
- `payment_db` is live.
- The HostForge console is read-only, with no database-user or external-connection UI.
- The app has an empty release command, **no volumes, no cron**, and auto-deploy on push.

## Questions for the owner (they decide when the first extraction can happen)

| # | Question | Why it matters |
|---|---|---|
| Q-1 | Which branch is the extraction baseline: `main` (`80dcc2b1`) or the rebuild branch? `main` has 36 commits that are not in `87ba39a` (BOUNDARY_VIOLATIONS.md, V-00). | Boundary work on the wrong baseline is lost or conflicts. |
| Q-2 | Can HostForge run **more than one app or container** for this project? If yes, how many, and does each have its own domain or path? | This decides whether a service can be deployed at all, and whether the `/api/v1` gateway is a separate app or a route in the main app. |
| Q-3 | Is there **one database server or several**? Can we create another database and another database user with limited grants? | Separate data ownership needs at least separate users with grants per service. |
| Q-4 | Is there **internal networking** between apps (private hostnames), or must services call each other over the public internet? | Public calls need TLS, service tokens, and rate limits from day one. Latency also changes timeouts. |
| Q-5 | Can **secrets be set per app** (environment variables scoped to one service)? | Least privilege: Notification must not hold the PayMongo or Payment DB secrets. |
| Q-6 | Is there a **scheduler or worker process** (cron, background worker, release or post-deploy command)? | The outbox, notification dispatch, retries, and reconciliation need one. Without it, events depend on browser requests. |
| Q-7 | Are **persistent volumes** available now? | Files on local disk are lost on redeploy. |
| Q-8 | What is the **production MariaDB version** and the global `sql_mode` and `time_zone`? | Migrations target 11.8; tests run on 10.4. |
| Q-9 | Does each extra app add to the **deployment queue and image copy time** (about 23 min of the last deploy)? | It decides whether services share one image or need their own. |
| Q-10 | What do **logs and monitoring** look like per app (log retention, alerts, health-check failure actions)? | Each service needs health, logs, and correlation IDs before it is extracted (CLAUDE.md §3). |
