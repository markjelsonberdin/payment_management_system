-- Phase 2C (OR-05): Empty-table rollback only. NEVER delete revision/workflow history to enable rollback.
DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'ready_billing_workflow_test',
        'ready_billing_migration_test',
        'ready_billing_api_test',
        'ready_billing_race_test',
        'ready_billing_or05_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 rollback refused: local allowlisted Payment test database required.';
    END IF;
    IF (SELECT COUNT(*) FROM ready_billing_run_revisions) > 0
       OR (SELECT COUNT(*) FROM ready_billing_runs WHERE status NOT IN ('Running','Completed','CompletedWithExceptions') OR parent_run_id IS NOT NULL OR approved_by IS NOT NULL) > 0
       OR (SELECT COUNT(*) FROM ready_billing_assignments WHERE status = 'Returned') > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 rollback refused: OR-05 workflow or revision history exists.';
    END IF;
END//
DELIMITER ;

DROP TRIGGER trg_ready_run_revisions_no_delete;
DROP TRIGGER trg_ready_run_revisions_no_update;
DROP TABLE ready_billing_run_revisions;

ALTER TABLE ready_billing_assignments
    DROP CONSTRAINT ck_ready_return_remarks,
    DROP COLUMN returned_at,
    DROP COLUMN returned_by,
    DROP COLUMN return_remarks,
    MODIFY COLUMN status ENUM('Pending','Processing','Held','Billed','NoChange','NeedsAttention') NOT NULL DEFAULT 'Pending';

ALTER TABLE ready_billing_runs
    DROP FOREIGN KEY fk_ready_run_parent,
    DROP INDEX ix_ready_run_status_submitted,
    DROP INDEX ix_ready_run_parent,
    DROP COLUMN summary_json,
    DROP COLUMN duplicate_report_json,
    DROP COLUMN eligibility_cutoff_at,
    DROP COLUMN source_retrieved_at,
    DROP COLUMN cancellation_reason,
    DROP COLUMN cancelled_at,
    DROP COLUMN cancelled_by,
    DROP COLUMN return_remarks,
    DROP COLUMN returned_at,
    DROP COLUMN returned_by,
    DROP COLUMN approved_at,
    DROP COLUMN approved_by_name_snapshot,
    DROP COLUMN approved_by,
    DROP COLUMN expires_at,
    DROP COLUMN submitted_at,
    DROP COLUMN submitted_by_name_snapshot,
    DROP COLUMN submitted_by,
    DROP COLUMN revision_no,
    DROP COLUMN parent_run_id,
    MODIFY COLUMN status ENUM('Running','Completed','CompletedWithExceptions') NOT NULL DEFAULT 'Running';

SELECT 'READY_BILLING_OR05_ROLLBACK_PASS' result;
