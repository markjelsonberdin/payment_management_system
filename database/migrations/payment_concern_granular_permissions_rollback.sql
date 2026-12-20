-- Phase 3B: Rollback Granular Payment Concern RBAC Permissions (Core DB)
DELETE FROM `role_permissions`
WHERE `module_key` IN (
    'payment_concern.view',
    'payment_concern.review',
    'payment_concern.verify',
    'payment_concern.request_information',
    'payment_concern.resolve',
    'payment_concern.reject',
    'payment_concern.reassign',
    'payment_concern.escalate',
    'payment_concern.financial_correction',
    'payment_concern.bank_link',
    'payment_concern.availability.override'
);
