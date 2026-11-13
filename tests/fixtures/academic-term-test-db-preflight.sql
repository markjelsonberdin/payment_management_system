-- FS-T4b preflight for the isolated academic-term test database. READ ONLY.
-- Refuses any database other than `pms_payment_db_test`, and any non-local session.
-- Run with the mysql client connected to pms_payment_db_test.

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_tables INT DEFAULT 0;
    DECLARE v_strict INT DEFAULT 0;
    DECLARE v_rows INT DEFAULT 0;

    IF DATABASE() IS NULL OR DATABASE() <> 'pms_payment_db_test' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T4b preflight refused: target database must be pms_payment_db_test.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T4b preflight refused: connection is not from localhost.';
    END IF;

    SELECT COUNT(*) INTO v_tables FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name IN ('academic_calendar_lock', 'academic_years', 'academic_terms', 'academic_term_status_history',
                         'payment_audit_outbox', 'billing', 'payments', 'payment_concerns', 'bank_statements', 'bank_statement_rows');
    IF v_tables <> 10 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T4b preflight refused: required tables are missing.';
    END IF;

    -- Migration A must carry the I6 rule (end_date > start_date) on both tables.
    SELECT COUNT(*) INTO v_strict FROM information_schema.check_constraints
    WHERE constraint_schema = DATABASE()
      AND constraint_name IN ('chk_academic_years_dates', 'chk_academic_terms_dates')
      AND REPLACE(check_clause, '`', '') = 'end_date > start_date';
    IF v_strict <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T4b preflight refused: migration A without the strict date CHECKs.';
    END IF;

    -- No data was copied: every legacy table must be empty.
    SELECT (SELECT COUNT(*) FROM billing) + (SELECT COUNT(*) FROM payments) + (SELECT COUNT(*) FROM payment_concerns)
         + (SELECT COUNT(*) FROM bank_statement_rows) INTO v_rows;
    IF v_rows <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T4b preflight refused: legacy tables contain data.';
    END IF;
END //
DELIMITER ;

SELECT 'FS-T4b preflight' AS check_name, 'PASS' AS result, DATABASE() AS target_database, USER() AS session_user, VERSION() AS server_version;
