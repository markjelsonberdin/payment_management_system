-- Phase 4A (S0-6 Settings Split & S0-5 Durable Outbox): Read-only preflight check.
-- LOCAL allowlisted synthetic test schemas ONLY until explicit owner cutover authorization.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        's0_decoupling_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Phase 4A S0-6/S0-5 preflight refused: local allowlisted Payment test database required.';
    END IF;
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Phase 4A requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('payment_gateway_settings','payment_notifications','payment_audit_outbox')
        AND engine='InnoDB';
    IF n<>3 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Phase 4A requires base payment_gateway_settings, payment_notifications, and payment_audit_outbox InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN (
            'payment_gateway_config',
            'ocr_service_config',
            'fee_policy_config',
            'service_event_outbox',
            'service_event_delivery_log',
            'service_worker_heartbeats'
        );
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Phase 4A S0-6/S0-5 tables already or partly exist.';
    END IF;
END//
DELIMITER ;
SELECT 'PHASE4A_S06_S05_PREFLIGHT_PASS' result;
