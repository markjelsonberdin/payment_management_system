-- FS-T5b rollback: remove the academic_term.manage explicit grant. CORE SMS2 DATABASE ONLY.
-- Removes only the one row this migration adds. Effect: accounting_admin loses academic_term.manage
-- (the key is on the explicit-grant list, so an absent row means DENIED), and the Academic Terms tab
-- refuses every request with 403. No other permission changes.
-- Deleting the row is also safe if an administrator later revoked it (granted = 0): absent and
-- revoked give the same result for an explicit-grant key. Roll back the application code first,
-- or the tab stays visible but unusable.
START TRANSACTION;
DELETE FROM role_permissions
WHERE role_key = 'accounting_admin' AND module_key = 'academic_term.manage';
COMMIT;
