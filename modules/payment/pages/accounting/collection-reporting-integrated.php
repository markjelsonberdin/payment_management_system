<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/ui-components.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentMoney.php';
require_once __DIR__ . '/../../includes/PaymentHistoryService.php';
requireAuth();
requirePaymentPermission('report.view');
$canExportReport = paymentEffectivePermission(getCurrentUserRoleKey(), 'ledger.export');
$canOpenHistory = userCanAccessModule('ledger.view');

$pageTitle = 'Collection Report';
$activeModule = 'payment';
$activePage = 'accounting/collection-reporting-analytics';
$breadcrumbs = [
    ['label' => 'Accounting Portal', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Collection Report', 'url' => null],
];
$reportUrl = BASE_URL . '/modules/payment/pages/accounting/collection-reporting-analytics.php';
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$peso = static fn (mixed $value): string => PaymentMoney::formatPeso($value ?? '0.00');
$isPositiveMoney = static fn (mixed $value): bool => $value !== null && $value !== '' && PaymentMoney::signedCentavosFromDecimal($value) > 0;
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');

// This page reads the same service as Payment History & Ledger, so both show the same records and totals.
$history = new PaymentHistoryService($pdo);
$statusParam = (string) ($_GET['status'] ?? '');
$filters = $history->normalizeFilters([
    'search' => $_GET['search'] ?? '',
    'status' => $statusParam,
    'channel' => $_GET['channel'] ?? '',
    'date_range' => $_GET['date_range'] ?? '',
    'category_id' => $_GET['category_id'] ?? '',
    'date_from' => $_GET['date_from'] ?? '',
    'date_to' => $_GET['date_to'] ?? '',
    'academic_year' => $_GET['academic_year'] ?? '',
    'semester' => $_GET['semester'] ?? '',
    'payment_method' => $_GET['payment_method'] ?? '',
    'review' => $statusParam === 'attention' ? '1' : '',
]);
$pageNumber = max(1, (int) ($_GET['page'] ?? 1));
$pageSize = in_array((int) ($_GET['page_size'] ?? 10), [10, 25, 50], true) ? (int) ($_GET['page_size'] ?? 10) : 10;
smsLogStudentRecordView($filters['search'], 'Collection report search');

$summary = ['total_collections' => 0, 'total_transactions' => 0, 'successful_transactions' => 0, 'review_transactions' => 0];
$rows = [];
$methodCounts = [];
$categoryTotals = [];
$feeItems = [];
$options = ['academic_years' => [], 'categories' => []];
$totalRecords = 0;
$reportError = null;
try {
    if ($filters['date_from'] !== '' && $filters['date_to'] !== '' && $filters['date_from'] > $filters['date_to']) {
        throw new InvalidArgumentException('Date From must not be later than Date To.');
    }
    $options = $history->getFilterOptions();
    $summary = $history->getPaymentSummary($filters);
    $methodCounts = $history->getMethodCounts($filters);
    $categoryTotals = $history->getCategoryTotals($filters);
    $totalRecords = $history->getTotalPaymentsCount($filters);
    $pageCount = (int) ceil($totalRecords / $pageSize);
    $pageNumber = $pageCount === 0 ? 1 : min($pageNumber, $pageCount);
    $rows = $history->getPaginatedPayments($filters, 'date', 'DESC', $pageSize, ($pageNumber - 1) * $pageSize);
    $feeItems = $history->getAllocationsByPaymentIds(array_column($rows, 'payment_id'));
} catch (InvalidArgumentException $e) {
    $reportError = $e->getMessage();
} catch (Throwable $e) {
    error_log('Accounting collection report page: ' . $e->getMessage());
    $reportError = 'Unable to load report data.';
}
$pagination = ['page' => $pageNumber, 'page_size' => $pageSize, 'total_records' => $totalRecords, 'total_pages' => (int) ceil($totalRecords / $pageSize)];

// Builds a link from the current filters. A null value removes that filter.
$currentQuery = array_filter([
    'search' => $filters['search'],
    'status' => $statusParam === 'attention' ? 'attention' : $filters['status'],
    'channel' => $filters['channel'],
    'date_range' => $filters['date_range'],
    'category_id' => $filters['category_id'],
    'date_from' => $filters['date_from'],
    'date_to' => $filters['date_to'],
    'academic_year' => $filters['academic_year'],
    'semester' => $filters['semester'],
    'payment_method' => $filters['payment_method'],
], static fn (string $value): bool => $value !== '');
if ($pageSize !== 10) {
    $currentQuery['page_size'] = $pageSize;
}
$reportLink = static function (array $changes) use ($currentQuery): string {
    $query = array_filter(array_merge($currentQuery, $changes), static fn ($value): bool => $value !== null && $value !== '');
    return '?' . http_build_query($query);
};
$pagerLink = static fn (int $page, int $size): string => '?' . http_build_query(array_merge($currentQuery, ['page' => $page, 'page_size' => $size]));
$exportQuery = $currentQuery;
unset($exportQuery['page_size'], $exportQuery['status']);
if ($filters['review'] !== '') {
    $exportQuery['review'] = '1';
} elseif ($filters['status'] !== '') {
    $exportQuery['status'] = $filters['status'];
}
$clearDates = ['date_range' => null, 'date_from' => null, 'date_to' => null];

// The date boxes always show the period in use, so Apply Filters keeps it.
$dateFrom = $filters['date_from'];
$dateTo = $filters['date_to'];
$periodLabel = 'All dates';
if ($filters['date_range'] !== '') {
    $range = AccountingReportingPeriod::fromRequest(['period' => $filters['date_range']]);
    $dateFrom = $range['start_at']->format('Y-m-d');
    $dateTo = $today;
    $periodLabel = (string) $range['period_label'];
} elseif ($dateFrom !== '' || $dateTo !== '') {
    $periodLabel = ($dateFrom !== '' ? (new DateTimeImmutable($dateFrom))->format('M j, Y') : 'Start') . ' – ' . ($dateTo !== '' ? (new DateTimeImmutable($dateTo))->format('M j, Y') : 'Today');
}
$statusOptions = array_combine(PaymentHistoryService::STATUSES, PaymentHistoryService::STATUSES) + ['attention' => 'For Reconciliation'];
$selectedStatus = $statusParam === 'attention' ? 'attention' : $filters['status'];
$categoryName = '';
foreach ($options['categories'] as $category) {
    if ((int) $filters['category_id'] === (int) $category['category_id']) {
        $categoryName = (string) $category['category_name'];
    }
}
$methodTabs = ['' => 'All Transactions', 'Walk-in' => 'Cashier Desk', 'Online' => 'PayMongo Online', 'Bank Transfer' => 'Bank Transfer'];
$methodIcons = ['Walk-in' => 'ti-cash-register', 'Online' => 'ti-qrcode', 'Bank Transfer' => 'ti-building-bank'];
$statusPill = static function (array $row) use ($isPositiveMoney): array {
    $status = (string) ($row['payment_status'] ?? '');
    if ($status === 'Verified') {
        if ($isPositiveMoney($row['applied_amount'] ?? null)) {
            return ['Verified & Posted', 'success'];
        }
        if (($row['gateway_environment'] ?? '') === 'test') {
            return ['Verified · Test mode', 'neutral'];
        }
        return $isPositiveMoney($row['allocated_amount'] ?? null) ? ['Verified · Not official', 'danger'] : ['Verified · Not posted', 'danger'];
    }
    return match ($status) {
        'Pending' => ['Pending', 'warning'],
        'Rejected', 'Failed' => [$status, 'danger'],
        '' => ['Not recorded', 'danger'],
        default => [$status, 'neutral'],
    };
};
// Verifiers live in the core database, so their names are looked up here.
$verifierNames = [];
$verifierIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'verified_by')))));
if ($verifierIds !== []) {
    try {
        $nameQuery = db()->prepare('SELECT id, full_name FROM users WHERE id IN (' . implode(',', array_fill(0, count($verifierIds), '?')) . ')');
        $nameQuery->execute($verifierIds);
        $verifierNames = array_column($nameQuery->fetchAll(PDO::FETCH_ASSOC), 'full_name', 'id');
    } catch (Throwable $e) {
        error_log('Collection report verifier names: ' . $e->getMessage());
    }
}
$feeStatementRows = [];
foreach ($categoryTotals as $row) {
    $feeStatementRows[] = [(string) $row['label'], $peso($row['total'])];
}
$feeStatement = [
    'title' => 'Fee Category Statement', 'subtitle' => $periodLabel, 'icon' => 'ti-chart-pie',
    'sections' => [['title' => 'Collected per fee category', 'rows' => $feeStatementRows !== [] ? array_merge($feeStatementRows, [['Total', $peso($summary['total_collections'])]]) : [['Result', 'No collections for this period.']]]],
];

