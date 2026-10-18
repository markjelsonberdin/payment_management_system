-- Hostforge Core database audit. SELECT only; no secrets or personal account data.
-- Run each section independently. Confirm columns before running table queries.
SELECT DATABASE() AS selected_database, VERSION() AS server_version;
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
AND TABLE_NAME IN ('users','roles','role_permissions','activity_logs','system_settings')
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- Run only after confirming these columns above.
SELECT role_key, label, description FROM roles
WHERE role_key IN ('mis_admin','accounting_admin','accounting_officer','cashier','finance','payment_admin') ORDER BY role_key;
SELECT role_key, module_key, granted FROM role_permissions
WHERE role_key IN ('mis_admin','accounting_admin','accounting_officer','cashier','finance','payment_admin') ORDER BY role_key,module_key;
SELECT role_key,status,COUNT(*) AS account_count FROM users
WHERE role_key IN ('mis_admin','accounting_admin','accounting_officer','cashier','finance','payment_admin')
GROUP BY role_key,status ORDER BY role_key,status;

-- Aggregate coverage only; excludes potentially sensitive audit detail/payloads.
SELECT action,COUNT(*) AS event_count FROM activity_logs
WHERE module_key='payment' AND (action LIKE '%role%' OR action LIKE '%user%' OR action LIKE '%personnel%')
GROUP BY action ORDER BY action;
-- Session revocation and audit durability require separate deployed app validation.
