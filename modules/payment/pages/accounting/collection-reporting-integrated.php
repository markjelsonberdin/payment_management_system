<?php
declare(strict_types=1);
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/ui-components.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/AccountingReportingPageService.php';
requireAuth();
requirePaymentPermission('report.view');
$canExportReport = paymentEffectivePermission(getCurrentUserRoleKey(), 'report.export');
$canOpenHistory = userCanAccessModule('ledger.view');

$pageTitle = 'Collection Report';
$activeModule = 'payment';
$activePage = 'accounting/collection-reporting-analytics';
$breadcrumbs = [
    ['label' => 'Accounting Portal', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Collection Report', 'url' => null],
];
$reportUrl = BASE_URL . '/modules/payment/pages/accounting/collection-reporting-analytics.php';
// A report opens on the current month. Today alone is often empty.
$reportInput = $_GET;
if (!isset($reportInput['period'])) {
    $reportInput['period'] = 'month';
}
$report = null;
$reportError = null;
try {
    $report = (new AccountingReportingPageService($pdo))->loadForCollectionReport($reportInput);
} catch (InvalidArgumentException $e) {
    $reportError = $e->getMessage();
} catch (Throwable $e) {
    error_log('Accounting collection report page: ' . $e->getMessage());
    $reportError = 'Unable to load report data.';
}
$scope = $report['scope'] ?? [];
$filters = $report['filter_options'] ?? ['terms' => [], 'channels' => [], 'methods' => [], 'categories' => []];
$transactions = $report['transactions'] ?? ['rows' => [], 'counts' => ['total' => 0, 'successful' => 0, 'attention' => 0], 'method_counts' => [], 'pagination' => ['page' => 1, 'page_size' => 25, 'total_records' => 0, 'total_pages' => 0]];
$esc = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$peso = static fn (mixed $value): string => '₱' . number_format((float) $value, 2);

// Builds a link from the current filters. A null value removes that filter.
$reportLink = static function (array $changes) use ($reportInput): string {
    unset($reportInput['page']);
    $query = array_filter(array_merge($reportInput, $changes), static fn ($value): bool => $value !== null && $value !== '');
    return '?' . http_build_query($query);
};
$pagerLink = static function (int $page, int $size) use ($reportInput): string {
    return '?' . http_build_query(array_merge($reportInput, ['page' => $page, 'page_size' => $size]));
};
$exportQuery = $reportInput;
unset($exportQuery['page'], $exportQuery['page_size'], $exportQuery['payment_status']);

$dateFrom = isset($scope['start_at']) ? substr((string) $scope['start_at'], 0, 10) : '';
$dateTo = isset($scope['end_exclusive']) ? (new DateTimeImmutable((string) $scope['end_exclusive']))->modify('-1 second')->format('Y-m-d') : '';
$academicYears = array_values(array_unique(array_column($filters['terms'], 'academic_year')));
$statusOptions = AccountingReportingService::TRANSACTION_STATUSES;
$selectedStatus = (string) ($scope['payment_status'] ?? '');
$categoryName = '';
foreach ($filters['categories'] as $category) {
    if ((int) ($scope['fee_category'] ?? 0) === (int) $category['category_id']) {
        $categoryName = (string) $category['category_name'];
    }
}
$methodTabs = ['' => 'All Transactions', 'Walk-in' => 'Cashier Desk', 'Online' => 'PayMongo QR Ph', 'Bank Transfer' => 'Bank Transfer'];
$methodIcons = ['Walk-in' => 'ti-cash-register', 'Online' => 'ti-qrcode', 'Bank Transfer' => 'ti-building-bank'];
$statusPill = static function (array $row): array {
    $status = (string) ($row['payment_status'] ?? '');
    if ($status === 'Verified') {
        return $row['total_applied'] === null ? ['Verified · Not posted', 'danger'] : ['Verified & Posted', 'success'];
    }
    return match ($status) {
        'Pending' => ['Pending', 'warning'],
        'Rejected', 'Failed' => [$status, 'danger'],
        '' => ['Not recorded', 'danger'],
        default => [$status, 'neutral'],
    };
};
$kpis = $report['kpis'] ?? [];
// Verifiers live in the core database, so their names are looked up here.
$verifierNames = [];
$verifierIds = array_values(array_unique(array_filter(array_map('intval', array_column($transactions['rows'], 'verified_by')))));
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
foreach (($report['fee_categories'] ?? []) as $row) {
    $feeStatementRows[] = [(string) $row['label'], $peso($row['total'])];
}
$feeStatement = [
    'title' => 'Fee Category Statement', 'subtitle' => (string) ($scope['period_label'] ?? ''), 'icon' => 'ti-chart-pie',
    'sections' => [['title' => 'Collected per fee category', 'rows' => $feeStatementRows !== [] ? array_merge($feeStatementRows, [['Total', $peso($kpis['official_academic_collections'] ?? 0)]]) : [['Result', 'No collections for this period.']]]],
];

require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
?>
<?php renderBreadcrumbs($breadcrumbs); ?>
<main class="container-fluid payment-page pms-ui py-4">
  <header class="pms-head">
    <div>
      <span class="pms-head__badge"><i class="ti ti-shield-lock" aria-hidden="true"></i>RBAC scoped: report.view · Financial reports</span>
      <h1 class="pms-head__title">Collection Report</h1>
      <p>Review verified collections and every recorded transaction for the selected period.</p>
    </div>
    <?php if ($report !== null): ?>
      <div class="pms-head__actions pms-no-print">
        <a class="btn btn-primary" href="#reportExport"><i class="ti ti-file-download me-1" aria-hidden="true"></i>Generate Report</a>
      </div>
    <?php endif; ?>
  </header>

  <?php if ($reportError !== null): ?>
    <div class="alert alert-danger" role="alert"><?= $esc($reportError) ?> <a class="alert-link" href="<?= $esc($reportUrl) ?>">Reset the report</a></div>
  <?php else: ?>
    <?php if (in_array('error', $report['section_status'] ?? [], true)): ?>
      <div class="alert alert-warning" role="status">Some report sections are currently unavailable.</div>
    <?php endif; ?>
    <?php foreach (($report['integrity_warnings'] ?? []) as $warning): ?>
      <div class="alert alert-warning" role="status"><?= $esc($warning) ?></div>
    <?php endforeach; ?>

    <div class="pms-stats">
      <?= pmsUiStat(['label' => 'Total Collected Amount', 'value' => isset($kpis['official_academic_collections']) ? $peso($kpis['official_academic_collections']) : 'Unavailable', 'icon' => 'ti-cash', 'foot' => 'Verified collections', 'footIcon' => 'ti-circle-check']) ?>
      <?= pmsUiStat(['label' => 'Total Transactions', 'value' => number_format($transactions['counts']['total']), 'icon' => 'ti-receipt', 'tone' => 'neutral', 'foot' => 'All recorded transactions', 'footIcon' => 'ti-database', 'href' => $reportLink(['payment_status' => null])]) ?>
      <?= pmsUiStat(['label' => 'Successful Transactions', 'value' => number_format($transactions['counts']['successful']), 'icon' => 'ti-checks', 'tone' => 'success', 'foot' => 'Confirmed & posted payments', 'footIcon' => 'ti-rosette-discount-check', 'href' => $reportLink(['payment_status' => 'Verified'])]) ?>
      <?= pmsUiStat(['label' => 'For Reconciliation', 'value' => number_format($transactions['counts']['attention']), 'icon' => 'ti-zoom-exclamation', 'tone' => 'danger', 'foot' => 'Pending, or not yet allocated', 'footIcon' => 'ti-alert-triangle', 'href' => $reportLink(['payment_status' => 'attention'])]) ?>
    </div>

    <form class="pms-panel pms-no-print" id="collectionReportFilters" method="get">
      <div class="pms-panel__head">
        <h2 class="pms-panel__title"><i class="ti ti-adjustments-horizontal" aria-hidden="true"></i>Report Scope &amp; Filter Criteria</h2>
        <a class="pms-panel__reset" href="<?= $esc($reportUrl) ?>"><i class="ti ti-restore" aria-hidden="true"></i>Quick Reset</a>
      </div>
      <div class="pms-panel__body">
        <input type="hidden" name="period" value="custom">
        <?php if (($scope['payment_method'] ?? '') !== ''): ?><input type="hidden" name="payment_method" value="<?= $esc($scope['payment_method']) ?>"><?php endif; ?>
        <input type="hidden" name="page_size" value="<?= (int) $transactions['pagination']['page_size'] ?>">
        <div class="pms-fields">
          <div class="pms-field"><label for="reportDateFrom">Date From</label><input class="form-control" id="reportDateFrom" type="date" name="start_date" value="<?= $esc($dateFrom) ?>" required></div>
          <div class="pms-field"><label for="reportDateTo">Date To</label><input class="form-control" id="reportDateTo" type="date" name="end_date" value="<?= $esc($dateTo) ?>" required></div>
          <div class="pms-field"><label for="reportAcademicYear">Academic Year</label>
            <select class="form-select" id="reportAcademicYear" name="academic_year">
              <?php foreach ($academicYears as $year): ?><option value="<?= $esc($year) ?>" <?= ($scope['academic_year'] ?? '') === $year ? 'selected' : '' ?>>A.Y. <?= $esc($year) ?></option><?php endforeach; ?>
            </select></div>
          <div class="pms-field"><label for="reportSemester">Semester</label>
            <select class="form-select" id="reportSemester" name="semester">
              <?php foreach (['1st' => '1st Semester', '2nd' => '2nd Semester', 'Summer' => 'Summer'] as $value => $label): ?><option value="<?= $value ?>" <?= ($scope['semester'] ?? '1st') === $value ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?>
            </select></div>
          <div class="pms-field"><label for="reportChannel">Payment Channel</label>
            <select class="form-select" id="reportChannel" name="payment_channel">
              <option value="">All Channels</option>
              <?php foreach ($filters['channels'] as $channel): ?><option value="<?= $esc($channel) ?>" <?= ($scope['payment_channel'] ?? '') === $channel ? 'selected' : '' ?>><?= $esc($channel) ?></option><?php endforeach; ?>
            </select></div>
          <div class="pms-field"><label for="reportStatus">Transaction Status</label>
            <select class="form-select" id="reportStatus" name="payment_status">
              <option value="">All Statuses</option>
              <?php foreach ($statusOptions as $value => $label): ?><option value="<?= $esc($value) ?>" <?= $selectedStatus === $value ? 'selected' : '' ?>><?= $esc($label) ?></option><?php endforeach; ?>
            </select></div>
          <div class="pms-field"><label for="reportCategory">Fee Category</label>
            <select class="form-select" id="reportCategory" name="fee_category">
              <option value="">All Categories</option>
              <?php foreach ($filters['categories'] as $category): ?><option value="<?= (int) $category['category_id'] ?>" <?= (int) ($scope['fee_category'] ?? 0) === (int) $category['category_id'] ? 'selected' : '' ?>><?= $esc($category['category_name']) ?></option><?php endforeach; ?>
            </select></div>
          <div class="pms-field"><label for="reportSearch">Search Ledger Entries</label><input class="form-control" id="reportSearch" name="search" maxlength="100" value="<?= $esc($scope['search'] ?? '') ?>" placeholder="Student ID, Name, TXN, or OR..."></div>
        </div>
        <div class="pms-filterbar">
          <div class="pms-filterbar__chips">
            <span class="pms-filterbar__label">Active Filters:</span>
            <a class="pms-chip" href="<?= $esc($reportLink(['period' => null, 'start_date' => null, 'end_date' => null, 'period_month' => null, 'period_year' => null])) ?>" aria-label="Reset the period">Period: <?= $esc($scope['period_label'] ?? '') ?><i class="ti ti-x" aria-hidden="true"></i></a>
            <a class="pms-chip" href="<?= $esc($reportLink(['academic_year' => null, 'semester' => null])) ?>" aria-label="Reset the term">A.Y. <?= $esc($scope['academic_year'] ?? '') ?> (<?= $esc($scope['semester'] ?? '') ?> Sem)<i class="ti ti-x" aria-hidden="true"></i></a>
            <?php if ($selectedStatus === ''): ?><span class="pms-chip">Status: All</span><?php endif; ?>
            <?php foreach (array_filter([
                'payment_method' => ($scope['payment_method'] ?? '') !== '' ? 'Method: ' . ($methodTabs[$scope['payment_method']] ?? $scope['payment_method']) : null,
                'payment_channel' => ($scope['payment_channel'] ?? '') !== '' ? 'Channel: ' . $scope['payment_channel'] : null,
                'payment_status' => $selectedStatus !== '' ? 'Status: ' . ($statusOptions[$selectedStatus] ?? $selectedStatus) : null,
                'fee_category' => $categoryName !== '' ? 'Category: ' . $categoryName : null,
                'search' => ($scope['search'] ?? '') !== '' ? 'Search: ' . $scope['search'] : null,
            ]) as $key => $label): ?>
              <a class="pms-chip" href="<?= $esc($reportLink([$key => null])) ?>" aria-label="Remove filter: <?= $esc($label) ?>"><?= $esc($label) ?><i class="ti ti-x" aria-hidden="true"></i></a>
            <?php endforeach; ?>
          </div>
          <div class="pms-filterbar__actions">
            <a class="btn btn-outline-secondary" href="<?= $esc($reportUrl) ?>">Reset Filters</a>
            <button class="btn btn-primary" type="submit"><i class="ti ti-filter me-1" aria-hidden="true"></i>Apply Filters</button>
          </div>
        </div>
      </div>
    </form>

    <section class="pms-panel" aria-labelledby="reportTransactionsTitle">
      <div class="pms-panel__head">
        <div>
          <h2 class="pms-panel__title" id="reportTransactionsTitle">Posted &amp; Ledger Collection Transactions</h2>
          <p class="pms-panel__sub"><?= number_format($transactions['pagination']['total_records']) ?> matching entries</p>
        </div>
        <div class="pms-tabs pms-no-print" role="group" aria-label="Payment method">
          <?php foreach ($methodTabs as $method => $label): $count = $method === '' ? array_sum($transactions['method_counts']) : (int) ($transactions['method_counts'][$method] ?? 0); ?>
            <a class="pms-tab<?= (string) ($scope['payment_method'] ?? '') === $method ? ' is-active' : '' ?>" href="<?= $esc($reportLink(['payment_method' => $method === '' ? null : $method])) ?>"><?= $esc($label) ?> (<?= number_format($count) ?>)</a>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="pms-table-wrap">
        <table class="pms-table">
          <thead><tr><th>Transaction Date &amp; Time</th><th>TXN ID / OR Number</th><th>Student ID &amp; Name</th><th>Fee Category &amp; Breakdown</th><th>Channel &amp; Source</th><th class="is-end">Amount (PHP)</th><th class="is-center">Status</th><th class="is-center pms-no-print">Audit Action</th></tr></thead>
          <tbody>
          <?php foreach ($transactions['rows'] as $row):
              $when = new DateTimeImmutable((string) ($row['verified_at'] ?: $row['created_at']), new DateTimeZone('Asia/Manila'));
              $format = static fn (mixed $value): string => $value ? (new DateTimeImmutable((string) $value, new DateTimeZone('Asia/Manila')))->format('M j, Y g:i A') . ' PHT' : '';
              [$statusLabel, $statusTone] = $statusPill($row);
              $posted = $row['total_applied'] !== null;
              $program = trim(implode(' ', array_filter([(string) ($row['course'] ?? ''), (string) ($row['year_level'] ?? ''), (string) ($row['section'] ?? '')])));
              $reference = (string) ($row['reference_number'] ?: ($row['receipt_number'] ?: 'Not recorded'));
              $processor = $row['verified_by'] !== null
                  ? (string) ($verifierNames[(int) $row['verified_by']] ?? 'Staff ID #' . (int) $row['verified_by'])
                  : (($row['payment_status'] ?? '') === 'Verified' ? 'PayMongo (automatic)' : 'Not verified');
              $source = $row['verified_by'] !== null ? $row['payment_channel'] . ' • ' . $processor : (string) $row['payment_channel'];
              $feeLines = array_map(static fn (array $item): string => $item['name'] . ': ' . $peso($item['amount']), $row['fee_items']);
              $details = [
                  'title' => 'Transaction Voucher', 'subtitle' => $reference, 'icon' => 'ti-receipt', 'closeLabel' => 'Close Voucher',
                  'hero' => ['label' => 'Settlement Amount', 'value' => $posted ? $peso($row['total_applied']) : 'Not posted', 'status' => $statusLabel, 'tone' => $statusTone],
                  'fields' => [
                      ['label' => 'Student Name', 'lines' => [$row['full_name'], 'ID: ' . $row['student_number'] . ($program !== '' ? ' • ' . $program : '')]],
                      ['label' => 'Official Receipt #', 'lines' => [$row['receipt_number'] ?: 'Not issued', $row['reference_number'] !== $row['receipt_number'] ? (string) $row['reference_number'] : '']],
                      ['label' => 'Fee Breakdown', 'lines' => $feeLines !== [] ? $feeLines : ['No allocation posted']],
                      ['label' => 'Authorized Processor', 'lines' => [$processor]],
                      ['label' => 'Channel & Source', 'lines' => [($methodTabs[$row['payment_method']] ?? (string) $row['payment_method']) . ' • ' . $row['payment_channel'], (float) ($row['processing_fee'] ?? 0) > 0 ? 'Processing fee: ' . $peso($row['processing_fee']) : '', !$posted && $row['amount'] !== null ? 'Payment amount: ' . $peso($row['amount']) : '']],
                      ['label' => 'Academic Term', 'lines' => ['A.Y. ' . $row['academic_year'], $row['semester'] . ' Semester']],
                      ['label' => 'Recorded', 'lines' => [$format($row['created_at'])]],
                      ['label' => 'Verified', 'lines' => [$format($row['verified_at'])]],
                  ],
                  'links' => $canOpenHistory ? [['label' => 'Open in History', 'icon' => 'ti-history', 'href' => BASE_URL . '/modules/payment/pages/accounting/payment-history-ledger-system.php?search=' . rawurlencode($reference)]] : [],
              ];
          ?>
            <tr class="<?= $statusTone === 'danger' ? 'is-flagged' : '' ?>">
              <td class="is-nowrap"><span class="pms-table__main"><?= $esc($when->format('M j, Y')) ?></span><span class="pms-table__sub"><?= $esc($when->format('g:i A')) ?> PHT</span></td>
              <td class="is-nowrap"><span class="pms-table__code"><?= $esc($reference) ?></span><?php if (!empty($row['receipt_number']) && $row['receipt_number'] !== $row['reference_number']): ?><span class="pms-table__sub"><?= $esc($row['receipt_number']) ?></span><?php endif; ?></td>
              <td><span class="pms-table__main"><?= $esc($row['full_name']) ?></span><span class="pms-table__sub pms-table__sub--id">ID: <?= $esc($row['student_number']) ?><?= $program !== '' ? ' • ' . $esc($program) : '' ?></span></td>
              <td><?php if ($posted): ?><span class="pms-table__main"><?= $esc($row['allocation_breakdown'] ?? 'Unmapped category') ?></span><span class="pms-table__sub"><?= $esc($row['fee_names'] ?? '') ?></span><?php else: ?><span class="pms-table__sub">No allocation posted</span><?php endif; ?></td>
              <td><?= pmsUiPill($methodTabs[$row['payment_method']] ?? (string) $row['payment_method'], 'info', $methodIcons[$row['payment_method']] ?? null) ?><span class="pms-table__sub"><?= $esc($source) ?></span></td>
              <td class="is-end"><?php if ($posted): ?><span class="pms-table__money">₱<?= number_format((float) $row['total_applied'], 2) ?></span><?php else: ?><span class="pms-table__muted">Not posted</span><?php endif; ?></td>
              <td class="is-center"><?= pmsUiPill($statusLabel, $statusTone, null, true) ?></td>
              <td class="is-center pms-no-print"><button class="pms-link-button" type="button" data-pms-details="<?= $esc(json_encode($details, JSON_THROW_ON_ERROR)) ?>">View Details<i class="ti ti-arrow-up-right" aria-hidden="true"></i></button></td>
            </tr>
          <?php endforeach; ?>
          <?php if (empty($transactions['rows'])): ?><tr><td colspan="8" class="pms-table__empty">No transactions found for the selected filters.</td></tr><?php endif; ?>
          </tbody>
        </table>
      </div>
      <?= pmsUiPager($transactions['pagination'], $pagerLink, [10, 25, 50], 'Collection transaction pages') ?>
    </section>

    <section class="pms-panel pms-no-print" id="reportExport">
      <div class="pms-panel__head">
        <h2 class="pms-panel__title"><i class="ti ti-file-description" aria-hidden="true"></i>Official Academic &amp; Fiscal Report Generation</h2>
        <div class="pms-head__actions">
          <button class="btn btn-outline-secondary" type="button" data-pms-print><i class="ti ti-printer me-1" aria-hidden="true"></i>Print / Save as PDF</button>
          <?php if ($canExportReport): ?><a class="btn btn-primary" href="<?= BASE_URL ?>/modules/payment/api/export-accounting-collections.php?<?= $esc(http_build_query($exportQuery)) ?>"><i class="ti ti-file-spreadsheet me-1" aria-hidden="true"></i>Export Excel (XLSX)</a><?php endif; ?>
        </div>
      </div>
      <div class="pms-panel__body">
        <div class="pms-tiles">
          <?php foreach ([
              ['ti-calendar', 'Daily Collection Summary', "Today's verified collections across all payment methods.", $reportLink(['period' => 'today', 'start_date' => null, 'end_date' => null, 'payment_method' => null, 'payment_channel' => null, 'payment_status' => 'Verified'])],
              ['ti-cash-register', 'Cashier Daily Collections', "Today's verified walk-in payments from the cashier desk.", $reportLink(['period' => 'today', 'start_date' => null, 'end_date' => null, 'payment_method' => 'Walk-in', 'payment_channel' => null, 'payment_status' => 'Verified'])],
              ['ti-qrcode', 'PayMongo Collections', 'Verified PayMongo QR Ph payments in the selected period.', $reportLink(['payment_method' => 'Online', 'payment_channel' => null, 'payment_status' => 'Verified'])],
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
        <p class="pms-note mb-0">The Excel export contains verified collections for the period and filters above. Generated <?= $esc((new DateTimeImmutable((string) ($report['generated_at'] ?? 'now')))->setTimezone(new DateTimeZone('Asia/Manila'))->format('M j, Y g:i A')) ?> PHT.</p>
      </div>
    </section>
  <?php endif; ?>
</main>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
