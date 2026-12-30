<?php
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentReportingScope.php';
require_once __DIR__ . '/../../includes/CashierReportingPeriod.php';
require_once __DIR__ . '/../../includes/PaymentMoney.php';

requireAuth();
requirePaymentPermission('payment.walkin_history');
$cashierId = (int) getCurrentUserId();
$filters = [
    'search' => trim((string) ($_GET['search'] ?? '')),
    'status' => (string) ($_GET['status'] ?? ''),
    'channel' => (string) ($_GET['channel'] ?? ''),
    'date_range' => (string) ($_GET['date_range'] ?? ''),
    'period_month' => (string) ($_GET['period_month'] ?? ''),
    'period_year' => (string) ($_GET['period_year'] ?? ''),
];
smsLogStudentRecordView($filters['search'], 'Transaction history search');
$allowedPageSizes = [10, 25, 50, 100];
$requestedPageSize = filter_var($_GET['per_page'] ?? 10, FILTER_VALIDATE_INT);
$pageSize = in_array($requestedPageSize, $allowedPageSizes, true) ? $requestedPageSize : 10;
$historyPage = max(1, (int) ($_GET['page'] ?? 1));
$totalRows = 0;
$totalPages = 1;
$reportingNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$availableYears = range((int) $reportingNow->format('Y'), max(2000, (int) $reportingNow->format('Y') - 10));
$rows = [];
$error = '';

