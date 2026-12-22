-- Phase 3A (SS-BR-06, SS-BR-10, SS-BR-11): Additive School Sales Inventory Ledger,
-- Physical Return Inspections, and Daily Cash Closing & Reconciliation tables.
-- Zero modifications to existing completed cash_sales or cash_sale_items rows.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'school_sales_rebuild_test',
        'ready_billing_workflow_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A refused: local allowlisted Payment test database required.';
    END IF;
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('school_sale_categories','school_sale_items','school_sale_item_variants','cash_sales')
        AND engine='InnoDB';
    IF n<>4 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A requires base School Sales catalog and cash_sales InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('school_sales_inventory','school_sales_inventory_movements','school_sales_return_inspections','school_sales_daily_closings','school_sales_closing_events');
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A tables already or partly exist.';
    END IF;
END//
DELIMITER ;

-- 1. Real-time stock balance per catalog variant (SS-BR-06).
CREATE TABLE school_sales_inventory (
    sale_variant_id INT UNSIGNED NOT NULL,
    available_qty INT NOT NULL DEFAULT 0,
    low_stock_threshold INT UNSIGNED NOT NULL DEFAULT 5,
    updated_by INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (sale_variant_id),
    KEY ix_ss_inventory_low (available_qty, low_stock_threshold),
    CONSTRAINT ck_ss_inventory_nonnegative CHECK (available_qty >= 0),
    CONSTRAINT fk_ss_inventory_variant FOREIGN KEY (sale_variant_id)
        REFERENCES school_sale_item_variants (sale_variant_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Append-only Inventory Movement History Ledger (SS-BR-06).
CREATE TABLE school_sales_inventory_movements (
    movement_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    idempotency_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    sale_variant_id INT UNSIGNED NOT NULL,
    movement_type ENUM('INITIAL_STOCK','STOCK_IN','SALE_DEDUCTION','MANUAL_ADJUSTMENT','RETURN_RESTOCK','DAMAGE_REPORT') NOT NULL,
    quantity_delta INT NOT NULL,
    balance_before INT NOT NULL,
    balance_after INT NOT NULL,
    reference_type VARCHAR(40) NULL DEFAULT NULL,
    reference_id BIGINT UNSIGNED NULL DEFAULT NULL,
    reason VARCHAR(500) NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (movement_id),
    UNIQUE KEY uq_ss_inv_mov_idem (idempotency_key),
    KEY ix_ss_inv_mov_variant_time (sale_variant_id, created_at, movement_id),
    KEY ix_ss_inv_mov_ref (reference_type, reference_id),
    CONSTRAINT ck_ss_inv_mov_delta CHECK (quantity_delta <> 0),
    CONSTRAINT ck_ss_inv_mov_balances CHECK (balance_before >= 0 AND balance_after >= 0 AND balance_after = balance_before + quantity_delta),
    CONSTRAINT ck_ss_inv_mov_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CONSTRAINT fk_ss_inv_mov_variant FOREIGN KEY (sale_variant_id)
        REFERENCES school_sale_item_variants (sale_variant_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Physical Return Inspections prior to optional resellable restock (SS-BR-10).
CREATE TABLE school_sales_return_inspections (
    inspection_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cashier_sale_void_id BIGINT UNSIGNED NOT NULL,
    sale_variant_id INT UNSIGNED NOT NULL,
    returned_quantity INT UNSIGNED NOT NULL,
    inspection_result ENUM('RESELLABLE','DAMAGED_NON_RESELLABLE') NOT NULL,
    inspection_notes VARCHAR(500) NOT NULL,
    inspected_by INT UNSIGNED NOT NULL,
    restock_movement_id BIGINT UNSIGNED NULL DEFAULT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    inspected_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (inspection_id),
    UNIQUE KEY uq_ss_return_inspection_void (cashier_sale_void_id),
    KEY ix_ss_return_inspection_variant (sale_variant_id, inspected_at),
    CONSTRAINT ck_ss_return_insp_qty CHECK (returned_quantity > 0),
    CONSTRAINT ck_ss_return_insp_notes CHECK (CHAR_LENGTH(TRIM(inspection_notes)) > 0),
    CONSTRAINT ck_ss_return_insp_restock CHECK (
        (inspection_result = 'RESELLABLE' AND restock_movement_id IS NOT NULL)
        OR (inspection_result = 'DAMAGED_NON_RESELLABLE' AND restock_movement_id IS NULL)
    ),
    CONSTRAINT fk_ss_return_insp_variant FOREIGN KEY (sale_variant_id)
        REFERENCES school_sale_item_variants (sale_variant_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ss_return_insp_movement FOREIGN KEY (restock_movement_id)
        REFERENCES school_sales_inventory_movements (movement_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Daily Cash Closing & Independent Reconciliation (SS-BR-11).
-- Expected Cash = Opening Cash + Cash Sales - Approved Cash Refunds; Variance = Actual Cash - Expected Cash.
CREATE TABLE school_sales_daily_closings (
    closing_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    business_date DATE NOT NULL,
    cashier_user_id INT UNSIGNED NOT NULL,
    opening_cash DECIMAL(12,2) NOT NULL,
    cash_sales_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    approved_refunds_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    expected_cash DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    actual_cash DECIMAL(12,2) NULL DEFAULT NULL,
    variance_amount DECIMAL(12,2) NULL DEFAULT NULL,
    cashier_remarks VARCHAR(500) NULL DEFAULT NULL,
    status ENUM('OPEN','SUBMITTED','VERIFIED','DISCREPANCY_ESCALATED','RESOLVED') NOT NULL DEFAULT 'OPEN',
    submitted_at DATETIME(6) NULL DEFAULT NULL,
    verified_by INT UNSIGNED NULL DEFAULT NULL,
    verified_at DATETIME(6) NULL DEFAULT NULL,
    verification_remarks VARCHAR(500) NULL DEFAULT NULL,
    escalated_by INT UNSIGNED NULL DEFAULT NULL,
    escalated_at DATETIME(6) NULL DEFAULT NULL,
    escalation_reason VARCHAR(500) NULL DEFAULT NULL,
    resolved_by INT UNSIGNED NULL DEFAULT NULL,
    resolved_at DATETIME(6) NULL DEFAULT NULL,
    resolution_remarks VARCHAR(500) NULL DEFAULT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (closing_id),
    UNIQUE KEY uq_ss_daily_closing_date_cashier (business_date, cashier_user_id),
    KEY ix_ss_daily_closing_status (status, business_date),
    CONSTRAINT ck_ss_closing_nonnegative CHECK (opening_cash >= 0 AND cash_sales_total >= 0 AND approved_refunds_total >= 0 AND (actual_cash IS NULL OR actual_cash >= 0)),
    CONSTRAINT ck_ss_closing_officer_distinct CHECK (verified_by IS NULL OR verified_by <> cashier_user_id),
    CONSTRAINT ck_ss_closing_manager_distinct CHECK (resolved_by IS NULL OR resolved_by <> cashier_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Append-only Daily Cash Closing Audit Trail.
CREATE TABLE school_sales_closing_events (
    closing_event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    closing_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    before_status VARCHAR(30) NULL DEFAULT NULL,
    after_status VARCHAR(30) NOT NULL,
    metadata_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(metadata_json)),
    remarks VARCHAR(500) NULL DEFAULT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (closing_event_id),
    KEY ix_ss_closing_events_closing (closing_id, closing_event_id),
    CONSTRAINT fk_ss_closing_event_closing FOREIGN KEY (closing_id)
        REFERENCES school_sales_daily_closings (closing_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER //
CREATE TRIGGER trg_ss_inv_movements_no_update BEFORE UPDATE ON school_sales_inventory_movements FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales inventory movements are append only.'; END//
CREATE TRIGGER trg_ss_inv_movements_no_delete BEFORE DELETE ON school_sales_inventory_movements FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales inventory movements cannot be deleted.'; END//
CREATE TRIGGER trg_ss_return_inspections_no_update BEFORE UPDATE ON school_sales_return_inspections FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales return inspections are append only.'; END//
CREATE TRIGGER trg_ss_return_inspections_no_delete BEFORE DELETE ON school_sales_return_inspections FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales return inspections cannot be deleted.'; END//
CREATE TRIGGER trg_ss_closing_events_no_update BEFORE UPDATE ON school_sales_closing_events FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales closing audit history is append only.'; END//
CREATE TRIGGER trg_ss_closing_events_no_delete BEFORE DELETE ON school_sales_closing_events FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales closing audit history cannot be deleted.'; END//
DELIMITER ;

SELECT 'SCHOOL_SALES_PHASE3A_MIGRATION_PASS' result;
