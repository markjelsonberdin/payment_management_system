<?php
declare(strict_types=1);

/**
 * Filtered Collection & Payment History Ledger — Executive Multi-Sheet Excel (XLSX) Report.
 *
 * Uses the exact same PaymentHistoryService, official reporting rules, and InnoDB REPEATABLE READ
 * snapshot as Collection & Financial Reports and Payment History & Ledger.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
if (!defined('PAYMENT_DB_SAFE_FAILURE')) define('PAYMENT_DB_SAFE_FAILURE', true);
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/PaymentMoney.php';
require_once __DIR__ . '/../includes/PaymentHistoryService.php';
require_once __DIR__ . '/../includes/PaymentExportSnapshot.php';
require_once __DIR__ . '/../includes/PaymentReportFormatter.php';
require_once __DIR__ . '/../includes/SimpleXlsxWriter.php';

requireAuth();
$cashierHistoryMode = getCurrentUserRoleKey() === 'cashier';
requirePaymentPermission($cashierHistoryMode ? 'payment.walkin_history' : 'ledger.export');
logActivity('data_export', 'Exported formatted payment collection Excel report', 'payment');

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

$snapshotTables = ['payments', 'students', 'billing', 'payment_allocations', 'billing_items', 'fees'];
$exportedCount = 0;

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
    $snapshotStartedAt = $nowPht->format('Y-m-d H:i:s P');
    $generatedDisplay = $nowPht->format('M j, Y g:i A') . ' PHT';
    $preparedBy = getCurrentUserName() ?: 'Authorized Staff';

    $historyService = new PaymentHistoryService($pdo, $cashierHistoryMode ? (int) getCurrentUserId() : null);
    $matchingCount = $historyService->getTotalPaymentsCount($filters);
    if ($matchingCount + 12 > SimpleXlsxWriter::MAX_WORKSHEET_ROWS) {
        throw new RuntimeException('The matching ledger exceeds Excel\'s worksheet row limit. Narrow the filters to export it in separate ranges.');
    }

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

    // Fetch all matching records cleanly inside the repeatable-read snapshot
    $cursor = $historyService->getExportCursor($filters, $sort, $dir);
    $records = $cursor->fetchAll(PDO::FETCH_ASSOC);
    $cursor->closeCursor();
    $exportedCount = count($records);
    if ($exportedCount !== $matchingCount) {
        throw new RuntimeException('Export row count did not match the consistent snapshot.');
    }

    // Hydrate fee categories per payment (batch query in chunks of 500)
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

    // Hydrate verifier full names from Core DB
    $verifierNames = PaymentReportFormatter::resolveCoreUserNames(
        array_map(static fn (array $r): int => (int) ($r['verified_by'] ?? 0), $records)
    );

    $pdo->commit();

    // Compute exact-centavo column totals across exported rows
    $sumAppliedC = 0;
    $sumFeeC = 0;
    $sumHeaderC = 0;
    $sumCheckoutC = 0;
    $transactionRows = [];

    $transactionRows[] = ['type' => 'title', 'cells' => ['BESTLINK COLLEGE OF THE PHILIPPINES — PAYMENT COLLECTION & LEDGER REPORT'], 'merge' => 17];
    $transactionRows[] = ['type' => 'subtitle', 'cells' => ['Generated ' . $generatedDisplay . ' | Prepared by: ' . $preparedBy . ' | Matching Records: ' . (string) $matchingCount], 'merge' => 17];
    $transactionRows[] = ['type' => 'blank'];
    $transactionRows[] = [
        'type' => 'header',
        'cells' => [
            '#', 'Reporting Date', 'OR / Ref No.', 'Receipt No.', 'Student Number', 'Student Name',
            'Course', 'Academic Term', 'Fee Categories', 'Transaction Type', 'Payment Channel',
            'Applied Allocation (PHP)', 'Processing Fee (PHP)', 'Payment Header (PHP)',
            'Cash / Checkout (PHP)', 'Status', 'Verified By & Notes',
        ],
        'formats' => [
            'right', '', '', '', '', '', '', '', '', '', '',
            'money', 'money', 'money', 'money', '', '',
        ],
    ];

    $rowSeq = 0;
    foreach ($records as $pay) {
        $rowSeq++;
        $pid = (int) ($pay['payment_id'] ?? 0);
        $isOnline = in_array(strtolower((string) ($pay['payment_channel'] ?? $pay['payment_method'] ?? '')), ['gcash', 'maya', 'card', 'qrph', 'paymongo', 'visa', 'mastercard'], true);
        $allocatedC = ($pay['allocated_amount'] !== null && $pay['allocated_amount'] !== '')
            ? PaymentReportFormatter::centavos($pay['allocated_amount'])
            : 0;
        $hasApplied = $pay['applied_amount'] !== null && $pay['applied_amount'] !== '';
        $appliedC = $hasApplied ? PaymentReportFormatter::centavos($pay['applied_amount']) : 0;
        if ($hasApplied) {
            $sumAppliedC += $appliedC;
        }

        $feeStr = '';
        if ($pay['processing_fee'] !== null && $pay['processing_fee'] !== '') {
            $feeC = PaymentReportFormatter::centavos($pay['processing_fee']);
            $sumFeeC += $feeC;
            $feeStr = PaymentMoney::signedCentavosToDecimalString($feeC);
        }

        $headerC = PaymentReportFormatter::centavos($pay['amount'] ?? '0.00');
        $sumHeaderC += $headerC;
        $headerStr = PaymentMoney::signedCentavosToDecimalString($headerC);

        $checkoutStr = '';
        if ($isOnline && ($pay['payment_status'] ?? '') === 'Verified' && $pay['checkout_total'] !== null && $pay['checkout_total'] !== '') {
            $chkC = PaymentReportFormatter::centavos($pay['checkout_total']);
            $sumCheckoutC += $chkC;
            $checkoutStr = PaymentMoney::signedCentavosToDecimalString($chkC);
        } elseif (($pay['transaction_type'] ?? '') === 'Walk-in' && ($pay['payment_status'] ?? '') === 'Verified' && $pay['cash_received'] !== null && $pay['cash_received'] !== '') {
            $chkC = PaymentReportFormatter::centavos($pay['cash_received']);
            $sumCheckoutC += $chkC;
            $checkoutStr = PaymentMoney::signedCentavosToDecimalString($chkC);
        }

        $termText = trim((string) ($pay['academic_year'] ?? '') . ' ' . (string) ($pay['semester'] ?? ''));
        $catText = $feeCategoryByPayment[$pid] ?? '—';
        $statusLabel = PaymentReportFormatter::collectionStatusLabel($pay);
        $verifierId = (int) ($pay['verified_by'] ?? 0);
        $verifierLabel = $verifierId > 0 ? ($verifierNames[$verifierId] ?? ('Staff #' . $verifierId)) : '';
        $noteParts = [];
        if ($verifierLabel !== '') {
            $noteParts[] = 'Verified by: ' . $verifierLabel;
        }
        if (!$hasApplied && $allocatedC > 0) {
            $noteParts[] = 'Not counted: ' . PaymentMoney::signedCentavosToDecimalString($allocatedC) . ' on balance';
        }
        if (trim((string) ($pay['remarks'] ?? '')) !== '') {
            $noteParts[] = trim((string) $pay['remarks']);
        }
        if ((string) ($pay['gateway_environment'] ?? '') === 'test') {
            $noteParts[] = '[TEST MODE]';
        }

        $transactionRows[] = [
            'type' => 'data',
            'cells' => [
                $rowSeq,
                (string) ($pay['recorded_at'] ?? ''),
                (string) ($pay['reference_number'] ?? ''),
                (string) ($pay['receipt_number'] ?? ''),
                (string) ($pay['student_number'] ?? ''),
                (string) ($pay['full_name'] ?? ''),
                (string) ($pay['course'] ?? ''),
                $termText !== '' ? $termText : '—',
                $catText !== '' ? $catText : '—',
                (string) ($pay['transaction_type'] ?? ''),
                (string) ($pay['payment_channel'] ?? $pay['payment_method'] ?? ''),
                $hasApplied ? PaymentMoney::signedCentavosToDecimalString($appliedC) : '0.00',
                $feeStr !== '' ? $feeStr : '0.00',
                $headerStr,
                $checkoutStr !== '' ? $checkoutStr : '0.00',
                $statusLabel,
                implode(' | ', $noteParts),
            ],
            'formats' => [
                'int', '', '', '', '', '', '', '', '', '', '',
                'money', 'money', 'money', 'money', 'status', '',
            ],
        ];
    }

    // Grand Total Row
    $transactionRows[] = [
        'type' => 'total',
        'cells' => [
            '', 'GRAND TOTAL', (string) $matchingCount . ' record(s)', '', '', '', '', '', '', '', '',
            PaymentMoney::signedCentavosToDecimalString($sumAppliedC),
            PaymentMoney::signedCentavosToDecimalString($sumFeeC),
            PaymentMoney::signedCentavosToDecimalString($sumHeaderC),
            PaymentMoney::signedCentavosToDecimalString($sumCheckoutC),
            'OFFICIAL NET: ' . PaymentReportFormatter::decimal($summary['total_collections'] ?? '0.00'),
            '',
        ],
        'formats' => [
            '', '', '', '', '', '', '', '', '', '', '',
            'money', 'money', 'money', 'money', '', '',
        ],
    ];

    // Sheet 1: Executive Summary
    $summaryTotalC = PaymentReportFormatter::centavos($summary['total_collections'] ?? '0.00');
    $filterPairs = PaymentReportFormatter::describeHistoryFilters($filters, $categoryName);
    $summaryRows = [
        ['type' => 'title', 'cells' => ['BESTLINK COLLEGE OF THE PHILIPPINES'], 'merge' => 4],
        ['type' => 'subtitle', 'cells' => ['SMS2 Payment Management System — ' . ($cashierHistoryMode ? 'Cashier Payment History Report' : 'Collection & Payment Ledger Report')], 'merge' => 4],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['1. REPORT METADATA & APPLIED FILTERS'], 'merge' => 4],
        ['type' => 'meta', 'cells' => ['Generated At (PHT)', $generatedDisplay, 'Prepared By', $preparedBy]],
        ['type' => 'meta', 'cells' => [$filterPairs[0][0], $filterPairs[0][1], $filterPairs[1][0], $filterPairs[1][1]]],
        ['type' => 'meta', 'cells' => [$filterPairs[2][0], $filterPairs[2][1], $filterPairs[3][0], $filterPairs[3][1]]],
        ['type' => 'meta', 'cells' => [$filterPairs[4][0], $filterPairs[4][1], $filterPairs[5][0], $filterPairs[5][1]]],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['2. EXECUTIVE COLLECTION SUMMARY'], 'merge' => 4],
        ['type' => 'header', 'cells' => ['Metric', 'Value', 'Count / Share', 'Basis / Notes'], 'formats' => ['', 'money', 'int', '']],
        ['type' => 'data', 'cells' => ['Total Verified Collections (Net Applied)', PaymentReportFormatter::decimal($summary['total_collections'] ?? '0.00'), (int) ($summary['successful_transactions'] ?? 0), 'Official verified allocations net of posted reversals'], 'formats' => ['', 'money', 'int', '']],
        ['type' => 'data', 'cells' => ['Today\'s Verified Collections (PHT)', PaymentReportFormatter::decimal($summary['today_collections'] ?? '0.00'), '', 'Verified today within active filter scope'], 'formats' => ['', 'money', '', '']],
        ['type' => 'data', 'cells' => ['Total Matching Transactions', '', (int) ($summary['total_transactions'] ?? $matchingCount), 'All records included in Payment Transactions sheet'], 'formats' => ['', '', 'int', '']],
        ['type' => 'data', 'cells' => ['For Reconciliation / Attention', '', (int) ($summary['review_transactions'] ?? 0), 'Pending, unrecorded, or non-official records'], 'formats' => ['', '', 'int', '']],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['3. COLLECTIONS BY FEE CATEGORY'], 'merge' => 4],
        ['type' => 'header', 'cells' => ['Fee Category', 'Collected Amount (PHP)', 'Share of Total', 'Notes'], 'formats' => ['', 'money', 'right', '']],
    ];

    $catSumC = 0;
    if ($categoryTotals === []) {
        $summaryRows[] = ['type' => 'data', 'cells' => ['No verified fee category allocations in selected scope', '0.00', '0.0%', ''], 'formats' => ['', 'money', '', '']];
    } else {
        foreach ($categoryTotals as $cRow) {
            $cVal = PaymentReportFormatter::centavos($cRow['total'] ?? '0.00');
            $catSumC += $cVal;
            $summaryRows[] = [
                'type' => 'data',
                'cells' => [
                    (string) ($cRow['label'] ?? 'Uncategorized'),
                    PaymentMoney::signedCentavosToDecimalString($cVal),
                    PaymentReportFormatter::percentOf($cVal, $summaryTotalC),
                    'Verified academic allocations',
                ],
                'formats' => ['', 'money', '', ''],
            ];
        }
    }
    $summaryRows[] = [
        'type' => 'total',
        'cells' => ['TOTAL BY FEE CATEGORY', PaymentMoney::signedCentavosToDecimalString($catSumC), $summaryTotalC > 0 ? '100.0%' : '0.0%', ''],
        'formats' => ['', 'money', '', ''],
    ];

    $summaryRows[] = ['type' => 'blank'];
    $summaryRows[] = ['type' => 'section', 'cells' => ['4. TRANSACTIONS BY PAYMENT METHOD'], 'merge' => 4];
    $summaryRows[] = ['type' => 'header', 'cells' => ['Payment Method', 'Transaction Count', 'Share of Transactions', 'Channel Scope'], 'formats' => ['', 'int', 'right', '']];
    $methodTotalCount = 0;
    $methodLabels = ['Walk-in' => 'Cashier Desk (Walk-In Cash)', 'Online' => 'PayMongo Online (QR Ph / E-Wallet)', 'Bank Transfer' => 'Bank Transfer (AUB Verified)'];
    foreach ($methodLabels as $mKey => $mLabel) {
        $cnt = (int) ($methodCounts[$mKey] ?? 0);
        $methodTotalCount += $cnt;
        $summaryRows[] = [
            'type' => 'data',
            'cells' => [$mLabel, $cnt, PaymentReportFormatter::percentOf($cnt, max(1, (int) ($summary['total_transactions'] ?? 0))), $mKey],
            'formats' => ['', 'int', '', ''],
        ];
    }
    $summaryRows[] = ['type' => 'total', 'cells' => ['TOTAL TRANSACTIONS BY METHOD', $methodTotalCount, '', ''], 'formats' => ['', 'int', '', '']];

    $summaryRows[] = ['type' => 'blank'];
    $summaryRows[] = ['type' => 'section', 'cells' => ['5. EXPORT INTEGRITY & SNAPSHOT AUDIT'], 'merge' => 4];
    $summaryRows[] = ['type' => 'meta', 'cells' => ['Export completeness', 'COMPLETE', 'Matching records exported', (string) $matchingCount]];
    $summaryRows[] = ['type' => 'meta', 'cells' => ['Snapshot isolation', 'MariaDB InnoDB REPEATABLE READ', 'Snapshot started at (PHT)', $snapshotStartedAt]];

    $sheets = [
        [
            'name' => 'Executive Summary',
            'col_widths' => [34, 24, 22, 46],
            'landscape' => true,
            'rows' => $summaryRows,
        ],
        [
            'name' => $cashierHistoryMode ? 'Cashier History' : 'Payment Transactions',
            'freeze_row' => 4,
            'auto_filter' => 'A4:Q' . max(4, count($transactionRows) - 1),
            'col_widths' => [6, 20, 22, 18, 16, 26, 12, 18, 26, 16, 16, 20, 16, 18, 18, 22, 34],
            'landscape' => true,
            'rows' => $transactionRows,
        ],
    ];

    SimpleXlsxWriter::downloadFormattedReport(
        'bcp-collection-report-' . $nowPht->format('Ymd-His') . '.xlsx',
        $sheets
    );
} catch (Throwable $e) {
    if (isset($cursor) && $cursor instanceof PDOStatement) {
        $cursor->closeCursor();
    }
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Payment history XLSX generation: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Unable to create the Excel export. Please try again.';
    }
}
