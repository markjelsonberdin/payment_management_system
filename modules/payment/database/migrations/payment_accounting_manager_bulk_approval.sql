-- SMS2 AUTHENTICATION / CORE DATABASE ONLY.
-- PREPARE ONLY: review current role assignments and back up the database before applying.
-- This grants Bulk Billing approval to Accounting Manager and removes it from Accounting Admin.
-- It does not touch Payment ledger rows, billing runs, student balances, or payment transactions.

START TRANSACTION;

INSERT INTO roles (role_key, label, description, is_system)
VALUES (
  'accounting_manager',
  'Accounting Manager',
  'Accounting supervision: approve managed Bulk Billing runs and review accounting reports',
  1
)
ON DUPLICATE KEY UPDATE
  label = VALUES(label),
  description = VALUES(description),
  is_system = VALUES(is_system);

-- Enable the Payment module and the exact capabilities required for the approval queue.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('accounting_manager', 'payment', 1),
  ('accounting_manager', 'billing.bulk.view', 1),
  ('accounting_manager', 'billing.bulk.approve', 1),
  ('accounting_manager', 'report.view', 1)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

-- OR-05: Accounting Admin is not the Bulk Billing approver.
UPDATE role_permissions
SET granted = 0
WHERE role_key = 'accounting_admin'
  AND module_key IN ('billing.bulk.approve', 'payment.managed_bulk_approve');

COMMIT;

-- POST-APPLY VALIDATION (run separately):
-- SELECT role_key, label FROM roles WHERE role_key = 'accounting_manager';
-- SELECT role_key, module_key, granted FROM role_permissions
-- WHERE role_key IN ('accounting_manager','accounting_admin')
--   AND module_key IN ('payment','billing.bulk.view','billing.bulk.approve','payment.managed_bulk_approve','report.view')
-- ORDER BY role_key, module_key;
--
-- Expected: accounting_manager has payment, billing.bulk.view, billing.bulk.approve, report.view.
-- Expected: accounting_admin has billing.bulk.approve explicitly revoked (granted=0).
-- Existing Accounting Manager accounts, if any, must be reviewed before production rollout.
