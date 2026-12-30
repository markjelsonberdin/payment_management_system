<?php
declare(strict_types=1);

// Auto-refresh JSON endpoint for Accounting Manager Financial Oversight must not count as user activity.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false) {
    define('SMS_PASSIVE_REQUEST', true);
}

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentMoney.php';
require_once __DIR__ . '/../../includes/CashierSaleVoidService.php';
require_once __DIR__ . '/../../includes/AccountingReportingPageService.php';

requireAuth();
requirePaymentPermission('billing.bulk.view');
requirePaymentPermission('billing.bulk.approve');
requirePaymentPermission('cashier.void.approve');
requirePaymentPermission('billing.correction.view');
requirePaymentPermission('billing.correction.approve');
requirePaymentPermission('report.view');

$cashierVoidEnabled = CashierSaleVoidService::enabled();

// -----------------------------------------------------------------------------
// 1. Financial Insights & Analytics Report (owned exclusively by Accounting Manager)
// -----------------------------------------------------------------------------
$isRefreshRequest = isset($_GET['format']) && $_GET['format'] === 'json';
try {
    $report = (new AccountingReportingPageService($pdo))->loadForDashboard($_GET);
    if ($isRefreshRequest) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        echo json_encode(['ok' => true, 'data' => $report], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
        exit;
    }
    $dashboardError = null;
} catch (InvalidArgumentException $e) {
    if ($isRefreshRequest) {
        http_response_code(422);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'A dashboard filter is invalid.']);
        exit;
    }
    $report = null;
    $dashboardError = $e->getMessage();
} catch (Throwable $e) {
    error_log('Accounting Manager financial oversight dashboard: ' . $e->getMessage());
    if ($isRefreshRequest) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Dashboard data is temporarily unavailable.']);
        exit;
    }
    $report = null;
    $dashboardError = 'Financial oversight data is temporarily unavailable.';
}

// -----------------------------------------------------------------------------
// 2. Live Approval Queue & Exact-Centavo Oversight Counters (zero PHP floats)
// -----------------------------------------------------------------------------
$mgrTblExists = static function (PDO $db, string $table): bool {
    try {
        $st = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
        $st->execute([$table]);
        return (bool) $st->fetchColumn();
    } catch (Throwable) {
        return false;
    }
};
$fmtPeso = static function (string $decimal): string {
    try {
        $dec = PaymentMoney::fromDecimalString($decimal)->toDecimalString();
        [$whole, $frac] = explode('.', $dec, 2);
        return '₱' . preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) . '.' . $frac;
    } catch (Throwable) {
        return '₱0.00';
    }
};

