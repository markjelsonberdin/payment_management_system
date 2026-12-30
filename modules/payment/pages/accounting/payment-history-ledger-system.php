<?php
/**
 * SMS 2 - Payment History & Ledger System
 * Presentation layer only — does not change payment processing.
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php';
require_once __DIR__ . '/../../../../includes/audit.php';
if (!defined('PAYMENT_DB_SAFE_FAILURE')) define('PAYMENT_DB_SAFE_FAILURE', true);
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentMoney.php';
require_once __DIR__ . '/../../includes/PaymentHistoryService.php';
require_once __DIR__ . '/../../includes/SimpleXlsxWriter.php';

requireAuth();
$cashierHistoryMode = !empty($cashierHistoryMode);
requirePaymentPermission($cashierHistoryMode ? 'payment.walkin_history' : 'ledger.view');
if ($cashierHistoryMode && (int) getCurrentUserId() <= 0) {
    http_response_code(403);
    exit('Cashier account required.');
}
define('PAYMENT_HISTORY_PAGE', $cashierHistoryMode ? 'walk-in-transaction-history.php' : 'payment-history-ledger-system.php');

function paymentHistoryIsOnline(array $pay): bool
{
    $channel = strtolower((string) ($pay['payment_channel'] ?? $pay['payment_method'] ?? ''));
    return in_array($channel, ['gcash', 'maya', 'card', 'qrph', 'paymongo', 'visa', 'mastercard'], true);
}

function paymentHistoryDecimal(mixed $value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }
    return PaymentMoney::signedCentavosToDecimalString(PaymentMoney::signedCentavosFromDecimal($value));
}

function paymentHistoryAmounts(array $pay): array
{
    $applied = paymentHistoryDecimal($pay['applied_amount'] ?? null);
    $isOnline = paymentHistoryIsOnline($pay);
    $fee = $isOnline ? paymentHistoryDecimal($pay['processing_fee'] ?? null) : null;
    $total = $isOnline && ($pay['payment_status'] ?? '') === 'Verified'
        ? paymentHistoryDecimal($pay['checkout_total'] ?? null)
        : null;
    return [$applied, $fee, $total];
}

function paymentHistoryMoney(mixed $amount): string
{
    if ($amount === null || $amount === '') {
        return '—';
    }
    return PaymentMoney::formatPeso($amount, true);
}

function paymentHistoryStatusClass(string $status): string
{
    return match ($status) {
        'Verified' => 'bg-success',
        'Pending' => 'bg-warning',
        'Rejected' => 'bg-danger',
        'Failed', 'Cancelled', 'Expired' => 'bg-secondary',
        default => 'bg-secondary',
    };
}

function paymentHistoryStatusBadge(string $status): string
{
    return match ($status) {
        'Verified' => '<span class="badge rounded-pill bg-success-subtle text-success border border-success-subtle px-3 py-1 fw-semibold"><i class="ti ti-circle-check me-1"></i>Verified</span>',
        'Pending' => '<span class="badge rounded-pill bg-warning-subtle text-warning border border-warning-subtle px-3 py-1 fw-semibold"><i class="ti ti-clock me-1"></i>Pending</span>',
        'Rejected' => '<span class="badge rounded-pill bg-danger-subtle text-danger border border-danger-subtle px-3 py-1 fw-semibold"><i class="ti ti-circle-x me-1"></i>Rejected</span>',
        'Failed' => '<span class="badge rounded-pill bg-secondary-subtle text-secondary border border-secondary-subtle px-3 py-1 fw-semibold"><i class="ti ti-alert-circle me-1"></i>Failed</span>',
        'Cancelled' => '<span class="badge rounded-pill bg-secondary-subtle text-secondary border border-secondary-subtle px-3 py-1 fw-semibold"><i class="ti ti-ban me-1"></i>Cancelled</span>',
        'Expired' => '<span class="badge rounded-pill bg-secondary-subtle text-secondary border border-secondary-subtle px-3 py-1 fw-semibold"><i class="ti ti-clock-off me-1"></i>Expired</span>',
        default => '<span class="badge rounded-pill bg-secondary-subtle text-secondary border border-secondary-subtle px-3 py-1 fw-semibold">' . htmlspecialchars($status) . '</span>',
    };
}

function paymentHistoryQueryUrl(array $base, array $overrides = []): string
{
    $query = array_merge($base, $overrides);
    foreach ($query as $key => $value) {
        if ($value === '' || $value === null) {
            unset($query[$key]);
        }
    }
    $qs = http_build_query($query);
    return PAYMENT_HISTORY_PAGE . ($qs !== '' ? '?' . $qs : '');
}

$perPage = 8;
$currentPage = max(1, (int) ($_GET['page'] ?? 1));
$sort = (string) ($_GET['sort'] ?? 'date');
$dir = strtoupper((string) ($_GET['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
$allowedSort = ['date', 'amount', 'status', 'channel', 'reference', 'student', 'total'];
if (!in_array($sort, $allowedSort, true)) {
    $sort = 'date';
}

$filters = [
    'search' => trim((string) ($_GET['search'] ?? '')),
    'status' => (string) ($_GET['status'] ?? ''),
    'channel' => (string) ($_GET['channel'] ?? ''),
    'date_range' => (string) ($_GET['date_range'] ?? ''),
    'processed_by' => (string) ($_GET['processed_by'] ?? ''),
    'category_id' => (string) ($_GET['category_id'] ?? ''),
];
smsLogStudentRecordView($filters['search'], 'Payment history search');

$paymentList = [];
$allocationsByPayment = [];
$ledgerByBilling = [];
$totalCollections = 0;
$totalTransactions = 0;
$pendingTransactions = 0;
$todayCollections = '0.00';
$totalRows = 0;
$totalPages = 1;
$offset = 0;
$dataLoaded = false;
$detailError = false;
$historyService = null;

try {
    $historyService = new PaymentHistoryService($pdo, $cashierHistoryMode ? (int) getCurrentUserId() : null);
    $filters = $historyService->normalizeFilters($filters);

    $summary = $historyService->getPaymentSummary($filters);
    $totalCollections = paymentHistoryDecimal($summary['total_collections'] ?? '0.00') ?? '0.00';
    $totalTransactions = (int) ($summary['total_transactions'] ?? 0);
    $pendingTransactions = (int) ($summary['pending_transactions'] ?? 0);
    $todayCollections = paymentHistoryDecimal($summary['today_collections'] ?? '0.00') ?? '0.00';

    $totalRows = $historyService->getTotalPaymentsCount($filters);
    $totalPages = max(1, (int) ceil($totalRows / $perPage));
    if ($currentPage > $totalPages) {
        $currentPage = $totalPages;
    }
    $offset = ($currentPage - 1) * $perPage;

    $paymentList = $historyService->getPaginatedPayments($filters, $sort, $dir, $perPage, $offset);
    $dataLoaded = true;
} catch (Throwable $e) {
    error_log('Payment history page: ' . $e->getMessage());
    $dbError = 'Unable to load payment history. Please try again.';
    $totalCollections = '0.00';
    $todayCollections = '0.00';
    $totalTransactions = $pendingTransactions = 0;
    $totalRows = 0;
    $paymentList = [];
}

if ($dataLoaded && $paymentList) {
    try {
        $paymentIds = array_column($paymentList, 'payment_id');
        $billingIds = array_column($paymentList, 'billing_id');
        $allocationsByPayment = $historyService->getAllocationsByPaymentIds($paymentIds);
        $ledgerByBilling = $historyService->getLedgerSummariesByBillingIds($billingIds);
    } catch (Throwable $e) {
        error_log('Payment ledger detail: ' . $e->getMessage());
        $detailError = true;
        $allocationsByPayment = [];
        $ledgerByBilling = [];
    }
}

$queryBase = array_filter([
    'search' => $filters['search'] ?? '',
    'status' => $filters['status'] ?? '',
    'channel' => $filters['channel'] ?? '',
    'date_range' => $filters['date_range'] ?? '',
    'processed_by' => $filters['processed_by'] ?? '',
    'category_id' => $filters['category_id'] ?? '',
    'sort' => $sort,
    'dir' => $dir,
], static function ($value) {
    return $value !== '' && $value !== null;
});
$activeFilterLabels = [];
if (($filters['search'] ?? '') !== '') $activeFilterLabels[] = 'Search: ' . $filters['search'];
if (($filters['date_range'] ?? '') !== '') $activeFilterLabels[] = 'Date: ' . ucfirst($filters['date_range']);
if (($filters['channel'] ?? '') !== '') $activeFilterLabels[] = 'Channel: ' . $filters['channel'];
if (($filters['status'] ?? '') !== '') $activeFilterLabels[] = 'Status: ' . $filters['status'];

$exportQuery = http_build_query(array_merge($queryBase, ['sort' => $sort, 'dir' => $dir]));
$canExportHistory = $cashierHistoryMode || paymentEffectivePermission(getCurrentUserRoleKey(), 'ledger.export');
$exportUrl = BASE_URL . '/modules/payment/api/' . ($cashierHistoryMode ? 'export-cashier-history.php' : 'export-history.php') . ($exportQuery !== '' ? '?' . $exportQuery : '');
$exportPdfUrl = BASE_URL . '/modules/payment/api/' . ($cashierHistoryMode ? 'export-cashier-history-pdf.php' : 'export-collection-pdf.php') . ($exportQuery !== '' ? '?' . $exportQuery : '');

$pageTitle    = $cashierHistoryMode ? 'My Walk-in Transactions' : 'Payment History & Ledger';
$activeModule = 'payment';
$activePage   = $cashierHistoryMode ? 'cashier/walk-in-transaction-history' : 'accounting/payment-history-ledger-system';
$breadcrumbs  = [
    ['label' => 'Accounting Portal', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => $pageTitle, 'url' => null],
];

require_once __DIR__ . '/../../../../includes/breadcrumbs.php';
require_once ROOT_PATH . '/modules/payment/includes/payment-ui-assets.php';
paymentUiUseSharedCss(['css/accounting/payment-history.css?v=8', 'css/accounting-admin-dashboard.css?v=9'], true);
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
$phGuidePortal = $cashierHistoryMode
    ? 'cashier'
    : (paymentUserGuideResolvePortalKey('accounting_officer') === 'accounting_manager' ? 'accounting_manager' : 'accounting_officer');
$phGuidePage = $cashierHistoryMode ? 'walkin_history' : 'payment_history';
require_once __DIR__ . '/../../../../includes/layout-start.php';

$fromRow = $totalRows === 0 ? 0 : $offset + 1;
$toRow = min($offset + count($paymentList), $totalRows);
?>

<?php renderBreadcrumbs($breadcrumbs); ?>

<div class="container-fluid py-4 ph-ledger payment-page pms-ui accounting-dashboard">
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-receipt" aria-hidden="true"></i></span>
            <div>
                <h1><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></h1>
                <p class="mgr-header__sub"><?= $cashierHistoryMode ? 'Review walk-in transactions processed by your account.' : 'Search official payment records, verify receipts, and inspect student fee allocations.' ?></p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <?php paymentUserGuideButton($phGuidePortal, $phGuidePage); ?>
            <?php if ($canExportHistory && $dataLoaded): ?>
                <div class="text-end">
                    <div class="d-flex flex-wrap justify-content-end gap-2">
                        <a href="<?= htmlspecialchars($exportPdfUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-danger btn-sm fw-semibold d-inline-flex align-items-center gap-1" id="btnExportHistoryPdf">
                            <i class="ti ti-file-type-pdf" aria-hidden="true"></i>
                            <span>Export PDF</span>
                        </a>
                        <?php if ($totalRows + 12 <= \SimpleXlsxWriter::MAX_WORKSHEET_ROWS): ?>
                            <a href="<?= htmlspecialchars($exportUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-primary btn-sm fw-semibold d-inline-flex align-items-center gap-1" id="btnExportHistory">
                                <i class="ti ti-file-spreadsheet" aria-hidden="true"></i>
                                <span><?= $totalRows > 10000 ? 'Export all ' . number_format($totalRows) : 'Export Excel (XLSX)' ?></span>
                            </a>
                        <?php else: ?>
                            <button type="button" class="btn btn-outline-secondary btn-sm fw-semibold" id="btnExportHistory" disabled aria-describedby="exportScopeNote"><i class="ti ti-file-spreadsheet me-1" aria-hidden="true"></i>Too many rows for one sheet</button>
                        <?php endif; ?>
                    </div>
                    <div class="small text-muted mt-1 mgr-tabular" id="exportScopeNote" role="status"><?= number_format($totalRows) ?> matching records</div>
                </div>
            <?php endif; ?>
        </div>
    </header>

    <?php if (isset($dbError)): ?>
        <section class="pms-panel mb-4" role="status">
            <div class="payment-empty-state">
                <i class="ti ti-alert-triangle" aria-hidden="true"></i>
                <h2 class="h6 fw-bold mb-1">Unable to Load Payment History</h2>
                <p class="small text-muted mb-3"><?= htmlspecialchars($dbError, ENT_QUOTES, 'UTF-8') ?></p>
                <a class="btn btn-sm btn-outline-primary" href="<?= htmlspecialchars(paymentHistoryQueryUrl($queryBase, ['page' => $currentPage]), ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-refresh" aria-hidden="true"></i><span>Retry</span></a>
            </div>
        </section>
        <script>window.addEventListener('DOMContentLoaded', () => { if (window.smsPopup && typeof window.smsPopup.notify === 'function') window.smsPopup.notify({ type: 'error', title: 'Payment History Unavailable', message: <?= json_encode($dbError, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> }); });</script>
    <?php endif; ?>

    <div class="row g-3 mb-4">
        <div class="col-md-6 col-xl-3">
            <div class="card payment-stat-card is-success h-100">
                <div class="card-body">
                    <p class="payment-stat-card-label">Verified Collections</p>
                    <h3 class="fw-bolder mb-0 text-success"><?= $dataLoaded ? paymentHistoryMoney($totalCollections) : 'Unavailable' ?></h3>
                    <small class="text-muted">Applied allocations · active filters</small>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card payment-stat-card h-100">
                <div class="card-body">
                    <p class="payment-stat-card-label">Total Transactions</p>
                    <h3 class="fw-bolder mb-0"><?= $dataLoaded ? number_format($totalTransactions) : 'Unavailable' ?></h3>
                    <small class="text-muted">Matching payment records</small>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card payment-stat-card is-warning h-100">
                <div class="card-body">
                    <p class="payment-stat-card-label">Pending Transactions</p>
                    <h3 class="fw-bolder mb-0 text-warning"><?= $dataLoaded ? number_format($pendingTransactions) : 'Unavailable' ?></h3>
                    <small class="text-muted">Awaiting verification · excluded from collections</small>
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-3">
            <div class="card payment-stat-card is-info h-100">
                <div class="card-body">
                    <p class="payment-stat-card-label">Today's Verified Collections (PHT)</p>
                    <h3 class="fw-bolder mb-0 text-info"><?= $dataLoaded ? paymentHistoryMoney($todayCollections) : 'Unavailable' ?></h3>
                    <small class="text-muted">Today, within active filters</small>
                </div>
            </div>
        </div>
    </div>

    <form method="get" action="<?= htmlspecialchars(PAYMENT_HISTORY_PAGE) ?>" class="card border-0 shadow-sm rounded-4 mb-4 payment-table-toolbar" id="historyFilterForm">
        <div class="card-body p-3">
            <div class="row g-2 align-items-end">
                <div class="col-lg-3">
                    <label for="historySearch" class="form-label small fw-bold text-muted mb-1">Search student, OR, or reference</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="ti ti-search text-muted" aria-hidden="true"></i></span>
                        <input type="text" id="historySearch" name="search" value="<?= htmlspecialchars($filters['search'] ?? '', ENT_QUOTES, 'UTF-8') ?>" class="form-control" placeholder="Name, student no., OR or reference" autocomplete="off">
                    </div>
                </div>
                <div class="col-sm-6 col-lg-2">
                        <label for="historyDateRange" class="form-label small fw-bold text-muted mb-1">Date Range (PHT)</label>
                        <select id="historyDateRange" name="date_range" class="form-select">
                        <option value="">All dates</option>
                        <option value="today" <?= ($filters['date_range'] ?? '') === 'today' ? 'selected' : '' ?>>Today</option>
                        <option value="week" <?= ($filters['date_range'] ?? '') === 'week' ? 'selected' : '' ?>>This Week</option>
                        <option value="month" <?= ($filters['date_range'] ?? '') === 'month' ? 'selected' : '' ?>>This Month</option>
                        <option value="year" <?= ($filters['date_range'] ?? '') === 'year' ? 'selected' : '' ?>>This Year</option>
                    </select>
                </div>
                <div class="col-sm-6 col-lg-2">
                        <label for="historyChannel" class="form-label small fw-bold text-muted mb-1">Payment Channel</label>
                        <select id="historyChannel" name="channel" class="form-select">
                        <option value="">All channels</option>
                        <?php foreach (PaymentHistoryService::CHANNELS as $channel): ?>
                            <option value="<?= htmlspecialchars($channel) ?>" <?= ($filters['channel'] ?? '') === $channel ? 'selected' : '' ?>><?= htmlspecialchars($channel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-6 col-lg-2">
                        <label for="historyStatus" class="form-label small fw-bold text-muted mb-1">Transaction Status</label>
                        <select id="historyStatus" name="status" class="form-select">
                        <option value="">All statuses</option>
                        <?php foreach (PaymentHistoryService::STATUSES as $status): ?>
                            <option value="<?= htmlspecialchars($status) ?>" <?= ($filters['status'] ?? '') === $status ? 'selected' : '' ?>><?= htmlspecialchars($status) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-6 col-lg-3 d-flex gap-2">
                    <input type="hidden" name="sort" value="<?= htmlspecialchars($sort, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="dir" value="<?= htmlspecialchars($dir, ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" class="btn btn-primary fw-bold flex-grow-1"><i class="ti ti-filter" aria-hidden="true"></i><span>Apply Filters</span></button>
                    <a href="<?= htmlspecialchars(PAYMENT_HISTORY_PAGE, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline-secondary"><i class="ti ti-rotate-2" aria-hidden="true"></i><span>Clear Filters</span></a>
                </div>
            </div>
        </div>
    </form>

    <?php if ($activeFilterLabels): ?><div class="ph-active-filters mb-3" aria-label="Active filters"><span class="small fw-semibold text-muted">Active filters:</span><?php foreach ($activeFilterLabels as $activeFilter): ?><span class="mgr-status-pill is-neutral"><?= htmlspecialchars($activeFilter, ENT_QUOTES, 'UTF-8') ?></span><?php endforeach; ?><a class="small" href="<?= htmlspecialchars(PAYMENT_HISTORY_PAGE, ENT_QUOTES, 'UTF-8') ?>">Clear all</a></div><?php endif; ?>
    <div id="historyLoadingState" class="small text-muted mb-2 d-none" role="status" aria-live="polite"></div>

    <div class="row g-3 align-items-start ph-history-layout">
    <div class="col-12 ph-history-main">
    <div class="card shadow-sm border-0 rounded-4 overflow-hidden payment-operational-table" id="historyTableCard" aria-busy="false">
        <div class="d-none" aria-hidden="true">
            <div class="text-center">
                <div class="spinner-border text-primary mb-2" role="status"></div>
                <div class="fw-bold text-secondary">Loading transactions…</div>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive mgr-desktop-table">
                <table class="table table-hover table-sm align-middle mb-0 text-nowrap" id="historyTable">
                    <caption class="visually-hidden">Payment transactions matching the active filters</caption>
                    <thead class="text-uppercase text-secondary">
                        <tr>
                            <?php
                            $headersBeforeFee = [
                                'reference' => ['OR / Ref No.', ''],
                                'student'   => ['Student Details', ''],
                                'channel'   => ['Payment Channel', ''],
                                'amount'    => ['Applied Allocation Amount', 'text-end'],
                            ];
                            $headersAfterFee = [
                                'total'  => ['Checkout Total', 'text-end'],
                                'status' => ['Status', 'text-center'],
                                'date'   => ['Reporting Date', ''],
                            ];
                            ?>
                            <?php foreach ($headersBeforeFee as $key => [$label, $extraClass]): ?>
                                <?php
                                $nextDir = ($sort === $key && $dir === 'ASC') ? 'DESC' : 'ASC';
                                $icon = 'ti-arrows-sort';
                                if ($sort === $key) {
                                    $icon = $dir === 'ASC' ? 'ti-sort-ascending' : 'ti-sort-descending';
                                }
                                $thClass = trim($extraClass . ($key === 'reference' ? ' ps-4 py-2' : ' py-2'));
                                ?>
                                <th class="<?= htmlspecialchars($thClass, ENT_QUOTES, 'UTF-8') ?>" aria-sort="<?= $sort === $key ? ($dir === 'ASC' ? 'ascending' : 'descending') : 'none' ?>">
                                    <a class="text-secondary text-decoration-none" href="<?= htmlspecialchars(paymentHistoryQueryUrl($queryBase, ['sort' => $key, 'dir' => $nextDir, 'page' => 1]), ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($label) ?> <i class="ti <?= $icon ?> ms-1" aria-hidden="true"></i>
                                    </a>
                                </th>
                            <?php endforeach; ?>
                            <th class="py-2 text-end">Processing Fee</th>
                            <?php foreach ($headersAfterFee as $key => [$label, $extraClass]): ?>
                                <?php if ($key === 'total'): ?>
                                    <th class="<?= htmlspecialchars(trim($extraClass . ' py-2'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></th>
                                    <?php continue; ?>
                                <?php endif; ?>
                                <?php
                                $nextDir = ($sort === $key && $dir === 'ASC') ? 'DESC' : 'ASC';
                                $icon = 'ti-arrows-sort';
                                if ($sort === $key) {
                                    $icon = $dir === 'ASC' ? 'ti-sort-ascending' : 'ti-sort-descending';
                                }
                                $thClass = trim($extraClass . ' py-2');
                                ?>
                                <th class="<?= htmlspecialchars($thClass, ENT_QUOTES, 'UTF-8') ?>" aria-sort="<?= $sort === $key ? ($dir === 'ASC' ? 'ascending' : 'descending') : 'none' ?>">
                                    <a class="text-secondary text-decoration-none" href="<?= htmlspecialchars(paymentHistoryQueryUrl($queryBase, ['sort' => $key, 'dir' => $nextDir, 'page' => 1]), ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($label) ?> <i class="ti <?= $icon ?> ms-1" aria-hidden="true"></i>
                                    </a>
                                </th>
                            <?php endforeach; ?>
                            <th class="text-end pe-4 py-2">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="border-top-0">
                        <?php $mobileHistoryCards = []; ?>
                        <?php if (isset($dbError)): ?>
                            <tr><td colspan="9" class="text-center py-5 text-danger">Unable to load matching transactions. Use Retry above.</td></tr>
                        <?php elseif (count($paymentList) > 0): ?>
                            <?php foreach ($paymentList as $pay): ?>
                                <?php
                                [$amtApplied, $procFee, $chkTotal] = paymentHistoryAmounts($pay);
                                $statusBadge = paymentHistoryStatusBadge((string) $pay['payment_status']);
                                $statusClass = paymentHistoryStatusClass((string) $pay['payment_status']);
                                // Show allocations only when the payment satisfies the same
                                // official predicate used by the collection and ledger totals.
                                $storedAllocations = $allocationsByPayment[(int) $pay['payment_id']] ?? [];
                                $allocationReviewCount = !$cashierHistoryMode && $amtApplied === null ? count($storedAllocations) : 0;
                                $alloc = $amtApplied === null ? [] : $storedAllocations;
                                $receiptLabel = (string) (($pay['receipt_number'] ?? '') ?: (($pay['reference_number'] ?? '') ?: 'N/A'));
                                $secondaryReference = !empty($pay['reference_number']) && $pay['reference_number'] !== $pay['receipt_number']
                                    ? (string) $pay['reference_number']
                                    : '';
                                $ledger = $ledgerByBilling[(int) ($pay['billing_id'] ?? 0)] ?? [
                                    'assessed_amount' => null,
                                    'discount_amount' => null,
                                    'opening_balance' => null,
                                    'payments_total' => null,
                                    'closing_balance' => null,
                                    'is_cashier_scoped' => $cashierHistoryMode,
                                    'available' => false,
                                ];
                                $modalPayload = [
                                    'payment_id' => (int) $pay['payment_id'],
                                    'reference_number' => $pay['reference_number'] ?? 'N/A',
                                    'receipt_number' => $pay['receipt_number'] ?? '',
                                    'full_name' => $pay['full_name'] ?? '',
                                    'student_number' => $pay['student_number'] ?? '',
                                    'course' => $pay['course'] ?? '',
                                    'payment_channel' => $pay['payment_channel'] ?? $pay['payment_method'] ?? '',
                                    'transaction_type' => $pay['transaction_type'] ?? '',
                                    'payment_status' => $pay['payment_status'] ?? '',
                                    'status_class' => $statusClass,
                                    'amount' => $amtApplied,
                                    'header_amount' => paymentHistoryDecimal($pay['amount'] ?? '0.00'),
                                    'gateway_environment' => $pay['gateway_environment'] ?? 'Unknown',
                                    'processing_fee' => $procFee,
                                    'checkout_total' => $chkTotal,
                                    'cash_received' => ($pay['payment_status'] ?? '') === 'Verified' ? paymentHistoryDecimal($pay['cash_received'] ?? null) : null,
                                    'change_amount' => ($pay['payment_status'] ?? '') === 'Verified' ? paymentHistoryDecimal($pay['change_amount'] ?? null) : null,
                                    'payment_date' => $pay['payment_date'] ?? '',
                                    'created_at' => $pay['created_at'] ?? '',
                                    'recorded_at' => $pay['recorded_at'] ?? null,
                                    'verified_at' => $pay['verified_at'] ?? '',
                                    'verified_by' => $pay['verified_by'] ?? '',
                                    'remarks' => $pay['remarks'] ?? '',
                                    'billing_type' => $pay['billing_type'] ?? '',
                                    'academic_year' => $pay['academic_year'] ?? '',
                                    'semester' => $pay['semester'] ?? '',
                                    'allocations' => $alloc,
                                    'allocation_review_count' => $allocationReviewCount,
                                    'ledger' => $ledger,
                                    'detail_error' => $detailError,
                                    'receipt_url' => $cashierHistoryMode && ($pay['transaction_type'] ?? '') === 'Walk-in' && strtolower((string) ($pay['payment_channel'] ?? '')) === 'cash' && ($pay['payment_status'] ?? '') === 'Verified'
                                        ? BASE_URL . '/modules/payment/pages/cashier/print-receipt.php?payment_id=' . (int) $pay['payment_id']
                                        : null,
                                ];
                                ?>
                                <tr>
                                    <td class="ps-4" title="<?= htmlspecialchars($receiptLabel . ($secondaryReference !== '' ? ' · Ref: ' . $secondaryReference : ''), ENT_QUOTES, 'UTF-8') ?>">
                                        <span class="fw-bold text-primary">#<?= htmlspecialchars($receiptLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php if ($secondaryReference !== ''): ?><small class="payment-table-secondary d-block">Ref: <?= htmlspecialchars($secondaryReference, ENT_QUOTES, 'UTF-8') ?></small><?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="payment-table-primary"><?= htmlspecialchars((string) $pay['full_name'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <small class="payment-table-secondary"><?= htmlspecialchars((string) $pay['student_number'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars((string) ($pay['course'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)</small>
                                    </td>
                                    <td>
                                        <span class="pms-pill"><?= htmlspecialchars((string) ($pay['payment_channel'] ?? $pay['payment_method']), ENT_QUOTES, 'UTF-8') ?></span>
                                    </td>
                                    <td class="payment-table-money"><?= $amtApplied !== null ? paymentHistoryMoney($amtApplied) : (PaymentMoney::signedCentavosFromDecimal($pay['allocated_amount'] ?? '0.00') > 0 ? '<span class="text-muted" title="Applied to the student balance, but outside official collections">Not counted</span>' : '<span class="text-muted" title="Not posted to the student balance">Not posted</span>') ?></td>
                                    <td class="payment-table-money text-muted" title="<?= $procFee === null ? 'Not recorded or not applicable' : 'Processing fee recorded for this payment' ?>"><?= paymentHistoryMoney($procFee) ?></td>
                                    <td class="payment-table-money text-primary" title="<?= $chkTotal === null ? 'No checkout total is recorded for this payment' : 'Recorded payer checkout amount' ?>"><?= paymentHistoryMoney($chkTotal) ?></td>
                                    <td class="text-center">
                                        <?= $statusBadge ?>
                                    </td>
                                    <td>
                                        <div class="fw-medium"><?= !empty($pay['recorded_at']) ? htmlspecialchars(date('M d, Y', strtotime($pay['recorded_at'])), ENT_QUOTES, 'UTF-8') : '—' ?></div>
                                        <small class="text-muted"><?= !empty($pay['recorded_at']) ? date('h:i A', strtotime($pay['recorded_at'])) : '' ?></small>
                                    </td>
                                    <td class="text-end pe-4"><div class="payment-table-actions">
                                        <?php if ($cashierHistoryMode && ($pay['transaction_type'] ?? '') === 'Walk-in' && strtolower((string) ($pay['payment_channel'] ?? '')) === 'cash' && ($pay['payment_status'] ?? '') === 'Verified'): ?>
                                            <a class="btn btn-sm btn-outline-success text-nowrap" target="_blank" rel="noopener noreferrer" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/cashier/print-receipt.php?payment_id=' . (int) $pay['payment_id']) ?>"><i class="ti ti-printer me-1" aria-hidden="true"></i>Receipt</a>
                                        <?php endif; ?>
                                        <button type="button"
                                            class="btn btn-sm btn-outline-primary js-view-ledger text-nowrap"
                                            aria-label="View payment details for <?= htmlspecialchars((string) ($pay['full_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>, reference <?= htmlspecialchars((string) ($pay['reference_number'] ?? 'unavailable'), ENT_QUOTES, 'UTF-8') ?>"
                                            aria-controls="ledgerDetailPanel" aria-expanded="false"
                                            data-ledger="<?= htmlspecialchars(json_encode($modalPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="ti ti-eye me-1" aria-hidden="true"></i> Inspect
                                        </button></div>
                                    </td>
                                </tr>
                                <?php $mobileHistoryCards[] = [
                                    'receipt' => $receiptLabel,
                                    'name' => (string) ($pay['full_name'] ?? ''),
                                    'snum' => (string) ($pay['student_number'] ?? ''),
                                    'channel' => (string) ($pay['payment_channel'] ?? $pay['payment_method'] ?? ''),
                                    'amount' => $amtApplied !== null ? paymentHistoryMoney($amtApplied) : 'Not posted',
                                    'badge' => $statusBadge,
                                    'date' => !empty($pay['recorded_at']) ? date('M d, Y · h:i A', strtotime($pay['recorded_at'])) : '—',
                                    'payload' => json_encode($modalPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT),
                                    'receipt_url' => $modalPayload['receipt_url'],
                                ]; ?>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="9" class="text-center py-5 text-muted">
                                    <div class="py-4">
                                        <i class="ti ti-receipt fs-1 mb-3 text-secondary opacity-50" aria-hidden="true"></i>
                                        <h5 class="fw-bold">No payment history found</h5>
                                        <p class="text-muted mb-3">Try adjusting your search term, payment channel, status, or date range.</p>
                                        <?php if (!empty($filters['search']) || !empty($filters['status']) || !empty($filters['channel']) || !empty($filters['date_range'])): ?>
                                            <a href="<?= htmlspecialchars(PAYMENT_HISTORY_PAGE, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-sm btn-outline-primary fw-semibold">
                                                <i class="ti ti-arrow-back-up me-1"></i> Clear all filters
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="mgr-mobile-cards" aria-label="Payment history mobile list">
                <?php if ($mobileHistoryCards === []): ?>
                    <div class="p-4 text-center text-muted small">No payment history found.</div>
                <?php else: ?>
                    <?php foreach ($mobileHistoryCards as $hc): ?>
                        <div class="mgr-mobile-card">
                            <div class="mgr-mobile-card__row">
                                <strong class="text-primary mgr-tabular">#<?= htmlspecialchars($hc['receipt'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <?= $hc['badge'] ?>
                            </div>
                            <div class="fw-semibold mt-1"><?= htmlspecialchars($hc['name'], ENT_QUOTES, 'UTF-8') ?> <small class="text-muted mgr-tabular">(<?= htmlspecialchars($hc['snum'], ENT_QUOTES, 'UTF-8') ?>)</small></div>
                            <div class="mgr-mobile-card__meta"><?= htmlspecialchars($hc['channel'], ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($hc['date'], ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="mgr-mobile-card__row mt-2">
                                <strong class="mgr-tabular"><?= htmlspecialchars($hc['amount'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <div class="d-flex gap-1">
                                    <?php if (!empty($hc['receipt_url'])): ?>
                                        <a class="btn btn-sm btn-outline-success" target="_blank" rel="noopener noreferrer" href="<?= htmlspecialchars($hc['receipt_url'], ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-printer" aria-hidden="true"></i></a>
                                    <?php endif; ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary js-view-ledger" aria-controls="ledgerDetailPanel" aria-expanded="false" data-ledger="<?= htmlspecialchars($hc['payload'], ENT_QUOTES, 'UTF-8') ?>"><i class="ti ti-eye me-1" aria-hidden="true"></i>Inspect</button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
            <div class="card-footer border-top py-3 px-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div class="text-muted small">
                    Showing <span class="fw-bold"><?= number_format($fromRow) ?></span>–<span class="fw-bold"><?= number_format($toRow) ?></span> of <span class="fw-bold"><?= number_format($totalRows) ?></span> entries
                </div>
                <?php if ($totalPages > 1): ?>
                <nav class="payment-pagination" aria-label="Payment history pages">
                    <ul class="pagination pagination-sm mb-0">
                        <?php if ($currentPage > 1): ?>
                            <li class="page-item"><a class="page-link" href="<?= htmlspecialchars(paymentHistoryQueryUrl($queryBase, ['page' => $currentPage - 1])) ?>" aria-label="Previous page">‹</a></li>
                        <?php else: ?>
                            <li class="page-item disabled"><span class="page-link" aria-disabled="true"><span aria-hidden="true">‹</span><span class="visually-hidden">Previous page</span></span></li>
                        <?php endif; ?>
                        <?php
                        $windowStart = max(1, $currentPage - 2);
                        $windowEnd = min($totalPages, $currentPage + 2);
                        if ($windowStart > 1):
                        ?>
                            <li class="page-item"><a class="page-link" href="<?= htmlspecialchars(paymentHistoryQueryUrl($queryBase, ['page' => 1])) ?>">1</a></li>
                            <?php if ($windowStart > 2): ?><li class="page-item disabled" aria-hidden="true"><span class="page-link">…</span></li><?php endif; ?>
                        <?php endif; ?>
                        <?php for ($i = $windowStart; $i <= $windowEnd; $i++): ?>
                            <li class="page-item <?= $i === $currentPage ? 'active' : '' ?>">
                                <a class="page-link" href="<?= htmlspecialchars(paymentHistoryQueryUrl($queryBase, ['page' => $i])) ?>" <?= $i === $currentPage ? 'aria-current="page"' : '' ?>><?= $i ?></a>
                            </li>
                        <?php endfor; ?>
                        <?php if ($windowEnd < $totalPages): ?>
                            <?php if ($windowEnd < $totalPages - 1): ?><li class="page-item disabled" aria-hidden="true"><span class="page-link">…</span></li><?php endif; ?>
                            <li class="page-item"><a class="page-link" href="<?= htmlspecialchars(paymentHistoryQueryUrl($queryBase, ['page' => $totalPages])) ?>"><?= $totalPages ?></a></li>
                        <?php endif; ?>
                        <?php if ($currentPage < $totalPages): ?>
                            <li class="page-item"><a class="page-link" href="<?= htmlspecialchars(paymentHistoryQueryUrl($queryBase, ['page' => $currentPage + 1])) ?>" aria-label="Next page">›</a></li>
                        <?php else: ?>
                            <li class="page-item disabled"><span class="page-link" aria-disabled="true"><span aria-hidden="true">›</span><span class="visually-hidden">Next page</span></span></li>
                        <?php endif; ?>
                    </ul>
                </nav>
                <?php endif; ?>
            </div>
    </div>
    </div>
    <aside class="col-12 col-xl-4 ph-detail-panel d-none" id="ledgerDetailPanel" aria-labelledby="ledgerDetailTitle" aria-hidden="true" tabindex="-1">
        <div class="card border-0 shadow-sm ph-detail-card">
            <div class="card-header d-flex align-items-start justify-content-between gap-2">
                <div><h2 class="h5 mb-1" id="ledgerDetailTitle">Transaction &amp; Ledger Details</h2><p class="small text-muted mb-0" id="ledgerDetailReference">Select a payment to view its details.</p></div>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="ledgerDetailClose" aria-label="Close payment details"><i class="ti ti-x" aria-hidden="true"></i></button>
            </div>
            <div class="card-body ph-detail-body" id="ledgerDetailBody" aria-live="polite">
                <div class="payment-empty-state"><i class="ti ti-receipt" aria-hidden="true"></i>Select <strong>View</strong> on a transaction to inspect its details.</div>
            </div>
        </div>
    </aside>
    </div>
    <div class="ph-detail-backdrop" id="ledgerDetailBackdrop" aria-hidden="true"></div>
</div>

<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/payment-history-ledger.js?v=13"></script>
<?php paymentUserGuideDrawer($phGuidePortal, $phGuidePage); ?>
<?php require_once __DIR__ . '/../../../../includes/layout-end.php'; ?>
