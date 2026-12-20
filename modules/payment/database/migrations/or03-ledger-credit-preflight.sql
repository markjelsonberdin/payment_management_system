-- Phase 2D (OR-03 + G-3): Read-only preflight check for OR-03 append-only adjustments,
-- allocation reversals, and Student Credit ledger migration.
-- LOCAL allowlisted synthetic test schemas ONLY until explicit production cutover authorization.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'or03_ledger_credit_test',
        'ready_billing_workflow_test',
        'ready_billing_api_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit migration refused: local allowlisted Payment test database required.';
    END IF;
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit migration requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('students','billing','billing_items','payments','payment_allocations')
        AND engine='InnoDB';
    IF n<>5 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit prerequisite InnoDB tables are missing.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('billing_adjustments','billing_allocation_reversals','student_credit_ledger');
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit tables already or partly exist.';
    END IF;
END//
DELIMITER ;
SELECT 'OR03_LEDGER_CREDIT_PREFLIGHT_PASS' result;
