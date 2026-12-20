-- Phase 3A: Read-only validation for School Sales Inventory, Return Inspections, and Daily Cash Closing.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'school_sales_rebuild_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A validation refused: local allowlisted Payment test database required.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('school_sales_inventory','school_sales_inventory_movements','school_sales_return_inspections','school_sales_daily_closings','school_sales_closing_events')
        AND engine='InnoDB';
    IF n<>5 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A requires five InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.triggers
      WHERE trigger_schema=DATABASE()
        AND trigger_name IN (
            'trg_ss_inv_movements_no_update','trg_ss_inv_movements_no_delete',
            'trg_ss_return_inspections_no_update','trg_ss_return_inspections_no_delete',
            'trg_ss_closing_events_no_update','trg_ss_closing_events_no_delete'
        )
        AND action_timing='BEFORE';
    IF n<>6 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A append-only triggers missing.';
    END IF;
END//
DELIMITER ;
SELECT 'SCHOOL_SALES_PHASE3A_VALIDATION_PASS' result;
