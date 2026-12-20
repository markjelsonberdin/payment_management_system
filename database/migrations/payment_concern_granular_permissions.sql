-- Phase 3B: Granular Payment Concern RBAC Permissions (Core DB)
-- Additive and idempotent. Preserves all legacy payment.concern.* grants.
INSERT INTO `role_permissions` (`role_key`, `module_key`, `granted`) VALUES
('accounting_officer', 'payment_concern.view', 1),
('accounting_officer', 'payment_concern.review', 1),
('accounting_officer', 'payment_concern.verify', 1),
('accounting_officer', 'payment_concern.request_information', 1),
('accounting_officer', 'payment_concern.resolve', 1),
('accounting_officer', 'payment_concern.reject', 1),
('accounting_officer', 'payment_concern.reassign', 1),
('accounting_officer', 'payment_concern.escalate', 1),
('accounting_officer', 'payment_concern.financial_correction', 1),
('accounting_officer', 'payment_concern.bank_link', 1),
('accounting_admin', 'payment_concern.availability.override', 1),
('accounting_manager', 'payment_concern.view', 1)
ON DUPLICATE KEY UPDATE `granted` = VALUES(`granted`);
