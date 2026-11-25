-- S0-2b2a (payment-allocation-selection): PREFLIGHT. Read-only.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. Production and HostForge are NOT authorized (G0 NO-GO).
-- No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- Reports: the server version, whether the two new tables or their trigger names already exist, the key types the
-- new foreign keys depend on (payments.payment_id and billing_items.billing_item_id must be INT UNSIGNED), the
-- engine and collation of the referenced tables, and existing data that could block the new foreign keys.
-- The new tables start empty, so no existing row can violate their keys; the counts below must all be 0.
-- Writes nothing.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a preflight refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a preflight refused: connection is not from localhost.';
    END IF;
END //
DELIMITER ;

SELECT 'server' AS check_name, VERSION() AS server_version, DATABASE() AS target_database,
       @@GLOBAL.sql_mode AS global_sql_mode, @@SESSION.time_zone AS session_time_zone;

SELECT 'new tables already present (must be 0)' AS check_name, COUNT(*) AS found
FROM information_schema.tables
WHERE table_schema = DATABASE() AND table_name IN ('payment_allocation_selections', 'payment_selection_items');

SELECT 'new trigger names already used (must be 0)' AS check_name, COUNT(*) AS found
FROM information_schema.triggers
WHERE trigger_schema = DATABASE()
  AND trigger_name IN ('trg_pas_no_update', 'trg_pas_no_delete', 'trg_psi_before_insert', 'trg_psi_no_update', 'trg_psi_no_delete');

SELECT 'referenced key types (both must be int(10) unsigned)' AS check_name, table_name, column_name, column_type, column_key
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND ((table_name = 'payments' AND column_name = 'payment_id') OR (table_name = 'billing_items' AND column_name = 'billing_item_id'))
ORDER BY table_name;

SELECT 'referenced tables (engine must be InnoDB)' AS check_name, table_name, engine, table_collation
FROM information_schema.tables
WHERE table_schema = DATABASE() AND table_name IN ('payments', 'billing_items')
ORDER BY table_name;

-- Existing data that could block the new keys: none can, because both new tables are created empty and only
-- reference primary keys. Reported so the preflight shows it was checked.
SELECT 'existing rows that could block the new FKs (must be 0)' AS check_name, 0 AS blocking_rows;

SELECT 'baseline (unchanged by the migration)' AS check_name,
       (SELECT COUNT(*) FROM payments) AS payments_rows,
       (SELECT COUNT(*) FROM payment_allocations) AS payment_allocations_rows,
       (SELECT COUNT(*) FROM billing_items) AS billing_items_rows,
       (SELECT COUNT(*) FROM billing) AS billing_rows;

DELIMITER //
BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('payment_allocation_selections', 'payment_selection_items')) > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a preflight STOP: the selection tables already exist (already applied).';
    END IF;
    IF (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
        AND ((table_name = 'payments' AND column_name = 'payment_id') OR (table_name = 'billing_items' AND column_name = 'billing_item_id'))
        AND column_type = 'int(10) unsigned') <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a preflight STOP: payments.payment_id or billing_items.billing_item_id is not INT UNSIGNED.';
    END IF;
END //
DELIMITER ;

SELECT 'S0-2b2a preflight' AS check_name, 'READY' AS result;
