<?php
declare(strict_types=1);

/**
 * Cashier-Scoped Walk-In Academic & School Sales History — Native PDF Report (`application/pdf`).
 *
 * Uses the exact same CashierHistoryExportService and InnoDB REPEATABLE READ snapshot as
 * export-cashier-history.php (including OR-04 void deductions).
 */
require_once __DIR__ . '/../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/PaymentMoney.php';
require_once __DIR__ . '/../includes/CashierHistoryExportService.php';
require_once __DIR__ . '/../includes/PaymentExportSnapshot.php';
require_once __DIR__ . '/../includes/PaymentReportFormatter.php';
require_once __DIR__ . '/../includes/SimplePdfReportWriter.php';

requireAuth();
requirePaymentPermission('payment.walkin_history');
logActivity('data_export', 'Exported cashier transaction history PDF report', 'payment');

$cashierId = (int) getCurrentUserId();
$cashierName = getCurrentUserName() ?: ('Cashier #' . $cashierId);
$inline = (string) ($_GET['disposition'] ?? '') === 'inline';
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
    $generatedDisplay = $nowPht->format('M j, Y g:i A') . ' PHT';

    $service = new CashierHistoryExportService($pdo, $cashierId);
    $matchingCount = $service->count($filters);
    $pdfRowLimit = 2500;
    $stmt = $service->cursor($filters);
    $records = [];
    $truncated = false;
    while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (count($records) >= $pdfRowLimit) {
            $truncated = true;
            break;
        }
        $records[] = $r;
    }
    $stmt->closeCursor();
    $pdo->commit();

    $acadCount = 0;
    $acadNetC = 0;
    $salesCount = 0;
    $salesNetC = 0;
    $salesGrossC = 0;
    $sumNetC = 0;
    $sumHeaderC = 0;

    $tableRows = [];
    foreach ($records as $idx => $row) {
        $isAcademic = (string) ($row['transaction_type'] ?? '') === 'Academic Payment';
        $netC = PaymentReportFormatter::centavos($row['total'] ?? '0.00');
        $headerC = PaymentReportFormatter::centavos($row['header_amount'] ?? '0.00');
        $sumNetC += $netC;
        $sumHeaderC += $headerC;
        if ($isAcademic) {
            $acadCount++;
            $acadNetC += $netC;
        } else {
            $salesCount++;
            $salesNetC += $netC;
            $salesGrossC += $headerC;
        }
        $tableRows[] = [
            (string) ($idx + 1),
            substr((string) ($row['recorded_at'] ?? ''), 0, 16),
            (string) ($row['receipt'] ?: $row['reference'] ?: '-'),
            trim((string) ($row['student_number'] ?? '') . ' ' . (string) ($row['full_name'] ?? '')),
            (string) ($row['transaction_type'] ?? ''),
            (string) ($row['details'] ?: '-'),
            PaymentReportFormatter::phpCurrencyFromCentavos($netC),
            PaymentReportFormatter::phpCurrencyFromCentavos($headerC),
            (string) ($row['status'] ?? ''),
        ];
    }

    $periodDesc = $filters['date_range'] !== '' ? ucfirst($filters['date_range']) : 'All Dates';
    if ($filters['date_range'] === 'month' && $filters['period_month'] && $filters['period_year']) {
        $periodDesc = sprintf('%04d-%02d (Month)', (int) $filters['period_year'], (int) $filters['period_month']);
    } elseif ($filters['date_range'] === 'year' && $filters['period_year']) {
        $periodDesc = sprintf('%04d (Year)', (int) $filters['period_year']);
    }

    $pdf = new SimplePdfReportWriter('L');
    $pdf->addHeader(
        'Cashier Transaction History Report',
        'Cashier-scoped register of verified walk-in academic payments and completed school item sales',
        [
            ['Cashier Account', $cashierName],
            ['Reporting Period', $periodDesc],
            ['Status Filter', $filters['status'] !== '' ? $filters['status'] : 'All Completed'],
            ['Search Keyword', $filters['search'] !== '' ? $filters['search'] : 'None'],
            ['Payment Method', 'Cash (Walk-In Counter Only)'],
            ['Matching Records', number_format($matchingCount) . ($truncated ? ' (Showing first ' . number_format($pdfRowLimit) . ')' : ' (Complete Snapshot)')],
        ],
        $generatedDisplay,
        $cashierName
    );

    $salesRefundedC = max(0, $salesGrossC - $salesNetC);
    $pdf->addKpiCards([
        [
            'label' => 'Academic Walk-In Cash',
            'value' => PaymentReportFormatter::phpCurrencyFromCentavos($acadNetC),
            'sub' => number_format($acadCount) . ' verified academic payment(s)',
            'tone' => 'navy',
        ],
        [
            'label' => 'School Sales Net Cash',
            'value' => PaymentReportFormatter::phpCurrencyFromCentavos($salesNetC),
            'sub' => number_format($salesCount) . ' sale(s) | Refunded ' . PaymentReportFormatter::phpCurrencyFromCentavos($salesRefundedC),
            'tone' => 'success',
        ],
        [
            'label' => 'Combined Net Cash',
            'value' => PaymentReportFormatter::phpCurrencyFromCentavos($sumNetC),
            'sub' => 'Net counter cash in selected scope',
            'tone' => 'success',
        ],
        [
            'label' => 'Total Transactions',
            'value' => number_format($matchingCount),
            'sub' => 'Cashier-owned records only',
            'tone' => 'navy',
        ],
    ]);

    $pdf->addSectionTitle('Cashier Transaction Register', 'All completed academic cash payments and school sales matching active filters');
    $pdf->addTable(
        [
            ['label' => '#', 'width' => 4, 'align' => 'R'],
            ['label' => 'Date / Time', 'width' => 12, 'align' => 'L'],
            ['label' => 'OR / Ref No.', 'width' => 13, 'align' => 'L'],
            ['label' => 'Student', 'width' => 19, 'align' => 'L'],
            ['label' => 'Type', 'width' => 11, 'align' => 'L'],
            ['label' => 'Category / Items', 'width' => 16, 'align' => 'L'],
            ['label' => 'Net Amount', 'width' => 11, 'align' => 'R'],
            ['label' => 'Gross Amt', 'width' => 10, 'align' => 'R'],
            ['label' => 'Status', 'width' => 10, 'align' => 'L'],
        ],
        $tableRows,
        [
            '', 'GRAND TOTAL', number_format(count($records)) . ' txns', '', '', '',
            PaymentReportFormatter::phpCurrencyFromCentavos($sumNetC),
            PaymentReportFormatter::phpCurrencyFromCentavos($sumHeaderC),
            'Cash Only',
        ],
        'No cashier transactions match the selected filters.'
    );

    $pdf->addSignatoryBlock($cashierName, 'Cashier');
    $pdf->download('bcp-cashier-transactions-' . $nowPht->format('Ymd-His') . '.pdf', $inline);
} catch (Throwable $e) {
    if (isset($stmt) && $stmt instanceof PDOStatement) {
        $stmt->closeCursor();
    }
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Cashier history PDF export failed: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Unable to generate cashier history PDF report.';
    }
}
