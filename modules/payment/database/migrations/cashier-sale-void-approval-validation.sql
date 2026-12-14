-- Read-only validation for cashier-sale-void-approval-migration.sql.
SELECT 'cashier_sale_void_requests table' AS check_name,
       CASE WHEN COUNT(*) = 1 THEN 'PASS' ELSE 'FAIL' END AS result
FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name = 'cashier_sale_void_requests';

SELECT 'required request columns' AS check_name,
       CASE WHEN COUNT(*) = 21 THEN 'PASS' ELSE 'FAIL' END AS result,
       COUNT(*) AS observed_columns
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name = 'cashier_sale_void_requests'
  AND column_name IN (
    'request_id','original_cash_sale_id','original_cash_sale_line_id',
    'original_cashier_transaction_id','requesting_cashier_user_id',
    'quantity_snapshot','unit_price_snapshot','refund_total',
    'item_name_snapshot','variant_name_snapshot','reason','status',
    'approved_by','approved_at','rejected_by','rejected_at',
    'decision_note','executed_by','cashier_sale_void_id','executed_at',
    'correlation_id'
  );

SELECT 'required request indexes' AS check_name,
       CASE WHEN COUNT(DISTINCT index_name) = 5 THEN 'PASS' ELSE 'FAIL' END AS result,
       GROUP_CONCAT(DISTINCT index_name ORDER BY index_name) AS observed_indexes
FROM information_schema.statistics
WHERE table_schema = DATABASE()
  AND table_name = 'cashier_sale_void_requests'
  AND index_name IN (
    'PRIMARY','uq_cashier_void_request_void',
    'idx_cashier_void_request_line_status',
    'idx_cashier_void_request_requester_status',
    'idx_cashier_void_request_status_created',
    'idx_cashier_void_request_transaction'
  );

SELECT 'required request foreign keys' AS check_name,
       CASE WHEN COUNT(DISTINCT constraint_name) = 4 THEN 'PASS' ELSE 'FAIL' END AS result,
       GROUP_CONCAT(DISTINCT constraint_name ORDER BY constraint_name) AS observed_constraints
FROM information_schema.referential_constraints
WHERE constraint_schema = DATABASE()
  AND constraint_name IN (
    'fk_cashier_void_request_sale',
    'fk_cashier_void_request_line',
    'fk_cashier_void_request_transaction',
    'fk_cashier_void_request_void'
  );

SELECT role_key, module_key, granted
FROM core_auth.role_permissions
WHERE (role_key = 'accounting_manager' AND module_key = 'cashier.void.approve')
   OR (role_key = 'cashier' AND module_key IN ('cashier.void.request','cashier.void.execute'))
   OR (role_key IN ('accounting_admin','accounting_officer','mis_admin','student') AND module_key IN ('cashier.void.approve','cashier.void.request','cashier.void.execute'))
ORDER BY role_key, module_key;
