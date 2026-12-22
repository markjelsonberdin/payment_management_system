-- Phase 3C (Bank Reconciliation Rebuild) — Rollback Script
-- LOCAL allowlisted test schemas ONLY.
DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'bank_reconciliation_rebuild_test',
        'payment_concern_rebuild_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank Reconciliation Phase 3C rollback refused outside local allowlisted Payment test database.';
    END IF;
END//
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_brev_no_delete`;
DROP TRIGGER IF EXISTS `trg_brev_no_update`;
DROP TRIGGER IF EXISTS `trg_bsr_no_delete`;
DROP TRIGGER IF EXISTS `trg_bsr_immutable_import_fields`;

DROP TABLE IF EXISTS `bank_reconciliation_events`;
DROP TABLE IF EXISTS `bank_reconciliation_exceptions`;
DROP TABLE IF EXISTS `bank_statement_row_concerns`;

UPDATE `bank_statement_rows`
SET `status` = CASE
    WHEN `status` IN ('Suggested','Exception','Discrepancy') THEN 'Unmatched'
    WHEN `status` = 'Not Applicable' THEN 'Ignored'
    ELSE `status`
END;

ALTER TABLE `bank_statement_rows`
    DROP FOREIGN KEY `fk_bank_statement_rows_statement`,
    DROP FOREIGN KEY `fk_bank_row_concern`,
    DROP INDEX `uq_bsr_row_fingerprint`,
    DROP INDEX `idx_bsr_statement_status`,
    DROP INDEX `idx_bsr_date_amount`,
    DROP INDEX `idx_bank_row_concern`;

ALTER TABLE `bank_statement_rows`
    DROP COLUMN `not_applicable_at`,
    DROP COLUMN `not_applicable_by`,
    DROP COLUMN `not_applicable_reason`,
    DROP COLUMN `discrepancy_resolved_at`,
    DROP COLUMN `discrepancy_amount`,
    DROP COLUMN `has_amount_discrepancy`,
    DROP COLUMN `match_target_type`,
    DROP COLUMN `near_duplicate_notes`,
    DROP COLUMN `near_duplicate_of_row_id`,
    DROP COLUMN `is_near_duplicate`,
    DROP COLUMN `row_fingerprint`,
    MODIFY COLUMN `status` ENUM('Unmatched','Matched','Ignored') DEFAULT 'Unmatched',
    ADD UNIQUE KEY `uq_bank_row_concern` (`matched_concern_id`),
    ADD CONSTRAINT `fk_bank_row_concern` FOREIGN KEY (`matched_concern_id`) REFERENCES `payment_concerns` (`concern_id`),
    ADD CONSTRAINT `fk_bank_statement_rows_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON DELETE CASCADE;

UPDATE `bank_statements`
SET `status` = 'Processed'
WHERE `status` IN ('In Progress','Completed','Reopened');

ALTER TABLE `bank_statements`
    DROP COLUMN `reopen_count`,
    DROP COLUMN `reopened_at`,
    DROP COLUMN `reopened_by`,
    DROP COLUMN `completed_at`,
    DROP COLUMN `completed_by`,
    DROP COLUMN `near_duplicate_count`,
    DROP COLUMN `skipped_duplicate_count`,
    MODIFY COLUMN `status` ENUM('Pending','Processed','Failed') DEFAULT 'Pending';
