-- S0-2b2a (payment-allocation-selection): VALIDATION.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- Part 1 checks structure (columns and types, named keys, FK delete rules, triggers, no float column).
-- Part 2 runs accept/reject tests inside ONE transaction and then ROLLS BACK, so no test row remains (the tables are
-- append-only, so their test rows can only disappear through this rollback). Results are kept in a MEMORY temporary
-- table, which a ROLLBACK does not undo. Part 3 proves nothing was left behind.
-- The script ends with SQLSTATE 45000 if any check fails, so the client exits non-zero.
-- Note: InnoDB AUTO_INCREMENT counters advance during Part 2 even though the rows are rolled back.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a validation refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a validation refused: connection is not from localhost.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS s02b2a_results;
CREATE TEMPORARY TABLE s02b2a_results (
    test_no   VARCHAR(8)   NOT NULL,
    test_name VARCHAR(200) NOT NULL,
    expected  VARCHAR(60)  NOT NULL,
    actual    VARCHAR(200) NOT NULL
) ENGINE=MEMORY;

-- ---------------------------------------------------------------- Part 1: structure
INSERT INTO s02b2a_results
SELECT 'S1', 'payment_allocation_selections columns and types', '6/6',
       CONCAT(COUNT(*), '/', COALESCE(SUM(
           (column_name = 'payment_id' AND column_type = 'int(10) unsigned' AND is_nullable = 'NO')
        OR (column_name = 'posting_source' AND column_type = 'enum(''GATEWAY'',''CASHIER'',''CONCERN'')' AND is_nullable = 'NO')
        OR (column_name = 'selection_type' AND column_type = 'enum(''ENROLLMENT_PRIORITY'',''ALL_OUTSTANDING'',''LEGACY_CATEGORY'',''SPECIFIC_ITEMS'',''FEE_GROUP'')' AND is_nullable = 'NO')
        OR (column_name = 'category_id' AND column_type = 'int(10) unsigned' AND is_nullable = 'YES')
        OR (column_name = 'fee_catalog_group_id' AND column_type = 'int(10) unsigned' AND is_nullable = 'YES')
        OR (column_name = 'created_at' AND data_type = 'timestamp' AND is_nullable = 'NO')), 0))
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'payment_allocation_selections';

INSERT INTO s02b2a_results
SELECT 'S2', 'payment_selection_items columns and types', '3/3',
       CONCAT(COUNT(*), '/', COALESCE(SUM(
           (column_name = 'payment_id' AND column_type = 'int(10) unsigned' AND is_nullable = 'NO')
        OR (column_name = 'billing_item_id' AND column_type = 'int(10) unsigned' AND is_nullable = 'NO')
        OR (column_name = 'position' AND column_type = 'smallint(5) unsigned' AND is_nullable = 'NO')), 0))
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'payment_selection_items';

INSERT INTO s02b2a_results
SELECT 'S3', 'all 8 named constraints exist (PK, UNIQUE, FK, CHECK)', '8', CAST(COUNT(*) AS CHAR)
FROM information_schema.table_constraints
WHERE constraint_schema = DATABASE()
  AND (table_name, constraint_name) IN (
      ('payment_allocation_selections', 'PRIMARY'), ('payment_allocation_selections', 'fk_pas_payment'),
      ('payment_allocation_selections', 'chk_pas_targets'),
      ('payment_selection_items', 'PRIMARY'), ('payment_selection_items', 'uq_psi_position'),
      ('payment_selection_items', 'fk_psi_selection'), ('payment_selection_items', 'fk_psi_billing_item'),
      ('payment_selection_items', 'chk_psi_position'));

INSERT INTO s02b2a_results
SELECT 'S4', 'the 3 FKs are ON DELETE RESTRICT and point at the right tables', '3', CAST(COUNT(*) AS CHAR)
FROM information_schema.referential_constraints
WHERE constraint_schema = DATABASE() AND delete_rule = 'RESTRICT'
  AND ((constraint_name = 'fk_pas_payment' AND referenced_table_name = 'payments')
    OR (constraint_name = 'fk_psi_selection' AND referenced_table_name = 'payment_allocation_selections')
    OR (constraint_name = 'fk_psi_billing_item' AND referenced_table_name = 'billing_items'));

