-- FS-T12 review probe (2026-11-17): does migration C block a price-change ADJUSTMENT or a REVERSAL that
-- references the original item? Part 1 runs in one transaction that is ROLLED BACK.
-- Part 2 creates a throw-away probe table on a *_test database only, uses it inside the same rolled-back
-- transaction, and drops it. No change to migration C. Local only.
-- Run: mysql ... pms_payment_db_test < fs-t12-review-adjustment-probe.sql
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR NOT (DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 review probe refused: run it on a pms_payment_db..._test database only.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 review probe refused: connection is not from localhost.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS fs_t12_probe;
CREATE TEMPORARY TABLE fs_t12_probe (id VARCHAR(4), what VARCHAR(160), expected VARCHAR(8), actual VARCHAR(8), errno INT) ENGINE=MEMORY;
DROP TABLE IF EXISTS fs_t12_probe_item_adjustment;
-- Stand-in for a future Release 2 adjustment table (ISS-15). NOT a design; it only shows that C does not block one.
CREATE TABLE fs_t12_probe_item_adjustment (
    adjustment_id     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    billing_item_id   INT UNSIGNED NOT NULL,
    entry_type        ENUM('PRICE_CHANGE', 'REVERSAL') NOT NULL,
    amount_delta      DECIMAL(10,2) NOT NULL,
    reason            VARCHAR(500) NOT NULL,
    CONSTRAINT fk_fs_t12_probe_adj_item FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

START TRANSACTION;
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_err TINYINT DEFAULT 0;
    DECLARE v_no INT DEFAULT NULL;
    DECLARE v_s1 INT UNSIGNED;
    DECLARE v_g INT UNSIGNED;
    DECLARE v_fs INT UNSIGNED;
    DECLARE v_fo INT UNSIGNED;
    DECLARE v_b1 INT UNSIGNED;
    DECLARE v_badj INT UNSIGNED;
    DECLARE v_i1 INT UNSIGNED;
    DECLARE v_io1 INT UNSIGNED;
    DECLARE v_c1 BIGINT UNSIGNED;
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN GET DIAGNOSTICS CONDITION 1 v_no = MYSQL_ERRNO; SET v_err = 1; END;
    DECLARE CONTINUE HANDLER FOR SQLWARNING BEGIN GET DIAGNOSTICS CONDITION 1 v_no = MYSQL_ERRNO; SET v_err = 1; END;

    INSERT INTO students (user_id, student_number, full_name, course, year_level) VALUES (990131, 'FS-T12-RVW-1', 'FS-T12 review student', 'BSIT', '1');
    SET v_s1 = LAST_INSERT_ID();
    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, created_by) VALUES ('NON_ACADEMIC', 'FS-T12-RVW', 'FS-T12 Review Misc', 1);
    SET v_g = LAST_INSERT_ID();
    INSERT INTO fees (fee_code, fee_name, default_amount, identity_status, fee_catalog_group_id) VALUES ('FS-T12-RVW-S', 'FS-T12 Review Lab', 0.00, 'Active', v_g);
    SET v_fs = LAST_INSERT_ID();
    INSERT INTO fees (fee_code, fee_name, default_amount, identity_status, fee_catalog_group_id) VALUES ('FS-T12-RVW-O', 'FS-T12 Review ID', 0.00, 'Active', v_g);
    SET v_fo = LAST_INSERT_ID();
    INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (v_s1, 'Assessment', '2193-2194', '1st', 993001);
    SET v_b1 = LAST_INSERT_ID();
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fs, 'FS-T12 Review Lab', 'FS-T12 review', 150.25, 150.25, 993101, 993201, v_s1, 993001, 'NON_ACADEMIC', v_g, 'FS-T12 Review Misc', 'Standard', NULL, 1, 0);
    SET v_i1 = LAST_INSERT_ID();
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Review ID', 'FS-T12 review', 75.00, 75.00, 993101, 993202, v_s1, 993001, 'NON_ACADEMIC', v_g, 'FS-T12 Review Misc', 'One-Time', NULL, 2, 0);
    SET v_io1 = LAST_INSERT_ID();
    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'CHARGE', v_io1, 1, 1, UUID());
    SET v_c1 = LAST_INSERT_ID();
    INSERT INTO fs_t12_probe VALUES ('P00', 'setup: Assessment billing, Standard and One-Time items, One-Time CHARGE', 'accept', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;

    -- Ledger: REVERSAL referencing the original item and its CHARGE
    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, reverses_entry_id, reason, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'REVERSAL', v_io1, v_c1, 'FS-T12 review reversal', 1, UUID());
    INSERT INTO fs_t12_probe VALUES ('P01', 'ledger REVERSAL referencing the original item and its CHARGE', 'accept', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;
    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'CHARGE', v_io1, 1, 1, UUID());
    INSERT INTO fs_t12_probe VALUES ('P02', 'new CHARGE after the reversal (re-charge, ISS-15 open)', 'reject', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;

    -- Price change by editing the original item
    UPDATE billing_items SET amount = 170.25 WHERE billing_item_id = v_i1;
    INSERT INTO fs_t12_probe VALUES ('P03', 'price change by editing the original item amount (snapshot rule)', 'reject', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;

    -- Adjustment billing for the same student-term
    INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (v_s1, 'Adjustment', '2193-2194', '1st', 993001);
    SET v_badj = LAST_INSERT_ID();
    INSERT INTO fs_t12_probe VALUES ('P04', 'Adjustment billing for the same student-term', 'accept', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;

    -- Adjustment written as a schedule-shaped billing item of the same breakdown
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_badj, v_fs, 'FS-T12 Review Lab', 'FS-T12 review adjustment', 20.00, 20.00, 993102, 993203, v_s1, 993001, 'NON_ACADEMIC', v_g, 'FS-T12 Review Misc', 'Standard', NULL, 1, 0);
    INSERT INTO fs_t12_probe VALUES ('P05', 'price increase as a schedule item of the same breakdown on the Adjustment billing', 'info', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_badj, v_fs, 'FS-T12 Review Lab', 'FS-T12 review adjustment', -20.00, -20.00, 993102, 993204, v_s1, 993001, 'NON_ACADEMIC', v_g, 'FS-T12 Review Misc', 'Standard', NULL, 1, 0);
    INSERT INTO fs_t12_probe VALUES ('P06', 'price decrease (negative) as a schedule item on the Adjustment billing', 'info', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;

    -- Adjustment written as a legacy-shaped billing item (no snapshot, no link to the original)
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount)
    VALUES (v_badj, v_fs, 'FS-T12 Review Lab', 'FS-T12 review adjustment', 20.00, 20.00);
    INSERT INTO fs_t12_probe VALUES ('P07', 'price increase as a legacy-shaped item (no snapshot, no link to the original)', 'info', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;

    -- Separate append-only adjustment rows that reference the original item (Release 2 shape)
    INSERT INTO fs_t12_probe_item_adjustment (billing_item_id, entry_type, amount_delta, reason) VALUES (v_i1, 'PRICE_CHANGE', 20.00, 'new version price');
    INSERT INTO fs_t12_probe VALUES ('P08', 'separate adjustment row (+20.00) referencing the original Standard item', 'accept', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;
    INSERT INTO fs_t12_probe_item_adjustment (billing_item_id, entry_type, amount_delta, reason) VALUES (v_i1, 'PRICE_CHANGE', -35.25, 'price lowered');
    INSERT INTO fs_t12_probe VALUES ('P09', 'second separate adjustment row (-35.25) on the same item', 'accept', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;
    INSERT INTO fs_t12_probe_item_adjustment (billing_item_id, entry_type, amount_delta, reason) VALUES (v_io1, 'REVERSAL', -75.00, 'reverse One-Time');
    INSERT INTO fs_t12_probe VALUES ('P10', 'separate REVERSAL adjustment row referencing the original One-Time item', 'accept', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;
    DELETE FROM billing WHERE billing_id = v_b1;
    INSERT INTO fs_t12_probe VALUES ('P11', 'delete the original billing while items and adjustments exist (RESTRICT)', 'reject', IF(v_err, 'reject', 'accept'), v_no);
    SET v_err = 0, v_no = NULL;
END //
DELIMITER ;
ROLLBACK;

DROP TABLE fs_t12_probe_item_adjustment;
SELECT id, what, expected, actual, errno, IF(expected = 'info' OR expected = actual, 'PASS', 'FAIL') AS outcome FROM fs_t12_probe ORDER BY id;
SELECT (SELECT COUNT(*) FROM billing WHERE academic_year = '2193-2194') AS probe_billing_left,
       (SELECT COUNT(*) FROM students WHERE student_number = 'FS-T12-RVW-1') AS probe_student_left,
       (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'fs_t12_probe_item_adjustment') AS probe_table_left;
