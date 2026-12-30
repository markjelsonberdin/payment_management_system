<?php
declare(strict_types=1);

if (($_GET['format'] ?? '') === 'json' && !defined('SMS_PASSIVE_REQUEST')) {
    define('SMS_PASSIVE_REQUEST', true);
}

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/AccountingAdminReadinessService.php';

requireAuth();
requirePaymentPermission('report.admin_dashboard.view');

$requestedTermId = filter_input(INPUT_GET, 'term_id', FILTER_VALIDATE_INT);
$readinessService = new AccountingAdminReadinessService($pdo);
$readinessData = $readinessService->load($requestedTermId && $requestedTermId > 0 ? (int) $requestedTermId : null, 5);

$terms = $readinessData['terms'];
$selectedTerm = $readinessData['selected_term'];
$readinessRows = $readinessData['readiness_rows'];
$activeProgramCodes = $readinessData['active_program_codes'];
$missingBreakdownNames = $readinessData['missing_breakdown_groups'];
$lowStockItems = $readinessData['low_stock_items'];
$feePolicy = $readinessData['fee_policy'];
$loadError = $readinessData['load_error'];
$kpis = $readinessData['kpis'];

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => $loadError === null,
        'selected_term' => $selectedTerm,
        'kpis' => $kpis,
        'readiness_rows' => $readinessRows,
        'active_program_codes' => $activeProgramCodes,
        'missing_breakdown_groups' => $missingBreakdownNames,
        'low_stock_items' => $lowStockItems,
        'fee_policy' => $feePolicy,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$termLabel = static function (array $t): string {
    $sem = (string) ($t['semester_type'] ?? '');
    $semText = match ($sem) {
        '1st' => '1st Semester',
        '2nd' => '2nd Semester',
        'Summer' => 'Summer Term',
        default => $sem !== '' ? $sem : (string) ($t['term_name'] ?? 'Term'),
    };
    $ay = (string) ($t['ay_code'] ?? '');
    return $ay !== '' ? ($semText . ' · AY ' . str_replace('-', '–', $ay)) : $semText;
};

$termStatusMeta = static function (?array $t): array {
    if ($t === null) {
        return ['None Configured', 'ap-pill--neutral'];
    }
    return match (strtoupper((string) ($t['status'] ?? ''))) {
        'OPEN' => ['Open', 'ap-pill--success'],
        'UPCOMING' => ['Upcoming', 'ap-pill--info'],
        'CLOSED' => ['Closed', 'ap-pill--neutral'],
        default => [ucfirst(strtolower((string) ($t['status'] ?? 'Unknown'))), 'ap-pill--neutral'],
    };
};

[$selectedTermStatusLabel, $selectedTermPillClass] = $termStatusMeta($selectedTerm);
$feePolicyLabel = $feePolicy === 'pass_to_student' ? 'Pass to Student' : 'Absorb by School';
$termsBreakdownParts = [];
if ($kpis['open_terms'] > 0 || $kpis['upcoming_terms'] > 0 || $kpis['closed_terms'] === 0) {
    $termsBreakdownParts[] = number_format($kpis['open_terms']) . ' Open';
    $termsBreakdownParts[] = number_format($kpis['upcoming_terms']) . ' Upcoming';
}
if ($kpis['closed_terms'] > 0) {
    $termsBreakdownParts[] = number_format($kpis['closed_terms']) . ' Closed';
}
$termsBreakdownText = implode(' · ', $termsBreakdownParts);

$tabsEnabled = paymentFeeSetupTabsEnabled();
$selectedTermId = $selectedTerm !== null ? (int) $selectedTerm['academic_term_id'] : 0;
$feeSetupBaseUrl = BASE_URL . '/modules/payment/pages/accounting/' . ($tabsEnabled ? 'fee-setup.php' : 'fee-setup-configuration.php');
$feeSetupUrl = ($tabsEnabled && $selectedTermId > 0)
    ? ($feeSetupBaseUrl . '?tab=schedule&term_id=' . $selectedTermId)
    : $feeSetupBaseUrl;
