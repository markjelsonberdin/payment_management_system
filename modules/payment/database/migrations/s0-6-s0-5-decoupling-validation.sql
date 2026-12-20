-- Phase 4A (S0-6 Settings Split & S0-5 Durable Outbox) — Post-Migration Validation
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN (
            'payment_gateway_config',
            'ocr_service_config',
            'fee_policy_config',
            'service_event_outbox',
            'service_event_delivery_log',
            'service_worker_heartbeats'
        )
        AND engine='InnoDB';
    IF n<>6 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Phase 4A validation failed: expected 6 InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.triggers
      WHERE trigger_schema=DATABASE()
        AND trigger_name IN ('trg_sedl_no_update','trg_sedl_no_delete');
    IF n<>2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Phase 4A validation failed: expected 2 append-only triggers on service_event_delivery_log.';
    END IF;
END//
DELIMITER ;
SELECT 'PHASE4A_S06_S05_VALIDATION_PASS' result;
