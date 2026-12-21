# PHASE 1 — Implementation Backlog (Architecture & Infrastructure Foundation)

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Audit Date:** 2026-12-21  
**Entry Gate:** Owner review and written approval of all 12 Phase 0 Audit Documents.  
**Target Architecture:** ADR-001 10 Business Services + 1 Edge API Gateway on HostForge (`php:8.4-apache-bookworm` + MariaDB `11.8.8` + MariaDB Transactional Outbox + PHP Worker — zero Redis/RabbitMQ).

---

## Phase 1 Objectives

Build the clean architectural, networking, security, observability, and local/staging runtime foundation so Phases 2–10 can build or extract each of the 10 ADR-001 services cleanly without duplicating boilerplate or breaking existing production workflows.

---

## Sequenced Engineering Stories

| Story ID | Workstream | Deliverable & Concrete Scope | Dependencies | Acceptance Criteria / Verification |
|---|---|---|---|---|
| **P1-01** | **Clean Service Workspace Layout** | Establish standardized clean service skeleton under `services/_shared/` (HTTP Front Controller, JSON responder, `PaymentMoney` exact-centavo package, `ServiceRequestAuthentication` `S0-7` middleware, `CorrelationId` middleware, `PaymentSafeError` handler, `OutboxWriter` client) consumable by all 10 services without copy-paste drift. | Phase 0 sign-off | Composer PSR-4 autoload or clean shared bootstrap passes `php -l` & unit tests across all `services/*` packages. |
| **P1-02** | **Correlation ID & Structured Logging Standard** | Propagate `X-Correlation-Id` (UUID v4) from Edge Gateway/Web BFF across all `/api/v1` and `/internal/v1` HTTP calls and `service_event_outbox` envelopes; emit structured JSON error logs to `stderr` (never leaking credentials, tokens, or PII). | `P1-01` | Automated test verifies `X-Correlation-Id` echoed in response headers and recorded in outbox/audit rows end-to-end. |
| **P1-03** | **Local Multi-Container Dev Stack (`docker-compose.yml`)** | Create local Docker Compose orchestration matching HostForge `php:8.4-apache-bookworm` + MariaDB `11.8.8` (`innodb_snapshot_isolation = ON`, `time_zone = '+08:00'`) running Gateway/Web BFF, `services/notification`, `services/ocr-worker`, `services/fee-catalogue`, and `outbox-worker` on an internal bridge network. | `P1-01` | `docker compose up` brings all containers healthy (`GET /health.php` and `/health.php?mode=ready` return `200 OK`). |
| **P1-04** | **HostForge Internal Networking & Memory Benchmark** | Deploy 1 extracted container (`services/notification`) + `payment-staging-worker` alongside `payment-staging` in HostForge Staging to verify private `*.internal` app-to-app DNS, `S0-7` HMAC calls, worker heartbeat freshness, and RAM/disk footprint (`< 6 GB / 10 GB`). | `P1-01`, Staging DBs | Live Staging `/health.php?mode=ready` reports `outbox_worker: healthy` and live HTTP call from Gateway -> `services/notification` returns `200 OK` (unsigned returns `401`). |
| **P1-05** | **Outbox Worker Periodic Job Hooks (`Q-6`)** | Extend `scripts/outbox-worker.php` daemon loop with idempotent periodic sweeps (configurable interval) for: (a) 7-calendar-day Bulk Billing approval expiration, (b) Payment Concern 3-business-day SLA escalation flags, and (c) dead-letter alert counts — eliminating any need for OS cron or external brokers. | `P1-04` | Regression tests verify idempotent expiration and SLA sweep execution without duplicate updates under concurrent workers. |
| **P1-06** | **Shared Frontend API Client & Zero-Banner Audit** | Build `assets/js/pms-api-client.js` (centralized CSRF header injection, `X-Correlation-Id`, `401/403/429` handling, automatic `smsPopup.notify()` error pop-ups) and catalog every remaining inline alert banner in legacy sub-pages for Phase 11 removal while preserving the official SMS2 color palette & Production MIS Admin UI. | `P1-02` | Static regression check verifies zero top inline alert banners on dashboards and clean CSRF/error propagation in `pms-api-client.js`. |
| **P1-07** | **Least-Privilege DB Credential Templates (`D-4`)** | Prepare parameterized per-service DB grant templates (`svc_identity`, `svc_fee_catalogue`, `svc_financial_core`, `svc_cashier`, `svc_gateway`, `svc_evidence`, `svc_notification`, `svc_reporting`, `svc_audit`, `svc_deploy_ddl`) verified on MariaDB 11.8.8 with zero `DROP`/`ALTER`/`TRIGGER` grants on runtime accounts. | `P1-03` | Automated privilege test confirms each runtime user can read/write ONLY its mapped tables from `LEGACY_TO_NEW_DATA_MAPPING.md` and fails on cross-service writes. |
| **P1-08** | **CI / Automated Regression Gate Pipeline** | Add reproducible test runner script covering PHP lint, static boundary gates (`V-01`, `V-10`, no-float, zero-banner `smsPopup`), security/RBAC suites, and isolated MariaDB 11.8.8 migration & concurrency suites as the mandatory gate before any Phase 2–13 merge. | `P1-03` | Single CLI command executes full gate suite with `0` failures and explicit pass/skip/fail summary. |

---

## Phase 1 Exit Criteria (Gate to Phase 2 — Identity Service)

1. Shared service toolkit (`P1-01`, `P1-02`) passes unit & contract tests.
2. Local Docker Compose (`P1-03`) and HostForge Staging internal service-to-service + worker probe (`P1-04`, `P1-05`) are verified live (`200 OK`).
3. Least-privilege DB grant templates (`P1-07`) pass positive and negative privilege checks on MariaDB 11.8.8.
4. Zero regressions across the existing `35`-suite MariaDB 11.8.8 regression baseline.
5. Owner reviews Phase 1 completion report and authorizes **Phase 2 (Identity Service and Access Control)**.
