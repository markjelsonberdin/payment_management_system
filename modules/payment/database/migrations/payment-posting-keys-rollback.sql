-- S0-2c (payment-posting-keys): ROLLBACK.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- Drops the two triggers and payment_posting_keys, but ONLY when the table is empty; otherwise it refuses and changes
-- nothing (a key row is a posted ledger fact; this script never deletes one). After postings exist, recover from the
-- pre-migration backup, after the owner decides what happens to those postings.
-- Also revert the S0-2c code commit: the S0-2c Ledger writes this table and fails without it.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_tables INT DEFAULT 0;
    DECLARE v_rows BIGINT DEFAULT 0;
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c rollback refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c rollback refused: connection is not from localhost.';
    END IF;
    SELECT COUNT(*) INTO v_tables FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_posting_keys';
    IF v_tables <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c rollback refused: payment_posting_keys is not present (not applied).';
    END IF;
    SELECT COUNT(*) INTO v_rows FROM payment_posting_keys;
    IF v_rows <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c rollback refused: payment_posting_keys holds ledger rows. They are never deleted; nothing was changed.';
    END IF;
END //
DELIMITER ;

DROP TRIGGER trg_ppk_no_update;
DROP TRIGGER trg_ppk_no_delete;
DROP TABLE payment_posting_keys;

SELECT 'S0-2c rollback' AS check_name, 'ROLLED BACK' AS result, DATABASE() AS target_database,
       (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_posting_keys') AS tables_left;
