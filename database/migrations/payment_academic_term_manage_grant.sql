-- FS-T5b: explicit grant of academic_term.manage to accounting_admin. PREPARE ONLY.
-- CORE SMS2 DATABASE ONLY (role_permissions belongs to Core/Identity). No USE statement.
-- Same pattern as fee.activate in payment_rbac_4g3_enforcement.sql.
--
-- Why a row is needed: academic_term.manage is on the explicit-grant list in
-- includes/authentication.php (paymentPermissionDecision). The accounting_admin role bundle is
-- only the ceiling; without a role_permissions row granted = 1 the permission is DENIED. Opening,
-- closing, and archiving terms are permanent (FS-T1 section 6.6).
--
-- Preconditions: preflight passed; (role_key, module_key) is unique; Core backup completed.
-- An existing row for the key is preserved as it is (an administrator's revocation stays revoked).
-- Applied in this batch on the LOCAL dev Core database pms_core_db only (owner, 2026-11-14).
-- Never production without the Core owner (team lead). Needs a MariaDB 11.8 check before production.
START TRANSACTION;
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES ('accounting_admin', 'academic_term.manage', 1)
ON DUPLICATE KEY UPDATE module_key = VALUES(module_key);
COMMIT;
