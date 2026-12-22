# P0-G Approval Checklist

**Status:** safe local subset rerun; staging readiness not established. **G0 NOT APPROVED.**

## Completed this task
- [x] Inventoried top-level regression/preflight suites and recorded them in `TEST_COVERAGE_MATRIX.csv`.
- [x] Preserved historical baseline labels separately from current run evidence.
- [x] Ran safe isolated RBAC role matrix (231 checks), RBAC enforcement (24 checks), allocation integrity (24 assertions), and PayMongo webhook signature (5 assertions).
- [x] Investigated session-path warning and repeated RBAC enforcement with a temporary process-only writable path; no application settings changed.
- [x] Documented test environment, staging procedure, security/financial acceptance gates, and risks.

## Pending before staging readiness
- [ ] Isolated staging environment with synthetic data/identities and no production route/credentials.
- [ ] Authoritative schema-only restore and exact four-trigger compatibility verification (P0-E).
- [ ] All required PHP/browser/MariaDB/REST/OCR/webhook tests categorized and safe to execute.
- [ ] Test database credentials explicitly limited to `_test`; verify every integration test guard.
- [ ] Core/Registrar/provider mocks and worker schedule strategy available.
- [ ] Backup/restore and rollback rehearsal complete.

## Pending before authentication migration
- [ ] RBAC owner approval and deployed effective grant verification.
- [ ] Historical actor mapping decision and sanitized collision analysis approval.
- [ ] Session/MFA/CSRF/object-scope regression suite passes.
- [ ] No privilege escalation or fail-open path; explicit deny and Core outage behavior preserved.

## Pending before financial acceptance/cutover
- [ ] Full synthetic workflow suite and no unintended mutations.
- [ ] Reconciliation of billing, allocations, receipts, reversals, reports and trigger effects.
- [ ] MIS, Accounting, DBA, and Security sign-off.
- [ ] Separate production cutover approval with rollback/monitoring plan.

Passing this checklist's completed items does not imply staging or production verification and does not authorize a migration.
