
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `academic_calendar_lock` (
  `lock_id` tinyint(3) unsigned NOT NULL,
  PRIMARY KEY (`lock_id`),
  CONSTRAINT `chk_academic_calendar_lock_single` CHECK (`lock_id` = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
INSERT IGNORE INTO `academic_calendar_lock` (`lock_id`) VALUES (1);
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `academic_term_status_history` (
  `status_history_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `academic_term_id` int(10) unsigned NOT NULL,
  `from_status` enum('UPCOMING','OPEN','CLOSED','ARCHIVED') DEFAULT NULL,
  `to_status` enum('UPCOMING','OPEN','CLOSED','ARCHIVED') NOT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `actor_user_id` int(10) unsigned NOT NULL,
  `correlation_id` char(36) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`status_history_id`),
  KEY `idx_term_status_history_term` (`academic_term_id`,`created_at`),
  CONSTRAINT `fk_term_status_history_term` FOREIGN KEY (`academic_term_id`) REFERENCES `academic_terms` (`academic_term_id`),
  CONSTRAINT `chk_term_status_history_change` CHECK (`from_status` is null or `from_status` <> `to_status`),
  CONSTRAINT `chk_term_status_history_correlation` CHECK (char_length(`correlation_id`) = 36)
) ENGINE=InnoDB AUTO_INCREMENT=8793 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `academic_terms` (
  `academic_term_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `academic_year_id` int(10) unsigned NOT NULL,
  `semester_type` enum('1st','2nd','Summer') NOT NULL,
  `term_name` varchar(100) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `status` enum('UPCOMING','OPEN','CLOSED','ARCHIVED') NOT NULL DEFAULT 'UPCOMING',
  `opened_at` datetime DEFAULT NULL,
  `opened_by` int(10) unsigned DEFAULT NULL,
  `closed_at` datetime DEFAULT NULL,
  `closed_by` int(10) unsigned DEFAULT NULL,
  `close_reason` varchar(500) DEFAULT NULL,
  `not_assessed_confirmed` tinyint(1) DEFAULT NULL,
  `archived_at` datetime DEFAULT NULL,
  `archived_by` int(10) unsigned DEFAULT NULL,
  `archive_reason` varchar(500) DEFAULT NULL,
  `row_version` int(10) unsigned NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `open_marker` tinyint(3) unsigned GENERATED ALWAYS AS (case when `status` = 'OPEN' then 1 else NULL end) STORED,
  PRIMARY KEY (`academic_term_id`),
  UNIQUE KEY `uq_academic_terms_year_semester` (`academic_year_id`,`semester_type`),
  UNIQUE KEY `uq_academic_terms_single_open` (`open_marker`),
  KEY `idx_academic_terms_dates` (`start_date`,`end_date`),
  KEY `idx_academic_terms_status` (`status`),
  CONSTRAINT `fk_academic_terms_year` FOREIGN KEY (`academic_year_id`) REFERENCES `academic_years` (`academic_year_id`),
  CONSTRAINT `chk_academic_terms_dates` CHECK (`end_date` > `start_date`),
  CONSTRAINT `chk_academic_terms_name` CHECK (char_length(trim(`term_name`)) > 0),
  CONSTRAINT `chk_academic_terms_open_pair` CHECK (`opened_at` is null = (`opened_by` is null)),
  CONSTRAINT `chk_academic_terms_close_pair` CHECK (`closed_at` is null = (`closed_by` is null)),
  CONSTRAINT `chk_academic_terms_archive_pair` CHECK (`archived_at` is null = (`archived_by` is null)),
  CONSTRAINT `chk_academic_terms_state` CHECK (`status` = 'UPCOMING' and `opened_at` is null and `closed_at` is null and `archived_at` is null or `status` = 'OPEN' and `opened_at` is not null and `closed_at` is null and `archived_at` is null or `status` = 'CLOSED' and `opened_at` is not null and `closed_at` is not null and `archived_at` is null and `close_reason` is not null and char_length(trim(`close_reason`)) > 0 or `status` = 'ARCHIVED' and `archived_at` is not null and `archive_reason` is not null and char_length(trim(`archive_reason`)) > 0 and (`opened_at` is null and `closed_at` is null or `opened_at` is not null and `closed_at` is not null and `close_reason` is not null and char_length(trim(`close_reason`)) > 0))
) ENGINE=InnoDB AUTO_INCREMENT=6258 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `academic_years` (
  `academic_year_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ay_code` char(9) NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `archived_at` datetime DEFAULT NULL,
  `archived_by` int(10) unsigned DEFAULT NULL,
  `archive_reason` varchar(500) DEFAULT NULL,
  `row_version` int(10) unsigned NOT NULL DEFAULT 1,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`academic_year_id`),
  UNIQUE KEY `uq_academic_years_code` (`ay_code`),
  KEY `idx_academic_years_dates` (`start_date`,`end_date`),
  CONSTRAINT `chk_academic_years_dates` CHECK (`end_date` > `start_date`),
  CONSTRAINT `chk_academic_years_code` CHECK (`ay_code` regexp '^[0-9]{4}-[0-9]{4}$'),
  CONSTRAINT `chk_academic_years_archive` CHECK (`archived_at` is null and `archived_by` is null and `archive_reason` is null or `archived_at` is not null and `archived_by` is not null and `archive_reason` is not null and char_length(trim(`archive_reason`)) > 0)
) ENGINE=InnoDB AUTO_INCREMENT=3355 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `bank_reconciliation_events` (
  `event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `statement_id` int(10) unsigned DEFAULT NULL,
  `bank_row_id` bigint(20) unsigned DEFAULT NULL,
  `exception_id` bigint(20) unsigned DEFAULT NULL,
  `event_type` varchar(64) NOT NULL,
  `actor_user_id` int(10) unsigned DEFAULT NULL,
  `actor_role` varchar(64) DEFAULT NULL,
  `previous_status` varchar(64) DEFAULT NULL,
  `new_status` varchar(64) DEFAULT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `summary` varchar(500) NOT NULL,
  `metadata_json` longtext DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`event_id`),
  KEY `idx_brev_statement_event` (`statement_id`,`event_id`),
  KEY `idx_brev_row_event` (`bank_row_id`,`event_id`),
  KEY `idx_brev_type` (`event_type`),
  CONSTRAINT `fk_brev_bank_row` FOREIGN KEY (`bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_brev_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_brev_no_update` BEFORE UPDATE ON `bank_reconciliation_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='bank_reconciliation_events is append-only; updates are forbidden.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_brev_no_delete` BEFORE DELETE ON `bank_reconciliation_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='bank_reconciliation_events is append-only; deletes are forbidden.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `bank_reconciliation_exceptions` (
  `exception_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `bank_row_id` bigint(20) unsigned NOT NULL,
  `statement_id` int(10) unsigned NOT NULL,
  `exception_type` enum('UNMATCHED','AMOUNT_DISCREPANCY','NEAR_DUPLICATE','MULTIPLE_CANDIDATES') NOT NULL,
  `status` enum('Open','Investigating','Resolved','Not Applicable') NOT NULL DEFAULT 'Open',
  `related_payment_id` int(10) unsigned DEFAULT NULL,
  `expected_amount` decimal(12,2) DEFAULT NULL,
  `bank_amount` decimal(12,2) NOT NULL,
  `discrepancy_amount` decimal(12,2) DEFAULT NULL,
  `investigation_notes` text DEFAULT NULL,
  `resolution_notes` text DEFAULT NULL,
  `resolved_by` int(10) unsigned DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`exception_id`),
  UNIQUE KEY `uq_bre_bank_row` (`bank_row_id`),
  KEY `idx_bre_statement_status` (`statement_id`,`status`),
  KEY `idx_bre_type_status` (`exception_type`,`status`),
  KEY `fk_bre_payment` (`related_payment_id`),
  CONSTRAINT `fk_bre_bank_row` FOREIGN KEY (`bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_bre_payment` FOREIGN KEY (`related_payment_id`) REFERENCES `payments` (`payment_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_bre_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `bank_statement_row_concerns` (
  `link_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `bank_row_id` bigint(20) unsigned NOT NULL,
  `concern_id` int(10) unsigned NOT NULL,
  `linked_by` int(10) unsigned DEFAULT NULL,
  `link_source` enum('MANUAL_CONCERN','MANUAL_RECON','AUTO_IMPORT_RETRY') NOT NULL DEFAULT 'MANUAL_CONCERN',
  `notes` varchar(500) DEFAULT NULL,
  `linked_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`link_id`),
  UNIQUE KEY `uq_bsrc_row_concern` (`bank_row_id`,`concern_id`),
  KEY `idx_bsrc_concern` (`concern_id`),
  CONSTRAINT `fk_bsrc_bank_row` FOREIGN KEY (`bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_bsrc_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `bank_statement_rows` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `statement_id` int(10) unsigned NOT NULL,
  `transaction_date` date NOT NULL,
  `transaction_time` time DEFAULT NULL,
  `reference_number` varchar(100) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL,
  `currency` varchar(10) DEFAULT 'PHP',
  `transaction_type` varchar(50) DEFAULT NULL,
  `status` enum('Unmatched','Matched','Ignored','Suggested','Exception','Discrepancy','Not Applicable') NOT NULL DEFAULT 'Unmatched',
  `matched_concern_id` int(10) unsigned DEFAULT NULL,
  `matched_payment_id` int(10) unsigned DEFAULT NULL,
  `matched_by` int(10) unsigned DEFAULT NULL,
  `matched_at` timestamp NULL DEFAULT NULL,
  `match_target_type` enum('OFFICIAL_PAYMENT','PENDING_PAYMENT') DEFAULT NULL,
  `has_amount_discrepancy` tinyint(1) NOT NULL DEFAULT 0,
  `discrepancy_amount` decimal(12,2) DEFAULT NULL,
  `discrepancy_resolved_at` datetime DEFAULT NULL,
  `not_applicable_reason` varchar(500) DEFAULT NULL,
  `not_applicable_by` int(10) unsigned DEFAULT NULL,
  `not_applicable_at` datetime DEFAULT NULL,
  `raw_row_data` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`raw_row_data`)),
  `row_fingerprint` char(64) NOT NULL,
  `is_near_duplicate` tinyint(1) NOT NULL DEFAULT 0,
  `near_duplicate_of_row_id` bigint(20) unsigned DEFAULT NULL,
  `near_duplicate_notes` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bsr_row_fingerprint` (`row_fingerprint`),
  UNIQUE KEY `uq_bank_row_payment` (`matched_payment_id`),
  KEY `idx_statement_id` (`statement_id`),
  KEY `idx_reference_number` (`reference_number`),
  KEY `idx_bank_row_concern` (`matched_concern_id`),
  KEY `idx_bsr_statement_status` (`statement_id`,`status`),
  KEY `idx_bsr_date_amount` (`transaction_date`,`amount`),
  CONSTRAINT `fk_bank_row_concern` FOREIGN KEY (`matched_concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_bank_row_payment` FOREIGN KEY (`matched_payment_id`) REFERENCES `payments` (`payment_id`),
  CONSTRAINT `fk_bank_statement_rows_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=125 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_bsr_immutable_import_fields` BEFORE UPDATE ON `bank_statement_rows`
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
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_bsr_no_delete` BEFORE DELETE ON `bank_statement_rows`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Imported bank_statement_rows records cannot be deleted.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `bank_statements` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `source_bank` varchar(50) NOT NULL,
  `filename` varchar(255) NOT NULL,
  `file_hash` varchar(64) NOT NULL,
  `uploaded_by` int(10) unsigned NOT NULL,
  `uploaded_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `status` enum('Pending','Processed','Failed','In Progress','Completed','Reopened') NOT NULL DEFAULT 'Pending',
  `row_count` int(11) DEFAULT 0,
  `skipped_duplicate_count` int(10) unsigned NOT NULL DEFAULT 0,
  `near_duplicate_count` int(10) unsigned NOT NULL DEFAULT 0,
  `completed_by` int(10) unsigned DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `reopened_by` int(10) unsigned DEFAULT NULL,
  `reopened_at` datetime DEFAULT NULL,
  `reopen_count` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_file_hash` (`file_hash`)
) ENGINE=InnoDB AUTO_INCREMENT=63 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing` (
  `billing_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `student_id` int(10) unsigned NOT NULL,
  `generated_by` int(10) unsigned DEFAULT NULL,
  `billing_type` enum('Enrollment','Assessment','Adjustment') NOT NULL,
  `academic_year` varchar(20) NOT NULL,
  `semester` enum('1st','2nd','Summer') NOT NULL,
  `academic_term_id` int(10) unsigned DEFAULT NULL,
  `assessment_term_key` int(10) unsigned GENERATED ALWAYS AS (case when `billing_type` in ('Enrollment','Assessment') then `academic_term_id` end) STORED,
  `total_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `discount_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `remaining_balance` decimal(10,2) NOT NULL DEFAULT 0.00,
  `billing_status` enum('Unpaid','Partial','Paid') DEFAULT 'Unpaid',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`billing_id`),
  UNIQUE KEY `uq_billing_one_assessment_per_term` (`student_id`,`assessment_term_key`),
  UNIQUE KEY `uq_billing_term_ref` (`billing_id`,`student_id`,`academic_term_id`),
  KEY `student_id` (`student_id`),
  KEY `generated_by` (`generated_by`),
  KEY `idx_billing_status` (`billing_status`),
  KEY `idx_billing_academic_term` (`academic_term_id`),
  CONSTRAINT `billing_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`)
) ENGINE=InnoDB AUTO_INCREMENT=5479 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_unicode_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_AUTO_VALUE_ON_ZERO' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `before_billing_insert` BEFORE INSERT ON `billing` FOR EACH ROW BEGIN
    
    SET NEW.remaining_balance = GREATEST(0, NEW.total_amount - NEW.discount_amount);
    
    IF NEW.remaining_balance <= 0 THEN
        SET NEW.billing_status = 'Paid';
    ELSE
        SET NEW.billing_status = 'Unpaid';
    END IF;
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing_adjustment_intents` (
  `adjustment_intent_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `correction_request_id` bigint(20) unsigned NOT NULL,
  `billing_item_id` int(10) unsigned NOT NULL,
  `billing_id` int(10) unsigned NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `original_amount` decimal(12,2) NOT NULL,
  `requested_amount` decimal(12,2) NOT NULL,
  `adjustment_delta` decimal(12,2) NOT NULL,
  `posting_status` enum('AwaitingLedgerIntegration','Posted','Cancelled') NOT NULL DEFAULT 'AwaitingLedgerIntegration',
  `posting_block_reason` varchar(500) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`adjustment_intent_id`),
  UNIQUE KEY `uq_billing_adjustment_intent_request` (`correction_request_id`),
  KEY `idx_billing_adjustment_intent_posting` (`posting_status`,`created_at`),
  KEY `fk_billing_adjustment_intent_item` (`billing_item_id`),
  KEY `fk_billing_adjustment_intent_billing` (`billing_id`),
  KEY `fk_billing_adjustment_intent_student` (`student_id`),
  CONSTRAINT `fk_billing_adjustment_intent_billing` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_billing_adjustment_intent_item` FOREIGN KEY (`billing_item_id`) REFERENCES `billing_items` (`billing_item_id`),
  CONSTRAINT `fk_billing_adjustment_intent_request` FOREIGN KEY (`correction_request_id`) REFERENCES `billing_correction_requests` (`correction_request_id`),
  CONSTRAINT `fk_billing_adjustment_intent_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing_adjustments` (
  `adjustment_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `posting_group_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `correction_request_id` bigint(20) unsigned NOT NULL,
  `billing_item_id` int(10) unsigned NOT NULL,
  `billing_id` int(10) unsigned NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `adjustment_type` enum('DEBIT','CREDIT') NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `business_reference` varchar(120) NOT NULL,
  `evidence_reference` varchar(120) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `requested_by` int(10) unsigned NOT NULL,
  `approved_by` int(10) unsigned NOT NULL,
  `posted_by` int(10) unsigned NOT NULL,
  `effective_posted_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`adjustment_id`),
  UNIQUE KEY `uq_billing_adj_business_ref` (`business_reference`),
  UNIQUE KEY `uq_billing_adj_group_item` (`posting_group_key`,`billing_item_id`,`adjustment_type`),
  KEY `ix_billing_adj_student_time` (`student_id`,`effective_posted_at`),
  KEY `ix_billing_adj_billing_time` (`billing_id`,`effective_posted_at`),
  KEY `ix_billing_adj_item_time` (`billing_item_id`,`effective_posted_at`),
  KEY `fk_billing_adj_request` (`correction_request_id`),
  CONSTRAINT `fk_billing_adj_billing` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_billing_adj_item` FOREIGN KEY (`billing_item_id`) REFERENCES `billing_items` (`billing_item_id`),
  CONSTRAINT `fk_billing_adj_request` FOREIGN KEY (`correction_request_id`) REFERENCES `billing_correction_requests` (`correction_request_id`),
  CONSTRAINT `fk_billing_adj_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `ck_billing_adj_amount` CHECK (`amount` > 0),
  CONSTRAINT `ck_billing_adj_maker_checker` CHECK (`requested_by` <> `approved_by`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_billing_adjustments_no_update BEFORE UPDATE ON billing_adjustments FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted billing adjustments are append only.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_billing_adjustments_no_delete BEFORE DELETE ON billing_adjustments FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted billing adjustments cannot be deleted.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing_allocation_reversals` (
  `reversal_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `posting_group_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `adjustment_id` bigint(20) unsigned NOT NULL,
  `billing_item_id` int(10) unsigned NOT NULL,
  `billing_id` int(10) unsigned NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `payment_allocation_id` int(10) unsigned DEFAULT NULL,
  `reversed_amount` decimal(12,2) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `effective_posted_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`reversal_id`),
  UNIQUE KEY `uq_alloc_rev_group_item` (`posting_group_key`,`billing_item_id`),
  KEY `ix_alloc_rev_item_time` (`billing_item_id`,`effective_posted_at`),
  KEY `ix_alloc_rev_student_time` (`student_id`,`effective_posted_at`),
  KEY `fk_alloc_rev_adjustment` (`adjustment_id`),
  KEY `fk_alloc_rev_billing` (`billing_id`),
  CONSTRAINT `fk_alloc_rev_adjustment` FOREIGN KEY (`adjustment_id`) REFERENCES `billing_adjustments` (`adjustment_id`),
  CONSTRAINT `fk_alloc_rev_billing` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_alloc_rev_item` FOREIGN KEY (`billing_item_id`) REFERENCES `billing_items` (`billing_item_id`),
  CONSTRAINT `fk_alloc_rev_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `ck_alloc_rev_amount` CHECK (`reversed_amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_billing_alloc_reversals_no_update BEFORE UPDATE ON billing_allocation_reversals FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted allocation reversals are append only.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_billing_alloc_reversals_no_delete BEFORE DELETE ON billing_allocation_reversals FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted allocation reversals cannot be deleted.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing_correction_request_events` (
  `correction_event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `correction_request_id` bigint(20) unsigned NOT NULL,
  `event_type` varchar(40) NOT NULL,
  `before_state` longtext DEFAULT NULL,
  `after_state` longtext NOT NULL,
  `reason` varchar(500) NOT NULL,
  `actor_user_id` int(10) unsigned NOT NULL,
  `actor_user_name` varchar(255) NOT NULL,
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`correction_event_id`),
  UNIQUE KEY `uq_billing_correction_event_correlation` (`correlation_id`),
  KEY `idx_billing_correction_events_request` (`correction_request_id`,`created_at`,`correction_event_id`),
  CONSTRAINT `fk_billing_correction_event_request` FOREIGN KEY (`correction_request_id`) REFERENCES `billing_correction_requests` (`correction_request_id`),
  CONSTRAINT `chk_billing_correction_event_json` CHECK ((`before_state` is null or json_valid(`before_state`)) and json_valid(`after_state`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing_correction_requests` (
  `correction_request_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `billing_item_id` int(10) unsigned NOT NULL,
  `billing_id` int(10) unsigned NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `correction_type` enum('AMOUNT_CHANGE') NOT NULL,
  `fee_name_snapshot` varchar(150) NOT NULL,
  `original_amount` decimal(12,2) NOT NULL,
  `original_paid_amount` decimal(12,2) NOT NULL,
  `original_remaining_amount` decimal(12,2) NOT NULL,
  `original_item_status` varchar(30) NOT NULL,
  `requested_amount` decimal(12,2) NOT NULL,
  `requested_delta` decimal(12,2) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `before_snapshot` longtext NOT NULL,
  `requested_after_snapshot` longtext NOT NULL,
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` enum('PendingManagerReview','ApprovedPendingPosting','Rejected','Stale') NOT NULL DEFAULT 'PendingManagerReview',
  `requested_by` int(10) unsigned NOT NULL,
  `requested_by_name` varchar(255) NOT NULL,
  `approved_by` int(10) unsigned DEFAULT NULL,
  `approved_by_name` varchar(255) DEFAULT NULL,
  `decision_reason` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `decided_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`correction_request_id`),
  UNIQUE KEY `uq_billing_correction_request_correlation` (`correlation_id`),
  KEY `idx_billing_correction_request_queue` (`status`,`created_at`,`correction_request_id`),
  KEY `idx_billing_correction_request_item` (`billing_item_id`,`status`),
  KEY `idx_billing_correction_request_actor` (`requested_by`,`created_at`),
  KEY `fk_billing_correction_request_billing` (`billing_id`),
  KEY `fk_billing_correction_request_student` (`student_id`),
  CONSTRAINT `fk_billing_correction_request_billing` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_billing_correction_request_item` FOREIGN KEY (`billing_item_id`) REFERENCES `billing_items` (`billing_item_id`),
  CONSTRAINT `fk_billing_correction_request_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `chk_billing_correction_request_json` CHECK (json_valid(`before_snapshot`) and json_valid(`requested_after_snapshot`)),
  CONSTRAINT `chk_billing_correction_request_amounts` CHECK (`original_amount` > 0 and `original_paid_amount` >= 0 and `original_remaining_amount` >= 0 and `requested_amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing_items` (
  `billing_item_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `billing_id` int(10) unsigned NOT NULL,
  `fee_id` int(10) unsigned NOT NULL,
  `fee_version_id` bigint(20) unsigned DEFAULT NULL,
  `fee_group_version_id` bigint(20) unsigned DEFAULT NULL,
  `fee_breakdown_line_id` bigint(20) unsigned DEFAULT NULL,
  `billing_student_id` int(10) unsigned DEFAULT NULL,
  `billing_academic_term_id` int(10) unsigned DEFAULT NULL,
  `category_code_snapshot` enum('ACADEMIC','NON_ACADEMIC') DEFAULT NULL,
  `fee_catalog_group_id_snapshot` int(10) unsigned DEFAULT NULL,
  `group_name_snapshot` varchar(100) DEFAULT NULL,
  `behavior_snapshot` enum('Standard','One-Time') DEFAULT NULL,
  `allocation_priority_snapshot` smallint(5) unsigned DEFAULT NULL,
  `line_order_snapshot` smallint(5) unsigned DEFAULT NULL,
  `excluded_from_enrollment_priority_snapshot` tinyint(1) DEFAULT NULL,
  `term_breakdown_key` int(10) unsigned GENERATED ALWAYS AS (case when `fee_breakdown_line_id` is not null then `fee_id` end) STORED,
  `fee_name` varchar(100) NOT NULL,
  `source_context` varchar(50) NOT NULL,
  `added_by` int(10) unsigned DEFAULT NULL,
  `added_at` datetime DEFAULT current_timestamp(),
  `amount` decimal(10,2) NOT NULL,
  `paid_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `remaining_amount` decimal(10,2) NOT NULL,
  `status` enum('Unpaid','Partial','Paid') DEFAULT 'Unpaid',
  PRIMARY KEY (`billing_item_id`),
  UNIQUE KEY `uq_billing_items_billing_fee_version` (`billing_id`,`fee_version_id`),
  UNIQUE KEY `uq_billing_items_student_term_breakdown` (`billing_student_id`,`billing_academic_term_id`,`term_breakdown_key`),
  UNIQUE KEY `uq_billing_items_ledger_ref` (`billing_item_id`,`billing_student_id`,`fee_id`),
  KEY `billing_id` (`billing_id`),
  KEY `fee_id` (`fee_id`),
  KEY `idx_billing_items_fee_version` (`fee_version_id`),
  KEY `idx_billing_items_billing_term_ref` (`billing_id`,`billing_student_id`,`billing_academic_term_id`),
  KEY `idx_billing_items_group_version` (`fee_group_version_id`),
  KEY `idx_billing_items_breakdown_line` (`fee_breakdown_line_id`),
  CONSTRAINT `billing_items_ibfk_2` FOREIGN KEY (`fee_id`) REFERENCES `fees` (`fee_id`),
  CONSTRAINT `fk_billing_items_billing` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_billing_items_billing_term` FOREIGN KEY (`billing_id`, `billing_student_id`, `billing_academic_term_id`) REFERENCES `billing` (`billing_id`, `student_id`, `academic_term_id`),
  CONSTRAINT `fk_billing_items_fee_version` FOREIGN KEY (`fee_version_id`) REFERENCES `fee_versions` (`fee_version_id`),
  CONSTRAINT `chk_billing_items_schedule_snapshot` CHECK (`fee_breakdown_line_id` is null and `fee_group_version_id` is null and `billing_student_id` is null and `billing_academic_term_id` is null and `category_code_snapshot` is null and `fee_catalog_group_id_snapshot` is null and `group_name_snapshot` is null and `behavior_snapshot` is null and `allocation_priority_snapshot` is null and `line_order_snapshot` is null and `excluded_from_enrollment_priority_snapshot` is null or `fee_breakdown_line_id` is not null and `fee_group_version_id` is not null and `billing_student_id` is not null and `billing_academic_term_id` is not null and `category_code_snapshot` is not null and `fee_catalog_group_id_snapshot` is not null and `group_name_snapshot` is not null and char_length(trim(`group_name_snapshot`)) > 0 and `fee_name` is not null and char_length(trim(`fee_name`)) > 0 and `behavior_snapshot` is not null and `line_order_snapshot` is not null and `line_order_snapshot` >= 1 and `excluded_from_enrollment_priority_snapshot` is not null and `excluded_from_enrollment_priority_snapshot` in (0,1) and `fee_version_id` is null and `amount` is not null and `amount` > 0)
) ENGINE=InnoDB AUTO_INCREMENT=7882 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_unicode_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_AUTO_VALUE_ON_ZERO' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `before_billing_items_insert` BEFORE INSERT ON `billing_items` FOR EACH ROW BEGIN
    
    IF NEW.paid_amount > NEW.amount THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Paid amount cannot exceed billing item amount.';
    END IF;

    
    SET NEW.remaining_amount = NEW.amount - NEW.paid_amount;

    
    IF NEW.remaining_amount <= 0 THEN
        SET NEW.status = 'Paid';
    ELSEIF NEW.paid_amount > 0 THEN
        SET NEW.status = 'Partial';
    ELSE
        SET NEW.status = 'Unpaid';
    END IF;
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_unicode_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_AUTO_VALUE_ON_ZERO' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `before_billing_items_update` BEFORE UPDATE ON `billing_items` FOR EACH ROW BEGIN
    DECLARE v_net_adj DECIMAL(12,2) DEFAULT 0.00;
    DECLARE v_reversed DECIMAL(12,2) DEFAULT 0.00;
    DECLARE v_credit_app DECIMAL(12,2) DEFAULT 0.00;
    DECLARE v_effective DECIMAL(12,2) DEFAULT 0.00;
    DECLARE v_net_paid DECIMAL(12,2) DEFAULT 0.00;

    SELECT COALESCE(SUM(CASE WHEN adjustment_type = 'DEBIT' THEN ABS(amount) ELSE -ABS(amount) END), 0.00)
      INTO v_net_adj
      FROM billing_adjustments
     WHERE billing_item_id = NEW.billing_item_id;

    SELECT COALESCE(SUM(reversed_amount), 0.00)
      INTO v_reversed
      FROM billing_allocation_reversals
     WHERE billing_item_id = NEW.billing_item_id;

    SELECT COALESCE(SUM(amount), 0.00)
      INTO v_credit_app
      FROM student_credit_ledger
     WHERE entry_type = 'CREDIT_APPLICATION'
       AND applied_billing_item_id = NEW.billing_item_id;

    SET v_effective = GREATEST(0.00, NEW.amount + v_net_adj);
    SET v_net_paid = GREATEST(0.00, NEW.paid_amount - v_reversed);

    IF (v_net_paid + v_credit_app) > v_effective THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Paid amount cannot exceed billing item amount.';
    END IF;

    SET NEW.remaining_amount = GREATEST(0.00, v_effective - v_net_paid - v_credit_app);

    IF NEW.remaining_amount <= 0 THEN
        SET NEW.status = 'Paid';
    ELSEIF (v_net_paid + v_credit_app) > 0 THEN
        SET NEW.status = 'Partial';
    ELSE
        SET NEW.status = 'Unpaid';
    END IF;
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_billing_items_snapshot_immutable BEFORE UPDATE ON billing_items FOR EACH ROW
BEGIN
    IF OLD.fee_breakdown_line_id IS NULL AND (NEW.fee_breakdown_line_id IS NOT NULL OR NEW.fee_group_version_id IS NOT NULL
        OR NEW.billing_student_id IS NOT NULL OR NEW.billing_academic_term_id IS NOT NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A legacy billing item cannot be turned into a fee schedule item.';
    END IF;
    IF OLD.fee_breakdown_line_id IS NOT NULL AND NOT (
           NEW.billing_id <=> OLD.billing_id AND NEW.fee_id <=> OLD.fee_id AND NEW.fee_version_id <=> OLD.fee_version_id
       AND NEW.fee_name <=> OLD.fee_name AND NEW.amount <=> OLD.amount
       AND NEW.fee_group_version_id <=> OLD.fee_group_version_id AND NEW.fee_breakdown_line_id <=> OLD.fee_breakdown_line_id
       AND NEW.billing_student_id <=> OLD.billing_student_id AND NEW.billing_academic_term_id <=> OLD.billing_academic_term_id
       AND NEW.category_code_snapshot <=> OLD.category_code_snapshot
       AND NEW.fee_catalog_group_id_snapshot <=> OLD.fee_catalog_group_id_snapshot
       AND NEW.group_name_snapshot <=> OLD.group_name_snapshot AND NEW.behavior_snapshot <=> OLD.behavior_snapshot
       AND NEW.allocation_priority_snapshot <=> OLD.allocation_priority_snapshot
       AND NEW.line_order_snapshot <=> OLD.line_order_snapshot
       AND NEW.excluded_from_enrollment_priority_snapshot <=> OLD.excluded_from_enrollment_priority_snapshot) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A fee schedule billing snapshot cannot be changed. Use an adjustment.';
    END IF;
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing_notification_outbox` (
  `outbox_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `billing_id` int(10) unsigned NOT NULL,
  `event_key` varchar(120) NOT NULL,
  `academic_year` varchar(20) NOT NULL,
  `semester` enum('1st','2nd','Summer') NOT NULL,
  `new_assessment_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `term_remaining_balance` decimal(10,2) NOT NULL DEFAULT 0.00,
  `delivery_status` enum('Pending','Processing','PendingAccountLink','Sent','Failed') NOT NULL DEFAULT 'Pending',
  `attempt_count` int(10) unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `sent_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`outbox_id`),
  UNIQUE KEY `uq_billing_notification_outbox_event` (`event_key`),
  UNIQUE KEY `uq_billing_notification_outbox_run_student` (`run_id`,`student_id`),
  KEY `idx_billing_notification_outbox_delivery` (`delivery_status`,`outbox_id`),
  KEY `idx_billing_notification_outbox_run_status` (`run_id`,`delivery_status`,`outbox_id`),
  KEY `idx_billing_notification_outbox_student` (`student_id`),
  KEY `fk_billing_notification_outbox_billing` (`billing_id`),
  CONSTRAINT `fk_billing_notification_outbox_billing` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_billing_notification_outbox_run` FOREIGN KEY (`run_id`) REFERENCES `billing_runs` (`run_id`),
  CONSTRAINT `fk_billing_notification_outbox_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`)
) ENGINE=InnoDB AUTO_INCREMENT=34 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing_run_assignments` (
  `assignment_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `student_number` varchar(50) NOT NULL,
  `student_full_name` varchar(150) NOT NULL,
  `program_code` varchar(100) DEFAULT NULL,
  `year_level` varchar(20) DEFAULT NULL,
  `enrollment_status` varchar(50) NOT NULL,
  `billing_id` int(10) unsigned DEFAULT NULL,
  `status` enum('Pending','Processing','Added','PartiallyAdded','AlreadyAssessed','NoApplicableFees','ReviewRequired','Failed') NOT NULL DEFAULT 'Pending',
  `added_item_count` int(10) unsigned NOT NULL DEFAULT 0,
  `added_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `duplicate_count` int(10) unsigned NOT NULL DEFAULT 0,
  `excluded_count` int(10) unsigned NOT NULL DEFAULT 0,
  `exception_code` varchar(100) DEFAULT NULL,
  `exception_message` varchar(500) DEFAULT NULL,
  `notification_state` enum('NotRequired','Pending','PendingAccountLink','Sent','Failed') NOT NULL DEFAULT 'NotRequired',
  `attempt_count` int(10) unsigned NOT NULL DEFAULT 0,
  `started_at` timestamp NULL DEFAULT NULL,
  `processed_at` timestamp NULL DEFAULT NULL,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`assignment_id`),
  UNIQUE KEY `uq_billing_run_assignment_student` (`run_id`,`student_id`),
  KEY `idx_billing_run_assignments_student` (`student_id`),
  KEY `idx_billing_run_assignments_run_status` (`run_id`,`status`,`assignment_id`),
  KEY `idx_billing_run_assignments_billing` (`billing_id`),
  CONSTRAINT `fk_billing_run_assignments_billing` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_billing_run_assignments_run` FOREIGN KEY (`run_id`) REFERENCES `billing_runs` (`run_id`),
  CONSTRAINT `fk_billing_run_assignments_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`)
) ENGINE=InnoDB AUTO_INCREMENT=78 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing_run_fee_versions` (
  `run_fee_version_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `fee_version_id` bigint(20) unsigned NOT NULL,
  `behavior` enum('Standard','One-Time','Optional','Manual') NOT NULL,
  `is_required` tinyint(1) NOT NULL,
  `selection_state` enum('Selected','Excluded') NOT NULL,
  `preview_name_snapshot` varchar(100) NOT NULL,
  `preview_amount_snapshot` decimal(10,2) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`run_fee_version_id`),
  UNIQUE KEY `uq_billing_run_fee_version` (`run_id`,`fee_version_id`),
  KEY `idx_billing_run_fee_versions_version` (`fee_version_id`),
  CONSTRAINT `fk_billing_run_fee_versions_fee_version` FOREIGN KEY (`fee_version_id`) REFERENCES `fee_versions` (`fee_version_id`),
  CONSTRAINT `fk_billing_run_fee_versions_run` FOREIGN KEY (`run_id`) REFERENCES `billing_runs` (`run_id`),
  CONSTRAINT `chk_billing_run_fee_version_standard_required_selected` CHECK (`behavior` <> 'Standard' or `is_required` = 0 or `selection_state` = 'Selected')
) ENGINE=InnoDB AUTO_INCREMENT=45 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `billing_runs` (
  `run_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `academic_year` varchar(20) NOT NULL,
  `semester` enum('1st','2nd','Summer') NOT NULL,
  `course` varchar(100) DEFAULT NULL,
  `year_level` varchar(20) DEFAULT NULL,
  `status` enum('Draft','Approved','Running','Completed','CompletedWithExceptions','Failed') NOT NULL DEFAULT 'Draft',
  `initiated_by` int(10) unsigned NOT NULL,
  `initiated_by_name_snapshot` varchar(255) DEFAULT NULL,
  `approved_by` int(10) unsigned DEFAULT NULL,
  `approved_by_name_snapshot` varchar(255) DEFAULT NULL,
  `projected_student_count` int(10) unsigned NOT NULL DEFAULT 0,
  `projected_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `actual_added_student_count` int(10) unsigned NOT NULL DEFAULT 0,
  `actual_partially_added_student_count` int(10) unsigned NOT NULL DEFAULT 0,
  `actual_already_assessed_student_count` int(10) unsigned NOT NULL DEFAULT 0,
  `actual_no_applicable_fee_student_count` int(10) unsigned NOT NULL DEFAULT 0,
  `actual_review_required_student_count` int(10) unsigned NOT NULL DEFAULT 0,
  `actual_failed_student_count` int(10) unsigned NOT NULL DEFAULT 0,
  `actual_added_item_count` int(10) unsigned NOT NULL DEFAULT 0,
  `actual_added_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `processing_cursor` int(10) unsigned NOT NULL DEFAULT 0,
  `runner_token` char(32) DEFAULT NULL,
  `lease_expires_at` timestamp NULL DEFAULT NULL,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `approved_at` timestamp NULL DEFAULT NULL,
  `started_at` timestamp NULL DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`run_id`),
  KEY `idx_billing_runs_status` (`status`,`run_id`),
  KEY `idx_billing_runs_scope` (`academic_year`,`semester`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=45 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `cash_sale_items` (
  `cash_sale_line_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cash_sale_id` bigint(20) unsigned NOT NULL,
  `sale_item_id` int(10) unsigned DEFAULT NULL,
  `sale_variant_id` int(10) unsigned DEFAULT NULL,
  `sale_variant_price_id` bigint(20) unsigned DEFAULT NULL,
  `sale_category_id` int(10) unsigned DEFAULT NULL,
  `category_name_snapshot` varchar(100) NOT NULL,
  `category_code_snapshot` varchar(60) DEFAULT NULL,
  `item_type_code_snapshot` varchar(60) DEFAULT NULL,
  `item_type_name_snapshot` varchar(120) DEFAULT NULL,
  `variant_code_snapshot` varchar(60) DEFAULT NULL,
  `variant_name_snapshot` varchar(120) DEFAULT NULL,
  `size_label_snapshot` varchar(60) DEFAULT NULL,
  `item_name_snapshot` varchar(150) NOT NULL,
  `item_code_snapshot` varchar(60) DEFAULT NULL,
  `unit_price_snapshot` decimal(10,2) NOT NULL,
  `price_effective_from_snapshot` datetime DEFAULT NULL,
  `price_effective_to_snapshot` datetime DEFAULT NULL,
  `applicability_mode_snapshot` enum('ALL','RESTRICTED') DEFAULT NULL,
  `student_program_snapshot` varchar(60) DEFAULT NULL,
  `student_year_level_snapshot` varchar(20) DEFAULT NULL,
  `applicability_result_snapshot` enum('MATCHED','NOT_APPLICABLE') DEFAULT NULL,
  `book_title_snapshot` varchar(255) DEFAULT NULL,
  `book_author_snapshot` varchar(255) DEFAULT NULL,
  `book_publisher_snapshot` varchar(255) DEFAULT NULL,
  `book_edition_snapshot` varchar(100) DEFAULT NULL,
  `book_isbn_snapshot` varchar(32) DEFAULT NULL,
  `quantity` int(10) unsigned NOT NULL,
  `line_total` decimal(10,2) NOT NULL,
  PRIMARY KEY (`cash_sale_line_id`),
  KEY `idx_cash_sale_line_sale` (`cash_sale_id`),
  KEY `idx_cash_sale_line_variant` (`sale_variant_id`),
  KEY `idx_cash_sale_line_price` (`sale_variant_price_id`),
  CONSTRAINT `fk_cash_sale_line_price` FOREIGN KEY (`sale_variant_price_id`) REFERENCES `school_sale_variant_prices` (`sale_variant_price_id`),
  CONSTRAINT `fk_cash_sale_line_sale` FOREIGN KEY (`cash_sale_id`) REFERENCES `cash_sales` (`cash_sale_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cash_sale_line_variant` FOREIGN KEY (`sale_variant_id`) REFERENCES `school_sale_item_variants` (`sale_variant_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1013 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `cash_sale_line_reversals` (
  `cash_sale_line_reversal_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cashier_sale_void_id` bigint(20) unsigned NOT NULL,
  `original_cash_sale_line_id` bigint(20) unsigned NOT NULL,
  `original_cash_sale_id` bigint(20) unsigned NOT NULL,
  `quantity_snapshot` int(10) unsigned NOT NULL,
  `unit_price_snapshot` decimal(10,2) NOT NULL,
  `refunded_line_total` decimal(10,2) NOT NULL,
  `item_name_snapshot` varchar(150) NOT NULL,
  `variant_name_snapshot` varchar(120) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`cash_sale_line_reversal_id`),
  UNIQUE KEY `uq_cash_sale_line_reversal_original_line` (`original_cash_sale_line_id`),
  KEY `idx_cash_sale_line_reversal_void` (`cashier_sale_void_id`),
  KEY `idx_cash_sale_line_reversal_sale` (`original_cash_sale_id`),
  CONSTRAINT `fk_cash_sale_line_reversal_line` FOREIGN KEY (`original_cash_sale_line_id`) REFERENCES `cash_sale_items` (`cash_sale_line_id`),
  CONSTRAINT `fk_cash_sale_line_reversal_sale` FOREIGN KEY (`original_cash_sale_id`) REFERENCES `cash_sales` (`cash_sale_id`),
  CONSTRAINT `fk_cash_sale_line_reversal_void` FOREIGN KEY (`cashier_sale_void_id`) REFERENCES `cashier_sale_voids` (`cashier_sale_void_id`),
  CONSTRAINT `chk_cash_sale_line_reversal_amount` CHECK (`quantity_snapshot` > 0 and `unit_price_snapshot` > 0 and `refunded_line_total` = `quantity_snapshot` * `unit_price_snapshot`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `cash_sales` (
  `cash_sale_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cashier_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `cashier_id` int(10) unsigned NOT NULL,
  `receipt_number` varchar(50) NOT NULL,
  `academic_year_snapshot` varchar(20) DEFAULT NULL,
  `year_level_snapshot` varchar(50) DEFAULT NULL,
  `total_amount` decimal(10,2) NOT NULL,
  `cash_received` decimal(10,2) NOT NULL,
  `change_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `sale_status` enum('Completed','Voided') NOT NULL DEFAULT 'Completed',
  `remarks` text DEFAULT NULL,
  `sold_at` datetime NOT NULL DEFAULT current_timestamp(),
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`cash_sale_id`),
  UNIQUE KEY `uq_cash_sale_receipt` (`receipt_number`),
  UNIQUE KEY `uq_cash_sales_cashier_transaction` (`cashier_transaction_id`),
  KEY `idx_cash_sale_cashier_date` (`cashier_id`,`sold_at`),
  KEY `idx_cash_sale_student_date` (`student_id`,`sold_at`),
  CONSTRAINT `fk_cash_sale_cashier_transaction` FOREIGN KEY (`cashier_transaction_id`) REFERENCES `cashier_transactions` (`cashier_transaction_id`),
  CONSTRAINT `fk_cash_sale_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1013 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `cashier_payment_idempotency` (
  `cashier_payment_idempotency_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cashier_user_id` int(10) unsigned NOT NULL,
  `idempotency_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `payment_id` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`cashier_payment_idempotency_id`),
  UNIQUE KEY `uq_cashier_payment_idempotency_request` (`cashier_user_id`,`idempotency_key`),
  UNIQUE KEY `uq_cashier_payment_idempotency_payment` (`payment_id`),
  KEY `idx_cashier_payment_idempotency_created` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=6627 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `cashier_receipt_print_events` (
  `receipt_print_event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `record_type` enum('payment','cash_sale','cashier_transaction','cash_sale_void') NOT NULL,
  `record_id` bigint(20) unsigned NOT NULL,
  `cashier_transaction_id` bigint(20) unsigned DEFAULT NULL,
  `cashier_sale_void_id` bigint(20) unsigned DEFAULT NULL,
  `rendered_by` int(10) unsigned NOT NULL,
  `rendered_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`receipt_print_event_id`),
  KEY `idx_receipt_print_record` (`record_type`,`record_id`),
  KEY `idx_receipt_print_user` (`rendered_by`,`rendered_at`),
  KEY `idx_receipt_print_transaction` (`cashier_transaction_id`),
  KEY `idx_receipt_print_void` (`cashier_sale_void_id`),
  CONSTRAINT `fk_receipt_print_transaction` FOREIGN KEY (`cashier_transaction_id`) REFERENCES `cashier_transactions` (`cashier_transaction_id`),
  CONSTRAINT `fk_receipt_print_void` FOREIGN KEY (`cashier_sale_void_id`) REFERENCES `cashier_sale_voids` (`cashier_sale_void_id`)
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `cashier_sale_void_requests` (
  `request_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `original_cash_sale_id` bigint(20) unsigned NOT NULL,
  `original_cash_sale_line_id` bigint(20) unsigned NOT NULL,
  `original_cashier_transaction_id` bigint(20) unsigned NOT NULL,
  `requesting_cashier_user_id` int(10) unsigned NOT NULL,
  `quantity_snapshot` int(10) unsigned NOT NULL,
  `unit_price_snapshot` decimal(10,2) NOT NULL,
  `refund_total` decimal(10,2) NOT NULL,
  `item_name_snapshot` varchar(150) NOT NULL,
  `variant_name_snapshot` varchar(120) DEFAULT NULL,
  `reason` varchar(500) NOT NULL,
  `status` enum('Pending','Approved','Rejected','Executed') NOT NULL DEFAULT 'Pending',
  `approved_by` int(10) unsigned DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `rejected_by` int(10) unsigned DEFAULT NULL,
  `rejected_at` datetime DEFAULT NULL,
  `decision_note` varchar(500) DEFAULT NULL,
  `decision_correlation_id` char(36) DEFAULT NULL,
  `executed_by` int(10) unsigned DEFAULT NULL,
  `execution_correlation_id` char(36) DEFAULT NULL,
  `cashier_sale_void_id` bigint(20) unsigned DEFAULT NULL,
  `executed_at` datetime DEFAULT NULL,
  `correlation_id` char(36) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`request_id`),
  UNIQUE KEY `uq_cashier_void_request_void` (`cashier_sale_void_id`),
  KEY `idx_cashier_void_request_line_status` (`original_cash_sale_line_id`,`status`),
  KEY `idx_cashier_void_request_requester_status` (`requesting_cashier_user_id`,`status`),
  KEY `idx_cashier_void_request_status_created` (`status`,`created_at`),
  KEY `idx_cashier_void_request_transaction` (`original_cashier_transaction_id`),
  KEY `fk_cashier_void_request_sale` (`original_cash_sale_id`),
  CONSTRAINT `fk_cashier_void_request_line` FOREIGN KEY (`original_cash_sale_line_id`) REFERENCES `cash_sale_items` (`cash_sale_line_id`),
  CONSTRAINT `fk_cashier_void_request_sale` FOREIGN KEY (`original_cash_sale_id`) REFERENCES `cash_sales` (`cash_sale_id`),
  CONSTRAINT `fk_cashier_void_request_transaction` FOREIGN KEY (`original_cashier_transaction_id`) REFERENCES `cashier_transactions` (`cashier_transaction_id`),
  CONSTRAINT `fk_cashier_void_request_void` FOREIGN KEY (`cashier_sale_void_id`) REFERENCES `cashier_sale_voids` (`cashier_sale_void_id`),
  CONSTRAINT `chk_cashier_void_request_amount` CHECK (`quantity_snapshot` > 0 and `unit_price_snapshot` > 0 and `refund_total` = `quantity_snapshot` * `unit_price_snapshot`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `cashier_sale_voids` (
  `cashier_sale_void_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `original_cashier_transaction_id` bigint(20) unsigned NOT NULL,
  `original_cash_sale_id` bigint(20) unsigned NOT NULL,
  `cashier_user_id` int(10) unsigned NOT NULL,
  `refund_slip_number` varchar(50) NOT NULL,
  `refund_total` decimal(10,2) NOT NULL,
  `cash_refunded` decimal(10,2) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `idempotency_key` varchar(128) NOT NULL,
  `correlation_id` char(36) NOT NULL,
  `status` enum('Completed') NOT NULL DEFAULT 'Completed',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `completed_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`cashier_sale_void_id`),
  UNIQUE KEY `uq_cashier_sale_void_refund_slip` (`refund_slip_number`),
  UNIQUE KEY `uq_cashier_sale_void_idempotency` (`cashier_user_id`,`idempotency_key`),
  KEY `idx_cashier_sale_void_correlation` (`correlation_id`),
  KEY `idx_cashier_sale_void_original_transaction` (`original_cashier_transaction_id`),
  KEY `idx_cashier_sale_void_original_sale` (`original_cash_sale_id`),
  CONSTRAINT `fk_cashier_sale_void_sale` FOREIGN KEY (`original_cash_sale_id`) REFERENCES `cash_sales` (`cash_sale_id`),
  CONSTRAINT `fk_cashier_sale_void_transaction` FOREIGN KEY (`original_cashier_transaction_id`) REFERENCES `cashier_transactions` (`cashier_transaction_id`),
  CONSTRAINT `chk_cashier_sale_void_refund` CHECK (`refund_total` > 0 and `cash_refunded` = `refund_total`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `cashier_transaction_fee_payments` (
  `cashier_transaction_fee_payment_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cashier_transaction_id` bigint(20) unsigned NOT NULL,
  `payment_id` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`cashier_transaction_fee_payment_id`),
  UNIQUE KEY `uq_cashier_transaction_fee_payment_transaction` (`cashier_transaction_id`),
  UNIQUE KEY `uq_cashier_transaction_fee_payment_payment` (`payment_id`),
  CONSTRAINT `fk_cashier_transaction_fee_payment_header` FOREIGN KEY (`cashier_transaction_id`) REFERENCES `cashier_transactions` (`cashier_transaction_id`),
  CONSTRAINT `fk_cashier_transaction_fee_payment_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`payment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `cashier_transactions` (
  `cashier_transaction_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `transaction_number` varchar(50) NOT NULL,
  `transaction_type` enum('FEE_PAYMENT','SCHOOL_SALE','MIXED') NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `cashier_user_id` int(10) unsigned NOT NULL,
  `academic_year_snapshot` varchar(20) DEFAULT NULL,
  `semester_snapshot` enum('1st','2nd','Summer') DEFAULT NULL,
  `fee_total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `school_sale_total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `grand_total` decimal(10,2) NOT NULL,
  `cash_received` decimal(10,2) NOT NULL,
  `change_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `official_receipt_number` varchar(50) NOT NULL,
  `idempotency_key` varchar(128) NOT NULL,
  `correlation_id` char(36) NOT NULL,
  `status` enum('Completed') NOT NULL DEFAULT 'Completed',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `completed_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`cashier_transaction_id`),
  UNIQUE KEY `uq_cashier_transaction_number` (`transaction_number`),
  UNIQUE KEY `uq_cashier_transaction_receipt` (`official_receipt_number`),
  UNIQUE KEY `uq_cashier_transaction_idempotency` (`cashier_user_id`,`idempotency_key`),
  KEY `idx_cashier_transaction_correlation` (`correlation_id`),
  KEY `idx_cashier_transaction_student_date` (`student_id`,`completed_at`),
  KEY `idx_cashier_transaction_cashier_date` (`cashier_user_id`,`completed_at`),
  CONSTRAINT `fk_cashier_transaction_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `chk_cashier_transaction_totals` CHECK (`fee_total` >= 0 and `school_sale_total` >= 0 and `grand_total` = `fee_total` + `school_sale_total` and `cash_received` >= `grand_total` and `change_amount` = `cash_received` - `grand_total`),
  CONSTRAINT `chk_cashier_transaction_type_totals` CHECK (`transaction_type` = 'FEE_PAYMENT' and `fee_total` > 0 and `school_sale_total` = 0 or `transaction_type` = 'SCHOOL_SALE' and `fee_total` = 0 and `school_sale_total` > 0 or `transaction_type` = 'MIXED' and `fee_total` > 0 and `school_sale_total` > 0)
) ENGINE=InnoDB AUTO_INCREMENT=1013 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_applicability` (
  `fee_applicability_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fee_version_id` bigint(20) unsigned NOT NULL,
  `course` varchar(100) DEFAULT NULL,
  `year_level` varchar(20) DEFAULT NULL,
  `applies_to_all_courses` tinyint(1) NOT NULL,
  `applies_to_all_year_levels` tinyint(1) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `normalized_course_scope` varchar(100) GENERATED ALWAYS AS (case when `applies_to_all_courses` = 1 then '__ALL__' else trim(`course`) end) STORED,
  `normalized_year_scope` varchar(20) GENERATED ALWAYS AS (case when `applies_to_all_year_levels` = 1 then '__ALL__' else trim(`year_level`) end) STORED,
  PRIMARY KEY (`fee_applicability_id`),
  UNIQUE KEY `uq_fee_applicability_scope` (`fee_version_id`,`normalized_course_scope`,`normalized_year_scope`),
  KEY `idx_fee_applicability_version` (`fee_version_id`),
  CONSTRAINT `fk_fee_applicability_version` FOREIGN KEY (`fee_version_id`) REFERENCES `fee_versions` (`fee_version_id`),
  CONSTRAINT `chk_fee_applicability_course_flag` CHECK (`applies_to_all_courses` in (0,1)),
  CONSTRAINT `chk_fee_applicability_year_flag` CHECK (`applies_to_all_year_levels` in (0,1)),
  CONSTRAINT `chk_fee_applicability_course_scope` CHECK (`applies_to_all_courses` = 1 and `course` is null or `applies_to_all_courses` = 0 and `course` is not null and char_length(trim(`course`)) > 0),
  CONSTRAINT `chk_fee_applicability_year_scope` CHECK (`applies_to_all_year_levels` = 1 and `year_level` is null or `applies_to_all_year_levels` = 0 and `year_level` is not null and char_length(trim(`year_level`)) > 0)
) ENGINE=InnoDB AUTO_INCREMENT=318 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_billing_assignments` (
  `assignment_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `campaign_id` bigint(20) unsigned NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `billing_item_id` int(10) unsigned DEFAULT NULL,
  `outcome` enum('Added','Existing','Skipped','Failed') NOT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`assignment_id`),
  UNIQUE KEY `uq_campaign_student` (`campaign_id`,`student_id`),
  KEY `idx_assignment_student` (`student_id`),
  KEY `fk_assignment_item` (`billing_item_id`),
  CONSTRAINT `fk_assignment_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `fee_billing_campaigns` (`campaign_id`),
  CONSTRAINT `fk_assignment_item` FOREIGN KEY (`billing_item_id`) REFERENCES `billing_items` (`billing_item_id`),
  CONSTRAINT `fk_assignment_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_billing_campaign_items` (
  `campaign_item_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `campaign_id` bigint(20) unsigned NOT NULL,
  `fee_id` int(10) unsigned NOT NULL,
  `fee_name_snapshot` varchar(100) NOT NULL,
  `amount_snapshot` decimal(10,2) NOT NULL,
  PRIMARY KEY (`campaign_item_id`),
  UNIQUE KEY `uq_campaign_fee` (`campaign_id`,`fee_id`),
  KEY `fk_campaign_item_fee` (`fee_id`),
  CONSTRAINT `fk_campaign_item_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `fee_billing_campaigns` (`campaign_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_campaign_item_fee` FOREIGN KEY (`fee_id`) REFERENCES `fees` (`fee_id`)
) ENGINE=InnoDB AUTO_INCREMENT=29 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_billing_campaigns` (
  `campaign_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fee_id` int(10) unsigned DEFAULT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `category_name_snapshot` varchar(100) DEFAULT NULL,
  `academic_year` varchar(20) NOT NULL,
  `semester` enum('1st','2nd','Summer') NOT NULL,
  `course` varchar(100) DEFAULT NULL,
  `year_level` varchar(20) DEFAULT NULL,
  `fee_name_snapshot` varchar(100) NOT NULL,
  `amount_snapshot` decimal(10,2) NOT NULL,
  `status` enum('Submitted','Returned','Running','Completed') NOT NULL DEFAULT 'Submitted',
  `version` int(10) unsigned NOT NULL DEFAULT 1,
  `submitted_by` int(10) unsigned NOT NULL,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `approved_by` int(10) unsigned DEFAULT NULL,
  `approved_at` timestamp NULL DEFAULT NULL,
  `runner_token` char(32) DEFAULT NULL,
  `lease_expires_at` timestamp NULL DEFAULT NULL,
  `cursor_student_id` int(10) unsigned NOT NULL DEFAULT 0,
  `added_count` int(10) unsigned NOT NULL DEFAULT 0,
  `existing_count` int(10) unsigned NOT NULL DEFAULT 0,
  `skipped_count` int(10) unsigned NOT NULL DEFAULT 0,
  `failed_count` int(10) unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`campaign_id`),
  UNIQUE KEY `uq_fee_term` (`fee_id`,`academic_year`,`semester`),
  UNIQUE KEY `uq_category_term_year_level` (`category_id`,`academic_year`,`semester`,`year_level`),
  KEY `idx_campaign_status` (`status`),
  KEY `idx_campaign_category` (`category_id`),
  CONSTRAINT `fk_campaign_category` FOREIGN KEY (`category_id`) REFERENCES `fee_categories` (`category_id`),
  CONSTRAINT `fk_campaign_fee` FOREIGN KEY (`fee_id`) REFERENCES `fees` (`fee_id`)
) ENGINE=InnoDB AUTO_INCREMENT=63 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_breakdown_line_scopes` (
  `scope_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fee_breakdown_line_id` bigint(20) unsigned NOT NULL,
  `dimension` enum('PROGRAM','YEAR_LEVEL') NOT NULL,
  `scope_value` varchar(60) NOT NULL,
  PRIMARY KEY (`scope_id`),
  UNIQUE KEY `uq_fbl_scope` (`fee_breakdown_line_id`,`dimension`,`scope_value`),
  CONSTRAINT `fk_fbl_scope_line` FOREIGN KEY (`fee_breakdown_line_id`) REFERENCES `fee_breakdown_lines` (`fee_breakdown_line_id`),
  CONSTRAINT `chk_fbl_scope_value` CHECK (char_length(trim(`scope_value`)) > 0 and cast(`scope_value` as char charset binary) = cast(ucase(trim(`scope_value`)) as char charset binary) and (`dimension` <> 'YEAR_LEVEL' or `scope_value` in ('1','2','3','4')))
) ENGINE=InnoDB AUTO_INCREMENT=739 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_breakdown_lines` (
  `fee_breakdown_line_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fee_group_version_id` bigint(20) unsigned NOT NULL,
  `fee_id` int(10) unsigned NOT NULL,
  `breakdown_name_snapshot` varchar(100) DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL,
  `behavior` enum('Standard','One-Time') NOT NULL DEFAULT 'Standard',
  `sort_order` smallint(5) unsigned NOT NULL,
  `inherits_programs` tinyint(1) NOT NULL DEFAULT 1,
  `inherits_year_levels` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`fee_breakdown_line_id`),
  UNIQUE KEY `uq_fee_breakdown_lines_fee` (`fee_group_version_id`,`fee_id`),
  UNIQUE KEY `uq_fee_breakdown_lines_order` (`fee_group_version_id`,`sort_order`),
  KEY `idx_fee_breakdown_lines_fee` (`fee_id`),
  CONSTRAINT `fk_fbl_fee` FOREIGN KEY (`fee_id`) REFERENCES `fees` (`fee_id`),
  CONSTRAINT `fk_fbl_version` FOREIGN KEY (`fee_group_version_id`) REFERENCES `fee_group_versions` (`fee_group_version_id`),
  CONSTRAINT `chk_fbl_amount` CHECK (`amount` > 0 and `amount` <= 99999999.99),
  CONSTRAINT `chk_fbl_sort_order` CHECK (`sort_order` >= 1),
  CONSTRAINT `chk_fbl_inherits` CHECK (`inherits_programs` in (0,1) and `inherits_year_levels` in (0,1))
) ENGINE=InnoDB AUTO_INCREMENT=3928 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_catalog_groups` (
  `fee_catalog_group_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `category_code` enum('ACADEMIC','NON_ACADEMIC') NOT NULL,
  `group_code` varchar(60) NOT NULL,
  `group_name` varchar(100) NOT NULL,
  `description` varchar(500) DEFAULT NULL,
  `allocation_priority` smallint(5) unsigned DEFAULT NULL,
  `excluded_from_enrollment_priority` tinyint(1) NOT NULL DEFAULT 0,
  `billing_basis` enum('FIXED','PER_UNIT') NOT NULL DEFAULT 'FIXED',
  `status` enum('Active','Archived') NOT NULL DEFAULT 'Active',
  `archived_at` datetime DEFAULT NULL,
  `archived_by` int(10) unsigned DEFAULT NULL,
  `archive_reason` varchar(500) DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `active_name_key` varchar(100) GENERATED ALWAYS AS (case when `status` = 'Active' then `group_name` end) STORED,
  PRIMARY KEY (`fee_catalog_group_id`),
  UNIQUE KEY `uq_fee_catalog_groups_code` (`group_code`),
  UNIQUE KEY `uq_fee_catalog_groups_active_name` (`active_name_key`),
  CONSTRAINT `chk_fee_catalog_groups_archive` CHECK (`status` = 'Active' and `archived_at` is null and `archived_by` is null and `archive_reason` is null or `status` = 'Archived' and `archived_at` is not null and `archived_by` is not null and `archive_reason` is not null and char_length(trim(`archive_reason`)) > 0),
  CONSTRAINT `chk_fee_catalog_groups_name` CHECK (char_length(trim(`group_name`)) > 0),
  CONSTRAINT `chk_fee_catalog_groups_code` CHECK (char_length(trim(`group_code`)) > 0),
  CONSTRAINT `chk_fee_catalog_groups_flag` CHECK (`excluded_from_enrollment_priority` in (0,1))
) ENGINE=InnoDB AUTO_INCREMENT=1413 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_categories` (
  `category_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `category_name` varchar(100) NOT NULL,
  `priority_order` int(11) NOT NULL DEFAULT 0,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  PRIMARY KEY (`category_id`)
) ENGINE=InnoDB AUTO_INCREMENT=533 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_group_version_scopes` (
  `scope_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fee_group_version_id` bigint(20) unsigned NOT NULL,
  `dimension` enum('PROGRAM','YEAR_LEVEL') NOT NULL,
  `scope_value` varchar(60) NOT NULL,
  PRIMARY KEY (`scope_id`),
  UNIQUE KEY `uq_fgv_scope` (`fee_group_version_id`,`dimension`,`scope_value`),
  CONSTRAINT `fk_fgv_scope_version` FOREIGN KEY (`fee_group_version_id`) REFERENCES `fee_group_versions` (`fee_group_version_id`),
  CONSTRAINT `chk_fgv_scope_value` CHECK (char_length(trim(`scope_value`)) > 0 and cast(`scope_value` as char charset binary) = cast(ucase(trim(`scope_value`)) as char charset binary) and (`dimension` <> 'YEAR_LEVEL' or `scope_value` in ('1','2','3','4')))
) ENGINE=InnoDB AUTO_INCREMENT=989 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_group_versions` (
  `fee_group_version_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fee_catalog_group_id` int(10) unsigned NOT NULL,
  `academic_term_id` int(10) unsigned NOT NULL,
  `version_no` int(10) unsigned NOT NULL,
  `status` enum('Draft','Active','Superseded','Archived') NOT NULL DEFAULT 'Draft',
  `category_code_snapshot` enum('ACADEMIC','NON_ACADEMIC') NOT NULL,
  `group_name_snapshot` varchar(100) DEFAULT NULL,
  `applies_to_all_programs` tinyint(1) DEFAULT NULL,
  `applies_to_all_year_levels` tinyint(1) DEFAULT NULL,
  `source_kind` enum('NEW','DUPLICATE','COPY_SCHEDULE') NOT NULL DEFAULT 'NEW',
  `source_version_id` bigint(20) unsigned DEFAULT NULL,
  `superseded_by_version_id` bigint(20) unsigned DEFAULT NULL,
  `created_by` int(10) unsigned NOT NULL,
  `updated_by` int(10) unsigned DEFAULT NULL,
  `activated_at` datetime DEFAULT NULL,
  `activated_by` int(10) unsigned DEFAULT NULL,
  `superseded_at` datetime DEFAULT NULL,
  `archived_at` datetime DEFAULT NULL,
  `archived_by` int(10) unsigned DEFAULT NULL,
  `archive_reason` varchar(500) DEFAULT NULL,
  `row_version` int(10) unsigned NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `active_group_key` int(10) unsigned GENERATED ALWAYS AS (case when `status` = 'Active' then `fee_catalog_group_id` end) STORED,
  `draft_group_key` int(10) unsigned GENERATED ALWAYS AS (case when `status` = 'Draft' then `fee_catalog_group_id` end) STORED,
  PRIMARY KEY (`fee_group_version_id`),
  UNIQUE KEY `uq_fgv_group_version_no` (`fee_catalog_group_id`,`version_no`),
  UNIQUE KEY `uq_fgv_one_active_per_term` (`active_group_key`,`academic_term_id`),
  UNIQUE KEY `uq_fgv_one_draft_per_term` (`draft_group_key`,`academic_term_id`),
  KEY `idx_fgv_term_status` (`academic_term_id`,`status`),
  KEY `idx_fgv_source` (`source_version_id`),
  KEY `idx_fgv_superseded_by` (`superseded_by_version_id`),
  CONSTRAINT `fk_fgv_group` FOREIGN KEY (`fee_catalog_group_id`) REFERENCES `fee_catalog_groups` (`fee_catalog_group_id`),
  CONSTRAINT `fk_fgv_source` FOREIGN KEY (`source_version_id`) REFERENCES `fee_group_versions` (`fee_group_version_id`),
  CONSTRAINT `fk_fgv_superseded_by` FOREIGN KEY (`superseded_by_version_id`) REFERENCES `fee_group_versions` (`fee_group_version_id`),
  CONSTRAINT `fk_fgv_term` FOREIGN KEY (`academic_term_id`) REFERENCES `academic_terms` (`academic_term_id`),
  CONSTRAINT `chk_fgv_state` CHECK (`status` = 'Draft' and `activated_at` is null and `activated_by` is null and `superseded_at` is null and `archived_at` is null or `status` = 'Active' and `activated_at` is not null and `activated_by` is not null and `superseded_at` is null and `archived_at` is null and `group_name_snapshot` is not null and `applies_to_all_programs` is not null and `applies_to_all_year_levels` is not null or `status` = 'Superseded' and `activated_at` is not null and `superseded_at` is not null and `superseded_by_version_id` is not null and `group_name_snapshot` is not null and `applies_to_all_programs` is not null and `applies_to_all_year_levels` is not null or `status` = 'Archived' and `archived_at` is not null and `archived_by` is not null and `archive_reason` is not null and char_length(trim(`archive_reason`)) > 0),
  CONSTRAINT `chk_fgv_applicability_flags` CHECK ((`applies_to_all_programs` is null or `applies_to_all_programs` in (0,1)) and (`applies_to_all_year_levels` is null or `applies_to_all_year_levels` in (0,1))),
  CONSTRAINT `chk_fgv_version_no` CHECK (`version_no` >= 1),
  CONSTRAINT `chk_fgv_source_pair` CHECK (`source_kind` = 'NEW' and `source_version_id` is null or `source_kind` in ('DUPLICATE','COPY_SCHEDULE') and `source_version_id` is not null)
) ENGINE=InnoDB AUTO_INCREMENT=2327 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_groups` (
  `fee_group_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `group_code` varchar(40) NOT NULL,
  `group_name` varchar(100) NOT NULL,
  `status` enum('Active','Inactive') NOT NULL DEFAULT 'Active',
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`fee_group_id`),
  UNIQUE KEY `uq_fee_groups_code` (`group_code`),
  UNIQUE KEY `uq_fee_groups_name` (`group_name`)
) ENGINE=InnoDB AUTO_INCREMENT=41 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_policy_config` (
  `setting_key` varchar(64) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_program_codes` (
  `program_code` varchar(60) NOT NULL,
  `program_name` varchar(150) NOT NULL,
  `status` enum('Active','Archived') NOT NULL DEFAULT 'Active',
  `created_by` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`program_code`),
  CONSTRAINT `chk_fee_program_codes_format` CHECK (cast(`program_code` as char charset binary) = cast(ucase(trim(`program_code`)) as char charset binary) and char_length(`program_code`) > 0 and `program_code`  not like '% %'),
  CONSTRAINT `chk_fee_program_codes_name` CHECK (char_length(trim(`program_name`)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_types` (
  `fee_type_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `fee_group_id` int(10) unsigned NOT NULL,
  `type_code` varchar(60) NOT NULL,
  `type_name` varchar(120) NOT NULL,
  `status` enum('Active','Inactive') NOT NULL DEFAULT 'Active',
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`fee_type_id`),
  UNIQUE KEY `uq_fee_types_code` (`type_code`),
  UNIQUE KEY `uq_fee_types_group_name` (`fee_group_id`,`type_name`),
  KEY `idx_fee_types_group` (`fee_group_id`,`status`,`sort_order`),
  CONSTRAINT `fk_fee_types_group` FOREIGN KEY (`fee_group_id`) REFERENCES `fee_groups` (`fee_group_id`)
) ENGINE=InnoDB AUTO_INCREMENT=53 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fee_versions` (
  `fee_version_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `fee_id` int(10) unsigned NOT NULL,
  `version_no` int(10) unsigned NOT NULL,
  `academic_year` varchar(20) NOT NULL,
  `semester` enum('1st','2nd','Summer') NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `behavior` enum('Standard','One-Time','Optional','Manual') NOT NULL,
  `is_required` tinyint(1) NOT NULL DEFAULT 1,
  `effective_status` enum('Draft','Active','Archived') NOT NULL DEFAULT 'Draft',
  `description` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_by` int(10) unsigned DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `activated_at` datetime DEFAULT NULL,
  `archived_at` datetime DEFAULT NULL,
  `active_fee_id` int(10) unsigned GENERATED ALWAYS AS (case when `effective_status` = 'Active' then `fee_id` else NULL end) STORED,
  PRIMARY KEY (`fee_version_id`),
  UNIQUE KEY `uq_fee_versions_number` (`fee_id`,`version_no`),
  UNIQUE KEY `uq_fee_versions_term` (`fee_id`,`academic_year`,`semester`),
  UNIQUE KEY `uq_fee_versions_active_scope` (`active_fee_id`,`academic_year`,`semester`),
  KEY `idx_fee_versions_scope` (`fee_id`,`academic_year`,`semester`,`effective_status`),
  CONSTRAINT `fk_fee_versions_fee` FOREIGN KEY (`fee_id`) REFERENCES `fees` (`fee_id`),
  CONSTRAINT `chk_fee_versions_amount` CHECK (`amount` >= 0),
  CONSTRAINT `chk_fee_versions_required` CHECK (`is_required` in (0,1))
) ENGINE=InnoDB AUTO_INCREMENT=302 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `fees` (
  `fee_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `fee_code` varchar(60) DEFAULT NULL,
  `category_id` int(10) unsigned DEFAULT NULL,
  `fee_type_id` int(10) unsigned DEFAULT NULL,
  `fee_catalog_group_id` int(10) unsigned DEFAULT NULL,
  `catalog_sort_order` smallint(5) unsigned DEFAULT NULL,
  `fee_name` varchar(100) NOT NULL,
  `default_amount` decimal(10,2) NOT NULL,
  `is_required` tinyint(1) DEFAULT 1,
  `status` enum('Active','Inactive') DEFAULT 'Active',
  `identity_status` enum('Active','Archived') DEFAULT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `catalog_active_name_key` varchar(100) GENERATED ALWAYS AS (case when `fee_catalog_group_id` is not null and `identity_status` = 'Active' then `fee_name` end) STORED,
  PRIMARY KEY (`fee_id`),
  UNIQUE KEY `uq_fees_fee_code` (`fee_code`),
  UNIQUE KEY `uq_fees_catalog_active_name` (`fee_catalog_group_id`,`catalog_active_name_key`),
  KEY `fk_fees_category` (`category_id`),
  KEY `idx_fees_fee_type` (`fee_type_id`),
  CONSTRAINT `fk_fees_catalog_group` FOREIGN KEY (`fee_catalog_group_id`) REFERENCES `fee_catalog_groups` (`fee_catalog_group_id`),
  CONSTRAINT `fk_fees_category` FOREIGN KEY (`category_id`) REFERENCES `fee_categories` (`category_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_fees_fee_type` FOREIGN KEY (`fee_type_id`) REFERENCES `fee_types` (`fee_type_id`),
  CONSTRAINT `chk_fees_catalog_identity` CHECK (`fee_catalog_group_id` is null or `identity_status` is not null)
) ENGINE=InnoDB AUTO_INCREMENT=2374 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `managed_assessment_headers` (
  `managed_header_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `student_id` int(10) unsigned NOT NULL,
  `academic_year` varchar(20) NOT NULL,
  `semester` enum('1st','2nd','Summer') NOT NULL,
  `billing_id` int(10) unsigned NOT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`managed_header_id`),
  UNIQUE KEY `uq_managed_assessment_student_term` (`student_id`,`academic_year`,`semester`),
  UNIQUE KEY `uq_managed_assessment_billing` (`billing_id`),
  CONSTRAINT `fk_managed_assessment_header_billing` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_managed_assessment_header_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`)
) ENGINE=InnoDB AUTO_INCREMENT=117 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ocr_image_cache` (
  `image_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `provider` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `feature` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `feature_version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `canonical_attempt_id` bigint(20) unsigned NOT NULL,
  `hit_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `last_used_at` datetime DEFAULT NULL,
  PRIMARY KEY (`image_sha256`,`provider`,`feature`,`feature_version`),
  KEY `idx_ocr_cache_attempt` (`canonical_attempt_id`),
  CONSTRAINT `fk_ocr_cache_attempt` FOREIGN KEY (`canonical_attempt_id`) REFERENCES `ocr_scan_attempts` (`attempt_id`) ON DELETE CASCADE,
  CONSTRAINT `chk_ocr_cache_hash` CHECK (`image_sha256` regexp '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ocr_results` (
  `ocr_result_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `concern_id` int(10) unsigned NOT NULL,
  `scan_attempt` int(11) DEFAULT 1,
  `extracted_amount` decimal(10,2) DEFAULT NULL,
  `bank_name` varchar(100) DEFAULT NULL,
  `confidence_score` decimal(5,2) DEFAULT NULL,
  `reference_number` varchar(100) DEFAULT NULL,
  `transaction_date` date DEFAULT NULL,
  `transaction_time` time DEFAULT NULL,
  `raw_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`raw_json`)),
  `extraction_status` varchar(50) DEFAULT 'PROCESSING',
  `extraction_notes` text DEFAULT NULL,
  `scanned_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  PRIMARY KEY (`ocr_result_id`),
  UNIQUE KEY `idx_concern_unique` (`concern_id`),
  KEY `concern_id` (`concern_id`),
  CONSTRAINT `ocr_results_ibfk_1` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ocr_scan_attempts` (
  `attempt_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `concern_id` int(10) unsigned NOT NULL,
  `attempt_number` int(10) unsigned NOT NULL,
  `image_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `provider` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `feature` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `feature_version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `parser_version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `extraction_status` varchar(50) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `normalized_text` mediumtext DEFAULT NULL COMMENT 'Normalized evidence; no full provider payload',
  `extracted_amount` decimal(10,2) DEFAULT NULL,
  `bank_name` varchar(100) DEFAULT NULL,
  `reference_number` varchar(100) DEFAULT NULL,
  `transaction_date` date DEFAULT NULL,
  `transaction_time` time DEFAULT NULL,
  `confidence_score` decimal(5,2) DEFAULT NULL,
  `quality_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `failure_category` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `cache_hit` tinyint(1) NOT NULL DEFAULT 0,
  `cache_source_attempt_id` bigint(20) unsigned DEFAULT NULL,
  `scanned_by` int(10) unsigned DEFAULT NULL COMMENT 'Core user snapshot; no cross-database FK',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `completed_at` datetime DEFAULT NULL,
  PRIMARY KEY (`attempt_id`),
  UNIQUE KEY `uq_ocr_attempt_request` (`request_id`),
  UNIQUE KEY `uq_ocr_attempt_number` (`concern_id`,`attempt_number`),
  KEY `idx_ocr_attempt_image_context` (`image_sha256`,`provider`,`feature`,`feature_version`),
  KEY `idx_ocr_attempt_status_time` (`extraction_status`,`created_at`),
  KEY `idx_ocr_attempt_cache_source` (`cache_source_attempt_id`),
  CONSTRAINT `fk_ocr_attempt_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ocr_attempt_usage` FOREIGN KEY (`request_id`) REFERENCES `ocr_usage_ledger` (`request_id`),
  CONSTRAINT `chk_ocr_attempt_hash` CHECK (`image_sha256` regexp '^[0-9a-f]{64}$'),
  CONSTRAINT `chk_ocr_attempt_number` CHECK (`attempt_number` > 0),
  CONSTRAINT `chk_ocr_attempt_confidence` CHECK (`confidence_score` is null or `confidence_score` >= 0 and `confidence_score` <= 100),
  CONSTRAINT `chk_ocr_attempt_quality` CHECK (`quality_json` is null or json_valid(`quality_json`)),
  CONSTRAINT `chk_ocr_attempt_cache` CHECK (`cache_hit` = 0 and `cache_source_attempt_id` is null or `cache_hit` = 1 and `cache_source_attempt_id` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ocr_service_config` (
  `setting_key` varchar(64) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ocr_usage_ledger` (
  `usage_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `request_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'Server UUID v4 correlation ID',
  `idempotency_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'Server-derived SHA-256',
  `billing_month` date NOT NULL,
  `operation` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `concern_id` int(10) unsigned DEFAULT NULL,
  `image_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `provider` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'google_cloud_vision',
  `feature` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'DOCUMENT_TEXT_DETECTION',
  `feature_version` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `units` smallint(5) unsigned NOT NULL DEFAULT 1,
  `lifecycle_state` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `provider_called` tinyint(1) NOT NULL DEFAULT 0,
  `failure_category` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `actor_user_id` int(10) unsigned DEFAULT NULL COMMENT 'Core user snapshot; no cross-database FK',
  `reserved_at` datetime DEFAULT NULL,
  `provider_called_at` datetime DEFAULT NULL,
  `completed_at` datetime DEFAULT NULL,
  `released_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`usage_id`),
  UNIQUE KEY `uq_ocr_usage_request` (`request_id`),
  UNIQUE KEY `uq_ocr_usage_idempotency` (`idempotency_key`),
  KEY `idx_ocr_usage_month_state` (`billing_month`,`lifecycle_state`),
  KEY `idx_ocr_usage_concern` (`concern_id`,`created_at`),
  KEY `idx_ocr_usage_image_context` (`image_sha256`,`provider`,`feature`,`feature_version`),
  CONSTRAINT `fk_ocr_usage_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON DELETE SET NULL,
  CONSTRAINT `fk_ocr_usage_month` FOREIGN KEY (`billing_month`) REFERENCES `ocr_usage_months` (`billing_month`),
  CONSTRAINT `chk_ocr_usage_request` CHECK (`request_id` regexp '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'),
  CONSTRAINT `chk_ocr_usage_idempotency` CHECK (`idempotency_key` regexp '^[0-9a-f]{64}$'),
  CONSTRAINT `chk_ocr_usage_hash` CHECK (`image_sha256` is null or `image_sha256` regexp '^[0-9a-f]{64}$'),
  CONSTRAINT `chk_ocr_usage_units` CHECK (`units` in (0,1)),
  CONSTRAINT `chk_ocr_usage_state` CHECK (`lifecycle_state` in ('RESERVED','PROVIDER_CALLED','SUCCEEDED','FAILED','RELEASED','REJECTED_LIMIT','CACHE_HIT')),
  CONSTRAINT `chk_ocr_usage_provider` CHECK (`provider_called` = 0 and `provider_called_at` is null or `provider_called` = 1 and `provider_called_at` is not null),
  CONSTRAINT `chk_ocr_usage_cache` CHECK (`lifecycle_state` <> 'CACHE_HIT' or `units` = 0 and `provider_called` = 0),
  CONSTRAINT `chk_ocr_usage_rejected` CHECK (`lifecycle_state` <> 'REJECTED_LIMIT' or `units` = 0 and `provider_called` = 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ocr_usage_months` (
  `billing_month` date NOT NULL COMMENT 'First day of Asia/Manila application month',
  `configured_limit` smallint(5) unsigned NOT NULL,
  `reserved_units` smallint(5) unsigned NOT NULL DEFAULT 0,
  `consumed_units` smallint(5) unsigned NOT NULL DEFAULT 0 COMMENT 'Provider-call boundary reached',
  `successful_units` smallint(5) unsigned NOT NULL DEFAULT 0,
  `failed_units` smallint(5) unsigned NOT NULL DEFAULT 0 COMMENT 'Provider called but OCR failed',
  `released_units` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'Cumulative releases before provider call',
  `row_version` bigint(20) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`billing_month`),
  CONSTRAINT `chk_ocr_month_first_day` CHECK (dayofmonth(`billing_month`) = 1),
  CONSTRAINT `chk_ocr_month_limit` CHECK (`configured_limit` > 0),
  CONSTRAINT `chk_ocr_month_capacity` CHECK (`reserved_units` + `consumed_units` <= `configured_limit`),
  CONSTRAINT `chk_ocr_month_outcomes` CHECK (`successful_units` + `failed_units` = `consumed_units`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `official_receipt_sequences` (
  `sequence_key` varchar(32) NOT NULL,
  `next_number` bigint(20) unsigned NOT NULL DEFAULT 1,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`sequence_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `one_time_fee_ledger` (
  `ledger_entry_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `student_id` int(10) unsigned NOT NULL,
  `fee_id` int(10) unsigned NOT NULL,
  `entry_type` enum('CHARGE','REVERSAL') NOT NULL,
  `billing_item_id` int(10) unsigned NOT NULL,
  `charge_no` tinyint(3) unsigned DEFAULT NULL,
  `reverses_entry_id` bigint(20) unsigned DEFAULT NULL,
  `reason` varchar(500) DEFAULT NULL,
  `actor_user_id` int(10) unsigned NOT NULL,
  `correlation_id` char(36) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`ledger_entry_id`),
  UNIQUE KEY `uq_otfl_item_entry` (`billing_item_id`,`entry_type`),
  UNIQUE KEY `uq_otfl_entry_ref` (`ledger_entry_id`,`student_id`,`fee_id`,`billing_item_id`),
  UNIQUE KEY `uq_otfl_one_charge` (`student_id`,`fee_id`,`charge_no`),
  UNIQUE KEY `uq_otfl_reverses` (`reverses_entry_id`),
  KEY `idx_otfl_student_fee` (`student_id`,`fee_id`),
  KEY `idx_otfl_item_ref` (`billing_item_id`,`student_id`,`fee_id`),
  KEY `idx_otfl_reverses_ref` (`reverses_entry_id`,`student_id`,`fee_id`,`billing_item_id`),
  CONSTRAINT `fk_otfl_item` FOREIGN KEY (`billing_item_id`, `student_id`, `fee_id`) REFERENCES `billing_items` (`billing_item_id`, `billing_student_id`, `fee_id`),
  CONSTRAINT `fk_otfl_reverses` FOREIGN KEY (`reverses_entry_id`, `student_id`, `fee_id`, `billing_item_id`) REFERENCES `one_time_fee_ledger` (`ledger_entry_id`, `student_id`, `fee_id`, `billing_item_id`),
  CONSTRAINT `fk_otfl_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `chk_otfl_shape` CHECK (`entry_type` = 'CHARGE' and `charge_no` is not null and `charge_no` = 1 and `reverses_entry_id` is null and `reason` is null or `entry_type` = 'REVERSAL' and `charge_no` is null and `reverses_entry_id` is not null and `reason` is not null and char_length(trim(`reason`)) > 0),
  CONSTRAINT `chk_otfl_correlation` CHECK (`correlation_id` is not null and char_length(`correlation_id`) = 36)
) ENGINE=InnoDB AUTO_INCREMENT=431 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_otfl_before_insert BEFORE INSERT ON one_time_fee_ledger FOR EACH ROW
BEGIN
    IF NEW.entry_type = 'CHARGE' AND NOT EXISTS (
        SELECT 1 FROM billing_items WHERE billing_item_id = NEW.billing_item_id AND behavior_snapshot = 'One-Time') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A One-Time ledger CHARGE must point at a One-Time fee schedule billing item.';
    END IF;
    IF NEW.entry_type = 'REVERSAL' AND NOT EXISTS (
        SELECT 1 FROM one_time_fee_ledger WHERE ledger_entry_id = NEW.reverses_entry_id AND entry_type = 'CHARGE') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A One-Time ledger REVERSAL must point at an existing CHARGE.';
    END IF;
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_otfl_no_update BEFORE UPDATE ON one_time_fee_ledger FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The One-Time fee ledger is append-only. Add a REVERSAL instead.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_otfl_no_delete BEFORE DELETE ON one_time_fee_ledger FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The One-Time fee ledger is append-only. Rows cannot be deleted.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_allocation_selections` (
  `payment_id` int(10) unsigned NOT NULL,
  `posting_source` enum('GATEWAY','CASHIER','CONCERN') NOT NULL,
  `selection_type` enum('ENROLLMENT_PRIORITY','ALL_OUTSTANDING','LEGACY_CATEGORY','SPECIFIC_ITEMS','FEE_GROUP') NOT NULL,
  `category_id` int(10) unsigned DEFAULT NULL COMMENT 'LEGACY_CATEGORY only: fee_categories.category_id as posted (no FK: Fee Catalogue owns it)',
  `fee_catalog_group_id` int(10) unsigned DEFAULT NULL COMMENT 'FEE_GROUP only: fee_catalog_groups.fee_catalog_group_id as posted (no FK: Fee Catalogue owns it)',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`payment_id`),
  CONSTRAINT `fk_pas_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`payment_id`),
  CONSTRAINT `chk_pas_targets` CHECK (`selection_type` = 'LEGACY_CATEGORY' and `category_id` is not null and `category_id` > 0 and `fee_catalog_group_id` is null or `selection_type` = 'FEE_GROUP' and `fee_catalog_group_id` is not null and `fee_catalog_group_id` > 0 and `category_id` is null or `selection_type` in ('ENROLLMENT_PRIORITY','ALL_OUTSTANDING','SPECIFIC_ITEMS') and `category_id` is null and `fee_catalog_group_id` is null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='S0-2b2a: the allocation selection of a posted payment. Payment & Ledger. Append-only.';
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_pas_no_update BEFORE UPDATE ON payment_allocation_selections FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment allocation selections are append-only. Post a correction instead.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_pas_no_delete BEFORE DELETE ON payment_allocation_selections FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment allocation selections are append-only. Rows cannot be deleted.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_allocations` (
  `allocation_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `payment_id` int(10) unsigned NOT NULL,
  `billing_item_id` int(10) unsigned NOT NULL,
  `allocated_amount` decimal(10,2) NOT NULL,
  `allocated_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`allocation_id`),
  UNIQUE KEY `uq_payment_billing_item` (`payment_id`,`billing_item_id`),
  KEY `idx_allocations_payment` (`payment_id`),
  KEY `idx_allocations_billing_item` (`billing_item_id`),
  CONSTRAINT `fk_allocations_billing_item` FOREIGN KEY (`billing_item_id`) REFERENCES `billing_items` (`billing_item_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_allocations_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`payment_id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=7197 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_unicode_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'NO_AUTO_VALUE_ON_ZERO' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `after_payment_allocations_insert` AFTER INSERT ON `payment_allocations` FOR EACH ROW BEGIN
    
    
    UPDATE `billing_items`
    SET `paid_amount` = `paid_amount` + NEW.allocated_amount
    WHERE `billing_item_id` = NEW.billing_item_id;
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_audit_outbox` (
  `audit_outbox_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `correlation_id` char(36) NOT NULL,
  `request_fingerprint` char(64) NOT NULL,
  `action` varchar(40) NOT NULL,
  `module_key` varchar(60) NOT NULL DEFAULT 'payment',
  `entity_type` varchar(60) NOT NULL,
  `entity_id` bigint(20) unsigned DEFAULT NULL,
  `detail` varchar(500) NOT NULL,
  `before_state` longtext DEFAULT NULL,
  `after_state` longtext DEFAULT NULL,
  `committed_result` longtext NOT NULL,
  `actor_user_id` int(10) unsigned DEFAULT NULL,
  `actor_user_name` varchar(150) DEFAULT NULL,
  `actor_role_key` varchar(40) DEFAULT NULL,
  `actor_ip_address` varchar(45) DEFAULT NULL,
  `actor_user_agent` varchar(255) DEFAULT NULL,
  `delivery_status` enum('Pending','Processing','Delivered','Failed') NOT NULL DEFAULT 'Pending',
  `attempt_count` smallint(5) unsigned NOT NULL DEFAULT 0,
  `next_attempt_at` datetime DEFAULT NULL,
  `last_attempt_at` datetime DEFAULT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `core_activity_log_id` bigint(20) unsigned DEFAULT NULL,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`audit_outbox_id`),
  UNIQUE KEY `uq_payment_audit_outbox_correlation` (`correlation_id`),
  KEY `idx_payment_audit_outbox_fingerprint` (`request_fingerprint`),
  KEY `idx_payment_audit_outbox_delivery` (`delivery_status`,`next_attempt_at`),
  KEY `idx_payment_audit_outbox_entity` (`entity_type`,`entity_id`,`created_at`),
  CONSTRAINT `chk_payment_audit_outbox_correlation` CHECK (char_length(trim(`correlation_id`)) = 36),
  CONSTRAINT `chk_payment_audit_outbox_fingerprint` CHECK (char_length(`request_fingerprint`) = 64),
  CONSTRAINT `chk_payment_audit_outbox_before_json` CHECK (`before_state` is null or json_valid(`before_state`)),
  CONSTRAINT `chk_payment_audit_outbox_after_json` CHECK (`after_state` is null or json_valid(`after_state`)),
  CONSTRAINT `chk_payment_audit_outbox_result_json` CHECK (json_valid(`committed_result`)),
  CONSTRAINT `chk_payment_audit_outbox_delivery_state` CHECK (`delivery_status` = 'Delivered' and `delivered_at` is not null and `core_activity_log_id` is not null or `delivery_status` <> 'Delivered')
) ENGINE=InnoDB AUTO_INCREMENT=26220 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_concern_assignments` (
  `assignment_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `concern_id` int(10) unsigned NOT NULL,
  `previous_handler_id` int(10) unsigned DEFAULT NULL,
  `new_handler_id` int(10) unsigned DEFAULT NULL,
  `assignment_type` enum('AUTO_SINGLE','AUTO_LOWEST_LOAD','QUEUED_UNASSIGNED','FIFO_WAKEUP','MANUAL_REASSIGN') NOT NULL,
  `assigned_by` int(10) unsigned DEFAULT NULL,
  `reason` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`assignment_id`),
  KEY `idx_pca_concern_time` (`concern_id`,`created_at`),
  KEY `idx_pca_new_handler` (`new_handler_id`),
  CONSTRAINT `fk_pca_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_pca_no_update` BEFORE UPDATE ON `payment_concern_assignments`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_assignments is append-only; updates are forbidden.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_pca_no_delete` BEFORE DELETE ON `payment_concern_assignments`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_assignments is append-only; deletes are forbidden.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_concern_bank_match_alerts` (
  `alert_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `concern_id` int(10) unsigned NOT NULL,
  `statement_id` int(10) unsigned NOT NULL,
  `match_outcome` enum('UNIQUE_MATCH','AMBIGUOUS_MATCH','NO_MATCH') NOT NULL,
  `candidate_count` int(10) unsigned NOT NULL DEFAULT 0,
  `candidate_bank_row_ids_json` text DEFAULT NULL,
  `notified_staff_id` int(10) unsigned DEFAULT NULL,
  `message` varchar(500) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`alert_id`),
  KEY `idx_pcbma_concern` (`concern_id`,`created_at`),
  KEY `idx_pcbma_statement` (`statement_id`),
  CONSTRAINT `fk_pcbma_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_pcbma_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_pcbma_no_update` BEFORE UPDATE ON `payment_concern_bank_match_alerts`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_bank_match_alerts is append-only; updates are forbidden.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_pcbma_no_delete` BEFORE DELETE ON `payment_concern_bank_match_alerts`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_bank_match_alerts is append-only; deletes are forbidden.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_concern_duplicate_links` (
  `duplicate_link_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `concern_id` int(10) unsigned NOT NULL,
  `related_concern_id` int(10) unsigned NOT NULL,
  `shared_hellomoney_reference` varchar(120) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`duplicate_link_id`),
  UNIQUE KEY `uq_pcdl_pair` (`concern_id`,`related_concern_id`),
  KEY `idx_pcdl_related` (`related_concern_id`),
  KEY `idx_pcdl_ref` (`shared_hellomoney_reference`),
  CONSTRAINT `fk_pcdl_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_pcdl_related` FOREIGN KEY (`related_concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_concern_sla_tracking` (
  `concern_id` int(10) unsigned NOT NULL,
  `target_business_days` tinyint(3) unsigned NOT NULL DEFAULT 3,
  `started_at` datetime NOT NULL,
  `sla_due_at` datetime NOT NULL,
  `is_paused` tinyint(1) NOT NULL DEFAULT 0,
  `pause_reason` enum('WAITING_STUDENT','WAITING_BANK') DEFAULT NULL,
  `paused_at` datetime DEFAULT NULL,
  `waiting_student_seconds` bigint(20) unsigned NOT NULL DEFAULT 0,
  `waiting_bank_seconds` bigint(20) unsigned NOT NULL DEFAULT 0,
  `total_paused_seconds` bigint(20) unsigned NOT NULL DEFAULT 0,
  `completed_at` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`concern_id`),
  KEY `idx_pcst_due_active` (`completed_at`,`is_paused`,`sla_due_at`),
  CONSTRAINT `fk_pcst_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_concern_staff_availability` (
  `staff_user_id` int(10) unsigned NOT NULL,
  `staff_name` varchar(150) NOT NULL,
  `role_key` varchar(64) NOT NULL DEFAULT 'accounting_officer',
  `availability_status` enum('Available','Busy','Offline') NOT NULL DEFAULT 'Offline',
  `updated_by` int(10) unsigned DEFAULT NULL,
  `is_admin_override` tinyint(1) NOT NULL DEFAULT 0,
  `override_reason` varchar(255) DEFAULT NULL,
  `last_status_change_at` datetime NOT NULL,
  `last_session_activity_at` datetime DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`staff_user_id`),
  KEY `idx_pcsa_status_role` (`availability_status`,`role_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_concern_timeline_events` (
  `event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `concern_id` int(10) unsigned NOT NULL,
  `event_type` varchar(64) NOT NULL,
  `actor_user_id` int(10) unsigned DEFAULT NULL,
  `actor_role` varchar(64) DEFAULT NULL,
  `previous_status` varchar(64) DEFAULT NULL,
  `new_status` varchar(64) DEFAULT NULL,
  `summary` varchar(500) NOT NULL,
  `metadata_json` longtext DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`event_id`),
  KEY `idx_pcte_concern_event` (`concern_id`,`event_id`),
  KEY `idx_pcte_type` (`event_type`),
  CONSTRAINT `fk_pcte_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_pcte_no_update` BEFORE UPDATE ON `payment_concern_timeline_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_timeline_events is append-only; updates are forbidden.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_pcte_no_delete` BEFORE DELETE ON `payment_concern_timeline_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_timeline_events is append-only; deletes are forbidden.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_concern_workflows` (
  `concern_id` int(10) unsigned NOT NULL,
  `student_number_snapshot` varchar(50) NOT NULL,
  `concern_category` enum('Payment Not Reflected','Incorrect Payment Amount','Duplicate Payment','Incorrect Payment Allocation','Missing or Invalid Payment Reference','Bank Transfer Verification','Other Payment-Related Concerns') NOT NULL,
  `hellomoney_reference` varchar(120) NOT NULL,
  `claimed_aub_reference` varchar(120) DEFAULT NULL,
  `claimed_payment_date` date NOT NULL,
  `claimed_amount` decimal(12,2) NOT NULL,
  `concern_description` text NOT NULL,
  `has_proof_attachment` tinyint(1) NOT NULL DEFAULT 0,
  `workflow_status` enum('Submitted','Under Review','Waiting for Student','Waiting for Bank Verification','Needs Manual Verification','Resolved','Rejected') NOT NULL DEFAULT 'Submitted',
  `assigned_staff_id` int(10) unsigned DEFAULT NULL,
  `queued_at` datetime DEFAULT NULL,
  `is_duplicate_flagged` tinyint(1) NOT NULL DEFAULT 0,
  `is_escalated` tinyint(1) NOT NULL DEFAULT 0,
  `escalated_by` int(10) unsigned DEFAULT NULL,
  `escalated_at` datetime DEFAULT NULL,
  `escalation_reason` text DEFAULT NULL,
  `verified_amount` decimal(12,2) DEFAULT NULL,
  `verified_payment_date` date DEFAULT NULL,
  `verified_aub_reference` varchar(120) DEFAULT NULL,
  `linked_bank_row_id` bigint(20) unsigned DEFAULT NULL,
  `verified_payment_channel` varchar(50) DEFAULT NULL,
  `verification_notes` text DEFAULT NULL,
  `verified_by` int(10) unsigned DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `ocr_manual_scan_count` int(10) unsigned NOT NULL DEFAULT 0,
  `ocr_last_scanned_at` datetime DEFAULT NULL,
  `applied_billing_id` int(10) unsigned DEFAULT NULL,
  `applied_payment_id` int(10) unsigned DEFAULT NULL,
  `correction_request_id` bigint(20) unsigned DEFAULT NULL,
  `requires_bank_verification` tinyint(1) NOT NULL DEFAULT 1,
  `requires_financial_action` tinyint(1) NOT NULL DEFAULT 0,
  `resolution_summary` text DEFAULT NULL,
  `resolved_by` int(10) unsigned DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `last_resolution_summary` text DEFAULT NULL,
  `last_resolved_at` datetime DEFAULT NULL,
  `rejection_reason` text DEFAULT NULL,
  `rejected_by` int(10) unsigned DEFAULT NULL,
  `rejected_at` datetime DEFAULT NULL,
  `reopen_count` int(10) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`concern_id`),
  KEY `idx_pcw_status_assigned` (`workflow_status`,`assigned_staff_id`),
  KEY `idx_pcw_unassigned_fifo` (`assigned_staff_id`,`queued_at`,`concern_id`),
  KEY `idx_pcw_hellomoney_ref` (`hellomoney_reference`),
  KEY `idx_pcw_linked_bank_row` (`linked_bank_row_id`),
  KEY `idx_pcw_correction_req` (`correction_request_id`),
  KEY `fk_pcw_applied_billing` (`applied_billing_id`),
  KEY `fk_pcw_applied_payment` (`applied_payment_id`),
  CONSTRAINT `fk_pcw_applied_billing` FOREIGN KEY (`applied_billing_id`) REFERENCES `billing` (`billing_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_pcw_applied_payment` FOREIGN KEY (`applied_payment_id`) REFERENCES `payments` (`payment_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_pcw_bank_row` FOREIGN KEY (`linked_bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_pcw_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_pcw_correction_request` FOREIGN KEY (`correction_request_id`) REFERENCES `billing_correction_requests` (`correction_request_id`) ON UPDATE CASCADE,
  CONSTRAINT `chk_pcw_claimed_amount_pos` CHECK (`claimed_amount` > 0.00),
  CONSTRAINT `chk_pcw_verified_amount_pos` CHECK (`verified_amount` is null or `verified_amount` > 0.00)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_concerns` (
  `concern_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `student_id` int(10) unsigned NOT NULL,
  `payment_id` int(10) unsigned DEFAULT NULL,
  `receipt_path` varchar(255) NOT NULL,
  `verification_status` enum('Pending','On Hold','Verified','Rejected') DEFAULT 'Pending',
  `ocr_status` enum('Processing','Completed','Failed','Not Scanned') NOT NULL DEFAULT 'Not Scanned',
  `remarks` text DEFAULT NULL,
  `hold_reason` text DEFAULT NULL,
  `held_by` int(10) unsigned DEFAULT NULL,
  `held_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` int(10) unsigned DEFAULT NULL,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`concern_id`),
  KEY `payment_id` (`payment_id`),
  KEY `idx_payment_concerns_student` (`student_id`),
  CONSTRAINT `fk_payment_concerns_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON UPDATE CASCADE,
  CONSTRAINT `payment_concerns_ibfk_1` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`payment_id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=2531 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_gateway_config` (
  `setting_key` varchar(64) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_gateway_settings` (
  `setting_key` varchar(50) NOT NULL,
  `setting_value` text DEFAULT NULL,
  `description` varchar(255) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_notifications` (
  `notification_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `recipient_user_id` int(10) unsigned NOT NULL,
  `event_key` varchar(120) NOT NULL,
  `title` varchar(150) NOT NULL,
  `body` varchar(500) NOT NULL,
  `target_url` varchar(255) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `read_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`notification_id`),
  UNIQUE KEY `uq_payment_notification_event` (`recipient_user_id`,`event_key`),
  KEY `idx_payment_notification_recipient` (`recipient_user_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=1573 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_posting_keys` (
  `posting_key` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'Exact, case-sensitive Ledger idempotency key, e.g. concern:42',
  `posting_source` enum('GATEWAY','CASHIER','CONCERN') NOT NULL,
  `payment_id` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`posting_key`),
  UNIQUE KEY `uq_ppk_payment` (`payment_id`),
  CONSTRAINT `fk_ppk_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`payment_id`),
  CONSTRAINT `chk_ppk_concern_key` CHECK (`posting_source` <> 'CONCERN' or `posting_key` regexp '^concern:[1-9][0-9]*$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='S0-2c: the Ledger idempotency key of a posted payment. Payment & Ledger. Append-only.';
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ppk_no_update BEFORE UPDATE ON payment_posting_keys FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment posting keys are append-only. Post a correction instead.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ppk_no_delete BEFORE DELETE ON payment_posting_keys FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment posting keys are append-only. Rows cannot be deleted.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_receipt_files` (
  `file_id` char(48) NOT NULL,
  `mime_type` varchar(20) NOT NULL,
  `byte_size` int(10) unsigned NOT NULL,
  `sha256` char(64) NOT NULL,
  `content` mediumblob NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`file_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_selection_items` (
  `payment_id` int(10) unsigned NOT NULL,
  `billing_item_id` int(10) unsigned NOT NULL,
  `position` smallint(5) unsigned NOT NULL COMMENT '1 = first item the payer listed',
  PRIMARY KEY (`payment_id`,`billing_item_id`),
  UNIQUE KEY `uq_psi_position` (`payment_id`,`position`),
  KEY `idx_psi_billing_item` (`billing_item_id`),
  CONSTRAINT `fk_psi_billing_item` FOREIGN KEY (`billing_item_id`) REFERENCES `billing_items` (`billing_item_id`),
  CONSTRAINT `fk_psi_selection` FOREIGN KEY (`payment_id`) REFERENCES `payment_allocation_selections` (`payment_id`),
  CONSTRAINT `chk_psi_position` CHECK (`position` >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='S0-2b2a: the billing items of a SPECIFIC_ITEMS selection, in the order given. Payment & Ledger. Append-only.';
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_psi_before_insert BEFORE INSERT ON payment_selection_items FOR EACH ROW
BEGIN
    IF NOT EXISTS (SELECT 1 FROM payment_allocation_selections WHERE payment_id = NEW.payment_id AND selection_type = 'SPECIFIC_ITEMS') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Selection items belong only to a SPECIFIC_ITEMS selection.';
    END IF;
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_psi_no_update BEFORE UPDATE ON payment_selection_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment selection items are append-only. Post a correction instead.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_psi_no_delete BEFORE DELETE ON payment_selection_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment selection items are append-only. Rows cannot be deleted.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payment_settings_audit` (
  `audit_id` int(11) NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(50) DEFAULT NULL,
  `old_value` text DEFAULT NULL,
  `new_value` text DEFAULT NULL,
  `changed_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`audit_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `payments` (
  `payment_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `student_id` int(10) unsigned NOT NULL,
  `billing_id` int(10) unsigned NOT NULL,
  `verified_by` int(10) unsigned DEFAULT NULL,
  `transaction_type` enum('Walk-in','Online','Payment Concern') NOT NULL,
  `payment_method` enum('Walk-in','Online','Bank Transfer') NOT NULL,
  `amount` decimal(10,2) NOT NULL COMMENT 'Amount applied to the student balance',
  `processing_fee` decimal(10,2) DEFAULT NULL COMMENT 'Gateway fee',
  `checkout_total` decimal(10,2) DEFAULT NULL COMMENT 'Amount actually charged by PayMongo',
  `category_id` int(11) DEFAULT NULL COMMENT 'ID of the designated fee category',
  `allocation_context` enum('ENROLLMENT_PRIORITY','SPECIFIC_ITEM') NOT NULL DEFAULT 'ENROLLMENT_PRIORITY',
  `billing_item_id` int(10) unsigned DEFAULT NULL,
  `checkout_session_id` varchar(255) DEFAULT NULL COMMENT 'PayMongo session ID',
  `payment_intent_id` varchar(255) DEFAULT NULL,
  `payment_method_id` varchar(255) DEFAULT NULL,
  `cash_received` decimal(10,2) DEFAULT NULL,
  `change_amount` decimal(10,2) DEFAULT NULL,
  `payment_channel` enum('Cash','GCash','Maya','Visa','Mastercard','Bank','PayMongo','QRPh') NOT NULL,
  `gateway_environment` enum('test','live') DEFAULT NULL,
  `reference_number` varchar(100) DEFAULT NULL,
  `payment_status` enum('Pending','Verified','Rejected','Failed','Cancelled','Expired') NOT NULL DEFAULT 'Pending',
  `payment_date` date NOT NULL,
  `remarks` text DEFAULT NULL,
  `receipt_number` varchar(50) DEFAULT NULL,
  `verified_at` timestamp NULL DEFAULT NULL,
  `expires_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`payment_id`),
  UNIQUE KEY `reference_number` (`reference_number`),
  UNIQUE KEY `receipt_number` (`receipt_number`),
  UNIQUE KEY `checkout_session_id` (`checkout_session_id`),
  UNIQUE KEY `payment_intent_id` (`payment_intent_id`),
  KEY `student_id` (`student_id`),
  KEY `billing_id` (`billing_id`),
  KEY `idx_payment_status` (`payment_status`),
  KEY `idx_payment_date` (`payment_date`),
  KEY `fk_payments_billing_item` (`billing_item_id`),
  KEY `idx_qr_pending_expiry` (`student_id`,`billing_id`,`payment_channel`,`payment_status`,`expires_at`),
  KEY `idx_payment_environment` (`gateway_environment`,`payment_status`),
  CONSTRAINT `fk_payments_billing_item` FOREIGN KEY (`billing_item_id`) REFERENCES `billing_items` (`billing_item_id`) ON DELETE SET NULL,
  CONSTRAINT `payments_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `payments_ibfk_2` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7763 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `paymongo_transactions` (
  `paymongo_transaction_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `payment_id` int(10) unsigned DEFAULT NULL,
  `checkout_session_id` varchar(150) DEFAULT NULL,
  `payment_intent_id` varchar(150) DEFAULT NULL,
  `paymongo_payment_id` varchar(150) DEFAULT NULL,
  `webhook_event_id` varchar(150) DEFAULT NULL,
  `event_type` varchar(100) DEFAULT NULL,
  `amount` decimal(10,2) NOT NULL DEFAULT 0.00,
  `convenience_fee` decimal(10,2) NOT NULL DEFAULT 0.00,
  `total_charged` decimal(10,2) NOT NULL DEFAULT 0.00,
  `signature_verified` tinyint(1) NOT NULL DEFAULT 0,
  `processing_status` enum('Received','Processing','Processed','Failed','Ignored') NOT NULL DEFAULT 'Received',
  `received_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `processed_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`paymongo_transaction_id`),
  UNIQUE KEY `checkout_session_id` (`checkout_session_id`),
  UNIQUE KEY `payment_intent_id` (`payment_intent_id`),
  UNIQUE KEY `paymongo_payment_id` (`paymongo_payment_id`),
  UNIQUE KEY `webhook_event_id` (`webhook_event_id`),
  KEY `idx_paymongo_payment` (`payment_id`),
  KEY `idx_paymongo_status` (`processing_status`),
  CONSTRAINT `fk_paymongo_transaction_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`payment_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=207 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ready_billing_assignments` (
  `assignment_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `position_no` int(10) unsigned NOT NULL,
  `confirmed_context` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`confirmed_context`)),
  `plan_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` enum('Pending','Processing','Held','Returned','Billed','NoChange','NeedsAttention') NOT NULL DEFAULT 'Pending',
  `claim_token` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `claim_expires_at` datetime(6) DEFAULT NULL,
  `billing_id` int(10) unsigned DEFAULT NULL,
  `result_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (`result_json` is null or json_valid(`result_json`)),
  `safe_error_code` varchar(80) DEFAULT NULL,
  `hold_reason` varchar(500) DEFAULT NULL,
  `return_remarks` varchar(500) DEFAULT NULL,
  `returned_by` int(10) unsigned DEFAULT NULL,
  `returned_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`assignment_id`),
  UNIQUE KEY `uq_ready_run_student` (`run_id`,`student_id`),
  UNIQUE KEY `uq_ready_run_position` (`run_id`,`position_no`),
  KEY `ix_ready_pending` (`run_id`,`status`,`position_no`),
  KEY `fk_ready_assignment_student` (`student_id`),
  KEY `fk_ready_assignment_billing` (`billing_id`),
  CONSTRAINT `fk_ready_assignment_billing` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_ready_assignment_run` FOREIGN KEY (`run_id`) REFERENCES `ready_billing_runs` (`run_id`),
  CONSTRAINT `fk_ready_assignment_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `ck_ready_hold_reason` CHECK (`status` <> 'Held' or `hold_reason` is not null and char_length(trim(`hold_reason`)) > 0),
  CONSTRAINT `ck_ready_claim` CHECK (`status` <> 'Processing' or `claim_token` is not null and `claim_expires_at` is not null),
  CONSTRAINT `ck_ready_return_remarks` CHECK (`status` <> 'Returned' or `return_remarks` is not null and char_length(trim(`return_remarks`)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ready_billing_events` (
  `event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `assignment_id` bigint(20) unsigned DEFAULT NULL,
  `academic_term_id` int(10) unsigned NOT NULL,
  `student_id` int(10) unsigned DEFAULT NULL,
  `actor_id` int(10) unsigned NOT NULL,
  `action` varchar(40) NOT NULL,
  `metadata_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`metadata_json`)),
  `reason` varchar(500) DEFAULT NULL,
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`event_id`),
  KEY `ix_ready_event_run` (`run_id`,`event_id`),
  KEY `fk_ready_event_assignment` (`assignment_id`),
  KEY `fk_ready_event_term` (`academic_term_id`),
  KEY `fk_ready_event_student` (`student_id`),
  CONSTRAINT `fk_ready_event_assignment` FOREIGN KEY (`assignment_id`) REFERENCES `ready_billing_assignments` (`assignment_id`),
  CONSTRAINT `fk_ready_event_run` FOREIGN KEY (`run_id`) REFERENCES `ready_billing_runs` (`run_id`),
  CONSTRAINT `fk_ready_event_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `fk_ready_event_term` FOREIGN KEY (`academic_term_id`) REFERENCES `academic_terms` (`academic_term_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ready_events_no_update BEFORE UPDATE ON ready_billing_events FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing audit history is append only.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ready_events_no_delete BEFORE DELETE ON ready_billing_events FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing audit history is append only.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ready_billing_run_revisions` (
  `revision_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `run_id` bigint(20) unsigned NOT NULL,
  `revision_no` int(10) unsigned NOT NULL,
  `manifest_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `confirmed_manifest` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`confirmed_manifest`)),
  `duplicate_report_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (`duplicate_report_json` is null or json_valid(`duplicate_report_json`)),
  `summary_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (`summary_json` is null or json_valid(`summary_json`)),
  `submitted_by` int(10) unsigned NOT NULL,
  `submitted_by_name_snapshot` varchar(160) DEFAULT NULL,
  `submitted_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `expires_at` datetime(6) NOT NULL,
  `remarks` varchar(500) DEFAULT NULL,
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`revision_id`),
  UNIQUE KEY `uq_ready_run_revision` (`run_id`,`revision_no`),
  CONSTRAINT `fk_ready_rev_run` FOREIGN KEY (`run_id`) REFERENCES `ready_billing_runs` (`run_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ready_run_revisions_no_update BEFORE UPDATE ON ready_billing_run_revisions FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing revision snapshots are append only.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ready_run_revisions_no_delete BEFORE DELETE ON ready_billing_run_revisions FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing revision snapshots are append only.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ready_billing_runs` (
  `run_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `academic_term_id` int(10) unsigned NOT NULL,
  `parent_run_id` bigint(20) unsigned DEFAULT NULL,
  `operation` enum('Generate','AddMissing','Reprocess') NOT NULL,
  `revision_no` int(10) unsigned NOT NULL DEFAULT 1,
  `actor_id` int(10) unsigned NOT NULL,
  `submitted_by` int(10) unsigned DEFAULT NULL,
  `submitted_by_name_snapshot` varchar(160) DEFAULT NULL,
  `submitted_at` datetime(6) DEFAULT NULL,
  `expires_at` datetime(6) DEFAULT NULL,
  `approved_by` int(10) unsigned DEFAULT NULL,
  `approved_by_name_snapshot` varchar(160) DEFAULT NULL,
  `approved_at` datetime(6) DEFAULT NULL,
  `returned_by` int(10) unsigned DEFAULT NULL,
  `returned_at` datetime(6) DEFAULT NULL,
  `return_remarks` varchar(1000) DEFAULT NULL,
  `cancelled_by` int(10) unsigned DEFAULT NULL,
  `cancelled_at` datetime(6) DEFAULT NULL,
  `cancellation_reason` varchar(500) DEFAULT NULL,
  `source_retrieved_at` datetime(6) DEFAULT NULL,
  `eligibility_cutoff_at` datetime(6) DEFAULT NULL,
  `request_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `session_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `manifest_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `confirmed_manifest` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`confirmed_manifest`)),
  `duplicate_report_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (`duplicate_report_json` is null or json_valid(`duplicate_report_json`)),
  `summary_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (`summary_json` is null or json_valid(`summary_json`)),
  `status` enum('DRAFT','SUBMITTED','RETURNED_FOR_CORRECTION','RESUBMITTED','APPROVED_PENDING_POSTING','POSTED','EXPIRED','CANCELLED','POSTING_FAILED','Running','Completed','CompletedWithExceptions') NOT NULL DEFAULT 'SUBMITTED',
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `completed_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`run_id`),
  UNIQUE KEY `uq_ready_actor_request` (`actor_id`,`request_key`),
  KEY `fk_ready_run_term` (`academic_term_id`),
  KEY `ix_ready_run_parent` (`parent_run_id`),
  KEY `ix_ready_run_status_submitted` (`status`,`submitted_at`),
  CONSTRAINT `fk_ready_run_parent` FOREIGN KEY (`parent_run_id`) REFERENCES `ready_billing_runs` (`run_id`),
  CONSTRAINT `fk_ready_run_term` FOREIGN KEY (`academic_term_id`) REFERENCES `academic_terms` (`academic_term_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `ready_billing_student_states` (
  `academic_term_id` int(10) unsigned NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `state` enum('Held','NeedsAttention') NOT NULL,
  `reason` varchar(500) NOT NULL,
  `safe_error_code` varchar(80) DEFAULT NULL,
  `actor_id` int(10) unsigned NOT NULL,
  `assignment_id` bigint(20) unsigned NOT NULL,
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`academic_term_id`,`student_id`),
  KEY `fk_ready_state_student` (`student_id`),
  KEY `fk_ready_state_assignment` (`assignment_id`),
  CONSTRAINT `fk_ready_state_assignment` FOREIGN KEY (`assignment_id`) REFERENCES `ready_billing_assignments` (`assignment_id`),
  CONSTRAINT `fk_ready_state_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `fk_ready_state_term` FOREIGN KEY (`academic_term_id`) REFERENCES `academic_terms` (`academic_term_id`),
  CONSTRAINT `ck_ready_state_reason` CHECK (char_length(trim(`reason`)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `scholarships` (
  `scholarship_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `student_id` int(10) unsigned NOT NULL,
  `billing_id` int(10) unsigned DEFAULT NULL,
  `approved_by` int(10) unsigned DEFAULT NULL,
  `discount_amount` decimal(10,2) DEFAULT NULL,
  `scholarship_name` varchar(100) NOT NULL,
  `discount_type` enum('Percentage','Fixed Amount') NOT NULL,
  `discount_percentage` decimal(5,2) DEFAULT NULL,
  `status` enum('Active','Revoked','Expired') DEFAULT 'Active',
  `approved_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`scholarship_id`),
  KEY `student_id` (`student_id`),
  KEY `billing_id` (`billing_id`),
  CONSTRAINT `fk_scholarships_billing` FOREIGN KEY (`billing_id`) REFERENCES `billing` (`billing_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `scholarships_ibfk_1` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sale_book_details` (
  `sale_book_detail_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sale_item_id` int(10) unsigned NOT NULL,
  `book_title` varchar(255) NOT NULL,
  `author` varchar(255) DEFAULT NULL,
  `publisher` varchar(255) DEFAULT NULL,
  `edition` varchar(100) DEFAULT NULL,
  `isbn` varchar(32) DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created_by` int(10) unsigned DEFAULT NULL,
  `updated_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`sale_book_detail_id`),
  UNIQUE KEY `uq_school_sale_book_item` (`sale_item_id`),
  KEY `idx_school_sale_book_isbn` (`isbn`),
  CONSTRAINT `fk_school_sale_book_item` FOREIGN KEY (`sale_item_id`) REFERENCES `school_sale_items` (`sale_item_id`),
  CONSTRAINT `chk_school_sale_book_title_nonblank` CHECK (char_length(trim(`book_title`)) > 0),
  CONSTRAINT `chk_school_sale_book_author_nonblank` CHECK (`author` is null or char_length(trim(`author`)) > 0),
  CONSTRAINT `chk_school_sale_book_publisher_nonblank` CHECK (`publisher` is null or char_length(trim(`publisher`)) > 0),
  CONSTRAINT `chk_school_sale_book_edition_nonblank` CHECK (`edition` is null or char_length(trim(`edition`)) > 0),
  CONSTRAINT `chk_school_sale_book_isbn_format` CHECK (`isbn` is null or char_length(trim(`isbn`)) between 10 and 32 and `isbn` regexp '^[0-9Xx -]+$'),
  CONSTRAINT `chk_school_sale_book_notes_nonblank` CHECK (`notes` is null or char_length(trim(`notes`)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sale_categories` (
  `sale_category_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `category_code` varchar(60) NOT NULL,
  `category_name` varchar(100) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `status` enum('Draft','Active','Inactive','Archived') NOT NULL DEFAULT 'Draft',
  `created_by` int(10) unsigned DEFAULT NULL,
  `updated_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`sale_category_id`),
  UNIQUE KEY `uq_school_sale_category_code` (`category_code`),
  KEY `idx_school_sale_category_status_sort` (`status`,`sort_order`)
) ENGINE=InnoDB AUTO_INCREMENT=99 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sale_item_applicability` (
  `sale_item_applicability_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sale_item_id` int(10) unsigned NOT NULL,
  `program_code` varchar(60) DEFAULT NULL,
  `year_level` varchar(20) DEFAULT NULL,
  `status` enum('Active','Inactive') NOT NULL DEFAULT 'Active',
  `created_by` int(10) unsigned DEFAULT NULL,
  `updated_by` int(10) unsigned DEFAULT NULL,
  `deactivated_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `deactivated_at` datetime DEFAULT NULL,
  `active_program_scope` varchar(60) GENERATED ALWAYS AS (case when `status` = 'Active' then coalesce(nullif(trim(`program_code`),''),'__ANY__') else NULL end) STORED,
  `active_year_scope` varchar(20) GENERATED ALWAYS AS (case when `status` = 'Active' then coalesce(nullif(trim(`year_level`),''),'__ANY__') else NULL end) STORED,
  PRIMARY KEY (`sale_item_applicability_id`),
  UNIQUE KEY `uq_school_sale_item_active_scope` (`sale_item_id`,`active_program_scope`,`active_year_scope`),
  KEY `idx_school_sale_applicability_item_status` (`sale_item_id`,`status`),
  KEY `idx_school_sale_applicability_student_scope` (`program_code`,`year_level`,`status`),
  CONSTRAINT `fk_school_sale_applicability_item` FOREIGN KEY (`sale_item_id`) REFERENCES `school_sale_items` (`sale_item_id`),
  CONSTRAINT `chk_school_sale_applicability_scope` CHECK (nullif(trim(`program_code`),'') is not null or nullif(trim(`year_level`),'') is not null),
  CONSTRAINT `chk_school_sale_applicability_deactivation` CHECK (`status` = 'Active' and `deactivated_at` is null and `deactivated_by` is null or `status` = 'Inactive')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sale_item_types` (
  `sale_item_type_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `type_code` varchar(60) NOT NULL,
  `type_name` varchar(120) NOT NULL,
  `metadata_profile` varchar(60) NOT NULL,
  `status` enum('Active','Inactive') NOT NULL DEFAULT 'Active',
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `created_by` int(10) unsigned DEFAULT NULL,
  `updated_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`sale_item_type_id`),
  UNIQUE KEY `uq_school_sale_item_type_code` (`type_code`),
  UNIQUE KEY `uq_school_sale_item_type_name` (`type_name`),
  KEY `idx_school_sale_item_type_status_sort` (`status`,`sort_order`)
) ENGINE=InnoDB AUTO_INCREMENT=99 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sale_item_variants` (
  `sale_variant_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `sale_item_id` int(10) unsigned NOT NULL,
  `variant_code` varchar(60) NOT NULL,
  `variant_name` varchar(120) NOT NULL,
  `sku` varchar(80) DEFAULT NULL,
  `size_label` varchar(60) DEFAULT NULL,
  `variant_metadata` longtext DEFAULT NULL,
  `sort_order` smallint(5) unsigned NOT NULL DEFAULT 0,
  `status` enum('Draft','Active','Inactive','Archived') NOT NULL DEFAULT 'Draft',
  `created_by` int(10) unsigned DEFAULT NULL,
  `updated_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`sale_variant_id`),
  UNIQUE KEY `uq_school_sale_variant_code` (`sale_item_id`,`variant_code`),
  UNIQUE KEY `uq_school_sale_variant_sku` (`sku`),
  KEY `idx_school_sale_variant_item_status_sort` (`sale_item_id`,`status`,`sort_order`),
  CONSTRAINT `fk_school_sale_variant_item` FOREIGN KEY (`sale_item_id`) REFERENCES `school_sale_items` (`sale_item_id`),
  CONSTRAINT `chk_school_sale_variant_code_nonblank` CHECK (char_length(trim(`variant_code`)) > 0),
  CONSTRAINT `chk_school_sale_variant_name_nonblank` CHECK (char_length(trim(`variant_name`)) > 0),
  CONSTRAINT `chk_school_sale_variant_metadata_json` CHECK (`variant_metadata` is null or json_valid(`variant_metadata`))
) ENGINE=InnoDB AUTO_INCREMENT=93 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sale_items` (
  `sale_item_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `item_code` varchar(60) NOT NULL,
  `sale_category_id` int(10) unsigned NOT NULL,
  `sale_item_type_id` int(10) unsigned NOT NULL,
  `item_name` varchar(150) NOT NULL,
  `description` text DEFAULT NULL,
  `applicability_mode` enum('ALL','RESTRICTED') NOT NULL DEFAULT 'ALL',
  `status` enum('Draft','Active','Inactive','Archived') NOT NULL DEFAULT 'Draft',
  `created_by` int(10) unsigned DEFAULT NULL,
  `updated_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`sale_item_id`),
  UNIQUE KEY `uq_school_sale_item_code` (`item_code`),
  KEY `idx_school_sale_item_category_status` (`sale_category_id`,`status`),
  KEY `idx_school_sale_item_type_status` (`sale_item_type_id`,`status`),
  KEY `idx_school_sale_item_name` (`item_name`),
  CONSTRAINT `fk_school_sale_item_category` FOREIGN KEY (`sale_category_id`) REFERENCES `school_sale_categories` (`sale_category_id`),
  CONSTRAINT `fk_school_sale_item_type` FOREIGN KEY (`sale_item_type_id`) REFERENCES `school_sale_item_types` (`sale_item_type_id`)
) ENGINE=InnoDB AUTO_INCREMENT=93 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sale_variant_prices` (
  `sale_variant_price_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `sale_variant_id` int(10) unsigned NOT NULL,
  `amount` decimal(10,2) NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'PHP',
  `effective_from` datetime NOT NULL,
  `effective_to` datetime DEFAULT NULL,
  `status` enum('Draft','Active','Retired','Cancelled') NOT NULL DEFAULT 'Draft',
  `created_by` int(10) unsigned DEFAULT NULL,
  `updated_by` int(10) unsigned DEFAULT NULL,
  `activated_by` int(10) unsigned DEFAULT NULL,
  `retired_by` int(10) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `activated_at` datetime DEFAULT NULL,
  `retired_at` datetime DEFAULT NULL,
  PRIMARY KEY (`sale_variant_price_id`),
  UNIQUE KEY `uq_school_sale_variant_price_start` (`sale_variant_id`,`effective_from`),
  KEY `idx_school_sale_variant_price_current` (`sale_variant_id`,`status`,`effective_from`,`effective_to`),
  CONSTRAINT `fk_school_sale_variant_price_variant` FOREIGN KEY (`sale_variant_id`) REFERENCES `school_sale_item_variants` (`sale_variant_id`),
  CONSTRAINT `chk_school_sale_variant_price_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_school_sale_variant_price_currency` CHECK (char_length(trim(`currency`)) = 3),
  CONSTRAINT `chk_school_sale_variant_price_window` CHECK (`effective_to` is null or `effective_to` > `effective_from`)
) ENGINE=InnoDB AUTO_INCREMENT=93 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sales_closing_events` (
  `closing_event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `closing_id` bigint(20) unsigned NOT NULL,
  `event_type` varchar(40) NOT NULL,
  `before_status` varchar(30) DEFAULT NULL,
  `after_status` varchar(30) NOT NULL,
  `metadata_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`metadata_json`)),
  `remarks` varchar(500) DEFAULT NULL,
  `actor_user_id` int(10) unsigned NOT NULL,
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`closing_event_id`),
  KEY `ix_ss_closing_events_closing` (`closing_id`,`closing_event_id`),
  CONSTRAINT `fk_ss_closing_event_closing` FOREIGN KEY (`closing_id`) REFERENCES `school_sales_daily_closings` (`closing_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ss_closing_events_no_update BEFORE UPDATE ON school_sales_closing_events FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales closing audit history is append only.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ss_closing_events_no_delete BEFORE DELETE ON school_sales_closing_events FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales closing audit history cannot be deleted.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sales_daily_closings` (
  `closing_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `business_date` date NOT NULL,
  `cashier_user_id` int(10) unsigned NOT NULL,
  `opening_cash` decimal(12,2) NOT NULL,
  `cash_sales_total` decimal(12,2) NOT NULL DEFAULT 0.00,
  `approved_refunds_total` decimal(12,2) NOT NULL DEFAULT 0.00,
  `expected_cash` decimal(12,2) NOT NULL DEFAULT 0.00,
  `actual_cash` decimal(12,2) DEFAULT NULL,
  `variance_amount` decimal(12,2) DEFAULT NULL,
  `cashier_remarks` varchar(500) DEFAULT NULL,
  `status` enum('OPEN','SUBMITTED','VERIFIED','DISCREPANCY_ESCALATED','RESOLVED') NOT NULL DEFAULT 'OPEN',
  `submitted_at` datetime(6) DEFAULT NULL,
  `verified_by` int(10) unsigned DEFAULT NULL,
  `verified_at` datetime(6) DEFAULT NULL,
  `verification_remarks` varchar(500) DEFAULT NULL,
  `escalated_by` int(10) unsigned DEFAULT NULL,
  `escalated_at` datetime(6) DEFAULT NULL,
  `escalation_reason` varchar(500) DEFAULT NULL,
  `resolved_by` int(10) unsigned DEFAULT NULL,
  `resolved_at` datetime(6) DEFAULT NULL,
  `resolution_remarks` varchar(500) DEFAULT NULL,
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`closing_id`),
  UNIQUE KEY `uq_ss_daily_closing_date_cashier` (`business_date`,`cashier_user_id`),
  KEY `ix_ss_daily_closing_status` (`status`,`business_date`),
  CONSTRAINT `ck_ss_closing_nonnegative` CHECK (`opening_cash` >= 0 and `cash_sales_total` >= 0 and `approved_refunds_total` >= 0 and (`actual_cash` is null or `actual_cash` >= 0)),
  CONSTRAINT `ck_ss_closing_officer_distinct` CHECK (`verified_by` is null or `verified_by` <> `cashier_user_id`),
  CONSTRAINT `ck_ss_closing_manager_distinct` CHECK (`resolved_by` is null or `resolved_by` <> `cashier_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sales_inventory` (
  `sale_variant_id` int(10) unsigned NOT NULL,
  `available_qty` int(11) NOT NULL DEFAULT 0,
  `low_stock_threshold` int(10) unsigned NOT NULL DEFAULT 5,
  `updated_by` int(10) unsigned DEFAULT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `updated_at` datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
  PRIMARY KEY (`sale_variant_id`),
  KEY `ix_ss_inventory_low` (`available_qty`,`low_stock_threshold`),
  CONSTRAINT `fk_ss_inventory_variant` FOREIGN KEY (`sale_variant_id`) REFERENCES `school_sale_item_variants` (`sale_variant_id`),
  CONSTRAINT `ck_ss_inventory_nonnegative` CHECK (`available_qty` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sales_inventory_movements` (
  `movement_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `idempotency_key` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `sale_variant_id` int(10) unsigned NOT NULL,
  `movement_type` enum('INITIAL_STOCK','STOCK_IN','SALE_DEDUCTION','MANUAL_ADJUSTMENT','RETURN_RESTOCK','DAMAGE_REPORT') NOT NULL,
  `quantity_delta` int(11) NOT NULL,
  `balance_before` int(11) NOT NULL,
  `balance_after` int(11) NOT NULL,
  `reference_type` varchar(40) DEFAULT NULL,
  `reference_id` bigint(20) unsigned DEFAULT NULL,
  `reason` varchar(500) NOT NULL,
  `actor_user_id` int(10) unsigned NOT NULL,
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`movement_id`),
  UNIQUE KEY `uq_ss_inv_mov_idem` (`idempotency_key`),
  KEY `ix_ss_inv_mov_variant_time` (`sale_variant_id`,`created_at`,`movement_id`),
  KEY `ix_ss_inv_mov_ref` (`reference_type`,`reference_id`),
  CONSTRAINT `fk_ss_inv_mov_variant` FOREIGN KEY (`sale_variant_id`) REFERENCES `school_sale_item_variants` (`sale_variant_id`),
  CONSTRAINT `ck_ss_inv_mov_delta` CHECK (`quantity_delta` <> 0),
  CONSTRAINT `ck_ss_inv_mov_balances` CHECK (`balance_before` >= 0 and `balance_after` >= 0 and `balance_after` = `balance_before` + `quantity_delta`),
  CONSTRAINT `ck_ss_inv_mov_reason` CHECK (char_length(trim(`reason`)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ss_inv_movements_no_update BEFORE UPDATE ON school_sales_inventory_movements FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales inventory movements are append only.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ss_inv_movements_no_delete BEFORE DELETE ON school_sales_inventory_movements FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales inventory movements cannot be deleted.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sales_return_inspections` (
  `inspection_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cashier_sale_void_id` bigint(20) unsigned NOT NULL,
  `sale_variant_id` int(10) unsigned NOT NULL,
  `returned_quantity` int(10) unsigned NOT NULL,
  `inspection_result` enum('RESELLABLE','DAMAGED_NON_RESELLABLE') NOT NULL,
  `inspection_notes` varchar(500) NOT NULL,
  `inspected_by` int(10) unsigned NOT NULL,
  `restock_movement_id` bigint(20) unsigned DEFAULT NULL,
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `inspected_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  PRIMARY KEY (`inspection_id`),
  UNIQUE KEY `uq_ss_return_inspection_void` (`cashier_sale_void_id`),
  KEY `ix_ss_return_inspection_variant` (`sale_variant_id`,`inspected_at`),
  KEY `fk_ss_return_insp_movement` (`restock_movement_id`),
  CONSTRAINT `fk_ss_return_insp_movement` FOREIGN KEY (`restock_movement_id`) REFERENCES `school_sales_inventory_movements` (`movement_id`),
  CONSTRAINT `fk_ss_return_insp_variant` FOREIGN KEY (`sale_variant_id`) REFERENCES `school_sale_item_variants` (`sale_variant_id`),
  CONSTRAINT `ck_ss_return_insp_qty` CHECK (`returned_quantity` > 0),
  CONSTRAINT `ck_ss_return_insp_notes` CHECK (char_length(trim(`inspection_notes`)) > 0),
  CONSTRAINT `ck_ss_return_insp_restock` CHECK (`inspection_result` = 'RESELLABLE' and `restock_movement_id` is not null or `inspection_result` = 'DAMAGED_NON_RESELLABLE' and `restock_movement_id` is null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ss_return_inspections_no_update BEFORE UPDATE ON school_sales_return_inspections FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales return inspections are append only.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_ss_return_inspections_no_delete BEFORE DELETE ON school_sales_return_inspections FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales return inspections cannot be deleted.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `service_event_delivery_log` (
  `delivery_log_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_id` bigint(20) unsigned NOT NULL,
  `attempt_number` smallint(5) unsigned NOT NULL,
  `worker_id` varchar(100) NOT NULL,
  `outcome` enum('Delivered','RetryScheduled','DeadLettered','Requeued') NOT NULL,
  `detail` varchar(500) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`delivery_log_id`),
  KEY `idx_sedl_event` (`event_id`,`delivery_log_id`),
  CONSTRAINT `fk_sedl_event` FOREIGN KEY (`event_id`) REFERENCES `service_event_outbox` (`event_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_sedl_no_update` BEFORE UPDATE ON `service_event_delivery_log`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='service_event_delivery_log is append-only; updates are forbidden.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER `trg_sedl_no_delete` BEFORE DELETE ON `service_event_delivery_log`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='service_event_delivery_log is append-only; deletes are forbidden.';
END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `service_event_outbox` (
  `event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `event_uuid` char(36) NOT NULL,
  `source_service` enum('payment_ledger','billing','evidence_ocr','bank_reconciliation','school_sales','fee_catalogue') NOT NULL,
  `event_type` varchar(80) NOT NULL,
  `idempotency_key` varchar(160) NOT NULL,
  `correlation_id` char(36) DEFAULT NULL,
  `aggregate_type` varchar(60) NOT NULL,
  `aggregate_id` varchar(80) NOT NULL,
  `payload_json` longtext NOT NULL CHECK (json_valid(`payload_json`)),
  `status` enum('Pending','Claimed','Delivered','Failed','DeadLetter') NOT NULL DEFAULT 'Pending',
  `attempt_count` smallint(5) unsigned NOT NULL DEFAULT 0,
  `max_attempts` smallint(5) unsigned NOT NULL DEFAULT 5,
  `next_attempt_at` datetime NOT NULL DEFAULT current_timestamp(),
  `claimed_by` varchar(100) DEFAULT NULL,
  `claimed_at` datetime DEFAULT NULL,
  `delivered_at` datetime DEFAULT NULL,
  `last_error` varchar(500) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`event_id`),
  UNIQUE KEY `uq_seo_event_uuid` (`event_uuid`),
  UNIQUE KEY `uq_seo_source_idempotency` (`source_service`,`idempotency_key`),
  KEY `idx_seo_poll` (`status`,`next_attempt_at`,`event_id`),
  KEY `idx_seo_service_type` (`source_service`,`event_type`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `service_worker_heartbeats` (
  `worker_name` varchar(80) NOT NULL,
  `last_heartbeat_at` datetime NOT NULL,
  `last_batch_processed` int(10) unsigned NOT NULL DEFAULT 0,
  `last_batch_delivered` int(10) unsigned NOT NULL DEFAULT 0,
  `last_batch_failed` int(10) unsigned NOT NULL DEFAULT 0,
  `last_error` varchar(500) DEFAULT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`worker_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `student_credit_ledger` (
  `credit_entry_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `idempotency_key` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `student_id` int(10) unsigned NOT NULL,
  `entry_type` enum('CREDIT_DEPOSIT','CREDIT_APPLICATION','CREDIT_REFUND') NOT NULL,
  `source_type` enum('OVERPAYMENT','OR03_ADJUSTMENT','MANUAL_AUTHORIZED','REFUND_WORKFLOW') NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `source_billing_id` int(10) unsigned DEFAULT NULL,
  `source_billing_item_id` int(10) unsigned DEFAULT NULL,
  `source_payment_id` int(10) unsigned DEFAULT NULL,
  `source_adjustment_id` bigint(20) unsigned DEFAULT NULL,
  `applied_billing_id` int(10) unsigned DEFAULT NULL,
  `applied_billing_item_id` int(10) unsigned DEFAULT NULL,
  `reference_number` varchar(120) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `actor_user_id` int(10) unsigned NOT NULL,
  `approved_by` int(10) unsigned DEFAULT NULL,
  `effective_posted_at` datetime(6) NOT NULL DEFAULT current_timestamp(6),
  `correlation_id` char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`credit_entry_id`),
  UNIQUE KEY `uq_student_credit_idem` (`idempotency_key`),
  KEY `ix_student_credit_student_time` (`student_id`,`effective_posted_at`),
  KEY `ix_student_credit_type_time` (`entry_type`,`effective_posted_at`),
  KEY `fk_student_credit_src_billing` (`source_billing_id`),
  KEY `fk_student_credit_src_item` (`source_billing_item_id`),
  KEY `fk_student_credit_src_payment` (`source_payment_id`),
  KEY `fk_student_credit_src_adj` (`source_adjustment_id`),
  KEY `fk_student_credit_app_billing` (`applied_billing_id`),
  KEY `fk_student_credit_app_item` (`applied_billing_item_id`),
  CONSTRAINT `fk_student_credit_app_billing` FOREIGN KEY (`applied_billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_student_credit_app_item` FOREIGN KEY (`applied_billing_item_id`) REFERENCES `billing_items` (`billing_item_id`),
  CONSTRAINT `fk_student_credit_src_adj` FOREIGN KEY (`source_adjustment_id`) REFERENCES `billing_adjustments` (`adjustment_id`),
  CONSTRAINT `fk_student_credit_src_billing` FOREIGN KEY (`source_billing_id`) REFERENCES `billing` (`billing_id`),
  CONSTRAINT `fk_student_credit_src_item` FOREIGN KEY (`source_billing_item_id`) REFERENCES `billing_items` (`billing_item_id`),
  CONSTRAINT `fk_student_credit_src_payment` FOREIGN KEY (`source_payment_id`) REFERENCES `payments` (`payment_id`),
  CONSTRAINT `fk_student_credit_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`),
  CONSTRAINT `ck_student_credit_amount` CHECK (`amount` > 0),
  CONSTRAINT `ck_student_credit_reason` CHECK (char_length(trim(`reason`)) > 0),
  CONSTRAINT `ck_student_credit_outflow_approval` CHECK (`entry_type` = 'CREDIT_DEPOSIT' or `approved_by` is not null and `approved_by` <> `actor_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_student_credit_no_update BEFORE UPDATE ON student_credit_ledger FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Student credit ledger entries are append only.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!50003 SET @saved_cs_client      = @@character_set_client */ ;
/*!50003 SET @saved_cs_results     = @@character_set_results */ ;
/*!50003 SET @saved_col_connection = @@collation_connection */ ;
/*!50003 SET character_set_client  = utf8mb4 */ ;
/*!50003 SET character_set_results = utf8mb4 */ ;
/*!50003 SET collation_connection  = utf8mb4_uca1400_ai_ci */ ;
/*!50003 SET @saved_sql_mode       = @@sql_mode */ ;
/*!50003 SET sql_mode              = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION' */ ;
DELIMITER ;;
/*!50003 CREATE*/ /*!50017 */ /*!50003 TRIGGER trg_student_credit_no_delete BEFORE DELETE ON student_credit_ledger FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Student credit ledger entries cannot be deleted.'; END 
*/;;
DELIMITER ;
/*!50003 SET sql_mode              = @saved_sql_mode */ ;
/*!50003 SET character_set_client  = @saved_cs_client */ ;
/*!50003 SET character_set_results = @saved_cs_results */ ;
/*!50003 SET collation_connection  = @saved_col_connection */ ;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `students` (
  `student_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int(10) unsigned NOT NULL,
  `student_number` varchar(50) NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `course` varchar(100) NOT NULL,
  `year_level` enum('1','2','3','4') NOT NULL,
  `section` varchar(50) DEFAULT NULL,
  `contact_number` varchar(20) DEFAULT NULL,
  `status` enum('Enrolled','Not Enrolled','Graduated','Dropped') DEFAULT 'Not Enrolled',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `last_sync_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`student_id`),
  UNIQUE KEY `student_number` (`student_number`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3738 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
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
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE IF NOT EXISTS `school_sales_inventory_alerts` (
  `sale_variant_id` int(10) unsigned NOT NULL,
  `alert_state` enum('OK','LOW_STOCK','OUT_OF_STOCK') NOT NULL DEFAULT 'OK',
  `alert_cycle_no` int(10) unsigned NOT NULL DEFAULT 0,
  `last_qty` int(11) NOT NULL DEFAULT 0,
  `last_threshold` int(10) unsigned NOT NULL DEFAULT 5,
  `triggered_at` datetime DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`sale_variant_id`),
  KEY `ix_ss_inv_alerts_state` (`alert_state`,`updated_at`),
  CONSTRAINT `fk_ss_inv_alerts_variant` FOREIGN KEY (`sale_variant_id`) REFERENCES `school_sale_item_variants` (`sale_variant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;
