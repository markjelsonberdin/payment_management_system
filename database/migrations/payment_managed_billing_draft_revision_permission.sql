-- SMS2 Core DB: narrow server-side authority for Accounting Officer Draft revisions.
-- PREPARE ONLY. Review and apply to an isolated Core _test database first.
INSERT INTO role_permissions (role_key, module_key, granted)
VALUES
    ('accounting_officer', 'billing.bulk.revise', 1),
    ('accounting_manager', 'billing.bulk.revise', 0),
    ('accounting_admin', 'billing.bulk.revise', 0),
    ('cashier', 'billing.bulk.revise', 0),
    ('mis_admin', 'billing.bulk.revise', 0),
    ('student', 'billing.bulk.revise', 0)
ON DUPLICATE KEY UPDATE granted = VALUES(granted);

SELECT role_key, module_key, granted
FROM role_permissions
WHERE module_key = 'billing.bulk.revise'
ORDER BY role_key;
