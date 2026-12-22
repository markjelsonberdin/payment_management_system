-- FS-T6 Migration B (fee-setup-v2-catalog): GUARDED ROLLBACK.
-- DEV ONLY. Target: local Payment DB `pms_payment_db` on localhost. MariaDB 10.4+. No USE statement.
--
-- Removes only what migration B added. It REFUSES if any row exists in a migration B table or any
-- fees row has fee_catalog_group_id set, so it can never discard catalogue or schedule data.
-- Works on a partially applied migration: missing tables, columns, keys, and constraints are skipped.
-- If it refuses, do not delete rows to force it: restore from the pre-migration backup instead,
-- after confirming with the owner. No FOREIGN_KEY_CHECKS change is used.

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_rows BIGINT UNSIGNED DEFAULT 0;

    IF DATABASE() IS NULL OR DATABASE() <> 'pms_payment_db' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 rollback refused: target database must be pms_payment_db.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 rollback refused: connection is not from localhost.';
    END IF;

    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'fee_breakdown_line_scopes') THEN
        SET v_rows = v_rows + (SELECT COUNT(*) FROM fee_breakdown_line_scopes);
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'fee_group_version_scopes') THEN
        SET v_rows = v_rows + (SELECT COUNT(*) FROM fee_group_version_scopes);
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'fee_breakdown_lines') THEN
        SET v_rows = v_rows + (SELECT COUNT(*) FROM fee_breakdown_lines);
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'fee_group_versions') THEN
        SET v_rows = v_rows + (SELECT COUNT(*) FROM fee_group_versions);
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'fee_program_codes') THEN
        SET v_rows = v_rows + (SELECT COUNT(*) FROM fee_program_codes);
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'fee_catalog_groups') THEN
        SET v_rows = v_rows + (SELECT COUNT(*) FROM fee_catalog_groups);
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'fees' AND column_name = 'fee_catalog_group_id') THEN
        SET v_rows = v_rows + (SELECT COUNT(*) FROM fees WHERE fee_catalog_group_id IS NOT NULL);
    END IF;

    IF v_rows <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 rollback refused: catalogue or schedule rows exist.';
    END IF;

    -- fees: constraint, FK, key, then columns (reverse of the migration). Each step only if present.
    IF EXISTS (SELECT 1 FROM information_schema.table_constraints WHERE constraint_schema = DATABASE()
               AND table_name = 'fees' AND constraint_name = 'chk_fees_catalog_identity') THEN
        ALTER TABLE fees DROP CONSTRAINT chk_fees_catalog_identity;
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()
               AND table_name = 'fees' AND constraint_name = 'fk_fees_catalog_group') THEN
        ALTER TABLE fees DROP FOREIGN KEY fk_fees_catalog_group;
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE()
               AND table_name = 'fees' AND index_name = 'uq_fees_catalog_active_name') THEN
        ALTER TABLE fees DROP INDEX uq_fees_catalog_active_name;
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE()
               AND table_name = 'fees' AND index_name = 'fk_fees_catalog_group') THEN
        ALTER TABLE fees DROP INDEX fk_fees_catalog_group;
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'fees' AND column_name = 'catalog_active_name_key') THEN
        ALTER TABLE fees DROP COLUMN catalog_active_name_key;
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'fees' AND column_name = 'catalog_sort_order') THEN
        ALTER TABLE fees DROP COLUMN catalog_sort_order;
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'fees' AND column_name = 'fee_catalog_group_id') THEN
        ALTER TABLE fees DROP COLUMN fee_catalog_group_id;
    END IF;
END //
DELIMITER ;

-- Child tables first.
DROP TABLE IF EXISTS fee_breakdown_line_scopes;
DROP TABLE IF EXISTS fee_group_version_scopes;
DROP TABLE IF EXISTS fee_breakdown_lines;
DROP TABLE IF EXISTS fee_group_versions;
DROP TABLE IF EXISTS fee_program_codes;
DROP TABLE IF EXISTS fee_catalog_groups;

SELECT 'FS-T6 rollback complete' AS result,
       (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()
          AND table_name IN ('fee_catalog_groups', 'fee_group_versions', 'fee_breakdown_lines',
                             'fee_group_version_scopes', 'fee_breakdown_line_scopes', 'fee_program_codes')) AS remaining_tables,
       (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'fees'
          AND column_name IN ('fee_catalog_group_id', 'catalog_sort_order', 'catalog_active_name_key')) AS remaining_fees_columns;
