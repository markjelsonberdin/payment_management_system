<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierSaleVoidService.php';

$checks = 0;
function cashierVoidCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
}
function cashierVoidExpect(CashierSaleVoidService $service, string $code, callable $work, string $message): void
{
    try {
        $work();
        cashierVoidCheck(false, $message . ' (no exception)');
    } catch (CashierSaleVoidException $e) {
        cashierVoidCheck($e->errorCode === $code, $message);
    }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE students (student_id INTEGER PRIMARY KEY, student_number TEXT, full_name TEXT)");
$pdo->exec("CREATE TABLE cashier_transactions (cashier_transaction_id INTEGER PRIMARY KEY, cashier_user_id INTEGER NOT NULL, transaction_type TEXT, status TEXT)");
$pdo->exec("CREATE TABLE cash_sales (
    cash_sale_id INTEGER PRIMARY KEY,
    student_id INTEGER NOT NULL,
    cashier_id INTEGER NOT NULL,
    cashier_transaction_id INTEGER NOT NULL,
    receipt_number TEXT NOT NULL,
    total_amount NUMERIC NOT NULL,
    sale_status TEXT NOT NULL,
    sold_at TEXT NOT NULL
)");
$pdo->exec("CREATE TABLE cash_sale_items (
    cash_sale_line_id INTEGER PRIMARY KEY,
    cash_sale_id INTEGER NOT NULL,
    item_name_snapshot TEXT NOT NULL,
    variant_name_snapshot TEXT NULL,
    quantity INTEGER NOT NULL,
    unit_price_snapshot NUMERIC NOT NULL,
    line_total NUMERIC NOT NULL
)");
$pdo->exec("CREATE TABLE cashier_sale_void_requests (
    request_id INTEGER PRIMARY KEY AUTOINCREMENT,
    original_cash_sale_id INTEGER NOT NULL,
    original_cash_sale_line_id INTEGER NOT NULL,
    original_cashier_transaction_id INTEGER NOT NULL,
    requesting_cashier_user_id INTEGER NOT NULL,
    quantity_snapshot INTEGER NOT NULL,
    unit_price_snapshot NUMERIC NOT NULL,
    refund_total NUMERIC NOT NULL,
    item_name_snapshot TEXT NOT NULL,
    variant_name_snapshot TEXT NULL,
    reason TEXT NOT NULL,
    status TEXT NOT NULL,
    approved_by INTEGER,
    approved_at TEXT,
    rejected_by INTEGER,
    rejected_at TEXT,
    decision_note TEXT,
    decision_correlation_id TEXT,
    executed_by INTEGER,
    execution_correlation_id TEXT,
    cashier_sale_void_id INTEGER,
    executed_at TEXT,
    correlation_id TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("CREATE TABLE cashier_sale_voids (
    cashier_sale_void_id INTEGER PRIMARY KEY AUTOINCREMENT,
    original_cashier_transaction_id INTEGER NOT NULL,
    original_cash_sale_id INTEGER NOT NULL,
    cashier_user_id INTEGER NOT NULL,
    refund_slip_number TEXT NOT NULL,
    refund_total NUMERIC NOT NULL,
    cash_refunded NUMERIC NOT NULL,
    reason TEXT NOT NULL,
    idempotency_key TEXT NOT NULL,
    correlation_id TEXT NOT NULL,
    status TEXT NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    completed_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("CREATE TABLE cash_sale_line_reversals (
    cash_sale_line_reversal_id INTEGER PRIMARY KEY AUTOINCREMENT,
    cashier_sale_void_id INTEGER NOT NULL,
    original_cash_sale_line_id INTEGER NOT NULL UNIQUE,
    original_cash_sale_id INTEGER NOT NULL,
    quantity_snapshot INTEGER NOT NULL,
    unit_price_snapshot NUMERIC NOT NULL,
    refunded_line_total NUMERIC NOT NULL,
    item_name_snapshot TEXT NOT NULL,
    variant_name_snapshot TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("CREATE TABLE payment_audit_outbox (
    audit_outbox_id INTEGER PRIMARY KEY AUTOINCREMENT,
    correlation_id TEXT NOT NULL UNIQUE,
    request_fingerprint TEXT NOT NULL,
    action TEXT NOT NULL,
    module_key TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER,
    detail TEXT NOT NULL,
    before_state TEXT,
    after_state TEXT,
    committed_result TEXT NOT NULL,
    actor_user_id INTEGER,
    actor_user_name TEXT,
    actor_role_key TEXT,
    actor_ip_address TEXT,
    actor_user_agent TEXT,
    delivery_status TEXT DEFAULT 'Pending',
    attempt_count INTEGER DEFAULT 0,
    next_attempt_at TEXT,
    last_attempt_at TEXT,
    delivered_at TEXT,
    core_activity_log_id INTEGER,
    last_error TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
$pdo->exec("INSERT INTO students VALUES (1,'2026-0001','Test Student')");
$pdo->exec("INSERT INTO cashier_transactions VALUES (10,101,'SCHOOL_SALE','Completed'),(11,101,'MIXED','Completed'),(12,101,'FEE_PAYMENT','Completed'),(13,101,'SCHOOL_SALE','Completed'),(14,101,'SCHOOL_SALE','Completed'),(15,101,'SCHOOL_SALE','Completed')");
$pdo->exec("INSERT INTO cash_sales VALUES (20,1,101,10,'OR-1001',300,'Completed','2026-12-14 10:00:00'),(21,1,101,11,'OR-1002',100,'Completed','2026-12-14 10:05:00'),(22,1,101,12,'OR-1003',100,'Completed','2026-12-14 10:10:00'),(23,1,101,13,'OR-1004',100,'Completed','2026-12-14 10:15:00'),(24,1,101,14,'OR-1005',200,'Completed','2026-12-14 10:20:00'),(25,1,101,15,'OR-1006',100,'Completed','2026-12-14 10:25:00')");
$pdo->exec("INSERT INTO cash_sale_items VALUES (30,20,'School Uniform','PE Shirt',2,150,300),(31,21,'Mixed transaction item',NULL,1,100,100),(32,22,'Academic Fee Item',NULL,1,100,100),(33,23,'Reference Book','Hardcover',1,100,100),(34,24,'Damaged Snapshot Item',NULL,2,150,200),(35,25,'Test Audit Rollback Item',NULL,1,100,100)");
$outbox = new PaymentAuditOutboxService($pdo);
$service = new CashierSaleVoidService($pdo, $outbox);

$request = $service->request(30, 101, 'Student returned the uniform.');
cashierVoidCheck($request['status'] === 'Pending', 'Cashier request starts Pending');
cashierVoidCheck($request['audit_status'] === 'pending', 'Request audit event is durably queued with the mutation');
cashierVoidCheck((int) $pdo->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn() === 1, 'Request and audit outbox row commit together');
cashierVoidCheck((int) $request['requesting_cashier_user_id'] === 101, 'Request records the requesting Cashier');
cashierVoidCheck(count(array_filter($service->availableLines(101), static fn(array $line): bool => (int) $line['cash_sale_line_id'] === 34)) === 0, 'Invalid full-line amount snapshot is not shown as eligible');
cashierVoidCheck((float) $request['refund_total'] === 300.0, 'Request snapshots the full line refund amount');
cashierVoidCheck($request['variant_name_snapshot'] === 'PE Shirt', 'Request preserves the original variant snapshot');
$duplicate = $service->request(30, 101, 'Duplicate click');
cashierVoidCheck((int) $duplicate['request_id'] === (int) $request['request_id'] && !empty($duplicate['duplicate_request']), 'Duplicate request reuses the active request without creating another');
cashierVoidCheck((int) $pdo->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn() === 1, 'Duplicate request does not create a duplicate audit event');

cashierVoidExpect($service, 'MAKER_CANNOT_APPROVE', fn() => $service->decide((int) $request['request_id'], 101, true), 'Cashier cannot approve own void request');
cashierVoidExpect($service, 'VOID_APPROVAL_REQUIRED', fn() => $service->execute((int) $request['request_id'], 101), 'Cashier cannot execute before Manager approval');
cashierVoidExpect($service, 'REJECTION_NOTE_REQUIRED', fn() => $service->decide((int) $request['request_id'], 202, false), 'Manager rejection requires a reason');

$approved = $service->decide((int) $request['request_id'], 202, true, 'Verified original sale and returned item.');
cashierVoidCheck($approved['status'] === 'Approved' && (int) $approved['approved_by'] === 202, 'Manager approval records decision and approver');
cashierVoidCheck((string) $approved['decision_correlation_id'] !== '', 'Manager decision has its own correlation ID');
cashierVoidCheck((int) $pdo->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn() === 2, 'Manager decision and audit outbox row commit together');
cashierVoidExpect($service, 'VOID_REQUEST_ALREADY_DECIDED', fn() => $service->decide((int) $request['request_id'], 203, true), 'Duplicate Manager decision is rejected');
cashierVoidExpect($service, 'VOID_EXECUTOR_MISMATCH', fn() => $service->execute((int) $request['request_id'], 102), 'Only the requesting Cashier may execute the approved refund');

$executed = $service->execute((int) $request['request_id'], 101);
cashierVoidCheck($executed['status'] === 'Executed' && (int) $executed['executed_by'] === 101, 'Requesting Cashier executes after approval');
cashierVoidCheck((string) $executed['execution_correlation_id'] !== '', 'Refund execution has its own correlation ID');
cashierVoidCheck((int) $pdo->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn() === 3, 'Refund execution and audit outbox row commit together');
cashierVoidCheck((int) $executed['cashier_sale_void_id'] === 1, 'Execution links the immutable refund header');
cashierVoidCheck(str_starts_with((string) $executed['refund_slip_number'], 'VOID-'), 'Execution generates a unique refund slip reference');
cashierVoidCheck((int) $pdo->query('SELECT COUNT(*) FROM cashier_sale_voids')->fetchColumn() === 1, 'Exactly one refund header is recorded');
cashierVoidCheck((int) $pdo->query('SELECT COUNT(*) FROM cash_sale_line_reversals')->fetchColumn() === 1, 'Exactly one immutable full-line reversal is recorded');
cashierVoidCheck($pdo->query('SELECT variant_name_snapshot FROM cash_sale_line_reversals')->fetchColumn() === 'PE Shirt', 'Immutable reversal preserves the original variant snapshot');
$cashRefunded = (string) $pdo->query('SELECT cash_refunded FROM cashier_sale_voids')->fetchColumn();
$originalLineTotal = (string) $pdo->query('SELECT line_total FROM cash_sale_items WHERE cash_sale_line_id=30')->fetchColumn();
cashierVoidCheck($cashRefunded === $originalLineTotal, 'Cash refund equals the full original line total using decimal-safe values');
$retry = $service->execute((int) $request['request_id'], 101);
cashierVoidCheck((int) $retry['cashier_sale_void_id'] === (int) $executed['cashier_sale_void_id'], 'Repeated execution is idempotent and does not create a second refund');
cashierVoidCheck(!empty($retry['duplicate_execution']), 'Repeated execution is marked as an idempotent retry for audit deduplication');
cashierVoidCheck((int) $pdo->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn() === 3, 'Idempotent execution retry does not create a duplicate audit event');
$remainingLines = $service->availableLines(101);
cashierVoidCheck(count(array_filter($remainingLines, static fn(array $line): bool => (int) $line['cash_sale_line_id'] === 30)) === 0, 'Executed line is no longer eligible for another request');

cashierVoidExpect($service, 'SALE_NOT_VOIDABLE', fn() => $service->request(31, 101, 'Mixed transactions are excluded.'), 'Mixed academic/payment transaction cannot be voided');
cashierVoidExpect($service, 'SALE_NOT_VOIDABLE', fn() => $service->request(32, 101, 'Academic fee transactions are excluded.'), 'Pure academic fee transaction cannot be voided');
cashierVoidExpect($service, 'SALE_LINE_AMOUNT_INVALID', fn() => $service->request(34, 101, 'Amount snapshot is inconsistent.'), 'Inconsistent full-line amount snapshots block the refund');
cashierVoidCheck(count($service->requests(101, false)) === 1, 'Cashier can list only their own void request');
cashierVoidCheck(count($service->requests(202, true)) === 1, 'Manager queue can list the request');
$rejectRequest = $service->request(33, 101, 'Wrong item selected at checkout.');
$rejected = $service->decide((int) $rejectRequest['request_id'], 202, false, 'The original receipt does not support this request.');
cashierVoidCheck($rejected['status'] === 'Rejected', 'Manager can reject with a recorded reason');
cashierVoidCheck((string) $rejected['decision_correlation_id'] !== '', 'Manager rejection has its own correlation ID');
$eligibleAfterReject = $service->availableLines(101);
cashierVoidCheck(count(array_filter($eligibleAfterReject, static fn(array $line): bool => (int) $line['cash_sale_line_id'] === 33)) === 1, 'Rejected request makes the unrefunded sale line eligible for a new request');
$retryRequest = $service->request(33, 101, 'Corrected request with receipt evidence.');
cashierVoidCheck((int) $retryRequest['request_id'] !== (int) $rejectRequest['request_id'] && $retryRequest['status'] === 'Pending', 'Cashier may submit a new request after a prior rejection');
cashierVoidCheck((int) $pdo->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn() === 6, 'Each committed request/decision/execution has one durable outbox event');
$pdo->exec("CREATE TRIGGER fail_void_audit BEFORE INSERT ON payment_audit_outbox BEGIN SELECT RAISE(ABORT, 'simulated outbox failure'); END");
$beforeRequests = (int) $pdo->query('SELECT COUNT(*) FROM cashier_sale_void_requests')->fetchColumn();
cashierVoidExpect($service, 'VOID_REQUEST_FAILED', fn() => $service->request(35, 101, 'Audit failure must roll back the request.'), 'Outbox insert failure aborts the Cashier request');
cashierVoidCheck((int) $pdo->query('SELECT COUNT(*) FROM cashier_sale_void_requests')->fetchColumn() === $beforeRequests, 'Business request rolls back when durable audit insert fails');
cashierVoidCheck((int) $pdo->query('SELECT COUNT(*) FROM payment_audit_outbox')->fetchColumn() === 6, 'Failed request leaves no orphan audit outbox row');
$pdo->exec('DROP TRIGGER fail_void_audit');

cashierVoidCheck(paymentRoleAllowsPermission('accounting_manager', 'cashier.void.approve'), 'Manager has void approval role ceiling');
cashierVoidCheck(paymentPermissionDecision('accounting_manager', 'cashier.void.approve', true), 'Explicit Manager void approval grant is accepted');
cashierVoidCheck(!paymentPermissionDecision('cashier', 'cashier.void.approve', true), 'A stale database grant cannot elevate Cashier to Manager approval');
cashierVoidCheck(paymentRoleAllowsPermission('cashier', 'cashier.void.request'), 'Cashier can request a void');
cashierVoidCheck(paymentRoleAllowsPermission('cashier', 'cashier.void.execute'), 'Cashier can execute own approved void');
cashierVoidCheck(!paymentRoleAllowsPermission('accounting_manager', 'cashier.void.execute'), 'Manager cannot execute Cashier refunds');
cashierVoidCheck(!paymentRoleAllowsPermission('cashier', 'cashier.void.approve'), 'Cashier cannot approve void requests');
cashierVoidCheck(!paymentRoleAllowsPermission('accounting_admin', 'cashier.void.approve'), 'Accounting Admin cannot approve void requests');
cashierVoidCheck(!paymentRoleAllowsPermission('mis_admin', 'cashier.void.approve'), 'MIS Admin cannot approve void requests');
cashierVoidCheck(!paymentRoleAllowsPermission('accounting_officer', 'cashier.void.approve'), 'Accounting Officer cannot approve void requests');
cashierVoidCheck(!paymentRoleAllowsPermission('accounting_officer', 'cashier.void.request'), 'Accounting Officer cannot request cashier refunds');
cashierVoidCheck(!paymentRoleAllowsPermission('accounting_manager', 'cashier.void.request'), 'Manager cannot submit a Cashier void request');
cashierVoidCheck(!paymentRoleAllowsPermission('student', 'cashier.void.approve'), 'Student cannot approve Cashier void requests');
cashierVoidCheck(!paymentPermissionDecision('cashier', 'cashier.void.request', null), 'Cashier void request requires explicit Core grant');
cashierVoidCheck(paymentPermissionDecision('cashier', 'cashier.void.request', true), 'Explicit Cashier request grant is accepted');
$voidServiceSource = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/CashierSaleVoidService.php');
cashierVoidCheck(!str_contains($voidServiceSource, '(float)') && !str_contains($voidServiceSource, 'round('), 'Refund service uses decimal strings and database decimal arithmetic, not floating-point money calculations');

$api = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/cashier/school-sale-voids.php');
$managerPage = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting_manager/dashboard.php');
$cashierPage = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/cashier/school-sale-void-requests.php');
$security = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/PaymentSecurityMonitoringService.php');
$permissionMigration = (string) file_get_contents(ROOT_PATH . '/modules/payment/database/migrations/accounting-manager-bulk-approval.sql');
$voidMigration = (string) file_get_contents(ROOT_PATH . '/modules/payment/database/migrations/cashier-sale-void-approval-migration.sql');
cashierVoidCheck(str_contains($api, "paymentEffectivePermission(getCurrentUserRoleKey(), \$permission)"), 'Void API checks server-side permission for every action');
cashierVoidCheck(str_contains($api, "CashierSaleVoidService::enabled()"), 'Void API is feature-flagged off by default');
cashierVoidCheck(str_contains($managerPage, "requirePaymentPermission('cashier.void.approve')"), 'Manager dashboard checks void approval permission');
cashierVoidCheck(str_contains($cashierPage, "requirePaymentPermission('cashier.void.execute')"), 'Cashier page checks execution permission');
cashierVoidCheck(str_contains($security, "'cashier_sale_void_executed' =>"), 'Void execution is classified in security monitoring');
cashierVoidCheck(str_contains($permissionMigration, "('accounting_manager', 'cashier.void.approve', 1)") && str_contains($permissionMigration, "('cashier', 'cashier.void.execute', 1)"), 'Core migration grants Manager approval and Cashier execution only');
cashierVoidCheck(str_contains($voidMigration, 'c4_assert_cashier_void_approval_prerequisites') && str_contains($voidMigration, 'CREATE TABLE IF NOT EXISTS cashier_sale_void_requests'), 'Void request schema fails closed until C4 prerequisites exist');

echo "PASS: {$checks} Cashier School Sale void approval checks.\n";
