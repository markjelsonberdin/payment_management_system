-- S0-2c (payment-posting-keys): VALIDATION.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- Part 1 checks structure (columns and types, named keys, FK rules, triggers). Part 2 runs accept/reject tests inside ONE
-- transaction and then ROLLS BACK, so no test row remains (the table is append-only, so its test rows can only disappear
-- through this rollback). Results are kept in a MEMORY temporary table, which a ROLLBACK does not undo. Part 3 proves
-- nothing was left behind. The script ends with SQLSTATE 45000 if any check fails, so the client exits non-zero.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c validation refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c validation refused: connection is not from localhost.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS s02c_results;
CREATE TEMPORARY TABLE s02c_results (
    test_no   VARCHAR(8)   NOT NULL,
    test_name VARCHAR(200) NOT NULL,
    expected  VARCHAR(60)  NOT NULL,
    actual    VARCHAR(200) NOT NULL
) ENGINE=MEMORY;

-- ---------------------------------------------------------------- Part 1: structure
INSERT INTO s02c_results
SELECT 'S1', 'payment_posting_keys columns and types', '4/4',
       CONCAT(COUNT(*), '/', COALESCE(SUM(
           (column_name = 'posting_key' AND column_type = 'varchar(100)' AND character_set_name = 'ascii' AND collation_name = 'ascii_bin' AND is_nullable = 'NO')
        OR (column_name = 'posting_source' AND column_type = 'enum(''GATEWAY'',''CASHIER'',''CONCERN'')' AND is_nullable = 'NO')
        OR (column_name = 'payment_id' AND column_type = 'int(10) unsigned' AND is_nullable = 'NO')
        OR (column_name = 'created_at' AND data_type = 'timestamp' AND is_nullable = 'NO')), 0))
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'payment_posting_keys';

INSERT INTO s02c_results
SELECT 'S2', 'the 4 named constraints exist (PK, UNIQUE payment_id, FK, CHECK)', '4', CAST(COUNT(*) AS CHAR)
FROM information_schema.table_constraints
WHERE constraint_schema = DATABASE() AND table_name = 'payment_posting_keys'
  AND constraint_name IN ('PRIMARY', 'uq_ppk_payment', 'fk_ppk_payment', 'chk_ppk_concern_key');

INSERT INTO s02c_results
SELECT 'S3', 'the FK is ON DELETE RESTRICT ON UPDATE RESTRICT to payments', '1', CAST(COUNT(*) AS CHAR)
FROM information_schema.referential_constraints
WHERE constraint_schema = DATABASE() AND constraint_name = 'fk_ppk_payment' AND table_name = 'payment_posting_keys'
  AND referenced_table_name = 'payments' AND delete_rule = 'RESTRICT' AND update_rule = 'RESTRICT';

INSERT INTO s02c_results
SELECT 'S4', 'the 2 append-only triggers exist', '2', CAST(COUNT(*) AS CHAR)
FROM information_schema.triggers
WHERE trigger_schema = DATABASE() AND event_object_table = 'payment_posting_keys' AND action_timing = 'BEFORE'
  AND ((trigger_name = 'trg_ppk_no_update' AND event_manipulation = 'UPDATE') OR (trigger_name = 'trg_ppk_no_delete' AND event_manipulation = 'DELETE'));

INSERT INTO s02c_results
SELECT 'S5', 'InnoDB', '1', CAST(COUNT(*) AS CHAR)
FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_posting_keys' AND engine = 'InnoDB';

SELECT COUNT(*) INTO @s02c_keys_before FROM payment_posting_keys;
SELECT COUNT(*) INTO @s02c_payments_before FROM payments;
SELECT COUNT(*) INTO @s02c_students_before FROM students;

