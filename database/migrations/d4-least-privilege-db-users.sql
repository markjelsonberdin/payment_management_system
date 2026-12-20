-- Phase 5 (D-4): Least-Privilege Database User Split (Deploy/Migration User vs Runtime Service Users)
-- TEMPLATE ONLY — Replace placeholder passwords with high-entropy vault/HostForge secrets before execution.
-- Never execute against production without DBA/Owner authorization.

-- ============================================================================
-- 1. Deploy / Migration User (Used ONLY during controlled release windows)
-- ============================================================================
CREATE USER IF NOT EXISTS 'sms2_deploy'@'%' IDENTIFIED BY 'CHANGE_ME_HIGH_ENTROPY_DEPLOY_SECRET';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER, LOCK TABLES
    ON `pms_payment_db`.* TO 'sms2_deploy'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES
    ON `sms2_core_db`.* TO 'sms2_deploy'@'%';

-- ============================================================================
-- 2. Monolith Runtime Application User (ZERO DDL: No ALTER, DROP, CREATE, TRIGGER)
-- ============================================================================
CREATE USER IF NOT EXISTS 'sms2_app_rt'@'%' IDENTIFIED BY 'CHANGE_ME_HIGH_ENTROPY_APP_RT_SECRET';
GRANT SELECT, INSERT, UPDATE, DELETE ON `pms_payment_db`.* TO 'sms2_app_rt'@'%';
GRANT SELECT, INSERT, UPDATE ON `sms2_core_db`.* TO 'sms2_app_rt'@'%';

-- ============================================================================
-- 3. Extracted Microservice Runtime Users (Table-Scoped Least Privilege)
-- ============================================================================

-- 3a. Notification Service (`services/notification/`)
CREATE USER IF NOT EXISTS 'sms2_notif_rt'@'%' IDENTIFIED BY 'CHANGE_ME_HIGH_ENTROPY_NOTIF_SECRET';
GRANT SELECT, INSERT, UPDATE ON `pms_payment_db`.`payment_notifications` TO 'sms2_notif_rt'@'%';
GRANT SELECT, UPDATE ON `pms_payment_db`.`billing_notification_outbox` TO 'sms2_notif_rt'@'%';
GRANT SELECT, UPDATE ON `pms_payment_db`.`service_event_outbox` TO 'sms2_notif_rt'@'%';
GRANT INSERT ON `pms_payment_db`.`service_event_delivery_log` TO 'sms2_notif_rt'@'%';
GRANT SELECT, INSERT, UPDATE ON `pms_payment_db`.`service_worker_heartbeats` TO 'sms2_notif_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`students` TO 'sms2_notif_rt'@'%';

-- 3b. OCR Worker Service (`services/ocr-worker/`)
CREATE USER IF NOT EXISTS 'sms2_ocr_rt'@'%' IDENTIFIED BY 'CHANGE_ME_HIGH_ENTROPY_OCR_SECRET';
GRANT SELECT ON `pms_payment_db`.`ocr_service_config` TO 'sms2_ocr_rt'@'%';
GRANT SELECT, UPDATE ON `pms_payment_db`.`payment_concerns` TO 'sms2_ocr_rt'@'%';
GRANT SELECT, INSERT, UPDATE ON `pms_payment_db`.`ocr_results` TO 'sms2_ocr_rt'@'%';
GRANT SELECT, INSERT, UPDATE ON `pms_payment_db`.`ocr_usage_months` TO 'sms2_ocr_rt'@'%';
GRANT SELECT, INSERT, UPDATE ON `pms_payment_db`.`ocr_usage_ledger` TO 'sms2_ocr_rt'@'%';
GRANT SELECT, INSERT, UPDATE ON `pms_payment_db`.`ocr_scan_attempts` TO 'sms2_ocr_rt'@'%';
GRANT SELECT, INSERT, UPDATE ON `pms_payment_db`.`ocr_image_cache` TO 'sms2_ocr_rt'@'%';
GRANT SELECT, UPDATE ON `pms_payment_db`.`service_event_outbox` TO 'sms2_ocr_rt'@'%';
GRANT INSERT ON `pms_payment_db`.`service_event_delivery_log` TO 'sms2_ocr_rt'@'%';
GRANT SELECT, INSERT, UPDATE ON `pms_payment_db`.`service_worker_heartbeats` TO 'sms2_ocr_rt'@'%';

-- 3c. Fee Catalogue & Policy Service (`services/fee-catalogue/` — STRICTLY READ-ONLY!)
CREATE USER IF NOT EXISTS 'sms2_feecat_rt'@'%' IDENTIFIED BY 'CHANGE_ME_HIGH_ENTROPY_FEECAT_SECRET';
GRANT SELECT ON `pms_payment_db`.`academic_years` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`academic_terms` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`fee_catalog_groups` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`fee_group_versions` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`fee_breakdown_lines` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`fee_group_version_programs` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`fee_group_version_year_levels` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`fee_breakdown_line_programs` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`fee_breakdown_line_year_levels` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`fees` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`fee_policy_config` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`payment_gateway_settings` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`school_sale_items` TO 'sms2_feecat_rt'@'%';
GRANT SELECT ON `pms_payment_db`.`school_sale_item_variants` TO 'sms2_feecat_rt'@'%';

FLUSH PRIVILEGES;
