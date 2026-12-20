<?php
declare(strict_types=1);

// Auto-refresh JSON endpoint for Accounting Manager Financial Insights must not count as user activity.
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
// 1. Financial Insights & Analytics Report (moved from Accounting Admin -> Manager)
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
    error_log('Accounting Manager financial insights dashboard: ' . $e->getMessage());
    if ($isRefreshRequest) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Dashboard data is temporarily unavailable.']);
        exit;
    }
    $report = null;
    $dashboardError = 'Financial insights data is temporarily unavailable.';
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
    'pending_corrections' => 0,
    'pending_voids' => 0,
    'escalated_closings' => 0,
    'student_credit_pool' => '0.00',
    'open_concerns_count' => 0,
];
try {
    if ($mgrTblExists($pdo, 'ready_billing_runs')) {
        $oversight['pending_bulk_runs'] = (int) $pdo->query("SELECT COUNT(*) FROM ready_billing_runs WHERE status IN ('SUBMITTED','RESUBMITTED')")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'billing_correction_requests')) {
        $oversight['pending_corrections'] = (int) $pdo->query("SELECT COUNT(*) FROM billing_correction_requests WHERE status = 'PENDING_MANAGER_APPROVAL'")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'cashier_sale_void_requests')) {
        $oversight['pending_voids'] = (int) $pdo->query("SELECT COUNT(*) FROM cashier_sale_void_requests WHERE status = 'PENDING'")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'school_sales_daily_closings')) {
        $oversight['escalated_closings'] = (int) $pdo->query("SELECT COUNT(*) FROM school_sales_daily_closings WHERE status = 'DISCREPANCY_ESCALATED'")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'student_credit_ledger')) {
        $val = $pdo->query("SELECT COALESCE(SUM(CASE WHEN entry_type = 'CREDIT' THEN amount ELSE -amount END), 0) FROM student_credit_ledger")->fetchColumn();
        $creditMoney = PaymentMoney::fromDecimalString((string) ($val ?: '0.00'));
        $oversight['student_credit_pool'] = $creditMoney->toCentavos() > 0 ? $creditMoney->toDecimalString() : '0.00';
    }
    if ($mgrTblExists($pdo, 'payment_concern_workflows')) {
        $oversight['open_concerns_count'] = (int) $pdo->query("SELECT COUNT(*) FROM payment_concern_workflows WHERE workflow_status NOT IN ('Resolved','Rejected')")->fetchColumn();
    }
} catch (Throwable $e) {
    error_log('Accounting Manager oversight counts fallback: ' . $e->getMessage());
}
$totalPendingApprovals = $oversight['pending_bulk_runs'] + $oversight['pending_corrections'] + $oversight['pending_voids'] + $oversight['escalated_closings'];

$pageTitle = 'Accounting Manager — Full Financial Oversight';
$activeModule = 'payment';
$activePage = 'accounting_manager/dashboard';
$loadChartJs = true;
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=5'];
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Financial Oversight Dashboard', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);