$oversight = [
    'pending_bulk_runs' => 0,
    'expiring_bulk_runs' => 0,
    'pending_corrections' => 0,
    'pending_voids' => 0,
    'escalated_closings' => 0,
    'pending_credit_requests' => 0,
    'student_credit_pool' => '0.00',
    'open_concerns_count' => 0,
    'sla_at_risk_concerns' => 0,
];
try {
    if ($mgrTblExists($pdo, 'ready_billing_runs')) {
        $oversight['pending_bulk_runs'] = (int) $pdo->query("SELECT COUNT(*) FROM ready_billing_runs WHERE status IN ('SUBMITTED','RESUBMITTED')")->fetchColumn();
        $oversight['expiring_bulk_runs'] = (int) $pdo->query("SELECT COUNT(*) FROM ready_billing_runs WHERE status IN ('SUBMITTED','RESUBMITTED') AND expires_at IS NOT NULL AND expires_at > NOW() AND expires_at <= DATE_ADD(NOW(), INTERVAL 48 HOUR)")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'billing_correction_requests')) {
        $oversight['pending_corrections'] = (int) $pdo->query("SELECT COUNT(*) FROM billing_correction_requests WHERE status = 'PendingManagerReview'")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'cashier_sale_void_requests')) {
        $oversight['pending_voids'] = (int) $pdo->query("SELECT COUNT(*) FROM cashier_sale_void_requests WHERE status = 'Pending'")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'school_sales_daily_closings')) {
        $oversight['escalated_closings'] = (int) $pdo->query("SELECT COUNT(*) FROM school_sales_daily_closings WHERE status = 'DISCREPANCY_ESCALATED'")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'student_credit_requests')) {
        $oversight['pending_credit_requests'] = (int) $pdo->query("SELECT COUNT(*) FROM student_credit_requests WHERE status = 'PendingManagerReview'")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'student_credit_ledger')) {
        $val = trim((string) ($pdo->query(
            "SELECT COALESCE(SUM(CASE WHEN entry_type = 'CREDIT_DEPOSIT' THEN amount WHEN entry_type IN ('CREDIT_APPLICATION','CREDIT_REFUND') THEN -amount ELSE 0 END), 0) FROM student_credit_ledger"
        )->fetchColumn() ?: '0.00'));
        $oversight['student_credit_pool'] = str_starts_with($val, '-')
            ? '0.00'
            : PaymentMoney::fromDecimalString($val)->toDecimalString();
    }
    if ($mgrTblExists($pdo, 'payment_concern_workflows')) {
        $oversight['open_concerns_count'] = (int) $pdo->query("SELECT COUNT(*) FROM payment_concern_workflows WHERE workflow_status NOT IN ('Resolved','Rejected')")->fetchColumn();
        if ($mgrTblExists($pdo, 'payment_concern_sla_tracking')) {
            $oversight['sla_at_risk_concerns'] = (int) $pdo->query(
                "SELECT COUNT(*) FROM payment_concern_sla_tracking s INNER JOIN payment_concern_workflows w ON w.concern_id = s.concern_id WHERE w.workflow_status NOT IN ('Resolved','Rejected') AND s.completed_at IS NULL AND s.is_paused = 0 AND s.sla_due_at <= NOW()"
            )->fetchColumn();
        }
    }
} catch (Throwable $e) {
    error_log('Accounting Manager oversight counts fallback: ' . $e->getMessage());
}
$totalPendingApprovals = $oversight['pending_bulk_runs'] + $oversight['pending_corrections'] + $oversight['pending_voids'] + $oversight['escalated_closings'] + $oversight['pending_credit_requests'];

$pageTitle = 'Financial Oversight — Accounting Manager';
$activeModule = 'payment';
$activePage = 'accounting_manager/dashboard';
$loadChartJs = true;
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9'];
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Financial Oversight', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);

