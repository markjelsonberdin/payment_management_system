# PHASE 1 (`P1-04`) — HostForge Staging Verification & Platform Findings

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Verification Date:** 2026-12-21  
**Target Environment:** HostForge Staging (`payment-staging` in `sms2-project` — Production `payment` / `payment-2`, `pms_core_db`, and `payment_db` strictly untouched).

---

## 1. Live Staging Health Verification (`Verified`)

- **`GET https://payment-staging-payment-bestlinksms2portal-com.hostforgeplatforms.com/health.php`**
  - HTTP Status: `200 OK`
  - Payload: `{"status":"ok","service":"SMS2","mode":"liveness"}`
- **`GET https://payment-staging-payment-bestlinksms2portal-com.hostforgeplatforms.com/health.php?mode=ready`**
  - HTTP Status: `200 OK`
  - Verified Dependencies:
    - `core_db`: `up` (`1 ms`) — `mariadb-9shwaua5.internal:3306` (`hf_db_9shwaua5`)
    - `payment_db`: `up` (`11 ms`) — `mariadb-rdnqykst.internal:38054` (`hf_db_rdnqykst`)
    - `settings_split`: `"split_active"`
    - `outbox`: `pending: 0, claimed: 0, failed: 0, dead_letter: 0, delivered: 0, oldest_pending_seconds: 0`
- **Active Staging Deployment:** `#13` (`running`, `healthy`, `0` restarts) on branch `full-fcking-rebuild-deadline-before-january` commit `46fa9e38` (Phase 2 Identity Service).

---

## 2. Verified HostForge Infrastructure Capabilities & Constraints

| Capability | Verified HostForge Reality | Architectural Impact for Phases 2–13 |
|---|---|---|
| **Application & Deployment Slots** | `no limit on this plan` (`3` apps, `262` deployments used, zero extra billing). | Supports deploying standalone ADR-001 microservices (`services/identity`, `services/notification`, `services/fee-catalogue`, `services/ocr-worker`). |
| **Dockerfile Auto-Detection** | Repo analyzer detects all standalone service Dockerfiles with custom `Dockerfile path`, `Root directory`, `Build context`, `Port`, `Health check path`, and `Start command`. | Every extracted microservice deploys directly from this monorepo without splitting Git repositories. |
| **Docker Compose Support** | Platform deploys **single-service applications** and explicitly ignores `docker-compose.yml`. | `docker-compose.yml` remains our local development/testing orchestrator; HostForge deploys each service as its own Application. |
| **Dedicated Background Worker Type** | No dedicated "Workers" app type in HostForge UI. | Run `scripts/outbox-worker.php --daemon --sleep=3 --sweep-interval=60` via a slim Dockerfile Application with custom `Start command` (zero Redis/RabbitMQ). |
| **Internal Networking (`*.internal`)** | Managed MariaDB instances expose private `*.internal` hostnames (e.g., `mariadb-9shwaua5.internal`, `mariadb-rdnqykst.internal`). Application containers do **not** expose `*.internal` app-to-app hostnames in the UI. | Inter-service HTTP calls on HostForge use each service's HTTPS endpoint authenticated by mandatory **`S0-7` HMAC-SHA256 (`PAYMENT_SERVICE_KEYS`)** over TLS. |
| **Account Storage Quota (`CRITICAL`)** | **`7.4 GB of 10 GB` (`74.09%`, `2.6 GB` remaining)** across `262` deployments, `1` archived `payment` app, and `2` stopped MariaDB instances (`sms2_db`, `crad_db`). | Keep microservice Docker images ultra-slim (`php:8.4-apache-bookworm` + minimal copied files only) and audit/prune legacy unused apps/stopped DBs before deploying all 10 production containers. |
| **Staging `PAYMENT_SERVICE_KEYS`** | Generated 48-char Staging-only HMAC key (`staging-gw-2026a`) and stored as a masked Secret on BOTH `payment-staging` and `payment-staging-identity`. | **Verified Live:** Standalone `payment-staging-identity` deployed (`#1`, `running`/`healthy`) at `https://payment-staging-identity-payment-bestlinksms2porta.hostforgeplatforms.com`. |

---

## 3. Live Standalone Microservice Deployment Proof (`payment-staging-identity` — Verified 2026-12-21)

- **Deployment:** `#1` (`running` / `healthy`, `services/identity/Dockerfile`, commit `1ec4ec4e`, zero production impact).
- **`GET /health.php` → HTTP `200`:** `{"status":"ok","service":"sms2-identity-service","mode":"liveness"}`
- **`GET /health.php?mode=ready` → HTTP `200`:** `{"status":"ready","service":"sms2-identity-service","mode":"readiness","dependencies":{"core_db":{"status":"up","latency_ms":51},"service_identity_keys_configured":true}}`
- **Unsigned `GET /internal/v1/identity/roles/accounting_manager/permissions` → HTTP `401`:** `{"ok":false,"error":"SERVICE_AUTH_REQUIRED","message":"Authentication rejected.","correlation_id":"99e83247-a343-4ba2-bfe0-be99583a04f4"}` with echoed `X-Correlation-Id` header.
- **Post-Deploy Storage Footprint:** `7.4 GB of 10 GB` (`73.93%`, `2.6 GB` remaining — negligible disk delta).
- **Readiness Alignment Fix:** Updated `SystemHealthService.php` so `payment-staging` `/health.php?mode=ready` reports `keys_configured: true` and `service_id_configured: true` whenever `PAYMENT_SERVICE_KEYS` is configured.
