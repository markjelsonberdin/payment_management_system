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

-- Manager financial oversight/exports, Bulk Billing approval, and Cashier item-void approval authority.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('accounting_manager', 'payment', 1),
  ('accounting_manager', 'billing.bulk.view', 1),
  ('accounting_manager', 'billing.bulk.approve', 1),
  ('accounting_manager', 'cashier.void.approve', 1),
  ('accounting_manager', 'report.view', 1),
  ('accounting_manager', 'report.export', 1),
  ('accounting_manager', 'ledger.view', 1),
  ('accounting_manager', 'ledger.export', 1),
  ('accounting_manager', 'ar.view', 1)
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

-- Cashier may request and execute only their own approved full-line School Sale refunds.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('cashier', 'cashier.void.request', 1),
  ('cashier', 'cashier.void.execute', 1)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

-- Explicitly deny cross-role void authority, even if stale grants exist.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
  ('accounting_manager', 'cashier.void.request', 0),
  ('accounting_manager', 'cashier.void.execute', 0),
  ('accounting_admin', 'cashier.void.approve', 0),
  ('accounting_admin', 'cashier.void.request', 0),
  ('accounting_admin', 'cashier.void.execute', 0),
  ('accounting_officer', 'cashier.void.approve', 0),
  ('accounting_officer', 'cashier.void.request', 0),
  ('accounting_officer', 'cashier.void.execute', 0),
  ('cashier', 'cashier.void.approve', 0),
  ('mis_admin', 'cashier.void.approve', 0),
  ('mis_admin', 'cashier.void.request', 0),
  ('mis_admin', 'cashier.void.execute', 0),
  ('student', 'cashier.void.approve', 0),
  ('student', 'cashier.void.request', 0),
  ('student', 'cashier.void.execute', 0)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

-- Verify the final authority assignment before considering deployment complete.
SELECT role_key, module_key, granted
FROM role_permissions
WHERE module_key IN ('billing.bulk.approve','cashier.void.approve','cashier.void.request','cashier.void.execute')
ORDER BY role_key;
