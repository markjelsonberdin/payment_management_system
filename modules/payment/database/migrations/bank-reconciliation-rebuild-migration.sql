-- Phase 3C (Bank Reconciliation Rebuild) — Additive Forward Migration
-- MariaDB 10.4+ / 11.8.8 compatible. Preserves bank_statements and bank_statement_rows as canonical tables.
-- LOCAL allowlisted test schemas ONLY until explicit owner production cutover approval.
DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'bank_reconciliation_rebuild_test',
        'payment_concern_rebuild_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank Reconciliation Phase 3C migration refused outside local allowlisted Payment test database.';
    END IF;
END//
DELIMITER ;

-- 1. Extend bank_statements with completion, reopening, and import duplicate counters
ALTER TABLE `bank_statements`
    MODIFY COLUMN `status` ENUM('Pending','Processed','Failed','In Progress','Completed','Reopened') NOT NULL DEFAULT 'Pending',
    ADD COLUMN `skipped_duplicate_count` INT(10) UNSIGNED NOT NULL DEFAULT 0 AFTER `row_count`,
    ADD COLUMN `near_duplicate_count` INT(10) UNSIGNED NOT NULL DEFAULT 0 AFTER `skipped_duplicate_count`,
    ADD COLUMN `completed_by` INT(10) UNSIGNED DEFAULT NULL AFTER `near_duplicate_count`,
    ADD COLUMN `completed_at` DATETIME DEFAULT NULL AFTER `completed_by`,
    ADD COLUMN `reopened_by` INT(10) UNSIGNED DEFAULT NULL AFTER `completed_at`,
    ADD COLUMN `reopened_at` DATETIME DEFAULT NULL AFTER `reopened_by`,
    ADD COLUMN `reopen_count` INT(10) UNSIGNED NOT NULL DEFAULT 0 AFTER `reopened_at`;

-- 2. Extend bank_statement_rows: deterministic duplicate fingerprint, near-duplicate flag,
--    discrepancy fields, Not Applicable reason, non-cascading statement FK, and drop 1-to-1 concern UNIQUE lock
--    (Split DROP FOREIGN KEY and ADD CONSTRAINT into separate ALTER statements for MariaDB 10.4/11.8 compatibility)
ALTER TABLE `bank_statement_rows`
    DROP FOREIGN KEY `fk_bank_statement_rows_statement`,
    DROP FOREIGN KEY `fk_bank_row_concern`,
    DROP INDEX `uq_bank_row_concern`;

ALTER TABLE `bank_statement_rows`
    MODIFY COLUMN `status` ENUM('Unmatched','Matched','Ignored','Suggested','Exception','Discrepancy','Not Applicable') NOT NULL DEFAULT 'Unmatched',
    ADD COLUMN `row_fingerprint` CHAR(64) DEFAULT NULL AFTER `raw_row_data`,
    ADD COLUMN `is_near_duplicate` TINYINT(1) NOT NULL DEFAULT 0 AFTER `row_fingerprint`,
    ADD COLUMN `near_duplicate_of_row_id` BIGINT(20) UNSIGNED DEFAULT NULL AFTER `is_near_duplicate`,
    ADD COLUMN `near_duplicate_notes` VARCHAR(255) DEFAULT NULL AFTER `near_duplicate_of_row_id`,
    ADD COLUMN `match_target_type` ENUM('OFFICIAL_PAYMENT','PENDING_PAYMENT') DEFAULT NULL AFTER `matched_at`,
    ADD COLUMN `has_amount_discrepancy` TINYINT(1) NOT NULL DEFAULT 0 AFTER `match_target_type`,
    ADD COLUMN `discrepancy_amount` DECIMAL(12,2) DEFAULT NULL AFTER `has_amount_discrepancy`,
    ADD COLUMN `discrepancy_resolved_at` DATETIME DEFAULT NULL AFTER `discrepancy_amount`,
    ADD COLUMN `not_applicable_reason` VARCHAR(500) DEFAULT NULL AFTER `discrepancy_resolved_at`,
    ADD COLUMN `not_applicable_by` INT(10) UNSIGNED DEFAULT NULL AFTER `not_applicable_reason`,
    ADD COLUMN `not_applicable_at` DATETIME DEFAULT NULL AFTER `not_applicable_by`,
    ADD KEY `idx_bank_row_concern` (`matched_concern_id`),
    ADD KEY `idx_bsr_statement_status` (`statement_id`, `status`),
    ADD KEY `idx_bsr_date_amount` (`transaction_date`, `amount`),
    ADD CONSTRAINT `fk_bank_statement_rows_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    ADD CONSTRAINT `fk_bank_row_concern` FOREIGN KEY (`matched_concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE;

-- Backfill deterministic SHA-256 fingerprint for any pre-existing bank_statement_rows, then enforce UNIQUE NOT NULL
UPDATE `bank_statement_rows` r
INNER JOIN `bank_statements` s ON s.id = r.statement_id
SET r.row_fingerprint = SHA2(
    CONCAT_WS('|',
        UPPER(TRIM(s.source_bank)),
        r.transaction_date,
        COALESCE(TIME_FORMAT(r.transaction_time, '%H:%i:%s'), '00:00:00'),
        UPPER(TRIM(COALESCE(r.reference_number, ''))),
        CAST(r.amount AS CHAR),
        UPPER(TRIM(COALESCE(r.description, '')))
    ),
    256
)
WHERE r.row_fingerprint IS NULL;

ALTER TABLE `bank_statement_rows`
    MODIFY COLUMN `row_fingerprint` CHAR(64) NOT NULL,
    ADD UNIQUE KEY `uq_bsr_row_fingerprint` (`row_fingerprint`);

