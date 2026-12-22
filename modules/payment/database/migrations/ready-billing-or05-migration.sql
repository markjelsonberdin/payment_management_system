-- Phase 2C (OR-05): Additive Ready-to-Bill Maker-Checker Approval & Unified Bulk Billing Lifecycle migration.
-- Extends ready_billing_runs and ready_billing_assignments and adds append-only ready_billing_run_revisions.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN (
        'pms_payment_db_test',
        'ready_billing_workflow_test',
        'ready_billing_migration_test',
        'ready_billing_api_test',
        'ready_billing_race_test',
        'ready_billing_or05_test'
    ) OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing OR-05 refused: local allowlisted Payment test database required.';
    END IF;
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
END//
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
