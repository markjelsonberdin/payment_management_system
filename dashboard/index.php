<?php
/**
 * SMS 2 - Dashboard
 */
$pageTitle    = 'Dashboard';
$activeModule = 'dashboard';
$breadcrumbs  = [];
// Preflight before layout output. Accounting Officers land on operational
// billing; collection analytics belongs exclusively to Accounting Admin.
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/authentication.php';
requireAuth();

$dashboardRoleKey = smsNormalizeRoleKey(getCurrentUserRoleKey());
$paymentDashboardRoutes = [
    'accounting_officer' => '/modules/payment/pages/accounting/dashboard-integrated.php',
    'accounting_admin' => '/modules/payment/pages/accounting_admin/dashboard.php',
    'mis_admin' => '/modules/payment/pages/mis_admin/dashboard.php',
    'cashier' => '/modules/payment/pages/cashier/dashboard.php',
    'student' => '/modules/student-portal/pages/account-balance.php',
];
if (isset($paymentDashboardRoutes[$dashboardRoleKey])) {
    header('Location: ' . BASE_URL . $paymentDashboardRoutes[$dashboardRoleKey]);
    exit;
}

if (userCanAccessModule('user-management')) {
    header('Location: ' . BASE_URL . '/modules/user-management/index.php');
    exit;
}

http_response_code(403);
header('Content-Type: text/plain; charset=utf-8');
exit('This account has no Payment Management access. Contact your MIS Admin.');
