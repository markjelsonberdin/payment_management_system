-- FS-T3 Migration A (fee-setup-v2-terms): GUARDED ROLLBACK.
-- DEV ONLY. Target: local Payment DB `pms_payment_db` on localhost. MariaDB 10.4+. No USE statement.
--
-- Drops only the four migration A tables. It REFUSES if any academic year, term, or
-- status-history row exists, so it can never discard term history. The single seeded
-- academic_calendar_lock row is expected and is not treated as data.
-- Works on a partially applied migration: missing tables are skipped.
-- If it refuses, do not delete rows to force it: restore from the pre-migration backup instead,
-- after confirming with the owner.

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_rows BIGINT UNSIGNED DEFAULT 0;
    DECLARE v_lock_rows BIGINT UNSIGNED DEFAULT 0;

    IF DATABASE() IS NULL OR DATABASE() <> 'pms_payment_db' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 rollback refused: target database must be pms_payment_db.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 rollback refused: connection is not from localhost.';
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.tables
               WHERE table_schema = DATABASE() AND table_name = 'academic_years') THEN
        SET v_rows = v_rows + (SELECT COUNT(*) FROM academic_years);
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.tables
               WHERE table_schema = DATABASE() AND table_name = 'academic_terms') THEN
        SET v_rows = v_rows + (SELECT COUNT(*) FROM academic_terms);
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.tables
               WHERE table_schema = DATABASE() AND table_name = 'academic_term_status_history') THEN
        SET v_rows = v_rows + (SELECT COUNT(*) FROM academic_term_status_history);
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.tables
               WHERE table_schema = DATABASE() AND table_name = 'academic_calendar_lock') THEN
        SET v_lock_rows = (SELECT COUNT(*) FROM academic_calendar_lock WHERE lock_id <> 1);
    END IF;

    IF v_rows <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 rollback refused: academic year, term, or status history rows exist.';
    END IF;
    IF v_lock_rows <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 rollback refused: unexpected academic_calendar_lock rows.';
    END IF;
END //
DELIMITER ;

-- Child tables first; no FOREIGN_KEY_CHECKS change is needed or used.
DROP TABLE IF EXISTS academic_term_status_history;
DROP TABLE IF EXISTS academic_terms;
DROP TABLE IF EXISTS academic_years;
DROP TABLE IF EXISTS academic_calendar_lock;

SELECT 'FS-T3 rollback complete' AS result,
       (SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name IN ('academic_calendar_lock', 'academic_years', 'academic_terms', 'academic_term_status_history'))
       AS remaining_migration_a_tables;
