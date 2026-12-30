<?php
declare(strict_types=1);

/**
 * Filtered Collection & Payment History Ledger — Native PDF Report (`application/pdf`).
 *
 * Reads the exact same PaymentHistoryService, official rules, and InnoDB REPEATABLE READ snapshot
 * as Collection & Financial Reports and export-history.php.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
if (!defined('PAYMENT_DB_SAFE_FAILURE')) define('PAYMENT_DB_SAFE_FAILURE', true);
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/PaymentMoney.php';
require_once __DIR__ . '/../includes/PaymentHistoryService.php';
require_once __DIR__ . '/../includes/PaymentExportSnapshot.php';
require_once __DIR__ . '/../includes/PaymentReportFormatter.php';
require_once __DIR__ . '/../includes/SimplePdfReportWriter.php';

requireAuth();
$cashierHistoryMode = getCurrentUserRoleKey() === 'cashier';
requirePaymentPermission($cashierHistoryMode ? 'payment.walkin_history' : 'ledger.export');
logActivity('data_export', 'Exported payment collection PDF report', 'payment');

$filters = [
    'search' => trim((string) ($_GET['search'] ?? '')),
    'status' => (string) ($_GET['status'] ?? ''),
    'channel' => (string) ($_GET['channel'] ?? ''),
    'date_range' => (string) ($_GET['date_range'] ?? ''),
    'processed_by' => (string) ($_GET['processed_by'] ?? ''),
    'category_id' => (string) ($_GET['category_id'] ?? ''),
    'date_from' => (string) ($_GET['date_from'] ?? ''),
    'date_to' => (string) ($_GET['date_to'] ?? ''),
    'academic_year' => (string) ($_GET['academic_year'] ?? ''),
    'semester' => (string) ($_GET['semester'] ?? ''),
    'payment_method' => (string) ($_GET['payment_method'] ?? ''),
    'review' => (string) ($_GET['review'] ?? ''),
];
if ($filters['status'] === 'attention') {
    $filters['status'] = '';
    $filters['review'] = '1';
}

$sort = (string) ($_GET['sort'] ?? 'date');
$dir = strtoupper((string) ($_GET['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
$allowedSort = ['date', 'amount', 'status', 'channel', 'reference', 'student', 'total'];
if (!in_array($sort, $allowedSort, true)) {
    $sort = 'date';
}

$inline = (string) ($_GET['disposition'] ?? '') === 'inline';
$snapshotTables = ['payments', 'students', 'billing', 'payment_allocations', 'billing_items', 'fees'];

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Payment database is unavailable.');
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if ($filters['date_from'] !== '' && $filters['date_to'] !== '' && $filters['date_from'] > $filters['date_to']) {
        http_response_code(422);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Date From must not be later than Date To.';
        exit;
    }

    PaymentExportSnapshot::begin($pdo, $snapshotTables);
    $nowPht = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $generatedDisplay = $nowPht->format('M j, Y g:i A') . ' PHT';
    $preparedBy = getCurrentUserName() ?: 'Authorized Staff';
    $preparedRole = ucwords(str_replace('_', ' ', getCurrentUserRoleKey()));

    $historyService = new PaymentHistoryService($pdo, $cashierHistoryMode ? (int) getCurrentUserId() : null);
    $matchingCount = $historyService->getTotalPaymentsCount($filters);
    $summary = $historyService->getPaymentSummary($filters);
    $categoryTotals = $historyService->getCategoryTotals($filters);
    $methodCounts = $historyService->getMethodCounts($filters);
    $filterOptions = $historyService->getFilterOptions();
    $categoryName = '';
    foreach ($filterOptions['categories'] as $catRow) {
        if ((int) ($filters['category_id'] ?: 0) === (int) $catRow['category_id']) {
            $categoryName = (string) $catRow['category_name'];
            break;
        }
    }

    // Cap PDF transaction detail to 2,500 rows for bounded rendering speed while preserving full authoritative summary KPIs
    $pdfRowLimit = 2500;
    $cursor = $historyService->getExportCursor($filters, $sort, $dir);
    $records = [];
    $truncated = false;
    while ($row = $cursor->fetch(PDO::FETCH_ASSOC)) {
        if (count($records) >= $pdfRowLimit) {
            $truncated = true;
            break;
        }
        $records[] = $row;
    }
    $cursor->closeCursor();

    $feeCategoryByPayment = [];
    $paymentIds = array_map(static fn (array $r): int => (int) ($r['payment_id'] ?? 0), $records);
    foreach (array_chunk(array_values(array_filter($paymentIds)), 500) as $chunk) {
        $allocMap = $historyService->getAllocationsByPaymentIds($chunk);
        foreach ($allocMap as $pid => $items) {
            $cats = [];
            foreach ($items as $it) {
                $lbl = trim((string) ($it['category_name'] ?: $it['fee_name'] ?: ''));
                if ($lbl !== '' && !in_array($lbl, $cats, true)) {
                    $cats[] = $lbl;
                }
            }
            $feeCategoryByPayment[(int) $pid] = implode(', ', $cats);
        }
    }

    $verifierNames = PaymentReportFormatter::resolveCoreUserNames(
        array_map(static fn (array $r): int => (int) ($r['verified_by'] ?? 0), $records)
    );
    $pdo->commit();

    $pdf = new SimplePdfReportWriter('L');
    $metaPairs = PaymentReportFormatter::describeHistoryFilters($filters, $categoryName);
    $metaPairs[] = ['Matching Records', number_format($matchingCount) . ($truncated ? ' (PDF shows first ' . number_format($pdfRowLimit) . '; use Excel for full dump)' : ' (Complete Snapshot)')];
    $metaPairs[] = ['Currency & Timezone', 'Philippine Peso (PHP) | Asia/Manila (UTC+8)'];

    $pdf->addHeader(
        $cashierHistoryMode ? 'Cashier Payment History Report' : 'Collection & Payment Ledger Report',
        'Authoritative academic payment allocations and transaction register (exact centavos)',
        $metaPairs,
        $generatedDisplay,
        $preparedBy
    );

    $summaryTotalC = PaymentReportFormatter::centavos($summary['total_collections'] ?? '0.00');
    $pdf->addKpiCards([
        [
            'label' => 'Total Verified Collections',
            'value' => PaymentReportFormatter::phpCurrencyFromCentavos($summaryTotalC),
            'sub' => 'Net official applied allocations',
            'tone' => 'success',
        ],
        [
            'label' => 'Total Transactions',
            'value' => number_format((int) ($summary['total_transactions'] ?? $matchingCount)),
            'sub' => 'Matching active report filters',
            'tone' => 'navy',
        ],
        [
            'label' => 'Successful & Posted',
            'value' => number_format((int) ($summary['successful_transactions'] ?? 0)),
            'sub' => 'Confirmed & allocated payments',
            'tone' => 'success',
        ],
        [
            'label' => 'For Reconciliation',
            'value' => number_format((int) ($summary['review_transactions'] ?? 0)),
            'sub' => 'Pending, unrecorded, or non-official',
            'tone' => ((int) ($summary['review_transactions'] ?? 0)) > 0 ? 'danger' : 'navy',
        ],
    ]);

    // Section 1: Fee Category Breakdown
    $pdf->addSectionTitle('1. Collections Breakdown by Fee Category', 'Official verified academic allocations grouped by fee category');
    $catTableRows = [];
    $catSumC = 0;
    foreach ($categoryTotals as $cRow) {
        $cVal = PaymentReportFormatter::centavos($cRow['total'] ?? '0.00');
        $catSumC += $cVal;
        $catTableRows[] = [
            (string) ($cRow['label'] ?? 'Uncategorized'),
            PaymentReportFormatter::phpCurrencyFromCentavos($cVal),
            PaymentReportFormatter::percentOf($cVal, $summaryTotalC),
        ];
    }
    $pdf->addTable(
        [
            ['label' => 'Fee Category', 'width' => 55, 'align' => 'L'],
            ['label' => 'Collected Amount', 'width' => 25, 'align' => 'R'],
            ['label' => 'Share of Total', 'width' => 20, 'align' => 'R'],
        ],
        $catTableRows,
        ['TOTAL BY FEE CATEGORY', PaymentReportFormatter::phpCurrencyFromCentavos($catSumC), $summaryTotalC > 0 ? '100.0%' : '0.0%'],
        'No verified fee category allocations in selected filter scope.'
    );

    // Section 2: Payment Method Breakdown
    $pdf->addSectionTitle('2. Transactions Summary by Payment Method', 'Walk-In Cashier, PayMongo Online, and AUB Bank Transfer counts');
    $mRows = [];
    $mTotal = 0;
    foreach (['Walk-in' => 'Cashier Desk (Walk-In Cash)', 'Online' => 'PayMongo Online (QR Ph / E-Wallet)', 'Bank Transfer' => 'AUB Bank Transfer'] as $mKey => $mLbl) {
        $cnt = (int) ($methodCounts[$mKey] ?? 0);
        $mTotal += $cnt;
        $mRows[] = [$mLbl, number_format($cnt), PaymentReportFormatter::percentOf($cnt, max(1, (int) ($summary['total_transactions'] ?? 0)))];
    }
    $pdf->addTable(
        [
            ['label' => 'Payment Method', 'width' => 55, 'align' => 'L'],
            ['label' => 'Transactions', 'width' => 25, 'align' => 'R'],
            ['label' => 'Share', 'width' => 20, 'align' => 'R'],
        ],
        $mRows,
        ['TOTAL MATCHING TRANSACTIONS', number_format($mTotal), '100.0%']
    );

    // Section 3: Detailed Transactions Register
    $pdf->addSectionTitle(
        '3. Payment Transactions Register',
        'Detailed chronological register matching active filters (' . number_format(count($records)) . ' of ' . number_format($matchingCount) . ' rows)'
    );

    $txRows = [];
    $sumAppliedC = 0;
    $sumHeaderC = 0;
    foreach ($records as $idx => $pay) {
        $pid = (int) ($pay['payment_id'] ?? 0);
        $hasApplied = $pay['applied_amount'] !== null && $pay['applied_amount'] !== '';
        $appliedC = $hasApplied ? PaymentReportFormatter::centavos($pay['applied_amount']) : 0;
        if ($hasApplied) {
            $sumAppliedC += $appliedC;
        }
        $headerC = PaymentReportFormatter::centavos($pay['amount'] ?? '0.00');
        $sumHeaderC += $headerC;

        $refDisplay = trim((string) ($pay['receipt_number'] ?: $pay['reference_number'] ?: ('#' . $pid)));
        $termText = trim((string) ($pay['academic_year'] ?? '') . ' ' . (string) ($pay['semester'] ?? ''));
        $vid = (int) ($pay['verified_by'] ?? 0);
        $vName = $vid > 0 ? ($verifierNames[$vid] ?? ('Staff #' . $vid)) : '-';

        $txRows[] = [
            (string) ($idx + 1),
            substr((string) ($pay['recorded_at'] ?? ''), 0, 16),
            $refDisplay,
            trim((string) ($pay['student_number'] ?? '') . ' ' . (string) ($pay['full_name'] ?? '')),
            $termText !== '' ? $termText : '-',
            $feeCategoryByPayment[$pid] ?: '-',
            (string) ($pay['payment_channel'] ?? $pay['payment_method'] ?? ''),
            $hasApplied ? PaymentReportFormatter::phpCurrencyFromCentavos($appliedC) : 'PHP 0.00',
            PaymentReportFormatter::phpCurrencyFromCentavos($headerC),
            PaymentReportFormatter::collectionStatusLabel($pay),
            $vName,
        ];
    }

    $pdf->addTable(
        [
            ['label' => '#', 'width' => 4, 'align' => 'R'],
            ['label' => 'Date / Time', 'width' => 11, 'align' => 'L'],
            ['label' => 'OR / Ref No.', 'width' => 12, 'align' => 'L'],
            ['label' => 'Student', 'width' => 17, 'align' => 'L'],
            ['label' => 'Term', 'width' => 9, 'align' => 'L'],
            ['label' => 'Fee Categories', 'width' => 13, 'align' => 'L'],
            ['label' => 'Channel', 'width' => 8, 'align' => 'L'],
            ['label' => 'Applied Amt', 'width' => 10, 'align' => 'R'],
            ['label' => 'Header Amt', 'width' => 9, 'align' => 'R'],
            ['label' => 'Status', 'width' => 10, 'align' => 'L'],
            ['label' => 'Verified By', 'width' => 9, 'align' => 'L'],
        ],
        $txRows,
        [
            '', 'GRAND TOTAL', number_format(count($records)) . ' rows', '', '', '', '',
            PaymentReportFormatter::phpCurrencyFromCentavos($sumAppliedC),
            PaymentReportFormatter::phpCurrencyFromCentavos($sumHeaderC),
            'Net: ' . PaymentReportFormatter::phpCurrencyFromCentavos($summaryTotalC),
            '',
        ],
        'No payment transactions match the selected filters.'
    );

    $pdf->addSignatoryBlock($preparedBy, $preparedRole);
    $pdf->download('bcp-collection-report-' . $nowPht->format('Ymd-His') . '.pdf', $inline);
} catch (Throwable $e) {
    if (isset($cursor) && $cursor instanceof PDOStatement) {
        $cursor->closeCursor();
    }
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Collection PDF generation failed: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Unable to generate the PDF report. Please try again.';
    }
}
