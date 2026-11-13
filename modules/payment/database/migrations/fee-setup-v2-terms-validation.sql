-- FS-T3 Migration A (fee-setup-v2-terms): VALIDATION.
-- DEV ONLY. Target: local Payment DB `pms_payment_db` on localhost. MariaDB 10.4+. No USE statement.
--
-- Part 1 checks structure (tables, engine, collation, keys, CHECKs, FK rules, seed row).
-- Part 2 runs accept/reject tests inside ONE transaction and then ROLLS BACK, so no test row remains.
-- Results are kept in a MEMORY temporary table, which a ROLLBACK does not undo.
-- The script ends with SQLSTATE 45000 if any check fails, so the mysql client exits non-zero.
-- Note: InnoDB AUTO_INCREMENT counters advance during Part 2 even though the rows are rolled back.

-- Run under the production session sql_mode (HostForge, owner-captured 2026-11-13), whatever the
-- local server default is. Session only; the server setting is not changed.
SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
-- Payment session time zone (Asia/Manila, no DST), same as modules/payment/database/db_connect.php.
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() <> 'pms_payment_db' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 validation refused: target database must be pms_payment_db.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 validation refused: connection is not from localhost.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS fs_t3_results;
CREATE TEMPORARY TABLE fs_t3_results (
    test_no   VARCHAR(8)   NOT NULL,
    test_name VARCHAR(200) NOT NULL,
    expected  VARCHAR(40)  NOT NULL,
    actual    VARCHAR(200) NOT NULL
) ENGINE=MEMORY;

-- ---------------------------------------------------------------- Part 1: structure
INSERT INTO fs_t3_results
SELECT 'S1', 'four tables, InnoDB, utf8mb4_general_ci', '4',
       CAST(COUNT(*) AS CHAR)
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN ('academic_calendar_lock', 'academic_years', 'academic_terms', 'academic_term_status_history')
  AND engine = 'InnoDB' AND table_collation = 'utf8mb4_general_ci';

INSERT INTO fs_t3_results
SELECT 'S2', 'all 21 named constraints exist (PK, UNIQUE, FK, CHECK)', '21',
       CAST(COUNT(*) AS CHAR)
FROM information_schema.table_constraints
WHERE constraint_schema = DATABASE()
  AND (table_name, constraint_name) IN (
      ('academic_calendar_lock', 'PRIMARY'),
      ('academic_calendar_lock', 'chk_academic_calendar_lock_single'),
      ('academic_years', 'PRIMARY'),
      ('academic_years', 'uq_academic_years_code'),
      ('academic_years', 'chk_academic_years_dates'),
      ('academic_years', 'chk_academic_years_code'),
      ('academic_years', 'chk_academic_years_archive'),
      ('academic_terms', 'PRIMARY'),
      ('academic_terms', 'uq_academic_terms_year_semester'),
      ('academic_terms', 'uq_academic_terms_single_open'),
      ('academic_terms', 'fk_academic_terms_year'),
      ('academic_terms', 'chk_academic_terms_dates'),
      ('academic_terms', 'chk_academic_terms_name'),
      ('academic_terms', 'chk_academic_terms_open_pair'),
      ('academic_terms', 'chk_academic_terms_close_pair'),
      ('academic_terms', 'chk_academic_terms_archive_pair'),
      ('academic_terms', 'chk_academic_terms_state'),
      ('academic_term_status_history', 'PRIMARY'),
      ('academic_term_status_history', 'fk_term_status_history_term'),
      ('academic_term_status_history', 'chk_term_status_history_change'),
      ('academic_term_status_history', 'chk_term_status_history_correlation'));

INSERT INTO fs_t3_results
SELECT 'S3', 'both FKs are ON DELETE RESTRICT ON UPDATE RESTRICT', '2',
       CAST(COUNT(*) AS CHAR)
FROM information_schema.referential_constraints
WHERE constraint_schema = DATABASE()
  AND constraint_name IN ('fk_academic_terms_year', 'fk_term_status_history_term')
  AND delete_rule = 'RESTRICT' AND update_rule = 'RESTRICT';

INSERT INTO fs_t3_results
SELECT 'S4', 'open_marker is a stored generated column', '1',
       CAST(COUNT(*) AS CHAR)
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'academic_terms'
  AND column_name = 'open_marker' AND extra LIKE '%GENERATED%';

