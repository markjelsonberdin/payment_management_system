# SMS2 Notification Microservice (`services/notification/`)

**Extraction Package 1** — Decoupled notification REST service and S0-5 outbox consumer.

## Responsibilities
- Serves `GET /api/v1/notifications` and `POST /api/v1/notifications/read` protected by `S0-7` HMAC (`notifications:read`), closing boundary violation `V-07`.
- Consumes `payment.posted` and `billing.notification_requested` events from `service_event_outbox` without coupling to SMS2 Core `includes/mail.php`.
- Exposes `/health.php` (liveness) and `/health.php?mode=ready` (DB readiness).

## Required Environment Variables
- `PAYMENT_DB_DSN`, `PAYMENT_DB_USER` (runtime least-privilege `sms2_notif_rt`), `PAYMENT_DB_PASS`
- `PAYMENT_SERVICE_KEYS` (JSON key store containing `notifications:read` key)

## Instant Rollback
Route `/api/v1/notifications` back to the monolith `api/v1/index.php` (`StranglerGatewayRouter`) and run `scripts/outbox-worker.php` in-process. Zero schema rollback is required.
