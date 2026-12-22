-- Phase 3A (SS-BR-06, SS-BR-10, SS-BR-11): Read-only preflight check for School Sales Inventory Ledger,
-- Physical Return Inspections, and Daily Cash Closing & Reconciliation tables.
-- LOCAL allowlisted synthetic test schemas ONLY until explicit owner cutover authorization.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'school_sales_rebuild_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A refused: local allowlisted Payment test database required.';
    END IF;
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('school_sale_categories','school_sale_items','school_sale_item_variants','cash_sales')
        AND engine='InnoDB';
    IF n<>4 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A requires base School Sales catalog and cash_sales InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('school_sales_inventory','school_sales_inventory_movements','school_sales_return_inspections','school_sales_daily_closings','school_sales_closing_events');
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A tables already or partly exist.';
    END IF;
END//
DELIMITER ;
SELECT 'SCHOOL_SALES_PHASE3A_PREFLIGHT_PASS' result;
