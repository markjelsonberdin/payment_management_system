-- FS-T12 Migration C (billing-schedule-snapshot): VALIDATION.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- Part 1 checks structure (columns, generated keys, named constraints, FK rules, triggers, no float money columns).
-- Part 2 runs accept/reject tests inside ONE transaction and then ROLLS BACK, so no test row remains (the ledger is
-- append-only, so its test rows can only disappear through this rollback). Results are kept in a MEMORY temporary
-- table, which a ROLLBACK does not undo. Required-value CHECKs are tested with NULL as well as blank.
-- The script ends with SQLSTATE 45000 if any check fails, so the client exits non-zero.
-- Note: InnoDB AUTO_INCREMENT counters advance during Part 2 even though the rows are rolled back.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 validation refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 validation refused: connection is not from localhost.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS fs_t12_results;
CREATE TEMPORARY TABLE fs_t12_results (
    test_no   VARCHAR(8)   NOT NULL,
    test_name VARCHAR(200) NOT NULL,
    expected  VARCHAR(40)  NOT NULL,
    actual    VARCHAR(200) NOT NULL
) ENGINE=MEMORY;

-- ---------------------------------------------------------------- Part 1: structure
INSERT INTO fs_t12_results
SELECT 'S1', 'billing: academic_term_id + generated assessment_term_key', '2/1',
       CONCAT(COUNT(*), '/', COALESCE(SUM(column_name = 'assessment_term_key' AND extra LIKE '%GENERATED%'), 0))
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'billing' AND column_name IN ('academic_term_id', 'assessment_term_key');

INSERT INTO fs_t12_results
SELECT 'S2', 'billing_items: 12 new columns, term_breakdown_key generated', '12/1',
       CONCAT(COUNT(*), '/', COALESCE(SUM(column_name = 'term_breakdown_key' AND extra LIKE '%GENERATED%'), 0))
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'billing_items'
  AND column_name IN ('fee_group_version_id', 'fee_breakdown_line_id', 'billing_student_id', 'billing_academic_term_id',
                      'category_code_snapshot', 'fee_catalog_group_id_snapshot', 'group_name_snapshot', 'behavior_snapshot',
                      'allocation_priority_snapshot', 'line_order_snapshot', 'excluded_from_enrollment_priority_snapshot',
                      'term_breakdown_key');

INSERT INTO fs_t12_results
SELECT 'S3', 'all 17 named constraints exist (PK, UNIQUE, FK, CHECK)', '17', CAST(COUNT(*) AS CHAR)
FROM information_schema.table_constraints
WHERE constraint_schema = DATABASE()
  AND (table_name, constraint_name) IN (
      ('billing', 'uq_billing_one_assessment_per_term'), ('billing', 'uq_billing_term_ref'),
      ('billing_items', 'uq_billing_items_student_term_breakdown'), ('billing_items', 'uq_billing_items_ledger_ref'),
      ('billing_items', 'chk_billing_items_schedule_snapshot'), ('billing_items', 'fk_billing_items_billing'),
      ('billing_items', 'fk_billing_items_billing_term'),
      ('one_time_fee_ledger', 'PRIMARY'), ('one_time_fee_ledger', 'uq_otfl_one_charge'), ('one_time_fee_ledger', 'uq_otfl_item_entry'),
      ('one_time_fee_ledger', 'uq_otfl_reverses'), ('one_time_fee_ledger', 'uq_otfl_entry_ref'),
      ('one_time_fee_ledger', 'fk_otfl_student'), ('one_time_fee_ledger', 'fk_otfl_item'), ('one_time_fee_ledger', 'fk_otfl_reverses'),
      ('one_time_fee_ledger', 'chk_otfl_shape'), ('one_time_fee_ledger', 'chk_otfl_correlation'));

INSERT INTO fs_t12_results
SELECT 'S4', 'the CASCADE FK billing_items_ibfk_1 is gone', '0', CAST(COUNT(*) AS CHAR)
FROM information_schema.referential_constraints
WHERE constraint_schema = DATABASE() AND table_name = 'billing_items' AND constraint_name = 'billing_items_ibfk_1';

INSERT INTO fs_t12_results
SELECT 'S5', 'all 5 new FKs are ON DELETE RESTRICT ON UPDATE RESTRICT', '5', CAST(COUNT(*) AS CHAR)
FROM information_schema.referential_constraints
WHERE constraint_schema = DATABASE()
  AND constraint_name IN ('fk_billing_items_billing', 'fk_billing_items_billing_term', 'fk_otfl_student', 'fk_otfl_item', 'fk_otfl_reverses')
  AND delete_rule = 'RESTRICT' AND update_rule = 'RESTRICT';