INSERT INTO s02b2a_results
SELECT 'S5', 'the 5 triggers exist (1 insert rule, 4 append-only)', '5', CAST(COUNT(*) AS CHAR)
FROM information_schema.triggers
WHERE trigger_schema = DATABASE()
  AND ((trigger_name = 'trg_psi_before_insert' AND event_object_table = 'payment_selection_items' AND event_manipulation = 'INSERT' AND action_timing = 'BEFORE')
    OR (trigger_name = 'trg_psi_no_update' AND event_object_table = 'payment_selection_items' AND event_manipulation = 'UPDATE' AND action_timing = 'BEFORE')
    OR (trigger_name = 'trg_psi_no_delete' AND event_object_table = 'payment_selection_items' AND event_manipulation = 'DELETE' AND action_timing = 'BEFORE')
    OR (trigger_name = 'trg_pas_no_update' AND event_object_table = 'payment_allocation_selections' AND event_manipulation = 'UPDATE' AND action_timing = 'BEFORE')
    OR (trigger_name = 'trg_pas_no_delete' AND event_object_table = 'payment_allocation_selections' AND event_manipulation = 'DELETE' AND action_timing = 'BEFORE'));

INSERT INTO s02b2a_results
SELECT 'S6', 'no float or double column in the new tables', '0', CAST(COUNT(*) AS CHAR)
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name IN ('payment_allocation_selections', 'payment_selection_items')
  AND data_type IN ('float', 'double', 'real');

INSERT INTO s02b2a_results
SELECT 'S7', 'both tables InnoDB, utf8mb4', '2', CAST(COUNT(*) AS CHAR)
FROM information_schema.tables
WHERE table_schema = DATABASE() AND table_name IN ('payment_allocation_selections', 'payment_selection_items')
  AND engine = 'InnoDB' AND table_collation LIKE 'utf8mb4%';

-- Footprint before Part 2 (compared in Part 3).
SELECT COUNT(*) INTO @s02b2a_sel_before FROM payment_allocation_selections;
SELECT COUNT(*) INTO @s02b2a_items_before FROM payment_selection_items;
SELECT COUNT(*) INTO @s02b2a_payments_before FROM payments;
SELECT COUNT(*) INTO @s02b2a_students_before FROM students;

