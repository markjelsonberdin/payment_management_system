-- SMS2 Core authentication database. Additive, idempotent authority migration.
-- Review on a backup-backed development/test database before deployment.
INSERT INTO roles (role_key, label, description, is_system)
VALUES (
  'accounting_manager',
  'Accounting Manager',
  'Managerial approval authority for managed Bulk Billing runs and Cashier item-void requests',
  1
)
ON DUPLICATE KEY UPDATE
  label = VALUES(label),
  description = VALUES(description),
  is_system = VALUES(is_system);

-- Manager dashboard visibility and approval authority.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('accounting_manager', 'payment', 1),
  ('accounting_manager', 'billing.bulk.view', 1),
  ('accounting_manager', 'billing.bulk.approve', 1)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

-- Explicitly revoke the old, incorrect Accounting Admin approval grant.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES ('accounting_admin', 'billing.bulk.approve', 0)
ON DUPLICATE KEY UPDATE granted = 0;

-- Defense in depth: no other Payment role receives the approval permission.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('accounting_officer', 'billing.bulk.approve', 0),
  ('cashier', 'billing.bulk.approve', 0),
  ('mis_admin', 'billing.bulk.approve', 0)
ON DUPLICATE KEY UPDATE granted = 0;

-- Verify the final authority assignment before considering deployment complete.
SELECT role_key, module_key, granted
FROM role_permissions
WHERE module_key = 'billing.bulk.approve'
ORDER BY role_key;
