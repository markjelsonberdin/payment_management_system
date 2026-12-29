# Phase 1: Student Portal Payment API & Notifications — 3-Batch Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use `superpowers:subagent-driven-development` with strict RED -> GREEN TDD (`superpowers:test-driven-development`) across 3 stacked feature branches.

**Goal:** Deliver the complete production-ready `/api/v1/me/payments/*` REST API, authoritative OR-03/G-3 online validation, signed `payment.*` webhook delivery, and automatic New/Mid-Term Billing notifications (Portal Bell + Webhook + Email) in `payment_management_system`.

**Architecture:** Extends the existing Strangler API Gateway (`api/v1/index.php` -> `StranglerGatewayRouter` -> `StudentPortalRestController`, authenticated via `ServiceGatewayMiddleware` HMAC-SHA256 `student:self`), backed by `StudentBalanceReadModelService`, `PaymentValidationService`, `PaymentConcernWorkflowService`, `PrivateReceiptStorageService`, `StudentPortalWebhookService`, and `StudentBillingNotifier`.

**Tech Stack:** PHP 8.2 (strict types, `PaymentMoney`/`LedgerMoney`), MariaDB 11.8.8, HMAC-SHA256 (`ServiceRequestAuthentication`), `includes/mail.php` (`smsSendMail`).

**Spec:** `docs/superpowers/specs/2026-12-29-student-portal-phase1-api-design.md`

## Global Constraints

- Protected files UNTOUCHED (`includes/*`, `config/config.php`, `modules/payment/pages/mis_admin/*`), `modules/student-portal/*` UNTOUCHED.
- Zero new DB tables, zero destructive DDL, zero `(float)`/`floatval()` on monetary paths, zero `docs/qa/*` commits.
- Preserve 100% of existing 53 CI suites (especially `phase4b-strangler-gateway-mariadb-regression.php` and `billing-published-schedule-writer-mariadb-regression.php` 172/172).
- Every batch ends with full live MariaDB 11.8.8 Unified CI Gate (`scripts/run-phase-gate.php --with-mariadb`) passing with 0 skipped, 0 failed, shutting down `mysqld.exe` in `finally`.

---

### Batch 1 (`feat/student-api-batch-1-balance-history-receipts`): Authoritative Validation + Balance/SOA/History/Receipt Endpoints
- Modify: `modules/payment/includes/PaymentValidationService.php`
- Modify: `api/v1/controllers/StudentPortalRestController.php`
- Modify: `modules/payment/includes/gateway/StranglerGatewayRouter.php`
- Create: `tests/phase18a-student-api-balance-history-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php`
- **Target Gate:** 54 PASSED, 0 SKIPPED, 0 FAILED.

### Batch 2 (`feat/student-api-batch-2-checkout-concerns`): Production PayMongo Checkout + Full Phase 3B Concern Submit / Detail / Reply + Receipt Attachment
- Modify: `api/v1/controllers/StudentPortalRestController.php`
- Modify: `modules/payment/includes/gateway/StranglerGatewayRouter.php`
- Create: `tests/phase18b-student-api-checkout-concerns-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php`
- **Target Gate:** 55 PASSED, 0 SKIPPED, 0 FAILED.

### Batch 3 (`feat/student-api-batch-3-portal-webhooks-docs`): Signed Student Portal Webhooks + Automatic New & Mid-Term Billing Notifications (Bell + Webhook + Email) + Docs
- Create: `modules/payment/includes/StudentPortalWebhookService.php`
- Create: `modules/payment/includes/StudentBillingNotifier.php`
- Modify: `modules/payment/includes/PaymentNotificationService.php`
- Modify: `modules/payment/includes/outbox/OutboxDispatcher.php`
- Modify: `modules/payment/includes/ManagedBillingNotificationDispatcher.php`
- Modify: `modules/payment/api/accounting/published-schedule-billing.php`
- Modify: `modules/payment/api/accounting/ready-to-bill.php`
- Modify: `modules/payment/.env.example`
- Modify: `api/v1/README.md`
- Create: `tests/phase18c-student-portal-webhooks-e2e-mariadb-regression.php`
- Modify: `scripts/run-phase-gate.php`
- **Target Gate:** 56 PASSED, 0 SKIPPED, 0 FAILED + `billing-published-schedule-writer-mariadb-regression.php` 172/172 PASS.