INSERT INTO fs_t12_results
SELECT 'S6', 'no FK from billing_items to billing cascades any more', '0', CAST(COUNT(*) AS CHAR)
FROM information_schema.referential_constraints
WHERE constraint_schema = DATABASE() AND table_name = 'billing_items' AND referenced_table_name = 'billing' AND delete_rule <> 'RESTRICT';

INSERT INTO fs_t12_results
SELECT 'S7', 'four migration C triggers exist', '4', CAST(COUNT(*) AS CHAR)
FROM information_schema.triggers
WHERE trigger_schema = DATABASE()
  AND trigger_name IN ('trg_billing_items_snapshot_immutable', 'trg_otfl_before_insert', 'trg_otfl_no_update', 'trg_otfl_no_delete');

INSERT INTO fs_t12_results
SELECT 'S8', 'one_time_fee_ledger is InnoDB, utf8mb4_unicode_ci', '1', CAST(COUNT(*) AS CHAR)
FROM information_schema.tables
WHERE table_schema = DATABASE() AND table_name = 'one_time_fee_ledger' AND engine = 'InnoDB' AND table_collation = 'utf8mb4_unicode_ci';

INSERT INTO fs_t12_results
SELECT 'S9', 'no FLOAT/DOUBLE column in billing, billing_items, ledger; amount is DECIMAL(10,2)', '0/1',
       CONCAT((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                 AND table_name IN ('billing', 'billing_items', 'one_time_fee_ledger') AND data_type IN ('float', 'double', 'real')),
              '/',
              (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                 AND table_name = 'billing_items' AND column_name = 'amount' AND column_type = 'decimal(10,2)'));

INSERT INTO fs_t12_results
SELECT 'S10', 'CHECK clauses use IS NOT NULL (snapshot, REVERSAL reason) and keep legacy versions out', '3', CAST(
       (SELECT COUNT(*) FROM information_schema.check_constraints WHERE constraint_schema = DATABASE()
          AND constraint_name = 'chk_billing_items_schedule_snapshot' AND check_clause LIKE '%`behavior_snapshot` is not null%')
     + (SELECT COUNT(*) FROM information_schema.check_constraints WHERE constraint_schema = DATABASE()
          AND constraint_name = 'chk_billing_items_schedule_snapshot' AND check_clause LIKE '%`fee_version_id` is null%')
     + (SELECT COUNT(*) FROM information_schema.check_constraints WHERE constraint_schema = DATABASE()
          AND constraint_name = 'chk_otfl_shape' AND check_clause LIKE '%`reason` is not null%') AS CHAR);

-- Footprint before Part 2 (compared in S11).
SELECT COUNT(*) INTO @fs_t12_billing_before FROM billing;
SELECT COUNT(*) INTO @fs_t12_items_before FROM billing_items;
SELECT COUNT(*) INTO @fs_t12_ledger_before FROM one_time_fee_ledger;
SELECT COUNT(*) INTO @fs_t12_students_before FROM students;
SELECT COUNT(*) INTO @fs_t12_fees_before FROM fees;