-- 3. Many-to-One Join Table: One Shared Bank Transaction <-> Multiple Payment Concerns (Rule D.7)
CREATE TABLE `bank_statement_row_concerns` (
    `link_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `bank_row_id` BIGINT(20) UNSIGNED NOT NULL,
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `linked_by` INT(10) UNSIGNED DEFAULT NULL,
    `link_source` ENUM('MANUAL_CONCERN','MANUAL_RECON','AUTO_IMPORT_RETRY') NOT NULL DEFAULT 'MANUAL_CONCERN',
    `notes` VARCHAR(500) DEFAULT NULL,
    `linked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`link_id`),
    UNIQUE KEY `uq_bsrc_row_concern` (`bank_row_id`, `concern_id`),
    KEY `idx_bsrc_concern` (`concern_id`),
    CONSTRAINT `fk_bsrc_bank_row` FOREIGN KEY (`bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_bsrc_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Backfill any existing legacy 1-to-1 matched_concern_id rows into bank_statement_row_concerns
INSERT IGNORE INTO `bank_statement_row_concerns` (`bank_row_id`, `concern_id`, `linked_by`, `link_source`, `notes`, `linked_at`)
SELECT `id`, `matched_concern_id`, `matched_by`, 'MANUAL_CONCERN', 'Migrated from legacy matched_concern_id', COALESCE(`matched_at`, CURRENT_TIMESTAMP)
FROM `bank_statement_rows`
WHERE `matched_concern_id` IS NOT NULL;

-- 4. Structured Reconciliation Exceptions Lifecycle Table (Rules C.1-C.8, E.1-E.2)
CREATE TABLE `bank_reconciliation_exceptions` (
    `exception_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `bank_row_id` BIGINT(20) UNSIGNED NOT NULL,
    `statement_id` INT(10) UNSIGNED NOT NULL,
    `exception_type` ENUM('UNMATCHED','AMOUNT_DISCREPANCY','NEAR_DUPLICATE','MULTIPLE_CANDIDATES') NOT NULL,
    `status` ENUM('Open','Investigating','Resolved','Not Applicable') NOT NULL DEFAULT 'Open',
    `related_payment_id` INT(10) UNSIGNED DEFAULT NULL,
    `expected_amount` DECIMAL(12,2) DEFAULT NULL,
    `bank_amount` DECIMAL(12,2) NOT NULL,
    `discrepancy_amount` DECIMAL(12,2) DEFAULT NULL,
    `investigation_notes` TEXT DEFAULT NULL,
    `resolution_notes` TEXT DEFAULT NULL,
    `resolved_by` INT(10) UNSIGNED DEFAULT NULL,
    `resolved_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`exception_id`),
    UNIQUE KEY `uq_bre_bank_row` (`bank_row_id`),
    KEY `idx_bre_statement_status` (`statement_id`, `status`),
    KEY `idx_bre_type_status` (`exception_type`, `status`),
    CONSTRAINT `fk_bre_bank_row` FOREIGN KEY (`bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_bre_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_bre_payment` FOREIGN KEY (`related_payment_id`) REFERENCES `payments` (`payment_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Append-Only Bank Reconciliation Audit Events Table (Rules E.5, F.2)
CREATE TABLE `bank_reconciliation_events` (
    `event_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `statement_id` INT(10) UNSIGNED DEFAULT NULL,
    `bank_row_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `exception_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `event_type` VARCHAR(64) NOT NULL,
    `actor_user_id` INT(10) UNSIGNED DEFAULT NULL,
    `actor_role` VARCHAR(64) DEFAULT NULL,
    `previous_status` VARCHAR(64) DEFAULT NULL,
    `new_status` VARCHAR(64) DEFAULT NULL,
    `reason` VARCHAR(500) DEFAULT NULL,
    `summary` VARCHAR(500) NOT NULL,
    `metadata_json` LONGTEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`event_id`),
    KEY `idx_brev_statement_event` (`statement_id`, `event_id`),
    KEY `idx_brev_row_event` (`bank_row_id`, `event_id`),
    KEY `idx_brev_type` (`event_type`),
    CONSTRAINT `fk_brev_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_brev_bank_row` FOREIGN KEY (`bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Four Immutability & Append-Only Triggers
DELIMITER //
CREATE TRIGGER `trg_bsr_immutable_import_fields` BEFORE UPDATE ON `bank_statement_rows`
FOR EACH ROW BEGIN
    IF OLD.statement_id <> NEW.statement_id
       OR OLD.transaction_date <> NEW.transaction_date
       OR NOT (OLD.transaction_time <=> NEW.transaction_time)
       OR NOT (OLD.reference_number <=> NEW.reference_number)
       OR NOT (OLD.description <=> NEW.description)
       OR OLD.amount <> NEW.amount
       OR NOT (OLD.raw_row_data <=> NEW.raw_row_data)
       OR OLD.row_fingerprint <> NEW.row_fingerprint THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Original imported bank_statement_rows fields are immutable.';
    END IF;
END//

CREATE TRIGGER `trg_bsr_no_delete` BEFORE DELETE ON `bank_statement_rows`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Imported bank_statement_rows records cannot be deleted.';
END//

CREATE TRIGGER `trg_brev_no_update` BEFORE UPDATE ON `bank_reconciliation_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='bank_reconciliation_events is append-only; updates are forbidden.';
END//

CREATE TRIGGER `trg_brev_no_delete` BEFORE DELETE ON `bank_reconciliation_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='bank_reconciliation_events is append-only; deletes are forbidden.';
END//
DELIMITER ;
