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

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() <> 'pms_payment_db' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 migration refused: target database must be pms_payment_db.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T3 migration refused: connection is not from localhost.';
    END IF;
END //
DELIMITER ;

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
