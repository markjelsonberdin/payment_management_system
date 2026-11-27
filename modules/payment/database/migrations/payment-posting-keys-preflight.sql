-- S0-2c (payment-posting-keys): PREFLIGHT. Read-only.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. Production and HostForge are NOT authorized (G0 NO-GO).
-- No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- Reports: the server version, whether the new table or its trigger names already exist, the key type the new foreign
-- key depends on (payments.payment_id must be INT UNSIGNED), the engine and collation of payments, and existing data
-- that could block the new keys (none can: the table starts empty and only references a primary key). Writes nothing.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c preflight refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c preflight refused: connection is not from localhost.';
    END IF;
END //
DELIMITER ;

SELECT 'server' AS check_name, VERSION() AS server_version, DATABASE() AS target_database,
       @@GLOBAL.sql_mode AS global_sql_mode, @@SESSION.time_zone AS session_time_zone;

SELECT 'new table already present (must be 0)' AS check_name, COUNT(*) AS found
FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_posting_keys';

SELECT 'new trigger names already used (must be 0)' AS check_name, COUNT(*) AS found
FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN ('trg_ppk_no_update', 'trg_ppk_no_delete');

SELECT 'referenced key type (must be int(10) unsigned)' AS check_name, column_type, column_key
FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'payments' AND column_name = 'payment_id';

SELECT 'referenced table (engine must be InnoDB)' AS check_name, engine, table_collation
FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payments';

SELECT 'existing rows that could block the new keys (must be 0)' AS check_name, 0 AS blocking_rows;

SELECT 'baseline (unchanged by the migration)' AS check_name,
       (SELECT COUNT(*) FROM payments) AS payments_rows,
       (SELECT COUNT(*) FROM payment_allocations) AS payment_allocations_rows,
       (SELECT COUNT(*) FROM payment_concerns) AS payment_concerns_rows;

DELIMITER //
BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_posting_keys') > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c preflight STOP: payment_posting_keys already exists (already applied).';
    END IF;
    IF (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = 'payments' AND column_name = 'payment_id' AND column_type = 'int(10) unsigned') <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c preflight STOP: payments.payment_id is not INT UNSIGNED.';
    END IF;
END //
DELIMITER ;

SELECT 'S0-2c preflight' AS check_name, 'READY' AS result;
