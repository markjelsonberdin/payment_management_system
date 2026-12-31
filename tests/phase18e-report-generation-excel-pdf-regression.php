<?php
declare(strict_types=1);

/**
 * Phase 18E: Real Excel (XLSX) & Native PDF Report Generation Accuracy Regression Suite.
 *
 * Verifies on Live MariaDB 11.8.8 + PHP-CGI:
 *  1. SimpleXlsxWriter::createFormattedWorkbook() multi-sheet styles, numeric currency cells,
 *     auto-widths, merges, freeze panes, autoFilter, and formula-injection neutralization.
 *  2. SimplePdfReportWriter binary %PDF-1.4 validity, multi-page header repetition, ASCII-safe
 *     PHP currency formatting, and clean stream structure.
 *  3. Exact row & centavo accuracy across ALL 6 report endpoints:
 *     - export-history.php (Multi-sheet XLSX, excludes sandbox test payments)
 *     - export-collection-pdf.php (Native PDF, exact KPIs & totals matching XLSX)
 *     - export-cashier-history.php (Multi-sheet XLSX, OR-04 void deduction, strict cashier scope)
 *     - export-cashier-history-pdf.php (Native PDF, exact Academic + School Sales net cash)
 *     - export-school-sales-report.php (Separated 3-sheet XLSX + Native PDF)
 *     - export-accounting-collections.php (Multi-sheet XLSX, clean % efficiency)
 *  4. RBAC 403 enforcement & zero PHP (float)/floatval() casts across report export files.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentMoney.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentReportFormatter.php';
require_once ROOT_PATH . '/modules/payment/includes/SimpleXlsxWriter.php';
require_once ROOT_PATH . '/modules/payment/includes/SimplePdfReportWriter.php';

$pass = 0;
$fail = 0;
function p18eAssert(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

$extractPdfText = static function (string $pdfBinary): string {
    $out = '';
    if (preg_match_all('/\/Length\s+(\d+)\s*>>\s*\r?\nstream\r?\n/s', $pdfBinary, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $idx => $match) {
            $len = (int) $m[1][$idx][0];
            $start = (int) $match[1] + strlen($match[0]);
            $raw = substr($pdfBinary, $start, $len);
            $inflated = @gzuncompress($raw);
            $out .= ($inflated !== false ? $inflated : $raw) . "\n";
        }
    }
    return $out;
};

$extractXlsxInfo = static function (string $xlsxBinary): array {
    $files = [];
    if (class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'p18e_xlsx_');
        file_put_contents($tmp, $xlsxBinary);
        try {
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) {
                return ['valid' => false];
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $files[$name] = (string) $zip->getFromIndex($i);
            }
            $zip->close();
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    } else {
        // Pure-PHP PKZIP parser fallback when ext-zip is not enabled in test CLI
        $pos = 0;
        $len = strlen($xlsxBinary);
        while ($pos + 30 <= $len && substr($xlsxBinary, $pos, 4) === "PK\x03\x04") {
            $hdr = unpack('vver/vflag/vmethod/vmtime/vmdate/Vcrc/Vcomp/Vuncomp/vnameLen/vextraLen', substr($xlsxBinary, $pos + 4, 26));
            $name = substr($xlsxBinary, $pos + 30, $hdr['nameLen']);
            $dataStart = $pos + 30 + $hdr['nameLen'] + $hdr['extraLen'];
            $compData = substr($xlsxBinary, $dataStart, $hdr['comp']);
            $raw = $hdr['method'] === 8 ? (string) @gzinflate($compData) : $compData;
            $files[$name] = $raw;
            $pos = $dataStart + $hdr['comp'];
        }
        if ($files === []) {
            return ['valid' => false];
        }
    }
    $hasStyles = isset($files['xl/styles.xml']);
    $wbXml = (string) ($files['xl/workbook.xml'] ?? '');
    $sheetNames = [];
    if (preg_match_all('/<sheet\s+name="([^"]+)"/', $wbXml, $sm)) {
        $sheetNames = $sm[1];
    }
    $sheetsXml = [];
    for ($i = 1; $i <= count($sheetNames); $i++) {
        $sheetsXml[$sheetNames[$i - 1]] = (string) ($files["xl/worksheets/sheet{$i}.xml"] ?? '');
    }
    return ['valid' => $wbXml !== '', 'has_styles' => $hasStyles, 'sheet_names' => $sheetNames, 'sheets' => $sheetsXml];
};

// ============================================================================
// PART 1: Unit Tests — Formatted XLSX & Native PDF Writers + Zero-Float Guard
// ============================================================================
$unitXlsxPath = SimpleXlsxWriter::createFormattedWorkbook([
    [
        'name' => 'Summary',
        'col_widths' => [30, 18],
        'rows' => [
            ['type' => 'title', 'cells' => ['BESTLINK COLLEGE OF THE PHILIPPINES'], 'merge' => 2],
            ['type' => 'header', 'cells' => ['Label', 'Amount (PHP)'], 'formats' => ['', 'money']],
            ['type' => 'data', 'cells' => ['=HYPERLINK("bad")', '1250.50'], 'formats' => ['', 'money']],
            ['type' => 'data', 'cells' => ['+cmd|calc', '-50.00'], 'formats' => ['', 'money']],
            ['type' => 'total', 'cells' => ['GRAND TOTAL', '1200.50'], 'formats' => ['', 'money']],
        ],
    ],
    [
        'name' => 'Details',
        'freeze_row' => 2,
        'auto_filter' => 'A2:B4',
        'rows' => [
            ['type' => 'title', 'cells' => ['DETAILS'], 'merge' => 2],
            ['type' => 'header', 'cells' => ['Item', 'Amount'], 'formats' => ['', 'money']],
            ['type' => 'data', 'cells' => ['Tuition', '1200.50'], 'formats' => ['', 'money']],
        ],
    ],
]);
$unitInfo = $extractXlsxInfo((string) file_get_contents($unitXlsxPath));
@unlink($unitXlsxPath);

$sumXmlDecoded = html_entity_decode($unitInfo['sheets']['Summary'] ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
p18eAssert(
    ($unitInfo['valid'] ?? false) === true
        && ($unitInfo['has_styles'] ?? false) === true
        && ($unitInfo['sheet_names'] ?? []) === ['Summary', 'Details']
        && str_contains($unitInfo['sheets']['Summary'] ?? '', '<mergeCell ref="A1:B1"/>')
        && str_contains($unitInfo['sheets']['Summary'] ?? '', 't="n"><v>1250.50</v>')
        && str_contains($unitInfo['sheets']['Summary'] ?? '', 't="n"><v>-50.00</v>')
        && str_contains($sumXmlDecoded, "'=HYPERLINK")
        && str_contains($sumXmlDecoded, "'+cmd|calc")
        && str_contains($unitInfo['sheets']['Details'] ?? '', 'ySplit="2"')
        && str_contains($unitInfo['sheets']['Details'] ?? '', '<autoFilter ref="A2:B4"/>'),
    'Unit XLSX: SimpleXlsxWriter::createFormattedWorkbook emits multi-sheet styles, numeric currency cells, merges, freeze pane, autoFilter & formula neutralization'
);

$pdfWriter = new SimplePdfReportWriter('L');
$pdfWriter->addHeader(
    'Unit Multi-Page Financial Report',
    'Testing pagination and ASCII-safe PHP currency rendering',
    [['Period', '2026-12-01 to 2026-12-30'], ['Scope', 'All Official']],
    'Dec 30, 2026 2:00 PM PHT',
    'QA Auditor'
);
$pdfWriter->addKpiCards([
    ['label' => 'Total Collected', 'value' => '₱ 12,345.67', 'sub' => 'Verified', 'tone' => 'success'],
    ['label' => 'Transactions', 'value' => '45', 'sub' => 'Rows', 'tone' => 'navy'],
]);
$manyRows = [];
for ($i = 1; $i <= 45; $i++) {
    $manyRows[] = [(string) $i, "OR-2026-{$i}", "Student {$i} (BSIT)", 'PHP 250.00'];
}
$pdfWriter->addTable(
    [
        ['label' => '#', 'width' => 10, 'align' => 'R'],
        ['label' => 'Receipt', 'width' => 25, 'align' => 'L'],
        ['label' => 'Student', 'width' => 45, 'align' => 'L'],
        ['label' => 'Amount', 'width' => 20, 'align' => 'R'],
    ],
    $manyRows,
    ['', 'GRAND TOTAL', '45 rows', 'PHP 11,250.00']
);
$pdfWriter->addSignatoryBlock('QA Auditor', 'Accounting Manager');
$unitPdf = $pdfWriter->render();
$unitPdfText = $extractPdfText($unitPdf);

p18eAssert(
    str_starts_with($unitPdf, '%PDF-1.4')
        && str_contains($unitPdf, 'xref')
        && str_contains($unitPdf, '%%EOF')
        && preg_match('/\/Count\s+([2-9]|\d{2,})\b/', $unitPdf) === 1
        && str_contains($unitPdfText, 'PHP  12,345.67') === false
        && str_contains($unitPdfText, 'PHP 12,345.67')
        && str_contains($unitPdfText, 'Page 1 of 2')
        && str_contains($unitPdfText, 'Page 2 of 2')
        && str_contains($unitPdfText, 'GRAND TOTAL'),
    'Unit PDF: SimplePdfReportWriter generates valid multi-page %PDF-1.4 with repeating headers, ASCII-safe PHP currency & Page X of Y footers'
);

// Zero (float) / floatval() static check across all report export files
$stripComments = static function (string $source): string {
    $out = '';
    foreach (token_get_all($source) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
};
$exportPhpFiles = [
    'modules/payment/includes/SimpleXlsxWriter.php',
    'modules/payment/includes/PaymentReportFormatter.php',
    'modules/payment/api/export-history.php',
    'modules/payment/api/export-collection-pdf.php',
    'modules/payment/api/export-cashier-history.php',
    'modules/payment/api/export-cashier-history-pdf.php',
    'modules/payment/api/export-accounting-collections.php',
    'modules/payment/api/export-school-sales-report.php',
];
$floatHits = [];
foreach ($exportPhpFiles as $rel) {
    $src = $stripComments((string) file_get_contents(ROOT_PATH . '/' . $rel));
    if (preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $src)) {
        $floatHits[] = $rel;
    }
}
p18eAssert($floatHits === [], 'Zero-Float Static: zero (float) or floatval() casts across all 8 report export PHP files (' . implode(', ', $floatHits) . ')');

// ============================================================================
// PART 2: Live MariaDB 11.8.8 + PHP-CGI E2E Accuracy Verification
// ============================================================================
$cgiCandidates = array_filter([
    (string) (getenv('RBAC_EV_PHP_CGI') ?: ''),
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi.exe',
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi',
    'C:/xampp/php/php-cgi.exe',
]);
$cgi = '';
foreach ($cgiCandidates as $cand) {
    if ($cand !== '' && is_file($cand)) {
        $cgi = $cand;
        break;
    }
}
if ($cgi === '') {
    throw new RuntimeException('BLOCKED: php-cgi executable is required for Phase 18E live endpoint tests.');
}

$srv = academicTestServer();
$coreDb = 'p18e_core_test';
$payDb = 'p18e_pay_test';
$sessDir = sys_get_temp_dir() . '/p18e-cgi-' . bin2hex(random_bytes(8));
$tempFiles = [];

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    academicTestPdoOptions()
);
academicTestApplySession($rootPdo);

$importSql = static function (string $dbName, string $sqlPath) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%s --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        escapeshellarg((string) $srv['port']),
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($dbName),
        $sqlPath
    );
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('SQL import failed (' . basename($sqlPath) . '): ' . implode("\n", array_slice($out, 0, 10)));
    }
};

try {
    foreach ([$coreDb, $payDb] as $dbName) {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        $rootPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $importSql($coreDb, ROOT_PATH . '/database/pms_core_schema.sql');
    $importSql($payDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    $corePdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb), $srv['user'], $srv['pass'], academicTestPdoOptions());
    $payPdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb), $srv['user'], $srv['pass'], academicTestPdoOptions());
    academicTestApplySession($corePdo);
    academicTestApplySession($payPdo);

    if (!mkdir($sessDir, 0700)) {
        throw new RuntimeException('Cannot create PHP-CGI session directory.');
    }

    // Seed Core users & roles
    $mgrId = 9918501;
    $cashierId = 9918502;
    $otherCashierId = 9918503;
    $studentUserId = 9918504;
    $pwdHash = '$2y$10$' . str_repeat('x', 53);

    $corePdo->exec("INSERT IGNORE INTO roles (role_key, label, is_system) VALUES ('accounting_manager','Accounting Manager',1),('cashier','Cashier',1),('student','Student',1)");
    $insU = $corePdo->prepare("INSERT INTO users (id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at) VALUES (?, ?, ?, ?, ?, ?, 'active', 0, NOW())");
    $insU->execute([$mgrId, 'p18e-mgr', 'p18e-mgr@example.invalid', $pwdHash, 'Maria Santos', 'accounting_manager']);
    $insU->execute([$cashierId, 'p18e-csh', 'p18e-csh@example.invalid', $pwdHash, 'Juan Dela Cruz', 'cashier']);
    $insU->execute([$otherCashierId, 'p18e-csh2', 'p18e-csh2@example.invalid', $pwdHash, 'Other Cashier', 'cashier']);
    $insU->execute([$studentUserId, 'p18e-stu', 'p18e-stu@example.invalid', $pwdHash, 'Pedro Reyes', 'student']);

    foreach (['report.view', 'report.export', 'ledger.view', 'ledger.export'] as $p) {
        $corePdo->prepare("INSERT INTO role_permissions (role_key, module_key, granted) VALUES ('accounting_manager', ?, 1) ON DUPLICATE KEY UPDATE granted=1")->execute([$p]);
    }
    foreach (['payment.walkin_history', 'payment.cashier_dashboard', 'payment.school_sales'] as $p) {
        $corePdo->prepare("INSERT INTO role_permissions (role_key, module_key, granted) VALUES ('cashier', ?, 1) ON DUPLICATE KEY UPDATE granted=1")->execute([$p]);
    }

    // Seed Payment DB academic billing + official walk-in + live QRPh + sandbox test payment (must NOT count!)
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $nowSql = $today . ' 10:30:00';
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (18501, {$studentUserId}, 'S2026018501', 'Reyes, Pedro', 'BSIT', '3', 'Enrolled')");
    $payPdo->exec("INSERT INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1851, 'Tuition Fee', 40, 'Active'), (1852, 'Miscellaneous Fee', 20, 'Active')");
    $payPdo->exec("INSERT INTO fees (fee_id, fee_code, category_id, fee_name, default_amount, is_required, status) VALUES (18501, 'TUI-18501', 1851, 'BSIT Tuition', 5000.00, 1, 'Active'), (18502, 'MISC-18502', 1852, 'Misc Package', 1500.00, 1, 'Active')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status) VALUES (18501, 18501, '2026-2027', '1st', 'Enrollment', 6500.00, 0.00, 2749.50, 'Partial')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount) VALUES (18501, 18501, 18502, 'Misc Package', 'Enrollment', 1500.00, 0.00, 1500.00), (18502, 18501, 18501, 'BSIT Tuition', 'Enrollment', 5000.00, 0.00, 5000.00)");

    // Payment 1: Walk-In Cash (1,500.00) by Cashier Juan
    $payPdo->exec("INSERT INTO payments (payment_id, student_id, billing_id, verified_by, transaction_type, payment_method, payment_channel, amount, cash_received, change_amount, reference_number, receipt_number, payment_status, payment_date, verified_at, created_at, gateway_environment, remarks) VALUES (18501, 18501, 18501, {$cashierId}, 'Walk-in', 'Walk-in', 'Cash', 1500.00, 2000.00, 500.00, 'WLK-18501', 'OR-2026-18501', 'Verified', '{$today}', '{$nowSql}', '{$nowSql}', 'live', 'Walk-in misc payment')");
    $payPdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount, allocated_at) VALUES (18501, 18501, 1500.00, '{$nowSql}')");

    // Payment 2: Live PayMongo QR Ph (2,250.50) with provider payment_intent_id evidence
    $payPdo->exec("INSERT INTO payments (payment_id, student_id, billing_id, verified_by, transaction_type, payment_method, payment_channel, payment_intent_id, amount, processing_fee, checkout_total, reference_number, receipt_number, payment_status, payment_date, verified_at, created_at, gateway_environment, remarks) VALUES (18502, 18501, 18501, {$mgrId}, 'Online', 'Online', 'QRPh', 'pi_live_18502', 2250.50, 25.00, 2275.50, 'QRP-18502', 'OR-2026-18502', 'Verified', '{$today}', '{$nowSql}', '{$nowSql}', 'live', 'Live QR Ph tuition')");
    $payPdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount, allocated_at) VALUES (18502, 18502, 2250.50, '{$nowSql}')");
    $payPdo->exec("INSERT INTO paymongo_transactions (payment_id, payment_intent_id, event_type, amount, convenience_fee, total_charged, signature_verified, processing_status) VALUES (18502, 'pi_live_18502', 'payment.paid', 2250.50, 25.00, 2275.50, 1, 'Processed')");

    // Payment 3: Sandbox test payment (999.00) — MUST NOT be counted in official verified total (3,750.50)!
    $payPdo->exec("INSERT INTO payments (payment_id, student_id, billing_id, verified_by, transaction_type, payment_method, payment_channel, amount, reference_number, payment_status, payment_date, verified_at, created_at, gateway_environment, remarks) VALUES (18503, 18501, 18501, {$mgrId}, 'Online', 'Online', 'QRPh', 999.00, 'TEST-18503', 'Verified', '{$today}', '{$nowSql}', '{$nowSql}', 'test', 'Sandbox smoke test')");

    // Seed School Sales: Gross 500.00 (PE Shirt 350.00 + ID Lace 150.00), Void/Refunded 150.00 -> Net 350.00
    $payPdo->exec("INSERT INTO cashier_transactions (cashier_transaction_id, transaction_number, transaction_type, student_id, cashier_user_id, academic_year_snapshot, fee_total, school_sale_total, grand_total, cash_received, change_amount, official_receipt_number, idempotency_key, correlation_id, status, completed_at) VALUES (18501, 'CT-2026-18501', 'SCHOOL_SALE', 18501, {$cashierId}, '2026-2027', 0.00, 500.00, 500.00, 500.00, 0.00, 'SS-2026-18501', 'idem-ct-18501', '33333333-3333-4333-8333-333333331851', 'Completed', '{$nowSql}')");
    $payPdo->exec("INSERT INTO cash_sales (cash_sale_id, cashier_transaction_id, student_id, cashier_id, receipt_number, academic_year_snapshot, year_level_snapshot, total_amount, cash_received, change_amount, sale_status, remarks, sold_at) VALUES (18501, 18501, 18501, {$cashierId}, 'SS-2026-18501', '2026-2027', '3', 500.00, 500.00, 0.00, 'Completed', 'PE uniform + lace', '{$nowSql}')");
    $payPdo->exec("INSERT INTO cash_sale_items (cash_sale_line_id, cash_sale_id, category_name_snapshot, item_name_snapshot, unit_price_snapshot, quantity, line_total) VALUES (18501, 18501, 'Uniforms', 'PE Shirt', 350.00, 1, 350.00), (18502, 18501, 'Accessories', 'ID Lace', 150.00, 1, 150.00)");
    $payPdo->exec("INSERT INTO cashier_sale_voids (cashier_sale_void_id, original_cashier_transaction_id, original_cash_sale_id, cashier_user_id, refund_slip_number, refund_total, cash_refunded, reason, idempotency_key, correlation_id, status, completed_at) VALUES (18501, 18501, 18501, {$cashierId}, 'RFD-2026-18501', 150.00, 150.00, 'Damaged strap', 'idem-void-18501', '11111111-1111-4111-8111-111111111851', 'Completed', '{$nowSql}')");
    $payPdo->exec("INSERT INTO cash_sale_line_reversals (cash_sale_line_reversal_id, cashier_sale_void_id, original_cash_sale_id, original_cash_sale_line_id, quantity_snapshot, unit_price_snapshot, refunded_line_total, item_name_snapshot) VALUES (18501, 18501, 18501, 18502, 1, 150.00, 150.00, 'ID Lace')");

    // Seed another cashier's sale (must NEVER appear in Cashier Juan's report)
    $payPdo->exec("INSERT INTO cash_sales (cash_sale_id, student_id, cashier_id, receipt_number, academic_year_snapshot, year_level_snapshot, total_amount, cash_received, change_amount, sale_status, remarks, sold_at) VALUES (18502, 18501, {$otherCashierId}, 'SS-OTHER-999', '2026-2027', '3', 800.00, 800.00, 0.00, 'Completed', 'Other cashier', '{$nowSql}')");
    $payPdo->exec("INSERT INTO cash_sale_items (cash_sale_line_id, cash_sale_id, category_name_snapshot, item_name_snapshot, unit_price_snapshot, quantity, line_total) VALUES (18503, 18502, 'Books', 'Physics Book', 800.00, 1, 800.00)");

    // Seed Daily Cash Closing for Cashier Juan (Opening 200.00 + Sales 500.00 - Refund 150.00 = Expected 550.00, Actual 550.00, Variance 0.00)
    $payPdo->exec("INSERT INTO school_sales_daily_closings (closing_id, business_date, cashier_user_id, opening_cash, cash_sales_total, approved_refunds_total, expected_cash, actual_cash, variance_amount, status, cashier_remarks, verification_remarks, submitted_at, verified_at, correlation_id) VALUES (18501, '{$today}', {$cashierId}, 200.00, 500.00, 150.00, 550.00, 550.00, 0.00, 'VERIFIED', 'Exact count', 'Verified clean', '{$nowSql}', '{$nowSql}', '22222222-2222-4222-8222-222222221851')");

    $actors = [
        'manager' => ['id' => $mgrId, 'name' => 'Maria Santos', 'role' => 'accounting_manager'],
        'cashier' => ['id' => $cashierId, 'name' => 'Juan Dela Cruz', 'role' => 'cashier'],
        'student' => ['id' => $studentUserId, 'name' => 'Pedro Reyes', 'role' => 'student'],
    ];

    $cgiGet = static function (string $actorKey, string $relPath, string $qs = '') use ($cgi, $sessDir, $actors, $srv, $coreDb, $payDb, &$tempFiles): array {
        $actor = $actors[$actorKey];
        $sid = bin2hex(random_bytes(16));
        $sfile = $sessDir . '/sess_' . $sid;
        $sdata = [
            'user_id' => $actor['id'],
            'user_name' => $actor['name'],
            'full_name' => $actor['name'],
            'user_role' => $actor['role'],
            'user_role_key' => $actor['role'],
            'login_at' => time(),
            'last_activity' => time(),
            'csrf_token' => bin2hex(random_bytes(16)),
        ];
        $enc = '';
        foreach ($sdata as $k => $v) {
            $enc .= $k . '|' . serialize($v);
        }
        file_put_contents($sfile, $enc);
        $tempFiles[] = $sfile;

        $env = [];
        foreach (['SystemRoot', 'SYSTEMROOT', 'WINDIR', 'PATH', 'Path', 'TEMP', 'TMP', 'COMSPEC'] as $ek) {
            if (getenv($ek) !== false) {
                $env[$ek] = (string) getenv($ek);
            }
        }
        $env += [
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => 'GET',
            'SCRIPT_FILENAME' => ROOT_PATH . $relPath,
            'SCRIPT_NAME' => $relPath,
            'PHP_SELF' => $relPath,
            'REQUEST_URI' => $relPath . ($qs !== '' ? '?' . $qs : ''),
            'QUERY_STRING' => $qs,
            'DOCUMENT_ROOT' => ROOT_PATH,
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => '80',
            'HTTP_HOST' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_COOKIE' => 'SMS2SESSID=' . $sid,
            'SMS2_DB_HOST' => $srv['host'],
            'SMS2_DB_PORT' => (string) $srv['port'],
            'SMS2_DB_DATABASE' => $coreDb,
            'SMS2_DB_USER' => $srv['user'],
            'SMS2_DB_PASS' => $srv['pass'],
            'PAYMENT_DB_HOST' => $srv['host'],
            'PAYMENT_DB_PORT' => (string) $srv['port'],
            'PAYMENT_DB_DATABASE' => $payDb,
            'PAYMENT_DB_USER' => $srv['user'],
            'PAYMENT_DB_PASS' => $srv['pass'],
            'APP_ENV' => 'test',
        ];
        $outF = $sessDir . '/out-' . $sid;
        $errF = $sessDir . '/err-' . $sid;
        array_push($tempFiles, $outF, $errF);
        $proc = proc_open(
            [$cgi, '-d', 'session.save_path=' . $sessDir, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $errF],
            [0 => ['pipe', 'r'], 1 => ['file', $outF, 'w'], 2 => ['file', $errF, 'a']],
            $pipes,
            ROOT_PATH,
            $env,
            ['bypass_shell' => true]
        );
        fclose($pipes[0]);
        $rc = proc_close($proc);
        $raw = (string) file_get_contents($outF);
        if ($rc !== 0) {
            throw new RuntimeException('php-cgi failed (' . $rc . '): ' . (string) file_get_contents($errF));
        }
        $parts = preg_split('/\r?\n\r?\n/', $raw, 2);
        $hdrs = $parts[0] ?? '';
        $body = $parts[1] ?? '';
        $status = preg_match('/^Status:\s*(\d+)/mi', $hdrs, $m) ? (int) $m[1] : 200;
        return ['status' => $status, 'headers' => $hdrs, 'body' => $body];
    };

    // 1. Live Collection Excel (export-history.php)
    $r1 = $cgiGet('manager', '/modules/payment/api/export-history.php');
    $x1 = $extractXlsxInfo($r1['body']);
    p18eAssert(
        $r1['status'] === 200
            && ($x1['valid'] ?? false) === true
            && ($x1['sheet_names'] ?? []) === ['Executive Summary', 'Payment Transactions']
            && str_contains($x1['sheets']['Executive Summary'] ?? '', 't="n"><v>3750.50</v>')
            && str_contains($x1['sheets']['Executive Summary'] ?? '', 'Miscellaneous Fee')
            && str_contains($x1['sheets']['Executive Summary'] ?? '', 'Tuition Fee')
            && str_contains($x1['sheets']['Payment Transactions'] ?? '', 'OR-2026-18501')
            && str_contains($x1['sheets']['Payment Transactions'] ?? '', 'OR-2026-18502')
            && str_contains($x1['sheets']['Payment Transactions'] ?? '', 'Juan Dela Cruz')
            && str_contains($x1['sheets']['Payment Transactions'] ?? '', 'GRAND TOTAL')
            && str_contains($x1['sheets']['Payment Transactions'] ?? '', 'OFFICIAL NET: 3750.50'),
        'Live XLSX export-history.php: 2 styled sheets, exact official net 3750.50 (sandbox 999 excluded), fee categories, verifier names & Grand Total'
    );

    // 2. Live Collection PDF (export-collection-pdf.php)
    $r2 = $cgiGet('manager', '/modules/payment/api/export-collection-pdf.php');
    $p2Txt = $extractPdfText($r2['body']);
    p18eAssert(
        $r2['status'] === 200
            && stripos($r2['headers'], 'application/pdf') !== false
            && str_starts_with($r2['body'], '%PDF-1.4')
            && str_contains($r2['body'], '%%EOF')
            && str_contains($p2Txt, 'BESTLINK COLLEGE OF THE PHILIPPINES')
            && str_contains($p2Txt, 'PHP 3,750.50')
            && str_contains($p2Txt, 'OR-2026-18501')
            && str_contains($p2Txt, 'OR-2026-18502')
            && str_contains($p2Txt, 'GRAND TOTAL'),
        'Live PDF export-collection-pdf.php: valid %PDF-1.4 with exact PHP 3,750.50 KPI/Grand Total matching Excel'
    );

    // 3. Live Cashier History Excel (export-cashier-history.php)
    $r3 = $cgiGet('cashier', '/modules/payment/api/export-cashier-history.php');
    $x3 = $extractXlsxInfo($r3['body']);
    p18eAssert(
        $r3['status'] === 200
            && ($x3['valid'] ?? false) === true
            && ($x3['sheet_names'] ?? []) === ['Cashier Summary', 'Cashier Transactions']
            && str_contains($x3['sheets']['Cashier Summary'] ?? '', 't="n"><v>1500.00</v>')
            && str_contains($x3['sheets']['Cashier Summary'] ?? '', 't="n"><v>350.00</v>')
            && str_contains($x3['sheets']['Cashier Summary'] ?? '', 't="n"><v>1850.00</v>')
            && !str_contains($x3['sheets']['Cashier Transactions'] ?? '', 'SS-OTHER-999'),
        'Live XLSX export-cashier-history.php: Cashier-scoped 2-sheet report with exact Academic 1500.00 + Net Sales 350.00 (after 150.00 void) = 1850.00 and zero other-cashier leak'
    );

    // 4. Live Cashier History PDF (export-cashier-history-pdf.php)
    $r4 = $cgiGet('cashier', '/modules/payment/api/export-cashier-history-pdf.php');
    $p4Txt = $extractPdfText($r4['body']);
    p18eAssert(
        $r4['status'] === 200
            && stripos($r4['headers'], 'application/pdf') !== false
            && str_starts_with($r4['body'], '%PDF-1.4')
            && str_contains($p4Txt, 'PHP 1,500.00')
            && str_contains($p4Txt, 'PHP 350.00')
            && str_contains($p4Txt, 'PHP 1,850.00')
            && !str_contains($p4Txt, 'SS-OTHER-999'),
        'Live PDF export-cashier-history-pdf.php: valid %PDF-1.4 matching exact Cashier totals and strict scope'
    );

    // 5. Live Separated School Sales Excel & PDF (export-school-sales-report.php)
    $qsSs = http_build_query(['start_date' => $today, 'end_date' => $today, 'format' => 'xlsx']);
    $r5x = $cgiGet('manager', '/modules/payment/api/export-school-sales-report.php', $qsSs);
    $x5 = $extractXlsxInfo($r5x['body']);
    p18eAssert(
        $r5x['status'] === 200
            && ($x5['valid'] ?? false) === true
            && ($x5['sheet_names'] ?? []) === ['School Sales Summary', 'Daily Cash Closings', 'Cash Sales Detail']
            && str_contains($x5['sheets']['School Sales Summary'] ?? '', 't="n"><v>1300.00</v>')
            && str_contains($x5['sheets']['School Sales Summary'] ?? '', 't="n"><v>150.00</v>')
            && str_contains($x5['sheets']['School Sales Summary'] ?? '', 't="n"><v>1150.00</v>')
            && str_contains($x5['sheets']['Daily Cash Closings'] ?? '', 't="n"><v>550.00</v>'),
        'Live XLSX export-school-sales-report.php: 3-sheet separated Non-Academic report with exact Gross 1300.00, Refunded 150.00, Net 1150.00 & Daily Closings'
    );

    $qsSsPdf = http_build_query(['start_date' => $today, 'end_date' => $today, 'format' => 'pdf']);
    $r5p = $cgiGet('manager', '/modules/payment/api/export-school-sales-report.php', $qsSsPdf);
    $p5Txt = $extractPdfText($r5p['body']);
    p18eAssert(
        $r5p['status'] === 200
            && stripos($r5p['headers'], 'application/pdf') !== false
            && str_starts_with($r5p['body'], '%PDF-1.4')
            && str_contains($p5Txt, 'SCHOOL SALES ONLY')
            && str_contains($p5Txt, 'PHP 1,300.00')
            && str_contains($p5Txt, 'PHP 150.00')
            && str_contains($p5Txt, 'PHP 1,150.00'),
        'Live PDF export-school-sales-report.php: valid %PDF-1.4 with SCHOOL SALES ONLY disclosure and exact Net PHP 1,150.00'
    );

    // 6. Live Accounting Collections Excel (export-accounting-collections.php)
    $r6 = $cgiGet('manager', '/modules/payment/api/export-accounting-collections.php', 'academic_year=2026-2027&semester=1st&period=today');
    $x6 = $extractXlsxInfo($r6['body']);
    p18eAssert(
        $r6['status'] === 200
            && ($x6['valid'] ?? false) === true
            && ($x6['sheet_names'] ?? []) === ['Collection Summary', 'Verified Collections']
            && str_contains($x6['sheets']['Collection Summary'] ?? '', 't="n"><v>3750.50</v>')
            && str_contains($x6['sheets']['Collection Summary'] ?? '', '57.7%'),
        'Live XLSX export-accounting-collections.php: styled 2-sheet report with exact 3750.50 and clean rounded efficiency 57.7%'
    );

    // 7. RBAC Enforcement (Student denied on all staff report exports)
    $rDenyPdf = $cgiGet('student', '/modules/payment/api/export-collection-pdf.php');
    $rDenySs = $cgiGet('student', '/modules/payment/api/export-school-sales-report.php', $qsSsPdf);
    $rDenyCash = $cgiGet('student', '/modules/payment/api/export-cashier-history-pdf.php');
    p18eAssert(
        $rDenyPdf['status'] === 403 && $rDenySs['status'] === 403 && $rDenyCash['status'] === 403,
        'RBAC Enforcement: unauthorized Student role receives HTTP 403 on all PDF/School Sales report exports'
    );

    echo "\nPhase 18E Report Generation (Excel & PDF) Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    foreach ($tempFiles as $tf) {
        if (is_file($tf)) {
            @unlink($tf);
        }
    }
    if (is_dir($sessDir)) {
        @rmdir($sessDir);
    }
    foreach ([$coreDb, $payDb] as $dbName) {
        try {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        } catch (Throwable) {
        }
    }
}
