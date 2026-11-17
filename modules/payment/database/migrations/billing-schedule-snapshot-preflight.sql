-- FS-T12 Migration C (billing-schedule-snapshot): PREFLIGHT. READ ONLY.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. Production and HostForge are NOT authorized.
-- Tested on MariaDB 10.4.32 (XAMPP) and 11.8.8 (innodb_snapshot_isolation ON, production sql_mode, +08:00).
-- No USE statement: select the database on the connection. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- Stops (SQLSTATE 45000, client exits non-zero) when:
--   * the target is not the local dev or a _test database, or the connection is not from localhost;
--   * MariaDB is older than 10.4, migrations A or B are missing, or migration C is already (partly) applied;
--   * billing / billing_items / students / fees do not have the expected key types, or billing_items_ibfk_1
--     is not the expected ON DELETE CASCADE foreign key on billing_items(billing_id);
--   * ANY existing row would violate a rule migration C enforces (owner item 6: no silent data fixes):
--       - item 3 (FK to RESTRICT): billing_items rows whose billing row is missing (orphans);
--       - items 2 and 5 (One-Time ledger, REVERSAL reason): rows in an existing one_time_fee_ledger;
--       - item 4 (one assessment billing per student-term): rows that already carry a term id.
--     Legacy rows (no term id, no breakdown line) are NOT covered by the new keys; they are reported for
--     information below and do not stop the preflight.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_count INT DEFAULT 0;

    -- 1. Target guard: only the local dev DB or a local _test DB.
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: connection is not from localhost.';
    END IF;

    -- 2. Server: MariaDB 10.4 or later (enforced CHECK, PERSISTENT generated columns, several triggers per event).
    IF VERSION() NOT LIKE '%MariaDB%'
       OR CAST(SUBSTRING_INDEX(VERSION(), '.', 1) AS UNSIGNED) * 100
          + CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(), '.', 2), '.', -1) AS UNSIGNED) < 1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: MariaDB 10.4 or later is required.';
    END IF;

    -- 3. Migrations A and B must be applied (the snapshot copies their values).
    SELECT COUNT(*) INTO v_count FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('academic_terms', 'fee_catalog_groups', 'fee_group_versions', 'fee_breakdown_lines');
    IF v_count <> 4 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: migration A or B is missing.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'fee_catalog_groups'
      AND column_name IN ('allocation_priority', 'excluded_from_enrollment_priority');
    IF v_count <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: fee_catalog_groups lacks allocation_priority or excluded_from_enrollment_priority.';
    END IF;

    -- 4. Migration C must not be applied yet, not even partly.
    SELECT COUNT(*) INTO v_count FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name = 'one_time_fee_ledger';
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: one_time_fee_ledger already exists.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND ((table_name = 'billing' AND column_name IN ('academic_term_id', 'assessment_term_key'))
        OR (table_name = 'billing_items' AND column_name IN ('fee_group_version_id', 'fee_breakdown_line_id', 'billing_student_id',
            'billing_academic_term_id', 'category_code_snapshot', 'fee_catalog_group_id_snapshot', 'group_name_snapshot',
            'behavior_snapshot', 'allocation_priority_snapshot', 'line_order_snapshot',
            'excluded_from_enrollment_priority_snapshot', 'term_breakdown_key')));
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: billing or billing_items already has migration C columns.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.triggers
    WHERE trigger_schema = DATABASE()
      AND trigger_name IN ('trg_billing_items_snapshot_immutable', 'trg_otfl_before_insert', 'trg_otfl_no_update', 'trg_otfl_no_delete');
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: a migration C trigger already exists.';
    END IF;

    -- 5. Key types the new keys and foreign keys depend on.
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
    WHERE table_schema = DATABASE() AND column_type = 'int(10) unsigned'
      AND ((table_name = 'billing' AND column_name IN ('billing_id', 'student_id'))
        OR (table_name = 'billing_items' AND column_name IN ('billing_item_id', 'billing_id', 'fee_id'))
        OR (table_name = 'students' AND column_name = 'student_id')
        OR (table_name = 'fees' AND column_name = 'fee_id'));
    IF v_count <> 7 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: billing, billing_items, students or fees key columns are not INT UNSIGNED.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'billing' AND column_name = 'billing_type'
      AND column_type = 'enum(''Enrollment'',''Assessment'',''Adjustment'')';
    IF v_count <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: billing.billing_type is not the expected ENUM.';
    END IF;

    -- 6. The FK being replaced must be exactly the one migration C expects (name, column, CASCADE).
    SELECT COUNT(*) INTO v_count
    FROM information_schema.referential_constraints rc
    JOIN information_schema.key_column_usage k
      ON k.constraint_schema = rc.constraint_schema AND k.constraint_name = rc.constraint_name AND k.table_name = rc.table_name
    WHERE rc.constraint_schema = DATABASE() AND rc.table_name = 'billing_items' AND rc.constraint_name = 'billing_items_ibfk_1'
      AND rc.referenced_table_name = 'billing' AND rc.delete_rule = 'CASCADE'
      AND k.column_name = 'billing_id' AND k.referenced_column_name = 'billing_id';
    IF v_count <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight refused: billing_items_ibfk_1 is not the expected ON DELETE CASCADE FK on billing_id.';
    END IF;

    -- 7. Item 3: orphan billing items (they would block the RESTRICT FK). Stop, never fix silently.
    SELECT COUNT(*) INTO v_count FROM billing_items bi LEFT JOIN billing b ON b.billing_id = bi.billing_id WHERE b.billing_id IS NULL;
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 preflight STOPPED: billing_items rows without a billing row exist. Report them; do not fix silently.';
    END IF;
