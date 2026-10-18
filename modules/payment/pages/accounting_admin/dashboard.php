<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/AccountingReportingPageService.php';

requireAuth();
requirePaymentPermission('billing.bulk.approve');
requirePaymentPermission('report.view');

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
    error_log('Accounting Admin dashboard: ' . $e->getMessage());
    if ($isRefreshRequest) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Dashboard data is temporarily unavailable.']);
        exit;
    }
    $report = null;
    $dashboardError = 'Dashboard data is temporarily unavailable.';
}

$pageTitle = 'Accounting Admin Dashboard';
$activeModule = 'payment';
$activePage = 'accounting_admin/dashboard';
$loadChartJs = true;
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=1'];
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Accounting Admin Dashboard', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);

$scope = $report['scope'] ?? [];
$filters = $report['filter_options'] ?? ['terms' => [], 'report_years' => []];
$money = static fn (mixed $value): string => $value === null ? 'Unavailable' : '₱' . number_format((float) $value, 2);
$currentTerm = (string) ($scope['academic_year'] ?? '') . '|' . (string) ($scope['semester'] ?? '');
?>
<div class="container-fluid payment-page py-4 accounting-dashboard" id="accountingAdminDashboard"
     data-endpoint="<?= htmlspecialchars((string) strtok($_SERVER['REQUEST_URI'] ?? '', '?'), ENT_QUOTES, 'UTF-8') ?>">
    <header class="accounting-dashboard__heading">
        <div>
            <p class="accounting-dashboard__eyebrow">Financial Dashboard &amp; Analytics</p>
            <h1 class="h3 mb-1">Accounting Financial Overview</h1>
            <p class="text-muted mb-0">Financial Policy &amp; Collection Oversight · <?= htmlspecialchars((string) ($scope['academic_year'] ?? 'Academic year unavailable') . ' · ' . ($scope['semester'] ?? ''), ENT_QUOTES, 'UTF-8') ?> semester</p>
        </div>
        <a class="btn btn-outline-primary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/collection-reporting-integrated.php', ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-chart-bar me-1" aria-hidden="true"></i>Collection &amp; Analytics</a>
    </header>

    <?php if ($dashboardError !== null): ?>
        <div class="alert alert-warning" role="alert"><i class="ti ti-alert-circle me-1" aria-hidden="true"></i><?= htmlspecialchars($dashboardError, ENT_QUOTES, 'UTF-8') ?></div>
    <?php else: ?>
        <section class="accounting-dashboard__filters" aria-label="Dashboard filters">
            <div class="accounting-dashboard__periods" role="group" aria-label="Collection period">
                <?php foreach (['today' => 'Today', 'week' => 'This Week', 'month' => 'This Month', 'year' => 'This Year', 'custom' => 'Custom Range'] as $periodKey => $periodLabel): ?>
                    <button type="button" class="accounting-period-button<?= ($scope['period'] ?? 'today') === $periodKey ? ' is-active' : '' ?>" data-period="<?= $periodKey ?>" aria-pressed="<?= ($scope['period'] ?? 'today') === $periodKey ? 'true' : 'false' ?>"><?= $periodLabel ?></button>
                <?php endforeach; ?>
            </div>
            <label class="accounting-dashboard__filter"><span>Academic year</span><select id="accountingAcademicYear" class="form-select form-select-sm">
                <?php foreach ($filters['terms'] as $term): $termValue = (string) $term['academic_year'] . '|' . (string) $term['semester']; ?>
                    <option value="<?= htmlspecialchars($termValue, ENT_QUOTES, 'UTF-8') ?>" <?= $termValue === $currentTerm ? 'selected' : '' ?>><?= htmlspecialchars((string) $term['academic_year'] . ' · ' . $term['semester'] . ' semester', ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select></label>
            <div class="accounting-dashboard__filter accounting-dashboard__custom-range"<?= ($scope['period'] ?? '') !== 'custom' ? ' hidden' : '' ?>><label><span>From</span><input type="date" id="accountingStartDate" class="form-control form-control-sm" value="<?= htmlspecialchars(substr((string) ($scope['start_at'] ?? ''), 0, 10), ENT_QUOTES, 'UTF-8') ?>"></label><label><span>To</span><input type="date" id="accountingEndDate" class="form-control form-control-sm" value="<?= htmlspecialchars(substr((string) (($scope['end_exclusive'] ?? '') ? date('Y-m-d', strtotime((string) $scope['end_exclusive'] . ' -1 day')) : ''), 0, 10), ENT_QUOTES, 'UTF-8') ?>"></label></div>
            <div class="accounting-dashboard__basis"><i class="ti ti-info-circle" aria-hidden="true"></i><span><strong>Accounting basis:</strong> gross eligible posted allocations; voided and non-live online attempts are excluded. Processing/convenience fees are not treated as merchant settlement fees or net payout.</span></div>
        </section>

        <div class="accounting-dashboard__refresh" id="accountingRefreshStatus" role="status" aria-live="polite">
            <span class="accounting-dashboard__live-dot" aria-hidden="true"></span><span id="accountingRefreshMessage">Current report data · refreshed <?= htmlspecialchars((string) ($report['generated_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
            <button type="button" class="accounting-dashboard__refresh-button" id="accountingRefreshButton" title="Refresh dashboard data" aria-label="Refresh dashboard data"><i class="ti ti-refresh" aria-hidden="true"></i><span>Refresh now</span></button>
        </div>
        <div class="accounting-dashboard__warnings" id="accountingWarnings" aria-live="polite"></div>

        <div id="accountingDashboardContent" class="accounting-dashboard__content" aria-busy="false">
            <section class="accounting-dashboard__kpis" id="accountingKpis" aria-label="Financial summary"></section>
            <section class="accounting-panel accounting-progress" id="accountingProgress" hidden></section>
            <div class="accounting-dashboard__grid">
                <section class="accounting-panel" aria-labelledby="feeCategoryTitle"><div class="accounting-panel__heading"><div><h2 id="feeCategoryTitle">Collection by Fee Category</h2><p>Eligible fee allocations by verified category</p></div><i class="ti ti-category-2" aria-hidden="true"></i></div><div id="accountingFeeCategories" class="accounting-bars"></div><p class="accounting-panel__foot" id="accountingCategoryFoot"></p></section>
                <section class="accounting-panel" aria-labelledby="movementTitle"><div class="accounting-panel__heading"><div><h2 id="movementTitle">Collection Movement</h2><p>Allocation amounts by payment verified date</p></div></div><div class="accounting-chart-wrap"><canvas id="accountingMovementChart" aria-label="Collection movement chart"></canvas></div></section>
                <section class="accounting-panel" aria-labelledby="salesTitle"><div class="accounting-panel__heading"><div><h2 id="salesTitle">School Sales Catalog</h2><p>Completed merchandise sales by sale date, separate from academic fees</p></div><span class="accounting-panel__total" id="accountingSalesTotal">Unavailable</span></div><div class="accounting-donut-layout"><div class="accounting-donut-wrap"><canvas id="accountingSalesChart" aria-label="School sales categories chart"></canvas><div class="accounting-donut-center" id="accountingSalesCenter"></div></div><div class="accounting-legend" id="accountingSalesLegend"></div></div><p class="accounting-panel__foot" id="accountingSalesDisclosure"></p></section>
                <section class="accounting-panel" aria-labelledby="methodsTitle"><div class="accounting-panel__heading"><div><h2 id="methodsTitle">Payment Methods Distribution</h2><p>Allocation-level classification; Unclassified remains visible</p></div></div><div class="accounting-donut-layout"><div class="accounting-donut-wrap"><canvas id="accountingMethodsChart" aria-label="Payment methods chart"></canvas><div class="accounting-donut-center" id="accountingMethodsCenter"></div></div><div class="accounting-legend" id="accountingMethodsLegend"></div></div><p class="accounting-panel__foot" id="accountingMethodsFoot"></p></section>
            </div>
            <div class="accounting-dashboard__bottom-grid">
                <section class="accounting-panel accounting-recent" aria-labelledby="recentTitle"><div class="accounting-panel__heading"><div><h2 id="recentTitle">Recent Verified Collections</h2><p>Academic payment allocations in the selected period</p></div></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Verified</th><th>Student / Payer</th><th>Category</th><th>Method</th><th class="text-end">Amount</th><th>Status</th></tr></thead><tbody id="accountingRecentRows"></tbody></table></div></section>
                <aside class="accounting-panel accounting-source" aria-labelledby="sourceTitle"><div class="accounting-panel__heading"><div><h2 id="sourceTitle">Data Sources &amp; Freshness</h2><p>Read-only report basis</p></div><i class="ti ti-database" aria-hidden="true"></i></div><dl id="accountingSourceDetails"></dl><a class="accounting-source__link" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/collection-reporting-integrated.php', ENT_QUOTES, 'UTF-8') ?>">Open Collection &amp; Analytics <i class="ti ti-arrow-up-right" aria-hidden="true"></i></a></aside>
            </div>
        </div>
    <?php endif; ?>
</div>
<?php if ($report !== null): ?>
<script>window.ACCOUNTING_ADMIN_DASHBOARD_BOOTSTRAP = <?= json_encode($report, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;</script>
<script src="<?= htmlspecialchars(BASE_URL . '/modules/payment/assets/js/accounting-admin-dashboard.js?v=1', ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php endif; ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
