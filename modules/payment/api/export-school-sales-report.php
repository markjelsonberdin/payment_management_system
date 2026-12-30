<?php
declare(strict_types=1);

/**
 * SS-BR-12: Separated School Sales & Daily Cash Reconciliation Report Export (Excel XLSX & Native PDF).
 *
 * Strictly Non-Academic — excludes Student Tuition & Assessment collections.
 * Supports ?format=xlsx (default) and ?format=pdf&start_date=YYYY-MM-DD&end_date=YYYY-MM-DD.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/PaymentMoney.php';
require_once __DIR__ . '/../includes/SchoolSalesDailyClosingService.php';
require_once __DIR__ . '/../includes/PaymentReportFormatter.php';
require_once __DIR__ . '/../includes/SimpleXlsxWriter.php';
require_once __DIR__ . '/../includes/SimplePdfReportWriter.php';

requireAuth();
requirePaymentPermission('report.view');
requirePaymentPermission('ledger.export');

$format = strtolower(trim((string) ($_GET['format'] ?? 'xlsx')));
if (!in_array($format, ['xlsx', 'pdf'], true)) {
    http_response_code(422);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Unsupported export format. Use xlsx or pdf.';
    exit;
}

$nowPht = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$today = $nowPht->format('Y-m-d');
$startDate = trim((string) ($_GET['start_date'] ?? $today));
$endDate = trim((string) ($_GET['end_date'] ?? $today));
$inline = (string) ($_GET['disposition'] ?? '') === 'inline';

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Payment database is unavailable.');
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
        http_response_code(422);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Start date and end date must be formatted as YYYY-MM-DD.';
        exit;
    }
    if ($startDate > $endDate) {
        http_response_code(422);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Start date must not be later than end date.';
        exit;
    }

    logActivity('data_export', 'Exported separated School Sales ' . strtoupper($format) . ' report (' . $startDate . ' to ' . $endDate . ')', 'payment');

    $svc = new SchoolSalesDailyClosingService($pdo);
    $report = $svc->salesAndReconciliationReport($startDate, $endDate);
    $summary = $report['summary'] ?? [];
    $categories = is_array($report['category_breakdown'] ?? null) ? $report['category_breakdown'] : [];
    $closings = is_array($report['daily_closings'] ?? null) ? $report['daily_closings'] : [];

    // Query detailed completed cash sales in the exact same period (with OR-04 refund totals if void tables exist)
    $hasVoidTbls = false;
    try {
        $chk = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('cashier_sale_voids','cash_sale_line_reversals')");
        $hasVoidTbls = ((int) ($chk ? $chk->fetchColumn() : 0)) === 2;
    } catch (Throwable) {
        $hasVoidTbls = false;
    }

    $voidJoin = $hasVoidTbls
        ? "LEFT JOIN (
                SELECT r.original_cash_sale_id, SUM(r.refunded_line_total) AS refunded_total
                FROM cash_sale_line_reversals r
                JOIN cashier_sale_voids v ON v.cashier_sale_void_id = r.cashier_sale_void_id
                WHERE v.status = 'Completed'
                GROUP BY r.original_cash_sale_id
           ) sv ON sv.original_cash_sale_id = cs.cash_sale_id"
        : '';
    $refundExpr = $hasVoidTbls ? 'COALESCE(MAX(sv.refunded_total), 0.00)' : '0.00';

    $detailStmt = $pdo->prepare(
        "SELECT cs.cash_sale_id, cs.receipt_number, cs.sold_at, cs.cashier_id,
                s.student_number, s.full_name, cs.total_amount AS gross_total,
                {$refundExpr} AS refunded_total,
                GROUP_CONCAT(CONCAT(csi.item_name_snapshot, ' x', csi.quantity) ORDER BY csi.cash_sale_line_id SEPARATOR ', ') AS items_summary,
                cs.remarks
         FROM cash_sales cs
         JOIN students s ON s.student_id = cs.student_id
         JOIN cash_sale_items csi ON csi.cash_sale_id = cs.cash_sale_id
         {$voidJoin}
         WHERE cs.sale_status = 'Completed' AND cs.sold_at >= ? AND cs.sold_at <= ?
         GROUP BY cs.cash_sale_id
         ORDER BY cs.sold_at DESC, cs.cash_sale_id DESC"
    );
    $detailStmt->execute([$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
    $salesDetail = $detailStmt->fetchAll(PDO::FETCH_ASSOC);

    // Resolve cashier names from Core DB
    $staffIds = array_merge(
        array_map(static fn (array $r): int => (int) ($r['cashier_id'] ?? 0), $salesDetail),
        array_map(static fn (array $c): int => (int) ($c['cashier_user_id'] ?? 0), $closings)
    );
    $staffNames = PaymentReportFormatter::resolveCoreUserNames($staffIds);

    $preparedBy = getCurrentUserName() ?: 'Accounting Staff';
    $preparedRole = ucwords(str_replace('_', ' ', getCurrentUserRoleKey()));
    $generatedDisplay = $nowPht->format('M j, Y g:i A') . ' PHT';

    $grossC = PaymentReportFormatter::centavos($summary['gross_cash_sales'] ?? '0.00');
    $refundC = PaymentReportFormatter::centavos($summary['approved_cash_refunds'] ?? '0.00');
    $netC = PaymentReportFormatter::centavos($summary['net_school_sales_cash'] ?? '0.00');
    $salesCount = (int) ($summary['completed_sales_count'] ?? 0);
    $refundCount = (int) ($summary['approved_refunds_count'] ?? 0);
    $escalatedCount = 0;
    $sumClOpenC = 0;
    $sumClExpC = 0;
    $sumClActC = 0;
    $sumClVarC = 0;
    foreach ($closings as $cl) {
        if ((string) ($cl['status'] ?? '') === 'DISCREPANCY_ESCALATED') {
            $escalatedCount++;
        }
        $sumClOpenC += PaymentReportFormatter::centavos($cl['opening_cash'] ?? '0.00');
        $sumClExpC += PaymentReportFormatter::centavos($cl['expected_cash'] ?? '0.00');
        if ($cl['actual_cash'] !== null && $cl['actual_cash'] !== '') {
            $sumClActC += PaymentReportFormatter::centavos($cl['actual_cash']);
        }
        if ($cl['variance_amount'] !== null && $cl['variance_amount'] !== '') {
            $sumClVarC += PaymentReportFormatter::centavos($cl['variance_amount']);
        }
    }

    $disclosure = 'SCHOOL SALES ONLY (NON-ACADEMIC) - Strictly separated from Student Tuition & Assessment collections.';

    if ($format === 'pdf') {
        $pdf = new SimplePdfReportWriter('L');
        $pdf->addHeader(
            'School Sales & Daily Cash Reconciliation Report',
            'Cash-only merchandise & school item sales, approved OR-04 refunds, and daily cashier shift closings',
            [
                ['Reporting Period', $startDate . ' to ' . $endDate],
                ['Revenue Stream', 'School Sales Only (Non-Academic)'],
                ['Completed Sales', number_format($salesCount) . ' transaction(s)'],
                ['Daily Cash Closings', number_format(count($closings)) . ' shift(s) | ' . number_format($escalatedCount) . ' escalated'],
            ],
            $generatedDisplay,
            $preparedBy,
            $disclosure
        );

        $pdf->addKpiCards([
            ['label' => 'Gross Cash Sales', 'value' => PaymentReportFormatter::phpCurrencyFromCentavos($grossC), 'sub' => number_format($salesCount) . ' completed cash sale(s)', 'tone' => 'navy'],
            ['label' => 'Approved Cash Refunds', 'value' => PaymentReportFormatter::phpCurrencyFromCentavos($refundC), 'sub' => number_format($refundCount) . ' Manager-approved OR-04 void(s)', 'tone' => $refundC > 0 ? 'danger' : 'navy'],
            ['label' => 'Net School Sales Cash', 'value' => PaymentReportFormatter::phpCurrencyFromCentavos($netC), 'sub' => 'Gross sales minus approved refunds', 'tone' => 'success'],
            ['label' => 'Closing Cash Variance', 'value' => PaymentReportFormatter::phpCurrencyFromCentavos($sumClVarC), 'sub' => number_format(count($closings)) . ' closing(s) | ' . number_format($escalatedCount) . ' escalated', 'tone' => $sumClVarC !== 0 ? 'warning' : 'success'],
        ]);

        // Section 1: Category Breakdown
        $pdf->addSectionTitle('1. School Sales Breakdown by Product Category', 'Completed item sales grouped by product category snapshot');
        $catRows = [];
        $catQtySum = 0;
        $catAmtSumC = 0;
        foreach ($categories as $cat) {
            $q = (int) ($cat['quantity'] ?? 0);
            $c = PaymentReportFormatter::centavos($cat['sales_total'] ?? '0.00');
            $catQtySum += $q;
            $catAmtSumC += $c;
            $catRows[] = [(string) ($cat['category'] ?: 'Uncategorized'), number_format($q), PaymentReportFormatter::phpCurrencyFromCentavos($c), PaymentReportFormatter::percentOf($c, $grossC)];
        }
        $pdf->addTable(
            [
                ['label' => 'Product Category', 'width' => 45, 'align' => 'L'],
                ['label' => 'Units Sold', 'width' => 15, 'align' => 'R'],
                ['label' => 'Gross Sales', 'width' => 22, 'align' => 'R'],
                ['label' => 'Share', 'width' => 18, 'align' => 'R'],
            ],
            $catRows,
            ['TOTAL BY PRODUCT CATEGORY', number_format($catQtySum), PaymentReportFormatter::phpCurrencyFromCentavos($catAmtSumC), $grossC > 0 ? '100.0%' : '0.0%'],
            'No completed school item sales in the selected date range.'
        );

        // Section 2: Daily Cash Closings
        $pdf->addSectionTitle('2. Daily Cash Closings & Variance Verification (SS-BR-11)', 'Expected Cash = Opening Cash + Cash Sales - Approved Refunds');
        $clRows = [];
        foreach ($closings as $cl) {
            $cid = (int) ($cl['cashier_user_id'] ?? 0);
            $cName = $cid > 0 ? ($staffNames[$cid] ?? ('Cashier #' . $cid)) : '-';
            $clRows[] = [
                '#' . (int) ($cl['closing_id'] ?? 0) . ' (' . (string) ($cl['business_date'] ?? '') . ')',
                $cName,
                PaymentReportFormatter::phpCurrency($cl['opening_cash'] ?? '0.00'),
                PaymentReportFormatter::phpCurrency($cl['expected_cash'] ?? '0.00'),
                ($cl['actual_cash'] !== null && $cl['actual_cash'] !== '') ? PaymentReportFormatter::phpCurrency($cl['actual_cash']) : '-',
                ($cl['variance_amount'] !== null && $cl['variance_amount'] !== '') ? PaymentReportFormatter::phpCurrency($cl['variance_amount']) : '-',
                (string) ($cl['status'] ?? ''),
                (string) ($cl['verification_remarks'] ?: $cl['resolution_remarks'] ?: $cl['cashier_remarks'] ?: '-'),
            ];
        }
        $pdf->addTable(
            [
                ['label' => 'Closing / Date', 'width' => 14, 'align' => 'L'],
                ['label' => 'Cashier', 'width' => 13, 'align' => 'L'],
                ['label' => 'Opening', 'width' => 11, 'align' => 'R'],
                ['label' => 'Expected', 'width' => 11, 'align' => 'R'],
                ['label' => 'Actual', 'width' => 11, 'align' => 'R'],
                ['label' => 'Variance', 'width' => 11, 'align' => 'R'],
                ['label' => 'Status', 'width' => 13, 'align' => 'L'],
                ['label' => 'Verification / Notes', 'width' => 16, 'align' => 'L'],
            ],
            $clRows,
            [
                'TOTAL CLOSINGS', count($closings) . ' shift(s)',
                PaymentReportFormatter::phpCurrencyFromCentavos($sumClOpenC),
                PaymentReportFormatter::phpCurrencyFromCentavos($sumClExpC),
                PaymentReportFormatter::phpCurrencyFromCentavos($sumClActC),
                PaymentReportFormatter::phpCurrencyFromCentavos($sumClVarC),
                '', '',
            ],
            'No School Sales daily cash closings recorded for this period.'
        );

        // Section 3: Completed Cash Sales Register
        $pdf->addSectionTitle('3. Completed Cash Sales Register', 'Individual School Sales receipts and OR-04 refund adjustments');
        $sdRows = [];
        $sdGrossC = 0;
        $sdRefC = 0;
        $sdNetC = 0;
        foreach ($salesDetail as $idx => $sd) {
            $gC = PaymentReportFormatter::centavos($sd['gross_total'] ?? '0.00');
            $rC = PaymentReportFormatter::centavos($sd['refunded_total'] ?? '0.00');
            $nC = max(0, $gC - $rC);
            $sdGrossC += $gC;
            $sdRefC += $rC;
            $sdNetC += $nC;
            $cid = (int) ($sd['cashier_id'] ?? 0);
            $sdStatus = $rC <= 0 ? 'Completed' : ($nC <= 0 ? 'Voided / Refunded' : 'Partially Refunded');
            $sdRows[] = [
                (string) ($idx + 1),
                substr((string) ($sd['sold_at'] ?? ''), 0, 16),
                (string) ($sd['receipt_number'] ?? ''),
                trim((string) ($sd['student_number'] ?? '') . ' ' . (string) ($sd['full_name'] ?? '')),
                (string) ($sd['items_summary'] ?? '-'),
                $cid > 0 ? ($staffNames[$cid] ?? ('Cashier #' . $cid)) : '-',
                PaymentReportFormatter::phpCurrencyFromCentavos($gC),
                PaymentReportFormatter::phpCurrencyFromCentavos($rC),
                PaymentReportFormatter::phpCurrencyFromCentavos($nC),
                $sdStatus,
            ];
        }
        $pdf->addTable(
            [
                ['label' => '#', 'width' => 4, 'align' => 'R'],
                ['label' => 'Sold At', 'width' => 11, 'align' => 'L'],
                ['label' => 'OR #', 'width' => 11, 'align' => 'L'],
                ['label' => 'Student', 'width' => 16, 'align' => 'L'],
                ['label' => 'Items Sold', 'width' => 17, 'align' => 'L'],
                ['label' => 'Cashier', 'width' => 10, 'align' => 'L'],
                ['label' => 'Gross', 'width' => 8, 'align' => 'R'],
                ['label' => 'Refunded', 'width' => 8, 'align' => 'R'],
                ['label' => 'Net Cash', 'width' => 8, 'align' => 'R'],
                ['label' => 'Status', 'width' => 9, 'align' => 'L'],
            ],
            $sdRows,
            [
                '', 'GRAND TOTAL', count($salesDetail) . ' sale(s)', '', '', '',
                PaymentReportFormatter::phpCurrencyFromCentavos($sdGrossC),
                PaymentReportFormatter::phpCurrencyFromCentavos($sdRefC),
                PaymentReportFormatter::phpCurrencyFromCentavos($sdNetC),
                '',
            ],
            'No completed school item sales recorded in this period.'
        );

        $pdf->addSignatoryBlock($preparedBy, $preparedRole);
        $pdf->download('bcp-school-sales-report-' . $startDate . '-to-' . $endDate . '.pdf', $inline);
    }

    // ---- EXCEL (XLSX) 3-SHEET REPORT ----
    $sumSheet = [
        ['type' => 'title', 'cells' => ['BESTLINK COLLEGE OF THE PHILIPPINES'], 'merge' => 4],
        ['type' => 'subtitle', 'cells' => ['School Sales & Daily Cash Reconciliation Report — ' . $disclosure], 'merge' => 4],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['1. REPORT SCOPE'], 'merge' => 4],
        ['type' => 'meta', 'cells' => ['Start Date', $startDate, 'End Date', $endDate]],
        ['type' => 'meta', 'cells' => ['Generated At (PHT)', $generatedDisplay, 'Prepared By', $preparedBy]],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['2. SCHOOL SALES CASH SUMMARY (NON-ACADEMIC)'], 'merge' => 4],
        ['type' => 'header', 'cells' => ['Metric', 'Amount (PHP)', 'Count', 'Notes'], 'formats' => ['', 'money', 'int', '']],
        ['type' => 'data', 'cells' => ['Gross Cash Sales', PaymentMoney::signedCentavosToDecimalString($grossC), $salesCount, 'Completed cash-only School Sales'], 'formats' => ['', 'money', 'int', '']],
        ['type' => 'data', 'cells' => ['Approved Cash Refunds (OR-04)', PaymentMoney::signedCentavosToDecimalString($refundC), $refundCount, 'Manager-approved void refunds executed'], 'formats' => ['', 'money', 'int', '']],
        ['type' => 'total', 'cells' => ['NET SCHOOL SALES CASH', PaymentMoney::signedCentavosToDecimalString($netC), $salesCount, 'Strictly excluded from Academic Tuition'], 'formats' => ['', 'money', 'int', '']],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['3. SALES BY PRODUCT CATEGORY'], 'merge' => 4],
        ['type' => 'header', 'cells' => ['Category', 'Units Sold', 'Gross Sales (PHP)', 'Share'], 'formats' => ['', 'int', 'money', 'right']],
    ];
    $catQtySum = 0;
    $catAmtSumC = 0;
    foreach ($categories as $cat) {
        $q = (int) ($cat['quantity'] ?? 0);
        $c = PaymentReportFormatter::centavos($cat['sales_total'] ?? '0.00');
        $catQtySum += $q;
        $catAmtSumC += $c;
        $sumSheet[] = [
            'type' => 'data',
            'cells' => [(string) ($cat['category'] ?: 'Uncategorized'), $q, PaymentMoney::signedCentavosToDecimalString($c), PaymentReportFormatter::percentOf($c, $grossC)],
            'formats' => ['', 'int', 'money', ''],
        ];
    }
    $sumSheet[] = ['type' => 'total', 'cells' => ['TOTAL BY CATEGORY', $catQtySum, PaymentMoney::signedCentavosToDecimalString($catAmtSumC), $grossC > 0 ? '100.0%' : '0.0%'], 'formats' => ['', 'int', 'money', '']];

    // Sheet 2: Daily Cash Closings
    $clSheet = [
        ['type' => 'title', 'cells' => ['SCHOOL SALES DAILY CASH CLOSINGS (SS-BR-11)'], 'merge' => 9],
        ['type' => 'subtitle', 'cells' => ['Period: ' . $startDate . ' to ' . $endDate . ' | Generated: ' . $generatedDisplay], 'merge' => 9],
        ['type' => 'blank'],
        [
            'type' => 'header',
            'cells' => ['Closing ID', 'Business Date', 'Cashier', 'Opening Cash (PHP)', 'Expected Cash (PHP)', 'Actual Counted (PHP)', 'Variance (PHP)', 'Status', 'Verification / Resolution Notes'],
            'formats' => ['right', '', '', 'money', 'money', 'money', 'money', '', ''],
        ],
    ];
    foreach ($closings as $cl) {
        $cid = (int) ($cl['cashier_user_id'] ?? 0);
        $clSheet[] = [
            'type' => 'data',
            'cells' => [
                (int) ($cl['closing_id'] ?? 0),
                (string) ($cl['business_date'] ?? ''),
                $cid > 0 ? ($staffNames[$cid] ?? ('Cashier #' . $cid)) : '—',
                PaymentReportFormatter::decimal($cl['opening_cash'] ?? '0.00'),
                PaymentReportFormatter::decimal($cl['expected_cash'] ?? '0.00'),
                ($cl['actual_cash'] !== null && $cl['actual_cash'] !== '') ? PaymentReportFormatter::decimal($cl['actual_cash']) : '',
                ($cl['variance_amount'] !== null && $cl['variance_amount'] !== '') ? PaymentReportFormatter::decimal($cl['variance_amount']) : '',
                (string) ($cl['status'] ?? ''),
                (string) ($cl['verification_remarks'] ?: $cl['resolution_remarks'] ?: $cl['cashier_remarks'] ?: ''),
            ],
            'formats' => ['int', '', '', 'money', 'money', ($cl['actual_cash'] !== null && $cl['actual_cash'] !== '') ? 'money' : '', ($cl['variance_amount'] !== null && $cl['variance_amount'] !== '') ? 'money' : '', 'status', ''],
        ];
    }
    $clSheet[] = [
        'type' => 'total',
        'cells' => [
            '', 'GRAND TOTAL', count($closings) . ' shift(s)',
            PaymentMoney::signedCentavosToDecimalString($sumClOpenC),
            PaymentMoney::signedCentavosToDecimalString($sumClExpC),
            PaymentMoney::signedCentavosToDecimalString($sumClActC),
            PaymentMoney::signedCentavosToDecimalString($sumClVarC),
            $escalatedCount . ' escalated', '',
        ],
        'formats' => ['', '', '', 'money', 'money', 'money', 'money', '', ''],
    ];

    // Sheet 3: Cash Sales Detail
    $sdSheet = [
        ['type' => 'title', 'cells' => ['COMPLETED SCHOOL ITEM CASH SALES REGISTER'], 'merge' => 11],
        ['type' => 'subtitle', 'cells' => ['Period: ' . $startDate . ' to ' . $endDate . ' | Non-Academic Cash-Only Sales'], 'merge' => 11],
        ['type' => 'blank'],
        [
            'type' => 'header',
            'cells' => ['#', 'Sold At', 'OR Number', 'Student Number', 'Student Name', 'Items Sold', 'Cashier', 'Gross Total (PHP)', 'Refunded (PHP)', 'Net Cash (PHP)', 'Status'],
            'formats' => ['right', '', '', '', '', '', '', 'money', 'money', 'money', ''],
        ],
    ];
    $sdGrossC = 0;
    $sdRefC = 0;
    $sdNetC = 0;
    foreach ($salesDetail as $idx => $sd) {
        $gC = PaymentReportFormatter::centavos($sd['gross_total'] ?? '0.00');
        $rC = PaymentReportFormatter::centavos($sd['refunded_total'] ?? '0.00');
        $nC = max(0, $gC - $rC);
        $sdGrossC += $gC;
        $sdRefC += $rC;
        $sdNetC += $nC;
        $cid = (int) ($sd['cashier_id'] ?? 0);
        $sdStatus = $rC <= 0 ? 'Completed' : ($nC <= 0 ? 'Voided / Refunded' : 'Partially Refunded');
        $sdSheet[] = [
            'type' => 'data',
            'cells' => [
                $idx + 1,
                (string) ($sd['sold_at'] ?? ''),
                (string) ($sd['receipt_number'] ?? ''),
                (string) ($sd['student_number'] ?? ''),
                (string) ($sd['full_name'] ?? ''),
                (string) ($sd['items_summary'] ?? '—'),
                $cid > 0 ? ($staffNames[$cid] ?? ('Cashier #' . $cid)) : '—',
                PaymentMoney::signedCentavosToDecimalString($gC),
                PaymentMoney::signedCentavosToDecimalString($rC),
                PaymentMoney::signedCentavosToDecimalString($nC),
                $sdStatus,
            ],
            'formats' => ['int', '', '', '', '', '', '', 'money', 'money', 'money', 'status'],
        ];
    }
    $sdSheet[] = [
        'type' => 'total',
        'cells' => [
            '', 'GRAND TOTAL', count($salesDetail) . ' sale(s)', '', '', '', '',
            PaymentMoney::signedCentavosToDecimalString($sdGrossC),
            PaymentMoney::signedCentavosToDecimalString($sdRefC),
            PaymentMoney::signedCentavosToDecimalString($sdNetC),
            '',
        ],
        'formats' => ['', '', '', '', '', '', '', 'money', 'money', 'money', ''],
    ];

    SimpleXlsxWriter::downloadFormattedReport(
        'bcp-school-sales-report-' . $startDate . '-to-' . $endDate . '.xlsx',
        [
            ['name' => 'School Sales Summary', 'col_widths' => [34, 20, 20, 44], 'landscape' => true, 'rows' => $sumSheet],
            ['name' => 'Daily Cash Closings', 'freeze_row' => 4, 'auto_filter' => 'A4:I' . max(4, count($clSheet) - 1), 'col_widths' => [12, 16, 22, 18, 18, 18, 16, 22, 34], 'landscape' => true, 'rows' => $clSheet],
            ['name' => 'Cash Sales Detail', 'freeze_row' => 4, 'auto_filter' => 'A4:K' . max(4, count($sdSheet) - 1), 'col_widths' => [6, 20, 18, 16, 24, 34, 20, 18, 16, 18, 18], 'landscape' => true, 'rows' => $sdSheet],
        ]
    );
} catch (Throwable $e) {
    error_log('School Sales report export failed: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Unable to export School Sales report.';
    }
}
