# D-4 Least-Privilege Database User Split Runbook

## Purpose
Separates schema-migration (`DDL`) authority from runtime application execution (`DML`) and scopes each extracted microservice (`services/notification/`, `services/ocr-worker/`, `services/fee-catalogue/`) strictly to the tables it owns.

## Account Matrix

| DB User | Purpose | Allowed Privileges | Prohibited Privileges |
|---|---|---|---|
| `sms2_deploy` | Release migrations only | `SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER, LOCK TABLES` | Never used by running containers |
| `sms2_app_rt` | Monolith runtime | `SELECT, INSERT, UPDATE, DELETE` (`pms_payment_db`), `SELECT, INSERT, UPDATE` (`sms2_core_db`) | Zero DDL (`CREATE`, `ALTER`, `DROP`, `TRIGGER`), zero `FILE`/`SUPER` |
| `sms2_notif_rt` | `services/notification/` | `payment_notifications`, `billing_notification_outbox`, `service_event_outbox`, `service_event_delivery_log`, `service_worker_heartbeats`, read `students` | No access to `payments`, `billing`, `bank_statements`, `payment_gateway_config` |
| `sms2_ocr_rt` | `services/ocr-worker/` | `ocr_service_config`, `ocr_*`, `payment_concerns`, `service_event_outbox`, `service_event_delivery_log`, `service_worker_heartbeats` | No access to `payments`, `billing`, `payment_allocations`, `payment_gateway_config` |
| `sms2_feecat_rt` | `services/fee-catalogue/` | **Read-only `SELECT`** on academic terms, published fee schedule tables, `fee_policy_config`, and `school_sale_*` | Zero writes (`INSERT`, `UPDATE`, `DELETE`) |

## Execution Order (HostForge Cutover)
1. Replace all `CHANGE_ME_*` placeholders in [d4-least-privilege-db-users.sql](d4-least-privilege-db-users.sql) with secrets stored in HostForge per-app secret variables.
2. Execute the script as a DBA account on the target MariaDB instance.
3. Update runtime container `PAYMENT_DB_USER` / `PAYMENT_DB_PASS` to `sms2_app_rt` (and per-service users for extracted containers).
4. Verify `/health.php?mode=ready` returns HTTP `200` on every container.
