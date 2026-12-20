-- Phase 3B (Payment Concern Rebuild & Bank Reconciliation Integration) — Additive Forward Migration
-- MariaDB 10.4+ / 11.8.8 compatible. Strictly preserves original payment_concerns, payments, and bank_statement_rows records.
-- LOCAL allowlisted test schemas ONLY until explicit owner production cutover approval.
DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'payment_concern_rebuild_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment Concern Phase 3B migration refused outside local allowlisted Payment test database.';
    END IF;
END//
DELIMITER ;

-- 1. Metadata-only ENUM append on payment_concerns.ocr_status for Manual Scan Only default
ALTER TABLE `payment_concerns`
    MODIFY COLUMN `ocr_status` ENUM('Processing','Completed','Failed','Not Scanned') NOT NULL DEFAULT 'Not Scanned';

-- 2. Authoritative 1-to-1 Payment Concern Workflow & Strict Claimed-vs-Verified Separation
CREATE TABLE `payment_concern_workflows` (
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `student_number_snapshot` VARCHAR(50) NOT NULL,
    `concern_category` ENUM(
        'Payment Not Reflected',
        'Incorrect Payment Amount',
        'Duplicate Payment',
        'Incorrect Payment Allocation',
        'Missing or Invalid Payment Reference',
        'Bank Transfer Verification',
        'Other Payment-Related Concerns'
    ) NOT NULL,
    `hellomoney_reference` VARCHAR(120) NOT NULL,
    `claimed_aub_reference` VARCHAR(120) DEFAULT NULL,
    `claimed_payment_date` DATE NOT NULL,
    `claimed_amount` DECIMAL(12,2) NOT NULL,
    `concern_description` TEXT NOT NULL,
    `has_proof_attachment` TINYINT(1) NOT NULL DEFAULT 0,
    `workflow_status` ENUM(
        'Submitted',
        'Under Review',
        'Waiting for Student',
        'Waiting for Bank Verification',
        'Needs Manual Verification',
        'Resolved',
        'Rejected'
    ) NOT NULL DEFAULT 'Submitted',
    `assigned_staff_id` INT(10) UNSIGNED DEFAULT NULL,
    `queued_at` DATETIME DEFAULT NULL,
    `is_duplicate_flagged` TINYINT(1) NOT NULL DEFAULT 0,
    `is_escalated` TINYINT(1) NOT NULL DEFAULT 0,
    `escalated_by` INT(10) UNSIGNED DEFAULT NULL,
    `escalated_at` DATETIME DEFAULT NULL,
    `escalation_reason` TEXT DEFAULT NULL,
    `verified_amount` DECIMAL(12,2) DEFAULT NULL,
    `verified_payment_date` DATE DEFAULT NULL,
    `verified_aub_reference` VARCHAR(120) DEFAULT NULL,
    `linked_bank_row_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `verified_payment_channel` VARCHAR(50) DEFAULT NULL,
    `verification_notes` TEXT DEFAULT NULL,
    `verified_by` INT(10) UNSIGNED DEFAULT NULL,
    `verified_at` DATETIME DEFAULT NULL,
    `ocr_manual_scan_count` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `ocr_last_scanned_at` DATETIME DEFAULT NULL,
    `applied_billing_id` INT(10) UNSIGNED DEFAULT NULL,
    `applied_payment_id` INT(10) UNSIGNED DEFAULT NULL,
    `correction_request_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `requires_bank_verification` TINYINT(1) NOT NULL DEFAULT 1,
    `requires_financial_action` TINYINT(1) NOT NULL DEFAULT 0,
    `resolution_summary` TEXT DEFAULT NULL,
    `resolved_by` INT(10) UNSIGNED DEFAULT NULL,
    `resolved_at` DATETIME DEFAULT NULL,
    `last_resolution_summary` TEXT DEFAULT NULL,
    `last_resolved_at` DATETIME DEFAULT NULL,
    `rejection_reason` TEXT DEFAULT NULL,
    `rejected_by` INT(10) UNSIGNED DEFAULT NULL,
    `rejected_at` DATETIME DEFAULT NULL,
    `reopen_count` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`concern_id`),
    KEY `idx_pcw_status_assigned` (`workflow_status`, `assigned_staff_id`),
    KEY `idx_pcw_unassigned_fifo` (`assigned_staff_id`, `queued_at`, `concern_id`),
    KEY `idx_pcw_hellomoney_ref` (`hellomoney_reference`),
    KEY `idx_pcw_linked_bank_row` (`linked_bank_row_id`),
    KEY `idx_pcw_correction_req` (`correction_request_id`),
    CONSTRAINT `chk_pcw_claimed_amount_pos` CHECK (`claimed_amount` > 0.00),
    CONSTRAINT `chk_pcw_verified_amount_pos` CHECK (`verified_amount` IS NULL OR `verified_amount` > 0.00),
    CONSTRAINT `fk_pcw_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcw_bank_row` FOREIGN KEY (`linked_bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcw_applied_billing` FOREIGN KEY (`applied_billing_id`) REFERENCES `billing` (`billing_id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcw_applied_payment` FOREIGN KEY (`applied_payment_id`) REFERENCES `payments` (`payment_id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcw_correction_request` FOREIGN KEY (`correction_request_id`) REFERENCES `billing_correction_requests` (`correction_request_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Duplicate HelloMoney Reference Allow+Flag Links
CREATE TABLE `payment_concern_duplicate_links` (
    `duplicate_link_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `related_concern_id` INT(10) UNSIGNED NOT NULL,
    `shared_hellomoney_reference` VARCHAR(120) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`duplicate_link_id`),
    UNIQUE KEY `uq_pcdl_pair` (`concern_id`, `related_concern_id`),
    KEY `idx_pcdl_related` (`related_concern_id`),
    KEY `idx_pcdl_ref` (`shared_hellomoney_reference`),
    CONSTRAINT `fk_pcdl_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcdl_related` FOREIGN KEY (`related_concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Staff Availability Tracking (Available / Busy / Offline)
CREATE TABLE `payment_concern_staff_availability` (
    `staff_user_id` INT(10) UNSIGNED NOT NULL,
    `staff_name` VARCHAR(150) NOT NULL,
    `role_key` VARCHAR(64) NOT NULL DEFAULT 'accounting_officer',
    `availability_status` ENUM('Available','Busy','Offline') NOT NULL DEFAULT 'Offline',
    `updated_by` INT(10) UNSIGNED DEFAULT NULL,
    `is_admin_override` TINYINT(1) NOT NULL DEFAULT 0,
    `override_reason` VARCHAR(255) DEFAULT NULL,
    `last_status_change_at` DATETIME NOT NULL,
    `last_session_activity_at` DATETIME DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`staff_user_id`),
    KEY `idx_pcsa_status_role` (`availability_status`, `role_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Append-Only Assignment & Reassignment History
CREATE TABLE `payment_concern_assignments` (
    `assignment_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `previous_handler_id` INT(10) UNSIGNED DEFAULT NULL,
    `new_handler_id` INT(10) UNSIGNED DEFAULT NULL,
    `assignment_type` ENUM('AUTO_SINGLE','AUTO_LOWEST_LOAD','QUEUED_UNASSIGNED','FIFO_WAKEUP','MANUAL_REASSIGN') NOT NULL,
    `assigned_by` INT(10) UNSIGNED DEFAULT NULL,
    `reason` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`assignment_id`),
    KEY `idx_pca_concern_time` (`concern_id`, `created_at`),
    KEY `idx_pca_new_handler` (`new_handler_id`),
    CONSTRAINT `fk_pca_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Append-Only Chronological Activity Timeline
CREATE TABLE `payment_concern_timeline_events` (
    `event_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `event_type` VARCHAR(64) NOT NULL,
    `actor_user_id` INT(10) UNSIGNED DEFAULT NULL,
    `actor_role` VARCHAR(64) DEFAULT NULL,
    `previous_status` VARCHAR(64) DEFAULT NULL,
    `new_status` VARCHAR(64) DEFAULT NULL,
    `summary` VARCHAR(500) NOT NULL,
    `metadata_json` LONGTEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`event_id`),
    KEY `idx_pcte_concern_event` (`concern_id`, `event_id`),
    KEY `idx_pcte_type` (`event_type`),
    CONSTRAINT `fk_pcte_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. 3-Business-Day SLA Tracking with Pause/Resume & Separate Wait Timers
CREATE TABLE `payment_concern_sla_tracking` (
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `target_business_days` TINYINT(3) UNSIGNED NOT NULL DEFAULT 3,
    `started_at` DATETIME NOT NULL,
    `sla_due_at` DATETIME NOT NULL,
    `is_paused` TINYINT(1) NOT NULL DEFAULT 0,
    `pause_reason` ENUM('WAITING_STUDENT','WAITING_BANK') DEFAULT NULL,
    `paused_at` DATETIME DEFAULT NULL,
    `waiting_student_seconds` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
    `waiting_bank_seconds` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
    `total_paused_seconds` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
    `completed_at` DATETIME DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`concern_id`),
    KEY `idx_pcst_due_active` (`completed_at`, `is_paused`, `sla_due_at`),
    CONSTRAINT `fk_pcst_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Append-Only Bank Statement Import Retry Alerts
CREATE TABLE `payment_concern_bank_match_alerts` (
    `alert_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `statement_id` INT(10) UNSIGNED NOT NULL,
    `match_outcome` ENUM('UNIQUE_MATCH','AMBIGUOUS_MATCH','NO_MATCH') NOT NULL,
    `candidate_count` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `candidate_bank_row_ids_json` TEXT DEFAULT NULL,
    `notified_staff_id` INT(10) UNSIGNED DEFAULT NULL,
    `message` VARCHAR(500) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`alert_id`),
    KEY `idx_pcbma_concern` (`concern_id`, `created_at`),
    KEY `idx_pcbma_statement` (`statement_id`),
    CONSTRAINT `fk_pcbma_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcbma_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Six Append-Only Immutability Triggers
DELIMITER //
CREATE TRIGGER `trg_pca_no_update` BEFORE UPDATE ON `payment_concern_assignments`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_assignments is append-only; updates are forbidden.';
END//

CREATE TRIGGER `trg_pca_no_delete` BEFORE DELETE ON `payment_concern_assignments`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_assignments is append-only; deletes are forbidden.';
END//

CREATE TRIGGER `trg_pcte_no_update` BEFORE UPDATE ON `payment_concern_timeline_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_timeline_events is append-only; updates are forbidden.';
END//

CREATE TRIGGER `trg_pcte_no_delete` BEFORE DELETE ON `payment_concern_timeline_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_timeline_events is append-only; deletes are forbidden.';
END//

CREATE TRIGGER `trg_pcbma_no_update` BEFORE UPDATE ON `payment_concern_bank_match_alerts`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_bank_match_alerts is append-only; updates are forbidden.';
END//

CREATE TRIGGER `trg_pcbma_no_delete` BEFORE DELETE ON `payment_concern_bank_match_alerts`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_bank_match_alerts is append-only; deletes are forbidden.';
END//
DELIMITER ;
