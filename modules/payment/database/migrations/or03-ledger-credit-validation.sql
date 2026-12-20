-- Phase 2D (OR-03 + G-3): Read-only validation check for OR-03 adjustments & Student Credit ledger.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'or03_ledger_credit_test',
        'ready_billing_workflow_test',
        'ready_billing_api_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit validation refused: local allowlisted Payment test database required.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN (
            'billing_correction_requests','billing_correction_request_events','billing_adjustment_intents',
            'billing_adjustments','billing_allocation_reversals','student_credit_ledger'
        )
        AND engine='InnoDB';
    IF n<>6 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit requires six InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.triggers
      WHERE trigger_schema=DATABASE()
        AND trigger_name IN (
            'trg_billing_adjustments_no_update','trg_billing_adjustments_no_delete',
            'trg_billing_alloc_reversals_no_update','trg_billing_alloc_reversals_no_delete',
            'trg_student_credit_no_update','trg_student_credit_no_delete'
        )
        AND action_timing='BEFORE';
    IF n<>6 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 append-only triggers missing.';
    END IF;
END//
DELIMITER ;
SELECT 'OR03_LEDGER_CREDIT_VALIDATION_PASS' result;
