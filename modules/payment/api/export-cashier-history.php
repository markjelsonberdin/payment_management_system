<?php
declare(strict_types=1);

/**
 * Cashier-Scoped Walk-In Academic & School Sales History — Styled Multi-Sheet Excel (XLSX) Report.
 *
 * Preserves strict Cashier ownership, InnoDB REPEATABLE READ snapshot across academic payments
 * and school sales (including cashier_sale_voids & cash_sale_line_reversals), and zero floats.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/PaymentMoney.php';
require_once __DIR__ . '/../includes/CashierHistoryExportService.php';
require_once __DIR__ . '/../includes/PaymentExportSnapshot.php';
require_once __DIR__ . '/../includes/PaymentReportFormatter.php';
require_once __DIR__ . '/../includes/SimpleXlsxWriter.php';

requireAuth();
requirePaymentPermission('payment.walkin_history');
logActivity('data_export', 'Exported formatted cashier transaction history Excel report', 'payment');

$cashierId = (int) getCurrentUserId();
$cashierName = getCurrentUserName() ?: ('Cashier #' . $cashierId);
$filters = [
    'date_range' => (string) ($_GET['date_range'] ?? ''),
    'search' => trim((string) ($_GET['search'] ?? '')),
    'status' => (string) ($_GET['status'] ?? ''),
    'channel' => (string) ($_GET['channel'] ?? ''),
    'period_month' => $_GET['period_month'] ?? null,
    'period_year' => $_GET['period_year'] ?? null,
];

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Payment database is unavailable.');
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $snapshotTables = ['payments', 'students', 'billing', 'payment_allocations', 'billing_items', 'fees', 'fee_categories', 'cash_sales', 'cash_sale_items'];
    $voidTblStmt = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('cashier_sale_voids', 'cash_sale_line_reversals')");
    foreach ($voidTblStmt->fetchAll(PDO::FETCH_COLUMN) as $voidTbl) {
        $snapshotTables[] = (string) $voidTbl;
    }

    PaymentExportSnapshot::begin($pdo, $snapshotTables);
    $nowPht = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $snapshotStartedAt = $nowPht->format('Y-m-d H:i:s P');
    $generatedDisplay = $nowPht->format('M j, Y g:i A') . ' PHT';

    $service = new CashierHistoryExportService($pdo, $cashierId);
    $matchingCount = $service->count($filters);
    if ($matchingCount + 12 > SimpleXlsxWriter::MAX_WORKSHEET_ROWS) {
        throw new RuntimeException('Cashier history exceeds Excel\'s worksheet row limit. Narrow the filters to export it in separate ranges.');
    }

    $stmt = $service->cursor($filters);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (count($records) !== $matchingCount) {
        throw new RuntimeException('Cashier export row count did not match the consistent snapshot.');
    }
    $pdo->commit();

    // Compute exact-centavo subtotals split by Academic Walk-In vs. School Sales
    $acadCount = 0;
    $acadNetC = 0;
    $salesCount = 0;
    $salesNetC = 0;
    $salesGrossC = 0;
    $sumNetC = 0;
    $sumHeaderC = 0;
    $sumAllocC = 0;
    $sumDiffC = 0;
    $mismatchCount = 0;

    $txRows = [
        ['type' => 'title', 'cells' => ['BESTLINK COLLEGE OF THE PHILIPPINES — CASHIER TRANSACTION REGISTER'], 'merge' => 16],
        ['type' => 'subtitle', 'cells' => ['Cashier: ' . $cashierName . ' | Generated: ' . $generatedDisplay . ' | Records: ' . number_format($matchingCount)], 'merge' => 16],
        ['type' => 'blank'],
        [
            'type' => 'header',
            'cells' => [
                '#', 'Transaction Date', 'Reference No.', 'OR No.', 'Student Number', 'Student Name',
                'Transaction Type', 'Fee Category / Items', 'Net Amount (PHP)', 'Gross / Header (PHP)',
                'Allocated Academic (PHP)', 'Difference (PHP)', 'Allocation Integrity',
                'Payment Method', 'Status', 'Remarks',
            ],
            'formats' => [
                'right', '', '', '', '', '', '', '',
                'money', 'money', 'money', 'money', '', '', '', '',
            ],
        ],
    ];

    foreach ($records as $idx => $row) {
        $isAcademic = (string) ($row['transaction_type'] ?? '') === 'Academic Payment';
        $netC = PaymentReportFormatter::centavos($row['total'] ?? '0.00');
        $headerC = PaymentReportFormatter::centavos($row['header_amount'] ?? '0.00');
        $diffC = $isAcademic ? PaymentReportFormatter::centavos($row['amount_difference'] ?? '0.00') : 0;
        $mismatch = $isAcademic && (int) ($row['allocation_mismatch'] ?? 0) === 1;

        $sumNetC += $netC;
        $sumHeaderC += $headerC;
        if ($isAcademic) {
            $acadCount++;
            $acadNetC += $netC;
            $sumAllocC += $netC;
            $sumDiffC += $diffC;
            if ($mismatch) {
                $mismatchCount++;
            }
        } else {
            $salesCount++;
            $salesNetC += $netC;
            $salesGrossC += $headerC;
        }

        $txRows[] = [
            'type' => 'data',
            'cells' => [
                $idx + 1,
                (string) ($row['recorded_at'] ?? ''),
                (string) ($row['reference'] ?? ''),
                (string) ($row['receipt'] ?? ''),
                (string) ($row['student_number'] ?? ''),
                (string) ($row['full_name'] ?? ''),
                (string) ($row['transaction_type'] ?? ''),
                (string) ($row['details'] ?? '—'),
                PaymentMoney::signedCentavosToDecimalString($netC),
                PaymentMoney::signedCentavosToDecimalString($headerC),
                $isAcademic ? PaymentMoney::signedCentavosToDecimalString($netC) : '',
                $isAcademic ? PaymentMoney::signedCentavosToDecimalString($diffC) : '',
                $isAcademic ? ($mismatch ? 'MISMATCH' : 'MATCH') : 'N/A - School Sale',
                (string) ($row['payment_method'] ?? 'Cash'),
                (string) ($row['status'] ?? ''),
                (string) ($row['remarks'] ?? ''),
            ],
            'formats' => [
                'int', '', '', '', '', '', '', '',
                'money', 'money', $isAcademic ? 'money' : '', $isAcademic ? 'money' : '',
                $isAcademic ? 'status' : '', '', 'status', '',
            ],
        ];
    }

    $txRows[] = [
        'type' => 'total',
        'cells' => [
            '', 'GRAND TOTAL', number_format($matchingCount) . ' txns', '', '', '', '', '',
            PaymentMoney::signedCentavosToDecimalString($sumNetC),
            PaymentMoney::signedCentavosToDecimalString($sumHeaderC),
            PaymentMoney::signedCentavosToDecimalString($sumAllocC),
            PaymentMoney::signedCentavosToDecimalString($sumDiffC),
            $mismatchCount > 0 ? ($mismatchCount . ' mismatch(es)') : 'All matched',
            'Cash', '', '',
        ],
        'formats' => [
            '', '', '', '', '', '', '', '',
            'money', 'money', 'money', 'money', '', '', '', '',
        ],
    ];

    $periodDesc = $filters['date_range'] !== '' ? ucfirst($filters['date_range']) : 'All Dates';
    if ($filters['date_range'] === 'month' && $filters['period_month'] && $filters['period_year']) {
        $periodDesc = sprintf('%04d-%02d (Month)', (int) $filters['period_year'], (int) $filters['period_month']);
    } elseif ($filters['date_range'] === 'year' && $filters['period_year']) {
        $periodDesc = sprintf('%04d (Year)', (int) $filters['period_year']);
    }

    $salesRefundedC = max(0, $salesGrossC - $salesNetC);
    $summaryRows = [
        ['type' => 'title', 'cells' => ['BESTLINK COLLEGE OF THE PHILIPPINES'], 'merge' => 4],
        ['type' => 'subtitle', 'cells' => ['SMS2 Payment Management System — Cashier-Scoped Transaction Report'], 'merge' => 4],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['1. CASHIER SCOPE & FILTERS'], 'merge' => 4],
        ['type' => 'meta', 'cells' => ['Cashier Account', $cashierName, 'Generated At (PHT)', $generatedDisplay]],
        ['type' => 'meta', 'cells' => ['Period Filter', $periodDesc, 'Status Filter', $filters['status'] !== '' ? $filters['status'] : 'All Completed']],
        ['type' => 'meta', 'cells' => ['Search Keyword', $filters['search'] !== '' ? $filters['search'] : 'None', 'Payment Method', 'Cash (Walk-In Only)']],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['2. CASHIER COLLECTION BREAKDOWN (ACADEMIC VS. SCHOOL SALES)'], 'merge' => 4],
        ['type' => 'header', 'cells' => ['Revenue Stream', 'Transactions', 'Net Collected (PHP)', 'Notes'], 'formats' => ['', 'int', 'money', '']],
        ['type' => 'data', 'cells' => ['Academic Walk-In Payments', $acadCount, PaymentMoney::signedCentavosToDecimalString($acadNetC), 'Verified academic cash allocations only'], 'formats' => ['', 'int', 'money', '']],
        ['type' => 'data', 'cells' => ['School Sales (Non-Academic Net)', $salesCount, PaymentMoney::signedCentavosToDecimalString($salesNetC), 'Gross ' . PaymentMoney::signedCentavosToDecimalString($salesGrossC) . ' minus OR-04 refunds ' . PaymentMoney::signedCentavosToDecimalString($salesRefundedC)], 'formats' => ['', 'int', 'money', '']],
        ['type' => 'total', 'cells' => ['COMBINED CASHIER NET CASH', $matchingCount, PaymentMoney::signedCentavosToDecimalString($sumNetC), $mismatchCount > 0 ? ($mismatchCount . ' academic allocation mismatch(es) flagged') : 'All academic allocations reconciled'], 'formats' => ['', 'int', 'money', '']],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['3. SNAPSHOT INTEGRITY PROOF'], 'merge' => 4],
        ['type' => 'meta', 'cells' => ['Export completeness', 'COMPLETE', 'Records included', (string) $matchingCount]],
        ['type' => 'meta', 'cells' => ['Snapshot isolation', 'MariaDB InnoDB REPEATABLE READ', 'Snapshot started at (PHT)', $snapshotStartedAt]],
    ];

    SimpleXlsxWriter::downloadFormattedReport(
        'bcp-cashier-transactions-' . $nowPht->format('Ymd-His') . '.xlsx',
        [
            ['name' => 'Cashier Summary', 'col_widths' => [34, 18, 22, 48], 'landscape' => true, 'rows' => $summaryRows],
            ['name' => 'Cashier Transactions', 'freeze_row' => 4, 'auto_filter' => 'A4:P' . max(4, count($txRows) - 1), 'col_widths' => [6, 20, 20, 18, 16, 26, 18, 28, 18, 18, 20, 16, 18, 14, 18, 30], 'landscape' => true, 'rows' => $txRows],
        ]
    );
} catch (Throwable $e) {
    if (isset($stmt) && $stmt instanceof PDOStatement) {
        $stmt->closeCursor();
    }
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Cashier history export failed: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Unable to export cashier history.';
    }
}