$scope = $report['scope'] ?? [];
$filters = $report['filter_options'] ?? ['terms' => [], 'report_years' => []];
$currentTerm = (string) ($scope['academic_year'] ?? '') . '|' . (string) ($scope['semester'] ?? '');
?>
<main class="container-fluid payment-page pms-ui py-4 accounting-dashboard" id="accountingAdminDashboard"
      data-endpoint="<?= htmlspecialchars((string) strtok($_SERVER['REQUEST_URI'] ?? '', '?'), ENT_QUOTES, 'UTF-8') ?>">

    <header class="accounting-dashboard__heading d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <span class="pms-head__badge"><i class="ti ti-shield-check" aria-hidden="true"></i>RBAC scoped: Accounting Manager · Full Financial Insights &amp; Approvals</span>
            <h1 class="h3 mb-1">Accounting Financial Overview &amp; Oversight</h1>
            <p class="mb-0">Track institutional collections, balances, separated School Sales analytics, Student Credits, and decide Maker-Checker approvals.</p>
        </div>
        <nav class="d-flex flex-wrap gap-2" aria-label="Accounting Manager financial oversight">
            <a class="btn btn-primary btn-sm" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php', ENT_QUOTES, 'UTF-8') ?>">Bulk Billing Queue (<?= $oversight['pending_bulk_runs'] ?>)</a>
            <a class="btn btn-outline-primary btn-sm" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/collection-reporting-analytics.php', ENT_QUOTES, 'UTF-8') ?>">Collection &amp; Sales Reports</a>
            <a class="btn btn-outline-primary btn-sm" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/payment-history-ledger-system.php', ENT_QUOTES, 'UTF-8') ?>">Transaction History</a>
            <a class="btn btn-outline-secondary btn-sm" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/payment-concern-portal.php', ENT_QUOTES, 'UTF-8') ?>">Concerns (<?= $oversight['open_concerns_count'] ?>)</a>
        </nav>
    </header>

    <!-- Manager Action & Credit Summary Bar (Production MIS Admin top-accent KPI style) -->
    <section class="row g-3 mb-4" aria-label="Manager approval and credit summary">
        <div class="col-12 col-md-4">
            <div class="card h-100 pms-kpi-top-card <?= $totalPendingApprovals > 0 ? 'is-danger' : 'is-success' ?>">
                <div class="card-body py-3">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div class="small text-uppercase fw-bold text-muted">Pending Manager Approvals</div>
                        <span class="payment-metric-icon"><i class="ti ti-checklist" aria-hidden="true"></i></span>
                    </div>
                    <div class="h4 fw-bold my-1 payment-table-money <?= $totalPendingApprovals > 0 ? 'text-danger' : 'text-dark' ?>"><?= number_format($totalPendingApprovals) ?></div>
                    <div class="d-flex flex-wrap gap-1 small pms-kpi-foot">
                        <span class="badge bg-light border">OR-05 Bulk: <?= $oversight['pending_bulk_runs'] ?></span>
                        <span class="badge bg-light border">OR-03 Corrections: <?= $oversight['pending_corrections'] ?></span>
                        <span class="badge bg-light border">OR-04 Voids: <?= $oversight['pending_voids'] ?></span>
                        <span class="badge bg-light border">Cash Var: <?= $oversight['escalated_closings'] ?></span>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card h-100 pms-kpi-top-card is-info">
                <div class="card-body py-3">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div class="small text-uppercase fw-bold text-muted">Student Credit Pool (G-3)</div>
                        <span class="payment-metric-icon"><i class="ti ti-wallet" aria-hidden="true"></i></span>
                    </div>
                    <div class="h4 fw-bold my-1 payment-table-money"><?= htmlspecialchars($fmtPeso($oversight['student_credit_pool']), ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="small text-muted pms-kpi-foot">Separate non-expiring overpayment ledger</div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-4">
            <div class="card h-100 pms-kpi-top-card is-neutral">
                <div class="card-body py-3">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div class="small text-uppercase fw-bold text-muted">Open Payment Concerns</div>
                        <span class="payment-metric-icon"><i class="ti ti-message-report" aria-hidden="true"></i></span>
                    </div>
                    <div class="h4 fw-bold my-1 payment-table-money"><?= number_format($oversight['open_concerns_count']) ?></div>
                    <div class="small text-muted pms-kpi-foot">Read-only oversight of active student investigations</div>
                </div>
            </div>
        </div>
    </section>

    <!-- Full Financial Insights & Charts (owned exclusively by Accounting Manager) -->
    <?php if ($dashboardError !== null): ?>
        <section class="pms-panel mb-4" aria-label="Financial insights status">
            <div class="payment-empty-state">
                <i class="ti ti-chart-bar-off" aria-hidden="true"></i>
                <h2 class="h6 fw-bold mb-1">No Financial Cohort Selected Yet</h2>
                <p class="small text-muted mb-0"><?= htmlspecialchars($dashboardError, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </section>
    <?php else: ?>
        <section class="accounting-dashboard__filters" aria-label="Dashboard filters">
            <div class="accounting-dashboard__periods" role="group" aria-label="Collection period">
                <?php foreach (['today' => 'Today', 'week' => 'This Week', 'month' => 'This Month', 'year' => 'This Year', 'custom' => 'Custom Range'] as $periodKey => $periodLabel): ?>
                    <button type="button" class="accounting-period-button<?= ($scope['period'] ?? 'today') === $periodKey ? ' is-active' : '' ?>" data-period="<?= $periodKey ?>" aria-pressed="<?= ($scope['period'] ?? 'today') === $periodKey ? 'true' : 'false' ?>"><?= $periodLabel ?></button>
                <?php endforeach; ?>
            </div>
            <label class="accounting-dashboard__filter"><span>Academic year</span><select id="accountingAcademicYear" class="form-select form-select-sm"<?= empty($filters['terms']) ? ' disabled' : '' ?>>
                <?php if (empty($filters['terms'])): ?><option value="" selected>Academic terms unavailable</option><?php endif; ?>
                <?php foreach ($filters['terms'] as $term): $termValue = (string) $term['academic_year'] . '|' . (string) $term['semester']; ?>
                    <option value="<?= htmlspecialchars($termValue, ENT_QUOTES, 'UTF-8') ?>" <?= $termValue === $currentTerm ? 'selected' : '' ?>><?= htmlspecialchars((string) $term['academic_year'] . ' · ' . $term['semester'] . ' semester', ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select></label>
            <div class="accounting-dashboard__filter accounting-dashboard__custom-range"<?= ($scope['period'] ?? '') !== 'custom' ? ' hidden' : '' ?>><label><span>From</span><input type="date" id="accountingStartDate" class="form-control form-control-sm" value="<?= htmlspecialchars(substr((string) ($scope['start_at'] ?? ''), 0, 10), ENT_QUOTES, 'UTF-8') ?>"></label><label><span>To</span><input type="date" id="accountingEndDate" class="form-control form-control-sm" value="<?= htmlspecialchars(substr((string) (($scope['end_exclusive'] ?? '') ? date('Y-m-d', strtotime((string) $scope['end_exclusive'] . ' -1 day')) : ''), 0, 10), ENT_QUOTES, 'UTF-8') ?>"></label></div>
        </section>

        <div class="accounting-dashboard__refresh" id="accountingRefreshStatus" role="status" aria-live="polite">
            <span class="accounting-dashboard__live-dot" aria-hidden="true"></span><span id="accountingRefreshMessage">Current report data · refreshed <?= htmlspecialchars((string) ($report['generated_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
            <button type="button" class="accounting-dashboard__refresh-button" id="accountingRefreshButton" title="Refresh dashboard data" aria-label="Refresh dashboard data"><i class="ti ti-refresh" aria-hidden="true"></i><span>Refresh now</span></button>
        </div>
        <div class="accounting-dashboard__warnings" id="accountingWarnings" aria-live="polite"></div>

        <div id="accountingDashboardContent" class="accounting-dashboard__content mb-4" aria-busy="false">
            <section class="accounting-dashboard__kpis" id="accountingKpis" aria-label="Financial summary"></section>
            <section class="accounting-panel accounting-progress" id="accountingProgress" hidden></section>
            <div class="accounting-dashboard__grid">
                <section class="accounting-panel" aria-labelledby="feeCategoryTitle"><div class="accounting-panel__heading"><div><h2 id="feeCategoryTitle">Collection by Fee Category</h2><p>Eligible fee allocations by verified category</p></div><i class="ti ti-category-2" aria-hidden="true"></i></div><div id="accountingFeeCategories" class="accounting-bars"></div><p class="accounting-panel__foot" id="accountingCategoryFoot"></p></section>
                <section class="accounting-panel" aria-labelledby="movementTitle"><div class="accounting-panel__heading"><div><h2 id="movementTitle">Collection Movement</h2><p id="accountingMovementSub">By verified date (selected period)</p></div><div class="d-flex align-items-center gap-3 small fw-semibold" aria-label="Collection movement legend"><span class="d-inline-flex align-items-center gap-1"><span style="width:9px;height:9px;border-radius:50%;background:#1E3A8A;display:inline-block;"></span>Digital</span><span class="d-inline-flex align-items-center gap-1"><span style="width:9px;height:9px;border-radius:50%;background:#B4C6FC;display:inline-block;"></span>Cash</span></div></div><div class="accounting-chart-wrap" id="accountingMovementWrap"><canvas id="accountingMovementChart" aria-label="Collection movement chart"></canvas></div><p id="accountingMovementState" class="accounting-panel__foot" hidden></p></section>
                <section class="accounting-panel" aria-labelledby="salesTitle"><div class="accounting-panel__heading"><div><h2 id="salesTitle">School Sales Catalog</h2><p>Completed merchandise sales by sale date, separate from academic fees</p></div><span class="accounting-panel__total" id="accountingSalesTotal">Unavailable</span></div><div class="accounting-donut-layout"><div class="accounting-donut-wrap"><canvas id="accountingSalesChart" aria-label="School sales categories chart"></canvas><div class="accounting-donut-center" id="accountingSalesCenter"></div></div><div class="accounting-legend" id="accountingSalesLegend"></div></div><p class="accounting-panel__foot" id="accountingSalesDisclosure"></p></section>
                <section class="accounting-panel" aria-labelledby="methodsTitle"><div class="accounting-panel__heading"><div><h2 id="methodsTitle">Payment Methods Distribution</h2><p>Allocation-level classification; Unclassified remains visible</p></div></div><div class="accounting-donut-layout"><div class="accounting-donut-wrap"><canvas id="accountingMethodsChart" aria-label="Payment methods chart"></canvas><div class="accounting-donut-center" id="accountingMethodsCenter"></div></div><div class="accounting-legend" id="accountingMethodsLegend"></div></div><p class="accounting-panel__foot" id="accountingMethodsFoot"></p></section>
            </div>
            <div class="accounting-dashboard__bottom-grid">
                <section class="accounting-panel accounting-recent" aria-labelledby="recentTitle"><div class="accounting-panel__heading"><div><h2 id="recentTitle">Recent Verified Collections</h2><p>Academic payment allocations in the selected period</p></div></div><div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Verified</th><th>Student / Payer</th><th>Category</th><th>Method</th><th class="text-end">Amount</th><th>Status</th></tr></thead><tbody id="accountingRecentRows"></tbody></table></div></section>
                <aside class="accounting-panel accounting-source" aria-labelledby="sourceTitle"><div class="accounting-panel__heading"><div><h2 id="sourceTitle">Data Sources &amp; Freshness</h2><p>Read-only report basis</p></div><i class="ti ti-database" aria-hidden="true"></i></div><dl id="accountingSourceDetails"></dl></aside>
            </div>
        </div>
    <?php endif; ?>

    <!-- Maker-Checker Approval Queues -->
    <section class="card border-0 shadow-sm mt-4" id="managerReadyRunsWidget"
        data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/ready-to-bill.php', ENT_QUOTES, 'UTF-8') ?>"
        data-queue-url="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php', ENT_QUOTES, 'UTF-8') ?>">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <div>
                <h2 class="h5 mb-1">Pending Bulk Billing Approvals (OR-05)</h2>
                <p class="small text-muted mb-0">Submitted and resubmitted runs awaiting independent Manager review.</p>
            </div>
            <a class="btn btn-outline-primary btn-sm" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php', ENT_QUOTES, 'UTF-8') ?>">Open Full Review Queue</a>
        </div>
        <div class="card-body" id="managerReadyRunsBody" aria-live="polite">Loading pending Bulk Billing runs…</div>
    </section>

    <section class="card border-0 shadow-sm mt-4">
        <div class="card-header bg-white"><h2 class="h5 mb-1">Cashier School Sale Void Requests (OR-04)</h2><p class="small text-muted mb-0">Approve or reject full-line School Sale cash-refund requests. The requesting Cashier executes only after approval.</p></div>
        <div class="card-body">
            <?php if ($cashierVoidEnabled): ?>
                <div id="cashierVoidApprovalApp" data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/cashier/school-sale-voids.php', ENT_QUOTES, 'UTF-8') ?>" data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <div id="cashierVoidApprovalNotice" class="small mb-2" aria-live="polite"></div>
                    <div id="cashierVoidApprovalList" aria-live="polite">Loading Cashier void requests…</div>
                </div>
            <?php else: ?>
                <p class="small text-muted mb-0">Cashier item voids are disabled until the C4 schema preflight passes and <code>PAYMENT_SCHOOL_SALES_VOID_ENABLED=true</code> is enabled.</p>
            <?php endif; ?>
        </div>
    </section>

    <section class="card border-0 shadow-sm mt-4" id="billingCorrectionApprovalApp"
        data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/billing-corrections.php', ENT_QUOTES, 'UTF-8') ?>"
        data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
        <div class="card-header bg-white">
            <h2 class="h5 mb-1">Billing Correction Requests (OR-03)</h2>
            <p class="small text-muted mb-0">Review Officer-submitted posted financial correction requests.</p>
        </div>
        <div class="card-body">
            <div id="billingCorrectionApprovalNotice" class="small mb-2" aria-live="polite"></div>
            <div id="billingCorrectionApprovalList" aria-live="polite">Loading correction requests…</div>
        </div>
    </section>

    <section class="card border-0 shadow-sm mt-4" id="managerCashClosingEscalationApp"
        data-closing-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/cashier/school-sales-daily-closing.php', ENT_QUOTES, 'UTF-8') ?>"
        data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
        <div class="card-header bg-white">
            <h2 class="h5 mb-1">Escalated School Sales Cash Discrepancies (SS-BR-11)</h2>
            <p class="small text-muted mb-0">Resolve Officer-escalated daily cash closing variances with mandatory documented remarks.</p>
        </div>
        <div class="card-body">
            <div id="managerCashClosingEscalationList" aria-live="polite">Loading escalated discrepancies…</div>
        </div>
    </section>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<?php if ($report !== null): ?>
<script>window.ACCOUNTING_ADMIN_DASHBOARD_BOOTSTRAP = <?= json_encode($report, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;</script>
<script src="<?= htmlspecialchars(BASE_URL . '/modules/payment/assets/js/accounting-admin-dashboard.js?v=2', ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php endif; ?>
<script>
(() => {
    'use strict';
    const root = document.getElementById('managerReadyRunsWidget');
    const body = document.getElementById('managerReadyRunsBody');
    if (!root || !body) return;
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    fetch(root.dataset.api + '?action=runs&status=SUBMITTED,RESUBMITTED&page=1&page_size=10', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(r => r.json())
        .then(json => {
            if (!json.ok) throw new Error(json.message || 'Unable to load pending runs.');
            const runs = json.data?.runs || [];
            if (!runs.length) { body.innerHTML = '<p class="text-muted mb-0">No Bulk Billing runs are waiting for Manager approval.</p>'; return; }
            body.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Run</th><th>Status</th><th>Submitted By</th><th class="text-end">Total</th><th>Expires</th><th class="text-end">Action</th></tr></thead><tbody>'
                + runs.map(r => `<tr><td><strong>#${r.run_id}</strong> (v${r.revision_no})</td><td><span class="badge text-bg-secondary">${esc(r.status)}</span></td><td>${esc(r.submitted_by_name_snapshot || ('User #' + (r.submitted_by || r.actor_id)))}</td><td class="text-end">₱${esc(window.SMS2MoneyFormat.formatDecimal(r.summary?.total_amount ?? '0.00'))}</td><td><small>${esc(r.expires_at || '—')}</small></td><td class="text-end"><a class="btn btn-primary btn-sm" href="${esc(root.dataset.queueUrl)}">Review</a></td></tr>`).join('')
                + '</tbody></table></div>';
        })
        .catch(err => { body.innerHTML = `<p class="text-danger mb-0">${esc(err.message)}</p>`; });
})();
</script>
<?php if ($cashierVoidEnabled): ?><script src="<?= BASE_URL ?>/modules/payment/assets/js/cashier-void-approvals.js?v=1"></script><?php endif; ?>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/billing-correction-approvals.js?v=1"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/school-sales-closing-workspace.js?v=1"></script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
