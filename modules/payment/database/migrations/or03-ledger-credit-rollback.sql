-- Phase 2D (OR-03 + G-3): Empty-table rollback only. NEVER delete posted financial adjustments or student credit.
DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'or03_ledger_credit_test',
        'ready_billing_workflow_test',
        'ready_billing_api_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit rollback refused: local allowlisted Payment test database required.';
    END IF;
    IF (SELECT COUNT(*) FROM student_credit_ledger)
     + (SELECT COUNT(*) FROM billing_allocation_reversals)
     + (SELECT COUNT(*) FROM billing_adjustments) > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit rollback refused: posted adjustments or student credit rows exist.';
    END IF;
END//
DELIMITER ;

DROP TRIGGER trg_student_credit_no_delete;
DROP TRIGGER trg_student_credit_no_update;
DROP TRIGGER trg_billing_alloc_reversals_no_delete;
DROP TRIGGER trg_billing_alloc_reversals_no_update;
DROP TRIGGER trg_billing_adjustments_no_delete;
DROP TRIGGER trg_billing_adjustments_no_update;

DROP TABLE student_credit_ledger;
DROP TABLE billing_allocation_reversals;
DROP TABLE billing_adjustments;

SELECT 'OR03_LEDGER_CREDIT_ROLLBACK_PASS' result;
