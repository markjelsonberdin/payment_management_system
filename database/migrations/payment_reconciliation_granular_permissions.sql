-- Phase 3C: Granular Bank Reconciliation RBAC Permissions (Core DB)
-- Additive and idempotent. Bundled under accounting_officer (no second-person approval required).
INSERT INTO `role_permissions` (`role_key`, `module_key`, `granted`) VALUES
('accounting_officer', 'payment.reconciliation.view', 1),
('accounting_officer', 'payment.reconciliation.import', 1),
('accounting_officer', 'payment.reconciliation.process', 1),
('accounting_officer', 'payment.reconciliation.complete', 1),
('accounting_officer', 'payment.reconciliation.reopen', 1),
('accounting_officer', 'payment.reconciliation.unlink', 1),
('accounting_officer', 'payment.reconciliation.not_applicable', 1)
ON DUPLICATE KEY UPDATE `granted` = VALUES(`granted`);
