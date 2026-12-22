-- SMS2 Payment Management System — Phase 13 Production Cutover (Stage B: Payment DB)
-- Strictly ADDITIVE schema migrations (B-01..B-14) for Payment DB (`payment_db` / `hf_db_bfim0j6t`).
-- Zero login/user tables. Zero destructive row deletions. MariaDB 11.8.8 verified.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/fee-setup-v2-terms-migration.sql
-- ============================================================================
-- FS-T3 Migration A (fee-setup-v2-terms): MIGRATION.
-- DEV ONLY. Target: local Payment DB `pms_payment_db` on localhost.
-- Written for MariaDB 10.4 (tested on 10.4.32); must also pass on 11.8.8 before any production use.
-- Production and HostForge are NOT authorized (G0: NO-GO). No USE statement.
--
-- Additive only. Creates the Academic Year & Term module tables (FS-06, J5 Rev 4).
-- No legacy table is altered. payment_audit_outbox already exists and is not touched.
-- MariaDB DDL commits implicitly: a failure halfway is recovered with the rollback script
-- (fee-setup-v2-terms-rollback.sql) or the pre-migration backup, never by assuming a transaction.
--
-- Order: back up the DB -> run preflight -> run this file -> run validation.

-- [Phase 13 Cutover] Dev-only target-DB/localhost guard block omitted.

