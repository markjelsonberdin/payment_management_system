-- FS-T6 Migration B (fee-setup-v2-catalog): MIGRATION.
-- DEV ONLY. Target: local Payment DB `pms_payment_db` on localhost.
-- Written for MariaDB 10.4 (tested on 10.4.32, utf8mb4_general_ci, no uca1400).
-- NEEDS AN 11.8 TEST BEFORE PRODUCTION. Production and HostForge are NOT authorized (G0: NO-GO). No USE statement.
--
-- Additive only (FS-T1 Rev 4, section 6.3). Creates the Fee Catalogue and Fee Schedule Versions
-- module tables (FS-06) and adds three columns, one CHECK, one key, and one FK to `fees`
-- (reused as the Fee Breakdown master, so billing_items.fee_id and One-Time history keep working).
-- Legacy rows keep fee_catalog_group_id = NULL and are not changed (OD-1: keep and freeze).
-- MariaDB DDL commits implicitly: a failure halfway is recovered with the rollback script
-- (fee-setup-v2-catalog-rollback.sql) or the pre-migration backup, never by assuming a transaction.
--
-- Rev 4 rules applied here:
--   * every CHECK that requires a value tests IS NOT NULL (a CHECK that evaluates to NULL passes);
--   * applicability has NO default (FS-07): NULL = not chosen yet; Active/Superseded need both chosen;
--   * excluded_from_enrollment_priority on the group (FS-09 rule 10);
--   * row_version only on fee_group_versions;
--   * money is DECIMAL(10,2), > 0 (FS-04); the service never uses float (review fix #3).
--
-- Order: back up the DB -> run preflight -> run this file -> run validation.

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() <> 'pms_payment_db' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 migration refused: target database must be pms_payment_db.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T6 migration refused: connection is not from localhost.';
    END IF;
END //
DELIMITER ;

-- Fee Group (stable identity). Category is a fixed two-value ENUM (J1: no category CRUD).
-- Accounting Admin creates, renames, archives, and restores groups (FS-01).
CREATE TABLE fee_catalog_groups (
    fee_catalog_group_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_code   ENUM('ACADEMIC','NON_ACADEMIC') NOT NULL,       -- fixed at creation
    group_code      VARCHAR(60) NOT NULL,                           -- system-generated, never changes
    group_name      VARCHAR(100) NOT NULL,                          -- renamable with a reason (FS-01)
    description     VARCHAR(500) NULL,
    allocation_priority SMALLINT UNSIGNED NULL,                     -- FS-05; NULL until Accounting gives the order
    excluded_from_enrollment_priority TINYINT(1) NOT NULL DEFAULT 0, -- FS-09 rule 10 (Tuition = 1); API requires it explicitly
    status          ENUM('Active','Archived') NOT NULL DEFAULT 'Active',
    archived_at     DATETIME NULL,
    archived_by     INT UNSIGNED NULL,
    archive_reason  VARCHAR(500) NULL,
    created_by      INT UNSIGNED NOT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    -- The name counts only while Active, so restoring onto a duplicate active name fails in the DB
    -- (FS-01 rule 5, OD-8: system-wide, non-archived only). general_ci makes it case-insensitive.
    active_name_key VARCHAR(100) GENERATED ALWAYS AS (CASE WHEN status = 'Active' THEN group_name END) PERSISTENT,
    PRIMARY KEY (fee_catalog_group_id),
    UNIQUE KEY uq_fee_catalog_groups_code (group_code),
    UNIQUE KEY uq_fee_catalog_groups_active_name (active_name_key),
    CONSTRAINT chk_fee_catalog_groups_archive CHECK (
        (status = 'Active' AND archived_at IS NULL AND archived_by IS NULL AND archive_reason IS NULL)
        OR (status = 'Archived' AND archived_at IS NOT NULL AND archived_by IS NOT NULL
            AND archive_reason IS NOT NULL AND CHAR_LENGTH(TRIM(archive_reason)) > 0)),
    CONSTRAINT chk_fee_catalog_groups_name CHECK (CHAR_LENGTH(TRIM(group_name)) > 0),
    CONSTRAINT chk_fee_catalog_groups_code CHECK (CHAR_LENGTH(TRIM(group_code)) > 0),
    CONSTRAINT chk_fee_catalog_groups_flag CHECK (excluded_from_enrollment_priority IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- fees becomes the Fee Breakdown master. A PERSISTENT generated column rebuilds the table (copy
-- algorithm); the table is small. Legacy rows: fee_catalog_group_id NULL, so the new key and CHECK
-- do not apply to them (NULLs never collide in a UNIQUE key).
--   catalog_sort_order: FS-05 rule 4, breakdown order configured in the catalogue. It is the default
--   order of lines in a new Draft; each version keeps its own line order (fee_breakdown_lines.sort_order).
ALTER TABLE fees
    ADD COLUMN fee_catalog_group_id INT UNSIGNED NULL AFTER fee_type_id,
    ADD COLUMN catalog_sort_order SMALLINT UNSIGNED NULL AFTER fee_catalog_group_id,
    ADD COLUMN catalog_active_name_key VARCHAR(100) GENERATED ALWAYS AS (
        CASE WHEN fee_catalog_group_id IS NOT NULL AND identity_status = 'Active' THEN fee_name END) PERSISTENT,
    ADD UNIQUE KEY uq_fees_catalog_active_name (fee_catalog_group_id, catalog_active_name_key),
    ADD CONSTRAINT fk_fees_catalog_group FOREIGN KEY (fee_catalog_group_id)
        REFERENCES fee_catalog_groups (fee_catalog_group_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    -- A catalogue breakdown always has a lifecycle status (legacy rows may have NULL).
    ADD CONSTRAINT chk_fees_catalog_identity CHECK (fee_catalog_group_id IS NULL OR identity_status IS NOT NULL);

-- Fee Group Version: one schedule of one group for one term (FS-02).
-- Drafts in an Upcoming or Open term; activation in the Open term only (OR-15, service rule).
CREATE TABLE fee_group_versions (
    fee_group_version_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fee_catalog_group_id INT UNSIGNED NOT NULL,
    academic_term_id     INT UNSIGNED NOT NULL,
    version_no           INT UNSIGNED NOT NULL,                    -- increases per group, across terms
    status ENUM('Draft','Active','Superseded','Archived') NOT NULL DEFAULT 'Draft',
    category_code_snapshot ENUM('ACADEMIC','NON_ACADEMIC') NOT NULL,
    group_name_snapshot  VARCHAR(100) NULL,                        -- NULL while Draft; set at activation (OD-9)
    -- FS-07: no default. NULL = not chosen yet; 1 = All; 0 = the listed scope rows.
    applies_to_all_programs    TINYINT(1) NULL,
    applies_to_all_year_levels TINYINT(1) NULL,
    source_kind ENUM('NEW','DUPLICATE','COPY_SCHEDULE') NOT NULL DEFAULT 'NEW',
    source_version_id        BIGINT UNSIGNED NULL,
    superseded_by_version_id BIGINT UNSIGNED NULL,
    created_by   INT UNSIGNED NOT NULL,
    updated_by   INT UNSIGNED NULL,
    activated_at DATETIME NULL,
    activated_by INT UNSIGNED NULL,
    superseded_at DATETIME NULL,
    archived_at  DATETIME NULL,
    archived_by  INT UNSIGNED NULL,
    archive_reason VARCHAR(500) NULL,
    row_version  INT UNSIGNED NOT NULL DEFAULT 1,                  -- stale Draft edits get 409
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    active_group_key INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'Active' THEN fee_catalog_group_id END) PERSISTENT,
    draft_group_key  INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'Draft'  THEN fee_catalog_group_id END) PERSISTENT,
    PRIMARY KEY (fee_group_version_id),
    UNIQUE KEY uq_fgv_group_version_no (fee_catalog_group_id, version_no),
    UNIQUE KEY uq_fgv_one_active_per_term (active_group_key, academic_term_id),
    UNIQUE KEY uq_fgv_one_draft_per_term  (draft_group_key, academic_term_id),      -- OD-3
    KEY idx_fgv_term_status (academic_term_id, status),
    KEY idx_fgv_source (source_version_id),
    KEY idx_fgv_superseded_by (superseded_by_version_id),
    CONSTRAINT fk_fgv_group FOREIGN KEY (fee_catalog_group_id) REFERENCES fee_catalog_groups (fee_catalog_group_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_fgv_term  FOREIGN KEY (academic_term_id) REFERENCES academic_terms (academic_term_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_fgv_source FOREIGN KEY (source_version_id) REFERENCES fee_group_versions (fee_group_version_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_fgv_superseded_by FOREIGN KEY (superseded_by_version_id) REFERENCES fee_group_versions (fee_group_version_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_fgv_state CHECK (
           (status = 'Draft' AND activated_at IS NULL AND activated_by IS NULL AND superseded_at IS NULL AND archived_at IS NULL)
        OR (status = 'Active' AND activated_at IS NOT NULL AND activated_by IS NOT NULL AND superseded_at IS NULL
            AND archived_at IS NULL AND group_name_snapshot IS NOT NULL
            AND applies_to_all_programs IS NOT NULL AND applies_to_all_year_levels IS NOT NULL)
        OR (status = 'Superseded' AND activated_at IS NOT NULL AND superseded_at IS NOT NULL AND superseded_by_version_id IS NOT NULL
            AND group_name_snapshot IS NOT NULL
            AND applies_to_all_programs IS NOT NULL AND applies_to_all_year_levels IS NOT NULL)
        OR (status = 'Archived' AND archived_at IS NOT NULL AND archived_by IS NOT NULL
            AND archive_reason IS NOT NULL AND CHAR_LENGTH(TRIM(archive_reason)) > 0)),
    CONSTRAINT chk_fgv_applicability_flags CHECK (
        (applies_to_all_programs IS NULL OR applies_to_all_programs IN (0, 1))
        AND (applies_to_all_year_levels IS NULL OR applies_to_all_year_levels IN (0, 1))),
    CONSTRAINT chk_fgv_version_no CHECK (version_no >= 1),
    CONSTRAINT chk_fgv_source_pair CHECK (
        (source_kind = 'NEW' AND source_version_id IS NULL)
        OR (source_kind IN ('DUPLICATE', 'COPY_SCHEDULE') AND source_version_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Fee Breakdown line inside a version. One amount (J3), > 0 (FS-04), Standard or One-Time (J4).
-- A Draft's lines are replaced as a whole in one transaction (review fix #4), so sort_order can stay UNIQUE.
CREATE TABLE fee_breakdown_lines (
    fee_breakdown_line_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fee_group_version_id  BIGINT UNSIGNED NOT NULL,
    fee_id                INT UNSIGNED NOT NULL,                   -- breakdown master (fees)
    breakdown_name_snapshot VARCHAR(100) NULL,                     -- NULL while Draft; set at activation (OD-9)
    amount     DECIMAL(10,2) NOT NULL,
    behavior   ENUM('Standard','One-Time') NOT NULL DEFAULT 'Standard',
    sort_order SMALLINT UNSIGNED NOT NULL,                         -- order within the group (FS-05)
    inherits_programs    TINYINT(1) NOT NULL DEFAULT 1,            -- 1 = same as the group; 0 = narrowed (J2)
    inherits_year_levels TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (fee_breakdown_line_id),
    UNIQUE KEY uq_fee_breakdown_lines_fee (fee_group_version_id, fee_id),
    UNIQUE KEY uq_fee_breakdown_lines_order (fee_group_version_id, sort_order),
    KEY idx_fee_breakdown_lines_fee (fee_id),
    CONSTRAINT fk_fbl_version FOREIGN KEY (fee_group_version_id) REFERENCES fee_group_versions (fee_group_version_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_fbl_fee     FOREIGN KEY (fee_id) REFERENCES fees (fee_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_fbl_amount CHECK (amount > 0 AND amount <= 99999999.99),
    CONSTRAINT chk_fbl_sort_order CHECK (sort_order >= 1),
    CONSTRAINT chk_fbl_inherits CHECK (inherits_programs IN (0, 1) AND inherits_year_levels IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Scope values. Rows exist only when the matching "all"/"inherits" flag is 0 (service rule).
-- BINARY comparison: under utf8mb4_general_ci a plain "= UPPER(...)" is case-insensitive and would
-- accept lowercase codes (found by validation T40/T43, 2026-11-14).
-- Explicit flags avoid "blank means All" (FS-07). Values are program codes (UPPER, trimmed) or '1'..'4'.
CREATE TABLE fee_group_version_scopes (
    scope_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fee_group_version_id BIGINT UNSIGNED NOT NULL,
    dimension   ENUM('PROGRAM','YEAR_LEVEL') NOT NULL,
    scope_value VARCHAR(60) NOT NULL,
    PRIMARY KEY (scope_id),
    UNIQUE KEY uq_fgv_scope (fee_group_version_id, dimension, scope_value),
    CONSTRAINT fk_fgv_scope_version FOREIGN KEY (fee_group_version_id) REFERENCES fee_group_versions (fee_group_version_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_fgv_scope_value CHECK (
        CHAR_LENGTH(TRIM(scope_value)) > 0 AND BINARY scope_value = BINARY UPPER(TRIM(scope_value))
        AND (dimension <> 'YEAR_LEVEL' OR scope_value IN ('1', '2', '3', '4')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE fee_breakdown_line_scopes (
    scope_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    fee_breakdown_line_id BIGINT UNSIGNED NOT NULL,
    dimension   ENUM('PROGRAM','YEAR_LEVEL') NOT NULL,
    scope_value VARCHAR(60) NOT NULL,
    PRIMARY KEY (scope_id),
    UNIQUE KEY uq_fbl_scope (fee_breakdown_line_id, dimension, scope_value),
    CONSTRAINT fk_fbl_scope_line FOREIGN KEY (fee_breakdown_line_id) REFERENCES fee_breakdown_lines (fee_breakdown_line_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_fbl_scope_value CHECK (
        CHAR_LENGTH(TRIM(scope_value)) > 0 AND BINARY scope_value = BINARY UPPER(TRIM(scope_value))
        AND (dimension <> 'YEAR_LEVEL' OR scope_value IN ('1', '2', '3', '4')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Admin program code list (OD-2; OD-11: maintained by accounting_admin through fee.manage).
-- Same format as the Registrar provider: UPPER(TRIM(code)), non-empty, VARCHAR(60).
-- Archiving blocks new scope rows only; existing versions keep their values. No data is seeded.
CREATE TABLE fee_program_codes (
    program_code VARCHAR(60) NOT NULL,
    program_name VARCHAR(150) NOT NULL,
    status       ENUM('Active','Archived') NOT NULL DEFAULT 'Active',
    created_by   INT UNSIGNED NOT NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (program_code),
    CONSTRAINT chk_fee_program_codes_format CHECK (
        BINARY program_code = BINARY UPPER(TRIM(program_code)) AND CHAR_LENGTH(program_code) > 0 AND program_code NOT LIKE '% %'),
    CONSTRAINT chk_fee_program_codes_name CHECK (CHAR_LENGTH(TRIM(program_name)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SELECT 'FS-T6 migration B applied' AS result;
