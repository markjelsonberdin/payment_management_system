# Phase 4A (`S0-6` Settings Split & `S0-5` Durable Outbox) — Schema Impact Documentation

**Migration Set:** `s0-6-s0-5-decoupling-{preflight,migration,validation,rollback}.sql`  
**Target Database:** `pms_payment_db` (validated exclusively on local `_test` databases until explicit production cutover authorization)  
**MariaDB Compatibility:** 10.4.32+ and 11.8.8 (`STRICT_TRANS_TABLES`, `innodb_snapshot_isolation = ON`)

## Summary of Additive Changes
1. **`S0-6` Service-Owned Settings Split (Closes `V-09`):**
   - `payment_gateway_config` — Owned exclusively by **Payment Gateway Service** (`gateway_mode`, `live_channel_*`, `test_channel_*`, `paymongo_*`, `webhook_secret_*`).
   - `ocr_service_config` — Owned exclusively by **Evidence & OCR Service** (`ocr_*`).
   - `fee_policy_config` — Owned exclusively by **Fee Catalogue & Policy Service** (`fee_policy`, `fee_policy_*`).
   - Non-destructively backfills existing keys from `payment_gateway_settings` while leaving `payment_gateway_settings` intact during Stage 0 Strangler dual-write/fallback compatibility.
2. **`S0-5` Durable Per-Service Outbox & CLI Worker Tracking (Closes `V-08`, `V-12`):**
   - `service_event_outbox` — Per-service transactional outbox supporting `payment.posted`, `billing.notification_requested`, `evidence.ocr_requested`, and `audit.event_recorded` with idempotency (`UNIQUE (source_service, idempotency_key)`), exponential retry backoff, and dead-letter state.
   - `service_event_delivery_log` — Append-only delivery attempt log protected by `trg_sedl_no_update` and `trg_sedl_no_delete`.
   - `service_worker_heartbeats` — Worker liveness and last-batch metrics for operational readiness monitoring.
