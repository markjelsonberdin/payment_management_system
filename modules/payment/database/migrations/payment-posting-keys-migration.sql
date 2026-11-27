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
    IF DATABASE() IS NULL OR NOT (DATABASE() = 'pms_payment_db' OR DATABASE() LIKE 'pms\_payment\_db%\_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c migration refused: target must be pms_payment_db or a pms_payment_db..._test database.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'S0-2c migration refused: connection is not from localhost.';
    END IF;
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
