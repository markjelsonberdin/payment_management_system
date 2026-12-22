# BR-04 Webhook and Job Verification

**Status: Source inventory reviewed; runtime/scheduler evidence PENDING. No webhook was replayed, no queue was processed, and no financial mutation occurred.**

## Source-verified components

- PayMongo webhook endpoint: `modules/payment/api/paymongo/webhook.php`; accepts POST JSON, verifies provider HMAC signature/timestamp through `PayMongoWebhookSecurityService`, checks event/mode/resource linkage, and delegates eligible local payment updates/allocation to Payment services. Source signature fixture regression previously passed 5 assertions locally; this is not a staging endpoint test.
- Managed billing notification dispatcher/outbox: `modules/payment/dispatch-managed-billing-notifications.php` and `ManagedBillingNotificationDispatcher.php` implement claim/delivery state, attempts and failure handling. Source repository does not establish HostForge cron/scheduler configuration or that a worker runs.
- Payment audit outbox has durable correlation/idempotency/retry contracts for catalog/audit work. Exact production worker invocation/schedule remains unknown.
- OCR scan and PayMongo status/capability checks are request-triggered APIs and can call external providers; they were not invoked.

## Runtime checks not performed

No HostForge job configuration, cron schedule, container worker command, backlog, webhook URL/event registration, environment-to-webhook secret mapping, provider callback reachability, or deployed duplicate-event behavior was supplied. Do not infer these from source code or dashboard labels.

## Safe verification required

1. Release/Deployment supplies redacted schedule/worker configuration and owner, execution frequency, last successful run and alert route.
2. DBA/Release supplies authorized staging webhook registration evidence with secrets redacted and confirms non-production provider mode.
3. QA uses isolated synthetic signed webhook fixtures and mocks for valid/invalid/stale signature, duplicate event, mismatch, unsupported event, and rollback. Never replay production payloads.
4. QA seeds synthetic outbox/notification rows in isolated stage and runs one worker invocation; captures claim/retry/idempotency/failure/backlog behavior and before/after controls.
5. Accounting/DBA review that synthetic payment/receipt/balance totals are unchanged except expected fixture state.

Current result: all deployed webhook/job checks remain **PENDING**.
