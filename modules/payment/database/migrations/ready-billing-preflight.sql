-- FS-T13b: read-only prerequisite check. LOCAL allowlisted synthetic test schemas ONLY.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN ('pms_payment_db_test','ready_billing_workflow_test','ready_billing_migration_test','ready_billing_api_test','ready_billing_race_test')
       OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing refused: local allowlisted Payment test database required.';
    END IF;
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.columns WHERE table_schema=DATABASE()
      AND ((table_name='academic_terms' AND column_name='academic_term_id') OR (table_name='students' AND column_name='student_id') OR (table_name='billing' AND column_name='billing_id'))
      AND data_type='int' AND column_type LIKE '%unsigned%';
    IF n<>3 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing prerequisite key types are missing.'; END IF;
    SELECT COUNT(*) INTO n FROM information_schema.columns WHERE table_schema=DATABASE()
      AND ((table_name='billing' AND column_name IN ('academic_term_id','assessment_term_key')) OR (table_name='billing_items' AND column_name IN ('fee_group_version_id','fee_breakdown_line_id','billing_student_id','billing_academic_term_id','category_code_snapshot','fee_catalog_group_id_snapshot','group_name_snapshot','behavior_snapshot','allocation_priority_snapshot','line_order_snapshot','excluded_from_enrollment_priority_snapshot')));
    IF n<>13 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing requires snapshot migration C.'; END IF;
    SELECT COUNT(*) INTO n FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name IN ('trg_billing_items_snapshot_immutable','trg_otfl_no_update','trg_otfl_no_delete');
    IF n<>3 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing requires immutable snapshot and One-Time guards.'; END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('ready_billing_runs','ready_billing_assignments','ready_billing_student_states','ready_billing_events');
    IF n<>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing migration already or partly applied.'; END IF;
END//
DELIMITER ;
SELECT 'READY_BILLING_PREFLIGHT_PASS' result;
