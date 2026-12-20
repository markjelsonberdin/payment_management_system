-- Phase 3B (Payment Concern Rebuild & Bank Reconciliation Integration): Read-only preflight check.
-- LOCAL allowlisted synthetic test schemas ONLY until explicit owner cutover authorization.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'payment_concern_rebuild_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment Concern Phase 3B refused: local allowlisted Payment test database required.';
    END IF;
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment Concern Phase 3B requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN (
            'payment_concerns',
            'bank_statements',
            'bank_statement_rows',
            'payments',
            'billing',
            'billing_items',
            'billing_correction_requests',
            'students'
        )
        AND engine='InnoDB';
    IF n<>8 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment Concern Phase 3B requires base payment_concerns, bank_statements, bank_statement_rows, payments, billing, billing_items, billing_correction_requests, and students InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN (
            'payment_concern_workflows',
            'payment_concern_duplicate_links',
            'payment_concern_staff_availability',
            'payment_concern_assignments',
            'payment_concern_timeline_events',
            'payment_concern_sla_tracking',
            'payment_concern_bank_match_alerts'
        );
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment Concern Phase 3B tables already or partly exist.';
    END IF;
END//
DELIMITER ;
SELECT 'PAYMENT_CONCERN_PHASE3B_PREFLIGHT_PASS' result;
