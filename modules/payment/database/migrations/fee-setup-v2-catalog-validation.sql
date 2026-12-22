-- FS-T6 Migration B (fee-setup-v2-catalog): VALIDATION.
-- DEV ONLY. Target: local Payment DB `pms_payment_db` on localhost. MariaDB 10.4+. No USE statement.
--
-- Part 1 checks structure (tables, engine, collation, columns, named constraints, FK rules, no rows).
-- Part 2 runs accept/reject tests inside ONE transaction and then ROLLS BACK, so no test row remains.
-- Every required-value CHECK is tested with NULL as well as blank (Rev 4, NULL-passes-CHECK).
-- Results are kept in a MEMORY temporary table, which a ROLLBACK does not undo.
-- The script ends with SQLSTATE 45000 if any check fails, so the mysql client exits non-zero.
-- Note: InnoDB AUTO_INCREMENT counters advance during Part 2 even though the rows are rolled back.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() <> 'pms_payment_db' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 validation refused: target database must be pms_payment_db.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 validation refused: connection is not from localhost.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS fs_t6_results;
CREATE TEMPORARY TABLE fs_t6_results (
    test_no   VARCHAR(8)   NOT NULL,
    test_name VARCHAR(200) NOT NULL,
    expected  VARCHAR(40)  NOT NULL,
    actual    VARCHAR(200) NOT NULL
) ENGINE=MEMORY;

-- ---------------------------------------------------------------- Part 1: structure
INSERT INTO fs_t6_results
SELECT 'S1', 'six tables, InnoDB, utf8mb4_general_ci', '6', CAST(COUNT(*) AS CHAR)
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN ('fee_catalog_groups', 'fee_group_versions', 'fee_breakdown_lines',
                     'fee_group_version_scopes', 'fee_breakdown_line_scopes', 'fee_program_codes')
  AND engine = 'InnoDB' AND table_collation = 'utf8mb4_general_ci';

INSERT INTO fs_t6_results
SELECT 'S2', 'fees has the three new columns; the name key is generated', '3/1',
       CONCAT(COUNT(*), '/', COALESCE(SUM(column_name = 'catalog_active_name_key' AND extra LIKE '%GENERATED%'), 0))
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'fees'
  AND column_name IN ('fee_catalog_group_id', 'catalog_sort_order', 'catalog_active_name_key');

INSERT INTO fs_t6_results
SELECT 'S3', 'all 36 named constraints exist (PK, UNIQUE, FK, CHECK)', '36', CAST(COUNT(*) AS CHAR)
FROM information_schema.table_constraints
WHERE constraint_schema = DATABASE()
  AND (table_name, constraint_name) IN (
      ('fee_catalog_groups', 'PRIMARY'), ('fee_catalog_groups', 'uq_fee_catalog_groups_code'),
      ('fee_catalog_groups', 'uq_fee_catalog_groups_active_name'), ('fee_catalog_groups', 'chk_fee_catalog_groups_archive'),
      ('fee_catalog_groups', 'chk_fee_catalog_groups_name'), ('fee_catalog_groups', 'chk_fee_catalog_groups_code'),
      ('fee_catalog_groups', 'chk_fee_catalog_groups_flag'),
      ('fees', 'uq_fees_catalog_active_name'), ('fees', 'fk_fees_catalog_group'), ('fees', 'chk_fees_catalog_identity'),
      ('fee_group_versions', 'PRIMARY'), ('fee_group_versions', 'uq_fgv_group_version_no'),
      ('fee_group_versions', 'uq_fgv_one_active_per_term'), ('fee_group_versions', 'uq_fgv_one_draft_per_term'),
      ('fee_group_versions', 'fk_fgv_group'), ('fee_group_versions', 'fk_fgv_term'), ('fee_group_versions', 'fk_fgv_source'),
      ('fee_group_versions', 'fk_fgv_superseded_by'), ('fee_group_versions', 'chk_fgv_state'),
      ('fee_group_versions', 'chk_fgv_applicability_flags'), ('fee_group_versions', 'chk_fgv_version_no'),
      ('fee_group_versions', 'chk_fgv_source_pair'),
      ('fee_breakdown_lines', 'PRIMARY'), ('fee_breakdown_lines', 'uq_fee_breakdown_lines_fee'),
      ('fee_breakdown_lines', 'uq_fee_breakdown_lines_order'), ('fee_breakdown_lines', 'fk_fbl_version'),
      ('fee_breakdown_lines', 'fk_fbl_fee'), ('fee_breakdown_lines', 'chk_fbl_amount'),
      ('fee_breakdown_lines', 'chk_fbl_sort_order'), ('fee_breakdown_lines', 'chk_fbl_inherits'),
      ('fee_group_version_scopes', 'uq_fgv_scope'), ('fee_group_version_scopes', 'chk_fgv_scope_value'),
      ('fee_breakdown_line_scopes', 'uq_fbl_scope'), ('fee_breakdown_line_scopes', 'chk_fbl_scope_value'),
      ('fee_program_codes', 'chk_fee_program_codes_format'), ('fee_program_codes', 'chk_fee_program_codes_name'));

