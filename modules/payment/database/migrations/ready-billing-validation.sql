-- Read only; local test schemas only.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN ('pms_payment_db_test','ready_billing_workflow_test','ready_billing_migration_test','ready_billing_api_test','ready_billing_race_test')
       OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing refused: local allowlisted Payment test database required.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('ready_billing_runs','ready_billing_assignments','ready_billing_student_states','ready_billing_events') AND engine='InnoDB';
    IF n<>4 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing requires four InnoDB workflow tables.'; END IF;
    SELECT COUNT(*) INTO n FROM information_schema.referential_constraints WHERE constraint_schema=DATABASE() AND table_name LIKE 'ready_billing_%' AND delete_rule='RESTRICT';
    IF n<>11 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing workflow foreign keys failed validation.'; END IF;
    SELECT COUNT(*) INTO n FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name IN ('trg_ready_events_no_update','trg_ready_events_no_delete') AND action_timing='BEFORE' AND event_object_table='ready_billing_events';
    IF n<>2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing append-only audit guards missing.'; END IF;
END//
DELIMITER ;
SELECT 'READY_BILLING_VALIDATION_PASS' result;
