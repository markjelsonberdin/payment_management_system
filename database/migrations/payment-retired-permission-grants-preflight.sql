-- RBAC-EV (payment-retired-permission-grants): PREFLIGHT. Read-only.
-- DEV AND TEST ONLY. Target: the local Core dev database `pms_core_db` or the local Core test database
-- `pms_core_db_ui_test`, from localhost. Any other database is refused, including `payment_db` and every
-- `pms_payment_db*` database. Production and HostForge are NOT authorized (G0 NO-GO).
-- No USE statement. Run with the mysql/mariadb client (it understands DELIMITER).
--
-- Target rows (owner decision RE-2 = C, 2026-11-29; SPEC-02 rev 5 R-4): role_permissions rows of ANY role whose
-- module_key is one of the four retired permissions or their registered alias, compared the way the application
-- compares keys (smsPermissionKeyFold: lower case, trailing spaces ignored):
--   billing.bulk.approve, payment.verify, ar.manage, payment.reconciliation.exception.approve,
--   payment.managed_bulk_approve (alias of billing.bulk.approve, paymentPermissionAliases()).
-- Nothing else is a target.
--
-- Prints: the server, the target rows per role and key (counts only), the checksum of the target rows, and the count
-- and checksum of every OTHER role_permissions row. The last result row is the SET line the validation script needs:
-- copy it into the same session before running the validation. Writes nothing.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';
SET SESSION group_concat_max_len = 67108864;

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN ('pms_core_db', 'pms_core_db_ui_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV preflight refused: target must be the local Core database pms_core_db or pms_core_db_ui_test.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV preflight refused: connection is not from localhost.';
    END IF;
    IF (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'role_permissions') <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV preflight refused: role_permissions is missing (not a Core database).';
    END IF;
END //
DELIMITER ;

SELECT 'server' AS check_name, VERSION() AS server_version, DATABASE() AS target_database,
       @@GLOBAL.sql_mode AS global_sql_mode, @@SESSION.time_zone AS session_time_zone;

SELECT 'backup table already present (must be 0 = not applied)' AS check_name, COUNT(*) AS found
FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_retired_grant_backup';

SELECT 'role_permissions triggers (expected 0)' AS check_name, COUNT(*) AS found
FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND event_object_table = 'role_permissions';

SELECT 'tables with a foreign key to role_permissions (expected 0)' AS check_name, COUNT(*) AS found
FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND referenced_table_name = 'role_permissions';

SELECT 'target rows by role and key (counts only)' AS check_name, role_key, module_key, granted, COUNT(*) AS target_rows
FROM role_permissions
WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN
      ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve')
GROUP BY role_key, module_key, granted
ORDER BY role_key, module_key;

SELECT 'target rows whose key is not byte-exact (case or trailing space variants; also removed)' AS check_name, COUNT(*) AS found
FROM role_permissions
WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN
      ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve')
  AND CONVERT(module_key USING utf8mb4) COLLATE utf8mb4_bin NOT IN
      ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve');

SELECT COUNT(*),
       SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                  ORDER BY id SEPARATOR '\n'), ''), 256)
INTO @rbac_ev_pf_target_rows, @rbac_ev_pf_target_checksum
FROM role_permissions
WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN
      ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve');

SELECT COUNT(*),
       SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                  ORDER BY id SEPARATOR '\n'), ''), 256)
INTO @rbac_ev_pf_other_rows, @rbac_ev_pf_other_checksum
FROM role_permissions
WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin NOT IN
      ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve');

SELECT 'target rows (to be backed up and deleted)' AS check_name, @rbac_ev_pf_target_rows AS target_rows, @rbac_ev_pf_target_checksum AS target_checksum;
SELECT 'other role_permissions rows (must stay unchanged)' AS check_name, @rbac_ev_pf_other_rows AS other_rows, @rbac_ev_pf_other_checksum AS other_checksum;

DELIMITER //
BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_retired_grant_backup') > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV preflight STOP: payment_retired_grant_backup already exists (already applied).';
    END IF;
END //
DELIMITER ;

SELECT 'RBAC-EV preflight' AS check_name, 'READY' AS result,
       CONCAT('SET @rbac_ev_pf_target_rows = ', @rbac_ev_pf_target_rows,
              ', @rbac_ev_pf_target_checksum = ''', @rbac_ev_pf_target_checksum,
              ''', @rbac_ev_pf_other_rows = ', @rbac_ev_pf_other_rows,
              ', @rbac_ev_pf_other_checksum = ''', @rbac_ev_pf_other_checksum, ''';') AS set_for_validation;
