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
