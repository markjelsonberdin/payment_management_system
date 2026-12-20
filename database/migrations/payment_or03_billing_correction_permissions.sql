-- SMS2 Core DB: OR-03 correction request and Manager decision permissions.
-- PREPARE ONLY. Apply only to an isolated Core _test database after review.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
    ('accounting_officer', 'billing.correction.request', 1),
    ('accounting_manager', 'billing.correction.view', 1),
    ('accounting_manager', 'billing.correction.approve', 1),
    ('accounting_admin', 'billing.correction.request', 0),
    ('accounting_admin', 'billing.correction.view', 0),
    ('accounting_admin', 'billing.correction.approve', 0),
    ('accounting_officer', 'billing.correction.view', 0),
    ('accounting_officer', 'billing.correction.approve', 0),
    ('cashier', 'billing.correction.request', 0),
    ('cashier', 'billing.correction.view', 0),
    ('cashier', 'billing.correction.approve', 0),
    ('mis_admin', 'billing.correction.request', 0),
    ('mis_admin', 'billing.correction.view', 0),
    ('mis_admin', 'billing.correction.approve', 0),
    ('student', 'billing.correction.request', 0),
    ('student', 'billing.correction.view', 0),
    ('student', 'billing.correction.approve', 0)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

SELECT role_key, module_key, granted
FROM role_permissions
WHERE module_key IN ('billing.correction.request','billing.correction.view','billing.correction.approve')
ORDER BY role_key, module_key;
