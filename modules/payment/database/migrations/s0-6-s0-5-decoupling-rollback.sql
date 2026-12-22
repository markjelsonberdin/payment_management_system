-- Phase 4A (S0-6 Settings Split & S0-5 Durable Outbox) — Rollback Script
-- LOCAL allowlisted test schemas ONLY.
DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        's0_decoupling_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Phase 4A rollback refused outside local allowlisted Payment test database.';
    END IF;
END//
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_sedl_no_delete`;
DROP TRIGGER IF EXISTS `trg_sedl_no_update`;

DROP TABLE IF EXISTS `service_worker_heartbeats`;
DROP TABLE IF EXISTS `service_event_delivery_log`;
DROP TABLE IF EXISTS `service_event_outbox`;
DROP TABLE IF EXISTS `fee_policy_config`;
DROP TABLE IF EXISTS `ocr_service_config`;
DROP TABLE IF EXISTS `payment_gateway_config`;
