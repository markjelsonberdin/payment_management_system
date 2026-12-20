-- Empty fixture rollback only; NEVER delete audit/workflow history to enable rollback.
DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN ('pms_payment_db_test','ready_billing_workflow_test','ready_billing_migration_test','ready_billing_api_test','ready_billing_race_test')
       OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing refused: local allowlisted Payment test database required.';
    END IF;
    IF (SELECT COUNT(*) FROM ready_billing_runs)+(SELECT COUNT(*) FROM ready_billing_assignments)+(SELECT COUNT(*) FROM ready_billing_student_states)+(SELECT COUNT(*) FROM ready_billing_events)>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing rollback refused: workflow or audit history exists.';
    END IF;
END//
DELIMITER ;
DROP TRIGGER trg_ready_events_no_delete;
DROP TRIGGER trg_ready_events_no_update;
DROP TABLE ready_billing_events;
DROP TABLE ready_billing_student_states;
DROP TABLE ready_billing_assignments;
DROP TABLE ready_billing_runs;
SELECT 'READY_BILLING_ROLLBACK_PASS' result;
