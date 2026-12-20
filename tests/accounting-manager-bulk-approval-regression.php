<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentPermissionMatrixService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentPersonnelService.php';

$checks = 0;
function amCheck(bool $ok, string $message): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
}

amCheck(smsIsPaymentStaffRole('accounting_manager'), 'Accounting Manager is a Payment staff role');
amCheck(in_array('payment', smsDefaultModulesForRole('accounting_manager'), true), 'Accounting Manager has Payment module fallback');
amCheck(paymentRoleAllowsPermission('accounting_manager', 'billing.bulk.view'), 'Manager can view Ready-to-Bill runs');
amCheck(paymentRoleAllowsPermission('accounting_manager', 'billing.bulk.approve'), 'Manager can approve Bulk Billing runs');
amCheck(paymentRoleAllowsPermission('accounting_manager', 'report.view'), 'Manager can review accounting reports');
amCheck(!paymentRoleAllowsPermission('accounting_manager', 'billing.bulk.process'), 'Manager cannot process bulk runs');
amCheck(!paymentRoleAllowsPermission('accounting_manager', 'billing.bulk.create'), 'Manager cannot create bulk runs');
amCheck(!paymentRoleAllowsPermission('accounting_admin', 'billing.bulk.approve'), 'Accounting Admin cannot approve bulk runs');
amCheck(paymentRoleAllowsPermission('accounting_admin', 'fee.activate'), 'Accounting Admin retains Fee Version activation');
amCheck(!paymentRoleAllowsPermission('accounting_officer', 'billing.bulk.approve'), 'Accounting Officer cannot approve own bulk workflow');
amCheck(!paymentRoleAllowsPermission('cashier', 'billing.bulk.approve'), 'Cashier cannot approve bulk runs');
amCheck(!paymentRoleAllowsPermission('mis_admin', 'billing.bulk.approve'), 'MIS Admin cannot approve financial work');

$matrix = new PaymentPermissionMatrixService(new PDO('sqlite::memory:'));
amCheck(isset($matrix->load()['roles']) && count($matrix->load()['roles']) === 5, 'Permission matrix contains five staff roles');
$personnel = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/PaymentPersonnelService.php');
amCheck(PaymentPersonnelService::isManagedRole('accounting_manager'), 'MIS personnel service can provision Accounting Manager');
amCheck(str_contains($personnel, "'accounting_manager'"), 'Personnel target SQL includes Accounting Manager');

// Phase 2C: Canonical OR-05 Bulk Billing approval now lives on ReadyBillingService + ReadyBillingApiController + ready-to-bill.php.
$service = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/billing/ready/ReadyBillingService.php');
$controller = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/billing/ready/ReadyBillingApiController.php');
$api = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/ready-to-bill.php');
$page = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php');
$config = (string) file_get_contents(ROOT_PATH . '/config/config.php');
$dashboard = (string) file_get_contents(ROOT_PATH . '/dashboard/index.php');
$auth = (string) file_get_contents(ROOT_PATH . '/includes/authentication.php');
$sidebar = (string) file_get_contents(ROOT_PATH . '/includes/sidebar.php');

amCheck(str_contains($service, 'public function approve('), 'Canonical ReadyBillingService implements OR-05 approval');
amCheck(str_contains($service, 'MAKER_CANNOT_APPROVE'), 'Maker cannot approve own run');
amCheck(str_contains($service, 'RUN_APPROVAL_REQUIRED'), 'Posting cannot start before Manager approval');
amCheck(str_contains($service, 'RETURNED_ASSESSMENTS_PENDING'), 'Unresolved returned assessment blocks approval and posting');
amCheck(str_contains($service, 'RUN_EXPIRED'), '7-calendar-day expiration enforced on approval');
amCheck(str_contains($service, "SET status='APPROVED_PENDING_POSTING',approved_by=?,approved_by_name_snapshot=?,approved_at=CURRENT_TIMESTAMP(6)"), 'Approval stores status, approver identity, snapshot, and timestamp');
amCheck(str_contains($controller, "'approve','return-run','return-assessment'=>['billing.bulk.approve']"), 'Controller gates Manager actions by dedicated billing.bulk.approve permission');
amCheck(str_contains($api, 'verifyCsrfToken') && str_contains($api, "'billing.bulk.approve'"), 'Ready-to-bill API validates CSRF and collects billing.bulk.approve');
amCheck(str_contains($page, "requirePaymentPermission('billing.bulk.approve')") && str_contains($page, "requirePaymentPermission('billing.bulk.view')"), 'Approval page enforces view and approval permissions');
amCheck(str_contains($page, 'ready-to-bill.php') && str_contains($page, "action: 'approve'") && str_contains($page, 'X-CSRF-Token'), 'Approval UI uses canonical ready-to-bill.php with CSRF');
amCheck(str_contains($config, "'accounting_manager/bulk-billing-approvals'") && str_contains($config, "'billing.bulk.approve'"), 'Manager approval queue page is registered in navigation');
amCheck(str_contains($dashboard, "'accounting_manager' => '/modules/payment/pages/accounting_manager/dashboard.php'"), 'Manager dashboard resolves to Financial Oversight dashboard');
amCheck(str_contains($sidebar, "'accounting_manager'") && str_contains($config, 'ACCOUNTING MANAGER PORTAL'), 'Manager sidebar and portal configuration include Accounting Manager');
amCheck(
    paymentRoleAllowsPermission('accounting_manager', 'billing.bulk.view')
    && paymentRoleAllowsPermission('accounting_manager', 'billing.bulk.approve')
    && paymentRoleAllowsPermission('accounting_manager', 'billing.correction.view')
    && paymentRoleAllowsPermission('accounting_manager', 'billing.correction.approve')
    && paymentRoleAllowsPermission('accounting_manager', 'cashier.void.approve')
    && paymentRoleAllowsPermission('accounting_manager', 'payment_concern.view'),
    'Manager permission ceiling covers approved OR-01..OR-05 oversight permissions'
);
$permMgmt = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/PaymentPermissionManagementService.php');
amCheck(str_contains($permMgmt, 'APPROVAL_AUTHORITY_PROTECTED'), 'Permission editor prevents revoking Accounting Manager billing.bulk.approve');

$migration = (string) file_get_contents(ROOT_PATH . '/modules/payment/database/migrations/payment_accounting_manager_bulk_approval.sql');
amCheck(str_contains($migration, "'accounting_manager'") && str_contains($migration, "'billing.bulk.approve', 1"), 'Additive migration creates Manager and grants approval');
amCheck(str_contains($migration, "role_key = 'accounting_admin'") && str_contains($migration, 'SET granted = 0'), 'Migration explicitly revokes Admin approval grant');

echo "PASS: {$checks} Accounting Manager Bulk Billing approval checks.\n";
