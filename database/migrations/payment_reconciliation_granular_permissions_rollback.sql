-- Phase 3C: Rollback Granular Bank Reconciliation RBAC Permissions (Core DB)
DELETE FROM `role_permissions`
WHERE `module_key` IN (
    'payment.reconciliation.complete',
    'payment.reconciliation.reopen',
    'payment.reconciliation.unlink',
    'payment.reconciliation.not_applicable'
);
