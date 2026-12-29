# Phase 1: Student Portal Payment API, Webhooks & Mid-Term Billing Notifications — Technical Specification

**Date:** 2026-12-29
**Base Branch:** `main` (`891974e0`)
**Consumer Contract:** `khnny/sms2-student-portal` (`src/modules/payment/module.php`: `api_prefix => 'me/payments'`, `webhooks => ['payment.']`; `webhook.php`: HMAC-SHA256 `X-SMS2-Timestamp` + `X-SMS2-Signature: sha256=...` + UUID v4 `id` + `subjects.student_ids`).

## 1. Global Constraints (Binding)

1. **Protected files untouched:** NEVER modify `includes/sidebar.php`, `includes/header.php`, `includes/footer.php`, `includes/authentication.php`, `includes/scripts.php`, `includes/layout-start.php`, `includes/layout-end.php`, `config/config.php`, or `modules/payment/pages/mis_admin/*`.
2. **Keep `modules/student-portal/*` untouched** as safe backup so all existing regression suites (`53/53`) remain 100% green.
3. **Zero new DB tables & zero destructive DDL:** Use existing production schema tables exclusively. Zero HostForge SQL migration required for Phase 1.
4. **Zero PHP floating-point money math:** Exact integer centavos via `PaymentMoney` / `LedgerMoney` across all new/modified monetary paths.
5. **Strict HMAC-SHA256 `student:self` authentication & student isolation:** Every `/api/v1/me/payments/*` route authenticates via `ServiceGatewayMiddleware::authenticate($request, 'student:self')`, resolves student identity strictly from signed `X-Student-Ref` (never trusting request body/path student IDs), enforces `Cache-Control: no-store`, and returns `404` on cross-student resource access.
6. **100% Backward Compatibility:** Preserve all existing `/api/v1/me/billing`, `/api/v1/me/billing/{termId}/soa`, `/api/v1/me/payments`, `/api/v1/me/payment-intents*`, and `/api/v1/me/payment-concerns` contracts tested by `tests/phase4b-strangler-gateway-mariadb-regression.php`.
7. **Non-fatal outbound notifications:** Student Portal webhooks (`STUDENT_PORTAL_WEBHOOK_URL` / `STUDENT_PORTAL_WEBHOOK_SECRET`) and Student Emails (`includes/mail.php` `smsSendMail()`) MUST fail open / no-op cleanly when unconfigured or unreachable, NEVER rolling back financial transactions.
8. **Never commit `docs/qa/*`, never commit real secrets, never push directly to `origin/main`.**

## 2. Phase 1 Deliverables (3 Stacked Batches)

- **Batch 1 — Authoritative Online Validation + Balance/SOA/History/Receipt API:**
  - Upgrade `PaymentValidationService::validatePaymentRequest()` to consult `StudentBalanceReadModelService::billingSummary()` (honoring OR-03 DEBIT, OR-03 CREDIT, `billing_allocation_reversals`, and G-3 `CREDIT_APPLICATION`, while preserving Tuition online exclusion & B2-4 minimum rule).
  - Add `Cache-Control: no-store` on all `/api/v1/me/*` responses.
  - Add `GET /api/v1/me/payments/summary` (multi-term `studentAccountSummary()`, separate `student_credit`, `available_channels` + convenience fees, `active_environment`, active unexpired `pending_intents`).
  - Add `GET /api/v1/me/payments/soa/{billingId}` (strict student ownership, authoritative `billingSummary()` + linked official payments).
  - Harden `GET /api/v1/me/payments` AND add `GET /api/v1/me/payments/history` (official verified payments via `PaymentReportingScope::officialCondition('p')` + active-env non-Verified attempts — ZERO sandbox `test` Verified leak — plus `school_sales[]` net of executed OR-04 `cash_sale_line_reversals`).
  - Add `GET /api/v1/me/payments/receipt/{type}/{id}` (`payment` | `cash_sale`, strict student ownership, exact centavo items & OR-04 void/refund disclosures).

- **Batch 2 — Production PayMongo Checkout + Full Phase 3B Concern API (with Receipt Upload & Student Reply):**
  - Add `POST /api/v1/me/payments/checkout` (validated by upgraded `PaymentValidationService`, `ConvenienceFeeService`, `PaymentChannelService`, locked `students FOR UPDATE` duplicate-pending guard returning `409 PENDING_PAYMENT_EXISTS`, `InProcessPaymentLedger::createPendingGatewayAttempt()` V-01 compliant, `PayMongoService` QR Ph / Checkout Session creation with `STUDENT_PORTAL_URL`-whitelisted redirect URLs).
  - Add `GET /api/v1/me/payments/checkout/{ref}/status` (live status + `MARK_EXPIRED_IF_DUE` sweep) and `POST /api/v1/me/payments/checkout/{ref}/cancel` (`MARK_CANCELLED`).
  - Add `GET /api/v1/me/payments/concerns`, `GET /api/v1/me/payments/concerns/{concernId}` (detail + student-visible timeline + `can_reply`), `POST /api/v1/me/payments/concerns` (Phase 3B `PaymentConcernWorkflowService::submitConcern()` with base64 image-only `JPEG`/`PNG`/`WebP` receipt attachment validated by magic bytes <=5 MB stored via `PrivateReceiptStorageService`, `ocr_status = 'Not Scanned'`), and `POST /api/v1/me/payments/concerns/{concernId}/reply` (`PaymentConcernWorkflowService::recordStudentResponse()` for `Waiting for Student`).

- **Batch 3 — Outbound Signed Webhooks + New & Mid-Term Billing Notifications (Portal Bell + Webhook + Email) + Integration Docs:**
  - Create `StudentPortalWebhookService.php` implementing `khnny/sms2-student-portal/webhook.php`'s exact HMAC-SHA256 contract (`X-SMS2-Timestamp`, `X-SMS2-Signature: sha256=...`, UUID v4 `id`, `type: payment.*`, `subjects.student_ids`).
  - Create `StudentBillingNotifier.php` firing all 3 channels (In-App Bell `payment_notifications`, Signed Webhook `payment.billing_posted`, and Branded HTML/Text Email via `smsSendMail()` in `includes/mail.php`) whenever initial OR mid-term billing fees are posted via `published-schedule-billing.php`, `ready-to-bill.php`, `OutboxDispatcher.php`, or `ManagedBillingNotificationDispatcher.php` (bulk-safe: enqueues into `service_event_outbox` for runs >3 students; non-fatal & offline-safe!).
  - Wire `StudentPortalWebhookService` non-fatally into `PaymentNotificationService.php` & `OutboxDispatcher.php` for `payment.verified`, `payment.billing_posted`, `payment.concern_updated`, and `payment.credit_updated`.
  - Update `modules/payment/.env.example` and `api/v1/README.md` (zero real secrets).
