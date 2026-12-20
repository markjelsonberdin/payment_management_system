<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/ManagedBillingRunService.php';

$checks = 0;
function managerApprovalCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE billing_runs (
    run_id INTEGER PRIMARY KEY,
    status TEXT NOT NULL,
    initiated_by INTEGER NOT NULL,
    approved_by INTEGER NULL,
    approved_at TEXT NULL
)");
$pdo->exec("CREATE TABLE billing_run_fee_versions (
    run_fee_version_id INTEGER PRIMARY KEY,
    run_id INTEGER NOT NULL,
    fee_version_id INTEGER NOT NULL
)");
$pdo->exec("CREATE TABLE billing_run_assignments (
    assignment_id INTEGER PRIMARY KEY,
    run_id INTEGER NOT NULL,
    student_number TEXT,
    student_full_name TEXT,
    status TEXT
)");
$pdo->exec("INSERT INTO billing_runs (run_id,status,initiated_by) VALUES (1,'Draft',101),(2,'Approved',102),(3,'Completed',103)");
$pdo->exec("INSERT INTO billing_run_assignments (assignment_id,run_id,status) VALUES (1,1,'Failed')");
$service = new ManagedBillingRunService($pdo);

try {
    $service->approve(1, 101);
    managerApprovalCheck(false, 'Maker approved own run');
} catch (ManagedBillingRunException $e) {
    managerApprovalCheck($e->errorCode === 'MAKER_CANNOT_APPROVE', 'Maker self-approval must be rejected');
}
managerApprovalCheck($pdo->query("SELECT status FROM billing_runs WHERE run_id=1")->fetchColumn() === 'Draft', 'Self-approval must not mutate run state');

try {
    $service->retry(1);
    managerApprovalCheck(false, 'Unapproved Draft run was allowed to enter retry/reconcile');
} catch (ManagedBillingRunException $e) {
    managerApprovalCheck($e->errorCode === 'RUN_APPROVAL_REQUIRED', 'Retry fails closed until a Manager has approved the run');
}
managerApprovalCheck($pdo->query("SELECT status FROM billing_runs WHERE run_id=1")->fetchColumn() === 'Draft', 'Retry must not change an unapproved Draft run state');
managerApprovalCheck($pdo->query("SELECT status FROM billing_run_assignments WHERE assignment_id=1")->fetchColumn() === 'Failed', 'Retry must not requeue assignments before approval');

$approved = $service->approve(1, 202);
managerApprovalCheck($approved['run']['status'] === 'Approved', 'Manager approval advances Draft to Approved');
managerApprovalCheck((int) $approved['run']['approved_by'] === 202, 'Approver identity is persisted');
managerApprovalCheck((string) $approved['run']['approved_at'] !== '', 'Approval timestamp is persisted');

try {
    $service->approve(1, 303);
    managerApprovalCheck(false, 'Duplicate approval accepted');
} catch (ManagedBillingRunException $e) {
    managerApprovalCheck($e->errorCode === 'RUN_ALREADY_APPROVED', 'Duplicate approval is safely rejected');
}
try {
    $service->approve(2, 303);
    managerApprovalCheck(false, 'Already approved run accepted a second approval');
} catch (ManagedBillingRunException $e) {
    managerApprovalCheck($e->errorCode === 'RUN_ALREADY_APPROVED', 'Approved run cannot be approved again');
}
try {
    $service->approve(99, 202);
    managerApprovalCheck(false, 'Unknown run accepted');
} catch (ManagedBillingRunException $e) {
    managerApprovalCheck($e->errorCode === 'RUN_NOT_FOUND', 'Unknown run is rejected');
}

managerApprovalCheck(paymentRoleAllowsPermission('accounting_manager', 'billing.bulk.approve'), 'Accounting Manager has approval role ceiling');
managerApprovalCheck(!paymentPermissionDecision('accounting_manager', 'billing.bulk.approve', null), 'Manager approval fails closed without an explicit Core grant');
managerApprovalCheck(paymentPermissionDecision('accounting_manager', 'billing.bulk.approve', true), 'Explicit Manager approval grant is accepted');
managerApprovalCheck(!paymentPermissionDecision('accounting_admin', 'billing.bulk.approve', true), 'A database grant cannot elevate Accounting Admin beyond its role ceiling');
managerApprovalCheck(!paymentRoleAllowsPermission('accounting_admin', 'billing.bulk.approve'), 'Accounting Admin cannot approve bulk runs');
managerApprovalCheck(!paymentRoleAllowsPermission('accounting_officer', 'billing.bulk.approve'), 'Accounting Officer cannot approve bulk runs');
managerApprovalCheck(!paymentRoleAllowsPermission('mis_admin', 'billing.bulk.approve'), 'MIS Admin cannot approve bulk runs');
managerApprovalCheck(paymentRoleAllowsPermission('accounting_manager', 'report.view'), 'Accounting Manager can view financial reports');
managerApprovalCheck(paymentPermissionDecision('accounting_manager', 'report.export', true), 'Explicit Manager financial report export grant is accepted');
managerApprovalCheck(paymentRoleAllowsPermission('accounting_manager', 'ledger.view'), 'Accounting Manager can view transaction history');
managerApprovalCheck(paymentPermissionDecision('accounting_manager', 'ledger.export', true), 'Explicit Manager transaction export grant is accepted');
managerApprovalCheck(paymentRoleAllowsPermission('accounting_manager', 'ar.view'), 'Accounting Manager can review receivables');
managerApprovalCheck(paymentRoleAllowsPermission('accounting_admin', 'fee.activate'), 'Accounting Admin retains Fee Version activation');
managerApprovalCheck(!paymentRoleAllowsPermission('accounting_manager', 'fee.activate'), 'Manager does not inherit Fee Version activation');

$api = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/managed-billing-runs.php');
$page = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting_manager/dashboard.php');
$auth = (string) file_get_contents(ROOT_PATH . '/includes/authentication.php');
managerApprovalCheck(str_contains($api, "paymentEffectivePermission(getCurrentUserRoleKey(), 'billing.bulk.approve')"), 'Approval API checks the dedicated permission server-side');
managerApprovalCheck(str_contains($api, "'approve' => " . '$service->approve'), 'Approval API calls the service transition');
managerApprovalCheck(str_contains($page, "requirePaymentPermission('billing.bulk.approve')"), 'Manager page checks approval authority server-side');
managerApprovalCheck(str_contains($page, 'collection-reporting-analytics.php') && str_contains($page, 'payment-history-ledger-system.php'), 'Manager dashboard links to permission-guarded financial reports and transaction history');
managerApprovalCheck(str_contains($auth, "'billing.bulk.approve',"), 'Bulk approval requires an explicit database grant');
$security = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/PaymentSecurityMonitoringService.php');
managerApprovalCheck(str_contains($security, "'managed_bulk_approve' =>") && str_contains($security, "'accounting_manager'"), 'Manager approval is visible in security monitoring');

echo "PASS: {$checks} Accounting Manager Bulk Billing approval checks.\n";
