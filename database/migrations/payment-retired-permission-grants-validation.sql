-- RBAC-EV (payment-retired-permission-grants): VALIDATION. Read-only (a MEMORY temporary table holds the results).
-- DEV AND TEST ONLY. Target: the local Core dev database `pms_core_db` or the local Core test database
-- `pms_core_db_ui_test`, from localhost. Any other database is refused. No USE statement. Run with the mysql/mariadb
-- client (it understands DELIMITER).
--
-- Needs the four values the PREFLIGHT printed before the migration: run the preflight earlier in the same session, or
-- paste its last line (SET @rbac_ev_pf_target_rows = ..., @rbac_ev_pf_target_checksum = ..., @rbac_ev_pf_other_rows = ...,
-- @rbac_ev_pf_other_checksum = ...;) before this script. Without them it refuses.
-- Checks: 0 target rows left; backup rows = rows the preflight counted = rows deleted; backup checksum = preflight
-- checksum; the table comment matches; every other role_permissions row unchanged (count and checksum taken in the
-- preflight). Ends with SQLSTATE 45000 if any check fails, so the client exits non-zero.

SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION';
SET SESSION time_zone = '+08:00';
SET SESSION group_concat_max_len = 67108864;

DELIMITER //
BEGIN NOT ATOMIC
    IF DATABASE() IS NULL OR DATABASE() NOT IN ('pms_core_db', 'pms_core_db_ui_test') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV validation refused: target must be the local Core database pms_core_db or pms_core_db_ui_test.';
    END IF;
    IF SUBSTRING_INDEX(USER(), '@', -1) NOT IN ('localhost', '127.0.0.1', '::1') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV validation refused: connection is not from localhost.';
    END IF;
    IF @rbac_ev_pf_target_rows IS NULL OR @rbac_ev_pf_target_checksum IS NULL
       OR @rbac_ev_pf_other_rows IS NULL OR @rbac_ev_pf_other_checksum IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV validation refused: the preflight values are not set in this session. Paste the SET line the preflight printed.';
    END IF;
END //
DELIMITER ;

DROP TEMPORARY TABLE IF EXISTS rbac_ev_results;
CREATE TEMPORARY TABLE rbac_ev_results (
    test_no   VARCHAR(8)   NOT NULL,
    test_name VARCHAR(200) NOT NULL,
    expected  VARCHAR(80)  NOT NULL,
    actual    VARCHAR(200) NOT NULL
) ENGINE=MEMORY;

INSERT INTO rbac_ev_results
SELECT 'V1', 'backup table payment_retired_grant_backup exists', '1', COUNT(*)
FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_retired_grant_backup';

INSERT INTO rbac_ev_results
SELECT 'V2', 'backup columns: role_permissions columns plus backed_up_at', '6/6',
       CONCAT(COUNT(*), '/', COALESCE(SUM(column_name IN ('id', 'role_key', 'module_key', 'granted', 'updated_at', 'backed_up_at')), 0))
FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'payment_retired_grant_backup';

INSERT INTO rbac_ev_results
SELECT 'V3', 'retired-permission rows left in role_permissions', '0', COUNT(*)
FROM role_permissions
WHERE CONVERT(LOWER(RTRIM(module_key)) USING utf8mb4) COLLATE utf8mb4_bin IN
      ('billing.bulk.approve', 'payment.verify', 'ar.manage', 'payment.reconciliation.exception.approve', 'payment.managed_bulk_approve');

INSERT INTO rbac_ev_results
SELECT 'V4', 'backup rows = target rows counted by the preflight', CAST(@rbac_ev_pf_target_rows AS CHAR), COUNT(*)
FROM payment_retired_grant_backup;

INSERT INTO rbac_ev_results
SELECT 'V5', 'backup checksum = target checksum from the preflight', 'equal',
       IF(SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                     ORDER BY id SEPARATOR '\n'), ''), 256) = @rbac_ev_pf_target_checksum, 'equal', 'different')
FROM payment_retired_grant_backup;

INSERT INTO rbac_ev_results
SELECT 'V6', 'backup table comment records the same row count and checksum', 'equal',
       IF(table_comment = CONCAT('RBAC-EV retired grant backup;rows=', @rbac_ev_pf_target_rows, ';sha256=', @rbac_ev_pf_target_checksum),
          'equal', 'different')
FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'payment_retired_grant_backup';

INSERT INTO rbac_ev_results
SELECT 'V7', 'role_permissions rows now = other rows counted by the preflight (rows deleted = backup rows)',
       CAST(@rbac_ev_pf_other_rows AS CHAR), COUNT(*)
FROM role_permissions;

INSERT INTO rbac_ev_results
SELECT 'V8', 'checksum of every other role_permissions row unchanged since the preflight', 'equal',
       IF(SHA2(COALESCE(GROUP_CONCAT(CONCAT_WS(CHAR(31), id, role_key, module_key, granted, DATE_FORMAT(updated_at, '%Y-%m-%d %H:%i:%s'))
                                     ORDER BY id SEPARATOR '\n'), ''), 256) = @rbac_ev_pf_other_checksum, 'equal', 'different')
FROM role_permissions;

SELECT test_no, test_name, expected, actual, IF(expected = actual, 'PASS', 'FAIL') AS result FROM rbac_ev_results ORDER BY test_no;

SELECT 'RBAC-EV validation' AS check_name, DATABASE() AS target_database, VERSION() AS server_version,
       CONCAT(SUM(expected = actual), '/', COUNT(*)) AS passed, SUM(expected <> actual) AS failed
FROM rbac_ev_results;

DELIMITER //
BEGIN NOT ATOMIC
    IF (SELECT COUNT(*) FROM rbac_ev_results WHERE expected <> actual) > 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'RBAC-EV validation FAILED: see the result rows above.';
    END IF;
END //
DELIMITER ;
