-- FS-T5b validation: academic_term.manage explicit grant. READ ONLY. CORE SMS2 DATABASE ONLY.
-- Expected after the migration: exactly one row, accounting_admin, granted = 1
-- (or granted = 0 if an administrator had already revoked it before the migration).
SELECT role_key, module_key, granted, updated_at
FROM role_permissions
WHERE module_key = 'academic_term.manage'
ORDER BY role_key;

-- No other role may hold the key (FS-08: Fee Setup is Accounting Admin only). Must return 0.
SELECT COUNT(*) AS other_roles_with_key
FROM role_permissions
WHERE module_key = 'academic_term.manage' AND role_key <> 'accounting_admin';

-- Still no duplicates. Must return no rows.
SELECT role_key, module_key, COUNT(*) AS duplicate_count
FROM role_permissions GROUP BY role_key, module_key HAVING COUNT(*) > 1;