-- ---------------------------------------------------------------- Part 2: behaviour (rolled back)
START TRANSACTION;

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_err TINYINT DEFAULT 0;
    DECLARE v_s INT UNSIGNED;
    DECLARE v_c INT UNSIGNED;
    DECLARE v_f INT UNSIGNED;
    DECLARE v_b INT UNSIGNED;
    DECLARE v_i1 INT UNSIGNED;
    DECLARE v_i2 INT UNSIGNED;
    DECLARE v_p1 INT UNSIGNED;
    DECLARE v_p2 INT UNSIGNED;
    DECLARE v_p3 INT UNSIGNED;
    DECLARE v_p4 INT UNSIGNED;
    DECLARE v_p5 INT UNSIGNED;
    DECLARE v_read VARCHAR(200);
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION SET v_err = 1;
    -- Strict mode reports a bad ENUM value as error 1265 with SQLSTATE 01000 (warning class).
    DECLARE CONTINUE HANDLER FOR SQLWARNING SET v_err = 1;

    -- Setup: one student, one billing with two items, five verified walk-in payments.
    INSERT INTO students (user_id, student_number, full_name, course, year_level) VALUES (990131, 'S02B2A-VAL-1', 'S0-2b2a validation student', 'BSIT', '1');
    SET v_s = LAST_INSERT_ID();
    INSERT INTO fee_categories (category_name, priority_order, status) VALUES ('S02B2A-VAL category', 9, 'Active');
    SET v_c = LAST_INSERT_ID();
    INSERT INTO fees (fee_name, category_id, default_amount, is_required, status) VALUES ('S02B2A-VAL fee', v_c, 0.00, 0, 'Inactive');
    SET v_f = LAST_INSERT_ID();
    INSERT INTO billing (student_id, billing_type, academic_year, semester, total_amount) VALUES (v_s, 'Assessment', '2190-2191', '1st', 300.00);
    SET v_b = LAST_INSERT_ID();
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount) VALUES (v_b, v_f, 'S02B2A-VAL fee', 'Assessment', 100.00, 100.00);
    SET v_i1 = LAST_INSERT_ID();
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount) VALUES (v_b, v_f, 'S02B2A-VAL fee', 'Assessment', 200.00, 200.00);
    SET v_i2 = LAST_INSERT_ID();
    INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, cash_received, change_amount, payment_channel, reference_number, payment_status, payment_date, receipt_number, verified_at)
    VALUES (v_s, v_b, 990811, 'Walk-in', 'Walk-in', 10.00, 10.00, 0.00, 'Cash', 'S02B2A-VAL-1', 'Verified', CURDATE(), 'S02B2A-VAL-1', CURRENT_TIMESTAMP);
    SET v_p1 = LAST_INSERT_ID();
    INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, cash_received, change_amount, payment_channel, reference_number, payment_status, payment_date, receipt_number, verified_at)
    VALUES (v_s, v_b, 990811, 'Walk-in', 'Walk-in', 10.00, 10.00, 0.00, 'Cash', 'S02B2A-VAL-2', 'Verified', CURDATE(), 'S02B2A-VAL-2', CURRENT_TIMESTAMP);
    SET v_p2 = LAST_INSERT_ID();
    INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, cash_received, change_amount, payment_channel, reference_number, payment_status, payment_date, receipt_number, verified_at)
    VALUES (v_s, v_b, 990811, 'Walk-in', 'Walk-in', 10.00, 10.00, 0.00, 'Cash', 'S02B2A-VAL-3', 'Verified', CURDATE(), 'S02B2A-VAL-3', CURRENT_TIMESTAMP);
    SET v_p3 = LAST_INSERT_ID();
    INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, cash_received, change_amount, payment_channel, reference_number, payment_status, payment_date, receipt_number, verified_at)
    VALUES (v_s, v_b, 990811, 'Walk-in', 'Walk-in', 10.00, 10.00, 0.00, 'Cash', 'S02B2A-VAL-4', 'Verified', CURDATE(), 'S02B2A-VAL-4', CURRENT_TIMESTAMP);
    SET v_p4 = LAST_INSERT_ID();
    INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, cash_received, change_amount, payment_channel, reference_number, payment_status, payment_date, receipt_number, verified_at)
    VALUES (v_s, v_b, 990811, 'Walk-in', 'Walk-in', 10.00, 10.00, 0.00, 'Cash', 'S02B2A-VAL-5', 'Verified', CURDATE(), 'S02B2A-VAL-5', CURRENT_TIMESTAMP);
    SET v_p5 = LAST_INSERT_ID();
    INSERT INTO s02b2a_results VALUES ('T00', 'setup: student, billing, two items, five payments', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- CHECK chk_pas_targets and the one-row-per-payment key
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (v_p1, 'CASHIER', 'ALL_OUTSTANDING');
    INSERT INTO s02b2a_results VALUES ('T01', 'ALL_OUTSTANDING selection without targets', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (v_p1, 'CASHIER', 'ENROLLMENT_PRIORITY');
    INSERT INTO s02b2a_results VALUES ('T02', 'a second selection row for the same payment (PK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (v_p2, 'CASHIER', 'LEGACY_CATEGORY');
    INSERT INTO s02b2a_results VALUES ('T03', 'LEGACY_CATEGORY without a category (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type, category_id, fee_catalog_group_id) VALUES (v_p2, 'CASHIER', 'LEGACY_CATEGORY', v_c, 5);
    INSERT INTO s02b2a_results VALUES ('T04', 'LEGACY_CATEGORY with a Fee Group as well (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type, category_id) VALUES (v_p2, 'CASHIER', 'LEGACY_CATEGORY', 0);
    INSERT INTO s02b2a_results VALUES ('T05', 'LEGACY_CATEGORY with category 0 (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type, category_id) VALUES (v_p2, 'CASHIER', 'ENROLLMENT_PRIORITY', v_c);
    INSERT INTO s02b2a_results VALUES ('T06', 'ENROLLMENT_PRIORITY with a category (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type, fee_catalog_group_id) VALUES (v_p2, 'CASHIER', 'SPECIFIC_ITEMS', 5);
    INSERT INTO s02b2a_results VALUES ('T07', 'SPECIFIC_ITEMS with a Fee Group (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (v_p2, 'CASHIER', 'FEE_GROUP');
    INSERT INTO s02b2a_results VALUES ('T08', 'FEE_GROUP without a group (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type, category_id) VALUES (v_p2, 'CASHIER', 'LEGACY_CATEGORY', v_c);
    INSERT INTO s02b2a_results VALUES ('T09', 'LEGACY_CATEGORY with its category', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type, fee_catalog_group_id) VALUES (v_p3, 'CASHIER', 'FEE_GROUP', 5);
    INSERT INTO s02b2a_results VALUES ('T10', 'FEE_GROUP with its group (the table accepts it; the code still refuses FEE_GROUP)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (v_p5, 'KIOSK', 'ALL_OUTSTANDING');
    INSERT INTO s02b2a_results VALUES ('T11', 'unknown posting source (ENUM)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (v_p5, 'CASHIER', 'GENERAL_PRIORITY');
    INSERT INTO s02b2a_results VALUES ('T12', 'unknown selection type (ENUM)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (4294967290, 'CASHIER', 'ALL_OUTSTANDING');
    INSERT INTO s02b2a_results VALUES ('T13', 'selection for a payment that does not exist (FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- SPECIFIC_ITEMS with items, read back in order
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (v_p4, 'CASHIER', 'SPECIFIC_ITEMS');
    INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (v_p4, v_i2, 1);
    INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (v_p4, v_i1, 2);
    INSERT INTO s02b2a_results VALUES ('T14', 'SPECIFIC_ITEMS selection with two items', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    SELECT GROUP_CONCAT(billing_item_id ORDER BY `position` SEPARATOR ',') INTO v_read FROM payment_selection_items WHERE payment_id = v_p4;
    INSERT INTO s02b2a_results VALUES ('T15', 'items read back in the order given', CONCAT(v_i2, ',', v_i1), COALESCE(v_read, '(none)')); SET v_err = 0;
    INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (v_p4, v_i2, 3);
    INSERT INTO s02b2a_results VALUES ('T16', 'the same item twice in one selection (PK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (v_p4, 4294967290, 2);
    INSERT INTO s02b2a_results VALUES ('T17', 'an item that does not exist (FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (v_p1, v_i1, 1);
    INSERT INTO s02b2a_results VALUES ('T18', 'an item row for a non-SPECIFIC_ITEMS selection (trigger)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (v_p5, v_i1, 1);
    INSERT INTO s02b2a_results VALUES ('T19', 'an item row without a selection row (trigger / FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type) VALUES (v_p5, 'CASHIER', 'SPECIFIC_ITEMS');
    INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (v_p5, v_i1, 0);
    INSERT INTO s02b2a_results VALUES ('T20', 'position 0 (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (v_p5, v_i1, 1);
    INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (v_p5, v_i2, 1);
    INSERT INTO s02b2a_results VALUES ('T21', 'two items with the same position (UNIQUE)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Append-only (AC-30.12)
    UPDATE payment_allocation_selections SET selection_type = 'ENROLLMENT_PRIORITY' WHERE payment_id = v_p1;
    INSERT INTO s02b2a_results VALUES ('T22', 'UPDATE of a selection (append-only trigger)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    DELETE FROM payment_allocation_selections WHERE payment_id = v_p1;
    INSERT INTO s02b2a_results VALUES ('T23', 'DELETE of a selection (append-only trigger)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    UPDATE payment_selection_items SET `position` = 9 WHERE payment_id = v_p4 AND billing_item_id = v_i1;
    INSERT INTO s02b2a_results VALUES ('T24', 'UPDATE of a selection item (append-only trigger)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    DELETE FROM payment_selection_items WHERE payment_id = v_p4;
    INSERT INTO s02b2a_results VALUES ('T25', 'DELETE of selection items (append-only trigger)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    SELECT CONCAT((SELECT selection_type FROM payment_allocation_selections WHERE payment_id = v_p1), '/',
                  (SELECT COUNT(*) FROM payment_selection_items WHERE payment_id = v_p4)) INTO v_read;
    INSERT INTO s02b2a_results VALUES ('T26', 'after the refused UPDATE/DELETE the rows are unchanged', 'ALL_OUTSTANDING/2', COALESCE(v_read, '(none)')); SET v_err = 0;

    -- RESTRICT: the referenced payment and billing item cannot be deleted
    DELETE FROM payments WHERE payment_id = v_p4;
    INSERT INTO s02b2a_results VALUES ('T27', 'DELETE of a payment that has a selection (FK RESTRICT)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    DELETE FROM billing_items WHERE billing_item_id = v_i2;
    INSERT INTO s02b2a_results VALUES ('T28', 'DELETE of a billing item that is in a selection (FK RESTRICT)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
END //
DELIMITER ;

ROLLBACK;

-- ---------------------------------------------------------------- Part 3: nothing left behind
INSERT INTO s02b2a_results
SELECT 'R1', 'after ROLLBACK: no selection, item, payment or student row left', '0/0/0/0',
       CONCAT((SELECT COUNT(*) FROM payment_allocation_selections) - @s02b2a_sel_before, '/',
              (SELECT COUNT(*) FROM payment_selection_items) - @s02b2a_items_before, '/',
              (SELECT COUNT(*) FROM payments) - @s02b2a_payments_before, '/',
              (SELECT COUNT(*) FROM students) - @s02b2a_students_before);

SELECT test_no, test_name, expected, actual, IF(expected = actual, 'PASS', 'FAIL') AS result
FROM s02b2a_results
ORDER BY LEFT(test_no, 1) DESC, CAST(SUBSTRING(test_no, 2) AS UNSIGNED);

SELECT COUNT(*) AS total_checks, SUM(expected = actual) AS passed, SUM(expected <> actual) AS failed FROM s02b2a_results;

DELIMITER //
BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM s02b2a_results WHERE expected <> actual) > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a validation FAILED: see the result table above.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS s02b2a_results;
SELECT 'S0-2b2a validation' AS check_name, 'PASS' AS result;
