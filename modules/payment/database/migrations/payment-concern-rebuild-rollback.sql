-- Phase 3B (Payment Concern Rebuild & Bank Reconciliation Integration) — Rollback Script
-- LOCAL allowlisted test schemas ONLY. Drops additive Phase 3B tables & triggers; restores ocr_status default.
DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'payment_concern_rebuild_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment Concern Phase 3B rollback refused outside local allowlisted Payment test database.';
    END IF;
END//
DELIMITER ;

DROP TRIGGER IF EXISTS `trg_pcbma_no_delete`;
DROP TRIGGER IF EXISTS `trg_pcbma_no_update`;
DROP TRIGGER IF EXISTS `trg_pcte_no_delete`;
DROP TRIGGER IF EXISTS `trg_pcte_no_update`;
DROP TRIGGER IF EXISTS `trg_pca_no_delete`;
DROP TRIGGER IF EXISTS `trg_pca_no_update`;

DROP TABLE IF EXISTS `payment_concern_bank_match_alerts`;
DROP TABLE IF EXISTS `payment_concern_sla_tracking`;
DROP TABLE IF EXISTS `payment_concern_timeline_events`;
DROP TABLE IF EXISTS `payment_concern_assignments`;
DROP TABLE IF EXISTS `payment_concern_staff_availability`;
DROP TABLE IF EXISTS `payment_concern_duplicate_links`;
DROP TABLE IF EXISTS `payment_concern_workflows`;

UPDATE `payment_concerns` SET `ocr_status` = 'Processing' WHERE `ocr_status` = 'Not Scanned';
ALTER TABLE `payment_concerns`
    MODIFY COLUMN `ocr_status` ENUM('Processing','Completed','Failed') DEFAULT 'Processing';
