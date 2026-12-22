-- Phase 2D (OR-03 + G-3): Additive OR-03 Compensating Adjustments, Allocation Reversals,
-- and Append-Only Student Credit Ledger migration.
-- Preserves all original billing, billing_items, payments, and payment_allocations rows untouched.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'or03_ledger_credit_test',
        'ready_billing_workflow_test',
        'ready_billing_api_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit migration refused: local allowlisted Payment test database required.';
    END IF;
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit migration requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('students','billing','billing_items','payments','payment_allocations')
        AND engine='InnoDB';
    IF n<>5 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit prerequisite InnoDB tables are missing.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('billing_adjustments','billing_allocation_reversals','student_credit_ledger');
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit tables already or partly exist.';
    END IF;
END//
DELIMITER ;

-- Ensure OR-03 workflow tables exist (idempotent for clean test clones that have not yet run the Dec 14 workflow SQL).
CREATE TABLE IF NOT EXISTS billing_correction_requests (
    correction_request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    correction_type ENUM('AMOUNT_CHANGE','PAYMENT_CONCERN_POSTED_CORRECTION') NOT NULL DEFAULT 'AMOUNT_CHANGE',
    source_module ENUM('BILLING','LEDGER','PAYMENT_CONCERN') NOT NULL DEFAULT 'BILLING',
    source_reference_id VARCHAR(120) NULL DEFAULT NULL,
    fee_name_snapshot VARCHAR(150) NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    original_paid_amount DECIMAL(12,2) NOT NULL,
    original_remaining_amount DECIMAL(12,2) NOT NULL,
    original_item_status VARCHAR(30) NOT NULL,
    requested_amount DECIMAL(12,2) NOT NULL,
    requested_delta DECIMAL(12,2) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    evidence_reference VARCHAR(120) NOT NULL DEFAULT '',
    evidence_file_ref VARCHAR(255) NOT NULL DEFAULT '',
    evidence_content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    before_snapshot LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(before_snapshot)),
    requested_after_snapshot LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(requested_after_snapshot)),
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('PendingManagerReview','ApprovedPendingPosting','Posted','PostingFailed','Rejected','Stale','Cancelled') NOT NULL DEFAULT 'PendingManagerReview',
    requested_by INT UNSIGNED NOT NULL,
    requested_by_name VARCHAR(255) NOT NULL,
    approved_by INT UNSIGNED DEFAULT NULL,
    approved_by_name VARCHAR(255) DEFAULT NULL,
    decision_reason VARCHAR(500) DEFAULT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    decided_at DATETIME(6) NULL DEFAULT NULL,
    posted_at DATETIME(6) NULL DEFAULT NULL,
    PRIMARY KEY (correction_request_id),
    UNIQUE KEY uq_billing_correction_request_correlation (correlation_id),
    KEY idx_billing_correction_request_queue (status, created_at, correction_request_id),
    KEY idx_billing_correction_request_item (billing_item_id, status),
    KEY idx_billing_correction_request_actor (requested_by, created_at),
    CONSTRAINT chk_billing_correction_request_amounts
        CHECK (original_amount > 0 AND original_paid_amount >= 0 AND original_remaining_amount >= 0 AND requested_amount >= 0),
    CONSTRAINT fk_billing_correction_request_item
        FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_correction_request_billing
        FOREIGN KEY (billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_correction_request_student
        FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS billing_correction_request_events (
    correction_event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    correction_request_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    before_state LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK(before_state IS NULL OR JSON_VALID(before_state)),
    after_state LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(after_state)),
    reason VARCHAR(500) NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    actor_user_name VARCHAR(255) NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (correction_event_id),
    UNIQUE KEY uq_billing_correction_event_correlation (correlation_id),
    KEY idx_billing_correction_events_request (correction_request_id, created_at, correction_event_id),
    CONSTRAINT fk_billing_correction_event_request
        FOREIGN KEY (correction_request_id) REFERENCES billing_correction_requests (correction_request_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS billing_adjustment_intents (
    adjustment_intent_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    correction_request_id BIGINT UNSIGNED NOT NULL,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    requested_amount DECIMAL(12,2) NOT NULL,
    adjustment_delta DECIMAL(12,2) NOT NULL,
    posting_status ENUM('AwaitingLedgerIntegration','Posted','PostingFailed','Cancelled') NOT NULL DEFAULT 'AwaitingLedgerIntegration',
    posting_block_reason VARCHAR(500) NOT NULL,
    posting_group_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    posted_at DATETIME(6) NULL DEFAULT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (adjustment_intent_id),
    UNIQUE KEY uq_billing_adjustment_intent_request (correction_request_id),
    KEY idx_billing_adjustment_intent_posting (posting_status, created_at),
    CONSTRAINT fk_billing_adjustment_intent_request
        FOREIGN KEY (correction_request_id) REFERENCES billing_correction_requests (correction_request_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_item
        FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_billing
        FOREIGN KEY (billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_student
        FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1. Append-only OR-03 Compensating Billing Adjustments (Debit / Credit).
CREATE TABLE billing_adjustments (
    adjustment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    posting_group_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    correction_request_id BIGINT UNSIGNED NOT NULL,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    adjustment_type ENUM('DEBIT','CREDIT') NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    business_reference VARCHAR(120) NOT NULL,
    evidence_reference VARCHAR(120) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    requested_by INT UNSIGNED NOT NULL,
    approved_by INT UNSIGNED NOT NULL,
    posted_by INT UNSIGNED NOT NULL,
    effective_posted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (adjustment_id),
    UNIQUE KEY uq_billing_adj_business_ref (business_reference),
    UNIQUE KEY uq_billing_adj_group_item (posting_group_key, billing_item_id, adjustment_type),
    KEY ix_billing_adj_student_time (student_id, effective_posted_at),
    KEY ix_billing_adj_billing_time (billing_id, effective_posted_at),
    KEY ix_billing_adj_item_time (billing_item_id, effective_posted_at),
    CONSTRAINT ck_billing_adj_amount CHECK (amount > 0),
    CONSTRAINT ck_billing_adj_maker_checker CHECK (requested_by <> approved_by),
    CONSTRAINT fk_billing_adj_request FOREIGN KEY (correction_request_id) REFERENCES billing_correction_requests (correction_request_id) ON DELETE RESTRICT,
    CONSTRAINT fk_billing_adj_item FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT,
    CONSTRAINT fk_billing_adj_billing FOREIGN KEY (billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT,
    CONSTRAINT fk_billing_adj_student FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Append-only Compensating Allocation Reversals (when Credit Adjustment exceeds unpaid portion).
CREATE TABLE billing_allocation_reversals (
    reversal_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    posting_group_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    adjustment_id BIGINT UNSIGNED NOT NULL,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    payment_allocation_id INT UNSIGNED NULL DEFAULT NULL,
    reversed_amount DECIMAL(12,2) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    effective_posted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (reversal_id),
    UNIQUE KEY uq_alloc_rev_group_item (posting_group_key, billing_item_id),
    KEY ix_alloc_rev_item_time (billing_item_id, effective_posted_at),
    KEY ix_alloc_rev_student_time (student_id, effective_posted_at),
    CONSTRAINT ck_alloc_rev_amount CHECK (reversed_amount > 0),
    CONSTRAINT fk_alloc_rev_adjustment FOREIGN KEY (adjustment_id) REFERENCES billing_adjustments (adjustment_id) ON DELETE RESTRICT,
    CONSTRAINT fk_alloc_rev_item FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT,
    CONSTRAINT fk_alloc_rev_billing FOREIGN KEY (billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT,
    CONSTRAINT fk_alloc_rev_student FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Append-only Student Credit Ledger (G-3, Payment & Ledger owned; never auto-expires, never auto-applied).
CREATE TABLE student_credit_ledger (
    credit_entry_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    idempotency_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    entry_type ENUM('CREDIT_DEPOSIT','CREDIT_APPLICATION','CREDIT_REFUND') NOT NULL,
    source_type ENUM('OVERPAYMENT','OR03_ADJUSTMENT','MANUAL_AUTHORIZED','REFUND_WORKFLOW') NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    source_billing_id INT UNSIGNED NULL DEFAULT NULL,
    source_billing_item_id INT UNSIGNED NULL DEFAULT NULL,
    source_payment_id INT UNSIGNED NULL DEFAULT NULL,
    source_adjustment_id BIGINT UNSIGNED NULL DEFAULT NULL,
    applied_billing_id INT UNSIGNED NULL DEFAULT NULL,
    applied_billing_item_id INT UNSIGNED NULL DEFAULT NULL,
    reference_number VARCHAR(120) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    approved_by INT UNSIGNED NULL DEFAULT NULL,
    effective_posted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (credit_entry_id),
    UNIQUE KEY uq_student_credit_idem (idempotency_key),
    KEY ix_student_credit_student_time (student_id, effective_posted_at),
    KEY ix_student_credit_type_time (entry_type, effective_posted_at),
    CONSTRAINT ck_student_credit_amount CHECK (amount > 0),
    CONSTRAINT ck_student_credit_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CONSTRAINT ck_student_credit_outflow_approval CHECK (
        entry_type = 'CREDIT_DEPOSIT'
        OR (approved_by IS NOT NULL AND approved_by <> actor_user_id)
    ),
    CONSTRAINT fk_student_credit_student FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_src_billing FOREIGN KEY (source_billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_src_item FOREIGN KEY (source_billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_src_payment FOREIGN KEY (source_payment_id) REFERENCES payments (payment_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_src_adj FOREIGN KEY (source_adjustment_id) REFERENCES billing_adjustments (adjustment_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_app_billing FOREIGN KEY (applied_billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_app_item FOREIGN KEY (applied_billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER //
CREATE TRIGGER trg_billing_adjustments_no_update BEFORE UPDATE ON billing_adjustments FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted billing adjustments are append only.'; END//
CREATE TRIGGER trg_billing_adjustments_no_delete BEFORE DELETE ON billing_adjustments FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted billing adjustments cannot be deleted.'; END//
CREATE TRIGGER trg_billing_alloc_reversals_no_update BEFORE UPDATE ON billing_allocation_reversals FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted allocation reversals are append only.'; END//
CREATE TRIGGER trg_billing_alloc_reversals_no_delete BEFORE DELETE ON billing_allocation_reversals FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted allocation reversals cannot be deleted.'; END//
CREATE TRIGGER trg_student_credit_no_update BEFORE UPDATE ON student_credit_ledger FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Student credit ledger entries are append only.'; END//
CREATE TRIGGER trg_student_credit_no_delete BEFORE DELETE ON student_credit_ledger FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Student credit ledger entries cannot be deleted.'; END//
DELIMITER ;

SELECT 'OR03_LEDGER_CREDIT_MIGRATION_PASS' result;
