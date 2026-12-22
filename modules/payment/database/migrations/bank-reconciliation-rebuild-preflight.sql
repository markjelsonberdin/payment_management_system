-- Phase 3C (Bank Reconciliation Rebuild): Read-only preflight check.
-- LOCAL allowlisted synthetic test schemas ONLY until explicit owner cutover authorization.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'bank_reconciliation_rebuild_test',
        'payment_concern_rebuild_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank Reconciliation Phase 3C refused: local allowlisted Payment test database required.';
    END IF;
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank Reconciliation Phase 3C requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('bank_statements','bank_statement_rows','payments','payment_concerns','students')
        AND engine='InnoDB';
    IF n<>5 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank Reconciliation Phase 3C requires base bank_statements, bank_statement_rows, payments, payment_concerns, and students InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('bank_statement_row_concerns','bank_reconciliation_exceptions','bank_reconciliation_events');
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank Reconciliation Phase 3C tables already or partly exist.';
    END IF;
END//
DELIMITER ;
SELECT 'BANK_RECON_PHASE3C_PREFLIGHT_PASS' result;