INSERT INTO fs_t6_results
SELECT 'S4', 'all 8 new FKs are ON DELETE RESTRICT ON UPDATE RESTRICT', '8', CAST(COUNT(*) AS CHAR)
FROM information_schema.referential_constraints
WHERE constraint_schema = DATABASE()
  AND constraint_name IN ('fk_fees_catalog_group', 'fk_fgv_group', 'fk_fgv_term', 'fk_fgv_source', 'fk_fgv_superseded_by',
                          'fk_fbl_version', 'fk_fbl_fee', 'fk_fgv_scope_version')
  AND delete_rule = 'RESTRICT' AND update_rule = 'RESTRICT';

INSERT INTO fs_t6_results
SELECT 'S5', 'no applicability default (FS-07): both flags nullable, no default', '2', CAST(COUNT(*) AS CHAR)
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name = 'fee_group_versions'
  AND column_name IN ('applies_to_all_programs', 'applies_to_all_year_levels')
  AND is_nullable = 'YES' AND (column_default IS NULL OR column_default = 'NULL');

INSERT INTO fs_t6_results
SELECT 'S6', 'no row_version on fee_catalog_groups; row_version on fee_group_versions', '0/1',
       CONCAT(SUM(table_name = 'fee_catalog_groups'), '/', SUM(table_name = 'fee_group_versions'))
FROM information_schema.columns
WHERE table_schema = DATABASE() AND table_name IN ('fee_catalog_groups', 'fee_group_versions') AND column_name = 'row_version';

INSERT INTO fs_t6_results
SELECT 'S7', 'no migration B rows before tests; no fees row in the catalogue', '0',
       CAST((SELECT COUNT(*) FROM fee_catalog_groups) + (SELECT COUNT(*) FROM fee_group_versions)
          + (SELECT COUNT(*) FROM fee_breakdown_lines) + (SELECT COUNT(*) FROM fee_group_version_scopes)
          + (SELECT COUNT(*) FROM fee_breakdown_line_scopes) + (SELECT COUNT(*) FROM fee_program_codes)
          + (SELECT COUNT(*) FROM fees WHERE fee_catalog_group_id IS NOT NULL) AS CHAR);

