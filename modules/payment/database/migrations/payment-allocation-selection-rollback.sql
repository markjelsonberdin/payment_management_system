-- S0-2b2a (payment-allocation-selection): ROLLBACK.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- Drops the five triggers and the two selection tables, but ONLY when both tables are empty. A selection row is a
-- posted ledger fact (append-only); this script never deletes one. If any row exists it refuses and changes nothing:
-- recover from the pre-migration backup instead, after the owner decides what happens to those postings.
-- Payments posted while the tables existed keep their payments and payment_allocations rows; only the record of
-- which items were chosen would be lost, which is why rows block the rollback.
-- Also revert the code commit of S0-2b2a: the S0-2b2a Ledger writes these tables and fails without them.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_tables INT DEFAULT 0;
    DECLARE v_rows BIGINT DEFAULT 0;
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a rollback refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a rollback refused: connection is not from localhost.';
    END IF;
    SELECT COUNT(*) INTO v_tables FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('payment_allocation_selections', 'payment_selection_items');
    IF v_tables <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a rollback refused: the selection tables are not both present (not applied, or partly applied: recover from the backup).';
    END IF;
    SELECT (SELECT COUNT(*) FROM payment_allocation_selections) + (SELECT COUNT(*) FROM payment_selection_items) INTO v_rows;
    IF v_rows <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a rollback refused: the selection tables hold ledger rows. They are never deleted; nothing was changed.';
    END IF;
END //
DELIMITER ;

DROP TRIGGER trg_psi_before_insert;
DROP TRIGGER trg_psi_no_update;
DROP TRIGGER trg_psi_no_delete;
DROP TRIGGER trg_pas_no_update;
DROP TRIGGER trg_pas_no_delete;
DROP TABLE payment_selection_items;
DROP TABLE payment_allocation_selections;

SELECT 'S0-2b2a rollback' AS check_name, 'ROLLED BACK' AS result, DATABASE() AS target_database,
       (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
        AND table_name IN ('payment_allocation_selections', 'payment_selection_items')) AS selection_tables_left;