INSERT INTO fs_t3_results
SELECT 'S5', 'calendar lock seeded with exactly lock_id 1', '1/1',
       CONCAT(COUNT(*), '/', COALESCE(SUM(lock_id = 1), 0))
FROM academic_calendar_lock;

INSERT INTO fs_t3_results
SELECT 'S6', 'no year, term, or history rows before tests', '0',
       CAST((SELECT COUNT(*) FROM academic_years)
          + (SELECT COUNT(*) FROM academic_terms)
          + (SELECT COUNT(*) FROM academic_term_status_history) AS CHAR);

-- ---------------------------------------------------------------- Part 2: behaviour (rolled back)
START TRANSACTION;

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_err TINYINT DEFAULT 0;
    DECLARE v_ay1 INT UNSIGNED;
    DECLARE v_ay3 INT UNSIGNED;
    DECLARE v_t1 INT UNSIGNED;
    DECLARE v_t2 INT UNSIGNED;
    DECLARE v_t3 INT UNSIGNED;
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION SET v_err = 1;

    -- Academic years
    INSERT INTO academic_years (ay_code, start_date, end_date, created_by)
    VALUES ('2098-2099', '2098-06-01', '2099-05-31', 1);
    SET v_ay1 = LAST_INSERT_ID();
    INSERT INTO fs_t3_results VALUES ('T01', 'valid academic year', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_years (ay_code, start_date, end_date, created_by)
    VALUES ('2098-2099', '2098-06-01', '2099-05-31', 1);
    INSERT INTO fs_t3_results VALUES ('T02', 'duplicate AY code', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_years (ay_code, start_date, end_date, created_by)
    VALUES ('2097-2098', '2097-06-01', '2097-05-01', 1);
    INSERT INTO fs_t3_results VALUES ('T03', 'AY end date before start date', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_years (ay_code, start_date, end_date, created_by)
    VALUES ('2097-2098', '2097-06-01', '2097-06-01', 1);
    INSERT INTO fs_t3_results VALUES ('T37', 'AY end date equal to start date (J5.19)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_years (ay_code, start_date, end_date, created_by)
    VALUES ('2096/2097', '2096-06-01', '2097-05-31', 1);
    INSERT INTO fs_t3_results VALUES ('T04', 'AY code not YYYY-YYYY', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_years (ay_code, start_date, end_date, archived_at, archived_by, archive_reason, created_by)
    VALUES ('2095-2096', '2095-06-01', '2096-05-31', NOW(), 1, NULL, 1);
    INSERT INTO fs_t3_results VALUES ('T05', 'AY archived with NULL reason', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_years (ay_code, start_date, end_date, archived_at, archived_by, archive_reason, created_by)
    VALUES ('2095-2096', '2095-06-01', '2096-05-31', NOW(), 1, '   ', 1);
    INSERT INTO fs_t3_results VALUES ('T06', 'AY archived with blank reason', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_years (ay_code, start_date, end_date, archived_at, archived_by, archive_reason, created_by)
    VALUES ('2095-2096', '2095-06-01', '2096-05-31', NOW(), 1, 'validation test', 1);
    INSERT INTO fs_t3_results VALUES ('T07', 'AY archived with reason', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Terms: create
    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, created_by)
    VALUES (v_ay1, '1st', '1st Semester 2098-2099', '2098-06-01', '2098-10-31', 1);
    SET v_t1 = LAST_INSERT_ID();
    INSERT INTO fs_t3_results VALUES ('T08', 'valid UPCOMING term', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, created_by)
    VALUES (v_ay1, '2nd', '2nd Semester 2098-2099', '2098-11-01', '2099-03-31', 1);
    SET v_t2 = LAST_INSERT_ID();
    INSERT INTO fs_t3_results VALUES ('T09', 'second UPCOMING term (several allowed, OR-01)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, created_by)
    VALUES (v_ay1, '1st', 'Duplicate', '2098-06-01', '2098-10-31', 1);
    INSERT INTO fs_t3_results VALUES ('T10', 'duplicate AY + semester', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, created_by)
    VALUES (v_ay1, 'Summer', 'Summer 2098-2099', '2099-05-31', '2099-04-01', 1);
    INSERT INTO fs_t3_results VALUES ('T11', 'term end date before start date', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, created_by)
    VALUES (v_ay1, 'Summer', 'Summer 2098-2099', '2099-04-01', '2099-04-01', 1);
    INSERT INTO fs_t3_results VALUES ('T38', 'term end date equal to start date (J5.20)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, created_by)
    VALUES (v_ay1, 'Summer', '   ', '2099-04-01', '2099-05-31', 1);
    INSERT INTO fs_t3_results VALUES ('T12', 'blank term name', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, created_by)
    VALUES (v_ay1 + 1000000, 'Summer', 'No such AY', '2099-04-01', '2099-05-31', 1);
    INSERT INTO fs_t3_results VALUES ('T13', 'term under a missing AY (FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, opened_at, opened_by, created_by)
    VALUES (v_ay1, 'Summer', 'Summer 2098-2099', '2099-04-01', '2099-05-31', NOW(), 1, 1);
    INSERT INTO fs_t3_results VALUES ('T14', 'UPCOMING term with opened_at set', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, created_by)
    VALUES (v_ay1, 'Summer', 'Summer 2098-2099', '2099-04-01', '2099-05-31', 'OPEN', 1);
    INSERT INTO fs_t3_results VALUES ('T15', 'OPEN term without opened_at', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Terms: open and close
    UPDATE academic_terms SET status = 'OPEN', opened_at = NOW(), opened_by = 1 WHERE academic_term_id = v_t1;
    INSERT INTO fs_t3_results VALUES ('T16', 'open an UPCOMING term', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE academic_terms SET status = 'OPEN', opened_at = NOW(), opened_by = 1 WHERE academic_term_id = v_t2;
    INSERT INTO fs_t3_results VALUES ('T17', 'second OPEN term', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE academic_terms SET status = 'CLOSED', closed_at = NOW(), closed_by = 1, close_reason = NULL WHERE academic_term_id = v_t1;
    INSERT INTO fs_t3_results VALUES ('T18', 'CLOSED with NULL reason', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE academic_terms SET status = 'CLOSED', closed_at = NOW(), closed_by = 1, close_reason = '  ' WHERE academic_term_id = v_t1;
    INSERT INTO fs_t3_results VALUES ('T19', 'CLOSED with blank reason', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE academic_terms SET status = 'CLOSED', closed_at = NOW(), closed_by = 1, close_reason = 'validation test' WHERE academic_term_id = v_t1;
    INSERT INTO fs_t3_results VALUES ('T20', 'CLOSED with reason', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE academic_terms SET status = 'OPEN', opened_at = NOW(), opened_by = 1 WHERE academic_term_id = v_t2;
    INSERT INTO fs_t3_results VALUES ('T21', 'open next term after the previous one closed', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Terms: archive
    UPDATE academic_terms SET status = 'ARCHIVED', archived_at = NOW(), archived_by = 1, archive_reason = NULL WHERE academic_term_id = v_t1;
    INSERT INTO fs_t3_results VALUES ('T22', 'ARCHIVED with NULL reason', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE academic_terms SET status = 'ARCHIVED', archived_at = NOW(), archived_by = 1, archive_reason = 'validation test' WHERE academic_term_id = v_t2;
    INSERT INTO fs_t3_results VALUES ('T23', 'archive an OPEN term that was never closed', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE academic_terms SET status = 'ARCHIVED', archived_at = NOW(), archived_by = 1, archive_reason = 'validation test' WHERE academic_term_id = v_t1;
    INSERT INTO fs_t3_results VALUES ('T24', 'archive a CLOSED term with reason', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, created_by)
    VALUES (v_ay1, '1st', 'Reuse archived slot', '2098-06-01', '2098-10-31', 1);
    INSERT INTO fs_t3_results VALUES ('T25', 'duplicate AY + semester when existing is ARCHIVED', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, created_by)
    VALUES (v_ay1, 'Summer', 'Summer 2098-2099', '2099-04-01', '2099-05-31', 1);
    SET v_t3 = LAST_INSERT_ID();
    INSERT INTO fs_t3_results VALUES ('T26', 'create Summer UPCOMING term', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE academic_terms SET status = 'ARCHIVED', archived_at = NOW(), archived_by = 1, archive_reason = 'created by mistake' WHERE academic_term_id = v_t3;
    INSERT INTO fs_t3_results VALUES ('T27', 'archive a never-opened UPCOMING term (OR-12)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_years (ay_code, start_date, end_date, created_by)
    VALUES ('2092-2093', '2092-06-01', '2093-05-31', 1);
    SET v_ay3 = LAST_INSERT_ID();
    SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, archived_at, archived_by, archive_reason, created_by)
    VALUES (v_ay3, '1st', '1st Semester 2092-2093', '2092-06-01', '2092-10-31', NOW(), 1, 'x', 1);
    INSERT INTO fs_t3_results VALUES ('T28', 'UPCOMING term with archived_at set', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, archived_at, archived_by, archive_reason, created_by)
    VALUES (v_ay3, '1st', '1st Semester 2092-2093', '2092-06-01', '2092-10-31', 'ARCHIVED', NOW(), NULL, 'x', 1);
    INSERT INTO fs_t3_results VALUES ('T29', 'ARCHIVED without archived_by', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Lock row and status history
    INSERT INTO academic_calendar_lock (lock_id) VALUES (2);
    INSERT INTO fs_t3_results VALUES ('T30', 'second calendar lock row', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_term_status_history (academic_term_id, from_status, to_status, reason, actor_user_id, correlation_id)
    VALUES (v_t1, 'OPEN', 'CLOSED', 'validation test', 1, '00000000-0000-0000-0000-000000000001');
    INSERT INTO fs_t3_results VALUES ('T31', 'valid status history row', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_term_status_history (academic_term_id, from_status, to_status, reason, actor_user_id, correlation_id)
    VALUES (v_t1, 'OPEN', 'OPEN', NULL, 1, '00000000-0000-0000-0000-000000000002');
    INSERT INTO fs_t3_results VALUES ('T32', 'status history with no change', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_term_status_history (academic_term_id, from_status, to_status, reason, actor_user_id, correlation_id)
    VALUES (v_t1, NULL, 'UPCOMING', NULL, 1, 'short');
    INSERT INTO fs_t3_results VALUES ('T33', 'status history with a short correlation id', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO academic_term_status_history (academic_term_id, from_status, to_status, reason, actor_user_id, correlation_id)
    VALUES (v_t1 + 1000000, NULL, 'UPCOMING', NULL, 1, '00000000-0000-0000-0000-000000000003');
    INSERT INTO fs_t3_results VALUES ('T34', 'status history for a missing term (FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    DELETE FROM academic_years WHERE academic_year_id = v_ay1;
    INSERT INTO fs_t3_results VALUES ('T35', 'delete an AY that has terms (RESTRICT)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    DELETE FROM academic_terms WHERE academic_term_id = v_t1;
    INSERT INTO fs_t3_results VALUES ('T36', 'delete a term that has history (RESTRICT)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
END //
DELIMITER ;

ROLLBACK;

INSERT INTO fs_t3_results
SELECT 'S7', 'no year, term, or history rows after rollback', '0',
       CAST((SELECT COUNT(*) FROM academic_years)
          + (SELECT COUNT(*) FROM academic_terms)
          + (SELECT COUNT(*) FROM academic_term_status_history) AS CHAR);

INSERT INTO fs_t3_results
SELECT 'S8', 'calendar lock still exactly one row', '1',
       CAST(COUNT(*) AS CHAR) FROM academic_calendar_lock;

INSERT INTO fs_t3_results
SELECT 'S9', 'tests ran under the production session sql_mode', 'production',
       IF(@@SESSION.sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION',
          'production', @@SESSION.sql_mode);

SELECT test_no, test_name, expected, actual,
       IF(expected = actual, 'PASS', 'FAIL') AS result
FROM fs_t3_results
ORDER BY LEFT(test_no, 1) DESC, CAST(SUBSTRING(test_no, 2) AS UNSIGNED);

SELECT COUNT(*) AS total_checks,
       SUM(expected = actual) AS passed,
       SUM(expected <> actual) AS failed
FROM fs_t3_results;

DELIMITER //
BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM fs_t3_results WHERE expected <> actual) > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 validation FAILED: see the result table above.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS fs_t3_results;
SELECT 'FS-T3 validation' AS check_name, 'PASS' AS result;
