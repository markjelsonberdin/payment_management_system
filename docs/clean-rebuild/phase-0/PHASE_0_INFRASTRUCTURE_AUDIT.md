# PHASE 0 — HostForge Infrastructure Audit

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Audit Date:** 2026-12-21  
**Target Platform:** HostForge (`payment.bestlinkSms2portal.com` / Project `sms2-project`, Region/Timezone `Asia/Manila`).

---

## 1. HostForge Platform Capability Matrix (`Verified` vs. `Unknown`)

| Capability | HostForge Observed Reality | Classification | Architectural Impact on 10-Service Rebuild |
|---|---|---|---|
| **Container / Dockerfile Support (`Q-11`)** | Auto-detects `Dockerfile`; runs `FROM php:8.4-apache-bookworm` on port `8000` with `/health.php` health check | **Verified** | Full support for deploying independent PHP 8.4 service containers (`services/<name>/Dockerfile`). |
| **Multi-Service Container Quota (`Q-2`)** | **No hard limit on Applications** (`+ New application` & `+ Provision database` enabled); currently running `payment` (Prod) + `payment-staging` (Staging) | **Verified** | Supports deploying the API Gateway/Web BFF, Financial Core, independent extracted services, and dedicated Worker containers. |
| **Account Storage Quota** | `4.8 GB / 10 GB` used (`47.81%`) as of 2026-12-20 read-only audit | **Verified** | Adequate headroom for Staging + Phase 5–10 service containers, provided receipt blobs & backups are pruned/offloaded systematically. |
| **MariaDB Compatibility (`Q-12`)** | Managed MariaDB **`11.8.8-MariaDB-ubu2404`**; currently running `pms_core_db`, `payment_db` (Prod) and `pms_core_db_staging_test`, `pms_payment_db_staging_test` (Staging) | **Verified** | Full compatibility with `CHECK` constraints, generated columns, `innodb_snapshot_isolation = ON`, and all `43` triggers. |
| **Internal Service Networking** | Private internal hostnames (`mariadb-*.internal:3306` / custom ports) verified across apps in `sms2-project` | **Verified** | Enables private `/internal/v1` service-to-service HTTP calls inside HostForge without exposing internal ports publicly. *(Exact app-to-app internal DNS naming convention must be smoke-tested in Phase 1.)* |
| **Background Workers & Scheduler (`Q-6`)** | **No native Cron / Scheduler tab** in HostForge UI | **Verified Constraint** | Run `php scripts/outbox-worker.php --daemon --sleep=3` (and scheduled SLA/expiration sweeps) via dedicated lightweight HostForge Worker Apps (`Restart policy: always`). |
| **Message Broker (Redis / RabbitMQ)** | **Not provisioned; explicitly REJECTED by owner (2026-12-21)** to avoid unnecessary infrastructure complexity | **Verified — Owner Decision** | Use **MariaDB Transactional Outbox (`service_event_outbox`) + Append-Only Delivery Log (`service_event_delivery_log`) + PHP Worker containers** for all async event delivery, retries, and dead-letter handling. |
| **Database Binary Logging (`G0-16`)** | `@@log_bin = 0` (no PITR) | **Verified Constraint** | Mandatory pre-migration `mariadb-dump --single-transaction` backups + SHA-256 verification before any production DDL. |
| **SSL & Reverse Proxy** | Managed HTTPS termination on `payment.bestlinksms2portal.com` and `*.hostforgeplatforms.com` (`TRUSTED_PROXY_CIDRS` configured) | **Verified** | Automatic TLS at edge; ensure `TRUSTED_PROXY_CIDRS` is set on every public-facing Gateway container. |
| **Auto-Deploy Behavior** | Production app `payment` (`payment-2`, Deployment `#179`) has **Auto-Deploy ON** for branch `main` | **Verified Critical Guard** | Never merge to `main` until DB backups, migrations, and env vars are completed. |
| **Per-Container RAM/CPU Ceilings & Persistent Volumes** | Exact container memory/CPU limits and multi-container shared volume behavior are not surfaced in HostForge summary UI | **Unknown — Verify in Phase 1** | Measure peak memory of 10-container vs co-deployed topology in Staging before splitting beyond `Financial Core + 3 extracted services`. |
| **Centralized Log Aggregation & Alerting** | HostForge shows per-app deployment/runtime logs; retention window and external log drain support are unverified | **Unknown — Verify in Phase 1** | Emit structured JSON logs with `correlation_id` to `stderr` so HostForge captures them uniformly; persist critical delivery/security events in MariaDB. |

---

## 2. HostForge Feasibility Verdict (`Verified`)

**Verdict: FEASIBLE under ADR-001 Hybrid Microservices Deployment — with pragmatic container grouping.**

- HostForge cleanly supports Dockerized PHP 8.4 services, managed MariaDB 11.8.8 databases, private internal networking, and `Restart policy: always` worker containers.
- Because HostForge has a `10 GB` storage budget, no native Cron, and no separate message broker (per owner decision), running **10 separate logical services deployed as pragmatic container units** is the safest, leanest HostForge strategy:
  1. **Gateway + Web BFF container** (handles browser sessions, `/api/v1`, `/internal/v1`, static assets)
  2. **Financial Core container** (co-deployed `Billing & Assessment` + `Payment & Ledger`, honoring `D-3`/`R6` zero-distributed-transaction invariant)
  3. **Independent extracted containers** deployed incrementally: `services/notification`, `services/ocr-worker`, `services/fee-catalogue`, followed by `Collections/Cashier`, `Payment Gateway`, `Evidence/Concerns/Bank Recon`, `Identity`, `Reporting`, and `Audit/Operations` as each passes contract parity tests
  4. **Outbox Worker container** (`scripts/outbox-worker.php --daemon --sleep=3`) handling durable async delivery, retries, and periodic SLA/expiry sweeps without requiring Redis, RabbitMQ, or Cron.
