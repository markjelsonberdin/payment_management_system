<?php
declare(strict_types=1);

if (($_GET['format'] ?? '') === 'json' && !defined('SMS_PASSIVE_REQUEST')) {
    define('SMS_PASSIVE_REQUEST', true);
}

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/ServiceSettingsRepository.php';

requireAuth();
requirePaymentPermission('report.admin_dashboard.view');

$tblExists = static function (PDO $db, string $table): bool {
    try {
        $st = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
        $st->execute([$table]);
        return (bool) $st->fetchColumn();
    } catch (Throwable) {
        return false;
    }
};

$terms = [];
$selectedTerm = null;
$readinessRows = [];
$activeProgramCodes = [];
$missingBreakdownNames = [];
$lowStockItems = [];
$feePolicy = 'absorb_by_school';
$loadError = null;

$kpis = [
    'total_terms' => 0,
    'open_terms' => 0,
    'upcoming_terms' => 0,
    'closed_terms' => 0,
    'active_fee_groups' => 0,
    'archived_fee_groups' => 0,
    'missing_active_schedule' => 0,
    'draft_schedules' => 0,
    'low_stock_count' => 0,
];

try {
    $repo = new ServiceSettingsRepository($pdo);
    $feePolicy = $repo->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', 'absorb_by_school');

    if ($tblExists($pdo, 'academic_terms') && $tblExists($pdo, 'academic_years')) {
        $terms = $pdo->query(
            "SELECT t.academic_term_id, t.semester_type, t.term_name, t.status, y.ay_code
             FROM academic_terms t
             INNER JOIN academic_years y ON y.academic_year_id = t.academic_year_id
             WHERE t.status <> 'ARCHIVED'
             ORDER BY FIELD(t.status, 'OPEN', 'UPCOMING', 'CLOSED'), y.ay_code DESC, FIELD(t.semester_type, '1st', '2nd', 'Summer')"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($terms as $t) {
            $kpis['total_terms']++;
            $st = strtoupper((string) ($t['status'] ?? ''));
            if ($st === 'OPEN') {
                $kpis['open_terms']++;
            } elseif ($st === 'UPCOMING') {
                $kpis['upcoming_terms']++;
            } elseif ($st === 'CLOSED') {
                $kpis['closed_terms']++;
            }
        }

        $requestedTermId = filter_input(INPUT_GET, 'term_id', FILTER_VALIDATE_INT);
        if ($requestedTermId && $requestedTermId > 0) {
            foreach ($terms as $t) {
                if ((int) $t['academic_term_id'] === $requestedTermId) {
                    $selectedTerm = $t;
                    break;
                }
            }
        }
        if ($selectedTerm === null && !empty($terms)) {
            $selectedTerm = $terms[0];
        }
    }

    if ($tblExists($pdo, 'fee_catalog_groups')) {
        $groups = $pdo->query(
            "SELECT fee_catalog_group_id, category_code, group_code, group_name, status
             FROM fee_catalog_groups
             ORDER BY FIELD(status, 'Active', 'Archived'), group_name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $versionsByGroup = [];
        $hasVersions = $tblExists($pdo, 'fee_group_versions');
        $hasLines = $tblExists($pdo, 'fee_breakdown_lines');

        if ($selectedTerm !== null && $hasVersions) {
            $termId = (int) $selectedTerm['academic_term_id'];
            $vSql = $hasLines
                ? "SELECT v.fee_catalog_group_id, v.fee_group_version_id, v.status, COUNT(l.fee_breakdown_line_id) AS line_count
                   FROM fee_group_versions v
                   LEFT JOIN fee_breakdown_lines l ON l.fee_group_version_id = v.fee_group_version_id
                   WHERE v.academic_term_id = ? AND v.status IN ('Active', 'Draft')
                   GROUP BY v.fee_group_version_id, v.fee_catalog_group_id, v.status"
                : "SELECT v.fee_catalog_group_id, v.fee_group_version_id, v.status, 0 AS line_count
                   FROM fee_group_versions v
                   WHERE v.academic_term_id = ? AND v.status IN ('Active', 'Draft')";
            $vStmt = $pdo->prepare($vSql);
            $vStmt->execute([$termId]);
            foreach ($vStmt->fetchAll(PDO::FETCH_ASSOC) as $vRow) {
                $gid = (int) $vRow['fee_catalog_group_id'];
                $vStatus = (string) $vRow['status'];
                if ($vStatus === 'Draft') {
                    $kpis['draft_schedules']++;
                }
                if (!isset($versionsByGroup[$gid])) {
                    $versionsByGroup[$gid] = ['active' => null, 'draft' => null];
                }
                if ($vStatus === 'Active') {
                    $versionsByGroup[$gid]['active'] = (int) $vRow['line_count'];
                } elseif ($vStatus === 'Draft') {
                    $versionsByGroup[$gid]['draft'] = (int) $vRow['line_count'];
                }
            }
        }

        foreach ($groups as $g) {
            $gid = (int) $g['fee_catalog_group_id'];
            $catStatus = (string) $g['status'];
            $isActiveCat = ($catStatus === 'Active');

            if ($isActiveCat) {
                $kpis['active_fee_groups']++;
            } else {
                $kpis['archived_fee_groups']++;
            }

            $vInfo = $versionsByGroup[$gid] ?? ['active' => null, 'draft' => null];
            if ($vInfo['active'] !== null) {
                $scheduleStatus = 'Active';
                $breakdowns = (int) $vInfo['active'];
            } elseif ($vInfo['draft'] !== null) {
                $scheduleStatus = 'Draft';
                $breakdowns = (int) $vInfo['draft'];
                if ($isActiveCat && $selectedTerm !== null) {
                    $kpis['missing_active_schedule']++;
                }
            } else {
                $scheduleStatus = 'Missing';
                $breakdowns = 0;
                if ($isActiveCat && $selectedTerm !== null) {
                    $kpis['missing_active_schedule']++;
                }
            }

            if ($isActiveCat && $selectedTerm !== null && ($scheduleStatus !== 'Active' || $breakdowns === 0)) {
                $missingBreakdownNames[] = (string) $g['group_name'];
            }

            $readinessRows[] = [
                'group_id' => $gid,
                'group_name' => (string) $g['group_name'],
                'category_code' => (string) $g['category_code'],
                'catalogue_status' => $catStatus,
                'schedule_status' => $scheduleStatus,
                'active_breakdowns' => $breakdowns,
            ];
        }
    }

    if ($tblExists($pdo, 'fee_program_codes')) {
        $activeProgramCodes = $pdo->query(
            "SELECT program_code FROM fee_program_codes WHERE status = 'Active' ORDER BY program_code ASC LIMIT 24"
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    if ($tblExists($pdo, 'school_sales_inventory') && $tblExists($pdo, 'school_sale_item_variants') && $tblExists($pdo, 'school_sale_items')) {
        $lowStockItems = $pdo->query(
            "SELECT i.item_name, v.variant_name, inv.stock_on_hand, inv.low_stock_threshold
             FROM school_sales_inventory inv
             INNER JOIN school_sale_item_variants v ON v.sale_variant_id = inv.sale_variant_id
             INNER JOIN school_sale_items i ON i.sale_item_id = v.sale_item_id
             WHERE inv.stock_on_hand <= inv.low_stock_threshold
             ORDER BY inv.stock_on_hand ASC
             LIMIT 10"
        )->fetchAll(PDO::FETCH_ASSOC);
        $kpis['low_stock_count'] = count($lowStockItems);
    }
} catch (Throwable $e) {
    error_log('Accounting Admin Term Readiness dashboard error: ' . $e->getMessage());
    $loadError = 'Unable to load some term readiness metrics right now. Please refresh or open Fee Setup directly.';
}

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'ok' => $loadError === null,
        'selected_term' => $selectedTerm,
        'kpis' => $kpis,
        'readiness_rows' => $readinessRows,
        'active_program_codes' => $activeProgramCodes,
        'missing_breakdown_groups' => $missingBreakdownNames,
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

$feeSetupUrl = BASE_URL . '/modules/payment/pages/accounting/' . (paymentFeeSetupTabsEnabled() ? 'fee-setup.php' : 'fee-setup-configuration.php');
$schoolSalesCatalogUrl = BASE_URL . '/modules/payment/pages/accounting_admin/school-sales-catalog.php';
$feePolicyUrl = BASE_URL . '/modules/payment/pages/accounting_admin/payment-fee-policy.php';

$pageTitle = 'Fee Setup & Term Readiness';
$activeModule = 'payment';
$activePage = 'accounting_admin/dashboard';
$extraHeadCss = [
    BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=7',
    BASE_URL . '/modules/payment/assets/css/academic-pillar-dashboards.css?v=3',
];
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Accounting Admin Dashboard', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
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
                <p class="mgr-header__sub">Monitor academic term schedules, fee catalogue readiness, program codes, and school item configuration.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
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
            Showing readiness checks for selected academic term.
        </div>
    </section>

    <!-- 4 KPI Cards (Production MIS Admin top-accent card anatomy) -->
    <section class="row g-3 mb-4" aria-label="Key Readiness Metrics">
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
                <p class="ap-kpi-note">Catalogue active</p>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="ap-card ap-kpi-card <?= $kpis['missing_active_schedule'] > 0 ? 'is-danger' : 'is-success' ?>">
                <div>
                    <div class="ap-kpi-top">
                        <span class="ap-label-xs mb-0">Missing Active Schedule</span>
                        <span class="ap-kpi-icon <?= $kpis['missing_active_schedule'] > 0 ? 'ap-kpi-icon--error' : 'ap-kpi-icon--success' ?>" aria-hidden="true">
                            <i class="ti <?= $kpis['missing_active_schedule'] > 0 ? 'ti-alert-triangle' : 'ti-circle-check' ?>"></i>
                        </span>
                    </div>
                    <div class="ap-kpi-value <?= $kpis['missing_active_schedule'] > 0 ? 'ap-kpi-value--error' : '' ?>">
                        <?= number_format($kpis['missing_active_schedule']) ?>
                    </div>
                </div>
                <p class="ap-kpi-note <?= $kpis['missing_active_schedule'] > 0 ? 'ap-kpi-note--error' : 'ap-kpi-note--success' ?>">
                    <?= $kpis['missing_active_schedule'] > 0 ? 'Action required' : 'All active groups scheduled' ?>
                </p>
            </div>
        </div>

        <div class="col-12 col-sm-6 col-xl-3">
            <div class="ap-card ap-kpi-card is-info">
                <div>
                    <div class="ap-kpi-top">
                        <span class="ap-label-xs mb-0">Draft Schedules</span>
                        <span class="ap-kpi-icon ap-kpi-icon--secondary" aria-hidden="true"><i class="ti ti-file-pencil"></i></span>
                    </div>
                    <div class="ap-kpi-value"><?= number_format($kpis['draft_schedules']) ?></div>
                </div>
                <p class="ap-kpi-note">Pending activation</p>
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
                        <h2 class="ap-card-title">Selected-Term Readiness</h2>
                        <p class="ap-card-subtitle">Fee group schedule and breakdown status for the selected term.</p>
                    </div>
                    <span class="ap-pill ap-pill--neutral"><?= number_format(count($readinessRows)) ?> Group<?= count($readinessRows) === 1 ? '' : 's' ?> Shown</span>
                </div>

                <?php if (empty($readinessRows)): ?>
                    <div class="ap-empty-state">
                        <div class="ap-empty-icon" aria-hidden="true"><i class="ti ti-folder-off"></i></div>
                        <h3 class="ap-card-title">No Fee Groups Configured</h3>
                        <p class="ap-card-subtitle mt-1 mb-3">There are no fee groups or schedules configured in the catalogue yet.</p>
                        <a class="ap-btn-primary ap-btn-sm" href="<?= htmlspecialchars($feeSetupUrl, ENT_QUOTES, 'UTF-8') ?>">
                            <i class="ti ti-plus" aria-hidden="true"></i>
                            <span>Configure Fee Setup</span>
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
                                            <?= htmlspecialchars($row['group_name'], ENT_QUOTES, 'UTF-8') ?>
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
                                    <span class="fw-semibold"><?= htmlspecialchars($row['group_name'], ENT_QUOTES, 'UTF-8') ?></span>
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

        <!-- Right 4 Cols: Catalogue Checks + Quick Links -->
        <div class="col-12 col-xl-4 d-flex flex-column gap-4">
            <section class="ap-card ap-card-body d-flex flex-column gap-3" aria-label="Catalogue Checks">
                <div class="d-flex align-items-center justify-content-between">
                    <h2 class="ap-card-title">Catalogue Checks</h2>
                    <i class="ti ti-checklist text-primary fs-5" aria-hidden="true"></i>
                </div>

                <?php if (!empty($missingBreakdownNames)): ?>
                    <div class="ap-notice ap-notice--error">
                        <i class="ti ti-alert-triangle fs-5 flex-shrink-0 mt-1" aria-hidden="true"></i>
                        <div>
                            <p class="ap-notice-title">
                                <?= number_format(count($missingBreakdownNames)) ?> Active Group<?= count($missingBreakdownNames) === 1 ? '' : 's' ?> Without Active Breakdown
                            </p>
                            <p class="ap-notice-sub">
                                <?= htmlspecialchars(implode(', ', array_slice($missingBreakdownNames, 0, 5)), ENT_QUOTES, 'UTF-8') ?><?= count($missingBreakdownNames) > 5 ? ' +' . (count($missingBreakdownNames) - 5) . ' more' : '' ?>
                            </p>
                        </div>
                    </div>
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
                        <span class="text-muted">Online Fee Policy</span>
                        <span class="fw-semibold"><?= htmlspecialchars($feePolicyLabel, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="text-muted">School Sales Low-Stock</span>
                        <span class="ap-pill <?= $kpis['low_stock_count'] > 0 ? 'ap-pill--error' : 'ap-pill--neutral' ?>">
                            <?= number_format($kpis['low_stock_count']) ?> alert<?= $kpis['low_stock_count'] === 1 ? '' : 's' ?>
                        </span>
                    </div>
                </div>
            </section>

            <section class="ap-card ap-card-body d-flex flex-column gap-3" aria-label="Quick Links">
                <h2 class="ap-card-title">Quick Links</h2>
                <div class="d-flex flex-column gap-2">
                    <a class="ap-quick-link" href="<?= htmlspecialchars($feeSetupUrl, ENT_QUOTES, 'UTF-8') ?>">
                        <span class="ap-quick-link-left">
                            <i class="ti ti-calendar-event" aria-hidden="true"></i>
                            <span>Fee Schedule / Academic Terms</span>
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
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
