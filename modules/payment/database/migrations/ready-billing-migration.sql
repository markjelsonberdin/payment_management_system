-- FS-T13b new workflow metadata ONLY; full prerequisite guard repeated for direct execution.
-- FS-T13b: read-only prerequisite check. LOCAL allowlisted synthetic test schemas ONLY.
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    IF DATABASE() IS NULL OR DATABASE() NOT IN ('pms_payment_db_test','ready_billing_workflow_test','ready_billing_migration_test','ready_billing_api_test','ready_billing_race_test')
       OR SUBSTRING_INDEX(USER(),'@',-1) NOT IN ('localhost','127.0.0.1','::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Ready billing refused: local allowlisted Payment test database required.';
    END IF;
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
END//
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
