-- RBAC-EV (payment-retired-permission-grants): ROLLBACK.
-- DEV AND TEST ONLY. Target: the local Core dev database `pms_core_db` or the local Core test database
-- `pms_core_db_ui_test`, from localhost. Any other database is refused. No USE statement. Run with the mysql/mariadb
-- client (it understands DELIMITER; it stops at the first error, so the DROP at the end runs only after a success).
--
-- Restores every backed-up row exactly (same id, role_key, module_key, granted, updated_at), then drops
-- payment_retired_grant_backup. It first proves that the backup is complete: the row count and checksum of the backup
-- must equal the values the migration wrote into the table comment. Otherwise it refuses, says why, and changes
-- nothing; recover then from the mysqldump backup taken before the migration.
-- It also refuses when a backed-up id or (role_key, module_key) is already present again, or a role no longer exists.
-- Special case: when the migration stopped before deleting anything, the backup is empty and every target row is still
-- in role_permissions (same count and checksum as recorded); then only the empty backup table is dropped.
-- After a rollback the retired keys are again in role_permissions, but the RBAC-EV code still denies them
-- (not in any bundle, declared not implemented); reverting the code is a separate decision.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';
SET SESSION group_concat_max_len = 67108864;

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN ('pms_core_db', 'pms_core_db_ui_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV rollback refused: target must be the local Core database pms_core_db or pms_core_db_ui_test.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV rollback refused: connection is not from localhost.';
    END IF;
    IF (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_retired_grant_backup') <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV rollback refused: payment_retired_grant_backup is not present (not applied).';
    END IF;
END //
DELIMITER ;

SELECT table_comment INTO @rbac_ev_rb_comment
FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_retired_grant_backup';

DELIMITER //
BEGIN NOT ATOMIC
    DECLARE v_meta_rows BIGINT DEFAULT -1;
    DECLARE v_meta_checksum VARCHAR(64) DEFAULT '';
    DECLARE v_backup_rows BIGINT DEFAULT 0;
    DECLARE v_backup_checksum CHAR(64) DEFAULT '';
    DECLARE v_target_rows BIGINT DEFAULT 0;
    DECLARE v_target_checksum CHAR(64) DEFAULT '';
    DECLARE v_conflicts BIGINT DEFAULT 0;
    DECLARE v_missing_roles BIGINT DEFAULT 0;
    DECLARE v_inserted BIGINT DEFAULT 0;
    DECLARE v_message VARCHAR(255) DEFAULT '';
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    IF @rbac_ev_rb_comment IS NULL OR @rbac_ev_rb_comment NOT REGEXP '^RBAC-EV retired grant backup;rows=[0-9]+;sha256=[0-9a-f]{64}$' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV rollback refused: the backup table has no valid row count and checksum. Nothing was changed; restore from the mysqldump backup.';
    END IF;
    SET v_meta_rows = CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(@rbac_ev_rb_comment, ';rows=', -1), ';', 1) AS UNSIGNED);
    SET v_meta_checksum = SUBSTRING_INDEX(@rbac_ev_rb_comment, ';sha256=', -1);

    START TRANSACTION;

    SELECT COUNT(*),
           SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                      ORDER BY id SEPARATOR '\n'), ''), 256)
    INTO v_backup_rows, v_backup_checksum
    FROM payment_retired_grant_backup FOR UPDATE;

    SELECT COUNT(*),
           SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                      ORDER BY id SEPARATOR '\n'), ''), 256)
    INTO v_target_rows, v_target_checksum
    FROM role_permissions
    WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN
          ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve')
    FOR UPDATE;

    IF v_backup_rows = v_meta_rows AND v_backup_checksum = v_meta_checksum THEN
        IF v_target_rows <> 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV rollback refused: retired-permission rows exist again in role_permissions; restoring would duplicate them. Nothing was changed.';
        END IF;
        SELECT COUNT(*) INTO v_conflicts
        FROM payment_retired_grant_backup b
        WHERE EXISTS (SELECT 1 FROM role_permissions r WHERE r.id = b.id OR (r.role_key = b.role_key AND r.module_key = b.module_key));
        IF v_conflicts <> 0 THEN
            SET v_message = CONCAT('RBAC-EV rollback refused: ', v_conflicts, ' backed-up row(s) clash with an existing id or role/key. Nothing was changed.');
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_message;
        END IF;
        SELECT COUNT(*) INTO v_missing_roles
        FROM payment_retired_grant_backup b WHERE NOT EXISTS (SELECT 1 FROM roles r WHERE r.role_key = b.role_key);
        IF v_missing_roles <> 0 THEN
            SET v_message = CONCAT('RBAC-EV rollback refused: ', v_missing_roles, ' backed-up row(s) name a role that no longer exists. Nothing was changed.');
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_message;
        END IF;

        INSERT INTO role_permissions (id, role_key, module_key, granted, updated_at)
        SELECT id, role_key, module_key, granted, updated_at FROM payment_retired_grant_backup ORDER BY id;
        SET v_inserted = ROW_COUNT();

        SELECT COUNT(*),
               SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                          ORDER BY id SEPARATOR '\n'), ''), 256)
        INTO v_target_rows, v_target_checksum
        FROM role_permissions
        WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN
              ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve');
        IF v_inserted <> v_meta_rows OR v_target_rows <> v_meta_rows OR v_target_checksum <> v_meta_checksum THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV rollback stopped: the restored rows do not match the backup exactly. Rolled back; nothing was changed.';
        END IF;
        COMMIT;
        SET @rbac_ev_rb_result = 'RESTORED';
        SET @rbac_ev_rb_rows = v_inserted;
    ELSEIF v_backup_rows = 0 AND v_target_rows = v_meta_rows AND v_target_checksum = v_meta_checksum THEN
        COMMIT;
        SET @rbac_ev_rb_result = 'NOTHING WAS DELETED (migration stopped before its delete)';
        SET @rbac_ev_rb_rows = 0;
    ELSE
        SET v_message = CONCAT('RBAC-EV rollback refused: the backup is incomplete or changed (', v_backup_rows, ' of ', v_meta_rows,
                               ' rows, checksum ', IF(v_backup_checksum = v_meta_checksum, 'equal', 'different'),
                               '). Nothing was changed; restore from the mysqldump backup.');
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = v_message;
    END IF;
END //
DELIMITER ;

DROP TABLE payment_retired_grant_backup;

SELECT 'RBAC-EV rollback' AS check_name, @rbac_ev_rb_result AS result, @rbac_ev_rb_rows AS rows_restored, DATABASE() AS target_database,
       (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_retired_grant_backup') AS backup_tables_left;
