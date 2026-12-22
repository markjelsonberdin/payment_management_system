-- Phase 3A: Empty-table rollback only. NEVER delete inventory movements, inspections, or daily closings.
DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'school_sales_rebuild_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A rollback refused: local allowlisted Payment test database required.';
    END IF;
    IF (SELECT COUNT(*) FROM school_sales_inventory)
     + (SELECT COUNT(*) FROM school_sales_inventory_movements)
     + (SELECT COUNT(*) FROM school_sales_return_inspections)
     + (SELECT COUNT(*) FROM school_sales_daily_closings)
     + (SELECT COUNT(*) FROM school_sales_closing_events) > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A rollback refused: inventory or closing history exists.';
    END IF;
END//
DELIMITER ;

DROP TRIGGER trg_ss_closing_events_no_delete;
DROP TRIGGER trg_ss_closing_events_no_update;
DROP TRIGGER trg_ss_return_inspections_no_delete;
DROP TRIGGER trg_ss_return_inspections_no_update;
DROP TRIGGER trg_ss_inv_movements_no_delete;
DROP TRIGGER trg_ss_inv_movements_no_update;

DROP TABLE school_sales_closing_events;
DROP TABLE school_sales_daily_closings;
DROP TABLE school_sales_return_inspections;
DROP TABLE school_sales_inventory_movements;
DROP TABLE school_sales_inventory;

SELECT 'SCHOOL_SALES_PHASE3A_ROLLBACK_PASS' result;
