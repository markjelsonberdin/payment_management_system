-- FS-T5b Core RBAC preflight: academic_term.manage explicit grant. READ ONLY.
-- CORE SMS2 DATABASE ONLY (role_permissions belongs to Core/Identity). No USE statement:
-- run it while connected to the Core database you mean to check.
-- Target checked locally: MariaDB 10.4.32 (XAMPP). Needs a MariaDB 11.8 check before production.
-- Production needs coordination with the Core owner (team lead) at go-live.

-- 1. Which database is this? Must be the Core database, never a Payment database.
SELECT DATABASE() AS connected_database, VERSION() AS server_version;

-- 2. The table and its unique key must exist (the migration relies on uq_role_module).
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'role_permissions'
ORDER BY ORDINAL_POSITION;
SELECT INDEX_NAME, NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS indexed_columns
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'role_permissions'
GROUP BY INDEX_NAME, NON_UNIQUE;

-- 3. The accounting_admin role must exist (fk_perm_role references roles.role_key).
SELECT role_key FROM roles WHERE role_key = 'accounting_admin';

-- 4. Existing rows for the new key. Expected before the migration: none.
--    A row with granted = 0 is an administrator's revocation; the migration keeps it.
SELECT role_key, module_key, granted, updated_at
FROM role_permissions
WHERE module_key = 'academic_term.manage'
ORDER BY role_key;

-- 5. Duplicates or invalid values anywhere in the table (must return no rows).
SELECT role_key, module_key, COUNT(*) AS duplicate_count
FROM role_permissions GROUP BY role_key, module_key HAVING COUNT(*) > 1;
SELECT role_key, module_key, granted FROM role_permissions WHERE granted IS NULL OR granted NOT IN (0, 1);
