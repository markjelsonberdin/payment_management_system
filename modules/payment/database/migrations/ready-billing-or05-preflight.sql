-- Phase 2C (OR-05): Read-only preflight check for additive Ready-to-Bill Maker-Checker lifecycle migration.
-- LOCAL allowlisted synthetic test schemas ONLY until explicit production cutover approval.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'ready_billing_workflow_test',
        'ready_billing_migration_test',
        'ready_billing_api_test',
        'ready_billing_race_test',
        'ready_billing_or05_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 refused: local allowlisted Payment test database required.';
    END IF;
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('ready_billing_runs','ready_billing_assignments','ready_billing_student_states','ready_billing_events');
    IF n<>4 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 requires base FS-T13b ready_billing_* tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.columns
      WHERE table_schema=DATABASE()
        AND table_name='ready_billing_runs'
        AND column_name IN ('parent_run_id','revision_no','submitted_by','approved_by','expires_at','duplicate_report_json','summary_json');
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 migration already or partly applied to ready_billing_runs.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name='ready_billing_run_revisions';
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='ready_billing_run_revisions table already exists.';
    END IF;
END//
DELIMITER ;
SELECT 'READY_BILLING_OR05_PREFLIGHT_PASS' result;
