-- CORE SMS2 DATABASE ONLY. Revoke Accounting Admin access to the AUB
-- reconciliation page; Accounting Officer remains the operational owner.
-- Review/backup the Core role_permissions data before applying.

UPDATE role_permissions
SET granted = 0
WHERE role_key = 'accounting_admin'
  AND module_key = 'payment.reconciliation.view';

-- Validation (read only): an existing Admin row must now show granted = 0.
SELECT role_key, module_key, granted
FROM role_permissions
WHERE role_key = 'accounting_admin'
  AND module_key = 'payment.reconciliation.view';