$feeSetupTermsUrl = $tabsEnabled ? ($feeSetupBaseUrl . '?tab=terms') : $feeSetupBaseUrl;
$feeSetupCatalogueUrl = $tabsEnabled ? ($feeSetupBaseUrl . '?tab=catalogue') : $feeSetupBaseUrl;
$schoolSalesCatalogUrl = BASE_URL . '/modules/payment/pages/accounting_admin/school-sales-catalog.php';
$schoolSalesInventoryUrl = $schoolSalesCatalogUrl . '?tab=inventory';
$feePolicyUrl = BASE_URL . '/modules/payment/pages/accounting_admin/payment-fee-policy.php';

$pageTitle = 'Fee Setup & Term Readiness';
$activeModule = 'payment';
$activePage = 'accounting_admin/dashboard';
$extraHeadCss = [
    BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=7',
    BASE_URL . '/modules/payment/assets/css/academic-pillar-dashboards.css?v=4',
];
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Accounting Admin Dashboard', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>

<main class="container-fluid payment-page pms-ui ap-dash accounting-dashboard py-4" id="adminTermReadinessApp" data-load-error="<?= htmlspecialchars((string) ($loadError ?? ''), ENT_QUOTES, 'UTF-8') ?>">
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-adjustments-horizontal" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>Fee Setup &amp; Term Readiness</h1>
                    <span class="mgr-code-pill">Accounting Admin</span>
                </div>
                <p class="mgr-header__sub">Check if your academic terms, tuition &amp; fee rates, and school items are ready for student billing.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <?php paymentUserGuideButton('accounting_admin', 'dashboard'); ?>
            <a class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1" href="<?= htmlspecialchars($feeSetupUrl, ENT_QUOTES, 'UTF-8') ?>">
                <i class="ti ti-adjustments-horizontal" aria-hidden="true"></i>
                <span>Go to Fee Setup</span>
            </a>
        </div>
    </header>

    <!-- Academic Term Bar -->
    <section class="ap-card ap-term-bar" aria-label="Academic Term Selection">
        <form id="adminReadinessTermForm" method="get" class="ap-term-controls">
            <div>
                <label class="ap-label-xs" for="adminReadinessTermSelect">Academic Term</label>
                <select id="adminReadinessTermSelect" name="term_id" class="form-select ap-select" <?= empty($terms) ? 'disabled' : '' ?>>
                    <?php if (empty($terms)): ?>
                        <option value="">No Academic Terms Configured</option>
                    <?php else: ?>
                        <?php foreach ($terms as $t): ?>
                            <?php $tid = (int) $t['academic_term_id']; ?>
                            <option value="<?= $tid ?>" <?= ($selectedTerm !== null && (int) $selectedTerm['academic_term_id'] === $tid) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($termLabel($t), ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </select>
            </div>
            <div>
                <span class="ap-label-xs">Term Status</span>
                <div class="py-1">
                    <span class="ap-pill <?= htmlspecialchars($selectedTermPillClass, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="ap-pill-dot" aria-hidden="true"></span>
                        <?= htmlspecialchars($selectedTermStatusLabel, ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>
            </div>
            <?php if (!empty($terms)): ?>
                <noscript><button type="submit" class="btn btn-sm btn-outline-primary">Apply Term</button></noscript>
            <?php endif; ?>
        </form>
        <div class="ap-subtitle">
            Showing billing readiness for the selected academic term.
        </div>
    </section>

    <!-- 4 KPI Cards (Production MIS Admin top-accent card anatomy) -->
    <section class="row g-4 mb-4" aria-label="Key Readiness Metrics">
        <div class="col-12 col-sm-6 col-xl-3">
            <div class="ap-card ap-kpi-card is-primary">
                <div>
                    <div class="ap-kpi-top">
                        <span class="ap-label-xs mb-0">Academic Terms</span>
                        <span class="ap-kpi-icon ap-kpi-icon--primary" aria-hidden="true"><i class="ti ti-calendar-event"></i></span>
                    </div>
                    <div class="ap-kpi-value"><?= number_format($kpis['total_terms']) ?></div>
                </div>
                <p class="ap-kpi-note"><?= htmlspecialchars($termsBreakdownText, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="ap-card ap-kpi-card is-primary">
                <div>
                    <div class="ap-kpi-top">
                        <span class="ap-label-xs mb-0">Active Fee Groups</span>
                        <span class="ap-kpi-icon ap-kpi-icon--primary" aria-hidden="true"><i class="ti ti-folder"></i></span>
                    </div>
                    <div class="ap-kpi-value"><?= number_format($kpis['active_fee_groups']) ?></div>
                </div>
                <p class="ap-kpi-note">Fee types ready to assign rates</p>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="ap-card ap-kpi-card <?= $kpis['missing_active_schedule'] > 0 ? 'is-danger' : 'is-success' ?>">
                <div>
                    <div class="ap-kpi-top">
                        <span class="ap-label-xs mb-0">Unscheduled Fee Groups</span>
                        <span class="ap-kpi-icon <?= $kpis['missing_active_schedule'] > 0 ? 'ap-kpi-icon--error' : 'ap-kpi-icon--success' ?>" aria-hidden="true">
                            <i class="ti <?= $kpis['missing_active_schedule'] > 0 ? 'ti-alert-triangle' : 'ti-circle-check' ?>"></i>
                        </span>
                    </div>
                    <div class="ap-kpi-value <?= $kpis['missing_active_schedule'] > 0 ? 'ap-kpi-value--error' : '' ?>">
                        <?= number_format($kpis['missing_active_schedule']) ?>
                    </div>
                </div>
                <p class="ap-kpi-note <?= $kpis['missing_active_schedule'] > 0 ? 'ap-kpi-note--error' : 'ap-kpi-note--success' ?>">
                    <?= $kpis['missing_active_schedule'] > 0 ? 'Active fees still missing rates' : 'All active fees have published rates' ?>
                </p>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="ap-card ap-kpi-card is-info">
                <div>
                    <div class="ap-kpi-top">
                        <span class="ap-label-xs mb-0">Unpublished Fee Drafts</span>
                        <span class="ap-kpi-icon ap-kpi-icon--secondary" aria-hidden="true"><i class="ti ti-file-pencil"></i></span>
                    </div>
                    <div class="ap-kpi-value"><?= number_format($kpis['draft_schedules']) ?></div>
                </div>
                <p class="ap-kpi-note">Saved drafts waiting to be activated</p>
            </div>
        </div>
    </section>

    <!-- Main Bento Grid: 8/4 -->
    <div class="row g-4 align-items-start">
        <!-- Left 8 Cols: Selected-Term Readiness Table -->
        <div class="col-12 col-xl-8">
            <section class="ap-card overflow-hidden" aria-label="Selected-Term Readiness">
                <div class="ap-card-header">
                    <div>
                        <h2 class="ap-card-title">Term Fee Readiness</h2>
                        <p class="ap-card-subtitle">Shows which fee groups already have active rates for the selected term.</p>
                    </div>
                    <span class="ap-pill ap-pill--neutral"><?= number_format(count($readinessRows)) ?> Group<?= count($readinessRows) === 1 ? '' : 's' ?> Shown</span>
                </div>

                <?php if (empty($readinessRows)): ?>
                    <div class="ap-empty-state">
                        <div class="ap-empty-icon" aria-hidden="true"><i class="ti ti-folder-off"></i></div>
                        <h3 class="ap-card-title">No Fee Groups Configured Yet</h3>
                        <p class="ap-card-subtitle mt-1 mb-3">Start in Fee Setup: create an Academic Term, add your Fee Groups, then publish their rates.</p>
                        <a class="ap-btn-primary ap-btn-sm" href="<?= htmlspecialchars($feeSetupTermsUrl, ENT_QUOTES, 'UTF-8') ?>">
                            <i class="ti ti-plus" aria-hidden="true"></i>
                            <span>Start Fee Setup</span>
                        </a>
                    </div>
                <?php else: ?>
                    <!-- Desktop Table -->
                    <div class="d-none d-md-block table-responsive">
                        <table class="ap-table">
                            <thead>
                                <tr>
                                    <th>Fee Group</th>
                                    <th>Catalogue Status</th>
                                    <th>Schedule Status</th>
                                    <th class="text-end">Active Breakdowns</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($readinessRows as $row): ?>
                                    <?php
                                    $isActiveCat = $row['catalogue_status'] === 'Active';
                                    $catPill = $isActiveCat ? 'ap-pill--success' : 'ap-pill--neutral';
                                    $catIcon = $isActiveCat ? 'ti-check' : 'ti-archive';
                                    $schedPill = match ($row['schedule_status']) {
                                        'Active' => 'ap-pill--success',
                                        'Draft' => 'ap-pill--info',
                                        default => $isActiveCat ? 'ap-pill--error' : 'ap-pill--neutral',
                                    };
                                    $schedIcon = match ($row['schedule_status']) {
                                        'Active' => 'ti-circle-check',
                                        'Draft' => 'ti-clock',
                                        default => $isActiveCat ? 'ti-alert-circle' : 'ti-minus',
                                    };
                                    $bdClass = ($isActiveCat && (int) $row['active_breakdowns'] === 0) ? 'text-danger fw-semibold' : ($isActiveCat ? 'fw-semibold' : 'text-muted');
                                    ?>
                                    <tr>
                                        <td class="<?= $isActiveCat ? 'fw-medium' : 'text-muted' ?>">
                                            <a class="text-decoration-none <?= $isActiveCat ? 'text-reset' : 'text-muted' ?>" href="<?= htmlspecialchars($feeSetupUrl, ENT_QUOTES, 'UTF-8') ?>" title="Open selected term schedule in Fee Setup">
                                                <?= htmlspecialchars($row['group_name'], ENT_QUOTES, 'UTF-8') ?>
                                            </a>
                                        </td>
                                        <td>
                                            <span class="ap-pill <?= $catPill ?>"><i class="ti <?= $catIcon ?>" aria-hidden="true"></i><?= htmlspecialchars($row['catalogue_status'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </td>
                                        <td>
                                            <span class="ap-pill <?= $schedPill ?>"><i class="ti <?= $schedIcon ?>" aria-hidden="true"></i><?= htmlspecialchars($row['schedule_status'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </td>
                                        <td class="text-end <?= $bdClass ?>">
                                            <?= number_format((int) $row['active_breakdowns']) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Mobile Stacked Cards -->
                    <div class="d-md-none">
                        <?php foreach ($readinessRows as $row): ?>
                            <?php
                            $isActiveCat = $row['catalogue_status'] === 'Active';
                            $catPill = $isActiveCat ? 'ap-pill--success' : 'ap-pill--neutral';
                            $schedTextClass = match ($row['schedule_status']) {
                                'Active' => 'text-success',
                                'Draft' => 'text-primary',
                                default => $isActiveCat ? 'text-danger' : 'text-muted',
                            };
                            ?>
                            <div class="ap-mobile-row">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <a class="fw-semibold text-decoration-none <?= $isActiveCat ? 'text-reset' : 'text-muted' ?>" href="<?= htmlspecialchars($feeSetupUrl, ENT_QUOTES, 'UTF-8') ?>" title="Open selected term schedule in Fee Setup">
                                        <?= htmlspecialchars($row['group_name'], ENT_QUOTES, 'UTF-8') ?>
                                    </a>
                                    <span class="ap-pill <?= $catPill ?>"><?= htmlspecialchars($row['catalogue_status'], ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                                <div class="d-flex justify-content-between small text-muted">
                                    <span>Schedule: <strong class="<?= $schedTextClass ?>"><?= htmlspecialchars($row['schedule_status'], ENT_QUOTES, 'UTF-8') ?></strong></span>
                                    <span>Breakdowns: <strong><?= number_format((int) $row['active_breakdowns']) ?></strong></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <!-- Right 4 Cols: Setup Checklist + Quick Links -->
        <div class="col-12 col-xl-4 d-flex flex-column gap-4">
            <section class="ap-card ap-card-body d-flex flex-column gap-3" aria-label="Setup Checklist and Alerts">
                <div class="d-flex align-items-center justify-content-between">
                    <h2 class="ap-card-title">Setup Checklist &amp; Alerts</h2>
                    <i class="ti ti-checklist text-primary fs-5" aria-hidden="true"></i>
                </div>

                <?php if (!empty($missingBreakdownNames)): ?>
                    <a class="ap-notice ap-notice--error text-decoration-none" href="<?= htmlspecialchars($feeSetupUrl, ENT_QUOTES, 'UTF-8') ?>">
                        <i class="ti ti-alert-triangle fs-5 flex-shrink-0 mt-1" aria-hidden="true"></i>
                        <div>
                            <p class="ap-notice-title">
                                <?= number_format(count($missingBreakdownNames)) ?> Active Group<?= count($missingBreakdownNames) === 1 ? '' : 's' ?> Without Active Breakdown
                            </p>
                            <p class="ap-notice-sub">
                                <?= htmlspecialchars(implode(', ', array_slice($missingBreakdownNames, 0, 5)), ENT_QUOTES, 'UTF-8') ?><?= count($missingBreakdownNames) > 5 ? ' +' . (count($missingBreakdownNames) - 5) . ' more' : '' ?>
                            </p>
                        </div>
                    </a>
                <?php elseif ($kpis['active_fee_groups'] > 0 && $selectedTerm !== null): ?>
                    <div class="ap-notice ap-notice--success">
                        <i class="ti ti-circle-check fs-5 flex-shrink-0 mt-1" aria-hidden="true"></i>
                        <div>
                            <p class="ap-notice-title">All Active Fee Groups Ready</p>
                            <p class="ap-notice-sub">Every active fee group has an active schedule with breakdown lines for this term.</p>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="ap-notice ap-notice--info">
                        <i class="ti ti-info-circle fs-5 flex-shrink-0 mt-1" aria-hidden="true"></i>
                        <div>
                            <p class="ap-notice-title">Catalogue Setup Pending</p>
                            <p class="ap-notice-sub">Create an academic term and active fee groups in Fee Setup to run readiness checks.</p>
                        </div>
                    </div>
                <?php endif; ?>

                <div>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="ap-label-xs mb-0">Active Program Codes</span>
                        <span class="small fw-semibold"><?= number_format(count($activeProgramCodes)) ?></span>
                    </div>
                    <?php if (empty($activeProgramCodes)): ?>
                        <p class="small text-muted mb-0">No active program codes registered yet.</p>
                    <?php else: ?>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach ($activeProgramCodes as $code): ?>
                                <span class="ap-code-chip"><?= htmlspecialchars((string) $code, ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="pt-3 border-top d-flex flex-column gap-2 small">
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="text-muted">Archived Fee Groups</span>
                        <span class="fw-semibold"><?= number_format($kpis['archived_fee_groups']) ?></span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="text-muted">Online Convenience Fee Rule</span>
                        <a class="fw-semibold text-decoration-none" href="<?= htmlspecialchars($feePolicyUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($feePolicyLabel, ENT_QUOTES, 'UTF-8') ?></a>
                    </div>
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="text-muted">Low-Stock School Items</span>
                        <a class="ap-pill text-decoration-none <?= $kpis['low_stock_count'] > 0 ? 'ap-pill--error' : 'ap-pill--neutral' ?>" href="<?= htmlspecialchars($schoolSalesInventoryUrl, ENT_QUOTES, 'UTF-8') ?>" title="Open School Sales Inventory &amp; Movement Ledger">
                            <?= number_format($kpis['low_stock_count']) ?> alert<?= $kpis['low_stock_count'] === 1 ? '' : 's' ?><?= $kpis['out_of_stock_count'] > 0 ? ' · ' . number_format($kpis['out_of_stock_count']) . ' OOS' : '' ?>
                        </a>
                    </div>
                    <?php if (!empty($lowStockItems)): ?>
                        <div class="pt-2 border-top d-flex flex-column gap-1" aria-label="Low-stock item preview">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="ap-label-xs mb-0">Inventory Alerts Preview</span>
                                <a class="small text-decoration-none fw-semibold d-inline-flex align-items-center gap-1" href="<?= htmlspecialchars($schoolSalesInventoryUrl, ENT_QUOTES, 'UTF-8') ?>"><span>Manage Stock</span><i class="ti ti-arrow-right" aria-hidden="true"></i></a>
                            </div>
                            <?php foreach ($lowStockItems as $ls): ?>
                                <?php $qty = (int) ($ls['available_qty'] ?? 0); $thr = (int) ($ls['low_stock_threshold'] ?? 0); ?>
                                <a class="d-flex justify-content-between align-items-center text-decoration-none text-reset py-1 small" href="<?= htmlspecialchars($schoolSalesInventoryUrl, ENT_QUOTES, 'UTF-8') ?>">
                                    <span class="text-truncate pe-2"><?= htmlspecialchars((string) $ls['item_name'] . ' — ' . (string) $ls['variant_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="ap-pill flex-shrink-0 <?= $qty === 0 ? 'ap-pill--error' : 'ap-pill--info' ?>">
                                        <?= $qty === 0 ? 'Out of stock' : ($qty . ' / ' . $thr) ?>
                                    </span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </section>

            <section class="ap-card ap-card-body d-flex flex-column gap-3" aria-label="Quick Links">
                <h2 class="ap-card-title">Quick Links</h2>
                <div class="d-flex flex-column gap-2">
                    <a class="ap-quick-link" href="<?= htmlspecialchars($feeSetupTermsUrl, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="ap-quick-link-left">
                            <i class="ti ti-calendar-event" aria-hidden="true"></i>
                            <span>1. Academic Terms Lifecycle</span>
                        </span>
                        <i class="ti ti-chevron-right text-muted" aria-hidden="true"></i>
                    </a>
                    <a class="ap-quick-link" href="<?= htmlspecialchars($feeSetupCatalogueUrl, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="ap-quick-link-left">
                            <i class="ti ti-category" aria-hidden="true"></i>
                            <span>2. Fee Catalogue Groups</span>
                        </span>
                        <i class="ti ti-chevron-right text-muted" aria-hidden="true"></i>
                    </a>
                    <a class="ap-quick-link" href="<?= htmlspecialchars($feeSetupUrl, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="ap-quick-link-left">
                            <i class="ti ti-list-details" aria-hidden="true"></i>
                            <span>3. Fee Schedule (Selected Term)</span>
                        </span>
                        <i class="ti ti-chevron-right text-muted" aria-hidden="true"></i>
                    </a>
                    <a class="ap-quick-link" href="<?= htmlspecialchars($schoolSalesCatalogUrl, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="ap-quick-link-left">
                            <i class="ti ti-building-store" aria-hidden="true"></i>
                            <span>School Item Configuration</span>
                        </span>
                        <i class="ti ti-chevron-right text-muted" aria-hidden="true"></i>
                    </a>
                    <a class="ap-quick-link" href="<?= htmlspecialchars($feePolicyUrl, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="ap-quick-link-left">
                            <i class="ti ti-percentage" aria-hidden="true"></i>
                            <span>Payment Fee Policies</span>
                        </span>
                        <i class="ti ti-chevron-right text-muted" aria-hidden="true"></i>
                    </a>
                </div>
            </section>
        </div>
    </div>
</main>
<script src="<?= htmlspecialchars(BASE_URL . '/modules/payment/assets/js/accounting-admin-term-readiness.js?v=1', ENT_QUOTES, 'UTF-8') ?>"></script>
<?php paymentUserGuideDrawer('accounting_admin', 'dashboard'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
