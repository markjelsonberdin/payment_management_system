-- S0-2b2a (payment-allocation-selection): MIGRATION.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. Production and HostForge are NOT authorized (G0 NO-GO). In task S0-2b2a it is
-- applied to the local _test databases only.
-- Run the preflight first and take a backup. MariaDB DDL commits implicitly: a failure halfway is recovered with the
-- rollback script plus the backup, never by assuming a transactional rollback.
-- No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- What it does (owner decision B2-2 = A, 2026-11-25; SPEC-30 §7.1.1, L-9, AC-30.12):
--   Two new tables owned by Payment & Ledger, written only by InProcessPaymentLedger inside the posting transaction:
--     payment_allocation_selections  one row per payment: which items the payer chose (selection type and target)
--     payment_selection_items        the chosen billing items, in the order given, for SPECIFIC_ITEMS only
--   Both are append-only: UPDATE and DELETE are refused by triggers. A correction is a new posting, never an edit.
--   Existing tables are NOT changed: no column, key or trigger of payments, billing, billing_items or
--   payment_allocations is touched (payments.allocation_context stays as it is; other readers use it).
--   Rows posted before this migration get no selection row (owner decision B2-3 = A, no backfill).
--   category_id and fee_catalog_group_id have no foreign key on purpose: fee_categories and fee_catalog_groups belong to
--   Fee Catalogue & Policy, another service (SPEC-A1 C-2). The ids are stored as posted facts.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_count INT DEFAULT 0;
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a migration refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a migration refused: connection is not from localhost.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('payment_allocation_selections', 'payment_selection_items');
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a migration refused: already applied (a selection table exists). Run the preflight.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND ((table_name = 'payments' AND column_name = 'payment_id') OR (table_name = 'billing_items' AND column_name = 'billing_item_id'))
      AND column_type = 'int(10) unsigned';
    IF v_count <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a migration refused: payments.payment_id or billing_items.billing_item_id is not INT UNSIGNED. Run the preflight.';
    END IF;
END //
DELIMITER ;

CREATE TABLE payment_allocation_selections (
    payment_id            INT UNSIGNED NOT NULL,
    posting_source        ENUM('GATEWAY', 'CASHIER', 'CONCERN') NOT NULL,
    selection_type        ENUM('ENROLLMENT_PRIORITY', 'ALL_OUTSTANDING', 'LEGACY_CATEGORY', 'SPECIFIC_ITEMS', 'FEE_GROUP') NOT NULL,
    category_id           INT UNSIGNED NULL COMMENT 'LEGACY_CATEGORY only: fee_categories.category_id as posted (no FK: Fee Catalogue owns it)',
    fee_catalog_group_id  INT UNSIGNED NULL COMMENT 'FEE_GROUP only: fee_catalog_groups.fee_catalog_group_id as posted (no FK: Fee Catalogue owns it)',
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (payment_id),
    CONSTRAINT fk_pas_payment FOREIGN KEY (payment_id) REFERENCES payments (payment_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pas_targets CHECK (
        (selection_type = 'LEGACY_CATEGORY' AND category_id IS NOT NULL AND category_id > 0 AND fee_catalog_group_id IS NULL)
        OR (selection_type = 'FEE_GROUP' AND fee_catalog_group_id IS NOT NULL AND fee_catalog_group_id > 0 AND category_id IS NULL)
        OR (selection_type IN ('ENROLLMENT_PRIORITY', 'ALL_OUTSTANDING', 'SPECIFIC_ITEMS') AND category_id IS NULL AND fee_catalog_group_id IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='S0-2b2a: the allocation selection of a posted payment. Payment & Ledger. Append-only.';

CREATE TABLE payment_selection_items (
    payment_id       INT UNSIGNED NOT NULL,
    billing_item_id  INT UNSIGNED NOT NULL,
    `position`       SMALLINT UNSIGNED NOT NULL COMMENT '1 = first item the payer listed',
    PRIMARY KEY (payment_id, billing_item_id),
    UNIQUE KEY uq_psi_position (payment_id, `position`),
    KEY idx_psi_billing_item (billing_item_id),
    CONSTRAINT fk_psi_selection FOREIGN KEY (payment_id) REFERENCES payment_allocation_selections (payment_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_psi_billing_item FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_psi_position CHECK (`position` >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='S0-2b2a: the billing items of a SPECIFIC_ITEMS selection, in the order given. Payment & Ledger. Append-only.';

DELIMITER //
-- Items exist only for a SPECIFIC_ITEMS selection.
CREATE TRIGGER trg_psi_before_insert BEFORE INSERT ON payment_selection_items FOR EACH ROW
BEGIN
    IF NOT EXISTS (SELECT 1 FROM payment_allocation_selections WHERE payment_id = NEW.payment_id AND selection_type = 'SPECIFIC_ITEMS') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Selection items belong only to a SPECIFIC_ITEMS selection.';
    END IF;
END //

-- Append-only (AC-30.12): a posted selection is a financial fact.
CREATE TRIGGER trg_pas_no_update BEFORE UPDATE ON payment_allocation_selections FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment allocation selections are append-only. Post a correction instead.';
END //

CREATE TRIGGER trg_pas_no_delete BEFORE DELETE ON payment_allocation_selections FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment allocation selections are append-only. Rows cannot be deleted.';
END //

CREATE TRIGGER trg_psi_no_update BEFORE UPDATE ON payment_selection_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment selection items are append-only. Post a correction instead.';
END //

CREATE TRIGGER trg_psi_no_delete BEFORE DELETE ON payment_selection_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment selection items are append-only. Rows cannot be deleted.';
END //
DELIMITER ;

SELECT 'S0-2b2a migration' AS check_name, 'APPLIED' AS result, DATABASE() AS target_database, VERSION() AS server_version;
