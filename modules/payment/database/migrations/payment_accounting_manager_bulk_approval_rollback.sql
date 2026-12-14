-- SMS2 AUTHENTICATION / CORE DATABASE ONLY.
-- PREPARE ONLY: inspect assignments and back up before applying.
-- This revokes Manager approval capabilities. It deletes the role definition only
-- when no user account is currently assigned to accounting_manager.
START TRANSACTION;

UPDATE role_permissions
SET granted = 0
WHERE role_key = 'accounting_manager'
  AND module_key IN ('payment','billing.bulk.view','billing.bulk.approve','report.view');

UPDATE role_permissions
SET granted = 0
WHERE role_key = 'accounting_admin'
  AND module_key IN ('billing.bulk.approve','payment.managed_bulk_approve');

DELETE FROM roles
WHERE role_key = 'accounting_manager'
  AND NOT EXISTS (SELECT 1 FROM users WHERE users.role_key = roles.role_key);

COMMIT;

-- If an Accounting Manager account exists, the role row is intentionally retained.
-- Reassign/deactivate that account through the approved MIS personnel workflow first.