$scope = $report['scope'] ?? [];
$filters = $report['filter_options'] ?? ['terms' => [], 'report_years' => []];
$currentTerm = (string) ($scope['academic_year'] ?? '') . '|' . (string) ($scope['semester'] ?? '');
$managerCsrf = csrfToken();
?>
<main class="container-fluid payment-page pms-ui py-4 accounting-dashboard" id="accountingAdminDashboard"
      data-endpoint="<?= htmlspecialchars((string) strtok($_SERVER['REQUEST_URI'] ?? '', '?'), ENT_QUOTES, 'UTF-8') ?>">

    <!-- 1. Compact Header (MIS Admin icon-tile standard) -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-building-bank" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>Financial Oversight</h1>
                    <span class="mgr-sync-pill" id="accountingRefreshStatus" role="status" aria-live="polite">
                        <span class="accounting-dashboard__live-dot" aria-hidden="true"></span>
                        <span id="accountingSyncLabel">Synced</span>
                    </span>
                </div>
                <p class="mgr-header__sub" id="accountingRefreshMessage">
                    Last updated: <?= htmlspecialchars((string) ($report['generated_at'] ?? 'Pending'), ENT_QUOTES, 'UTF-8') ?> · Institutional Accounting View
                </p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <?php paymentUserGuideButton('accounting_manager', 'dashboard'); ?>
            <a href="#managerTaskReminders" class="mgr-pending-pill<?= $totalPendingApprovals > 0 ? ' has-pending' : '' ?>" id="mgrPendingJumpPill" title="Jump to Manager's Pending Approvals &amp; Task Reminders">
                <i class="ti ti-bell-ringing" aria-hidden="true"></i>
                <span class="mgr-tabular" id="mgrPendingJumpCount"><?= number_format($totalPendingApprovals) ?> Pending ↓</span>
                <?php if ($oversight['expiring_bulk_runs'] > 0): ?>
                    <span class="mgr-expiry-soon" title="<?= (int) $oversight['expiring_bulk_runs'] ?> bulk billing run(s) expiring within 48 hours">&lt; 48h</span>
                <?php endif; ?>
            </a>
            <button type="button" class="accounting-dashboard__refresh-button" id="accountingRefreshButton" title="Refresh financial oversight data" aria-label="Refresh financial oversight data">
                <i class="ti ti-refresh" aria-hidden="true"></i>
                <span>Refresh Data</span>
            </button>
            <a class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1 px-3 py-2" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/collection-reporting-analytics.php', ENT_QUOTES, 'UTF-8') ?>">
                <i class="ti ti-file-download" aria-hidden="true"></i>
                <span>Collection Reports</span>
            </a>
        </div>
    </header>

    <?php if ($dashboardError !== null): ?>
        <section class="accounting-panel mb-4" aria-label="Financial oversight status">
            <div class="payment-empty-state">
                <i class="ti ti-chart-bar-off" aria-hidden="true"></i>
                <h2 class="h6 fw-bold mb-1">No Financial Cohort Available</h2>
                <p class="small text-muted mb-0"><?= htmlspecialchars($dashboardError, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </section>
    <?php else: ?>
        <!-- 2. Unified Filter Bar -->
        <section class="accounting-dashboard__filters" aria-label="Reporting filters">
            <label class="accounting-dashboard__filter">
                <span>Academic Term</span>
                <select id="accountingAcademicYear" class="form-select form-select-sm"<?= empty($filters['terms']) ? ' disabled' : '' ?>>
                    <?php if (empty($filters['terms'])): ?><option value="" selected>Academic terms unavailable</option><?php endif; ?>
                    <?php foreach ($filters['terms'] as $term): $termValue = (string) $term['academic_year'] . '|' . (string) $term['semester']; ?>
                        <option value="<?= htmlspecialchars($termValue, ENT_QUOTES, 'UTF-8') ?>" <?= $termValue === $currentTerm ? 'selected' : '' ?>>
                            <?= htmlspecialchars('AY ' . (string) $term['academic_year'] . ' · ' . $term['semester'] . ' Sem', ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>

            <div class="accounting-dashboard__periods-wrap">
                <span class="accounting-dashboard__periods-label">Reporting Period</span>
                <div class="accounting-dashboard__periods" role="group" aria-label="Collection period">
                    <?php foreach (['today' => 'Today', 'week' => 'This Week', 'month' => 'This Month', 'year' => 'This Year', 'custom' => 'Custom Range'] as $periodKey => $periodLabel): ?>
                        <button type="button" class="accounting-period-button<?= ($scope['period'] ?? 'today') === $periodKey ? ' is-active' : '' ?>" data-period="<?= $periodKey ?>" aria-pressed="<?= ($scope['period'] ?? 'today') === $periodKey ? 'true' : 'false' ?>"><?= $periodLabel ?></button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="accounting-dashboard__custom-range"<?= ($scope['period'] ?? '') !== 'custom' ? ' hidden' : '' ?>>
                <label><span>From</span><input type="date" id="accountingStartDate" class="form-control form-control-sm" value="<?= htmlspecialchars(substr((string) ($scope['start_at'] ?? ''), 0, 10), ENT_QUOTES, 'UTF-8') ?>"></label>
                <label><span>To</span><input type="date" id="accountingEndDate" class="form-control form-control-sm" value="<?= htmlspecialchars(substr((string) (($scope['end_exclusive'] ?? '') ? date('Y-m-d', strtotime((string) $scope['end_exclusive'] . ' -1 day')) : ''), 0, 10), ENT_QUOTES, 'UTF-8') ?>"></label>
            </div>
        </section>

        <div id="accountingDashboardContent" aria-busy="false">
            <!-- 3. 6 Financial KPI Cards (3x2 Desktop Grid) -->
            <section class="accounting-dashboard__kpis" id="accountingKpis" aria-label="Financial summary"></section>

            <!-- 4. Asymmetric 7/5 Bento Analytics Grid -->
            <section class="mgr-bento-grid" id="accountingBentoGrid" aria-label="Collections analytics">
                <!-- Left (7 cols): Assessment vs Collections Progress + Collection by Fee Category -->
                <div class="accounting-panel d-flex flex-column justify-content-between">
                    <div id="accountingProgress"></div>
                    <div class="mgr-divider-section">
                        <h3 class="mgr-sublabel">Collection by Fee Category</h3>
                        <div id="accountingFeeCategories" class="accounting-bars"></div>
                        <p class="accounting-panel__foot" id="accountingCategoryFoot"></p>
                    </div>
                </div>

                <!-- Right (5 cols): Payment Methods Distribution + Collection Movement -->
                <div class="mgr-bento-right">
                    <div class="accounting-panel" aria-labelledby="methodsTitle">
                        <div class="accounting-panel__heading">
                            <div>
                                <h2 id="methodsTitle">Payment Methods Distribution</h2>
                                <p>Share of verified academic collections by channel</p>
                            </div>
                        </div>
                        <div id="accountingMethodsList" class="mgr-method-list"></div>
                        <p class="accounting-panel__foot" id="accountingMethodsFoot"></p>
                    </div>

                    <div class="accounting-panel flex-grow-1 d-flex flex-column justify-content-between" aria-labelledby="movementTitle">
                        <div class="accounting-panel__heading">
                            <div>
                                <h2 id="movementTitle">Collection Movement</h2>
                                <p id="accountingMovementSub">By verified date (selected period)</p>
                            </div>
                            <div class="d-flex align-items-center gap-3 small fw-semibold" aria-label="Collection movement legend">
                                <span class="d-inline-flex align-items-center gap-1"><span style="width:9px;height:9px;border-radius:50%;background:#1E3A8A;display:inline-block;"></span>Digital</span>
                                <span class="d-inline-flex align-items-center gap-1"><span style="width:9px;height:9px;border-radius:50%;background:#B4C6FC;display:inline-block;"></span>Cash</span>
                            </div>
                        </div>
                        <div class="accounting-chart-wrap" id="accountingMovementWrap">
                            <canvas id="accountingMovementChart" aria-label="Collection movement chart"></canvas>
                        </div>
                        <p id="accountingMovementState" class="accounting-panel__foot" hidden></p>
                    </div>
                </div>
            </section>

            <!-- 5. Dual Operational Row (6/6: School Sales Summary Table + Data Sources & Freshness) -->
            <section class="mgr-dual-grid" aria-label="School sales and ledger freshness">
                <div class="accounting-panel" aria-labelledby="salesTitle">
                    <div class="accounting-panel__heading">
                        <div>
                            <h2 id="salesTitle">School Sales Summary</h2>
                            <p id="accountingSalesDisclosure">School Sales is separate and based on sold date</p>
                        </div>
                        <span class="accounting-panel__pill" id="accountingSalesTotal">Non-Academic</span>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>Category</th>
                                    <th class="text-end">Units</th>
                                    <th class="text-end">Amount</th>
                                </tr>
                            </thead>
                            <tbody id="accountingSchoolSalesBody">
                                <tr><td colspan="3" class="text-muted text-center py-3">Loading school sales summary…</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="accounting-panel" aria-labelledby="sourceTitle">
                    <div class="accounting-panel__heading">
                        <div>
                            <h2 id="sourceTitle">Data Sources &amp; Freshness</h2>
                            <p>Read-only ledger verification status across channels</p>
                        </div>
                        <i class="ti ti-shield-check text-success fs-5" aria-hidden="true"></i>
                    </div>
                    <div class="mgr-sources-grid" id="accountingSourceDetails"></div>
                    <p class="accounting-panel__foot" id="accountingSourceFoot"></p>
                </div>
            </section>

            <!-- 6. Recent Verified Collections (Desktop Table + Mobile Stacked Cards) -->
            <section class="accounting-panel accounting-recent" aria-labelledby="recentTitle">
                <div class="accounting-panel__heading">
                    <div>
                        <h2 id="recentTitle">Recent Verified Collections</h2>
                        <p>Verified academic payment allocations in the selected period</p>
                    </div>
                    <a class="btn btn-outline-primary btn-sm" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/payment-history-ledger-system.php', ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-history" aria-hidden="true"></i><span>Full History</span></a>
                </div>
                <div class="table-responsive mgr-desktop-table">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Verified Date/Time</th>
                                <th>Student / Payer</th>
                                <th>Category</th>
                                <th>Method</th>
                                <th class="text-end">Amount</th>
                                <th class="text-end">Status</th>
                            </tr>
                        </thead>
                        <tbody id="accountingRecentRows"></tbody>
                    </table>
                </div>
                <div class="mgr-mobile-cards" id="accountingRecentMobile"></div>
            </section>
        </div>
    <?php endif; ?>

    <!-- 7. Bottom Section — Manager's Pending Approvals & Task Reminders (100% Live) -->
    <section class="mgr-reminders-shell mt-4" id="managerTaskReminders" aria-labelledby="mgrRemindersTitle">
        <div class="mgr-reminders-head">
            <div>
                <h2 id="mgrRemindersTitle">Manager's Pending Approvals &amp; Task Reminders</h2>
                <p>Actionable governance tasks awaiting Accounting Manager sign-off · <?= number_format($totalPendingApprovals) ?> total pending</p>
            </div>
            <div class="mgr-reminders-meta">
                <button type="button" class="mgr-oversight-chip" data-bs-toggle="modal" data-bs-target="#modalStudentCredits" title="Review Student Credit Applications &amp; Cash Refund Requests (G-3)">
                    <i class="ti ti-wallet text-primary" aria-hidden="true"></i>
                    <span>Student Credit Pool (G-3): <strong><?= htmlspecialchars($fmtPeso($oversight['student_credit_pool']), ENT_QUOTES, 'UTF-8') ?></strong></span>
                </button>
                <a class="mgr-oversight-chip" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/payment-concern-portal.php', ENT_QUOTES, 'UTF-8') ?>">
                    <i class="ti ti-message-report" aria-hidden="true"></i>
                    <span>Open Concerns (Read-Only): <strong><?= number_format($oversight['open_concerns_count']) ?></strong></span>
                    <?php if ($oversight['sla_at_risk_concerns'] > 0): ?>
                        <span class="mgr-status-pill is-danger" title="Open concerns breaching 3-business-day SLA"><?= number_format($oversight['sla_at_risk_concerns']) ?> SLA At-Risk</span>
                    <?php endif; ?>
                </a>
            </div>
        </div>

        <div class="mgr-reminders-grid">
            <!-- Reminder 1: OR-05 Bulk Billing Approvals -->
            <article class="mgr-reminder-card <?= $oversight['pending_bulk_runs'] > 0 ? 'has-pending' : '' ?>"
                     id="managerBulkReminderCard"
                     data-ready-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/ready-to-bill.php', ENT_QUOTES, 'UTF-8') ?>">
                <div>
                    <div class="mgr-reminder-card__top">
                        <span class="mgr-reminder-card__code">OR-05 · Bulk Billing</span>
                        <div class="d-inline-flex align-items-center gap-1">
                            <?php if ($oversight['expiring_bulk_runs'] > 0): ?>
                                <span class="mgr-expiry-soon" title="Pending run(s) expiring within 48 hours">&lt; 48h</span>
                            <?php endif; ?>
                            <span class="mgr-reminder-card__count" id="mgrBadgeBulkRuns"><?= $oversight['pending_bulk_runs'] ?> Pending</span>
                        </div>
                    </div>
                    <h3>Bulk Billing Approvals</h3>
                    <p><?= $oversight['pending_bulk_runs'] > 0 ? 'Submitted or resubmitted student assessment runs awaiting Manager approval before posting.' : 'All bulk billing assessment runs are currently reviewed.' ?></p>
                </div>
                <a class="btn <?= $oversight['pending_bulk_runs'] > 0 ? 'btn-primary' : 'btn-outline-primary' ?> btn-sm w-100" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php', ENT_QUOTES, 'UTF-8') ?>">
                    <i class="ti ti-checklist me-1" aria-hidden="true"></i>Review Bulk Billing Queue
                </a>
            </article>

            <!-- Reminder 2: OR-03 Billing Corrections (opens Modal Workspace) -->
            <article class="mgr-reminder-card <?= $oversight['pending_corrections'] > 0 ? 'has-pending' : '' ?>">
                <div>
                    <div class="mgr-reminder-card__top">
                        <span class="mgr-reminder-card__code">OR-03 · Adjustments</span>
                        <span class="mgr-reminder-card__count" id="mgrBadgeCorrections"><?= $oversight['pending_corrections'] ?> Pending</span>
                    </div>
                    <h3>Billing Correction Requests</h3>
                    <p><?= $oversight['pending_corrections'] > 0 ? 'Officer-submitted posted financial correction requests awaiting Maker-Checker decision.' : 'No posted billing corrections are pending approval.' ?></p>
                </div>
                <button type="button" class="btn <?= $oversight['pending_corrections'] > 0 ? 'btn-primary' : 'btn-outline-primary' ?> btn-sm w-100" data-bs-toggle="modal" data-bs-target="#modalBillingCorrections">
                    <i class="ti ti-edit-circle me-1" aria-hidden="true"></i>Review Corrections
                </button>
            </article>

            <!-- Reminder 3: OR-04 Cashier School Sale Voids (opens Modal Workspace) -->
            <article class="mgr-reminder-card <?= $oversight['pending_voids'] > 0 ? 'has-pending' : '' ?>">
                <div>
                    <div class="mgr-reminder-card__top">
                        <span class="mgr-reminder-card__code">OR-04 · Cashier Control</span>
                        <span class="mgr-reminder-card__count" id="mgrBadgeVoids"><?= $oversight['pending_voids'] ?> Pending</span>
                    </div>
                    <h3>Cashier School Sale Voids</h3>
                    <p><?= $cashierVoidEnabled ? ($oversight['pending_voids'] > 0 ? 'Full-line School Sale cash refund requests waiting for Manager approval.' : 'No Cashier School Sale void requests pending.') : 'School Sale void workflow is currently disabled by configuration.' ?></p>
                </div>
                <button type="button" class="btn <?= $oversight['pending_voids'] > 0 ? 'btn-primary' : 'btn-outline-primary' ?> btn-sm w-100" data-bs-toggle="modal" data-bs-target="#modalCashierVoids">
                    <i class="ti ti-receipt-refund me-1" aria-hidden="true"></i>Review Void Requests
                </button>
            </article>

            <!-- Reminder 4: SS-BR-11 Escalated Cash Discrepancies (opens Modal Workspace) -->
            <article class="mgr-reminder-card <?= $oversight['escalated_closings'] > 0 ? 'has-urgent' : '' ?>">
                <div>
                    <div class="mgr-reminder-card__top">
                        <span class="mgr-reminder-card__code">SS-BR-11 · Cash Closing</span>
                        <span class="mgr-reminder-card__count" id="mgrBadgeDiscrepancies"><?= $oversight['escalated_closings'] ?> Escalated</span>
                    </div>
                    <h3>Escalated Cash Discrepancies</h3>
                    <p><?= $oversight['escalated_closings'] > 0 ? 'Officer-escalated daily School Sales cash variances requiring documented Manager resolution.' : 'No escalated cash closing discrepancies at this time.' ?></p>
                </div>
                <button type="button" class="btn <?= $oversight['escalated_closings'] > 0 ? 'btn-danger' : 'btn-outline-primary' ?> btn-sm w-100" data-bs-toggle="modal" data-bs-target="#modalCashDiscrepancies">
                    <i class="ti ti-scale me-1" aria-hidden="true"></i>Resolve Discrepancies
                </button>
            </article>

            <!-- Reminder 5: G-3 Student Credit Applications & Refunds (opens Modal Workspace) -->
            <article class="mgr-reminder-card <?= $oversight['pending_credit_requests'] > 0 ? 'has-pending' : '' ?>">
                <div>
                    <div class="mgr-reminder-card__top">
                        <span class="mgr-reminder-card__code">G-3 · Student Credit</span>
                        <span class="mgr-reminder-card__count" id="mgrBadgeCreditRequests"><?= $oversight['pending_credit_requests'] ?> Pending</span>
                    </div>
                    <h3>Student Credit Requests</h3>
                    <p><?= $oversight['pending_credit_requests'] > 0 ? 'Officer credit applications and Cashier cash refund requests awaiting Manager approval.' : 'No student credit applications or refunds pending approval.' ?></p>
                </div>
                <button type="button" class="btn <?= $oversight['pending_credit_requests'] > 0 ? 'btn-primary' : 'btn-outline-primary' ?> btn-sm w-100" data-bs-toggle="modal" data-bs-target="#modalStudentCredits">
                    <i class="ti ti-wallet me-1" aria-hidden="true"></i>Review Credit Requests
                </button>
            </article>
        </div>
    </section>

    <!-- Modal 1: OR-03 Billing Correction Requests -->
    <div class="modal fade" id="modalBillingCorrections" tabindex="-1" aria-labelledby="modalBillingCorrectionsLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content mgr-modal">
                <div class="modal-header">
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <h2 class="modal-title h5 mb-0" id="modalBillingCorrectionsLabel">Billing Correction Requests</h2>
                            <span class="mgr-code-pill">OR-03</span>
                        </div>
                        <p class="small text-muted mb-0">Review Officer-submitted posted financial corrections. Every decision requires documented remarks.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="billingCorrectionApprovalApp"
                     data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/billing-corrections.php', ENT_QUOTES, 'UTF-8') ?>"
                     data-csrf="<?= htmlspecialchars($managerCsrf, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="mgr-modal-tabs" role="tablist" aria-label="Billing correction views">
                        <button type="button" class="mgr-modal-tabs__btn is-active" role="tab" aria-selected="true" data-corr-tab="pending">Pending</button>
                        <button type="button" class="mgr-modal-tabs__btn" role="tab" aria-selected="false" data-corr-tab="recent">Recent Decisions</button>
                    </div>
                    <div id="billingCorrectionApprovalNotice" class="small mb-2" aria-live="polite"></div>
                    <div id="billingCorrectionApprovalList" aria-live="polite">Loading correction requests…</div>
                </div>
                <div class="mgr-modal-footer">
                    <p class="mgr-modal-footer__note">Audit Trail: All posted corrections are logged under Manager ID.</p>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Close</span></button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal 2: OR-04 Cashier School Sale Void Requests -->
    <div class="modal fade" id="modalCashierVoids" tabindex="-1" aria-labelledby="modalCashierVoidsLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content mgr-modal">
                <div class="modal-header">
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <h2 class="modal-title h5 mb-0" id="modalCashierVoidsLabel">Cashier School Sale Void Requests</h2>
                            <span class="mgr-code-pill">OR-04</span>
                        </div>
                        <p class="small text-muted mb-0">Approve or reject full-line School Sale cash refund requests. The requesting Cashier executes the refund only after approval.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if ($cashierVoidEnabled): ?>
                        <div id="cashierVoidApprovalApp"
                             data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/cashier/school-sale-voids.php', ENT_QUOTES, 'UTF-8') ?>"
                             data-csrf="<?= htmlspecialchars($managerCsrf, ENT_QUOTES, 'UTF-8') ?>">
                            <div class="mgr-modal-tabs" role="tablist" aria-label="Cashier void views">
                                <button type="button" class="mgr-modal-tabs__btn is-active" role="tab" aria-selected="true" data-void-tab="pending">Pending</button>
                                <button type="button" class="mgr-modal-tabs__btn" role="tab" aria-selected="false" data-void-tab="recent">Recent Decisions</button>
                            </div>
                            <div id="cashierVoidApprovalNotice" class="small mb-2" aria-live="polite"></div>
                            <div id="cashierVoidApprovalList" aria-live="polite">Loading Cashier void requests…</div>
                        </div>
                    <?php else: ?>
                        <div class="mgr-modal-empty">
                            <span class="mgr-modal-empty__icon"><i class="ti ti-lock" aria-hidden="true"></i></span>
                            <h3>Void Workflow Disabled</h3>
                            <p>Cashier item voids are disabled until <code>PAYMENT_SCHOOL_SALES_VOID_ENABLED=true</code> is enabled.</p>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="mgr-modal-footer">
                    <p class="mgr-modal-footer__note">Cashier executes physical cash payout only after Manager approval.</p>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Close</span></button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal 3: SS-BR-11 Escalated Cash Discrepancies -->
    <div class="modal fade" id="modalCashDiscrepancies" tabindex="-1" aria-labelledby="modalCashDiscrepanciesLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content mgr-modal">
                <div class="modal-header">
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <h2 class="modal-title h5 mb-0" id="modalCashDiscrepanciesLabel">Escalated School Sales Cash Discrepancies</h2>
                            <span class="mgr-code-pill">SS-BR-11</span>
                        </div>
                        <p class="small text-muted mb-0">Resolve Officer-escalated daily cash closing variances with mandatory documented remarks.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="managerCashClosingEscalationApp"
                     data-closing-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/cashier/school-sales-daily-closing.php', ENT_QUOTES, 'UTF-8') ?>"
                     data-csrf="<?= htmlspecialchars($managerCsrf, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="mgr-modal-tabs" role="tablist" aria-label="Cash discrepancy views">
                        <button type="button" class="mgr-modal-tabs__btn is-active" role="tab" aria-selected="true" data-closing-tab="escalated">Escalated</button>
                        <button type="button" class="mgr-modal-tabs__btn" role="tab" aria-selected="false" data-closing-tab="recent">Recent Decisions</button>
                    </div>
                    <div id="managerCashClosingEscalationList" aria-live="polite">Loading escalated discrepancies…</div>
                </div>
                <div class="mgr-modal-footer">
                    <p class="mgr-modal-footer__note">Resolution logs are permanently attached to the Shift Closing Report.</p>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Close</span></button>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal 4: G-3 Student Credit Applications & Refunds -->
    <div class="modal fade" id="modalStudentCredits" tabindex="-1" aria-labelledby="modalStudentCreditsLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content mgr-modal">
                <div class="modal-header">
                    <div>
                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                            <h2 class="modal-title h5 mb-0" id="modalStudentCreditsLabel">Student Credit Applications &amp; Refund Requests</h2>
                            <span class="mgr-code-pill">G-3</span>
                        </div>
                        <p class="small text-muted mb-0">Approve or reject Officer credit applications (posted immediately) and Cashier cash refunds (Cashier executes payout after approval).</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" id="managerStudentCreditApp"
                     data-credit-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/student-credit-requests.php', ENT_QUOTES, 'UTF-8') ?>"
                     data-csrf="<?= htmlspecialchars($managerCsrf, ENT_QUOTES, 'UTF-8') ?>">
                    <div class="mgr-modal-tabs" role="tablist" aria-label="Student credit request views">
                        <button type="button" class="mgr-modal-tabs__btn is-active" role="tab" aria-selected="true" data-credit-tab="pending">Pending</button>
                        <button type="button" class="mgr-modal-tabs__btn" role="tab" aria-selected="false" data-credit-tab="recent">Recent Decisions</button>
                    </div>
                    <div id="managerStudentCreditList" aria-live="polite">Loading student credit requests…</div>
                </div>
                <div class="mgr-modal-footer">
                    <p class="mgr-modal-footer__note">Maker-Checker enforced: credit entries post immutably to student_credit_ledger.</p>
                    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Close</span></button>
                </div>
            </div>
        </div>
    </div>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<?php if ($report !== null): ?>
<script>window.ACCOUNTING_ADMIN_DASHBOARD_BOOTSTRAP = <?= json_encode($report, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;</script>
<script src="<?= htmlspecialchars(BASE_URL . '/modules/payment/assets/js/accounting-admin-dashboard.js?v=4', ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php endif; ?>
<?php if ($cashierVoidEnabled): ?><script src="<?= BASE_URL ?>/modules/payment/assets/js/cashier-void-approvals.js?v=5"></script><?php endif; ?>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/billing-correction-approvals.js?v=5"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/school-sales-closing-workspace.js?v=5"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/manager-student-credits.js?v=3"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/manager-modal-deeplink.js?v=2" defer></script>
<?php paymentUserGuideDrawer('accounting_manager', 'dashboard'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
