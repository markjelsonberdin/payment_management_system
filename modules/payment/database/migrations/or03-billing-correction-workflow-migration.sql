-- SMS2 Payment DB: OR-03 correction request and Manager decision workflow.
-- PREPARE ONLY. Apply only to an isolated _test database after backup and preflight.
-- IMPORTANT: approval creates an adjustment intent only. No billing/payment balance is changed.

DELIMITER //
CREATE PROCEDURE pms_preflight_billing_correction_workflow()
BEGIN
    DECLARE existing_tables INT DEFAULT 0;
    DECLARE base_tables INT DEFAULT 0;
    DECLARE compatible_columns INT DEFAULT 0;

    SELECT COUNT(*) INTO existing_tables
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name IN ('billing_correction_requests','billing_correction_request_events','billing_adjustment_intents');

    SELECT COUNT(*) INTO base_tables
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name IN ('billing','billing_items','students')
      AND engine = 'InnoDB';

    SELECT COUNT(*) INTO compatible_columns
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND (
        (table_name='billing_items' AND column_name='billing_item_id' AND column_type='int(10) unsigned') OR
        (table_name='billing_items' AND column_name='billing_id' AND column_type='int(10) unsigned') OR
        (table_name='billing_items' AND column_name='fee_name' AND column_type='varchar(100)') OR
        (table_name='billing_items' AND column_name='amount' AND column_type='decimal(10,2)') OR
        (table_name='billing_items' AND column_name='paid_amount' AND column_type='decimal(10,2)') OR
        (table_name='billing_items' AND column_name='remaining_amount' AND column_type='decimal(10,2)') OR
        (table_name='billing_items' AND column_name='status') OR
        (table_name='billing' AND column_name='billing_id' AND column_type='int(10) unsigned') OR
        (table_name='billing' AND column_name='student_id' AND column_type='int(10) unsigned') OR
        (table_name='billing' AND column_name='academic_year') OR
        (table_name='billing' AND column_name='semester') OR
        (table_name='students' AND column_name='student_id' AND column_type='int(10) unsigned') OR
        (table_name='students' AND column_name='student_number') OR
        (table_name='students' AND column_name='full_name')
      );

    IF existing_tables <> 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'One or more OR-03 correction tables already exist; inspect before proceeding.';
    END IF;
    IF base_tables <> 3 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'billing, billing_items, and students must exist as InnoDB tables.';
    END IF;
    IF compatible_columns <> 14 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Legacy billing item, billing header, or student identity columns do not match the required correction workflow contract.';
    END IF;
END//
DELIMITER ;

CALL pms_preflight_billing_correction_workflow();
DROP PROCEDURE pms_preflight_billing_correction_workflow;

CREATE TABLE billing_correction_requests (
    correction_request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    correction_type ENUM('AMOUNT_CHANGE') NOT NULL,
    fee_name_snapshot VARCHAR(150) NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    original_paid_amount DECIMAL(12,2) NOT NULL,
    original_remaining_amount DECIMAL(12,2) NOT NULL,
    original_item_status VARCHAR(30) NOT NULL,
    requested_amount DECIMAL(12,2) NOT NULL,
    requested_delta DECIMAL(12,2) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    before_snapshot LONGTEXT NOT NULL,
    requested_after_snapshot LONGTEXT NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('PendingManagerReview','ApprovedPendingPosting','Rejected','Stale') NOT NULL DEFAULT 'PendingManagerReview',
    requested_by INT UNSIGNED NOT NULL,
    requested_by_name VARCHAR(255) NOT NULL,
    approved_by INT UNSIGNED DEFAULT NULL,
    approved_by_name VARCHAR(255) DEFAULT NULL,
    decision_reason VARCHAR(500) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (correction_request_id),
    UNIQUE KEY uq_billing_correction_request_correlation (correlation_id),
    KEY idx_billing_correction_request_queue (status, created_at, correction_request_id),
    KEY idx_billing_correction_request_item (billing_item_id, status),
    KEY idx_billing_correction_request_actor (requested_by, created_at),
    CONSTRAINT chk_billing_correction_request_json
        CHECK (JSON_VALID(before_snapshot) AND JSON_VALID(requested_after_snapshot)),
    CONSTRAINT chk_billing_correction_request_amounts
        CHECK (original_amount > 0 AND original_paid_amount >= 0 AND original_remaining_amount >= 0 AND requested_amount > 0),
    CONSTRAINT fk_billing_correction_request_item
        FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_correction_request_billing
        FOREIGN KEY (billing_id) REFERENCES billing (billing_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_correction_request_student
        FOREIGN KEY (student_id) REFERENCES students (student_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE billing_correction_request_events (
    correction_event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    correction_request_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    before_state LONGTEXT DEFAULT NULL,
    after_state LONGTEXT NOT NULL,
    reason VARCHAR(500) NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    actor_user_name VARCHAR(255) NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (correction_event_id),
    UNIQUE KEY uq_billing_correction_event_correlation (correlation_id),
    KEY idx_billing_correction_events_request (correction_request_id, created_at, correction_event_id),
    CONSTRAINT chk_billing_correction_event_json
        CHECK ((before_state IS NULL OR JSON_VALID(before_state)) AND JSON_VALID(after_state)),
    CONSTRAINT fk_billing_correction_event_request
        FOREIGN KEY (correction_request_id) REFERENCES billing_correction_requests (correction_request_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE billing_adjustment_intents (
    adjustment_intent_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    correction_request_id BIGINT UNSIGNED NOT NULL,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    requested_amount DECIMAL(12,2) NOT NULL,
    adjustment_delta DECIMAL(12,2) NOT NULL,
    posting_status ENUM('AwaitingLedgerIntegration','Posted','Cancelled') NOT NULL DEFAULT 'AwaitingLedgerIntegration',
    posting_block_reason VARCHAR(500) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (adjustment_intent_id),
    UNIQUE KEY uq_billing_adjustment_intent_request (correction_request_id),
    KEY idx_billing_adjustment_intent_posting (posting_status, created_at),
    CONSTRAINT fk_billing_adjustment_intent_request
        FOREIGN KEY (correction_request_id) REFERENCES billing_correction_requests (correction_request_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_item
        FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_billing
        FOREIGN KEY (billing_id) REFERENCES billing (billing_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_student
        FOREIGN KEY (student_id) REFERENCES students (student_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

SELECT
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='billing_correction_requests') AS requests_ready,
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='billing_correction_request_events') AS events_ready,
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='billing_adjustment_intents') AS adjustment_intents_ready;