END //
DELIMITER ;

-- Report: violations per owner item (all must be 0 to reach this point; items 2, 4, 5 are 0 by construction
-- because the ledger table and the term column do not exist yet).
SELECT 'FS-T12 preflight' AS check_name, 'PASS' AS result, DATABASE() AS target_database, VERSION() AS server_version,
       @@SESSION.sql_mode AS session_sql_mode, @@SESSION.time_zone AS session_time_zone;

SELECT 'violations (stop if > 0)' AS report,
       0 AS item2_ledger_duplicate_charges,
       (SELECT COUNT(*) FROM billing_items bi LEFT JOIN billing b ON b.billing_id = bi.billing_id WHERE b.billing_id IS NULL) AS item3_orphan_items,
       0 AS item4_duplicate_student_term,
       0 AS item5_reversal_without_reason;

-- Information only (legacy rows keep NULL term and NULL breakdown line, so the new keys do not apply to them).
SELECT 'legacy info (not covered by C)' AS report,
       (SELECT COUNT(*) FROM (SELECT student_id FROM billing WHERE billing_type IN ('Enrollment', 'Assessment')
            GROUP BY student_id, academic_year, semester HAVING COUNT(*) > 1) d) AS legacy_student_terms_with_2plus_assessment_billings,
       (SELECT COUNT(*) FROM (SELECT b.student_id FROM billing_items bi JOIN billing b ON b.billing_id = bi.billing_id
            GROUP BY b.student_id, b.academic_year, b.semester, bi.fee_id HAVING COUNT(*) > 1) d) AS legacy_student_term_fees_charged_2plus;

-- Baseline of existing financial rows, to compare with the validation's "after" row (must be identical).
SELECT 'baseline before C' AS check_name,
       (SELECT COUNT(*) FROM billing) AS billing_rows,
       (SELECT COALESCE(SUM(CRC32(CONCAT_WS('|', billing_id, student_id, COALESCE(generated_by, '~'), billing_type, academic_year,
            semester, total_amount, discount_amount, remaining_balance, COALESCE(billing_status, '~')))), 0) FROM billing) AS billing_checksum,
       (SELECT COUNT(*) FROM billing_items) AS billing_items_rows,
       (SELECT COALESCE(SUM(CRC32(CONCAT_WS('|', billing_item_id, billing_id, fee_id, COALESCE(fee_version_id, '~'), fee_name,
            source_context, amount, paid_amount, remaining_amount, COALESCE(status, '~')))), 0) FROM billing_items) AS billing_items_checksum,
       (SELECT COUNT(*) FROM payment_allocations) AS payment_allocations_rows;
