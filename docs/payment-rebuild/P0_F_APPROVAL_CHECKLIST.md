# P0-F Approval Checklist

**P0-F status: Static source review documented; local runtime, authorized staging, and production evidence pending.**  
**G0: NOT APPROVED.**

## Source review
- [x] Deployment/Docker/Apache source and env-variable names reviewed without revealing values.
- [x] Existing 83-entry route matrix preserved and extended with runtime-verification status.
- [x] Session/auth, API integrations, webhooks, outboxes, and notification dispatcher documented from source.
- [x] Runtime and provider evidence levels distinguished; no probes or transactions performed.
- [x] Safe synthetic local and authorization-dependent HostForge procedures documented.

## Local XAMPP — execute only with synthetic test data
- [ ] Confirm Apache/PHP version and loaded required extensions.
- [ ] Confirm rewrite/header modules and effective `.htaccess` protections.
- [ ] Test representative public, authenticated, denied, retired, delegated, API, and webhook routes with synthetic identities.
- [ ] Verify session rotation, timeout, logout, CSRF, RBAC denial, object ownership, and API service-auth separation.
- [ ] Test Registrar unavailable/malformed responses with mocks, not live personal data.
- [ ] Exercise PayMongo webhook signature/replay behavior using synthetic signed fixtures only; no provider replay.
- [ ] Exercise OCR error/quota paths with mocks; no live receipt/provider request.
- [ ] Confirm dispatcher schedule/worker only in isolated environment; verify idempotency and retry.

## HostForge — requires explicit access authorization
- [ ] Record deployed commit/image digest, PHP/extensions, Apache/port/rewrite config, and health-check output.
- [ ] Confirm environment variable presence by names/status only; never display values.
- [ ] Verify expected routes and role-denied cases using authorized synthetic test identities.
- [ ] Verify DB host ownership and network path without exposing credentials or data.
- [ ] Verify Registrar API contracts/TLS/auth using test tenant/identities.
- [ ] Verify webhook registration and signature config without initiating/replaying a payment.
- [ ] Confirm OCR credentials/readiness without uploading personal receipts or triggering paid OCR unless separately authorized.
- [ ] Confirm outbox/notification scheduler, retries, and backlog monitoring.

## Sign-off / G0 blockers
- [ ] MIS/Core owner approves authentication and API boundaries.
- [ ] Registrar owner approves student/cohort contracts and identity namespaces.
- [ ] Payment/Accounting owner approves financial and webhook invariants.
- [ ] DBA/Security owner approves database boundary, service credentials, and runtime evidence handling.
- [ ] P0-G regression baseline completed.
- [ ] All P0-A through P0-F evidence and owner decisions reviewed.
- [ ] Separate authorized G0 decision recorded.

Checklist completion does not itself authorize production probes, transactions, code changes, or migration.