-- ---------------------------------------------------------------- Part 2: behaviour (rolled back)
START TRANSACTION;

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_err TINYINT DEFAULT 0;
    DECLARE v_s INT UNSIGNED;
    DECLARE v_b INT UNSIGNED;
    DECLARE v_p1 INT UNSIGNED;
    DECLARE v_p2 INT UNSIGNED;
    DECLARE v_p3 INT UNSIGNED;
    DECLARE v_p4 INT UNSIGNED;
    DECLARE v_read VARCHAR(200);
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION SET v_err = 1;
    DECLARE CONTINUE HANDLER FOR SQLWARNING SET v_err = 1;

    INSERT INTO students (user_id, student_number, full_name, course, year_level) VALUES (990141, 'S02C-VAL-1', 'S0-2c validation student', 'BSIT', '1');
    SET v_s = LAST_INSERT_ID();
    INSERT INTO billing (student_id, billing_type, academic_year, semester, total_amount) VALUES (v_s, 'Assessment', '2190-2191', '1st', 100.00);
    SET v_b = LAST_INSERT_ID();
    INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date, verified_at)
    VALUES (v_s, v_b, 990821, 'Payment Concern', 'Bank Transfer', 10.00, 'Bank', 'S02C-VAL-1', 'Verified', CURDATE(), CURRENT_TIMESTAMP);
    SET v_p1 = LAST_INSERT_ID();
    INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date, verified_at)
    VALUES (v_s, v_b, 990821, 'Payment Concern', 'Bank Transfer', 10.00, 'Bank', 'S02C-VAL-2', 'Verified', CURDATE(), CURRENT_TIMESTAMP);
    SET v_p2 = LAST_INSERT_ID();
    INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date, verified_at)
    VALUES (v_s, v_b, 990821, 'Payment Concern', 'Bank Transfer', 10.00, 'Bank', 'S02C-VAL-3', 'Verified', CURDATE(), CURRENT_TIMESTAMP);
    SET v_p3 = LAST_INSERT_ID();
    INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date, verified_at)
    VALUES (v_s, v_b, 990821, 'Payment Concern', 'Bank Transfer', 10.00, 'Bank', 'S02C-VAL-4', 'Verified', CURDATE(), CURRENT_TIMESTAMP);
    SET v_p4 = LAST_INSERT_ID();
    INSERT INTO s02c_results VALUES ('T00', 'setup: student, billing, four payments', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES (CONCAT('concern:', 990001), 'CONCERN', v_p1);
    INSERT INTO s02c_results VALUES ('T01', 'CONCERN key concern:990001', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES (CONCAT('concern:', 990001), 'CONCERN', v_p2);
    INSERT INTO s02c_results VALUES ('T02', 'the same key for another payment (PK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES (CONCAT('concern:', 990002), 'CONCERN', v_p1);
    INSERT INTO s02c_results VALUES ('T03', 'a second key for the same payment (UNIQUE payment_id)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES (CONCAT('concern:', 990003), 'CONCERN', 4294967290);
    INSERT INTO s02c_results VALUES ('T04', 'a key for a payment that does not exist (FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('concern:0', 'CONCERN', v_p2);
    INSERT INTO s02c_results VALUES ('T05', 'CONCERN key concern:0 (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('Concern:5', 'CONCERN', v_p2);
    INSERT INTO s02c_results VALUES ('T06', 'CONCERN key Concern:5, other case (CHECK, case-sensitive)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('concern:5x', 'CONCERN', v_p2);
    INSERT INTO s02c_results VALUES ('T07', 'CONCERN key concern:5x (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('concern:05', 'CONCERN', v_p2);
    INSERT INTO s02c_results VALUES ('T08', 'CONCERN key concern:05, leading zero (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('concern:', 'CONCERN', v_p2);
    INSERT INTO s02c_results VALUES ('T09', 'CONCERN key concern: without an id (CHECK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('S02C-VAL-GW', 'GATEWAY', v_p2);
    INSERT INTO s02c_results VALUES ('T10', 'a GATEWAY key is not bound by the concern pattern', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('s02c-val-gw', 'GATEWAY', v_p3);
    INSERT INTO s02c_results VALUES ('T11', 'the same key in other case is a different key (ascii_bin, exact)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES (CONCAT('S02C-', CHAR(241 USING utf8mb4)), 'GATEWAY', v_p4);
    INSERT INTO s02c_results VALUES ('T12', 'a non-ASCII key (ascii character set)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES ('S02C-VAL-K', 'KIOSK', v_p4);
    INSERT INTO s02c_results VALUES ('T13', 'unknown posting source (ENUM)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE payment_posting_keys SET payment_id = v_p4 WHERE posting_key = 'concern:990001';
    INSERT INTO s02c_results VALUES ('T14', 'UPDATE of a key (append-only trigger)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    DELETE FROM payment_posting_keys WHERE posting_key = 'concern:990001';
    INSERT INTO s02c_results VALUES ('T15', 'DELETE of a key (append-only trigger)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
    SELECT CONCAT(payment_id = v_p1, '/', (SELECT COUNT(*) FROM payment_posting_keys WHERE payment_id IN (v_p1, v_p2, v_p3, v_p4)))
    INTO v_read FROM payment_posting_keys WHERE posting_key = 'concern:990001';
    INSERT INTO s02c_results VALUES ('T16', 'after the refused UPDATE/DELETE the rows are unchanged', '1/3', COALESCE(v_read, '(none)')); SET v_err = 0;
    DELETE FROM payments WHERE payment_id = v_p1;
    INSERT INTO s02c_results VALUES ('T17', 'DELETE of a payment that has a key (FK RESTRICT)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
END //
DELIMITER ;

ROLLBACK;

-- ---------------------------------------------------------------- Part 3: nothing left behind
INSERT INTO s02c_results
SELECT 'R1', 'after ROLLBACK: no key, payment or student row left', '0/0/0',
       CONCAT((SELECT COUNT(*) FROM payment_posting_keys) - @s02c_keys_before, '/',
              (SELECT COUNT(*) FROM payments) - @s02c_payments_before, '/',
              (SELECT COUNT(*) FROM students) - @s02c_students_before);

SELECT test_no, test_name, expected, actual, IF(expected = actual, 'PASS', 'FAIL') AS result
FROM s02c_results
ORDER BY LEFT(test_no, 1) DESC, CAST(SUBSTRING(test_no, 2) AS UNSIGNED);

SELECT COUNT(*) AS total_checks, SUM(expected = actual) AS passed, SUM(expected <> actual) AS failed FROM s02c_results;

DELIMITER //
BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM s02c_results WHERE expected <> actual) > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c validation FAILED: see the result table above.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS s02c_results;
SELECT 'S0-2c validation' AS check_name, 'PASS' AS result;