-- ---------------------------------------------------------------- Part 2: behaviour (rolled back)
START TRANSACTION;

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_err TINYINT DEFAULT 0;
    DECLARE v_ay INT UNSIGNED;
    DECLARE v_term INT UNSIGNED;
    DECLARE v_g1 INT UNSIGNED;
    DECLARE v_g2 INT UNSIGNED;
    DECLARE v_f1 INT UNSIGNED;
    DECLARE v_f2 INT UNSIGNED;
    DECLARE v_v1 BIGINT UNSIGNED;
    DECLARE v_v2 BIGINT UNSIGNED;
    DECLARE v_l1 BIGINT UNSIGNED;
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION SET v_err = 1;
    -- Strict mode reports a bad ENUM value as error 1265 with SQLSTATE 01000 (warning class).
    DECLARE CONTINUE HANDLER FOR SQLWARNING SET v_err = 1;

    INSERT INTO academic_years (ay_code, start_date, end_date, created_by) VALUES ('2190-2191', '2190-06-01', '2191-05-31', 1);
    SET v_ay = LAST_INSERT_ID();
    INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, created_by)
    VALUES (v_ay, '1st', 'FS-T6 validation term', '2190-06-01', '2190-10-31', 1);
    SET v_term = LAST_INSERT_ID();
    INSERT INTO fs_t6_results VALUES ('T00', 'test AY and term (setup)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Groups
    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, created_by) VALUES ('NON_ACADEMIC', 'FS-T6-G1', 'Validation Misc', 1);
    SET v_g1 = LAST_INSERT_ID();
    INSERT INTO fs_t6_results VALUES ('T01', 'valid group', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, created_by) VALUES ('OTHER', 'FS-T6-GX', 'Bad category', 1);
    INSERT INTO fs_t6_results VALUES ('T02', 'category outside the two fixed values', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, created_by) VALUES ('ACADEMIC', 'FS-T6-G2', 'validation MISC', 1);
    INSERT INTO fs_t6_results VALUES ('T03', 'duplicate active group name, other case (OD-8)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, status, archived_at, archived_by, archive_reason, created_by)
    VALUES ('ACADEMIC', 'FS-T6-G3', 'Archived NULL reason', 'Archived', NOW(), 1, NULL, 1);
    INSERT INTO fs_t6_results VALUES ('T04', 'Archived group with NULL reason', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, status, archived_at, archived_by, archive_reason, created_by)
    VALUES ('ACADEMIC', 'FS-T6-G3', 'Archived blank reason', 'Archived', NOW(), 1, '   ', 1);
    INSERT INTO fs_t6_results VALUES ('T05', 'Archived group with blank reason', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, status, archived_at, archived_by, archive_reason, created_by)
    VALUES ('ACADEMIC', 'FS-T6-G3', 'Archived no actor', 'Archived', NOW(), NULL, 'reason', 1);
    INSERT INTO fs_t6_results VALUES ('T06', 'Archived group with NULL archived_by', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, status, archived_at, archived_by, archive_reason, created_by)
    VALUES ('ACADEMIC', 'FS-T6-G4', 'Validation Misc', 'Archived', NOW(), 1, 'validation test', 1);
    SET v_g2 = LAST_INSERT_ID();
    INSERT INTO fs_t6_results VALUES ('T07', 'Archived group may share an active name', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE fee_catalog_groups SET status = 'Active', archived_at = NULL, archived_by = NULL, archive_reason = NULL WHERE fee_catalog_group_id = v_g2;
    INSERT INTO fs_t6_results VALUES ('T08', 'restore onto an active duplicate name (FS-01 rule 5)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, excluded_from_enrollment_priority, created_by)
    VALUES ('ACADEMIC', 'FS-T6-G5', 'Bad flag', 2, 1);
    INSERT INTO fs_t6_results VALUES ('T09', 'excluded_from_enrollment_priority = 2', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_catalog_groups (category_code, group_code, group_name, created_by) VALUES ('ACADEMIC', 'FS-T6-G6', '   ', 1);
    INSERT INTO fs_t6_results VALUES ('T10', 'blank group name', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Breakdowns (fees rows in the catalogue)
    INSERT INTO fees (fee_code, fee_name, default_amount, identity_status, fee_catalog_group_id) VALUES ('FS-T6-B1', 'Validation RFID', 0.00, 'Active', v_g1);
    SET v_f1 = LAST_INSERT_ID();
    INSERT INTO fs_t6_results VALUES ('T11', 'valid breakdown in a group', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fees (fee_code, fee_name, default_amount, identity_status, fee_catalog_group_id) VALUES ('FS-T6-B2', 'validation rfid', 0.00, 'Active', v_g1);
    INSERT INTO fs_t6_results VALUES ('T12', 'duplicate active breakdown name in one group', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fees (fee_code, fee_name, default_amount, identity_status, fee_catalog_group_id) VALUES ('FS-T6-B3', 'Validation Lab', 0.00, NULL, v_g1);
    INSERT INTO fs_t6_results VALUES ('T13', 'catalogue breakdown with NULL identity_status', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fees (fee_code, fee_name, default_amount, identity_status, fee_catalog_group_id) VALUES ('FS-T6-B4', 'Validation SSC', 0.00, 'Active', v_g1);
    SET v_f2 = LAST_INSERT_ID();
    INSERT INTO fs_t6_results VALUES ('T14', 'second breakdown', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fees (fee_code, fee_name, default_amount, identity_status, fee_catalog_group_id) VALUES ('FS-T6-B5', 'Missing group', 0.00, 'Active', v_g1 + 1000000);
    INSERT INTO fs_t6_results VALUES ('T15', 'breakdown in a missing group (FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Versions
    INSERT INTO fee_group_versions (fee_catalog_group_id, academic_term_id, version_no, category_code_snapshot, created_by)
    VALUES (v_g1, v_term, 1, 'NON_ACADEMIC', 1);
    SET v_v1 = LAST_INSERT_ID();
    INSERT INTO fs_t6_results VALUES ('T16', 'Draft with applicability not chosen yet (NULL)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_group_versions (fee_catalog_group_id, academic_term_id, version_no, category_code_snapshot, created_by)
    VALUES (v_g1, v_term, 2, 'NON_ACADEMIC', 1);
    INSERT INTO fs_t6_results VALUES ('T17', 'second Draft for one group and term (OD-3)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE fee_group_versions SET status = 'Active', activated_at = NOW(), activated_by = 1, group_name_snapshot = 'Validation Misc'
    WHERE fee_group_version_id = v_v1;
    INSERT INTO fs_t6_results VALUES ('T18', 'activate with applicability not chosen (FS-07)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE fee_group_versions SET status = 'Active', activated_at = NOW(), activated_by = 1, group_name_snapshot = NULL,
           applies_to_all_programs = 1, applies_to_all_year_levels = 1 WHERE fee_group_version_id = v_v1;
    INSERT INTO fs_t6_results VALUES ('T19', 'Active without the group name snapshot (OD-9)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE fee_group_versions SET status = 'Active', activated_at = NOW(), activated_by = NULL, group_name_snapshot = 'Validation Misc',
           applies_to_all_programs = 1, applies_to_all_year_levels = 1 WHERE fee_group_version_id = v_v1;
    INSERT INTO fs_t6_results VALUES ('T20', 'Active with NULL activated_by', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE fee_group_versions SET applies_to_all_programs = 2 WHERE fee_group_version_id = v_v1;
    INSERT INTO fs_t6_results VALUES ('T21', 'applicability flag = 2', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE fee_group_versions SET status = 'Active', activated_at = NOW(), activated_by = 1, group_name_snapshot = 'Validation Misc',
           applies_to_all_programs = 1, applies_to_all_year_levels = 0 WHERE fee_group_version_id = v_v1;
    INSERT INTO fs_t6_results VALUES ('T22', 'activate with both dimensions chosen', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_group_versions (fee_catalog_group_id, academic_term_id, version_no, status, category_code_snapshot, group_name_snapshot,
        applies_to_all_programs, applies_to_all_year_levels, activated_at, activated_by, created_by)
    VALUES (v_g1, v_term, 2, 'Active', 'NON_ACADEMIC', 'Validation Misc', 1, 1, NOW(), 1, 1);
    INSERT INTO fs_t6_results VALUES ('T23', 'second Active for one group and term', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_group_versions (fee_catalog_group_id, academic_term_id, version_no, source_kind, source_version_id, category_code_snapshot, created_by)
    VALUES (v_g1, v_term, 2, 'DUPLICATE', v_v1, 'NON_ACADEMIC', 1);
    SET v_v2 = LAST_INSERT_ID();
    INSERT INTO fs_t6_results VALUES ('T24', 'Draft beside the Active version (duplicate)', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_group_versions (fee_catalog_group_id, academic_term_id, version_no, source_kind, category_code_snapshot, created_by)
    VALUES (v_g1, v_term, 3, 'DUPLICATE', 'NON_ACADEMIC', 1);
    INSERT INTO fs_t6_results VALUES ('T25', 'DUPLICATE without a source version', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_group_versions (fee_catalog_group_id, academic_term_id, version_no, category_code_snapshot, created_by)
    VALUES (v_g1, v_term, 2, 'NON_ACADEMIC', 1);
    INSERT INTO fs_t6_results VALUES ('T26', 'duplicate version number in one group', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE fee_group_versions SET status = 'Superseded', superseded_at = NOW() WHERE fee_group_version_id = v_v1;
    INSERT INTO fs_t6_results VALUES ('T27', 'Superseded without superseded_by', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE fee_group_versions SET status = 'Archived', archived_at = NOW(), archived_by = 1, archive_reason = NULL WHERE fee_group_version_id = v_v2;
    INSERT INTO fs_t6_results VALUES ('T28', 'Archived version with NULL reason', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    UPDATE fee_group_versions SET status = 'Archived', archived_at = NOW(), archived_by = 1, archive_reason = '  ' WHERE fee_group_version_id = v_v2;
    INSERT INTO fs_t6_results VALUES ('T29', 'Archived version with blank reason', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_group_versions (fee_catalog_group_id, academic_term_id, version_no, category_code_snapshot, created_by)
    VALUES (v_g1, v_term + 1000000, 9, 'NON_ACADEMIC', 1);
    INSERT INTO fs_t6_results VALUES ('T30', 'version in a missing term (FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Lines
    INSERT INTO fee_breakdown_lines (fee_group_version_id, fee_id, amount, sort_order) VALUES (v_v2, v_f1, 0.00, 1);
    INSERT INTO fs_t6_results VALUES ('T31', 'line amount 0 (FS-04)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_breakdown_lines (fee_group_version_id, fee_id, amount, sort_order) VALUES (v_v2, v_f1, -5.00, 1);
    INSERT INTO fs_t6_results VALUES ('T32', 'negative line amount', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_breakdown_lines (fee_group_version_id, fee_id, amount, sort_order) VALUES (v_v2, v_f1, 150.00, 1);
    SET v_l1 = LAST_INSERT_ID();
    INSERT INTO fs_t6_results VALUES ('T33', 'valid line', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_breakdown_lines (fee_group_version_id, fee_id, amount, sort_order) VALUES (v_v2, v_f1, 99.00, 2);
    INSERT INTO fs_t6_results VALUES ('T34', 'same breakdown twice in one version', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_breakdown_lines (fee_group_version_id, fee_id, amount, sort_order) VALUES (v_v2, v_f2, 99.00, 1);
    INSERT INTO fs_t6_results VALUES ('T35', 'duplicate sort order in one version', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_breakdown_lines (fee_group_version_id, fee_id, amount, behavior, sort_order) VALUES (v_v2, v_f2, 99.00, 'Optional', 2);
    INSERT INTO fs_t6_results VALUES ('T36', 'behavior Optional (J4)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_breakdown_lines (fee_group_version_id, fee_id, amount, behavior, sort_order) VALUES (v_v2, v_f2, 99.00, 'One-Time', 2);
    INSERT INTO fs_t6_results VALUES ('T37', 'One-Time line', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_breakdown_lines (fee_group_version_id, fee_id, amount, sort_order) VALUES (v_v2, v_f2 + 1000000, 99.00, 3);
    INSERT INTO fs_t6_results VALUES ('T38', 'line for a missing breakdown (FK)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Scopes
    INSERT INTO fee_group_version_scopes (fee_group_version_id, dimension, scope_value) VALUES (v_v2, 'YEAR_LEVEL', '5');
    INSERT INTO fs_t6_results VALUES ('T39', 'year level outside 1-4', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_group_version_scopes (fee_group_version_id, dimension, scope_value) VALUES (v_v2, 'PROGRAM', 'bsit');
    INSERT INTO fs_t6_results VALUES ('T40', 'lowercase program code in a scope', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_group_version_scopes (fee_group_version_id, dimension, scope_value) VALUES (v_v2, 'PROGRAM', 'BSIT');
    INSERT INTO fs_t6_results VALUES ('T41', 'valid program scope', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_breakdown_line_scopes (fee_breakdown_line_id, dimension, scope_value) VALUES (v_l1, 'YEAR_LEVEL', '1');
    INSERT INTO fs_t6_results VALUES ('T42', 'valid line scope', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- Program codes
    INSERT INTO fee_program_codes (program_code, program_name, created_by) VALUES ('bsit', 'Lowercase', 1);
    INSERT INTO fs_t6_results VALUES ('T43', 'program code in lowercase', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_program_codes (program_code, program_name, created_by) VALUES (' BSIT', 'Leading space', 1);
    INSERT INTO fs_t6_results VALUES ('T44', 'program code with a leading space', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_program_codes (program_code, program_name, created_by) VALUES ('BS IT', 'Inner space', 1);
    INSERT INTO fs_t6_results VALUES ('T45', 'program code with an inner space', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    INSERT INTO fee_program_codes (program_code, program_name, created_by) VALUES ('FST6PROG', 'Validation program', 1);
    INSERT INTO fs_t6_results VALUES ('T46', 'valid program code', 'accept', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    -- RESTRICT: nothing in the catalogue or schedule can be deleted out from under history
    DELETE FROM fee_catalog_groups WHERE fee_catalog_group_id = v_g1;
    INSERT INTO fs_t6_results VALUES ('T47', 'delete a group that has versions (RESTRICT)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    DELETE FROM fees WHERE fee_id = v_f1;
    INSERT INTO fs_t6_results VALUES ('T48', 'delete a breakdown used by a line (RESTRICT)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    DELETE FROM fee_group_versions WHERE fee_group_version_id = v_v2;
    INSERT INTO fs_t6_results VALUES ('T49', 'delete a version that has lines (RESTRICT)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;

    DELETE FROM academic_terms WHERE academic_term_id = v_term;
    INSERT INTO fs_t6_results VALUES ('T50', 'delete a term that has versions (RESTRICT)', 'reject', IF(v_err, 'reject', 'accept')); SET v_err = 0;
END //
DELIMITER ;

ROLLBACK;

INSERT INTO fs_t6_results
SELECT 'S8', 'no migration B or term rows after rollback', '0',
       CAST((SELECT COUNT(*) FROM fee_catalog_groups) + (SELECT COUNT(*) FROM fee_group_versions)
          + (SELECT COUNT(*) FROM fee_breakdown_lines) + (SELECT COUNT(*) FROM fee_group_version_scopes)
          + (SELECT COUNT(*) FROM fee_breakdown_line_scopes) + (SELECT COUNT(*) FROM fee_program_codes)
          + (SELECT COUNT(*) FROM fees WHERE fee_catalog_group_id IS NOT NULL)
          + (SELECT COUNT(*) FROM academic_years WHERE ay_code = '2190-2191') AS CHAR);

INSERT INTO fs_t6_results
SELECT 'S9', 'tests ran under the production session sql_mode', 'production',
       IF(@@SESSION.sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION',
          'production', @@SESSION.sql_mode);

SELECT test_no, test_name, expected, actual, IF(expected = actual, 'PASS', 'FAIL') AS result
FROM fs_t6_results
ORDER BY LEFT(test_no, 1) DESC, CAST(SUBSTRING(test_no, 2) AS UNSIGNED);

SELECT COUNT(*) AS total_checks, SUM(expected = actual) AS passed, SUM(expected <> actual) AS failed FROM fs_t6_results;

-- Legacy state after migration B: compare with the preflight's "legacy baseline" row.
SELECT 'legacy after' AS check_name,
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

DELIMITER //
BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM fs_t6_results WHERE expected <> actual) > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 validation FAILED: see the result table above.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS fs_t6_results;
SELECT 'FS-T6 validation' AS check_name, 'PASS' AS result;
