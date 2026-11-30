-- RBAC-EV (payment-retired-permission-grants): MIGRATION.
-- DEV AND TEST ONLY. Target: the local Core dev database `pms_core_db` or the local Core test database
-- `pms_core_db_ui_test`, from localhost. Any other database is refused, including `payment_db` and every
-- `pms_payment_db*` database. Production and HostForge are NOT authorized (G0 NO-GO): the production Core clean-up is
-- a separate deploy step, run only under G0 GO with the owner's approval, after a backup.
-- Run the preflight first and take a mysqldump backup of role_permissions. No USE statement. Run with the
-- mysql/mariadb client (it understands DELIMITER; it stops at the first error).
--
-- What it does (owner decision RE-2 = C, 2026-11-29; SPEC-02 rev 5 R-4):
--   1. Refuses unless the target is allowed and the migration was not applied before (the backup table must not exist).
--   2. Measures the target rows (count and checksum) and creates payment_retired_grant_backup: the columns of
--      role_permissions plus backed_up_at. The table comment records the expected row count and checksum, so the
--      rollback can prove that the backup is complete before it restores anything.
--   3. In ONE transaction: copies the target rows into the backup, deletes exactly those rows, and checks that
--      copied = deleted = measured, that the backup checksum equals the measured one, and that every other
--      role_permissions row is unchanged (count and checksum). Any difference rolls the transaction back.
-- Target rows: role_permissions rows of ANY role whose module_key folds (lower case, trailing spaces ignored, as
-- smsPermissionKeyFold does) to billing.bulk.approve, payment.verify, ar.manage,
-- payment.reconciliation.exception.approve, or the alias payment.managed_bulk_approve. Nothing else.
-- DDL commits implicitly: if step 3 fails, the empty backup table stays; the rollback script then drops it after
-- proving that no row was deleted.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';
SET SESSION group_concat_max_len = 67108864;

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN ('pms_core_db', 'pms_core_db_ui_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV migration refused: target must be the local Core database pms_core_db or pms_core_db_ui_test.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV migration refused: connection is not from localhost.';
    END IF;
    IF (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'role_permissions') <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV migration refused: role_permissions is missing (not a Core database).';
    END IF;
    IF (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_retired_grant_backup') <> 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV migration refused: already applied (payment_retired_grant_backup exists). Run the preflight.';
    END IF;
END //
DELIMITER ;

SELECT COUNT(*),
       SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                  ORDER BY id SEPARATOR '\n'), ''), 256)
INTO @rbac_ev_mig_rows, @rbac_ev_mig_checksum
FROM role_permissions
WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN
      ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve');

SELECT COUNT(*),
       SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                  ORDER BY id SEPARATOR '\n'), ''), 256)
INTO @rbac_ev_mig_other_rows, @rbac_ev_mig_other_checksum
FROM role_permissions
WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin NOT IN
      ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve');

EXECUTE IMMEDIATE CONCAT(
    'CREATE TABLE payment_retired_grant_backup (',
    '  id           INT UNSIGNED NOT NULL COMMENT ''role_permissions.id, restored unchanged'',',
    '  role_key     VARCHAR(40)  NOT NULL,',
    '  module_key   VARCHAR(60)  NOT NULL,',
    '  granted      TINYINT(1)   NOT NULL,',
    '  updated_at   DATETIME     NOT NULL COMMENT ''role_permissions.updated_at, restored unchanged'',',
    '  backed_up_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,',
    '  PRIMARY KEY (id)',
    ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
    ' COMMENT=''RBAC-EV retired grant backup;rows=', @rbac_ev_mig_rows, ';sha256=', @rbac_ev_mig_checksum, '''');

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_rows BIGINT DEFAULT 0;
    DECLARE v_copied BIGINT DEFAULT 0;
    DECLARE v_deleted BIGINT DEFAULT 0;
    DECLARE v_other_rows BIGINT DEFAULT 0;
    DECLARE v_backup_rows BIGINT DEFAULT 0;
    DECLARE v_checksum CHAR(64) DEFAULT '';
    DECLARE v_other_checksum CHAR(64) DEFAULT '';
    DECLARE v_backup_checksum CHAR(64) DEFAULT '';
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    START TRANSACTION;

    SELECT COUNT(*),
           SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                      ORDER BY id SEPARATOR '\n'), ''), 256)
    INTO v_rows, v_checksum
    FROM role_permissions
    WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN
          ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve')
    FOR UPDATE;
    IF v_rows <> @rbac_ev_mig_rows OR v_checksum <> @rbac_ev_mig_checksum THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV migration stopped: the target rows changed while it ran. Nothing was deleted.';
    END IF;

    INSERT INTO payment_retired_grant_backup (id, role_key, module_key, granted, updated_at)
    SELECT id, role_key, module_key, granted, updated_at
    FROM role_permissions
    WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN
          ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve')
    ORDER BY id;
    SET v_copied = ROW_COUNT();

    DELETE FROM role_permissions
    WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN
          ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve');
    SET v_deleted = ROW_COUNT();

    SELECT COUNT(*),
           SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                      ORDER BY id SEPARATOR '\n'), ''), 256)
    INTO v_other_rows, v_other_checksum
    FROM role_permissions;

    SELECT COUNT(*),
           SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                      ORDER BY id SEPARATOR '\n'), ''), 256)
    INTO v_backup_rows, v_backup_checksum
    FROM payment_retired_grant_backup;

    IF v_copied <> v_rows OR v_deleted <> v_copied OR v_backup_rows <> v_rows OR v_backup_checksum <> v_checksum THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV migration stopped: copied, deleted and backed-up rows differ. Rolled back; nothing was deleted.';
    END IF;
    IF v_other_rows <> @rbac_ev_mig_other_rows OR v_other_checksum <> @rbac_ev_mig_other_checksum THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV migration stopped: a row outside the target set would change. Rolled back; nothing was deleted.';
    END IF;

    COMMIT;
    SET @rbac_ev_mig_copied = v_copied;
    SET @rbac_ev_mig_deleted = v_deleted;
END //
DELIMITER ;

SELECT 'RBAC-EV migration' AS check_name, 'APPLIED' AS result, DATABASE() AS target_database, VERSION() AS server_version,
       @rbac_ev_mig_rows AS target_rows, @rbac_ev_mig_copied AS rows_copied, @rbac_ev_mig_deleted AS rows_deleted,
       @rbac_ev_mig_other_rows AS other_rows_unchanged;