try {
    $official = PaymentReportingScope::officialCondition('p');
    $where = ['1=1'];
    $params = [$cashierId, $cashierId];
    if (in_array($filters['date_range'], ['today','week','month','year'], true)) {
        $selectedRange = CashierReportingPeriod::resolve($filters['date_range'], null, $filters['period_month'] !== '' ? $filters['period_month'] : null, $filters['period_year'] !== '' ? $filters['period_year'] : null);
        $where[] = 'h.recorded_at >= ? AND h.recorded_at < ?';
        $params[] = CashierReportingPeriod::sql($selectedRange['current_start']);
        $params[] = CashierReportingPeriod::sql($selectedRange['current_end_exclusive']);
    }
    if ($filters['search'] !== '') {
        $where[] = '(h.student_number LIKE ? OR h.full_name LIKE ? OR h.receipt LIKE ? OR h.reference LIKE ? OR h.details LIKE ?)';
        $needle = '%' . $filters['search'] . '%';
        array_push($params, $needle, $needle, $needle, $needle, $needle);
    }
    if (in_array($filters['status'], ['Verified','Completed','Partially Refunded','Voided / Refunded'], true)) {
        $where[] = 'h.status=?'; $params[] = $filters['status'];
    }
    if ($filters['channel'] !== '' && $filters['channel'] !== 'Cash') $where[] = '1=0';

    $hasVoidTables = false;
    try {
        $vtStmt = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('cashier_sale_voids','cash_sale_line_reversals')");
        $hasVoidTables = (int) ($vtStmt ? $vtStmt->fetchColumn() : 0) === 2;
    } catch (Throwable) {
        $hasVoidTables = false;
    }
    $saleVoidJoin = $hasVoidTables
        ? "LEFT JOIN (
                SELECT r.original_cash_sale_id, SUM(r.refunded_line_total) AS refunded_total
                FROM cash_sale_line_reversals r
                JOIN cashier_sale_voids v ON v.cashier_sale_void_id = r.cashier_sale_void_id
                WHERE v.status = 'Completed'
                GROUP BY r.original_cash_sale_id
           ) sale_voids ON sale_voids.original_cash_sale_id = cs.cash_sale_id"
        : '';
    $saleNetExpr = $hasVoidTables
        ? 'GREATEST(cs.total_amount - COALESCE(MAX(sale_voids.refunded_total), 0.00), 0.00)'
        : 'cs.total_amount';
    $saleRefundedExpr = $hasVoidTables
        ? 'COALESCE(MAX(sale_voids.refunded_total), 0.00)'
        : '0.00';
    $saleStatusExpr = $hasVoidTables
        ? "CASE
                WHEN COALESCE(MAX(sale_voids.refunded_total), 0.00) <= 0 THEN 'Completed'
                WHEN GREATEST(cs.total_amount - COALESCE(MAX(sale_voids.refunded_total), 0.00), 0.00) <= 0 THEN 'Voided / Refunded'
                ELSE 'Partially Refunded'
           END"
        : 'cs.sale_status';

    $filteredSql = "SELECT * FROM (
        SELECT p.verified_at AS recorded_at, p.payment_id AS record_id, 'Academic Payment' AS transaction_type,
            COALESCE(p.receipt_number,p.reference_number) AS receipt, p.reference_number AS reference,
            s.student_number, s.full_name, COALESCE(aa.allocated_total,0) AS total, p.payment_status AS status,
            aa.details, p.amount AS header_amount, 0.00 AS refunded_total,
            (p.amount-COALESCE(aa.allocated_total,0)) AS amount_difference,
            IF(aa.payment_id IS NULL OR p.amount<>COALESCE(aa.allocated_total,0),1,0) AS allocation_mismatch,
            b.academic_year, b.semester, b.billing_type
        FROM payments p JOIN students s ON s.student_id=p.student_id
        LEFT JOIN billing b ON b.billing_id=p.billing_id
        LEFT JOIN (
            SELECT pa.payment_id, SUM(pa.allocated_amount) AS allocated_total,
                CONVERT(GROUP_CONCAT(DISTINCT fc.category_name ORDER BY fc.category_name SEPARATOR ', ') USING utf8mb4) COLLATE utf8mb4_general_ci AS details
            FROM payment_allocations pa
            LEFT JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id
            LEFT JOIN fees f ON f.fee_id=bi.fee_id
            LEFT JOIN fee_categories fc ON fc.category_id=f.category_id
            GROUP BY pa.payment_id
        ) aa ON aa.payment_id=p.payment_id
        WHERE p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash' AND p.verified_by=? AND p.verified_at IS NOT NULL AND {$official}
        UNION ALL
        SELECT cs.sold_at, cs.cash_sale_id, 'School Sale', cs.receipt_number, NULL AS reference,
            s.student_number, s.full_name, {$saleNetExpr}, {$saleStatusExpr},
            CONVERT(GROUP_CONCAT(csi.item_name_snapshot ORDER BY csi.cash_sale_line_id SEPARATOR ', ') USING utf8mb4) COLLATE utf8mb4_general_ci,
            cs.total_amount, {$saleRefundedExpr}, 0, 0,
            cs.academic_year_snapshot, NULL, 'School Sale'
        FROM cash_sales cs JOIN students s ON s.student_id=cs.student_id
        JOIN cash_sale_items csi ON csi.cash_sale_id=cs.cash_sale_id
        {$saleVoidJoin}
        WHERE cs.cashier_id=? AND cs.sale_status='Completed'
        GROUP BY cs.cash_sale_id
    ) h WHERE " . implode(' AND ', $where);
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM (' . $filteredSql . ') filtered_cashier_history');
    $countStmt->execute($params);
    $totalRows = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRows / $pageSize));
    $historyPage = min($historyPage, $totalPages);
    $stmt = $pdo->prepare($filteredSql . ' ORDER BY h.recorded_at DESC, h.record_id DESC LIMIT ? OFFSET ?');
    foreach ($params as $index => $value) $stmt->bindValue($index + 1, $value);
    $stmt->bindValue(count($params) + 1, $pageSize, PDO::PARAM_INT);
    $stmt->bindValue(count($params) + 2, ($historyPage - 1) * $pageSize, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { error_log('Cashier history query failed: ' . $e->getMessage()); $error = 'Cashier transaction history is temporarily unavailable.'; }

$renderPagination = static function (string $label) use ($historyPage, $totalPages, $filters, $pageSize): void {
    if ($totalPages <= 1) return;
    $href = static function (int $page) use ($filters, $pageSize): string {
        return '?' . htmlspecialchars(http_build_query(array_merge($filters, ['per_page' => $pageSize, 'page' => $page])), ENT_QUOTES, 'UTF-8');
    };
    $pageLink = static function (int $page, string $label, bool $current = false, ?string $ariaLabel = null) use ($href): string {
        $ariaCurrent = $current ? ' aria-current="page"' : '';
        $accessibleLabel = $ariaLabel !== null ? ' aria-label="' . htmlspecialchars($ariaLabel, ENT_QUOTES, 'UTF-8') . '"' : '';
        $classes = 'page-item' . ($current ? ' active' : '');
        return '<li class="' . $classes . '"><a class="page-link" href="' . $href($page) . '"' . $ariaCurrent . $accessibleLabel . '>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a></li>';
    };
    $disabledArrow = static function (string $label, string $symbol): string {
        return '<li class="page-item disabled"><span class="page-link" aria-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '" aria-disabled="true">' . htmlspecialchars($symbol, ENT_QUOTES, 'UTF-8') . '</span></li>';
    };
    echo '<nav class="payment-pagination" aria-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"><ul class="pagination pagination-sm mb-0">';
    echo $historyPage > 1 ? $pageLink($historyPage - 1, '‹ Previous', false, 'Previous page') : $disabledArrow('Previous page', '‹ Previous');
    $startPage = max(1, $historyPage - 2);
    $endPage = min($totalPages, $historyPage + 2);
    if ($startPage > 1) {
        echo $pageLink(1, '1');
        if ($startPage > 2) echo '<li class="page-item disabled" aria-hidden="true"><span class="page-link">…</span></li>';
    }
    for ($page = $startPage; $page <= $endPage; $page++) echo $pageLink($page, (string) $page, $page === $historyPage);
    if ($endPage < $totalPages) {
        if ($endPage < $totalPages - 1) echo '<li class="page-item disabled" aria-hidden="true"><span class="page-link">…</span></li>';
        echo $pageLink($totalPages, (string) $totalPages);
    }
    echo $historyPage < $totalPages ? $pageLink($historyPage + 1, 'Next ›', false, 'Next page') : $disabledArrow('Next page', 'Next ›');
    echo '</ul></nav>';
};

$pageTitle = 'Transactions';
$activeModule = 'payment';
$activePage = 'cashier/walk-in-transaction-history';
$extraHeadCss = [
    BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9',
    BASE_URL . '/modules/payment/assets/css/cashier/cashier-transaction-history.css?v=2',
];
$breadcrumbs = [['label'=>'Payment Management','url'=>BASE_URL.'/modules/payment/index.php'],['label'=>$pageTitle,'url'=>null]];
$exportUrl = BASE_URL . '/modules/payment/api/export-cashier-history.php?' . http_build_query($filters);
$exportPdfUrl = BASE_URL . '/modules/payment/api/export-cashier-history-pdf.php?' . http_build_query($filters);
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/layout-start.php';
?>
<?php renderBreadcrumbs($breadcrumbs); ?>
<main class="container-fluid py-4 payment-page pms-ui accounting-dashboard">
  <!-- Compact MIS/Stitch Header -->
  <header class="mgr-header">
    <div class="mgr-header__title-group">
      <span class="mgr-header__icon"><i class="ti ti-history" aria-hidden="true"></i></span>
      <div>
        <div class="mgr-header__title-row">
          <h1>Transactions</h1>
          <span class="mgr-code-pill">Cashier Scoped</span>
        </div>
        <p class="mgr-header__sub">Your completed academic cash payments and school sales only.</p>
      </div>
    </div>
    <div class="mgr-header__actions">
      <?php paymentUserGuideButton('cashier', 'walkin_history'); ?>
      <a class="btn btn-outline-danger btn-sm fw-semibold" href="<?= htmlspecialchars($exportPdfUrl, ENT_QUOTES, 'UTF-8') ?>">
        <i class="ti ti-file-type-pdf" aria-hidden="true"></i><span>Export PDF</span>
      </a>
      <a class="btn btn-outline-primary btn-sm fw-semibold" href="<?= htmlspecialchars($exportUrl, ENT_QUOTES, 'UTF-8') ?>">
        <i class="ti ti-file-spreadsheet" aria-hidden="true"></i><span>Export Excel</span>
      </a>
    </div>
  </header>

  <?php if ($error): ?>
    <section class="accounting-panel mb-4" role="status">
      <div class="mgr-modal-empty">
        <span class="mgr-modal-empty__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span>
        <h3>Transaction History Temporarily Unavailable</h3>
        <p><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
      </div>
    </section>
  <?php endif; ?>

  <form class="accounting-panel mb-4 payment-table-toolbar cashier-history-toolbar" method="get">
    <div class="cashier-history-filters">
      <div class="cashier-history-filter cashier-history-filter--search">
        <label for="historySearch">Search transactions</label>
        <div class="input-group input-group-sm">
          <span class="input-group-text" aria-hidden="true"><i class="ti ti-search"></i></span>
          <input id="historySearch" class="form-control" name="search" value="<?= htmlspecialchars($filters['search'], ENT_QUOTES, 'UTF-8') ?>" placeholder="Student, receipt, category, or item">
        </div>
      </div>
      <div class="cashier-history-filter"><label for="historyPeriod">Period</label><select class="form-select form-select-sm" id="historyPeriod" name="date_range"><option value="">All dates</option><?php foreach (['today' => 'Today', 'week' => 'This Week', 'month' => 'This Month', 'year' => 'This Year'] as $key => $label): ?><option value="<?= $key ?>" <?= $filters['date_range'] === $key ? 'selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select></div>
      <div class="cashier-history-filter" id="historyMonthWrap"><label for="historyMonth">Month</label><select class="form-select form-select-sm" id="historyMonth" name="period_month"><?php for ($m = 1; $m <= 12; $m++): ?><option value="<?= $m ?>" <?= ((int) ($filters['period_month'] ?: $reportingNow->format('n')) === $m) ? 'selected' : '' ?>><?= htmlspecialchars(DateTimeImmutable::createFromFormat('!m', (string) $m)->format('F')) ?></option><?php endfor; ?></select></div>
      <div class="cashier-history-filter" id="historyYearWrap"><label for="historyYear">Year</label><select class="form-select form-select-sm" id="historyYear" name="period_year"><?php $selectedYear = (int) ($filters['period_year'] ?: $reportingNow->format('Y')); if (!in_array($selectedYear, $availableYears, true)) array_unshift($availableYears, $selectedYear); foreach ($availableYears as $year): ?><option value="<?= $year ?>" <?= $selectedYear === $year ? 'selected' : '' ?>><?= $year ?></option><?php endforeach; ?></select></div>
      <div class="cashier-history-filter"><label for="historyStatus">Status</label><select class="form-select form-select-sm" id="historyStatus" name="status"><option value="">All completed</option><option value="Verified" <?= $filters['status'] === 'Verified' ? 'selected' : '' ?>>Academic verified</option><option value="Completed" <?= $filters['status'] === 'Completed' ? 'selected' : '' ?>>School sale completed</option><option value="Partially Refunded" <?= $filters['status'] === 'Partially Refunded' ? 'selected' : '' ?>>Partially Refunded</option><option value="Voided / Refunded" <?= $filters['status'] === 'Voided / Refunded' ? 'selected' : '' ?>>Voided / Refunded</option></select></div>
      <div class="cashier-history-filter"><label for="historyChannel">Payment method</label><select class="form-select form-select-sm" id="historyChannel" name="channel"><option value="">Cash only</option><option value="Cash" <?= $filters['channel'] === 'Cash' ? 'selected' : '' ?>>Cash</option></select></div>
      <div class="cashier-history-filter cashier-history-filter--page-size"><label for="historyPageSize">Rows per page</label><select class="form-select form-select-sm" id="historyPageSize" name="per_page"><?php foreach ($allowedPageSizes as $size): ?><option value="<?= $size ?>" <?= $pageSize === $size ? 'selected' : '' ?>><?= $size ?> rows</option><?php endforeach; ?></select></div>
      <div class="cashier-history-filter cashier-history-filter--actions"><button class="btn btn-primary btn-sm"><i class="ti ti-adjustments" aria-hidden="true"></i><span>Apply filters</span></button><a class="btn btn-outline-secondary btn-sm" href="walk-in-transaction-history.php"><i class="ti ti-rotate-2" aria-hidden="true"></i><span>Reset</span></a></div>
    </div>
  </form>

  <div class="cashier-history-results mb-3">
    <p class="small text-muted mb-0">Showing <strong><?= $totalRows ? (($historyPage - 1) * $pageSize + 1) : 0 ?>–<?= min($historyPage * $pageSize, $totalRows) ?></strong> of <strong><?= number_format($totalRows) ?></strong> transactions</p>
    <?php $renderPagination('Transaction history pages'); ?>
  </div>

  <section class="accounting-panel payment-operational-table" aria-label="Cashier completed transactions">
    <div class="table-responsive mgr-desktop-table">
      <table class="table table-hover align-middle mb-0">
        <thead>
          <tr>
            <th>Date / Time</th>
            <th>OR / Reference</th>
            <th>Student</th>
            <th>Type</th>
            <th>Category / Items</th>
            <th>Academic Context</th>
            <th class="text-end">Amount</th>
            <th class="text-end">Action</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$rows): ?>
            <tr>
              <td colspan="8">
                <div class="mgr-modal-empty">
                  <span class="mgr-modal-empty__icon"><i class="ti ti-receipt-off" aria-hidden="true"></i></span>
                  <h3>No Transactions Found</h3>
                  <p>No cashier transactions match the selected filters.</p>
                </div>
              </td>
            </tr>
          <?php endif; ?>
          <?php
          $fmtPesoBare = static function (mixed $val): string {
              return str_replace('₱', '', PaymentMoney::formatPeso((string) ($val ?? '0.00')));
          };
          foreach ($rows as $row):
            $receiptUrl = $row['transaction_type'] === 'School Sale' ? 'print-receipt.php?cash_sale_id=' . (int) $row['record_id'] : 'print-receipt.php?payment_id=' . (int) $row['record_id'];
            $allocationMismatch = (int) $row['allocation_mismatch'] === 1;
            $typeTone = $row['transaction_type'] === 'School Sale' ? 'is-info' : 'is-neutral';
            $refundedCents = PaymentMoney::signedCentavosFromDecimal((string) ($row['refunded_total'] ?? '0.00'));
            $rowStatus = (string) ($row['status'] ?? 'Completed');
            $statusTone = match ($rowStatus) {
                'Voided / Refunded' => 'is-danger',
                'Partially Refunded' => 'is-warning',
                default => 'is-success',
            };
          ?>
            <tr>
              <td><span class="payment-table-primary mgr-tabular"><?= htmlspecialchars($row['recorded_at']) ?></span></td>
              <td class="payment-table-primary fw-semibold text-primary mgr-tabular"><?= htmlspecialchars($row['receipt']) ?></td>
              <td>
                <span class="payment-table-primary"><?= htmlspecialchars($row['full_name']) ?></span>
                <small class="payment-table-secondary d-block mgr-tabular"><?= htmlspecialchars($row['student_number']) ?></small>
              </td>
              <td>
                <span class="mgr-status-pill <?= $typeTone ?>"><?= htmlspecialchars($row['transaction_type']) ?></span>
                <span class="mgr-status-pill <?= $statusTone ?> d-inline-block mt-1"><?= htmlspecialchars($rowStatus) ?></span>
              </td>
              <td class="payment-table-secondary"><?= htmlspecialchars($row['details'] ?: '—') ?></td>
              <td>
                <span class="payment-table-primary"><?= htmlspecialchars(trim(($row['academic_year'] ?: '') . ' ' . ($row['semester'] ?: '')) ?: '—') ?></span>
                <small class="payment-table-secondary d-block"><?= htmlspecialchars($row['billing_type'] ?: '') ?></small>
              </td>
              <td class="payment-table-money">₱<?= htmlspecialchars($fmtPesoBare($row['total']), ENT_QUOTES, 'UTF-8') ?><?php if ($refundedCents > 0): ?><small class="d-block text-muted mt-1">Gross: <?= htmlspecialchars(PaymentMoney::formatPeso((string) $row['header_amount']), ENT_QUOTES, 'UTF-8') ?> · Refunded: -<?= htmlspecialchars(PaymentMoney::formatPeso((string) $row['refunded_total']), ENT_QUOTES, 'UTF-8') ?></small><?php endif; ?><?php if ($allocationMismatch): ?><small class="d-block text-danger mt-1"><span class="mgr-status-pill is-danger">Allocation mismatch</span><br>Header: <?= htmlspecialchars(PaymentMoney::formatPeso((string) $row['header_amount']), ENT_QUOTES, 'UTF-8') ?><br>Allocated: <?= htmlspecialchars(PaymentMoney::formatPeso((string) $row['total']), ENT_QUOTES, 'UTF-8') ?><br>Difference: <?= htmlspecialchars(PaymentMoney::formatPeso((string) $row['amount_difference']), ENT_QUOTES, 'UTF-8') ?></small><?php endif; ?></td>
              <td class="text-end">
                <div class="payment-table-actions">
                  <a class="btn btn-sm btn-outline-primary" title="Print receipt" aria-label="Print receipt" target="_blank" rel="noopener" href="<?= $receiptUrl ?>"><i class="ti ti-printer" aria-hidden="true"></i></a>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <div id="cashierHistoryMobile" class="mgr-mobile-cards" aria-label="Cashier transactions mobile list">
      <?php if (!$rows): ?>
        <div class="mgr-modal-empty">
          <span class="mgr-modal-empty__icon"><i class="ti ti-receipt-off" aria-hidden="true"></i></span>
          <h3>No Transactions Found</h3>
          <p>No cashier transactions match the selected filters.</p>
        </div>
      <?php else: foreach ($rows as $row):
        $receiptUrl = $row['transaction_type'] === 'School Sale' ? 'print-receipt.php?cash_sale_id=' . (int) $row['record_id'] : 'print-receipt.php?payment_id=' . (int) $row['record_id'];
        $typeTone = $row['transaction_type'] === 'School Sale' ? 'is-info' : 'is-neutral';
        $refundedCents = PaymentMoney::signedCentavosFromDecimal((string) ($row['refunded_total'] ?? '0.00'));
        $rowStatus = (string) ($row['status'] ?? 'Completed');
        $statusTone = match ($rowStatus) {
            'Voided / Refunded' => 'is-danger',
            'Partially Refunded' => 'is-warning',
            default => 'is-success',
        };
      ?>
        <div class="mgr-mobile-card">
          <div class="mgr-mobile-card__row">
            <strong class="text-primary mgr-tabular"><?= htmlspecialchars($row['receipt']) ?></strong>
            <span class="mgr-status-pill <?= $typeTone ?>"><?= htmlspecialchars($row['transaction_type']) ?></span>
          </div>
          <div class="fw-semibold mt-1"><?= htmlspecialchars($row['full_name']) ?> <small class="text-muted mgr-tabular">(<?= htmlspecialchars($row['student_number']) ?>)</small></div>
          <div class="mgr-mobile-card__meta"><?= htmlspecialchars($row['recorded_at']) ?> · <?= htmlspecialchars($row['details'] ?: '—') ?></div>
          <div class="mgr-mobile-card__row mt-2">
            <div>
              <strong class="mgr-tabular"><?= htmlspecialchars(PaymentMoney::formatPeso((string) $row['total'], true), ENT_QUOTES, 'UTF-8') ?></strong>
              <span class="mgr-status-pill <?= $statusTone ?> ms-1"><?= htmlspecialchars($rowStatus) ?></span>
              <?php if ($refundedCents > 0): ?><small class="d-block text-muted">Gross: <?= htmlspecialchars(PaymentMoney::formatPeso((string) $row['header_amount']), ENT_QUOTES, 'UTF-8') ?> · Refunded: -<?= htmlspecialchars(PaymentMoney::formatPeso((string) $row['refunded_total']), ENT_QUOTES, 'UTF-8') ?></small><?php endif; ?>
            </div>
            <a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="<?= $receiptUrl ?>">
              <i class="ti ti-printer me-1" aria-hidden="true"></i>Receipt
            </a>
          </div>
        </div>
      <?php endforeach; endif; ?>
    </div>
  </section>

  <div class="cashier-history-footer mt-3">
    <p class="small text-muted mb-0">Page <?= $historyPage ?> of <?= $totalPages ?></p>
    <?php $renderPagination('Transaction history pages, bottom'); ?>
  </div>
</main>
<script>
(()=>{const period=document.getElementById('historyPeriod'),month=document.getElementById('historyMonthWrap'),year=document.getElementById('historyYearWrap');function update(){month.classList.toggle('d-none',period.value!=='month');year.classList.toggle('d-none',!['month','year'].includes(period.value));}period.addEventListener('change',update);update();})();
</script>
<?php paymentUserGuideDrawer('cashier', 'walkin_history'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