-- ---------------------------------------------------------------- Part 2: behaviour (rolled back)
START TRANSACTION;

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_err TINYINT DEFAULT 0;
    DECLARE v_s1 INT UNSIGNED;
    DECLARE v_s2 INT UNSIGNED;
    DECLARE v_g INT UNSIGNED;
    DECLARE v_fs INT UNSIGNED;      -- Standard breakdown
    DECLARE v_fo INT UNSIGNED;      -- One-Time breakdown
    DECLARE v_b1 INT UNSIGNED;      -- Assessment, student 1, term 1
    DECLARE v_badj INT UNSIGNED;    -- Adjustment, student 1, term 1
    DECLARE v_b2 INT UNSIGNED;      -- Assessment, student 1, term 2
    DECLARE v_b3 INT UNSIGNED;      -- Assessment, student 2, term 1
    DECLARE v_bl INT UNSIGNED;      -- legacy billing (no term)
    DECLARE v_i1 INT UNSIGNED;      -- Standard schedule item on b1
    DECLARE v_io1 INT UNSIGNED;     -- One-Time schedule item on b1
    DECLARE v_io2 INT UNSIGNED;     -- One-Time schedule item on b2 (same student and breakdown, later term)
    DECLARE v_io3 INT UNSIGNED;     -- One-Time schedule item on b3 (student 2)
    DECLARE v_il INT UNSIGNED;      -- legacy item
    DECLARE v_c1 BIGINT UNSIGNED;
    DECLARE v_c3 BIGINT UNSIGNED;
    DECLARE v_self BIGINT UNSIGNED;
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION SET v_err = 1;
    -- Strict mode reports a bad ENUM value as error 1265 with SQLSTATE 01000 (warning class).
    DECLARE CONTINUE HANDLER FOR SQLWARNING SET v_err = 1;

    -- Setup: two students, one catalogue group with a Standard and a One-Time breakdown. Term, version and line ids
    -- are plain numbers: migration C has no FK to the Fee Catalogue or AY & Term tables (FS-06).
    INSERT INTO students (user_id, student_number, full_name, course, year_level) VALUES (990121, 'FS-T12-VAL-1', 'FS-T12 validation student 1', 'BSIT', '1');
    SET v_s1 = LAST_INSERT_ID();
    INSERT INTO students (user_id, student_number, full_name, course, year_level) VALUES (990122, 'FS-T12-VAL-2', 'FS-T12 validation student 2', 'BSIT', '1');
    SET v_s2 = LAST_INSERT_ID();
    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, created_by) VALUES ('NON_ACADEMIC', 'FS-T12-VAL', 'FS-T12 Validation Misc', 1);
    SET v_g = LAST_INSERT_ID();
    INSERT INTO fees (fee_code, fee_name, default_amount, identity_status, fee_catalog_group_id) VALUES ('FS-T12-VAL-S', 'FS-T12 Validation Lab', 0.00, 'Active', v_g);
    SET v_fs = LAST_INSERT_ID();
    INSERT INTO fees (fee_code, fee_name, default_amount, identity_status, fee_catalog_group_id) VALUES ('FS-T12-VAL-O', 'FS-T12 Validation ID', 0.00, 'Active', v_g);
    SET v_fo = LAST_INSERT_ID();
    INSERT INTO fs_t12_results VALUES ('T00', 'setup: students, group, two breakdowns', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Item 4: one assessment billing per student-term
    INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (v_s1, 'Assessment', '2190-2191', '1st', 990001);
    SET v_b1 = LAST_INSERT_ID();
    INSERT INTO fs_t12_results VALUES ('T01', 'assessment billing for a student-term', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (v_s1, 'Assessment', '2190-2191', '1st', 990001);
    INSERT INTO fs_t12_results VALUES ('T02', 'second Assessment billing, same student-term (item 4)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (v_s1, 'Enrollment', '2190-2191', '1st', 990001);
    INSERT INTO fs_t12_results VALUES ('T03', 'Enrollment billing, same student-term (counts as assessment)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (v_s1, 'Adjustment', '2190-2191', '1st', 990001);
    SET v_badj = LAST_INSERT_ID();
    INSERT INTO fs_t12_results VALUES ('T04', 'Adjustment billing, same student-term', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (v_s1, 'Assessment', '2190-2191', '2nd', 990002);
    SET v_b2 = LAST_INSERT_ID();
    INSERT INTO billing (student_id, billing_type, academic_year, semester, academic_term_id) VALUES (v_s2, 'Assessment', '2190-2191', '1st', 990001);
    SET v_b3 = LAST_INSERT_ID();
    INSERT INTO fs_t12_results VALUES ('T05', 'assessment billing: same student other term; other student same term', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing (student_id, billing_type, academic_year, semester) VALUES (v_s1, 'Assessment', '2190-2191', '1st');
    SET v_bl = LAST_INSERT_ID();
    INSERT INTO billing (student_id, billing_type, academic_year, semester) VALUES (v_s1, 'Assessment', '2190-2191', '1st');
    INSERT INTO fs_t12_results VALUES ('T06', 'legacy billings without a term are not affected (two allowed, as before)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Item 1 and item 4: schedule items
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fs, 'FS-T12 Validation Lab', 'FS-T12 validation', 150.25, 150.25, 990101, 990201, v_s1, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'Standard', NULL, 1, 0);
    SET v_i1 = LAST_INSERT_ID();
    INSERT INTO fs_t12_results VALUES ('T07', 'schedule item with the full snapshot (allocation_priority may be NULL, FS-05 open)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fs, 'FS-T12 Validation Lab', 'FS-T12 validation', 160.00, 160.00, 990102, 990202, v_s1, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'Standard', 3, 1, 0);
    INSERT INTO fs_t12_results VALUES ('T08', 'same breakdown again on the same billing (other version, e.g. a replacement)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_badj, v_fs, 'FS-T12 Validation Lab', 'FS-T12 validation', 150.25, 150.25, 990101, 990201, v_s1, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'Standard', NULL, 1, 0);
    INSERT INTO fs_t12_results VALUES ('T09', 'same breakdown on a second billing (Adjustment) of the same student-term (review fix #1)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b2, v_fs, 'FS-T12 Validation Lab', 'FS-T12 validation', 150.25, 150.25, 990103, 990203, v_s1, 990002, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'Standard', NULL, 1, 0);
    INSERT INTO fs_t12_results VALUES ('T10', 'same Standard breakdown in another term', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, 990204, v_s2, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'One-Time', NULL, 2, 0);
    INSERT INTO fs_t12_results VALUES ('T11', 'item copy of the student differs from its billing (composite FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, 990204, v_s1, 990002, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'One-Time', NULL, 2, 0);
    INSERT INTO fs_t12_results VALUES ('T12', 'item copy of the term differs from its billing (composite FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, 990204, v_s1, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', NULL, NULL, 2, 0);
    INSERT INTO fs_t12_results VALUES ('T13', 'schedule item with NULL behaviour snapshot', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, 990204, v_s1, 990001, 'NON_ACADEMIC', v_g, NULL, 'One-Time', NULL, 2, 0);
    INSERT INTO fs_t12_results VALUES ('T14', 'schedule item with NULL group name snapshot', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, 990204, v_s1, 990001, 'NON_ACADEMIC', v_g, '   ', 'One-Time', NULL, 2, 0);
    INSERT INTO fs_t12_results VALUES ('T15', 'schedule item with blank group name snapshot', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, 990204, v_s1, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'One-Time', NULL, 2, NULL);
    INSERT INTO fs_t12_results VALUES ('T16', 'schedule item with NULL excluded_from_enrollment_priority snapshot', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, 990204, v_s1, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'One-Time', NULL, 2, 2);
    INSERT INTO fs_t12_results VALUES ('T17', 'excluded_from_enrollment_priority snapshot = 2', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, 990204, v_s1, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'One-Time', NULL, NULL, 0);
    INSERT INTO fs_t12_results VALUES ('T18', 'schedule item with NULL line order snapshot', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 0.00, 0.00, 990101, 990204, v_s1, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'One-Time', NULL, 2, 0);
    INSERT INTO fs_t12_results VALUES ('T19', 'schedule item with amount 0', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, NULL, v_s1, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'One-Time', NULL, 2, 0);
    INSERT INTO fs_t12_results VALUES ('T20', 'snapshot values without a breakdown line id (half schedule item)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, behavior_snapshot)
    VALUES (v_bl, v_fs, 'FS-T12 legacy', 'Assessment', 10.00, 10.00, 'Standard');
    INSERT INTO fs_t12_results VALUES ('T21', 'legacy item with a stray snapshot value', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount) VALUES (v_bl, v_fs, 'FS-T12 legacy', 'Assessment', 10.00, 10.00);
    SET v_il = LAST_INSERT_ID();
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount) VALUES (v_bl, v_fs, 'FS-T12 legacy', 'Assessment', 10.00, 10.00);
    INSERT INTO fs_t12_results VALUES ('T22', 'legacy items are not affected (same fee twice on a legacy billing, as before)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Item 2 and item 5: One-Time ledger
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b1, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, 990204, v_s1, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'One-Time', NULL, 2, 0);
    SET v_io1 = LAST_INSERT_ID();
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b2, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990103, 990205, v_s1, 990002, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'One-Time', NULL, 2, 0);
    SET v_io2 = LAST_INSERT_ID();
    INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, remaining_amount, fee_group_version_id, fee_breakdown_line_id,
        billing_student_id, billing_academic_term_id, category_code_snapshot, fee_catalog_group_id_snapshot, group_name_snapshot, behavior_snapshot,
        allocation_priority_snapshot, line_order_snapshot, excluded_from_enrollment_priority_snapshot)
    VALUES (v_b3, v_fo, 'FS-T12 Validation ID', 'FS-T12 validation', 75.00, 75.00, 990101, 990204, v_s2, 990001, 'NON_ACADEMIC', v_g, 'FS-T12 Validation Misc', 'One-Time', NULL, 2, 0);
    SET v_io3 = LAST_INSERT_ID();
    INSERT INTO fs_t12_results VALUES ('T23', 'One-Time schedule items (setup for the ledger tests)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'CHARGE', v_io1, 1, 1, UUID());
    SET v_c1 = LAST_INSERT_ID();
    INSERT INTO fs_t12_results VALUES ('T24', 'first One-Time CHARGE for a student and breakdown', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'CHARGE', v_io2, 1, 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T25', 'second CHARGE, same student and breakdown, later term (item 2)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'CHARGE', v_io2, 2, 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T26', 'CHARGE with charge_no 2 (re-charge is not open, FS-03 / ISS-15)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'CHARGE', v_io1, 1, 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T27', 'second CHARGE row for the same item', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s1, v_fs, 'CHARGE', v_i1, 1, 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T28', 'CHARGE for a Standard item', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s1, v_fs, 'CHARGE', v_il, 1, 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T29', 'CHARGE for a legacy item', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s2, v_fo, 'CHARGE', v_io1, 1, 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T30', 'CHARGE naming another student than the item''s', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, reason, actor_user_id, correlation_id)
    VALUES (v_s2, v_fo, 'CHARGE', v_io3, 1, 'a reason on a charge', 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T31', 'CHARGE carrying a reason (only REVERSAL has one)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, reverses_entry_id, reason, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'REVERSAL', v_io1, v_c1, NULL, 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T32', 'REVERSAL with a NULL reason (item 5)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, reverses_entry_id, reason, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'REVERSAL', v_io1, v_c1, '   ', 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T33', 'REVERSAL with a blank reason (item 5)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, reverses_entry_id, reason, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'REVERSAL', v_io1, NULL, 'no target', 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T34', 'REVERSAL without the charge it reverses', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, reverses_entry_id, reason, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'REVERSAL', v_io1, v_c1, 'FS-T12 validation reversal', 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T35', 'REVERSAL with a reason, pointing at the CHARGE', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, reverses_entry_id, reason, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'REVERSAL', v_io1, v_c1, 'second reversal', 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T36', 'second REVERSAL of the same charge', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s1, v_fo, 'CHARGE', v_io2, 1, 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T37', 'reversed One-Time charged again while FS-03 is open', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, charge_no, actor_user_id, correlation_id)
    VALUES (v_s2, v_fo, 'CHARGE', v_io3, 1, 1, UUID());
    SET v_c3 = LAST_INSERT_ID();
    SET v_self = v_c3 + 1000;
    INSERT INTO one_time_fee_ledger (ledger_entry_id, student_id, fee_id, entry_type, billing_item_id, reverses_entry_id, reason, actor_user_id, correlation_id)
    VALUES (v_self, v_s2, v_fo, 'REVERSAL', v_io3, v_self, 'points at itself', 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T38', 'REVERSAL that points at itself instead of a CHARGE', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO one_time_fee_ledger (student_id, fee_id, entry_type, billing_item_id, reverses_entry_id, reason, actor_user_id, correlation_id)
    VALUES (v_s2, v_fo, 'REVERSAL', v_io3, v_c1, 'other student''s charge', 1, UUID());
    INSERT INTO fs_t12_results VALUES ('T39', 'REVERSAL of another student''s charge', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE one_time_fee_ledger SET reason = 'edited' WHERE ledger_entry_id = v_c3;
    INSERT INTO fs_t12_results VALUES ('T40', 'UPDATE of a ledger row (append-only)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    DELETE FROM one_time_fee_ledger WHERE ledger_entry_id = v_c3;
    INSERT INTO fs_t12_results VALUES ('T41', 'DELETE of a ledger row (append-only)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Snapshot immutability
    UPDATE billing_items SET amount = 999.00 WHERE billing_item_id = v_i1;
    INSERT INTO fs_t12_results VALUES ('T42', 'change the amount of a schedule item', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE billing_items SET group_name_snapshot = 'Renamed group' WHERE billing_item_id = v_i1;
    INSERT INTO fs_t12_results VALUES ('T43', 'change a name snapshot of a schedule item', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE billing_items SET paid_amount = 50.25 WHERE billing_item_id = v_i1;
    INSERT INTO fs_t12_results VALUES ('T44', 'payment posting updates paid_amount of a schedule item', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fs_t12_results
    SELECT 'T45', 'after posting: remaining 100.00, status Partial (existing trigger still works)', '100.00/Partial',
           CONCAT(remaining_amount, '/', status) FROM billing_items WHERE billing_item_id = v_i1;

    UPDATE billing_items SET fee_breakdown_line_id = 990299 WHERE billing_item_id = v_il;
    INSERT INTO fs_t12_results VALUES ('T46', 'turn a legacy item into a schedule item', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Billing header and RESTRICT (item 3)
    UPDATE billing SET academic_term_id = 990003 WHERE billing_id = v_b1;
    INSERT INTO fs_t12_results VALUES ('T47', 'change the term of a billing that has schedule items', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE billing SET student_id = v_s2 WHERE billing_id = v_b2;
    INSERT INTO fs_t12_results VALUES ('T48', 'move a billing with schedule items to another student', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    DELETE FROM billing WHERE billing_id = v_b1;
    INSERT INTO fs_t12_results VALUES ('T49', 'DELETE FROM billing with schedule items (RESTRICT, item 3)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    DELETE FROM billing WHERE billing_id = v_bl;
    INSERT INTO fs_t12_results VALUES ('T50', 'DELETE FROM billing with legacy items (RESTRICT, item 3)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    DELETE FROM billing_items WHERE billing_item_id = v_io3;
    INSERT INTO fs_t12_results VALUES ('T51', 'DELETE of a billing item that the ledger points at', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fs_t12_results
    SELECT 'T52', 'items and ledger rows survived the refused deletes', '7/3',
           CONCAT((SELECT COUNT(*) FROM billing_items WHERE billing_id IN (v_b1, v_b2, v_b3, v_bl)), '/',
                  (SELECT COUNT(*) FROM one_time_fee_ledger WHERE student_id IN (v_s1, v_s2)));
END //
DELIMITER ;

ROLLBACK;

INSERT INTO fs_t12_results
SELECT 'S11', 'Part 2 left no row behind (billing, items, ledger, students, fees)', '0/0/0/0/0',
       CONCAT((SELECT COUNT(*) FROM billing) - @fs_t12_billing_before, '/',
              (SELECT COUNT(*) FROM billing_items) - @fs_t12_items_before, '/',
              (SELECT COUNT(*) FROM one_time_fee_ledger) - @fs_t12_ledger_before, '/',
              (SELECT COUNT(*) FROM students) - @fs_t12_students_before, '/',
              (SELECT COUNT(*) FROM fees) - @fs_t12_fees_before);

INSERT INTO fs_t12_results
SELECT 'S12', 'tests ran under the production session sql_mode', 'production',
       IF(@@SESSION.sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION',
          'production', @@SESSION.sql_mode);

SELECT test_no, test_name, expected, actual, IF(expected = actual, 'PASS', 'FAIL') AS result
FROM fs_t12_results
ORDER BY LEFT(test_no, 1) DESC, CAST(SUBSTRING(test_no, 2) AS UNSIGNED);

SELECT COUNT(*) AS total_checks, SUM(expected = actual) AS passed, SUM(expected <> actual) AS failed FROM fs_t12_results;

-- Existing financial rows after migration C: same formula as the preflight baseline; the values must be identical.
SELECT 'baseline after C' AS check_name,
       (SELECT COUNT(*) FROM billing) AS billing_rows,
       (SELECT COALESCE(SUM(CRC32(CONCAT_WS('|', billing_id, student_id, COALESCE(generated_by, '~'), billing_type, academic_year,
            semester, total_amount, discount_amount, remaining_balance, COALESCE(billing_status, '~')))), 0) FROM billing) AS billing_checksum,
       (SELECT COUNT(*) FROM billing_items) AS billing_items_rows,
       (SELECT COALESCE(SUM(CRC32(CONCAT_WS('|', billing_item_id, billing_id, fee_id, COALESCE(fee_version_id, '~'), fee_name,
            source_context, amount, paid_amount, remaining_amount, COALESCE(status, '~')))), 0) FROM billing_items) AS billing_items_checksum,
       (SELECT COUNT(*) FROM payment_allocations) AS payment_allocations_rows;

DELIMITER //
BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM fs_t12_results WHERE expected <> actual) > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 validation FAILED: see the result table above.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS fs_t12_results;
SELECT 'FS-T12 validation' AS check_name, 'PASS' AS result;
