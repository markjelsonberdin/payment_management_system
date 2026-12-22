-- Phase 2C (OR-05): Read-only validation check for Ready-to-Bill Maker-Checker lifecycle migration.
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
    SELECT COUNT(*) INTO n FROM information_schema.columns
      WHERE table_schema=DATABASE()
        AND table_name='ready_billing_runs'
        AND column_name IN (
            'parent_run_id','revision_no','submitted_by','submitted_by_name_snapshot',
            'submitted_at','expires_at','approved_by','approved_by_name_snapshot',
            'approved_at','returned_by','returned_at','return_remarks',
            'cancelled_by','cancelled_at','cancellation_reason',
            'source_retrieved_at','eligibility_cutoff_at',
            'duplicate_report_json','summary_json'
        );
    IF n<>19 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 columns missing on ready_billing_runs.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.columns
      WHERE table_schema=DATABASE()
        AND table_name='ready_billing_assignments'
        AND column_name IN ('return_remarks','returned_by','returned_at');
    IF n<>3 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 columns missing on ready_billing_assignments.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name='ready_billing_run_revisions'
        AND engine='InnoDB';
    IF n<>1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='ready_billing_run_revisions InnoDB table missing.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.triggers
      WHERE trigger_schema=DATABASE()
        AND trigger_name IN ('trg_ready_run_revisions_no_update','trg_ready_run_revisions_no_delete')
        AND action_timing='BEFORE'
        AND event_object_table='ready_billing_run_revisions';
    IF n<>2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='ready_billing_run_revisions append-only triggers missing.';
    END IF;
END//
DELIMITER ;
SELECT 'READY_BILLING_OR05_VALIDATION_PASS' result;
