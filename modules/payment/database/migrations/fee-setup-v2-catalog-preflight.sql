-- FS-T6 Migration B (fee-setup-v2-catalog): PREFLIGHT. READ ONLY.
-- DEV ONLY. Target: local Payment DB `pms_payment_db` on localhost.
-- Written for MariaDB 10.4 (tested on 10.4.32); needs an 11.8 test before any production use.
-- Production and HostForge are NOT authorized (G0: NO-GO). No USE statement: select the DB on the connection.
-- Run with the mysql client (it understands DELIMITER). Any refusal raises SQLSTATE 45000 and stops the client.

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_count INT DEFAULT 0;

    -- 1. Target guard: only pms_payment_db, only from localhost.
    IF DATABASE() IS NULL OR DATABASE() <> 'pms_payment_db' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 preflight refused: target database must be pms_payment_db.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 preflight refused: connection is not from localhost.';
    END IF;

    -- 2. Server: MariaDB 10.4 or later (CHECK constraints enforced, PERSISTENT generated columns).
    IF VERSION() NOT LIKE '%MariaDB%'
       OR CAST(SUBSTRING_INDEX(VERSION(), '.', 1) AS UNSIGNED) * 100
          + CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(), '.', 2), '.', -1) AS UNSIGNED) < 1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 preflight refused: MariaDB 10.4 or later is required.';
    END IF;

    -- 3. Migration A must be applied (versions reference academic_terms).
    SELECT COUNT(*) INTO v_count FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('academic_calendar_lock', 'academic_years', 'academic_terms', 'academic_term_status_history');
    IF v_count <> 4 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 preflight refused: migration A (academic term tables) is missing.';
    END IF;

    -- 4. Migration B tables must not exist yet.
    SELECT COUNT(*) INTO v_count FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name IN ('fee_catalog_groups', 'fee_group_versions', 'fee_breakdown_lines',
                         'fee_group_version_scopes', 'fee_breakdown_line_scopes', 'fee_program_codes');
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 preflight refused: one or more migration B tables already exist.';
    END IF;

    -- 5. fees must exist with fee_id INT UNSIGNED, and must not have the new columns yet.
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'fees' AND column_name = 'fee_id' AND column_type = 'int(10) unsigned';
    IF v_count <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 preflight refused: fees.fee_id is missing or is not INT UNSIGNED.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'fees'
      AND column_name IN ('fee_catalog_group_id', 'catalog_sort_order', 'catalog_active_name_key');
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 preflight refused: fees already has migration B columns.';
    END IF;
    -- The generated name key reads fee_name and identity_status; both must have the expected types.
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'fees'
      AND ((column_name = 'fee_name' AND column_type = 'varchar(100)')
        OR (column_name = 'identity_status' AND column_type = 'enum(''Active'',''Archived'')'));
    IF v_count <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 preflight refused: fees.fee_name or fees.identity_status has an unexpected type.';
    END IF;

    -- 6. fees and academic_terms must use utf8mb4_general_ci (new tables match; no uca1400 on 10.4).
    SELECT COUNT(*) INTO v_count FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('fees', 'academic_terms') AND table_collation = 'utf8mb4_general_ci';
    IF v_count <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 preflight refused: fees or academic_terms is not utf8mb4_general_ci.';
    END IF;

    -- 7. The audit outbox used by the catalogue and version services must exist.
    SELECT COUNT(*) INTO v_count FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'payment_audit_outbox';
    IF v_count <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 preflight refused: payment_audit_outbox is missing.';
    END IF;
END //
DELIMITER ;

-- Report (all checks above passed if this is reached).
SELECT 'FS-T6 preflight' AS check_name, 'PASS' AS result, DATABASE() AS target_database,
       USER() AS session_user, VERSION() AS server_version, @@sql_mode AS sql_mode;

-- Legacy baseline. Migration B must not change any of these (compare with the validation output).
-- The checksum covers every stored column of fees, so any value change shows up.
SELECT 'legacy baseline' AS check_name,
       (SELECT COUNT(*) FROM fees) AS fees_rows,
       (SELECT COALESCE(SUM(CRC32(CONCAT_WS('|', fee_id, COALESCE(fee_code, '~'), COALESCE(category_id, '~'),
            COALESCE(fee_type_id, '~'), fee_name, default_amount, COALESCE(is_required, '~'), COALESCE(status, '~'),
            COALESCE(identity_status, '~'), COALESCE(description, '~'), created_at, updated_at))), 0) FROM fees) AS fees_checksum,
       (SELECT COUNT(*) FROM fee_versions) AS fee_versions_rows,
       (SELECT COUNT(*) FROM fee_applicability) AS fee_applicability_rows,
       (SELECT COUNT(*) FROM fee_groups) AS fee_groups_rows,
       (SELECT COUNT(*) FROM fee_types) AS fee_types_rows,
       (SELECT COUNT(*) FROM billing) AS billing_rows,
       (SELECT COUNT(*) FROM billing_items) AS billing_items_rows,
       (SELECT COUNT(*) FROM payment_allocations) AS payment_allocations_rows;
