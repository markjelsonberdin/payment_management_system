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

require_once __DIR__ . '/../includes/breadcrumbs.php';
require_once __DIR__ . '/../includes/layout-start.php';

$visibleModules = getVisibleModules($MODULES);
?>

<?php renderBreadcrumbs($breadcrumbs); ?>

<?php
/* ── Role-aware performance metrics ───────────────────── */
$roleKey   = getCurrentUserRoleKey();
$statCards = [];

if ($roleKey === 'admin') {
    $statCards = [
        ['icon'=>'fa-user-graduate',      'label'=>'Total Students',      'value'=>'2,893',   'type'=>'primary', 'delta'=>'+4.2%',  'deltaDir'=>'up',   'deltaLabel'=>'vs last month'],
        ['icon'=>'fa-chalkboard-teacher', 'label'=>'Faculty Members',     'value'=>'102',     'type'=>'success', 'delta'=>'+2.0%',  'deltaDir'=>'up',   'deltaLabel'=>'vs last month'],
        ['icon'=>'fa-file-alt',           'label'=>'Pending Enrollments', 'value'=>'47',      'type'=>'warning', 'delta'=>'-8.1%',  'deltaDir'=>'down', 'deltaLabel'=>'vs last week'],
        ['icon'=>'fa-credit-card',        'label'=>'Collections Today',   'value'=>'₱38,500', 'type'=>'info',    'delta'=>'+12.5%', 'deltaDir'=>'up',   'deltaLabel'=>'vs yesterday'],
    ];
} elseif ($roleKey === 'registrar') {
    $statCards = [
        ['icon'=>'fa-user-graduate', 'label'=>'Total Students',      'value'=>'2,893', 'type'=>'primary', 'delta'=>'+3.8%', 'deltaDir'=>'up',   'deltaLabel'=>'vs last month'],
        ['icon'=>'fa-file-alt',      'label'=>'Pending Enrollments', 'value'=>'47',    'type'=>'warning', 'delta'=>'-5.4%', 'deltaDir'=>'down', 'deltaLabel'=>'vs last week'],
        ['icon'=>'fa-folder-open',   'label'=>'Document Requests',   'value'=>'28',    'type'=>'info',    'delta'=>'+9.2%', 'deltaDir'=>'up',   'deltaLabel'=>'vs last week'],
        ['icon'=>'fa-check-circle',  'label'=>'Enrolled This Term',  'value'=>'1,204', 'type'=>'success', 'delta'=>'+6.1%', 'deltaDir'=>'up',   'deltaLabel'=>'vs last term'],
    ];
} elseif ($roleKey === 'hr') {
    $statCards = [
        ['icon'=>'fa-chalkboard-teacher', 'label'=>'Total Faculty',          'value'=>'102', 'type'=>'primary', 'delta'=>'+1.0%', 'deltaDir'=>'up',   'deltaLabel'=>'vs last month'],
        ['icon'=>'fa-calendar-times',     'label'=>'On Leave Today',         'value'=>'5',   'type'=>'warning', 'delta'=>'+2',    'deltaDir'=>'up',   'deltaLabel'=>'vs yesterday'],
        ['icon'=>'fa-star',               'label'=>'Avg Evaluation Score',   'value'=>'4.2', 'type'=>'success', 'delta'=>'+0.1',  'deltaDir'=>'up',   'deltaLabel'=>'vs last term'],
        ['icon'=>'fa-clock',              'label'=>'Pending Leave Requests', 'value'=>'8',   'type'=>'info',    'delta'=>'-3',    'deltaDir'=>'down', 'deltaLabel'=>'vs last week'],
    ];
} elseif ($roleKey === 'it_office') {
    $statCards = [
        ['icon'=>'fa-laptop',     'label'=>'Active Classes (LMS)',  'value'=>'148',   'type'=>'primary', 'delta'=>'+5.6%', 'deltaDir'=>'up',   'deltaLabel'=>'vs last week'],
        ['icon'=>'fa-users',      'label'=>'Active LMS Users',      'value'=>'2,104', 'type'=>'success', 'delta'=>'+7.3%', 'deltaDir'=>'up',   'deltaLabel'=>'vs last month'],
        ['icon'=>'fa-tasks',      'label'=>'Pending Submissions',   'value'=>'312',   'type'=>'warning', 'delta'=>'-4.1%', 'deltaDir'=>'down', 'deltaLabel'=>'vs last week'],
        ['icon'=>'fa-chart-line', 'label'=>'Avg Module Completion', 'value'=>'68%',   'type'=>'info',    'delta'=>'+2.4%', 'deltaDir'=>'up',   'deltaLabel'=>'vs last month'],
    ];
} elseif ($roleKey === 'osa') {
    $statCards = [
        ['icon'=>'fa-users',            'label'=>'Registered Clubs',  'value'=>'24',  'type'=>'primary', 'delta'=>'+1',    'deltaDir'=>'up',   'deltaLabel'=>'new this month'],
        ['icon'=>'fa-calendar-check',   'label'=>'Events This Month', 'value'=>'9',   'type'=>'success', 'delta'=>'+3',    'deltaDir'=>'up',   'deltaLabel'=>'vs last month'],
        ['icon'=>'fa-user-check',       'label'=>'Active Members',    'value'=>'876', 'type'=>'info',    'delta'=>'+4.8%', 'deltaDir'=>'up',   'deltaLabel'=>'vs last month'],
        ['icon'=>'fa-hand-holding-usd', 'label'=>'Budget Requests',   'value'=>'6',   'type'=>'warning', 'delta'=>'-2',    'deltaDir'=>'down', 'deltaLabel'=>'vs last week'],
    ];
} elseif ($roleKey === 'qa') {
    $statCards = [
        ['icon'=>'fa-award',              'label'=>'Accredited Programs', 'value'=>'8',        'type'=>'success', 'delta'=>'+1',    'deltaDir'=>'up',   'deltaLabel'=>'this year'],
        ['icon'=>'fa-clipboard-list',     'label'=>'Compliance Items',    'value'=>'142',      'type'=>'primary', 'delta'=>'+6.2%', 'deltaDir'=>'up',   'deltaLabel'=>'vs last audit'],
        ['icon'=>'fa-exclamation-circle', 'label'=>'Non-Conformities',    'value'=>'7',        'type'=>'warning', 'delta'=>'-2',    'deltaDir'=>'down', 'deltaLabel'=>'vs last review'],
        ['icon'=>'fa-calendar-alt',       'label'=>'Next Visit',          'value'=>'Sep 2026', 'type'=>'info',    'delta'=>'On track', 'deltaDir'=>'neutral', 'deltaLabel'=>'schedule'],
    ];
} elseif ($roleKey === 'crad_officer') {
    $statCards = [
        ['icon'=>'fa-file-alt',     'label'=>'Submitted Proposals', 'value'=>'24', 'type'=>'primary', 'delta'=>'+4',  'deltaDir'=>'up',   'deltaLabel'=>'this month'],
        ['icon'=>'fa-check-circle', 'label'=>'Approved Titles',     'value'=>'11', 'type'=>'success', 'delta'=>'+2',  'deltaDir'=>'up',   'deltaLabel'=>'vs last month'],
        ['icon'=>'fa-clock',        'label'=>'Pending Review',      'value'=>'7',  'type'=>'warning', 'delta'=>'-1',  'deltaDir'=>'down', 'deltaLabel'=>'vs last week'],
        ['icon'=>'fa-user-tie',     'label'=>'Active Advisers',     'value'=>'12', 'type'=>'info',    'delta'=>'+1',  'deltaDir'=>'up',   'deltaLabel'=>'assigned'],
    ];
} else {
    $statCards = [
        ['icon'=>'fa-flask',            'label'=>'Active Research Projects', 'value'=>'18', 'type'=>'primary', 'delta'=>'+3',    'deltaDir'=>'up',   'deltaLabel'=>'vs last quarter'],
        ['icon'=>'fa-file-upload',      'label'=>'Submitted Proposals',      'value'=>'12', 'type'=>'info',    'delta'=>'+4',    'deltaDir'=>'up',   'deltaLabel'=>'this month'],
        ['icon'=>'fa-book-open',        'label'=>'Publications This Year',   'value'=>'9',  'type'=>'success', 'delta'=>'+2',    'deltaDir'=>'up',   'deltaLabel'=>'vs last year'],
        ['icon'=>'fa-hand-holding-usd', 'label'=>'Active Grants',            'value'=>'4',  'type'=>'warning', 'delta'=>'Stable', 'deltaDir'=>'neutral', 'deltaLabel'=>'current'],
    ];
}

require_once __DIR__ . '/glass-board.php';
?>

<script src="<?= BASE_URL ?>/assets/js/dashboard-glass.js"></script>

<?php require_once __DIR__ . '/../includes/layout-end.php'; ?>