$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9'];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/layout-start.php';
?>
<?php renderBreadcrumbs($breadcrumbs); ?>
<main class="container-fluid payment-page pms-ui py-4 accounting-dashboard">
  <header class="mgr-header">
    <div class="mgr-header__title-group">
      <span class="mgr-header__icon"><i class="ti ti-report-analytics" aria-hidden="true"></i></span>
      <div>
        <h1>Collection &amp; Financial Reports</h1>
        <p class="mgr-header__sub">Review verified academic collections, reconciliation items, and separated School Sales reports.</p>
      </div>
    </div>
    <div class="mgr-header__actions pms-no-print">
      <?php paymentUserGuideButton('accounting_manager', 'collection_reporting'); ?>
      <?php if ($reportError === null): ?>
        <button class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1" type="button" data-pms-print>
          <i class="ti ti-printer" aria-hidden="true"></i><span>Print View</span>
        </button>
        <?php if ($canExportReport): ?>
          <a class="btn btn-outline-danger btn-sm d-inline-flex align-items-center gap-1" href="<?= BASE_URL ?>/modules/payment/api/export-collection-pdf.php?<?= $esc(http_build_query($exportQuery)) ?>">
            <i class="ti ti-file-type-pdf" aria-hidden="true"></i><span>Export PDF</span>
          </a>
          <a class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1" href="<?= BASE_URL ?>/modules/payment/api/export-history.php?<?= $esc(http_build_query($exportQuery)) ?>">
            <i class="ti ti-file-spreadsheet" aria-hidden="true"></i><span>Export Excel (XLSX)</span>
          </a>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </header>

  <?php if ($reportError !== null): ?>
    <section class="pms-panel mb-4" role="status">
      <div class="payment-empty-state">
        <i class="ti ti-alert-triangle" aria-hidden="true"></i>
        <h2 class="h6 fw-bold mb-1">Report Data Unavailable</h2>
        <p class="small text-muted mb-3"><?= $esc($reportError) ?></p>
        <a class="btn btn-outline-primary btn-sm" href="<?= $esc($reportUrl) ?>"><i class="ti ti-rotate-2" aria-hidden="true"></i><span>Reset the report</span></a>
      </div>
    </section>
    <script>window.addEventListener('DOMContentLoaded', () => { if (window.smsPopup && typeof window.smsPopup.notify === 'function') window.smsPopup.notify({ type: 'error', title: 'Report Data Unavailable', message: <?= json_encode($reportError, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> }); });</script>
  <?php else: ?>
    <div class="pms-stats">
      <?= pmsUiStat(['label' => 'Total Collected Amount', 'value' => $peso($summary['total_collections']), 'icon' => 'ti-cash', 'foot' => 'Verified collections', 'footIcon' => 'ti-circle-check']) ?>
      <?= pmsUiStat(['label' => 'Total Transactions', 'value' => number_format((int) $summary['total_transactions']), 'icon' => 'ti-receipt', 'tone' => 'neutral', 'foot' => 'All recorded transactions', 'footIcon' => 'ti-database', 'href' => $reportLink(['status' => null])]) ?>
      <?= pmsUiStat(['label' => 'Successful Transactions', 'value' => number_format((int) $summary['successful_transactions']), 'icon' => 'ti-checks', 'tone' => 'success', 'foot' => 'Confirmed & posted payments', 'footIcon' => 'ti-rosette-discount-check', 'href' => $reportLink(['status' => 'Verified'])]) ?>
      <?= pmsUiStat(['label' => 'For Reconciliation', 'value' => number_format((int) $summary['review_transactions']), 'icon' => 'ti-zoom-exclamation', 'tone' => 'danger', 'foot' => 'Pending, unrecorded, or not official', 'footIcon' => 'ti-alert-triangle', 'href' => $reportLink(['status' => 'attention'])]) ?>
    </div>

    <form class="pms-panel pms-no-print" id="collectionReportFilters" method="get">
      <div class="pms-panel__head">
        <h2 class="pms-panel__title"><i class="ti ti-adjustments-horizontal" aria-hidden="true"></i>Report Scope &amp; Filter Criteria</h2>
        <div class="d-flex align-items-center gap-3">
          <span class="small text-muted fw-semibold">PHT (UTC+8)</span>
          <a class="pms-panel__reset" href="<?= $esc($reportUrl) ?>"><i class="ti ti-restore" aria-hidden="true"></i>Quick Reset</a>
        </div>
      </div>
      <div class="pms-panel__body">
        <?php if ($filters['payment_method'] !== ''): ?><input type="hidden" name="payment_method" value="<?= $esc($filters['payment_method']) ?>"><?php endif; ?>
        <input type="hidden" name="page_size" value="<?= $pageSize ?>">
        <div class="pms-fields">
          <div class="pms-field"><label for="reportDateFrom">Date From</label><input class="form-control" id="reportDateFrom" type="date" name="date_from" value="<?= $esc($dateFrom) ?>"></div>
          <div class="pms-field"><label for="reportDateTo">Date To</label><input class="form-control" id="reportDateTo" type="date" name="date_to" value="<?= $esc($dateTo) ?>"></div>
          <div class="pms-field"><label for="reportAcademicYear">Academic Year</label>
            <select class="form-select" id="reportAcademicYear" name="academic_year">
              <option value="">All Academic Years</option>
              <?php foreach ($options['academic_years'] as $year): ?><option value="<?= $esc($year) ?>" <?= $filters['academic_year'] === $year ? 'selected' : '' ?>>A.Y. <?= $esc($year) ?></option><?php endforeach; ?>
            </select></div>
          <div class="pms-field"><label for="reportSemester">Semester</label>
            <select class="form-select" id="reportSemester" name="semester">
              <option value="">All Semesters</option>
              <?php foreach (['1st' => '1st Semester', '2nd' => '2nd Semester', 'Summer' => 'Summer'] as $value => $label): ?><option value="<?= $value ?>" <?= $filters['semester'] === $value ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
            </select></div>
          <div class="pms-field"><label for="reportChannel">Payment Channel</label>
            <select class="form-select" id="reportChannel" name="channel">
              <option value="">All Channels</option>
              <?php foreach (PaymentHistoryService::CHANNELS as $channel): ?><option value="<?= $esc($channel) ?>" <?= $filters['channel'] === $channel ? 'selected' : '' ?>><?= $esc($channel) ?></option><?php endforeach; ?>
            </select></div>
          <div class="pms-field"><label for="reportStatus">Transaction Status</label>
            <select class="form-select" id="reportStatus" name="status">
              <option value="">All Statuses</option>
              <?php foreach ($statusOptions as $value => $label): ?><option value="<?= $esc($value) ?>" <?= $selectedStatus === $value ? 'selected' : '' ?>><?= $esc($label) ?></option><?php endforeach; ?>
            </select></div>
          <div class="pms-field"><label for="reportCategory">Fee Category</label>
            <select class="form-select" id="reportCategory" name="category_id">
              <option value="">All Categories</option>
              <?php foreach ($options['categories'] as $category): ?><option value="<?= (int) $category['category_id'] ?>" <?= (int) $filters['category_id'] === (int) $category['category_id'] ? 'selected' : '' ?>><?= $esc($category['category_name']) ?></option><?php endforeach; ?>
            </select></div>
          <div class="pms-field"><label for="reportSearch">Search Ledger Entries</label><input class="form-control" id="reportSearch" name="search" maxlength="100" value="<?= $esc($filters['search']) ?>" placeholder="Student ID, Name, TXN, or OR..."></div>
        </div>
        <div class="pms-filterbar">
          <div class="pms-filterbar__chips">
            <span class="pms-filterbar__label">Active Filters:</span>
            <?php if ($periodLabel === 'All dates'): ?>
              <span class="pms-chip">Period: All dates</span>
            <?php else: ?>
              <a class="pms-chip" href="<?= $esc($reportLink($clearDates)) ?>" aria-label="Show all dates">Period: <?= $esc($periodLabel) ?><i class="ti ti-x" aria-hidden="true"></i></a>
            <?php endif; ?>
            <?php if ($selectedStatus === ''): ?><span class="pms-chip">Status: All</span><?php endif; ?>
            <?php foreach (array_filter([
                'academic_year' => $filters['academic_year'] !== '' ? 'A.Y. ' . $filters['academic_year'] : null,
                'semester' => $filters['semester'] !== '' ? $filters['semester'] . ' Semester' : null,
                'payment_method' => $filters['payment_method'] !== '' ? 'Method: ' . ($methodTabs[$filters['payment_method']] ?? $filters['payment_method']) : null,
                'channel' => $filters['channel'] !== '' ? 'Channel: ' . $filters['channel'] : null,
                'status' => $selectedStatus !== '' ? 'Status: ' . ($statusOptions[$selectedStatus] ?? $selectedStatus) : null,
                'category_id' => $categoryName !== '' ? 'Category: ' . $categoryName : null,
                'search' => $filters['search'] !== '' ? 'Search: ' . $filters['search'] : null,
            ]) as $key => $label): ?>
              <a class="pms-chip" href="<?= $esc($reportLink([$key => null])) ?>" aria-label="Remove filter: <?= $esc($label) ?>"><?= $esc($label) ?><i class="ti ti-x" aria-hidden="true"></i></a>
            <?php endforeach; ?>
          </div>
          <div class="pms-filterbar__actions">
            <a class="btn btn-outline-secondary" href="<?= $esc($reportUrl) ?>"><i class="ti ti-rotate-2" aria-hidden="true"></i><span>Reset Filters</span></a>
            <button class="btn btn-primary" type="submit"><i class="ti ti-filter" aria-hidden="true"></i><span>Apply Filters</span></button>
          </div>
        </div>
      </div>
    </form>

    <section class="pms-panel" aria-labelledby="reportTransactionsTitle">
      <div class="pms-panel__head">
        <div>
          <h2 class="pms-panel__title" id="reportTransactionsTitle">Posted &amp; Ledger Collection Transactions</h2>
          <p class="pms-panel__sub"><?= number_format($totalRecords) ?> matching entries</p>
        </div>
        <div class="pms-tabs pms-no-print" role="group" aria-label="Payment method">
          <?php foreach ($methodTabs as $method => $label): $count = $method === '' ? array_sum($methodCounts) : (int) ($methodCounts[$method] ?? 0); ?>
            <a class="pms-tab<?= $filters['payment_method'] === (string) $method ? ' is-active' : '' ?>" href="<?= $esc($reportLink(['payment_method' => $method === '' ? null : $method])) ?>"><?= $esc($label) ?> (<?= number_format($count) ?>)</a>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="pms-table-wrap mgr-desktop-table">
        <table class="pms-table">
          <thead><tr><th>Transaction Date &amp; Time</th><th>TXN ID / OR Number</th><th>Student ID &amp; Name</th><th>Fee Category &amp; Breakdown</th><th>Channel &amp; Source</th><th class="is-end">Amount (PHP)</th><th class="is-center">Status</th><th class="is-center pms-no-print">Audit Action</th></tr></thead>
          <tbody>
          <?php $mobileReportCards = []; ?>
          <?php foreach ($rows as $row):
              $when = new DateTimeImmutable((string) ($row['recorded_at'] ?: $row['created_at']), new DateTimeZone('Asia/Manila'));
              $format = static fn (mixed $value): string => $value ? (new DateTimeImmutable((string) $value, new DateTimeZone('Asia/Manila')))->format('M j, Y g:i A') . ' PHT' : '';
              [$statusLabel, $statusTone] = $statusPill($row);
              $posted = $isPositiveMoney($row['applied_amount'] ?? null);
              $allocated = $isPositiveMoney($row['allocated_amount'] ?? null);
              $program = trim(implode(' ', array_filter([(string) ($row['course'] ?? ''), (string) ($row['year_level'] ?? ''), (string) ($row['section'] ?? '')])));
              $reference = (string) ($row['reference_number'] ?: ($row['receipt_number'] ?: 'Not recorded'));
              $processor = $row['verified_by'] !== null
                  ? (string) ($verifierNames[(int) $row['verified_by']] ?? 'Staff ID #' . (int) $row['verified_by'])
                  : (($row['payment_status'] ?? '') === 'Verified' ? 'PayMongo (automatic)' : 'Not verified');
              $source = $row['verified_by'] !== null ? $row['payment_channel'] . ' • ' . $processor : (string) $row['payment_channel'];
              // The same category filter that narrows the applied amount narrows these lines.
              $items = [];
              $categories = [];
              foreach ($allocated ? ($feeItems[(int) $row['payment_id']] ?? []) : [] as $item) {
                  if ($filters['category_id'] !== '' && (int) $item['category_id'] !== (int) $filters['category_id']) {
                      continue;
                  }
                  $itemCentavos = PaymentMoney::signedCentavosFromDecimal($item['allocated_amount'] ?? '0.00');
                  $items[(string) $item['fee_name']] = ($items[(string) $item['fee_name']] ?? 0) + $itemCentavos;
                  $categories[(string) ($item['category_name'] ?: 'Unmapped')] = true;
              }
              $feeLines = [];
              foreach ($items as $name => $amountCentavos) {
                  $feeLines[] = $name . ': ' . PaymentMoney::formatPeso(PaymentMoney::signedCentavosToDecimalString($amountCentavos));
              }
              $isVerified = ($row['payment_status'] ?? '') === 'Verified';
              $details = [
                  'title' => 'Transaction Voucher', 'subtitle' => $reference, 'icon' => 'ti-receipt', 'closeLabel' => 'Close Voucher',
                  'hero' => ['label' => 'Settlement Amount', 'value' => $posted ? $peso($row['applied_amount']) : ($allocated ? 'Not counted' : 'Not posted'), 'status' => $statusLabel, 'tone' => $statusTone],
                  'fields' => [
                      ['label' => 'Student Name', 'lines' => [$row['full_name'], 'ID: ' . $row['student_number'] . ($program !== '' ? ' • ' . $program : '')]],
                      ['label' => 'Official Receipt #', 'lines' => [$row['receipt_number'] ?: 'Not issued', $row['reference_number'] !== $row['receipt_number'] ? (string) $row['reference_number'] : '']],
                      ['label' => 'Fee Breakdown', 'lines' => $feeLines !== [] ? $feeLines : ['No allocation posted']],
                      ['label' => 'Authorized Processor', 'lines' => [$processor]],
                      ['label' => 'Channel & Source', 'lines' => [
                          ($methodTabs[$row['payment_method']] ?? (string) $row['payment_method']) . ' • ' . $row['payment_channel'],
                          ($row['gateway_environment'] ?? '') === 'test' ? 'Test mode, not part of collections' : '',
                      ]],
                      ['label' => 'Payment Amounts', 'lines' => [
                          !$posted && $row['amount'] !== null ? 'Payment amount: ' . $peso($row['amount']) : '',
                          !$posted && $allocated ? 'Applied to balance, not counted in collections: ' . $peso($row['allocated_amount']) : '',
                          $isPositiveMoney($row['processing_fee'] ?? null) ? 'Processing fee: ' . $peso($row['processing_fee']) : '',
                          $isVerified && $row['checkout_total'] !== null && ($row['transaction_type'] ?? '') !== 'Walk-in' ? 'Checkout total: ' . $peso($row['checkout_total']) : '',
                          $isVerified && $row['cash_received'] !== null ? 'Cash received: ' . $peso($row['cash_received']) : '',
                          $isVerified && $row['change_amount'] !== null ? 'Change returned: ' . $peso($row['change_amount']) : '',
                      ]],
                      ['label' => 'Academic Term', 'lines' => [$row['academic_year'] ? 'A.Y. ' . $row['academic_year'] : '', $row['semester'] ? $row['semester'] . ' Semester' : '']],
                      ['label' => 'Recorded', 'lines' => [$format($row['created_at'])]],
                      ['label' => 'Verified', 'lines' => [$format($row['verified_at'])]],
                      ['label' => 'Remarks', 'lines' => [(string) ($row['remarks'] ?? '')]],
                  ],
                  'links' => $canOpenHistory ? [['label' => 'Open in History', 'icon' => 'ti-history', 'href' => BASE_URL . '/modules/payment/pages/accounting/payment-history-ledger-system.php?search=' . rawurlencode($reference)]] : [],
              ];
          ?>
            <tr class="<?= $statusTone === 'danger' ? 'is-flagged' : '' ?>">
              <td class="is-nowrap"><span class="pms-table__main"><?= $esc($when->format('M j, Y')) ?></span><span class="pms-table__sub"><?= $esc($when->format('g:i A')) ?> PHT</span></td>
              <td class="is-nowrap"><span class="pms-table__code"><?= $esc($reference) ?></span><?php if (!empty($row['receipt_number']) && $row['receipt_number'] !== $row['reference_number']): ?><span class="pms-table__sub"><?= $esc($row['receipt_number']) ?></span><?php endif; ?></td>
              <td><span class="pms-table__main"><?= $esc($row['full_name']) ?></span><span class="pms-table__sub pms-table__sub--id">ID: <?= $esc($row['student_number']) ?><?= $program !== '' ? ' • ' . $esc($program) : '' ?></span></td>
              <td><?php if ($allocated): ?><span class="pms-table__main"><?= $esc(implode(', ', array_keys($categories)) ?: 'Unmapped category') ?></span><span class="pms-table__sub"><?= $esc(implode(', ', array_keys($items))) ?></span><?php else: ?><span class="pms-table__sub">No allocation posted</span><?php endif; ?></td>
              <td><?= pmsUiPill($methodTabs[$row['payment_method']] ?? (string) $row['payment_method'], 'info', $methodIcons[$row['payment_method']] ?? null) ?><span class="pms-table__sub"><?= $esc($source) ?></span></td>
              <td class="is-end"><?php if ($posted): ?><span class="pms-table__money"><?= $esc($peso($row['applied_amount'])) ?></span><?php elseif ($allocated): ?><span class="pms-table__muted">Not counted</span><span class="pms-table__sub"><?= $esc($peso($row['allocated_amount'])) ?> on balance</span><?php else: ?><span class="pms-table__muted">Not posted</span><?php endif; ?></td>
              <td class="is-center"><?= pmsUiPill($statusLabel, $statusTone, null, true) ?></td>
              <td class="is-center pms-no-print"><button class="pms-link-button" type="button" data-pms-details="<?= $esc(json_encode($details, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)) ?>">View Voucher<i class="ti ti-arrow-up-right" aria-hidden="true"></i></button></td>
            </tr>
            <?php $mobileReportCards[] = ['when' => $when->format('M j, Y · g:i A') . ' PHT', 'ref' => $reference, 'name' => (string) $row['full_name'], 'snum' => (string) $row['student_number'], 'method' => $methodTabs[$row['payment_method']] ?? (string) $row['payment_method'], 'amount' => $posted ? $peso($row['applied_amount']) : ($allocated ? 'Not counted' : 'Not posted'), 'statusLabel' => $statusLabel, 'statusTone' => $statusTone, 'detailsJson' => json_encode($details, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)]; ?>
          <?php endforeach; ?>
          <?php if ($rows === []): ?><tr><td colspan="8" class="pms-table__empty">No transactions found for the selected filters.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
      <div class="mgr-mobile-cards" aria-label="Collection transactions mobile list">
        <?php if ($mobileReportCards === []): ?>
          <div class="pms-table__empty">No transactions found for the selected filters.</div>
        <?php else: ?>
          <?php foreach ($mobileReportCards as $mc): ?>
            <div class="mgr-mobile-card">
              <div class="mgr-mobile-card__row">
                <strong class="mgr-tabular"><?= $esc($mc['ref']) ?></strong>
                <?= pmsUiPill($mc['statusLabel'], $mc['statusTone'], null, true) ?>
              </div>
              <div class="fw-semibold mt-1"><?= $esc($mc['name']) ?> <small class="text-muted mgr-tabular">(<?= $esc($mc['snum']) ?>)</small></div>
              <div class="mgr-mobile-card__meta"><?= $esc($mc['when']) ?> · <?= $esc($mc['method']) ?></div>
              <div class="mgr-mobile-card__row mt-2">
                <strong class="mgr-tabular"><?= $esc($mc['amount']) ?></strong>
                <button class="pms-link-button pms-no-print" type="button" data-pms-details="<?= $esc($mc['detailsJson']) ?>">View Voucher<i class="ti ti-arrow-up-right" aria-hidden="true"></i></button>
              </div>
            </div>
          <?php endforeach; ?>
        <?php endif; ?>
      </div>
      <?= pmsUiPager($pagination, $pagerLink, [10, 25, 50], 'Collection transaction pages') ?>
    </section>

    <section class="pms-panel pms-no-print" id="reportExport">
      <div class="pms-panel__head">
        <h2 class="pms-panel__title"><i class="ti ti-file-description" aria-hidden="true"></i>Official Academic &amp; Fiscal Report Generation</h2>
        <div class="pms-head__actions">
          <button class="btn btn-outline-secondary" type="button" data-pms-print><i class="ti ti-printer me-1" aria-hidden="true"></i>Print / Save as PDF</button>
          <?php if ($canExportReport): ?><a class="btn btn-primary" href="<?= BASE_URL ?>/modules/payment/api/export-history.php?<?= $esc(http_build_query($exportQuery)) ?>"><i class="ti ti-file-spreadsheet me-1" aria-hidden="true"></i>Export Excel (XLSX)</a><?php endif; ?>
        </div>
      </div>
      <div class="pms-panel__body">
        <div class="pms-tiles">
          <?php
          $todayOnly = ['date_range' => 'today', 'date_from' => null, 'date_to' => null, 'channel' => null, 'status' => 'Verified'];
          foreach ([
              ['ti-calendar', 'Daily Collection Summary', "Today's verified collections across all payment methods.", $reportLink($todayOnly + ['payment_method' => null])],
              ['ti-cash-register', 'Cashier Daily Collections', "Today's verified walk-in payments from the cashier desk.", $reportLink($todayOnly + ['payment_method' => 'Walk-in'])],
              ['ti-qrcode', 'PayMongo Collections', 'Verified PayMongo QR Ph payments in the selected period.', $reportLink(['payment_method' => 'Online', 'channel' => null, 'status' => 'Verified'])],
              ['ti-chart-pie', 'Fee Category Statement', 'Collected amounts per fee category in the selected period.', null],
          ] as [$icon, $title, $text, $href]): ?>
            <div class="pms-tile">
              <div class="pms-tile__top"><i class="ti <?= $esc($icon) ?>" aria-hidden="true"></i><div><h3 class="pms-tile__title"><?= $esc($title) ?></h3><p class="pms-tile__text"><?= $esc($text) ?></p></div></div>
              <?php if ($href === null): ?>
                <button class="pms-tile__link" type="button" data-pms-details="<?= $esc(json_encode($feeStatement, JSON_THROW_ON_ERROR)) ?>">Run Template<i class="ti ti-chevron-right" aria-hidden="true"></i></button>
              <?php else: ?>
                <a class="pms-tile__link" href="<?= $esc($href) ?>">Run Template<i class="ti ti-chevron-right" aria-hidden="true"></i></a>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
        <p class="pms-note mb-0">The Excel export contains the same transactions as the list above. Generated <?= $esc((new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('M j, Y g:i A')) ?> PHT.</p>
      </div>
    </section>

    <?php
    $ssRole = getCurrentUserRoleKey();
    $ssCanVerifyClosing = paymentEffectivePermission($ssRole, 'payment.reconciliation.process');
    $ssTodayPht = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    ?>
    <section class="pms-panel pms-no-print mt-4" id="schoolSalesReportAndVerificationApp"
      data-closing-api="<?= $esc(BASE_URL . '/modules/payment/api/cashier/school-sales-daily-closing.php') ?>"
      data-report-api="<?= $esc(BASE_URL . '/modules/payment/api/accounting/school-sales-reports.php') ?>"
      data-export-api="<?= $esc(BASE_URL . '/modules/payment/api/export-school-sales-report.php') ?>"
      data-csrf="<?= $esc(generateCsrfToken()) ?>"
      data-can-verify="<?= $ssCanVerifyClosing ? '1' : '0' ?>">
      <div class="pms-panel__head flex-wrap gap-3">
        <div>
          <span class="ss-scope-badge"><i class="ti ti-shopping-bag" aria-hidden="true"></i>SCHOOL SALES ONLY — Excludes Academic Tuition &amp; Fees</span>
          <h2 class="pms-panel__title">School Sales &amp; Daily Cash Reconciliation Report (Non-Academic)</h2>
          <p class="small text-muted mb-0">Strictly separated from student tuition and assessment collections.</p>
        </div>
        <div class="pms-date-range-toolbar">
          <label class="pms-date-field" for="ssRepStart">
            <span class="pms-date-field__label">From</span>
            <input type="date" id="ssRepStart" class="form-control form-control-sm w-auto" value="<?= $esc($ssTodayPht) ?>" aria-label="School sales report start date">
          </label>
          <label class="pms-date-field" for="ssRepEnd">
            <span class="pms-date-field__label">To</span>
            <input type="date" id="ssRepEnd" class="form-control form-control-sm w-auto" value="<?= $esc($ssTodayPht) ?>" aria-label="School sales report end date">
          </label>
          <button type="button" id="ssBtnRefreshReport" class="btn btn-sm btn-outline-primary">
            <i class="ti ti-refresh" aria-hidden="true"></i><span>Refresh</span>
          </button>
          <?php if ($canExportReport): ?>
            <a id="ssBtnExportPdf" class="btn btn-sm btn-outline-danger" href="<?= $esc(BASE_URL . '/modules/payment/api/export-school-sales-report.php?format=pdf&start_date=' . urlencode($ssTodayPht) . '&end_date=' . urlencode($ssTodayPht)) ?>">
              <i class="ti ti-file-type-pdf" aria-hidden="true"></i><span>PDF</span>
            </a>
            <a id="ssBtnExportXlsx" class="btn btn-sm btn-primary" href="<?= $esc(BASE_URL . '/modules/payment/api/export-school-sales-report.php?format=xlsx&start_date=' . urlencode($ssTodayPht) . '&end_date=' . urlencode($ssTodayPht)) ?>">
              <i class="ti ti-file-spreadsheet" aria-hidden="true"></i><span>Excel</span>
            </a>
          <?php endif; ?>
        </div>
      </div>
      <div class="pms-panel__body">
        <div id="ssSeparatedReportBox" class="mb-3 small text-muted">Loading separated School Sales summary…</div>
        <div class="table-responsive">
          <table class="table table-sm align-middle mb-0">
            <thead><tr><th>Closing</th><th class="text-end">Opening</th><th class="text-end">Expected</th><th class="text-end">Actual</th><th class="text-end">Variance</th><th>Status</th><th class="text-end">Verification / Notes</th></tr></thead>
            <tbody id="ssOfficerClosingsBody"><tr><td colspan="7" class="text-muted small">Loading daily cash closings…</td></tr></tbody>
          </table>
        </div>
      </div>
    </section>
  <?php endif; ?>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/school-sales-closing-workspace.js?v=7"></script>
<?php paymentUserGuideDrawer('accounting_manager', 'collection_reporting'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
