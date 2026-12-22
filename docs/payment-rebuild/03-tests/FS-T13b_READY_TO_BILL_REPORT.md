# FS-T13b Ready-to-Bill — Native Verification & Branch Integration Summary

**Date:** 2026-12-04 (integrated into `full-fcking-rebuild-deadline-before-january` on 2026-12-20)  
**Status:** Backend engine, API controller, migrations, and native MariaDB regression suites integrated; Accounting Manager OR-05 approval wiring and browser QA scheduled in Days 4 & 11 of `docs/SMS2_PRE_JANUARY_ROADMAP.md`.  
**Governance:** `G0: NO-GO`, `P1: UNAUTHORIZED`. Production academic provider remains fail-closed.

## Integrated Components

| Area | Files | Notes |
|---|---|---|
| Cohort & Read Model | `modules/payment/includes/billing/ready/ReadyBillingCohortProvider.php`, `ReadyBillingReadModel.php` | Fail-closed in production; explicit synthetic flag + allowlisted `_test` DB only; canonical source context, student types, debt summary, group/search/time filters, pagination. |
| Preview & Run Workflow | `ReadyBillingManifest.php`, `ReadyBillingService.php`, `ReadyBillingRepository.php` | Actor/session-bound 15-minute preview tickets, semantic hashes, fresh confirmation, durable assignments/holds/exceptions/events, exact centavo money, bounded chunks, worker claim recovery. |
| Canonical Writer Hook | `modules/payment/includes/billing/PublishedScheduleBillingWriter.php`, `BillingContracts.php`, `ready/ReadyBillingParticipant.php` | Original `generate()` signature preserved; internal `generateReadyRun()` runs inside the financial writer's transaction with `SAVEPOINT ready_financial_changes`, locking billing/items before metadata persistence. |
| API & Styling | `modules/payment/api/accounting/ready-to-bill.php`, `ReadyBillingApiController.php`, `ReadyBillingFactory.php`, `modules/payment/assets/css/ready-to-bill.css` | CSRF-protected POST endpoints, safe error correlation IDs, denied-attempt audit. |
| Database Migrations | `modules/payment/database/migrations/ready-billing-{preflight,migration,validation,rollback}.sql`, `ready-billing-schema-impact.md` | Four workflow tables, eleven `RESTRICT` FKs, JSON/reason/claim CHECK constraints, two append-only audit triggers; zero alterations to existing financial or Core tables. |
| Regression Suites | `tests/ready-billing-{migration,workflow,intake,recovery,api-render}-*.php` + `tests/helpers/ready-billing-*.php` | Verified 26/26 suites PASS on MariaDB 11.8.8 (snapshot isolation ON) and MariaDB 10.4.32 in original lab evidence (`D:\Payment-Rebuild-Lab\evidence\fs-t13b-20261204\`). |

## Integration Boundary Note (2026-12-20)

Legacy `ManagedBillingRunService.php` and `BillingService.php` write paths remain active temporarily during Phase 1 consolidation so that Dec 14 OR-05 `accounting_manager` approval and draft-revision workflows remain runnable until Day 4 wires Accounting Manager approval (`DRAFT -> SUBMITTED -> APPROVED_PENDING_POSTING -> POSTED`, 7-day expiration, 24-hour Registrar freshness, and Supplemental runs) directly onto the canonical `ReadyBillingService` + `PublishedScheduleBillingWriter` engine.
