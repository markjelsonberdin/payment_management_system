-- ============================================================================
-- SMS2 PMS — Stage C Additive Payment DB Migration (Production-Safe)
-- Target DB: payment_db (HostForge Production: hf_db_bfim0j6t)
-- Purpose: Add Maker-Checker request queue for Student Credit Applications
--          (Officer -> Manager) and Student Credit Refunds (Cashier -> Manager -> Cashier).
-- Safe to run multiple times (CREATE TABLE IF NOT EXISTS; zero destructive statements).
-- ============================================================================

CREATE TABLE IF NOT EXISTS `student_credit_requests` (
  `request_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `idempotency_key` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_type` enum('CREDIT_APPLICATION','CREDIT_REFUND') NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `target_billing_id` int(10) unsigned DEFAULT NULL,
  `target_billing_item_id` int(10) unsigned DEFAULT NULL,
  `reference_number` varchar(120) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `requested_by` int(10) unsigned NOT NULL,
  `requested_role` varchar(40) NOT NULL,
  `status` enum('PendingManagerReview','Approved','Rejected','Executed') NOT NULL DEFAULT 'PendingManagerReview',
  `reviewed_by` int(10) unsigned DEFAULT NULL,
  `decision_remarks` varchar(500) DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `executed_by` int(10) unsigned DEFAULT NULL,
  `execution_reference` varchar(120) DEFAULT NULL,
  `executed_at` datetime DEFAULT NULL,
  `credit_entry_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`request_id`),
  UNIQUE KEY `uq_student_credit_req_idem` (`idempotency_key`),
  KEY `ix_student_credit_req_status` (`status`,`request_type`,`created_at`),
  KEY `ix_student_credit_req_student` (`student_id`,`status`),
  KEY `ix_student_credit_req_requester` (`requested_by`,`created_at`),
  KEY `fk_student_credit_req_billing` (`target_billing_id`),
  KEY `fk_student_credit_req_item` (`target_billing_item_id`),
  KEY `fk_student_credit_req_entry` (`credit_entry_id`),
  CONSTRAINT `fk_student_credit_req_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `fk_student_credit_req_billing` FOREIGN KEY (`target_billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_student_credit_req_item` FOREIGN KEY (`target_billing_item_id`) REFERENCES `billing_items` (`billing_item_id`),
  CONSTRAINT `fk_student_credit_req_entry` FOREIGN KEY (`credit_entry_id`) REFERENCES `student_credit_ledger` (`credit_entry_id`),
  CONSTRAINT `ck_student_credit_req_amount` CHECK (`amount` > 0),
  CONSTRAINT `ck_student_credit_req_reason` CHECK (char_length(trim(`reason`)) > 0),
  CONSTRAINT `ck_student_credit_req_app_target` CHECK (`request_type` <> 'CREDIT_APPLICATION' or (`target_billing_id` is not null and `target_billing_item_id` is not null)),
  CONSTRAINT `ck_student_credit_req_maker_checker` CHECK (`reviewed_by` is null or `reviewed_by` <> `requested_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
