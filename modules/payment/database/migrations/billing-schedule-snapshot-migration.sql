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
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 migration refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FS-T12 migration refused: connection is not from localhost.';
    END IF;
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
