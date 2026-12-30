<?php
declare(strict_types=1);

/**
 * Accounting Collections Executive Report — Styled Multi-Sheet Excel (XLSX).
 *
 * Uses AccountingReportingPageService::loadForExport() with exact-centavo formatting,
 * properly rounded efficiency percentage, and numeric totals.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentMoney.php';
require_once ROOT_PATH . '/modules/payment/includes/AccountingReportingPageService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentReportFormatter.php';
require_once ROOT_PATH . '/modules/payment/includes/SimpleXlsxWriter.php';

requireAuth();
requirePaymentPermission('report.export');
logActivity('data_export', 'Exported formatted accounting collection report', 'payment');

try {
    $d = (new AccountingReportingPageService($pdo))->loadForExport($_GET);
    $s = $d['scope'];
    $k = $d['kpis'];
    $preparedBy = getCurrentUserName() ?: 'Accounting Staff';
    $nowPht = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));

    $effDisplay = 'N/A';
    if ($k['collection_efficiency'] !== null && $k['collection_efficiency'] !== '') {
        $effDisplay = number_format(round($k['collection_efficiency'], 1), 1) . '%';
    }

    $officialC = PaymentReportFormatter::centavos($k['official_academic_collections'] ?? '0.00');
    $netAssessedStr = $k['net_assessed_amount'] !== null ? PaymentReportFormatter::decimal($k['net_assessed_amount']) : '0.00';
    $outstandingStr = $k['outstanding_balance'] !== null ? PaymentReportFormatter::decimal($k['outstanding_balance']) : '0.00';

    $summaryRows = [
        ['type' => 'title', 'cells' => ['BESTLINK COLLEGE OF THE PHILIPPINES'], 'merge' => 4],
        ['type' => 'subtitle', 'cells' => ['SMS2 Payment Management System — Institutional Academic Collection Report'], 'merge' => 4],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['1. REPORT SCOPE & METADATA'], 'merge' => 4],
        ['type' => 'meta', 'cells' => ['Academic Year', (string) ($s['academic_year'] ?? ''), 'Semester', (string) ($s['semester'] ?? '')]],
        ['type' => 'meta', 'cells' => ['Reporting Period', (string) ($s['period'] ?? ''), 'Date Range', (string) ($s['start_at'] ?? '') . ' to < ' . (string) ($s['end_exclusive'] ?? '')]],
        ['type' => 'meta', 'cells' => ['Payment Channel', (string) ($s['payment_channel'] ?? 'All Channels'), 'Fee Category', (string) ($s['fee_category_name'] ?? 'All Categories')]],
        ['type' => 'meta', 'cells' => ['Generated At', (string) ($d['generated_at'] ?? ''), 'Prepared By', $preparedBy . ' (' . (string) ($d['timezone'] ?? 'Asia/Manila') . ')']],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['2. KEY FINANCIAL INDICATORS'], 'merge' => 4],
        ['type' => 'header', 'cells' => ['KPI Metric', 'Amount / Rate', 'Unit', 'Basis'], 'formats' => ['', 'right', '', '']],
        ['type' => 'data', 'cells' => ['Net Assessed Amount', $netAssessedStr, 'PHP', 'Selected Academic Year & Semester'], 'formats' => ['', 'money', '', '']],
        ['type' => 'data', 'cells' => ['Official Academic Collections', PaymentMoney::signedCentavosToDecimalString($officialC), 'PHP', 'Verified allocations net of reversals'], 'formats' => ['', 'money', '', '']],
        ['type' => 'data', 'cells' => ['Current Outstanding Balance', $outstandingStr, 'PHP', 'Authoritative term receivable balance'], 'formats' => ['', 'money', '', '']],
        ['type' => 'data', 'cells' => ['Collection Efficiency', $effDisplay, '%', 'Term-to-date collections + credits / net assessed'], 'formats' => ['', '', '', '']],
        ['type' => 'blank'],
        ['type' => 'section', 'cells' => ['3. COLLECTIONS BY FEE CATEGORY'], 'merge' => 4],
        ['type' => 'header', 'cells' => ['Fee Category', 'Applied Amount (PHP)', 'Share of Total', 'Stream'], 'formats' => ['', 'money', 'right', '']],
    ];

    $catSumC = 0;
    foreach ($d['fee_categories'] as $x) {
        $c = PaymentReportFormatter::centavos($x['total'] ?? '0.00');
        $catSumC += $c;
        $summaryRows[] = [
            'type' => 'data',
            'cells' => [(string) $x['label'], PaymentMoney::signedCentavosToDecimalString($c), PaymentReportFormatter::percentOf($c, $officialC), 'Academic Fee'],
            'formats' => ['', 'money', '', ''],
        ];
    }
    $summaryRows[] = [
        'type' => 'total',
        'cells' => ['TOTAL BY FEE CATEGORY', PaymentMoney::signedCentavosToDecimalString($catSumC), $officialC > 0 ? '100.0%' : '0.0%', ''],
        'formats' => ['', 'money', '', ''],
    ];

    $summaryRows[] = ['type' => 'blank'];
    $summaryRows[] = ['type' => 'section', 'cells' => ['4. COLLECTIONS BY PAYMENT CHANNEL'], 'merge' => 4];
    $summaryRows[] = ['type' => 'header', 'cells' => ['Payment Channel', 'Applied Amount (PHP)', 'Share of Total', 'Stream'], 'formats' => ['', 'money', 'right', '']];
    $chanSumC = 0;
    foreach ($d['payment_channels'] as $x) {
        $c = PaymentReportFormatter::centavos($x['total'] ?? '0.00');
        $chanSumC += $c;
        $summaryRows[] = [
            'type' => 'data',
            'cells' => [(string) $x['label'], PaymentMoney::signedCentavosToDecimalString($c), PaymentReportFormatter::percentOf($c, $officialC), 'Official Channel'],
            'formats' => ['', 'money', '', ''],
        ];
    }
    $summaryRows[] = [
        'type' => 'total',
        'cells' => ['TOTAL BY PAYMENT CHANNEL', PaymentMoney::signedCentavosToDecimalString($chanSumC), $officialC > 0 ? '100.0%' : '0.0%', ''],
        'formats' => ['', 'money', '', ''],
    ];

    // Sheet 2: Verified Collections Register
    $collRows = [
        ['type' => 'title', 'cells' => ['BESTLINK COLLEGE OF THE PHILIPPINES — VERIFIED ACADEMIC COLLECTIONS'], 'merge' => 7],
        ['type' => 'subtitle', 'cells' => ['A.Y. ' . (string) ($s['academic_year'] ?? '') . ' | ' . (string) ($s['semester'] ?? '') . ' Semester | Generated ' . $nowPht->format('M j, Y g:i A') . ' PHT'], 'merge' => 7],
        ['type' => 'blank'],
        [
            'type' => 'header',
            'cells' => ['#', 'Verified At', 'OR / Reference', 'Student Number', 'Student Name', 'Type / Channel', 'Applied Amount (PHP)'],
            'formats' => ['right', '', '', '', '', '', 'money'],
        ],
    ];
    $sumAppliedC = 0;
    foreach (array_values($d['recent_collections']) as $i => $x) {
        $c = PaymentReportFormatter::centavos($x['total_applied'] ?? '0.00');
        $sumAppliedC += $c;
        $collRows[] = [
            'type' => 'data',
            'cells' => [
                $i + 1,
                (string) ($x['verified_at'] ?? ''),
                (string) ($x['receipt_number'] ?: $x['reference_number'] ?: ''),
                (string) ($x['student_number'] ?? ''),
                (string) ($x['full_name'] ?? ''),
                trim((string) ($x['transaction_type'] ?? '') . ' / ' . (string) ($x['payment_channel'] ?? '')),
                PaymentMoney::signedCentavosToDecimalString($c),
            ],
            'formats' => ['int', '', '', '', '', '', 'money'],
        ];
    }
    $collRows[] = [
        'type' => 'total',
        'cells' => ['', 'GRAND TOTAL', count($d['recent_collections']) . ' record(s)', '', '', '', PaymentMoney::signedCentavosToDecimalString($sumAppliedC)],
        'formats' => ['', '', '', '', '', '', 'money'],
    ];

    SimpleXlsxWriter::downloadFormattedReport(
        'bcp-accounting-collections-' . $nowPht->format('Ymd-His') . '.xlsx',
        [
            ['name' => 'Collection Summary', 'col_widths' => [32, 22, 18, 44], 'landscape' => true, 'rows' => $summaryRows],
            ['name' => 'Verified Collections', 'freeze_row' => 4, 'auto_filter' => 'A4:G' . max(4, count($collRows) - 1), 'col_widths' => [6, 20, 22, 16, 28, 24, 22], 'landscape' => true, 'rows' => $collRows],
        ]
    );
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    header('Content-Type: application/json');
    echo json_encode(['error' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('Accounting collection export: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Unable to export accounting collections.']);
}
