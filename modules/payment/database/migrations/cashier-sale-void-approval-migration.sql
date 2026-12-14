-- C4 follow-on: Manager approval workflow for immutable School Sale full-line refunds.
-- Run only after cashier-transaction-migration.sql has passed its C4 preflight.
-- This migration creates request/decision state only; it does not mutate existing sales.

DROP PROCEDURE IF EXISTS c4_assert_cashier_void_approval_prerequisites;
DELIMITER //
CREATE PROCEDURE c4_assert_cashier_void_approval_prerequisites()
BEGIN
    DECLARE missing_count INT DEFAULT 0;
    SELECT COUNT(*) INTO missing_count
      FROM information_schema.tables
     WHERE table_schema = DATABASE()
       AND table_name IN (
           'cash_sales','cash_sale_items','cashier_transactions',
           'cashier_sale_voids','cash_sale_line_reversals','payment_audit_outbox'
       );
    IF missing_count <> 6 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'C4 prerequisite missing: complete cashier transaction schema before void approvals';
    END IF;

    SELECT COUNT(*) INTO missing_count
      FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'cash_sales'
       AND column_name = 'cashier_transaction_id';
    IF missing_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'C4 prerequisite missing: cash_sales.cashier_transaction_id is required';
    END IF;

    SELECT COUNT(*) INTO missing_count
      FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'cashier_transactions'
       AND column_name = 'cashier_user_id';
    IF missing_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'C4 prerequisite missing: cashier_transactions.cashier_user_id is required';
    END IF;

    SELECT COUNT(*) INTO missing_count
      FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'cash_sale_items'
       AND column_name = 'variant_name_snapshot';
    IF missing_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'C4 prerequisite missing: cash_sale_items.variant_name_snapshot is required';
    END IF;

    SELECT COUNT(*) INTO missing_count
      FROM information_schema.statistics
     WHERE table_schema = DATABASE()
       AND table_name = 'payment_audit_outbox'
       AND index_name = 'uq_payment_audit_outbox_correlation'
       AND non_unique = 0;
    IF missing_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Audit prerequisite missing: payment_audit_outbox must enforce unique correlation IDs';
    END IF;
END//
DELIMITER ;
CALL c4_assert_cashier_void_approval_prerequisites();
DROP PROCEDURE c4_assert_cashier_void_approval_prerequisites;

CREATE TABLE IF NOT EXISTS cashier_sale_void_requests (
    request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    original_cash_sale_id BIGINT UNSIGNED NOT NULL,
    original_cash_sale_line_id BIGINT UNSIGNED NOT NULL,
    original_cashier_transaction_id BIGINT UNSIGNED NOT NULL,
    requesting_cashier_user_id INT UNSIGNED NOT NULL,
    quantity_snapshot INT UNSIGNED NOT NULL,
    unit_price_snapshot DECIMAL(10,2) NOT NULL,
    refund_total DECIMAL(10,2) NOT NULL,
    item_name_snapshot VARCHAR(150) NOT NULL,
    variant_name_snapshot VARCHAR(120) NULL,
    reason VARCHAR(500) NOT NULL,
    status ENUM('Pending','Approved','Rejected','Executed') NOT NULL DEFAULT 'Pending',
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    rejected_by INT UNSIGNED NULL,
    rejected_at DATETIME NULL,
    decision_note VARCHAR(500) NULL,
    decision_correlation_id CHAR(36) NULL,
    executed_by INT UNSIGNED NULL,
    execution_correlation_id CHAR(36) NULL,
    cashier_sale_void_id BIGINT UNSIGNED NULL,
    executed_at DATETIME NULL,
    correlation_id CHAR(36) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (request_id),
    UNIQUE KEY uq_cashier_void_request_void (cashier_sale_void_id),
    KEY idx_cashier_void_request_line_status (original_cash_sale_line_id, status),
    KEY idx_cashier_void_request_requester_status (requesting_cashier_user_id, status),
    KEY idx_cashier_void_request_status_created (status, created_at),
    KEY idx_cashier_void_request_transaction (original_cashier_transaction_id),
    CONSTRAINT fk_cashier_void_request_sale FOREIGN KEY (original_cash_sale_id) REFERENCES cash_sales (cash_sale_id),
    CONSTRAINT fk_cashier_void_request_line FOREIGN KEY (original_cash_sale_line_id) REFERENCES cash_sale_items (cash_sale_line_id),
    CONSTRAINT fk_cashier_void_request_transaction FOREIGN KEY (original_cashier_transaction_id) REFERENCES cashier_transactions (cashier_transaction_id),
    CONSTRAINT fk_cashier_void_request_void FOREIGN KEY (cashier_sale_void_id) REFERENCES cashier_sale_voids (cashier_sale_void_id),
    CONSTRAINT chk_cashier_void_request_amount CHECK (quantity_snapshot > 0 AND unit_price_snapshot > 0 AND refund_total = quantity_snapshot * unit_price_snapshot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Verify the dependent immutable refund tables and request table are available.
SELECT 'cashier_sale_void_requests' AS object_name,
       CASE WHEN COUNT(*) = 1 THEN 'READY' ELSE 'MISSING' END AS status
  FROM information_schema.tables
 WHERE table_schema = DATABASE()
   AND table_name = 'cashier_sale_void_requests';