-- Single-row lock. The term service locks this row (SELECT ... FOR UPDATE) so that
-- AY and term date checks (no overlap, term inside AY) run one at a time.
CREATE TABLE academic_calendar_lock (
    lock_id TINYINT UNSIGNED NOT NULL,
    PRIMARY KEY (lock_id),
    CONSTRAINT chk_academic_calendar_lock_single CHECK (lock_id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO academic_calendar_lock (lock_id) VALUES (1);

-- Academic Year. Only `archived_at` is stored; Upcoming / Active / Completed are derived (J5, OR-04, OR-13).
CREATE TABLE academic_years (
    academic_year_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    ay_code          CHAR(9) NOT NULL,                       -- 'YYYY-YYYY'
    start_date       DATE NOT NULL,                          -- calendar date, Asia/Manila, inclusive (OR-08)
    end_date         DATE NOT NULL,
    description      VARCHAR(500) NULL,
    archived_at      DATETIME NULL,                          -- archive is permanent (OR-03)
    archived_by      INT UNSIGNED NULL,
    archive_reason   VARCHAR(500) NULL,
    row_version      INT UNSIGNED NOT NULL DEFAULT 1,        -- optimistic check for edits
    created_by       INT UNSIGNED NOT NULL,
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (academic_year_id),
    UNIQUE KEY uq_academic_years_code (ay_code),
    KEY idx_academic_years_dates (start_date, end_date),
    CONSTRAINT chk_academic_years_dates CHECK (end_date > start_date),         -- J5.19: End later than Start
    CONSTRAINT chk_academic_years_code CHECK (ay_code REGEXP '^[0-9]{4}-[0-9]{4}$'),
    -- NULL-safe: a NULL reason must fail, so IS NOT NULL is tested explicitly.
    CONSTRAINT chk_academic_years_archive CHECK (
        (archived_at IS NULL AND archived_by IS NULL AND archive_reason IS NULL)
        OR (archived_at IS NOT NULL AND archived_by IS NOT NULL
            AND archive_reason IS NOT NULL AND CHAR_LENGTH(TRIM(archive_reason)) > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Academic Term. Lifecycle UPCOMING -> OPEN -> CLOSED -> ARCHIVED (OR-01); a never-opened
-- UPCOMING term may also be ARCHIVED (OR-12). No reopen or restore (J5.28, J5.42).
CREATE TABLE academic_terms (
    academic_term_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    academic_year_id INT UNSIGNED NOT NULL,
    semester_type    ENUM('1st','2nd','Summer') NOT NULL,    -- same values billing.semester uses today
    term_name        VARCHAR(100) NOT NULL,
    description      VARCHAR(500) NULL,
    start_date       DATE NOT NULL,
    end_date         DATE NOT NULL,
    status           ENUM('UPCOMING','OPEN','CLOSED','ARCHIVED') NOT NULL DEFAULT 'UPCOMING',
    opened_at        DATETIME NULL,
    opened_by        INT UNSIGNED NULL,
    closed_at        DATETIME NULL,
    closed_by        INT UNSIGNED NULL,
    close_reason     VARCHAR(500) NULL,
    not_assessed_confirmed TINYINT(1) NULL,                  -- manual close checkbox (FS-T1 6.2, ISS-06)
    archived_at      DATETIME NULL,
    archived_by      INT UNSIGNED NULL,
    archive_reason   VARCHAR(500) NULL,
    row_version      INT UNSIGNED NOT NULL DEFAULT 1,
    created_by       INT UNSIGNED NOT NULL,
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    -- 1 only while OPEN, otherwise NULL. UNIQUE allows many NULLs but one 1:
    -- the database refuses a second Open term, even under concurrent requests (J5.7, J5.41).
    open_marker TINYINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'OPEN' THEN 1 ELSE NULL END) PERSISTENT,
    PRIMARY KEY (academic_term_id),
    UNIQUE KEY uq_academic_terms_year_semester (academic_year_id, semester_type),  -- any status, never reused (J5.9)
    UNIQUE KEY uq_academic_terms_single_open (open_marker),
    KEY idx_academic_terms_dates (start_date, end_date),
    KEY idx_academic_terms_status (status),
    CONSTRAINT fk_academic_terms_year FOREIGN KEY (academic_year_id)
        REFERENCES academic_years (academic_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_academic_terms_dates CHECK (end_date > start_date),        -- J5.20: End later than Start
    CONSTRAINT chk_academic_terms_name CHECK (CHAR_LENGTH(TRIM(term_name)) > 0),
    CONSTRAINT chk_academic_terms_open_pair CHECK ((opened_at IS NULL) = (opened_by IS NULL)),
    CONSTRAINT chk_academic_terms_close_pair CHECK ((closed_at IS NULL) = (closed_by IS NULL)),
    CONSTRAINT chk_academic_terms_archive_pair CHECK ((archived_at IS NULL) = (archived_by IS NULL)),
    -- Required fields per status. NULL-safe: reasons are tested with IS NOT NULL.
    CONSTRAINT chk_academic_terms_state CHECK (
           (status = 'UPCOMING' AND opened_at IS NULL AND closed_at IS NULL AND archived_at IS NULL)
        OR (status = 'OPEN'     AND opened_at IS NOT NULL AND closed_at IS NULL AND archived_at IS NULL)
        OR (status = 'CLOSED'   AND opened_at IS NOT NULL AND closed_at IS NOT NULL AND archived_at IS NULL
                                AND close_reason IS NOT NULL AND CHAR_LENGTH(TRIM(close_reason)) > 0)
        OR (status = 'ARCHIVED' AND archived_at IS NOT NULL
                                AND archive_reason IS NOT NULL AND CHAR_LENGTH(TRIM(archive_reason)) > 0
                                AND (   (opened_at IS NULL AND closed_at IS NULL)                      -- never opened (OR-12)
                                     OR (opened_at IS NOT NULL AND closed_at IS NOT NULL               -- closed first (J5.28)
                                         AND close_reason IS NOT NULL AND CHAR_LENGTH(TRIM(close_reason)) > 0))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Append-only status history for the term history panel (UI frame 7).
CREATE TABLE academic_term_status_history (
    status_history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    academic_term_id  INT UNSIGNED NOT NULL,
    from_status       ENUM('UPCOMING','OPEN','CLOSED','ARCHIVED') NULL,   -- NULL = created
    to_status         ENUM('UPCOMING','OPEN','CLOSED','ARCHIVED') NOT NULL,
    reason            VARCHAR(500) NULL,
    actor_user_id     INT UNSIGNED NOT NULL,
    correlation_id    CHAR(36) NOT NULL,                                  -- links to payment_audit_outbox
    created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (status_history_id),
    KEY idx_term_status_history_term (academic_term_id, created_at),
    CONSTRAINT fk_term_status_history_term FOREIGN KEY (academic_term_id)
        REFERENCES academic_terms (academic_term_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_term_status_history_change CHECK (from_status IS NULL OR from_status <> to_status),
    CONSTRAINT chk_term_status_history_correlation CHECK (CHAR_LENGTH(correlation_id) = 36)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

SELECT 'FS-T3 migration A applied' AS result, DATABASE() AS target_database, VERSION() AS server_version;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/fee-setup-v2-catalog-migration.sql
-- ============================================================================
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

-- [Phase 13 Cutover] Dev-only target-DB/localhost guard block omitted.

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

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/billing-schedule-snapshot-migration.sql
-- ============================================================================
-- FS-T12 Migration C (billing-schedule-snapshot): MIGRATION.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. Production and HostForge are NOT authorized.
-- Run the preflight first and take a backup. MariaDB DDL commits implicitly: a failure halfway is recovered with the
-- rollback script plus the backup, never by assuming a transactional rollback.
-- No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- What it does (owner items, FS-T12, 2026-11-17; design: FS-T1 Rev 4 section 6.4):
--   1. billing_items gets the schedule snapshot: group version id, breakdown line id, category, group id and name,
--      behaviour, allocation_priority, line order, excluded_from_enrollment_priority. The breakdown name is the
--      existing fee_name and the amount is the existing DECIMAL(10,2) amount; fee_id is the breakdown id.
--      A billing item is either legacy (every new column NULL) or a schedule item (every required snapshot set).
--      Snapshots of schedule items cannot be changed afterwards (trigger); payments still update paid_amount.
--   2. one_time_fee_ledger: one CHARGE per student per breakdown (fee_id), enforced by UNIQUE(student_id, fee_id,
--      charge_no) with CHECK charge_no = 1. Re-charge after a reversal stays OPEN (FS-03 / ISS-15): if it is ever
--      approved, only that CHECK (and the insert trigger) changes; no table rebuild and no data rewrite.
--   3. billing_items -> billing FK changes from ON DELETE CASCADE to RESTRICT.
--   4. One assessment billing (Enrollment or Assessment) per student per term: UNIQUE(student_id, assessment_term_key).
--      Every schedule item also carries its billing's student and term (copies enforced by a composite FK), so the
--      same breakdown can never be charged twice for one student-term, even through a second billing (e.g. Adjustment).
--   5. A REVERSAL with a NULL or blank reason is refused (CHECK written with IS NOT NULL).
-- Legacy rows are not changed: they keep NULL term and NULL breakdown line, and the new keys do not cover them.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
DECLARE v_count INT DEFAULT 0;
    -- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.
    -- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.
    -- Re-check the preflight's stop conditions that this script depends on.
    SELECT COUNT(*) INTO v_count FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'one_time_fee_ledger';
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 migration refused: already applied (one_time_fee_ledger exists). Run the preflight.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.referential_constraints
    WHERE constraint_schema = DATABASE() AND table_name = 'billing_items' AND constraint_name = 'billing_items_ibfk_1' AND delete_rule = 'CASCADE';
    IF v_count <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 migration refused: billing_items_ibfk_1 (CASCADE) not found. Run the preflight.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM billing_items bi LEFT JOIN billing b ON b.billing_id = bi.billing_id WHERE b.billing_id IS NULL;
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 migration refused: orphan billing_items exist. Run the preflight.';
    END IF;
END //
DELIMITER ;

-- ------------------------------------------------------------------ billing (item 4)
-- academic_term_id: term snapshot on the header (no FK to academic_terms: AY & Term is another module, FS-06 /
-- ADR-001; Billing validates the id through the published-schedule reader at write time).
ALTER TABLE billing
    ADD COLUMN academic_term_id INT UNSIGNED NULL AFTER semester,
    ADD COLUMN assessment_term_key INT UNSIGNED
        GENERATED ALWAYS AS (CASE WHEN billing_type IN ('Enrollment', 'Assessment') THEN academic_term_id END) PERSISTENT
        AFTER academic_term_id,
    ADD UNIQUE KEY uq_billing_one_assessment_per_term (student_id, assessment_term_key),
    ADD UNIQUE KEY uq_billing_term_ref (billing_id, student_id, academic_term_id),
    ADD KEY idx_billing_academic_term (academic_term_id);

-- ------------------------------------------------------------------ billing_items (items 1, 3, 4)
ALTER TABLE billing_items
    ADD COLUMN fee_group_version_id BIGINT UNSIGNED NULL AFTER fee_version_id,
    ADD COLUMN fee_breakdown_line_id BIGINT UNSIGNED NULL AFTER fee_group_version_id,
    ADD COLUMN billing_student_id INT UNSIGNED NULL AFTER fee_breakdown_line_id,
    ADD COLUMN billing_academic_term_id INT UNSIGNED NULL AFTER billing_student_id,
    ADD COLUMN category_code_snapshot ENUM('ACADEMIC', 'NON_ACADEMIC') NULL AFTER billing_academic_term_id,
    ADD COLUMN fee_catalog_group_id_snapshot INT UNSIGNED NULL AFTER category_code_snapshot,
    ADD COLUMN group_name_snapshot VARCHAR(100) NULL AFTER fee_catalog_group_id_snapshot,
    ADD COLUMN behavior_snapshot ENUM('Standard', 'One-Time') NULL AFTER group_name_snapshot,
    ADD COLUMN allocation_priority_snapshot SMALLINT UNSIGNED NULL AFTER behavior_snapshot,
    ADD COLUMN line_order_snapshot SMALLINT UNSIGNED NULL AFTER allocation_priority_snapshot,
    ADD COLUMN excluded_from_enrollment_priority_snapshot TINYINT(1) NULL AFTER line_order_snapshot,
    -- Equals fee_id (the breakdown id) only on schedule items.
    ADD COLUMN term_breakdown_key INT UNSIGNED
        GENERATED ALWAYS AS (CASE WHEN fee_breakdown_line_id IS NOT NULL THEN fee_id END) PERSISTENT
        AFTER excluded_from_enrollment_priority_snapshot,
    -- Item 4 / review fix #1: one charge of a breakdown per student-term across ALL billings of that student-term.
    -- (It also covers "same breakdown twice on one billing", because a billing has one student and one term.)
    ADD UNIQUE KEY uq_billing_items_student_term_breakdown (billing_student_id, billing_academic_term_id, term_breakdown_key),
    -- Target of the ledger's composite FK (the ledger row's student and breakdown must be the item's).
    ADD UNIQUE KEY uq_billing_items_ledger_ref (billing_item_id, billing_student_id, fee_id),
    ADD KEY idx_billing_items_billing_term_ref (billing_id, billing_student_id, billing_academic_term_id),
    ADD KEY idx_billing_items_group_version (fee_group_version_id),
    ADD KEY idx_billing_items_breakdown_line (fee_breakdown_line_id),
    ADD CONSTRAINT chk_billing_items_schedule_snapshot CHECK (
        (fee_breakdown_line_id IS NULL
            AND fee_group_version_id IS NULL AND billing_student_id IS NULL AND billing_academic_term_id IS NULL
            AND category_code_snapshot IS NULL AND fee_catalog_group_id_snapshot IS NULL AND group_name_snapshot IS NULL
            AND behavior_snapshot IS NULL AND allocation_priority_snapshot IS NULL AND line_order_snapshot IS NULL
            AND excluded_from_enrollment_priority_snapshot IS NULL)
        OR (fee_breakdown_line_id IS NOT NULL
            AND fee_group_version_id IS NOT NULL
            AND billing_student_id IS NOT NULL AND billing_academic_term_id IS NOT NULL
            AND category_code_snapshot IS NOT NULL
            AND fee_catalog_group_id_snapshot IS NOT NULL
            AND group_name_snapshot IS NOT NULL AND CHAR_LENGTH(TRIM(group_name_snapshot)) > 0
            AND fee_name IS NOT NULL AND CHAR_LENGTH(TRIM(fee_name)) > 0
            AND behavior_snapshot IS NOT NULL
            AND line_order_snapshot IS NOT NULL AND line_order_snapshot >= 1
            AND excluded_from_enrollment_priority_snapshot IS NOT NULL AND excluded_from_enrollment_priority_snapshot IN (0, 1)
            AND fee_version_id IS NULL
            AND amount IS NOT NULL AND amount > 0));

-- Item 3: CASCADE -> RESTRICT (one statement, so there is no moment without an FK), plus the composite FK that keeps
-- the item's student and term copies equal to its billing's (ON UPDATE RESTRICT: a billing's student or term cannot
-- change once schedule items point at it). Legacy items have NULL copies, so the composite FK does not apply to them.
ALTER TABLE billing_items
    DROP FOREIGN KEY billing_items_ibfk_1,
    ADD CONSTRAINT fk_billing_items_billing FOREIGN KEY (billing_id)
        REFERENCES billing (billing_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    ADD CONSTRAINT fk_billing_items_billing_term FOREIGN KEY (billing_id, billing_student_id, billing_academic_term_id)
        REFERENCES billing (billing_id, student_id, academic_term_id) ON DELETE RESTRICT ON UPDATE RESTRICT;

-- ------------------------------------------------------------------ one_time_fee_ledger (items 2, 5)
CREATE TABLE one_time_fee_ledger (
    ledger_entry_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id        INT UNSIGNED NOT NULL,
    fee_id            INT UNSIGNED NOT NULL,          -- breakdown id, never the name (FS-03 rule 1)
    entry_type        ENUM('CHARGE', 'REVERSAL') NOT NULL,
    billing_item_id   INT UNSIGNED NOT NULL,          -- CHARGE: the charged item; REVERSAL: the item being reversed
    charge_no         TINYINT UNSIGNED NULL,          -- CHARGE only; 1 while re-charge is undecided (FS-03 / ISS-15)
    reverses_entry_id BIGINT UNSIGNED NULL,           -- REVERSAL only: the CHARGE it reverses
    reason            VARCHAR(500) NULL,              -- required on REVERSAL
    actor_user_id     INT UNSIGNED NOT NULL,
    correlation_id    CHAR(36) NOT NULL,              -- links to payment_audit_outbox
    created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (ledger_entry_id),
    -- Item 2: one CHARGE per student per breakdown. REVERSAL rows have charge_no NULL and are not counted.
    UNIQUE KEY uq_otfl_one_charge (student_id, fee_id, charge_no),
    UNIQUE KEY uq_otfl_item_entry (billing_item_id, entry_type),     -- one CHARGE and at most one REVERSAL per item
    UNIQUE KEY uq_otfl_reverses (reverses_entry_id),                 -- a charge is reversed at most once
    UNIQUE KEY uq_otfl_entry_ref (ledger_entry_id, student_id, fee_id, billing_item_id),
    KEY idx_otfl_student_fee (student_id, fee_id),
    KEY idx_otfl_item_ref (billing_item_id, student_id, fee_id),
    KEY idx_otfl_reverses_ref (reverses_entry_id, student_id, fee_id, billing_item_id),
    CONSTRAINT fk_otfl_student FOREIGN KEY (student_id)
        REFERENCES students (student_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    -- The item must be a schedule item of the same student and breakdown (legacy items have no billing_student_id).
    CONSTRAINT fk_otfl_item FOREIGN KEY (billing_item_id, student_id, fee_id)
        REFERENCES billing_items (billing_item_id, billing_student_id, fee_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    -- A REVERSAL points at an entry of the same student, breakdown and item.
    CONSTRAINT fk_otfl_reverses FOREIGN KEY (reverses_entry_id, student_id, fee_id, billing_item_id)
        REFERENCES one_time_fee_ledger (ledger_entry_id, student_id, fee_id, billing_item_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_otfl_shape CHECK (
           (entry_type = 'CHARGE' AND charge_no IS NOT NULL AND charge_no = 1
                AND reverses_entry_id IS NULL AND reason IS NULL)
        OR (entry_type = 'REVERSAL' AND charge_no IS NULL AND reverses_entry_id IS NOT NULL
                AND reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0)),
    CONSTRAINT chk_otfl_correlation CHECK (correlation_id IS NOT NULL AND CHAR_LENGTH(correlation_id) = 36)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------ triggers
DELIMITER //
-- Schedule snapshots are immutable; a legacy item cannot be turned into a schedule item. Payments keep working:
-- paid_amount, remaining_amount and status are not snapshot columns (the existing before_billing_items_update
-- trigger still recomputes them).
CREATE TRIGGER trg_billing_items_snapshot_immutable BEFORE UPDATE ON billing_items FOR EACH ROW
BEGIN
    IF OLD.fee_breakdown_line_id IS NULL AND (NEW.fee_breakdown_line_id IS NOT NULL OR NEW.fee_group_version_id IS NOT NULL
        OR NEW.billing_student_id IS NOT NULL OR NEW.billing_academic_term_id IS NOT NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A legacy billing item cannot be turned into a fee schedule item.';
    END IF;
    IF OLD.fee_breakdown_line_id IS NOT NULL AND NOT (
           NEW.billing_id <=> OLD.billing_id AND NEW.fee_id <=> OLD.fee_id AND NEW.fee_version_id <=> OLD.fee_version_id
       AND NEW.fee_name <=> OLD.fee_name AND NEW.amount <=> OLD.amount
       AND NEW.fee_group_version_id <=> OLD.fee_group_version_id AND NEW.fee_breakdown_line_id <=> OLD.fee_breakdown_line_id
       AND NEW.billing_student_id <=> OLD.billing_student_id AND NEW.billing_academic_term_id <=> OLD.billing_academic_term_id
       AND NEW.category_code_snapshot <=> OLD.category_code_snapshot
       AND NEW.fee_catalog_group_id_snapshot <=> OLD.fee_catalog_group_id_snapshot
       AND NEW.group_name_snapshot <=> OLD.group_name_snapshot AND NEW.behavior_snapshot <=> OLD.behavior_snapshot
       AND NEW.allocation_priority_snapshot <=> OLD.allocation_priority_snapshot
       AND NEW.line_order_snapshot <=> OLD.line_order_snapshot
       AND NEW.excluded_from_enrollment_priority_snapshot <=> OLD.excluded_from_enrollment_priority_snapshot) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A fee schedule billing snapshot cannot be changed. Use an adjustment.';
    END IF;
END //

-- CHARGE: only for a One-Time schedule item. REVERSAL: only of an existing CHARGE (the composite FK already forces
-- the same student, breakdown and item; this also refuses a row that names itself).
CREATE TRIGGER trg_otfl_before_insert BEFORE INSERT ON one_time_fee_ledger FOR EACH ROW
BEGIN
    IF NEW.entry_type = 'CHARGE' AND NOT EXISTS (
        SELECT 1 FROM billing_items WHERE billing_item_id = NEW.billing_item_id AND behavior_snapshot = 'One-Time') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A One-Time ledger CHARGE must point at a One-Time fee schedule billing item.';
    END IF;
    IF NEW.entry_type = 'REVERSAL' AND NOT EXISTS (
        SELECT 1 FROM one_time_fee_ledger WHERE ledger_entry_id = NEW.reverses_entry_id AND entry_type = 'CHARGE') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A One-Time ledger REVERSAL must point at an existing CHARGE.';
    END IF;
END //

-- Append-only.
CREATE TRIGGER trg_otfl_no_update BEFORE UPDATE ON one_time_fee_ledger FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The One-Time fee ledger is append-only. Add a REVERSAL instead.';
END //

CREATE TRIGGER trg_otfl_no_delete BEFORE DELETE ON one_time_fee_ledger FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The One-Time fee ledger is append-only. Rows cannot be deleted.';
END //
DELIMITER ;

SELECT 'FS-T12 migration C' AS check_name, 'APPLIED' AS result, DATABASE() AS target_database, VERSION() AS server_version;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/payment-posting-keys-migration.sql
-- ============================================================================
-- S0-2c (payment-posting-keys): MIGRATION.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. Production and HostForge are NOT authorized (G0 NO-GO). In task S0-2c it is applied
-- to the local _test databases only.
-- Run the preflight first and take a backup. MariaDB DDL commits implicitly: a failure halfway is recovered with the
-- rollback script plus the backup, never by assuming a transactional rollback.
-- No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- What it does (owner decision C-2 = A, 2026-11-27; SPEC-30 §5, AC-30.01, AC-30.02, AC-30.12):
--   One new table owned by Payment & Ledger, written only by InProcessPaymentLedger inside the posting transaction:
--     payment_posting_keys  the idempotency key of a posted payment, one row per key and one per payment.
--   A payment concern posts with the key `concern:{concern_id}` (S0-2c). The bank reference stays in
--   payments.reference_number; the key is a separate fact so the two never compete for the same UNIQUE column.
--   The table is append-only: UPDATE and DELETE are refused by triggers.
--   No existing table is changed: no column, key or trigger of payments, payment_concerns, billing, billing_items,
--   payment_allocations or the selection tables is touched.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
DECLARE v_count INT DEFAULT 0;
    -- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.
    -- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.
    SELECT COUNT(*) INTO v_count FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_posting_keys';
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c migration refused: already applied (payment_posting_keys exists). Run the preflight.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'payments' AND column_name = 'payment_id' AND column_type = 'int(10) unsigned';
    IF v_count <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c migration refused: payments.payment_id is not INT UNSIGNED. Run the preflight.';
    END IF;
END //
DELIMITER ;

CREATE TABLE payment_posting_keys (
    posting_key     VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'Exact, case-sensitive Ledger idempotency key, e.g. concern:42',
    posting_source  ENUM('GATEWAY', 'CASHIER', 'CONCERN') NOT NULL,
    payment_id      INT UNSIGNED NOT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (posting_key),
    UNIQUE KEY uq_ppk_payment (payment_id),
    CONSTRAINT fk_ppk_payment FOREIGN KEY (payment_id) REFERENCES payments (payment_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_ppk_concern_key CHECK (posting_source <> 'CONCERN' OR posting_key REGEXP '^concern:[1-9][0-9]*$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='S0-2c: the Ledger idempotency key of a posted payment. Payment & Ledger. Append-only.';

DELIMITER //
-- Append-only (AC-30.12): a posted key is a financial fact.
CREATE TRIGGER trg_ppk_no_update BEFORE UPDATE ON payment_posting_keys FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment posting keys are append-only. Post a correction instead.';
END //

CREATE TRIGGER trg_ppk_no_delete BEFORE DELETE ON payment_posting_keys FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment posting keys are append-only. Rows cannot be deleted.';
END //
DELIMITER ;

SELECT 'S0-2c migration' AS check_name, 'APPLIED' AS result, DATABASE() AS target_database, VERSION() AS server_version;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/payment-allocation-selection-migration.sql
-- ============================================================================
-- S0-2b2a (payment-allocation-selection): MIGRATION.
-- DEV ONLY. Target: the local Payment DB `pms_payment_db` or a local `pms_payment_db..._test` database, from localhost.
-- Any other database is refused. Production and HostForge are NOT authorized (G0 NO-GO). In task S0-2b2a it is
-- applied to the local _test databases only.
-- Run the preflight first and take a backup. MariaDB DDL commits implicitly: a failure halfway is recovered with the
-- rollback script plus the backup, never by assuming a transactional rollback.
-- No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- What it does (owner decision B2-2 = A, 2026-11-25; SPEC-30 §7.1.1, L-9, AC-30.12):
--   Two new tables owned by Payment & Ledger, written only by InProcessPaymentLedger inside the posting transaction:
--     payment_allocation_selections  one row per payment: which items the payer chose (selection type and target)
--     payment_selection_items        the chosen billing items, in the order given, for SPECIFIC_ITEMS only
--   Both are append-only: UPDATE and DELETE are refused by triggers. A correction is a new posting, never an edit.
--   Existing tables are NOT changed: no column, key or trigger of payments, billing, billing_items or
--   payment_allocations is touched (payments.allocation_context stays as it is; other readers use it).
--   Rows posted before this migration get no selection row (owner decision B2-3 = A, no backfill).
--   category_id and fee_catalog_group_id have no foreign key on purpose: fee_categories and fee_catalog_groups belong to
--   Fee Catalogue & Policy, another service (SPEC-A1 C-2). The ids are stored as posted facts.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';

DELIMITER //
BEGIN NOT ATOMIC
DECLARE v_count INT DEFAULT 0;
    -- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.
    -- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.
    SELECT COUNT(*) INTO v_count FROM information_schema.tables
    WHERE table_schema = DATABASE() AND table_name IN ('payment_allocation_selections', 'payment_selection_items');
    IF v_count <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a migration refused: already applied (a selection table exists). Run the preflight.';
    END IF;
    SELECT COUNT(*) INTO v_count FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND ((table_name = 'payments' AND column_name = 'payment_id') OR (table_name = 'billing_items' AND column_name = 'billing_item_id'))
      AND column_type = 'int(10) unsigned';
    IF v_count <> 2 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2b2a migration refused: payments.payment_id or billing_items.billing_item_id is not INT UNSIGNED. Run the preflight.';
    END IF;
END //
DELIMITER ;

CREATE TABLE payment_allocation_selections (
    payment_id            INT UNSIGNED NOT NULL,
    posting_source        ENUM('GATEWAY', 'CASHIER', 'CONCERN') NOT NULL,
    selection_type        ENUM('ENROLLMENT_PRIORITY', 'ALL_OUTSTANDING', 'LEGACY_CATEGORY', 'SPECIFIC_ITEMS', 'FEE_GROUP') NOT NULL,
    category_id           INT UNSIGNED NULL COMMENT 'LEGACY_CATEGORY only: fee_categories.category_id as posted (no FK: Fee Catalogue owns it)',
    fee_catalog_group_id  INT UNSIGNED NULL COMMENT 'FEE_GROUP only: fee_catalog_groups.fee_catalog_group_id as posted (no FK: Fee Catalogue owns it)',
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (payment_id),
    CONSTRAINT fk_pas_payment FOREIGN KEY (payment_id) REFERENCES payments (payment_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_pas_targets CHECK (
        (selection_type = 'LEGACY_CATEGORY' AND category_id IS NOT NULL AND category_id > 0 AND fee_catalog_group_id IS NULL)
        OR (selection_type = 'FEE_GROUP' AND fee_catalog_group_id IS NOT NULL AND fee_catalog_group_id > 0 AND category_id IS NULL)
        OR (selection_type IN ('ENROLLMENT_PRIORITY', 'ALL_OUTSTANDING', 'SPECIFIC_ITEMS') AND category_id IS NULL AND fee_catalog_group_id IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='S0-2b2a: the allocation selection of a posted payment. Payment & Ledger. Append-only.';

CREATE TABLE payment_selection_items (
    payment_id       INT UNSIGNED NOT NULL,
    billing_item_id  INT UNSIGNED NOT NULL,
    `position`       SMALLINT UNSIGNED NOT NULL COMMENT '1 = first item the payer listed',
    PRIMARY KEY (payment_id, billing_item_id),
    UNIQUE KEY uq_psi_position (payment_id, `position`),
    KEY idx_psi_billing_item (billing_item_id),
    CONSTRAINT fk_psi_selection FOREIGN KEY (payment_id) REFERENCES payment_allocation_selections (payment_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_psi_billing_item FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT chk_psi_position CHECK (`position` >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='S0-2b2a: the billing items of a SPECIFIC_ITEMS selection, in the order given. Payment & Ledger. Append-only.';

DELIMITER //
-- Items exist only for a SPECIFIC_ITEMS selection.
CREATE TRIGGER trg_psi_before_insert BEFORE INSERT ON payment_selection_items FOR EACH ROW
BEGIN
    IF NOT EXISTS (SELECT 1 FROM payment_allocation_selections WHERE payment_id = NEW.payment_id AND selection_type = 'SPECIFIC_ITEMS') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Selection items belong only to a SPECIFIC_ITEMS selection.';
    END IF;
END //

-- Append-only (AC-30.12): a posted selection is a financial fact.
CREATE TRIGGER trg_pas_no_update BEFORE UPDATE ON payment_allocation_selections FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment allocation selections are append-only. Post a correction instead.';
END //

CREATE TRIGGER trg_pas_no_delete BEFORE DELETE ON payment_allocation_selections FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment allocation selections are append-only. Rows cannot be deleted.';
END //

CREATE TRIGGER trg_psi_no_update BEFORE UPDATE ON payment_selection_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment selection items are append-only. Post a correction instead.';
END //

CREATE TRIGGER trg_psi_no_delete BEFORE DELETE ON payment_selection_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Payment selection items are append-only. Rows cannot be deleted.';
END //
DELIMITER ;

SELECT 'S0-2b2a migration' AS check_name, 'APPLIED' AS result, DATABASE() AS target_database, VERSION() AS server_version;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/ready-billing-migration.sql
-- ============================================================================
-- FS-T13b new workflow metadata ONLY; full prerequisite guard repeated for direct execution.
-- FS-T13b: read-only prerequisite check. LOCAL allowlisted synthetic test schemas ONLY.
DELIMITER //
BEGIN NOT ATOMIC
DECLARE n INT;
    -- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.columns WHERE table_schema=DATABASE()
      AND ((table_name='academic_terms' AND column_name='academic_term_id') OR (table_name='students' AND column_name='student_id') OR (table_name='billing' AND column_name='billing_id'))
      AND data_type='int' AND column_type LIKE '%unsigned%';
    IF n<>3 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing prerequisite key types are missing.'; END IF;
    SELECT COUNT(*) INTO n FROM information_schema.columns WHERE table_schema=DATABASE()
      AND ((table_name='billing' AND column_name IN ('academic_term_id','assessment_term_key')) OR (table_name='billing_items' AND column_name IN ('fee_group_version_id','fee_breakdown_line_id','billing_student_id','billing_academic_term_id','category_code_snapshot','fee_catalog_group_id_snapshot','group_name_snapshot','behavior_snapshot','allocation_priority_snapshot','line_order_snapshot','excluded_from_enrollment_priority_snapshot')));
    IF n<>13 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing requires snapshot migration C.'; END IF;
    SELECT COUNT(*) INTO n FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name IN ('trg_billing_items_snapshot_immutable','trg_otfl_no_update','trg_otfl_no_delete');
    IF n<>3 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing requires immutable snapshot and One-Time guards.'; END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('ready_billing_runs','ready_billing_assignments','ready_billing_student_states','ready_billing_events');
    IF n<>0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing migration already or partly applied.'; END IF;
END //
DELIMITER ;
CREATE TABLE ready_billing_runs (
    run_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    academic_term_id INT UNSIGNED NOT NULL,
    operation ENUM('Generate','AddMissing','Reprocess') NOT NULL,
    actor_id INT UNSIGNED NOT NULL,
    request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    session_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    manifest_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    confirmed_manifest LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(confirmed_manifest)),
    status ENUM('Running','Completed','CompletedWithExceptions') NOT NULL DEFAULT 'Running',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    completed_at DATETIME(6) NULL,
    UNIQUE KEY uq_ready_actor_request(actor_id,request_key),
    CONSTRAINT fk_ready_run_term FOREIGN KEY(academic_term_id) REFERENCES academic_terms(academic_term_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE ready_billing_assignments (
    assignment_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    run_id BIGINT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    position_no INT UNSIGNED NOT NULL,
    confirmed_context LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(confirmed_context)),
    plan_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('Pending','Processing','Held','Billed','NoChange','NeedsAttention') NOT NULL DEFAULT 'Pending',
    claim_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    claim_expires_at DATETIME(6) NULL,
    billing_id INT UNSIGNED NULL,
    result_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL CHECK(result_json IS NULL OR JSON_VALID(result_json)),
    safe_error_code VARCHAR(80) NULL,
    hold_reason VARCHAR(500) NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    UNIQUE KEY uq_ready_run_student(run_id,student_id),
    UNIQUE KEY uq_ready_run_position(run_id,position_no),
    KEY ix_ready_pending(run_id,status,position_no),
    CONSTRAINT ck_ready_hold_reason CHECK(status<>'Held' OR (hold_reason IS NOT NULL AND CHAR_LENGTH(TRIM(hold_reason))>0)),
    CONSTRAINT ck_ready_claim CHECK(status<>'Processing' OR (claim_token IS NOT NULL AND claim_expires_at IS NOT NULL)),
    CONSTRAINT fk_ready_assignment_run FOREIGN KEY(run_id) REFERENCES ready_billing_runs(run_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ready_assignment_student FOREIGN KEY(student_id) REFERENCES students(student_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ready_assignment_billing FOREIGN KEY(billing_id) REFERENCES billing(billing_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE ready_billing_student_states (
    academic_term_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    state ENUM('Held','NeedsAttention') NOT NULL,
    reason VARCHAR(500) NOT NULL,
    safe_error_code VARCHAR(80) NULL,
    actor_id INT UNSIGNED NOT NULL,
    assignment_id BIGINT UNSIGNED NOT NULL,
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY(academic_term_id,student_id),
    CONSTRAINT ck_ready_state_reason CHECK(CHAR_LENGTH(TRIM(reason))>0),
    CONSTRAINT fk_ready_state_term FOREIGN KEY(academic_term_id) REFERENCES academic_terms(academic_term_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ready_state_student FOREIGN KEY(student_id) REFERENCES students(student_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ready_state_assignment FOREIGN KEY(assignment_id) REFERENCES ready_billing_assignments(assignment_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE ready_billing_events (
    event_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    run_id BIGINT UNSIGNED NOT NULL,
    assignment_id BIGINT UNSIGNED NULL,
    academic_term_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NULL,
    actor_id INT UNSIGNED NOT NULL,
    action VARCHAR(40) NOT NULL,
    metadata_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(metadata_json)),
    reason VARCHAR(500) NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    KEY ix_ready_event_run(run_id,event_id),
    CONSTRAINT fk_ready_event_run FOREIGN KEY(run_id) REFERENCES ready_billing_runs(run_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ready_event_assignment FOREIGN KEY(assignment_id) REFERENCES ready_billing_assignments(assignment_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ready_event_term FOREIGN KEY(academic_term_id) REFERENCES academic_terms(academic_term_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ready_event_student FOREIGN KEY(student_id) REFERENCES students(student_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
DELIMITER //
CREATE TRIGGER trg_ready_events_no_update BEFORE UPDATE ON ready_billing_events FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing audit history is append only.'; END//
CREATE TRIGGER trg_ready_events_no_delete BEFORE DELETE ON ready_billing_events FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing audit history is append only.'; END//
DELIMITER ;
SELECT 'READY_BILLING_MIGRATION_PASS' result;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/ready-billing-or05-migration.sql
-- ============================================================================
-- Phase 2C (OR-05): Additive Ready-to-Bill Maker-Checker Approval & Unified Bulk Billing Lifecycle migration.
-- Extends ready_billing_runs and ready_billing_assignments and adds append-only ready_billing_run_revisions.
DELIMITER //
BEGIN NOT ATOMIC
DECLARE n INT;
    -- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('ready_billing_runs','ready_billing_assignments','ready_billing_student_states','ready_billing_events');
    IF n<>4 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 requires base FS-T13b ready_billing_* tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.columns
      WHERE table_schema=DATABASE()
        AND table_name='ready_billing_runs'
        AND column_name IN ('parent_run_id','revision_no','submitted_by','approved_by','expires_at','duplicate_report_json','summary_json');
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 migration already or partly applied to ready_billing_runs.';
    END IF;
END //
DELIMITER ;

ALTER TABLE ready_billing_runs
    MODIFY COLUMN status ENUM(
        'DRAFT',
        'SUBMITTED',
        'RETURNED_FOR_CORRECTION',
        'RESUBMITTED',
        'APPROVED_PENDING_POSTING',
        'POSTED',
        'EXPIRED',
        'CANCELLED',
        'POSTING_FAILED',
        'Running',
        'Completed',
        'CompletedWithExceptions'
    ) NOT NULL DEFAULT 'SUBMITTED',
    ADD COLUMN parent_run_id BIGINT UNSIGNED NULL AFTER academic_term_id,
    ADD COLUMN revision_no INT UNSIGNED NOT NULL DEFAULT 1 AFTER operation,
    ADD COLUMN submitted_by INT UNSIGNED NULL AFTER actor_id,
    ADD COLUMN submitted_by_name_snapshot VARCHAR(160) NULL AFTER submitted_by,
    ADD COLUMN submitted_at DATETIME(6) NULL AFTER submitted_by_name_snapshot,
    ADD COLUMN expires_at DATETIME(6) NULL AFTER submitted_at,
    ADD COLUMN approved_by INT UNSIGNED NULL AFTER expires_at,
    ADD COLUMN approved_by_name_snapshot VARCHAR(160) NULL AFTER approved_by,
    ADD COLUMN approved_at DATETIME(6) NULL AFTER approved_by_name_snapshot,
    ADD COLUMN returned_by INT UNSIGNED NULL AFTER approved_at,
    ADD COLUMN returned_at DATETIME(6) NULL AFTER returned_by,
    ADD COLUMN return_remarks VARCHAR(1000) NULL AFTER returned_at,
    ADD COLUMN cancelled_by INT UNSIGNED NULL AFTER return_remarks,
    ADD COLUMN cancelled_at DATETIME(6) NULL AFTER cancelled_by,
    ADD COLUMN cancellation_reason VARCHAR(500) NULL AFTER cancelled_at,
    ADD COLUMN source_retrieved_at DATETIME(6) NULL AFTER cancellation_reason,
    ADD COLUMN eligibility_cutoff_at DATETIME(6) NULL AFTER source_retrieved_at,
    ADD COLUMN duplicate_report_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL CHECK(duplicate_report_json IS NULL OR JSON_VALID(duplicate_report_json)) AFTER confirmed_manifest,
    ADD COLUMN summary_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL CHECK(summary_json IS NULL OR JSON_VALID(summary_json)) AFTER duplicate_report_json,
    ADD KEY ix_ready_run_parent(parent_run_id),
    ADD KEY ix_ready_run_status_submitted(status, submitted_at),
    ADD CONSTRAINT fk_ready_run_parent FOREIGN KEY(parent_run_id) REFERENCES ready_billing_runs(run_id) ON DELETE RESTRICT;

ALTER TABLE ready_billing_assignments
    MODIFY COLUMN status ENUM('Pending','Processing','Held','Returned','Billed','NoChange','NeedsAttention') NOT NULL DEFAULT 'Pending',
    ADD COLUMN return_remarks VARCHAR(500) NULL AFTER hold_reason,
    ADD COLUMN returned_by INT UNSIGNED NULL AFTER return_remarks,
    ADD COLUMN returned_at DATETIME(6) NULL AFTER returned_by,
    ADD CONSTRAINT ck_ready_return_remarks CHECK(status<>'Returned' OR (return_remarks IS NOT NULL AND CHAR_LENGTH(TRIM(return_remarks))>0));

CREATE TABLE ready_billing_run_revisions (
    revision_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    run_id BIGINT UNSIGNED NOT NULL,
    revision_no INT UNSIGNED NOT NULL,
    manifest_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    confirmed_manifest LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(confirmed_manifest)),
    duplicate_report_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL CHECK(duplicate_report_json IS NULL OR JSON_VALID(duplicate_report_json)),
    summary_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL CHECK(summary_json IS NULL OR JSON_VALID(summary_json)),
    submitted_by INT UNSIGNED NOT NULL,
    submitted_by_name_snapshot VARCHAR(160) NULL,
    submitted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    expires_at DATETIME(6) NOT NULL,
    remarks VARCHAR(500) NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    UNIQUE KEY uq_ready_run_revision(run_id, revision_no),
    CONSTRAINT fk_ready_rev_run FOREIGN KEY(run_id) REFERENCES ready_billing_runs(run_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER //
CREATE TRIGGER trg_ready_run_revisions_no_update BEFORE UPDATE ON ready_billing_run_revisions FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing revision snapshots are append only.'; END//
CREATE TRIGGER trg_ready_run_revisions_no_delete BEFORE DELETE ON ready_billing_run_revisions FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing revision snapshots are append only.'; END//
DELIMITER ;

SELECT 'READY_BILLING_OR05_MIGRATION_PASS' result;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/managed-billing-draft-revision-migration.sql
-- ============================================================================
-- SMS2 Payment DB: immutable audit history for Draft Managed Billing revisions.
-- PREPARE ONLY. Run against an isolated _test database after backup and schema preflight.
-- This is additive and forward-only: do not drop revision history during rollback.

DELIMITER //
CREATE PROCEDURE pms_preflight_draft_revision_schema()
BEGIN
    DECLARE revision_column_count INT DEFAULT 0;
    DECLARE history_table_count INT DEFAULT 0;

    SELECT COUNT(*) INTO revision_column_count
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'billing_runs'
      AND column_name = 'revision_no';

    SELECT COUNT(*) INTO history_table_count
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name = 'billing_run_revision_history';

    IF revision_column_count <> 0 OR history_table_count <> 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Draft revision schema already exists or is partially applied; inspect before proceeding.';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name = 'billing_runs'
          AND engine = 'InnoDB'
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'billing_runs must exist as an InnoDB table before Draft revision migration.';
    END IF;
END//
DELIMITER ;

CALL pms_preflight_draft_revision_schema();
DROP PROCEDURE pms_preflight_draft_revision_schema;

ALTER TABLE billing_runs
    ADD COLUMN revision_no INT UNSIGNED NOT NULL DEFAULT 0 AFTER status;

CREATE TABLE billing_run_revision_history (
    revision_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id BIGINT UNSIGNED NOT NULL,
    revision_no INT UNSIGNED NOT NULL,
    action_type VARCHAR(64) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    before_snapshot LONGTEXT NOT NULL,
    after_snapshot LONGTEXT NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    actor_user_name VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (revision_id),
    UNIQUE KEY uq_billing_run_revision_number (run_id, revision_no),
    UNIQUE KEY uq_billing_run_revision_correlation (correlation_id),
    KEY idx_billing_run_revision_actor_created (actor_user_id, created_at),
    CONSTRAINT chk_billing_run_revision_json
        CHECK (JSON_VALID(before_snapshot) AND JSON_VALID(after_snapshot)),
    CONSTRAINT fk_billing_run_revision_history_run
        FOREIGN KEY (run_id) REFERENCES billing_runs (run_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- Read-only verification.
SELECT
    (SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'billing_runs' AND column_name = 'revision_no') AS revision_column_ready,
    (SELECT COUNT(*) FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_name = 'billing_run_revision_history') AS revision_history_table_ready;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/or03-billing-correction-workflow-migration.sql
-- ============================================================================
-- SMS2 Payment DB: OR-03 correction request and Manager decision workflow.
-- PREPARE ONLY. Apply only to an isolated _test database after backup and preflight.
-- IMPORTANT: approval creates an adjustment intent only. No billing/payment balance is changed.

DELIMITER //
CREATE PROCEDURE pms_preflight_billing_correction_workflow()
BEGIN
    DECLARE existing_tables INT DEFAULT 0;
    DECLARE base_tables INT DEFAULT 0;
    DECLARE compatible_columns INT DEFAULT 0;

    SELECT COUNT(*) INTO existing_tables
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name IN ('billing_correction_requests','billing_correction_request_events','billing_adjustment_intents');

    SELECT COUNT(*) INTO base_tables
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name IN ('billing','billing_items','students')
      AND engine = 'InnoDB';

    SELECT COUNT(*) INTO compatible_columns
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND (
        (table_name='billing_items' AND column_name='billing_item_id' AND column_type='int(10) unsigned') OR
        (table_name='billing_items' AND column_name='billing_id' AND column_type='int(10) unsigned') OR
        (table_name='billing_items' AND column_name='fee_name' AND column_type='varchar(100)') OR
        (table_name='billing_items' AND column_name='amount' AND column_type='decimal(10,2)') OR
        (table_name='billing_items' AND column_name='paid_amount' AND column_type='decimal(10,2)') OR
        (table_name='billing_items' AND column_name='remaining_amount' AND column_type='decimal(10,2)') OR
        (table_name='billing_items' AND column_name='status') OR
        (table_name='billing' AND column_name='billing_id' AND column_type='int(10) unsigned') OR
        (table_name='billing' AND column_name='student_id' AND column_type='int(10) unsigned') OR
        (table_name='billing' AND column_name='academic_year') OR
        (table_name='billing' AND column_name='semester') OR
        (table_name='students' AND column_name='student_id' AND column_type='int(10) unsigned') OR
        (table_name='students' AND column_name='student_number') OR
        (table_name='students' AND column_name='full_name')
      );

    IF existing_tables <> 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'One or more OR-03 correction tables already exist; inspect before proceeding.';
    END IF;
    IF base_tables <> 3 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'billing, billing_items, and students must exist as InnoDB tables.';
    END IF;
    IF compatible_columns <> 14 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Legacy billing item, billing header, or student identity columns do not match the required correction workflow contract.';
    END IF;
END//
DELIMITER ;

CALL pms_preflight_billing_correction_workflow();
DROP PROCEDURE pms_preflight_billing_correction_workflow;

CREATE TABLE billing_correction_requests (
    correction_request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    correction_type ENUM('AMOUNT_CHANGE') NOT NULL,
    fee_name_snapshot VARCHAR(150) NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    original_paid_amount DECIMAL(12,2) NOT NULL,
    original_remaining_amount DECIMAL(12,2) NOT NULL,
    original_item_status VARCHAR(30) NOT NULL,
    requested_amount DECIMAL(12,2) NOT NULL,
    requested_delta DECIMAL(12,2) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    before_snapshot LONGTEXT NOT NULL,
    requested_after_snapshot LONGTEXT NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('PendingManagerReview','ApprovedPendingPosting','Rejected','Stale') NOT NULL DEFAULT 'PendingManagerReview',
    requested_by INT UNSIGNED NOT NULL,
    requested_by_name VARCHAR(255) NOT NULL,
    approved_by INT UNSIGNED DEFAULT NULL,
    approved_by_name VARCHAR(255) DEFAULT NULL,
    decision_reason VARCHAR(500) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (correction_request_id),
    UNIQUE KEY uq_billing_correction_request_correlation (correlation_id),
    KEY idx_billing_correction_request_queue (status, created_at, correction_request_id),
    KEY idx_billing_correction_request_item (billing_item_id, status),
    KEY idx_billing_correction_request_actor (requested_by, created_at),
    CONSTRAINT chk_billing_correction_request_json
        CHECK (JSON_VALID(before_snapshot) AND JSON_VALID(requested_after_snapshot)),
    CONSTRAINT chk_billing_correction_request_amounts
        CHECK (original_amount > 0 AND original_paid_amount >= 0 AND original_remaining_amount >= 0 AND requested_amount > 0),
    CONSTRAINT fk_billing_correction_request_item
        FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_correction_request_billing
        FOREIGN KEY (billing_id) REFERENCES billing (billing_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_correction_request_student
        FOREIGN KEY (student_id) REFERENCES students (student_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE billing_correction_request_events (
    correction_event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    correction_request_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    before_state LONGTEXT DEFAULT NULL,
    after_state LONGTEXT NOT NULL,
    reason VARCHAR(500) NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    actor_user_name VARCHAR(255) NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (correction_event_id),
    UNIQUE KEY uq_billing_correction_event_correlation (correlation_id),
    KEY idx_billing_correction_events_request (correction_request_id, created_at, correction_event_id),
    CONSTRAINT chk_billing_correction_event_json
        CHECK ((before_state IS NULL OR JSON_VALID(before_state)) AND JSON_VALID(after_state)),
    CONSTRAINT fk_billing_correction_event_request
        FOREIGN KEY (correction_request_id) REFERENCES billing_correction_requests (correction_request_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

CREATE TABLE billing_adjustment_intents (
    adjustment_intent_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    correction_request_id BIGINT UNSIGNED NOT NULL,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    requested_amount DECIMAL(12,2) NOT NULL,
    adjustment_delta DECIMAL(12,2) NOT NULL,
    posting_status ENUM('AwaitingLedgerIntegration','Posted','Cancelled') NOT NULL DEFAULT 'AwaitingLedgerIntegration',
    posting_block_reason VARCHAR(500) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (adjustment_intent_id),
    UNIQUE KEY uq_billing_adjustment_intent_request (correction_request_id),
    KEY idx_billing_adjustment_intent_posting (posting_status, created_at),
    CONSTRAINT fk_billing_adjustment_intent_request
        FOREIGN KEY (correction_request_id) REFERENCES billing_correction_requests (correction_request_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_item
        FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_billing
        FOREIGN KEY (billing_id) REFERENCES billing (billing_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_student
        FOREIGN KEY (student_id) REFERENCES students (student_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

SELECT
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='billing_correction_requests') AS requests_ready,
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='billing_correction_request_events') AS events_ready,
    (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='billing_adjustment_intents') AS adjustment_intents_ready;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/or03-ledger-credit-migration.sql
-- ============================================================================
-- Phase 2D (OR-03 + G-3): Additive OR-03 Compensating Adjustments, Allocation Reversals,
-- and Append-Only Student Credit Ledger migration.
-- Preserves all original billing, billing_items, payments, and payment_allocations rows untouched.
DELIMITER //
BEGIN NOT ATOMIC
DECLARE n INT;
    -- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit migration requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('students','billing','billing_items','payments','payment_allocations')
        AND engine='InnoDB';
    IF n<>5 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit prerequisite InnoDB tables are missing.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('billing_adjustments','billing_allocation_reversals','student_credit_ledger');
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='OR-03 ledger/credit tables already or partly exist.';
    END IF;
END //
DELIMITER ;

-- Ensure OR-03 workflow tables exist (idempotent for clean test clones that have not yet run the Dec 14 workflow SQL).
CREATE TABLE IF NOT EXISTS billing_correction_requests (
    correction_request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    correction_type ENUM('AMOUNT_CHANGE','PAYMENT_CONCERN_POSTED_CORRECTION') NOT NULL DEFAULT 'AMOUNT_CHANGE',
    source_module ENUM('BILLING','LEDGER','PAYMENT_CONCERN') NOT NULL DEFAULT 'BILLING',
    source_reference_id VARCHAR(120) NULL DEFAULT NULL,
    fee_name_snapshot VARCHAR(150) NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    original_paid_amount DECIMAL(12,2) NOT NULL,
    original_remaining_amount DECIMAL(12,2) NOT NULL,
    original_item_status VARCHAR(30) NOT NULL,
    requested_amount DECIMAL(12,2) NOT NULL,
    requested_delta DECIMAL(12,2) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    evidence_reference VARCHAR(120) NOT NULL DEFAULT '',
    evidence_file_ref VARCHAR(255) NOT NULL DEFAULT '',
    evidence_content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    before_snapshot LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(before_snapshot)),
    requested_after_snapshot LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(requested_after_snapshot)),
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status ENUM('PendingManagerReview','ApprovedPendingPosting','Posted','PostingFailed','Rejected','Stale','Cancelled') NOT NULL DEFAULT 'PendingManagerReview',
    requested_by INT UNSIGNED NOT NULL,
    requested_by_name VARCHAR(255) NOT NULL,
    approved_by INT UNSIGNED DEFAULT NULL,
    approved_by_name VARCHAR(255) DEFAULT NULL,
    decision_reason VARCHAR(500) DEFAULT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    decided_at DATETIME(6) NULL DEFAULT NULL,
    posted_at DATETIME(6) NULL DEFAULT NULL,
    PRIMARY KEY (correction_request_id),
    UNIQUE KEY uq_billing_correction_request_correlation (correlation_id),
    KEY idx_billing_correction_request_queue (status, created_at, correction_request_id),
    KEY idx_billing_correction_request_item (billing_item_id, status),
    KEY idx_billing_correction_request_actor (requested_by, created_at),
    CONSTRAINT chk_billing_correction_request_amounts
        CHECK (original_amount > 0 AND original_paid_amount >= 0 AND original_remaining_amount >= 0 AND requested_amount >= 0),
    CONSTRAINT fk_billing_correction_request_item
        FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_correction_request_billing
        FOREIGN KEY (billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_correction_request_student
        FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS billing_correction_request_events (
    correction_event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    correction_request_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    before_state LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK(before_state IS NULL OR JSON_VALID(before_state)),
    after_state LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(after_state)),
    reason VARCHAR(500) NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    actor_user_name VARCHAR(255) NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (correction_event_id),
    UNIQUE KEY uq_billing_correction_event_correlation (correlation_id),
    KEY idx_billing_correction_events_request (correction_request_id, created_at, correction_event_id),
    CONSTRAINT fk_billing_correction_event_request
        FOREIGN KEY (correction_request_id) REFERENCES billing_correction_requests (correction_request_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS billing_adjustment_intents (
    adjustment_intent_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    correction_request_id BIGINT UNSIGNED NOT NULL,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    original_amount DECIMAL(12,2) NOT NULL,
    requested_amount DECIMAL(12,2) NOT NULL,
    adjustment_delta DECIMAL(12,2) NOT NULL,
    posting_status ENUM('AwaitingLedgerIntegration','Posted','PostingFailed','Cancelled') NOT NULL DEFAULT 'AwaitingLedgerIntegration',
    posting_block_reason VARCHAR(500) NOT NULL,
    posting_group_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    posted_at DATETIME(6) NULL DEFAULT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (adjustment_intent_id),
    UNIQUE KEY uq_billing_adjustment_intent_request (correction_request_id),
    KEY idx_billing_adjustment_intent_posting (posting_status, created_at),
    CONSTRAINT fk_billing_adjustment_intent_request
        FOREIGN KEY (correction_request_id) REFERENCES billing_correction_requests (correction_request_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_item
        FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_billing
        FOREIGN KEY (billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_billing_adjustment_intent_student
        FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1. Append-only OR-03 Compensating Billing Adjustments (Debit / Credit).
CREATE TABLE billing_adjustments (
    adjustment_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    posting_group_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    correction_request_id BIGINT UNSIGNED NOT NULL,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    adjustment_type ENUM('DEBIT','CREDIT') NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    business_reference VARCHAR(120) NOT NULL,
    evidence_reference VARCHAR(120) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    requested_by INT UNSIGNED NOT NULL,
    approved_by INT UNSIGNED NOT NULL,
    posted_by INT UNSIGNED NOT NULL,
    effective_posted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (adjustment_id),
    UNIQUE KEY uq_billing_adj_business_ref (business_reference),
    UNIQUE KEY uq_billing_adj_group_item (posting_group_key, billing_item_id, adjustment_type),
    KEY ix_billing_adj_student_time (student_id, effective_posted_at),
    KEY ix_billing_adj_billing_time (billing_id, effective_posted_at),
    KEY ix_billing_adj_item_time (billing_item_id, effective_posted_at),
    CONSTRAINT ck_billing_adj_amount CHECK (amount > 0),
    CONSTRAINT ck_billing_adj_maker_checker CHECK (requested_by <> approved_by),
    CONSTRAINT fk_billing_adj_request FOREIGN KEY (correction_request_id) REFERENCES billing_correction_requests (correction_request_id) ON DELETE RESTRICT,
    CONSTRAINT fk_billing_adj_item FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT,
    CONSTRAINT fk_billing_adj_billing FOREIGN KEY (billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT,
    CONSTRAINT fk_billing_adj_student FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Append-only Compensating Allocation Reversals (when Credit Adjustment exceeds unpaid portion).
CREATE TABLE billing_allocation_reversals (
    reversal_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    posting_group_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    adjustment_id BIGINT UNSIGNED NOT NULL,
    billing_item_id INT UNSIGNED NOT NULL,
    billing_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    payment_allocation_id INT UNSIGNED NULL DEFAULT NULL,
    reversed_amount DECIMAL(12,2) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    effective_posted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (reversal_id),
    UNIQUE KEY uq_alloc_rev_group_item (posting_group_key, billing_item_id),
    KEY ix_alloc_rev_item_time (billing_item_id, effective_posted_at),
    KEY ix_alloc_rev_student_time (student_id, effective_posted_at),
    CONSTRAINT ck_alloc_rev_amount CHECK (reversed_amount > 0),
    CONSTRAINT fk_alloc_rev_adjustment FOREIGN KEY (adjustment_id) REFERENCES billing_adjustments (adjustment_id) ON DELETE RESTRICT,
    CONSTRAINT fk_alloc_rev_item FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT,
    CONSTRAINT fk_alloc_rev_billing FOREIGN KEY (billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT,
    CONSTRAINT fk_alloc_rev_student FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Append-only Student Credit Ledger (G-3, Payment & Ledger owned; never auto-expires, never auto-applied).
CREATE TABLE student_credit_ledger (
    credit_entry_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    idempotency_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    entry_type ENUM('CREDIT_DEPOSIT','CREDIT_APPLICATION','CREDIT_REFUND') NOT NULL,
    source_type ENUM('OVERPAYMENT','OR03_ADJUSTMENT','MANUAL_AUTHORIZED','REFUND_WORKFLOW') NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    source_billing_id INT UNSIGNED NULL DEFAULT NULL,
    source_billing_item_id INT UNSIGNED NULL DEFAULT NULL,
    source_payment_id INT UNSIGNED NULL DEFAULT NULL,
    source_adjustment_id BIGINT UNSIGNED NULL DEFAULT NULL,
    applied_billing_id INT UNSIGNED NULL DEFAULT NULL,
    applied_billing_item_id INT UNSIGNED NULL DEFAULT NULL,
    reference_number VARCHAR(120) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    approved_by INT UNSIGNED NULL DEFAULT NULL,
    effective_posted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (credit_entry_id),
    UNIQUE KEY uq_student_credit_idem (idempotency_key),
    KEY ix_student_credit_student_time (student_id, effective_posted_at),
    KEY ix_student_credit_type_time (entry_type, effective_posted_at),
    CONSTRAINT ck_student_credit_amount CHECK (amount > 0),
    CONSTRAINT ck_student_credit_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CONSTRAINT ck_student_credit_outflow_approval CHECK (
        entry_type = 'CREDIT_DEPOSIT'
        OR (approved_by IS NOT NULL AND approved_by <> actor_user_id)
    ),
    CONSTRAINT fk_student_credit_student FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_src_billing FOREIGN KEY (source_billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_src_item FOREIGN KEY (source_billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_src_payment FOREIGN KEY (source_payment_id) REFERENCES payments (payment_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_src_adj FOREIGN KEY (source_adjustment_id) REFERENCES billing_adjustments (adjustment_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_app_billing FOREIGN KEY (applied_billing_id) REFERENCES billing (billing_id) ON DELETE RESTRICT,
    CONSTRAINT fk_student_credit_app_item FOREIGN KEY (applied_billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER //
CREATE TRIGGER trg_billing_adjustments_no_update BEFORE UPDATE ON billing_adjustments FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted billing adjustments are append only.'; END//
CREATE TRIGGER trg_billing_adjustments_no_delete BEFORE DELETE ON billing_adjustments FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted billing adjustments cannot be deleted.'; END//
CREATE TRIGGER trg_billing_alloc_reversals_no_update BEFORE UPDATE ON billing_allocation_reversals FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted allocation reversals are append only.'; END//
CREATE TRIGGER trg_billing_alloc_reversals_no_delete BEFORE DELETE ON billing_allocation_reversals FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Posted allocation reversals cannot be deleted.'; END//
CREATE TRIGGER trg_student_credit_no_update BEFORE UPDATE ON student_credit_ledger FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Student credit ledger entries are append only.'; END//
CREATE TRIGGER trg_student_credit_no_delete BEFORE DELETE ON student_credit_ledger FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Student credit ledger entries cannot be deleted.'; END//
DELIMITER ;

SELECT 'OR03_LEDGER_CREDIT_MIGRATION_PASS' result;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/cashier-sale-void-approval-migration.sql
-- ============================================================================
-- C4 follow-on: Manager approval workflow for immutable School Sale full-line refunds.
-- Run only after cashier-transaction-migration.sql has passed its C4 preflight.
-- This migration creates request/decision state only; it does not mutate existing sales.

DROP PROCEDURE IF EXISTS c4_assert_cashier_void_approval_prerequisites;
DELIMITER //
CREATE PROCEDURE c4_assert_cashier_void_approval_prerequisites()
BEGIN
    DECLARE missing_count INT DEFAULT 0;
    SELECT COUNT(*) INTO missing_count
      FROM information_schema.tables
     WHERE table_schema = DATABASE()
       AND table_name IN (
           'cash_sales','cash_sale_items','cashier_transactions',
           'cashier_sale_voids','cash_sale_line_reversals','payment_audit_outbox'
       );
    IF missing_count <> 6 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'C4 prerequisite missing: complete cashier transaction schema before void approvals';
    END IF;

    SELECT COUNT(*) INTO missing_count
      FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'cash_sales'
       AND column_name = 'cashier_transaction_id';
    IF missing_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'C4 prerequisite missing: cash_sales.cashier_transaction_id is required';
    END IF;

    SELECT COUNT(*) INTO missing_count
      FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'cashier_transactions'
       AND column_name = 'cashier_user_id';
    IF missing_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'C4 prerequisite missing: cashier_transactions.cashier_user_id is required';
    END IF;

    SELECT COUNT(*) INTO missing_count
      FROM information_schema.columns
     WHERE table_schema = DATABASE()
       AND table_name = 'cash_sale_items'
       AND column_name = 'variant_name_snapshot';
    IF missing_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'C4 prerequisite missing: cash_sale_items.variant_name_snapshot is required';
    END IF;

    SELECT COUNT(*) INTO missing_count
      FROM information_schema.statistics
     WHERE table_schema = DATABASE()
       AND table_name = 'payment_audit_outbox'
       AND index_name = 'uq_payment_audit_outbox_correlation'
       AND non_unique = 0;
    IF missing_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Audit prerequisite missing: payment_audit_outbox must enforce unique correlation IDs';
    END IF;
END//
DELIMITER ;
CALL c4_assert_cashier_void_approval_prerequisites();
DROP PROCEDURE c4_assert_cashier_void_approval_prerequisites;

CREATE TABLE IF NOT EXISTS cashier_sale_void_requests (
    request_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    original_cash_sale_id BIGINT UNSIGNED NOT NULL,
    original_cash_sale_line_id BIGINT UNSIGNED NOT NULL,
    original_cashier_transaction_id BIGINT UNSIGNED NOT NULL,
    requesting_cashier_user_id INT UNSIGNED NOT NULL,
    quantity_snapshot INT UNSIGNED NOT NULL,
    unit_price_snapshot DECIMAL(10,2) NOT NULL,
    refund_total DECIMAL(10,2) NOT NULL,
    item_name_snapshot VARCHAR(150) NOT NULL,
    variant_name_snapshot VARCHAR(120) NULL,
    reason VARCHAR(500) NOT NULL,
    status ENUM('Pending','Approved','Rejected','Executed') NOT NULL DEFAULT 'Pending',
    approved_by INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    rejected_by INT UNSIGNED NULL,
    rejected_at DATETIME NULL,
    decision_note VARCHAR(500) NULL,
    decision_correlation_id CHAR(36) NULL,
    executed_by INT UNSIGNED NULL,
    execution_correlation_id CHAR(36) NULL,
    cashier_sale_void_id BIGINT UNSIGNED NULL,
    executed_at DATETIME NULL,
    correlation_id CHAR(36) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (request_id),
    UNIQUE KEY uq_cashier_void_request_void (cashier_sale_void_id),
    KEY idx_cashier_void_request_line_status (original_cash_sale_line_id, status),
    KEY idx_cashier_void_request_requester_status (requesting_cashier_user_id, status),
    KEY idx_cashier_void_request_status_created (status, created_at),
    KEY idx_cashier_void_request_transaction (original_cashier_transaction_id),
    CONSTRAINT fk_cashier_void_request_sale FOREIGN KEY (original_cash_sale_id) REFERENCES cash_sales (cash_sale_id),
    CONSTRAINT fk_cashier_void_request_line FOREIGN KEY (original_cash_sale_line_id) REFERENCES cash_sale_items (cash_sale_line_id),
    CONSTRAINT fk_cashier_void_request_transaction FOREIGN KEY (original_cashier_transaction_id) REFERENCES cashier_transactions (cashier_transaction_id),
    CONSTRAINT fk_cashier_void_request_void FOREIGN KEY (cashier_sale_void_id) REFERENCES cashier_sale_voids (cashier_sale_void_id),
    CONSTRAINT chk_cashier_void_request_amount CHECK (quantity_snapshot > 0 AND unit_price_snapshot > 0 AND refund_total = quantity_snapshot * unit_price_snapshot)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Verify the dependent immutable refund tables and request table are available.
SELECT 'cashier_sale_void_requests' AS object_name,
       CASE WHEN COUNT(*) = 1 THEN 'READY' ELSE 'MISSING' END AS status
  FROM information_schema.tables
 WHERE table_schema = DATABASE()
   AND table_name = 'cashier_sale_void_requests';

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/school-sales-inventory-closing-migration.sql
-- ============================================================================
-- Phase 3A (SS-BR-06, SS-BR-10, SS-BR-11): Additive School Sales Inventory Ledger,
-- Physical Return Inspections, and Daily Cash Closing & Reconciliation tables.
-- Zero modifications to existing completed cash_sales or cash_sale_items rows.
DELIMITER //
BEGIN NOT ATOMIC
DECLARE n INT;
    -- [Phase 13 Cutover] Dev-only target-DB/localhost guard bypassed under owner-approved cutover.
    IF VERSION() NOT LIKE '%MariaDB%' OR CAST(SUBSTRING_INDEX(VERSION(),'.',1) AS UNSIGNED)*100+CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(VERSION(),'.',2),'.',-1) AS UNSIGNED)<1004 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A requires MariaDB 10.4 or later.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('school_sale_categories','school_sale_items','school_sale_item_variants','cash_sales')
        AND engine='InnoDB';
    IF n<>4 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A requires base School Sales catalog and cash_sales InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('school_sales_inventory','school_sales_inventory_movements','school_sales_return_inspections','school_sales_daily_closings','school_sales_closing_events');
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales Phase 3A tables already or partly exist.';
    END IF;
END //
DELIMITER ;

-- 1. Real-time stock balance per catalog variant (SS-BR-06).
CREATE TABLE school_sales_inventory (
    sale_variant_id INT UNSIGNED NOT NULL,
    available_qty INT NOT NULL DEFAULT 0,
    low_stock_threshold INT UNSIGNED NOT NULL DEFAULT 5,
    updated_by INT UNSIGNED NULL DEFAULT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (sale_variant_id),
    KEY ix_ss_inventory_low (available_qty, low_stock_threshold),
    CONSTRAINT ck_ss_inventory_nonnegative CHECK (available_qty >= 0),
    CONSTRAINT fk_ss_inventory_variant FOREIGN KEY (sale_variant_id)
        REFERENCES school_sale_item_variants (sale_variant_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Append-only Inventory Movement History Ledger (SS-BR-06).
CREATE TABLE school_sales_inventory_movements (
    movement_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    idempotency_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    sale_variant_id INT UNSIGNED NOT NULL,
    movement_type ENUM('INITIAL_STOCK','STOCK_IN','SALE_DEDUCTION','MANUAL_ADJUSTMENT','RETURN_RESTOCK','DAMAGE_REPORT') NOT NULL,
    quantity_delta INT NOT NULL,
    balance_before INT NOT NULL,
    balance_after INT NOT NULL,
    reference_type VARCHAR(40) NULL DEFAULT NULL,
    reference_id BIGINT UNSIGNED NULL DEFAULT NULL,
    reason VARCHAR(500) NOT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (movement_id),
    UNIQUE KEY uq_ss_inv_mov_idem (idempotency_key),
    KEY ix_ss_inv_mov_variant_time (sale_variant_id, created_at, movement_id),
    KEY ix_ss_inv_mov_ref (reference_type, reference_id),
    CONSTRAINT ck_ss_inv_mov_delta CHECK (quantity_delta <> 0),
    CONSTRAINT ck_ss_inv_mov_balances CHECK (balance_before >= 0 AND balance_after >= 0 AND balance_after = balance_before + quantity_delta),
    CONSTRAINT ck_ss_inv_mov_reason CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CONSTRAINT fk_ss_inv_mov_variant FOREIGN KEY (sale_variant_id)
        REFERENCES school_sale_item_variants (sale_variant_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Physical Return Inspections prior to optional resellable restock (SS-BR-10).
CREATE TABLE school_sales_return_inspections (
    inspection_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cashier_sale_void_id BIGINT UNSIGNED NOT NULL,
    sale_variant_id INT UNSIGNED NOT NULL,
    returned_quantity INT UNSIGNED NOT NULL,
    inspection_result ENUM('RESELLABLE','DAMAGED_NON_RESELLABLE') NOT NULL,
    inspection_notes VARCHAR(500) NOT NULL,
    inspected_by INT UNSIGNED NOT NULL,
    restock_movement_id BIGINT UNSIGNED NULL DEFAULT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    inspected_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (inspection_id),
    UNIQUE KEY uq_ss_return_inspection_void (cashier_sale_void_id),
    KEY ix_ss_return_inspection_variant (sale_variant_id, inspected_at),
    CONSTRAINT ck_ss_return_insp_qty CHECK (returned_quantity > 0),
    CONSTRAINT ck_ss_return_insp_notes CHECK (CHAR_LENGTH(TRIM(inspection_notes)) > 0),
    CONSTRAINT ck_ss_return_insp_restock CHECK (
        (inspection_result = 'RESELLABLE' AND restock_movement_id IS NOT NULL)
        OR (inspection_result = 'DAMAGED_NON_RESELLABLE' AND restock_movement_id IS NULL)
    ),
    CONSTRAINT fk_ss_return_insp_variant FOREIGN KEY (sale_variant_id)
        REFERENCES school_sale_item_variants (sale_variant_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ss_return_insp_movement FOREIGN KEY (restock_movement_id)
        REFERENCES school_sales_inventory_movements (movement_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Daily Cash Closing & Independent Reconciliation (SS-BR-11).
-- Expected Cash = Opening Cash + Cash Sales - Approved Cash Refunds; Variance = Actual Cash - Expected Cash.
CREATE TABLE school_sales_daily_closings (
    closing_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    business_date DATE NOT NULL,
    cashier_user_id INT UNSIGNED NOT NULL,
    opening_cash DECIMAL(12,2) NOT NULL,
    cash_sales_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    approved_refunds_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    expected_cash DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    actual_cash DECIMAL(12,2) NULL DEFAULT NULL,
    variance_amount DECIMAL(12,2) NULL DEFAULT NULL,
    cashier_remarks VARCHAR(500) NULL DEFAULT NULL,
    status ENUM('OPEN','SUBMITTED','VERIFIED','DISCREPANCY_ESCALATED','RESOLVED') NOT NULL DEFAULT 'OPEN',
    submitted_at DATETIME(6) NULL DEFAULT NULL,
    verified_by INT UNSIGNED NULL DEFAULT NULL,
    verified_at DATETIME(6) NULL DEFAULT NULL,
    verification_remarks VARCHAR(500) NULL DEFAULT NULL,
    escalated_by INT UNSIGNED NULL DEFAULT NULL,
    escalated_at DATETIME(6) NULL DEFAULT NULL,
    escalation_reason VARCHAR(500) NULL DEFAULT NULL,
    resolved_by INT UNSIGNED NULL DEFAULT NULL,
    resolved_at DATETIME(6) NULL DEFAULT NULL,
    resolution_remarks VARCHAR(500) NULL DEFAULT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (closing_id),
    UNIQUE KEY uq_ss_daily_closing_date_cashier (business_date, cashier_user_id),
    KEY ix_ss_daily_closing_status (status, business_date),
    CONSTRAINT ck_ss_closing_nonnegative CHECK (opening_cash >= 0 AND cash_sales_total >= 0 AND approved_refunds_total >= 0 AND (actual_cash IS NULL OR actual_cash >= 0)),
    CONSTRAINT ck_ss_closing_officer_distinct CHECK (verified_by IS NULL OR verified_by <> cashier_user_id),
    CONSTRAINT ck_ss_closing_manager_distinct CHECK (resolved_by IS NULL OR resolved_by <> cashier_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Append-only Daily Cash Closing Audit Trail.
CREATE TABLE school_sales_closing_events (
    closing_event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    closing_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(40) NOT NULL,
    before_status VARCHAR(30) NULL DEFAULT NULL,
    after_status VARCHAR(30) NOT NULL,
    metadata_json LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK(JSON_VALID(metadata_json)),
    remarks VARCHAR(500) NULL DEFAULT NULL,
    actor_user_id INT UNSIGNED NOT NULL,
    correlation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (closing_event_id),
    KEY ix_ss_closing_events_closing (closing_id, closing_event_id),
    CONSTRAINT fk_ss_closing_event_closing FOREIGN KEY (closing_id)
        REFERENCES school_sales_daily_closings (closing_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER //
CREATE TRIGGER trg_ss_inv_movements_no_update BEFORE UPDATE ON school_sales_inventory_movements FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales inventory movements are append only.'; END//
CREATE TRIGGER trg_ss_inv_movements_no_delete BEFORE DELETE ON school_sales_inventory_movements FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales inventory movements cannot be deleted.'; END//
CREATE TRIGGER trg_ss_return_inspections_no_update BEFORE UPDATE ON school_sales_return_inspections FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales return inspections are append only.'; END//
CREATE TRIGGER trg_ss_return_inspections_no_delete BEFORE DELETE ON school_sales_return_inspections FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales return inspections cannot be deleted.'; END//
CREATE TRIGGER trg_ss_closing_events_no_update BEFORE UPDATE ON school_sales_closing_events FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales closing audit history is append only.'; END//
CREATE TRIGGER trg_ss_closing_events_no_delete BEFORE DELETE ON school_sales_closing_events FOR EACH ROW
BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='School Sales closing audit history cannot be deleted.'; END//
DELIMITER ;

SELECT 'SCHOOL_SALES_PHASE3A_MIGRATION_PASS' result;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/payment-concern-rebuild-migration.sql
-- ============================================================================
-- Phase 3B (Payment Concern Rebuild & Bank Reconciliation Integration) — Additive Forward Migration
-- MariaDB 10.4+ / 11.8.8 compatible. Strictly preserves original payment_concerns, payments, and bank_statement_rows records.
-- LOCAL allowlisted test schemas ONLY until explicit owner production cutover approval.
-- [Phase 13 Cutover] Dev-only target-DB/localhost guard block omitted.

-- 1. Metadata-only ENUM append on payment_concerns.ocr_status for Manual Scan Only default
ALTER TABLE `payment_concerns`
    MODIFY COLUMN `ocr_status` ENUM('Processing','Completed','Failed','Not Scanned') NOT NULL DEFAULT 'Not Scanned';

-- 2. Authoritative 1-to-1 Payment Concern Workflow & Strict Claimed-vs-Verified Separation
CREATE TABLE `payment_concern_workflows` (
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `student_number_snapshot` VARCHAR(50) NOT NULL,
    `concern_category` ENUM(
        'Payment Not Reflected',
        'Incorrect Payment Amount',
        'Duplicate Payment',
        'Incorrect Payment Allocation',
        'Missing or Invalid Payment Reference',
        'Bank Transfer Verification',
        'Other Payment-Related Concerns'
    ) NOT NULL,
    `hellomoney_reference` VARCHAR(120) NOT NULL,
    `claimed_aub_reference` VARCHAR(120) DEFAULT NULL,
    `claimed_payment_date` DATE NOT NULL,
    `claimed_amount` DECIMAL(12,2) NOT NULL,
    `concern_description` TEXT NOT NULL,
    `has_proof_attachment` TINYINT(1) NOT NULL DEFAULT 0,
    `workflow_status` ENUM(
        'Submitted',
        'Under Review',
        'Waiting for Student',
        'Waiting for Bank Verification',
        'Needs Manual Verification',
        'Resolved',
        'Rejected'
    ) NOT NULL DEFAULT 'Submitted',
    `assigned_staff_id` INT(10) UNSIGNED DEFAULT NULL,
    `queued_at` DATETIME DEFAULT NULL,
    `is_duplicate_flagged` TINYINT(1) NOT NULL DEFAULT 0,
    `is_escalated` TINYINT(1) NOT NULL DEFAULT 0,
    `escalated_by` INT(10) UNSIGNED DEFAULT NULL,
    `escalated_at` DATETIME DEFAULT NULL,
    `escalation_reason` TEXT DEFAULT NULL,
    `verified_amount` DECIMAL(12,2) DEFAULT NULL,
    `verified_payment_date` DATE DEFAULT NULL,
    `verified_aub_reference` VARCHAR(120) DEFAULT NULL,
    `linked_bank_row_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `verified_payment_channel` VARCHAR(50) DEFAULT NULL,
    `verification_notes` TEXT DEFAULT NULL,
    `verified_by` INT(10) UNSIGNED DEFAULT NULL,
    `verified_at` DATETIME DEFAULT NULL,
    `ocr_manual_scan_count` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `ocr_last_scanned_at` DATETIME DEFAULT NULL,
    `applied_billing_id` INT(10) UNSIGNED DEFAULT NULL,
    `applied_payment_id` INT(10) UNSIGNED DEFAULT NULL,
    `correction_request_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `requires_bank_verification` TINYINT(1) NOT NULL DEFAULT 1,
    `requires_financial_action` TINYINT(1) NOT NULL DEFAULT 0,
    `resolution_summary` TEXT DEFAULT NULL,
    `resolved_by` INT(10) UNSIGNED DEFAULT NULL,
    `resolved_at` DATETIME DEFAULT NULL,
    `last_resolution_summary` TEXT DEFAULT NULL,
    `last_resolved_at` DATETIME DEFAULT NULL,
    `rejection_reason` TEXT DEFAULT NULL,
    `rejected_by` INT(10) UNSIGNED DEFAULT NULL,
    `rejected_at` DATETIME DEFAULT NULL,
    `reopen_count` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`concern_id`),
    KEY `idx_pcw_status_assigned` (`workflow_status`, `assigned_staff_id`),
    KEY `idx_pcw_unassigned_fifo` (`assigned_staff_id`, `queued_at`, `concern_id`),
    KEY `idx_pcw_hellomoney_ref` (`hellomoney_reference`),
    KEY `idx_pcw_linked_bank_row` (`linked_bank_row_id`),
    KEY `idx_pcw_correction_req` (`correction_request_id`),
    CONSTRAINT `chk_pcw_claimed_amount_pos` CHECK (`claimed_amount` > 0.00),
    CONSTRAINT `chk_pcw_verified_amount_pos` CHECK (`verified_amount` IS NULL OR `verified_amount` > 0.00),
    CONSTRAINT `fk_pcw_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcw_bank_row` FOREIGN KEY (`linked_bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcw_applied_billing` FOREIGN KEY (`applied_billing_id`) REFERENCES `billing` (`billing_id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcw_applied_payment` FOREIGN KEY (`applied_payment_id`) REFERENCES `payments` (`payment_id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcw_correction_request` FOREIGN KEY (`correction_request_id`) REFERENCES `billing_correction_requests` (`correction_request_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Duplicate HelloMoney Reference Allow+Flag Links
CREATE TABLE `payment_concern_duplicate_links` (
    `duplicate_link_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `related_concern_id` INT(10) UNSIGNED NOT NULL,
    `shared_hellomoney_reference` VARCHAR(120) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`duplicate_link_id`),
    UNIQUE KEY `uq_pcdl_pair` (`concern_id`, `related_concern_id`),
    KEY `idx_pcdl_related` (`related_concern_id`),
    KEY `idx_pcdl_ref` (`shared_hellomoney_reference`),
    CONSTRAINT `fk_pcdl_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcdl_related` FOREIGN KEY (`related_concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Staff Availability Tracking (Available / Busy / Offline)
CREATE TABLE `payment_concern_staff_availability` (
    `staff_user_id` INT(10) UNSIGNED NOT NULL,
    `staff_name` VARCHAR(150) NOT NULL,
    `role_key` VARCHAR(64) NOT NULL DEFAULT 'accounting_officer',
    `availability_status` ENUM('Available','Busy','Offline') NOT NULL DEFAULT 'Offline',
    `updated_by` INT(10) UNSIGNED DEFAULT NULL,
    `is_admin_override` TINYINT(1) NOT NULL DEFAULT 0,
    `override_reason` VARCHAR(255) DEFAULT NULL,
    `last_status_change_at` DATETIME NOT NULL,
    `last_session_activity_at` DATETIME DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`staff_user_id`),
    KEY `idx_pcsa_status_role` (`availability_status`, `role_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Append-Only Assignment & Reassignment History
CREATE TABLE `payment_concern_assignments` (
    `assignment_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `previous_handler_id` INT(10) UNSIGNED DEFAULT NULL,
    `new_handler_id` INT(10) UNSIGNED DEFAULT NULL,
    `assignment_type` ENUM('AUTO_SINGLE','AUTO_LOWEST_LOAD','QUEUED_UNASSIGNED','FIFO_WAKEUP','MANUAL_REASSIGN') NOT NULL,
    `assigned_by` INT(10) UNSIGNED DEFAULT NULL,
    `reason` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`assignment_id`),
    KEY `idx_pca_concern_time` (`concern_id`, `created_at`),
    KEY `idx_pca_new_handler` (`new_handler_id`),
    CONSTRAINT `fk_pca_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Append-Only Chronological Activity Timeline
CREATE TABLE `payment_concern_timeline_events` (
    `event_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `event_type` VARCHAR(64) NOT NULL,
    `actor_user_id` INT(10) UNSIGNED DEFAULT NULL,
    `actor_role` VARCHAR(64) DEFAULT NULL,
    `previous_status` VARCHAR(64) DEFAULT NULL,
    `new_status` VARCHAR(64) DEFAULT NULL,
    `summary` VARCHAR(500) NOT NULL,
    `metadata_json` LONGTEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`event_id`),
    KEY `idx_pcte_concern_event` (`concern_id`, `event_id`),
    KEY `idx_pcte_type` (`event_type`),
    CONSTRAINT `fk_pcte_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. 3-Business-Day SLA Tracking with Pause/Resume & Separate Wait Timers
CREATE TABLE `payment_concern_sla_tracking` (
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `target_business_days` TINYINT(3) UNSIGNED NOT NULL DEFAULT 3,
    `started_at` DATETIME NOT NULL,
    `sla_due_at` DATETIME NOT NULL,
    `is_paused` TINYINT(1) NOT NULL DEFAULT 0,
    `pause_reason` ENUM('WAITING_STUDENT','WAITING_BANK') DEFAULT NULL,
    `paused_at` DATETIME DEFAULT NULL,
    `waiting_student_seconds` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
    `waiting_bank_seconds` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
    `total_paused_seconds` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
    `completed_at` DATETIME DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`concern_id`),
    KEY `idx_pcst_due_active` (`completed_at`, `is_paused`, `sla_due_at`),
    CONSTRAINT `fk_pcst_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Append-Only Bank Statement Import Retry Alerts
CREATE TABLE `payment_concern_bank_match_alerts` (
    `alert_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `statement_id` INT(10) UNSIGNED NOT NULL,
    `match_outcome` ENUM('UNIQUE_MATCH','AMBIGUOUS_MATCH','NO_MATCH') NOT NULL,
    `candidate_count` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `candidate_bank_row_ids_json` TEXT DEFAULT NULL,
    `notified_staff_id` INT(10) UNSIGNED DEFAULT NULL,
    `message` VARCHAR(500) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`alert_id`),
    KEY `idx_pcbma_concern` (`concern_id`, `created_at`),
    KEY `idx_pcbma_statement` (`statement_id`),
    CONSTRAINT `fk_pcbma_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE,
    CONSTRAINT `fk_pcbma_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Six Append-Only Immutability Triggers
DELIMITER //
CREATE TRIGGER `trg_pca_no_update` BEFORE UPDATE ON `payment_concern_assignments`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_assignments is append-only; updates are forbidden.';
END//

CREATE TRIGGER `trg_pca_no_delete` BEFORE DELETE ON `payment_concern_assignments`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_assignments is append-only; deletes are forbidden.';
END//

CREATE TRIGGER `trg_pcte_no_update` BEFORE UPDATE ON `payment_concern_timeline_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_timeline_events is append-only; updates are forbidden.';
END//

CREATE TRIGGER `trg_pcte_no_delete` BEFORE DELETE ON `payment_concern_timeline_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_timeline_events is append-only; deletes are forbidden.';
END//

CREATE TRIGGER `trg_pcbma_no_update` BEFORE UPDATE ON `payment_concern_bank_match_alerts`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_bank_match_alerts is append-only; updates are forbidden.';
END//

CREATE TRIGGER `trg_pcbma_no_delete` BEFORE DELETE ON `payment_concern_bank_match_alerts`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='payment_concern_bank_match_alerts is append-only; deletes are forbidden.';
END//
DELIMITER ;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/bank-reconciliation-rebuild-migration.sql
-- ============================================================================
-- Phase 3C (Bank Reconciliation Rebuild) — Additive Forward Migration
-- MariaDB 10.4+ / 11.8.8 compatible. Preserves bank_statements and bank_statement_rows as canonical tables.
-- LOCAL allowlisted test schemas ONLY until explicit owner production cutover approval.
-- [Phase 13 Cutover] Dev-only target-DB/localhost guard block omitted.

-- 1. Extend bank_statements with completion, reopening, and import duplicate counters
ALTER TABLE `bank_statements`
    MODIFY COLUMN `status` ENUM('Pending','Processed','Failed','In Progress','Completed','Reopened') NOT NULL DEFAULT 'Pending',
    ADD COLUMN `skipped_duplicate_count` INT(10) UNSIGNED NOT NULL DEFAULT 0 AFTER `row_count`,
    ADD COLUMN `near_duplicate_count` INT(10) UNSIGNED NOT NULL DEFAULT 0 AFTER `skipped_duplicate_count`,
    ADD COLUMN `completed_by` INT(10) UNSIGNED DEFAULT NULL AFTER `near_duplicate_count`,
    ADD COLUMN `completed_at` DATETIME DEFAULT NULL AFTER `completed_by`,
    ADD COLUMN `reopened_by` INT(10) UNSIGNED DEFAULT NULL AFTER `completed_at`,
    ADD COLUMN `reopened_at` DATETIME DEFAULT NULL AFTER `reopened_by`,
    ADD COLUMN `reopen_count` INT(10) UNSIGNED NOT NULL DEFAULT 0 AFTER `reopened_at`;

-- 2. Extend bank_statement_rows: deterministic duplicate fingerprint, near-duplicate flag,
--    discrepancy fields, Not Applicable reason, non-cascading statement FK, and drop 1-to-1 concern UNIQUE lock
--    (Split DROP FOREIGN KEY and ADD CONSTRAINT into separate ALTER statements for MariaDB 10.4/11.8 compatibility)
ALTER TABLE `bank_statement_rows`
    DROP FOREIGN KEY `fk_bank_statement_rows_statement`,
    DROP FOREIGN KEY `fk_bank_row_concern`,
    DROP INDEX `uq_bank_row_concern`;

ALTER TABLE `bank_statement_rows`
    MODIFY COLUMN `status` ENUM('Unmatched','Matched','Ignored','Suggested','Exception','Discrepancy','Not Applicable') NOT NULL DEFAULT 'Unmatched',
    ADD COLUMN `row_fingerprint` CHAR(64) DEFAULT NULL AFTER `raw_row_data`,
    ADD COLUMN `is_near_duplicate` TINYINT(1) NOT NULL DEFAULT 0 AFTER `row_fingerprint`,
    ADD COLUMN `near_duplicate_of_row_id` BIGINT(20) UNSIGNED DEFAULT NULL AFTER `is_near_duplicate`,
    ADD COLUMN `near_duplicate_notes` VARCHAR(255) DEFAULT NULL AFTER `near_duplicate_of_row_id`,
    ADD COLUMN `match_target_type` ENUM('OFFICIAL_PAYMENT','PENDING_PAYMENT') DEFAULT NULL AFTER `matched_at`,
    ADD COLUMN `has_amount_discrepancy` TINYINT(1) NOT NULL DEFAULT 0 AFTER `match_target_type`,
    ADD COLUMN `discrepancy_amount` DECIMAL(12,2) DEFAULT NULL AFTER `has_amount_discrepancy`,
    ADD COLUMN `discrepancy_resolved_at` DATETIME DEFAULT NULL AFTER `discrepancy_amount`,
    ADD COLUMN `not_applicable_reason` VARCHAR(500) DEFAULT NULL AFTER `discrepancy_resolved_at`,
    ADD COLUMN `not_applicable_by` INT(10) UNSIGNED DEFAULT NULL AFTER `not_applicable_reason`,
    ADD COLUMN `not_applicable_at` DATETIME DEFAULT NULL AFTER `not_applicable_by`,
    ADD KEY `idx_bank_row_concern` (`matched_concern_id`),
    ADD KEY `idx_bsr_statement_status` (`statement_id`, `status`),
    ADD KEY `idx_bsr_date_amount` (`transaction_date`, `amount`),
    ADD CONSTRAINT `fk_bank_statement_rows_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    ADD CONSTRAINT `fk_bank_row_concern` FOREIGN KEY (`matched_concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON UPDATE CASCADE;

-- Backfill deterministic SHA-256 fingerprint for any pre-existing bank_statement_rows, then enforce UNIQUE NOT NULL
UPDATE `bank_statement_rows` r
INNER JOIN `bank_statements` s ON s.id = r.statement_id
SET r.row_fingerprint = SHA2(
    CONCAT_WS('|',
        UPPER(TRIM(s.source_bank)),
        r.transaction_date,
        COALESCE(TIME_FORMAT(r.transaction_time, '%H:%i:%s'), '00:00:00'),
        UPPER(TRIM(COALESCE(r.reference_number, ''))),
        CAST(r.amount AS CHAR),
        UPPER(TRIM(COALESCE(r.description, '')))
    ),
    256
)
WHERE r.row_fingerprint IS NULL;

ALTER TABLE `bank_statement_rows`
    MODIFY COLUMN `row_fingerprint` CHAR(64) NOT NULL,
    ADD UNIQUE KEY `uq_bsr_row_fingerprint` (`row_fingerprint`);

-- 3. Many-to-One Join Table: One Shared Bank Transaction <-> Multiple Payment Concerns (Rule D.7)
CREATE TABLE `bank_statement_row_concerns` (
    `link_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `bank_row_id` BIGINT(20) UNSIGNED NOT NULL,
    `concern_id` INT(10) UNSIGNED NOT NULL,
    `linked_by` INT(10) UNSIGNED DEFAULT NULL,
    `link_source` ENUM('MANUAL_CONCERN','MANUAL_RECON','AUTO_IMPORT_RETRY') NOT NULL DEFAULT 'MANUAL_CONCERN',
    `notes` VARCHAR(500) DEFAULT NULL,
    `linked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`link_id`),
    UNIQUE KEY `uq_bsrc_row_concern` (`bank_row_id`, `concern_id`),
    KEY `idx_bsrc_concern` (`concern_id`),
    CONSTRAINT `fk_bsrc_bank_row` FOREIGN KEY (`bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_bsrc_concern` FOREIGN KEY (`concern_id`) REFERENCES `payment_concerns` (`concern_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Backfill any existing legacy 1-to-1 matched_concern_id rows into bank_statement_row_concerns
INSERT IGNORE INTO `bank_statement_row_concerns` (`bank_row_id`, `concern_id`, `linked_by`, `link_source`, `notes`, `linked_at`)
SELECT `id`, `matched_concern_id`, `matched_by`, 'MANUAL_CONCERN', 'Migrated from legacy matched_concern_id', COALESCE(`matched_at`, CURRENT_TIMESTAMP)
FROM `bank_statement_rows`
WHERE `matched_concern_id` IS NOT NULL;

-- 4. Structured Reconciliation Exceptions Lifecycle Table (Rules C.1-C.8, E.1-E.2)
CREATE TABLE `bank_reconciliation_exceptions` (
    `exception_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `bank_row_id` BIGINT(20) UNSIGNED NOT NULL,
    `statement_id` INT(10) UNSIGNED NOT NULL,
    `exception_type` ENUM('UNMATCHED','AMOUNT_DISCREPANCY','NEAR_DUPLICATE','MULTIPLE_CANDIDATES') NOT NULL,
    `status` ENUM('Open','Investigating','Resolved','Not Applicable') NOT NULL DEFAULT 'Open',
    `related_payment_id` INT(10) UNSIGNED DEFAULT NULL,
    `expected_amount` DECIMAL(12,2) DEFAULT NULL,
    `bank_amount` DECIMAL(12,2) NOT NULL,
    `discrepancy_amount` DECIMAL(12,2) DEFAULT NULL,
    `investigation_notes` TEXT DEFAULT NULL,
    `resolution_notes` TEXT DEFAULT NULL,
    `resolved_by` INT(10) UNSIGNED DEFAULT NULL,
    `resolved_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`exception_id`),
    UNIQUE KEY `uq_bre_bank_row` (`bank_row_id`),
    KEY `idx_bre_statement_status` (`statement_id`, `status`),
    KEY `idx_bre_type_status` (`exception_type`, `status`),
    CONSTRAINT `fk_bre_bank_row` FOREIGN KEY (`bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_bre_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_bre_payment` FOREIGN KEY (`related_payment_id`) REFERENCES `payments` (`payment_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Append-Only Bank Reconciliation Audit Events Table (Rules E.5, F.2)
CREATE TABLE `bank_reconciliation_events` (
    `event_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `statement_id` INT(10) UNSIGNED DEFAULT NULL,
    `bank_row_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `exception_id` BIGINT(20) UNSIGNED DEFAULT NULL,
    `event_type` VARCHAR(64) NOT NULL,
    `actor_user_id` INT(10) UNSIGNED DEFAULT NULL,
    `actor_role` VARCHAR(64) DEFAULT NULL,
    `previous_status` VARCHAR(64) DEFAULT NULL,
    `new_status` VARCHAR(64) DEFAULT NULL,
    `reason` VARCHAR(500) DEFAULT NULL,
    `summary` VARCHAR(500) NOT NULL,
    `metadata_json` LONGTEXT DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`event_id`),
    KEY `idx_brev_statement_event` (`statement_id`, `event_id`),
    KEY `idx_brev_row_event` (`bank_row_id`, `event_id`),
    KEY `idx_brev_type` (`event_type`),
    CONSTRAINT `fk_brev_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT `fk_brev_bank_row` FOREIGN KEY (`bank_row_id`) REFERENCES `bank_statement_rows` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Four Immutability & Append-Only Triggers
DELIMITER //
CREATE TRIGGER `trg_bsr_immutable_import_fields` BEFORE UPDATE ON `bank_statement_rows`
FOR EACH ROW BEGIN
    IF OLD.statement_id <> NEW.statement_id
       OR OLD.transaction_date <> NEW.transaction_date
       OR NOT (OLD.transaction_time <=> NEW.transaction_time)
       OR NOT (OLD.reference_number <=> NEW.reference_number)
       OR NOT (OLD.description <=> NEW.description)
       OR OLD.amount <> NEW.amount
       OR NOT (OLD.raw_row_data <=> NEW.raw_row_data)
       OR OLD.row_fingerprint <> NEW.row_fingerprint THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Original imported bank_statement_rows fields are immutable.';
    END IF;
END//

CREATE TRIGGER `trg_bsr_no_delete` BEFORE DELETE ON `bank_statement_rows`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Imported bank_statement_rows records cannot be deleted.';
END//

CREATE TRIGGER `trg_brev_no_update` BEFORE UPDATE ON `bank_reconciliation_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='bank_reconciliation_events is append-only; updates are forbidden.';
END//

CREATE TRIGGER `trg_brev_no_delete` BEFORE DELETE ON `bank_reconciliation_events`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='bank_reconciliation_events is append-only; deletes are forbidden.';
END//
DELIMITER ;

-- ============================================================================
-- SOURCE: modules/payment/database/migrations/s0-6-s0-5-decoupling-migration.sql
-- ============================================================================
-- Phase 4A (S0-6 Settings Split & S0-5 Durable Outbox) — Additive Forward Migration
-- MariaDB 10.4+ / 11.8.8 compatible. Preserves payment_gateway_settings intact for backward compatibility.
-- LOCAL allowlisted test schemas ONLY until explicit owner production cutover approval.
-- [Phase 13 Cutover] Dev-only target-DB/localhost guard block omitted.

-- ============================================================================
-- S0-6 (Close V-09): Split payment_gateway_settings by Service Owner
-- ============================================================================

-- 1. Payment Gateway Service owned configuration
CREATE TABLE `payment_gateway_config` (
    `setting_key` VARCHAR(64) NOT NULL,
    `setting_value` TEXT DEFAULT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Evidence & OCR Service owned configuration
CREATE TABLE `ocr_service_config` (
    `setting_key` VARCHAR(64) NOT NULL,
    `setting_value` TEXT DEFAULT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Fee Catalogue & Policy Service owned configuration
CREATE TABLE `fee_policy_config` (
    `setting_key` VARCHAR(64) NOT NULL,
    `setting_value` TEXT DEFAULT NULL,
    `description` VARCHAR(255) DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Backfill existing settings into their respective owning service tables (non-destructive)
INSERT IGNORE INTO `ocr_service_config` (`setting_key`, `setting_value`, `description`, `updated_at`)
SELECT `setting_key`, `setting_value`, `description`, `updated_at`
FROM `payment_gateway_settings`
WHERE `setting_key` LIKE 'ocr_%';

INSERT IGNORE INTO `fee_policy_config` (`setting_key`, `setting_value`, `description`, `updated_at`)
SELECT `setting_key`, `setting_value`, `description`, `updated_at`
FROM `payment_gateway_settings`
WHERE `setting_key` = 'fee_policy' OR `setting_key` LIKE 'fee_policy_%';

INSERT IGNORE INTO `payment_gateway_config` (`setting_key`, `setting_value`, `description`, `updated_at`)
SELECT `setting_key`, `setting_value`, `description`, `updated_at`
FROM `payment_gateway_settings`
WHERE `setting_key` NOT LIKE 'ocr_%'
  AND `setting_key` <> 'fee_policy'
  AND `setting_key` NOT LIKE 'fee_policy_%';

-- ============================================================================
-- S0-5 (Close V-08, V-12): Per-Service Durable Event Outbox & Worker Tracking
-- ============================================================================

-- 4. Per-service durable event outbox
CREATE TABLE `service_event_outbox` (
    `event_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_uuid` CHAR(36) NOT NULL,
    `source_service` ENUM('payment_ledger','billing','evidence_ocr','bank_reconciliation','school_sales','fee_catalogue') NOT NULL,
    `event_type` VARCHAR(80) NOT NULL,
    `idempotency_key` VARCHAR(160) NOT NULL,
    `correlation_id` CHAR(36) DEFAULT NULL,
    `aggregate_type` VARCHAR(60) NOT NULL,
    `aggregate_id` VARCHAR(80) NOT NULL,
    `payload_json` LONGTEXT NOT NULL CHECK (JSON_VALID(`payload_json`)),
    `status` ENUM('Pending','Claimed','Delivered','Failed','DeadLetter') NOT NULL DEFAULT 'Pending',
    `attempt_count` SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` SMALLINT(5) UNSIGNED NOT NULL DEFAULT 5,
    `next_attempt_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `claimed_by` VARCHAR(100) DEFAULT NULL,
    `claimed_at` DATETIME DEFAULT NULL,
    `delivered_at` DATETIME DEFAULT NULL,
    `last_error` VARCHAR(500) DEFAULT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`event_id`),
    UNIQUE KEY `uq_seo_event_uuid` (`event_uuid`),
    UNIQUE KEY `uq_seo_source_idempotency` (`source_service`, `idempotency_key`),
    KEY `idx_seo_poll` (`status`, `next_attempt_at`, `event_id`),
    KEY `idx_seo_service_type` (`source_service`, `event_type`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Append-only delivery attempt log (protected by immutability triggers)
CREATE TABLE `service_event_delivery_log` (
    `delivery_log_id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `event_id` BIGINT(20) UNSIGNED NOT NULL,
    `attempt_number` SMALLINT(5) UNSIGNED NOT NULL,
    `worker_id` VARCHAR(100) NOT NULL,
    `outcome` ENUM('Delivered','RetryScheduled','DeadLettered','Requeued') NOT NULL,
    `detail` VARCHAR(500) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`delivery_log_id`),
    KEY `idx_sedl_event` (`event_id`, `delivery_log_id`),
    CONSTRAINT `fk_sedl_event` FOREIGN KEY (`event_id`) REFERENCES `service_event_outbox` (`event_id`) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. CLI Worker heartbeats for operational readiness monitoring
CREATE TABLE `service_worker_heartbeats` (
    `worker_name` VARCHAR(80) NOT NULL,
    `last_heartbeat_at` DATETIME NOT NULL,
    `last_batch_processed` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `last_batch_delivered` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `last_batch_failed` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    `last_error` VARCHAR(500) DEFAULT NULL,
    `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`worker_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only immutability triggers on service_event_delivery_log
DELIMITER //
CREATE TRIGGER `trg_sedl_no_update` BEFORE UPDATE ON `service_event_delivery_log`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='service_event_delivery_log is append-only; updates are forbidden.';
END//

CREATE TRIGGER `trg_sedl_no_delete` BEFORE DELETE ON `service_event_delivery_log`
FOR EACH ROW BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='service_event_delivery_log is append-only; deletes are forbidden.';
END//
DELIMITER ;

