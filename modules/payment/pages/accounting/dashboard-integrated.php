<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';

requireAuth();
requirePaymentPermission('billing.individual.process');

$pageTitle = 'Billing & Payment Operations';
$activeModule = 'payment';
$activePage = 'accounting/dashboard';
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Accounting Officer Dashboard', 'url' => null],
];
$extraHeadCss = [
    BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9',
    BASE_URL . '/modules/payment/assets/css/academic-pillar-dashboards.css?v=5',
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>

<main class="container-fluid payment-page pms-ui ap-dash accounting-dashboard py-4"
      id="officerDashboard"
      data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/officer-dashboard.php', ENT_QUOTES, 'UTF-8') ?>"
      data-billing-url="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/student-billing-invoicing.php', ENT_QUOTES, 'UTF-8') ?>"
      data-concerns-url="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/payment-concern-portal.php', ENT_QUOTES, 'UTF-8') ?>"
      data-aub-url="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/bank-reconciliation.php', ENT_QUOTES, 'UTF-8') ?>">

    <!-- 1. Compact Header -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-receipt" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>Billing &amp; Payment Operations</h1>
                    <span class="mgr-code-pill">Accounting Officer</span>
                </div>
                <p class="mgr-header__sub">Manage student assessments, bulk billing runs, and payment concern resolutions.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <?php paymentUserGuideButton('accounting_officer', 'dashboard'); ?>
            <button type="button" id="officerRefreshBtn" class="btn btn-outline-secondary btn-sm">
                <i class="ti ti-refresh" aria-hidden="true"></i><span>Refresh</span>
            </button>
        </div>
    </header>

    <!-- Term Filter Card (Aligned Academic Year & Semester) -->
    <section class="ap-card ap-term-bar mb-4" aria-label="Academic term filter">
        <form id="officerDashboardFilters" class="ap-term-controls flex-grow-1">
            <div>
                <label class="ap-label-xs" for="officerAcademicYear">Academic Year</label>
                <select id="officerAcademicYear" class="form-select ap-select ap-select--compact" name="academic_year"></select>
            </div>
            <div>
                <label class="ap-label-xs" for="officerSemester">Semester</label>
                <select id="officerSemester" class="form-select ap-select ap-select--compact" name="semester">
                    <option value="">Active Term (Auto)</option>
                    <option value="1st">1st Semester</option>
                    <option value="2nd">2nd Semester</option>
                    <option value="Summer">Summer Term</option>
                </select>
            </div>
        </form>
        <div class="small text-muted d-none d-md-flex align-items-center gap-1">
            <i class="ti ti-calendar-event text-primary" aria-hidden="true"></i>
            <span>Showing operational metrics for the selected term</span>
        </div>
    </section>

    <!-- 2. 4 KPI Cards -->
    <section class="row g-3 mb-4" id="officerKpis" aria-label="Key Operational Metrics"></section>

    <!-- 3. Charts Row (8/4) -->
    <section class="row g-4 mb-4" aria-label="Operational Charts">
        <div class="col-12 col-xl-8">
            <div class="ap-card ap-card-body h-100">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                    <div>
                        <h2 class="ap-card-title">Successful Managed Assessments — Last 7 Days</h2>
                        <p class="ap-card-subtitle">Daily count of completed student fee assessments</p>
                    </div>
                    <div class="ap-legend-inline" aria-label="Chart legend">
                        <span><span class="ap-legend-swatch" style="background:#1e3a8a"></span>Bulk Runs</span>
                        <span><span class="ap-legend-swatch" style="background:#27c38a"></span>Individual</span>
                    </div>
                </div>
                <div id="assessmentTrendEmpty" class="ap-empty-state text-muted small">Loading activity…</div>
                <div id="assessmentTrendWrap" class="d-none" style="height:230px">
                    <canvas id="assessmentTrendChart"></canvas>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-4">
            <div class="ap-card ap-card-body h-100 d-flex flex-column justify-content-between">
                <div>
                    <h2 class="ap-card-title">Bulk Assignment Outcomes</h2>
                    <p class="ap-card-subtitle">Distribution across recent runs</p>
                </div>
                <div id="outcomesEmpty" class="ap-empty-state text-muted small">Loading outcomes…</div>
                <div id="outcomesWrap" class="ap-donut-wrap d-none my-2">
                    <div class="ap-donut-canvas-box">
                        <canvas id="outcomesChart"></canvas>
                        <div class="ap-donut-center">
                            <span id="outcomesTotalValue" class="ap-donut-total">0</span>
                            <span class="ap-donut-caption">Total</span>
                        </div>
                    </div>
                    <div id="outcomesLegend" class="ap-donut-legend"></div>
                </div>
            </div>
        </div>
    </section>

    <!-- 4. Unified 2-Column Operational Workspace (Left 8: Work Queue + Activity; Right 4: Quick Actions + Attention + Summary) -->
    <section class="row g-4 align-items-start" aria-label="Operational Work Queue, Actions and Summary">
        <div class="col-12 col-xl-8 d-flex flex-column gap-4">
            <div class="ap-card overflow-hidden">
                <div class="ap-card-header">
                    <div>
                        <h2 class="ap-card-title">Bulk Billing Work Queue</h2>
                        <p class="ap-card-subtitle">Your active and recent assessment generation runs</p>
                    </div>
                    <a class="ap-btn-primary ap-btn-sm" data-quick="bulk" href="#">
                        <i class="ti ti-plus" aria-hidden="true"></i>
                        <span>New Bulk Run</span>
                    </a>
                </div>
                <div class="d-none d-md-block table-responsive">
                    <table class="ap-table">
                        <thead>
                            <tr>
                                <th>Run ID</th>
                                <th>Term</th>
                                <th>Cohort</th>
                                <th>Students</th>
                                <th>Status</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody id="workQueueRows">
                            <tr><td colspan="6" class="text-center text-muted py-4">Loading work queue…</td></tr>
                        </tbody>
                    </table>
                </div>
                <div id="workQueueMobile" class="d-md-none"></div>
            </div>

            <div class="ap-card ap-card-body">
                <h2 class="ap-card-title mb-3">Recent Operational Activity</h2>
                <ul id="recentOperationalList" class="ap-activity-list">
                    <li class="text-muted small">Loading recent activity…</li>
                </ul>
            </div>
        </div>

        <div class="col-12 col-xl-4 d-flex flex-column gap-4">
            <div class="ap-card ap-card-body">
                <h2 class="ap-card-title mb-3">Quick Actions</h2>
                <div class="ap-action-grid">
                    <a class="ap-action-tile" data-quick="individual" href="#">
                        <i class="ti ti-calculator" aria-hidden="true"></i>
                        <span>Individual Billing</span>
                    </a>
                    <a class="ap-action-tile" data-quick="bulk" href="#">
                        <i class="ti ti-stack-2" aria-hidden="true"></i>
                        <span>Create Bulk Assessment</span>
                    </a>
                    <a class="ap-action-tile" data-quick="concerns" href="#">
                        <i class="ti ti-message-report" aria-hidden="true"></i>
                        <span>Review Payment Concerns</span>
                    </a>
                    <a class="ap-action-tile" data-quick="aub" href="#">
                        <i class="ti ti-building-bank" aria-hidden="true"></i>
                        <span>AUB Reconciliation</span>
                    </a>
                </div>
            </div>

            <div class="ap-card ap-card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="ap-card-title">Attention Required</h2>
                    <span id="attentionCountBadge" class="ap-pill ap-pill--neutral">0 Items</span>
                </div>
                <div id="attentionRequired" class="d-flex flex-column gap-2"></div>
            </div>

            <div class="ap-summary-panel">
                <div>
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <h2 class="ap-card-title">My Bulk Generation Summary</h2>
                        <span class="ap-pill ap-pill--primary">Scoped to Your Account</span>
                    </div>
                    <p id="mySummaryScopeNote" class="ap-card-subtitle mb-3">
                        Personal summary scoped strictly to your own Accounting Officer runs for the selected term.
                    </p>
                </div>
                <div class="row g-2">
                    <div class="col-4">
                        <div class="ap-summary-stat">
                            <span class="ap-label-xs mb-0">My Runs</span>
                            <div id="mySummaryRuns" class="ap-summary-stat-val">0</div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="ap-summary-stat">
                            <span class="ap-label-xs mb-0">Students</span>
                            <div id="mySummaryStudents" class="ap-summary-stat-val">0</div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="ap-summary-stat">
                            <span class="ap-label-xs mb-0">Total</span>
                            <div id="mySummaryTotal" class="ap-summary-stat-val">₱0.00</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>
</main>
<script src="<?= htmlspecialchars(BASE_URL . '/assets/vendor/chartjs/chart.umd.min.js', ENT_QUOTES, 'UTF-8') ?>"></script>
<script src="<?= htmlspecialchars(BASE_URL . '/modules/payment/assets/js/accounting-officer-dashboard.js?v=6', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php paymentUserGuideDrawer('accounting_officer', 'dashboard'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
