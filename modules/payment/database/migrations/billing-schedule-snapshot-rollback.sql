-- FS-T12 Migration C (billing-schedule-snapshot): ROLLBACK.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. Production and HostForge are NOT authorized.
-- No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- Refuses (SQLSTATE 45000) once migration C holds financial data, because those are financial records and recovery
-- is then forward-only (FS-T1 section 12):
--   * any row in one_time_fee_ledger;
--   * any billing item with a breakdown line or any other migration C column set;
--   * any billing row with academic_term_id set.
-- Restores billing_items_ibfk_1 exactly as before: FOREIGN KEY (billing_id) REFERENCES billing (billing_id) ON DELETE CASCADE.
-- Legacy rows are not touched.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_count INT DEFAULT 0;
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 rollback refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 rollback refused: connection is not from localhost.';
    END IF;

    -- Migration C must be fully applied (a partial state needs the backup, not this script).
    SELECT (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'one_time_fee_ledger')
         + (SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()
              AND constraint_name IN ('fk_billing_items_billing', 'fk_billing_items_billing_term'))
         + (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'billing'
              AND column_name IN ('academic_term_id', 'assessment_term_key'))
         + (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()
              AND trigger_name IN ('trg_billing_items_snapshot_immutable', 'trg_otfl_before_insert', 'trg_otfl_no_update', 'trg_otfl_no_delete'))
      INTO v_count;
    IF v_count <> 9 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 rollback refused: migration C is not fully applied. Restore from the backup instead.';
    END IF;

    -- Financial data guard.
    SELECT COUNT(*) INTO v_count FROM one_time_fee_ledger;
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 rollback refused: one_time_fee_ledger has rows (financial records; forward-only).';
    END IF;
    SELECT COUNT(*) INTO v_count FROM billing_items
    WHERE fee_breakdown_line_id IS NOT NULL OR fee_group_version_id IS NOT NULL OR billing_student_id IS NOT NULL
       OR billing_academic_term_id IS NOT NULL OR category_code_snapshot IS NOT NULL OR fee_catalog_group_id_snapshot IS NOT NULL
       OR group_name_snapshot IS NOT NULL OR behavior_snapshot IS NOT NULL OR allocation_priority_snapshot IS NOT NULL
       OR line_order_snapshot IS NOT NULL OR excluded_from_enrollment_priority_snapshot IS NOT NULL;
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 rollback refused: billing items carry fee schedule snapshots (financial records; forward-only).';
    END IF;
    SELECT COUNT(*) INTO v_count FROM billing WHERE academic_term_id IS NOT NULL;
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 rollback refused: billing rows carry academic_term_id (financial records; forward-only).';
    END IF;
END //
DELIMITER ;

DROP TRIGGER trg_otfl_no_delete;
DROP TRIGGER trg_otfl_no_update;
DROP TRIGGER trg_otfl_before_insert;
DROP TRIGGER trg_billing_items_snapshot_immutable;
DROP TABLE one_time_fee_ledger;

-- Restore the original CASCADE FK in the same statement that drops the two new FKs.
ALTER TABLE billing_items
    DROP FOREIGN KEY fk_billing_items_billing_term,
    DROP FOREIGN KEY fk_billing_items_billing,
    ADD CONSTRAINT billing_items_ibfk_1 FOREIGN KEY (billing_id) REFERENCES billing (billing_id) ON DELETE CASCADE;

ALTER TABLE billing_items
    DROP CONSTRAINT chk_billing_items_schedule_snapshot,
    DROP INDEX uq_billing_items_student_term_breakdown,
    DROP INDEX uq_billing_items_ledger_ref,
    DROP INDEX idx_billing_items_billing_term_ref,
    DROP INDEX idx_billing_items_group_version,
    DROP INDEX idx_billing_items_breakdown_line,
    DROP COLUMN term_breakdown_key,
    DROP COLUMN excluded_from_enrollment_priority_snapshot,
    DROP COLUMN line_order_snapshot,
    DROP COLUMN allocation_priority_snapshot,
    DROP COLUMN behavior_snapshot,
    DROP COLUMN group_name_snapshot,
    DROP COLUMN fee_catalog_group_id_snapshot,
    DROP COLUMN category_code_snapshot,
    DROP COLUMN billing_academic_term_id,
    DROP COLUMN billing_student_id,
    DROP COLUMN fee_breakdown_line_id,
    DROP COLUMN fee_group_version_id;

ALTER TABLE billing
    DROP INDEX uq_billing_one_assessment_per_term,
    DROP INDEX uq_billing_term_ref,
    DROP INDEX idx_billing_academic_term,
    DROP COLUMN assessment_term_key,
    DROP COLUMN academic_term_id;

SELECT 'FS-T12 migration C' AS check_name, 'ROLLED BACK' AS result, DATABASE() AS target_database,
       (SELECT delete_rule FROM information_schema.referential_constraints
         WHERE constraint_schema = DATABASE() AND table_name = 'billing_items' AND constraint_name = 'billing_items_ibfk_1') AS billing_items_ibfk_1_delete_rule;
