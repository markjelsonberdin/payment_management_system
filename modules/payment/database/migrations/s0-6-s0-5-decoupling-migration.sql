-- Phase 4A (S0-6 Settings Split & S0-5 Durable Outbox) — Additive Forward Migration
-- MariaDB 10.4+ / 11.8.8 compatible. Preserves payment_gateway_settings intact for backward compatibility.
-- LOCAL allowlisted test schemas ONLY until explicit owner production cutover approval.
DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        's0_decoupling_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Phase 4A S0-6/S0-5 migration refused outside local allowlisted Payment test database.';
    END IF;
END//
DELIMITER ;

-- ============================================================================
-- S0-6 (Close V-09): Split payment_gateway_settings by Service Owner
-- ============================================================================

-- 1. Payment Gateway Service owned configuration
CREATE TABLE `payment_gateway_config` (
    `setting_key` VARCHAR(64) NOT NULL,
    `setting_value` TEXT DEFAULT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Evidence & OCR Service owned configuration
CREATE TABLE `ocr_service_config` (
    `setting_key` VARCHAR(64) NOT NULL,
    `setting_value` TEXT DEFAULT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Fee Catalogue & Policy Service owned configuration
CREATE TABLE `fee_policy_config` (
    `setting_key` VARCHAR(64) NOT NULL,
    `setting_value` TEXT DEFAULT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Backfill existing settings into their respective owning service tables (non-destructive)
INSERT IGNORE INTO `ocr_service_config` (`setting_key`, `setting_value`, `description`, `updated_at`)
SELECT `setting_key`, `setting_value`, `description`, `updated_at`
FROM `payment_gateway_settings`
WHERE `setting_key` LIKE 'ocr_%';

INSERT IGNORE INTO `fee_policy_config` (`setting_key`, `setting_value`, `description`, `updated_at`)
SELECT `setting_key`, `setting_value`, `description`, `updated_at`
FROM `payment_gateway_settings`
WHERE `setting_key` = 'fee_policy' OR `setting_key` LIKE 'fee_policy_%';

INSERT IGNORE INTO `payment_gateway_config` (`setting_key`, `setting_value`, `description`, `updated_at`)
SELECT `setting_key`, `setting_value`, `description`, `updated_at`
FROM `payment_gateway_settings`
WHERE `setting_key` NOT LIKE 'ocr_%'
  AND `setting_key` <> 'fee_policy'
  AND `setting_key` NOT LIKE 'fee_policy_%';

-- ============================================================================
-- S0-5 (Close V-08, V-12): Per-Service Durable Event Outbox & Worker Tracking
-- ============================================================================

-- 4. Per-service durable event outbox
CREATE TABLE `service_event_outbox` (
    `event_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_uuid` CHAR(36) NOT NULL,
    `source_service` ENUM('payment_ledger','billing','evidence_ocr','bank_reconciliation','school_sales','fee_catalogue') NOT NULL,
    `event_type` VARCHAR(80) NOT NULL,
    `idempotency_key` VARCHAR(160) NOT NULL,
    `correlation_id` CHAR(36) DEFAULT NULL,
    `aggregate_type` VARCHAR(60) NOT NULL,
    `aggregate_id` VARCHAR(80) NOT NULL,
    `payload_json` LONGTEXT NOT NULL CHECK (JSON_VALID(`payload_json`)),
    `status` ENUM('Pending','Claimed','Delivered','Failed','DeadLetter') NOT NULL DEFAULT 'Pending',
    `attempt_count` SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` SMALLINT(5) UNSIGNED NOT NULL DEFAULT 5,
    `next_attempt_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `claimed_by` VARCHAR(100) DEFAULT NULL,
    `claimed_at` DATETIME DEFAULT NULL,
    `delivered_at` DATETIME DEFAULT NULL,
    `last_error` VARCHAR(500) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`event_id`),
    UNIQUE KEY `uq_seo_event_uuid` (`event_uuid`),
    UNIQUE KEY `uq_seo_source_idempotency` (`source_service`, `idempotency_key`),
    KEY `idx_seo_poll` (`status`, `next_attempt_at`, `event_id`),
    KEY `idx_seo_service_type` (`source_service`, `event_type`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Append-only delivery attempt log (protected by immutability triggers)
CREATE TABLE `service_event_delivery_log` (
    `delivery_log_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_id` BIGINT(20) UNSIGNED NOT NULL,
    `attempt_number` SMALLINT(5) UNSIGNED NOT NULL,
    `worker_id` VARCHAR(100) NOT NULL,
    `outcome` ENUM('Delivered','RetryScheduled','DeadLettered','Requeued') NOT NULL,
    `detail` VARCHAR(500) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`delivery_log_id`),
    KEY `idx_sedl_event` (`event_id`, `delivery_log_id`),
    CONSTRAINT `fk_sedl_event` FOREIGN KEY (`event_id`) REFERENCES `service_event_outbox` (`event_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. CLI Worker heartbeats for operational readiness monitoring
CREATE TABLE `service_worker_heartbeats` (
    `worker_name` VARCHAR(80) NOT NULL,
    `last_heartbeat_at` DATETIME NOT NULL,
    `last_batch_processed` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `last_batch_delivered` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `last_batch_failed` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `last_error` VARCHAR(500) DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`worker_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only immutability triggers on service_event_delivery_log
DELIMITER //
CREATE TRIGGER `trg_sedl_no_update` BEFORE UPDATE ON `service_event_delivery_log`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='service_event_delivery_log is append-only; updates are forbidden.';
END//

CREATE TRIGGER `trg_sedl_no_delete` BEFORE DELETE ON `service_event_delivery_log`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='service_event_delivery_log is append-only; deletes are forbidden.';
END//
DELIMITER ;
