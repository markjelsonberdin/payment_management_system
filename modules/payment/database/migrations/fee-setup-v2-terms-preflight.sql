-- FS-T3 Migration A (fee-setup-v2-terms): PREFLIGHT. READ ONLY.
-- DEV ONLY. Target: local Payment DB `pms_payment_db` on localhost.
-- Written for MariaDB 10.4 (tested on 10.4.32); must also pass on 11.8.8 before any production use.
-- Production and HostForge are NOT authorized (G0: NO-GO). No USE statement: select the DB on the connection.
-- Run with the mysql client (it understands DELIMITER). Any refusal raises SQLSTATE 45000 and stops the client.

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_existing INT DEFAULT 0;
    DECLARE v_outbox INT DEFAULT 0;
    DECLARE v_collation INT DEFAULT 0;

    -- 1. Target guard: only pms_payment_db, only from localhost.
    IF DATABASE() IS NULL OR DATABASE() <> 'pms_payment_db' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 preflight refused: target database must be pms_payment_db.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 preflight refused: connection is not from localhost.';
    END IF;

    -- 2. Server: MariaDB 10.4 or later (CHECK constraints enforced, PERSISTENT generated columns).
    IF VERSION() NOT LIKE '%MariaDB%'
       OR CAST(SUBSTRING_INDEX(VERSION(), '.', 1) AS UNSIGNED) * 100
          + CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(), '.', 2), '.', -1) AS UNSIGNED) < 1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 preflight refused: MariaDB 10.4 or later is required.';
    END IF;

    -- 3. Migration A tables must not exist yet.
    SELECT COUNT(*) INTO v_existing
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name IN ('academic_calendar_lock', 'academic_years', 'academic_terms', 'academic_term_status_history');
    IF v_existing <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 preflight refused: one or more academic term tables already exist.';
    END IF;

    -- 4. The audit outbox used by the term service must already exist (migration A does not create it).
    SELECT COUNT(*) INTO v_outbox
    FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'payment_audit_outbox';
    IF v_outbox <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 preflight refused: payment_audit_outbox is missing.';
    END IF;

    -- 5. Collation used by the fee tables must be available (no uca1400 on 10.4).
    SELECT COUNT(*) INTO v_collation
    FROM information_schema.collations WHERE collation_name = 'utf8mb4_general_ci';
    IF v_collation <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 preflight refused: utf8mb4_general_ci is not available.';
    END IF;
END //
DELIMITER ;

-- Report (all checks above passed if this is reached).
SELECT 'FS-T3 preflight' AS check_name, 'PASS' AS result, DATABASE() AS target_database,
       USER() AS session_user, VERSION() AS server_version, @@sql_mode AS sql_mode;

-- Baseline of legacy fee tables. Migration A must not change these (compare after apply).
SELECT 'legacy baseline' AS check_name,
       (SELECT COUNT(*) FROM fees) AS fees_rows,
       (SELECT COUNT(*) FROM fee_versions) AS fee_versions_rows,
       (SELECT COUNT(*) FROM fee_applicability) AS fee_applicability_rows,
       (SELECT COUNT(*) FROM fee_categories) AS fee_categories_rows,
       (SELECT COUNT(*) FROM fee_groups) AS fee_groups_rows,
       (SELECT COUNT(*) FROM fee_types) AS fee_types_rows,
       (SELECT COUNT(*) FROM billing) AS billing_rows,
       (SELECT COUNT(*) FROM billing_items) AS billing_items_rows,
       (SELECT COUNT(*) FROM payment_allocations) AS payment_allocations_rows,
       (SELECT COUNT(*) FROM payment_audit_outbox) AS payment_audit_outbox_rows;
