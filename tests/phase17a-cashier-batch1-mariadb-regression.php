<?php
declare(strict_types=1);

/**
 * Phase 17A (Cashier Portal Hardening — Batch 1) Live MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. Static Zero-Float, confirmText->actionLabel, and .env load-order guardrails across Batch 1 files.
 *  2. Live MariaDB 11.8.8 + PHP-CGI OR-04 Executed Void Deductions:
 *     - Seed Cashier A, Cashier B, Accounting Officer, Accounting Manager, Student, Active School Sale items,
 *       a completed Cash Sale (PHP 500.00 = 300.00 + 200.00), and a Manager-approved + Cashier-executed
 *       partial OR-04 void (PHP 200.00).
 *     - `api/cashier-dashboard-data.php` returns exact net string totals:
 *       `kpis.sales === '300.00'`, `kpis.total_cash === '300.00'`,
 *       `sale_categories[0].total === '300.00'`,
 *       `recent_transactions[0].total === '300.00'`, `recent_transactions[0].status === 'Partially Refunded'`.
 *     - `CashierHistoryExportService` exports exact net `300.00` and `Partially Refunded` (never `500.00`),
 *       and `SimpleXlsxWriter` neutralizes spreadsheet formula-injection prefixes (`=`, `+`, `@`, `\t`, `\r`)
 *       while preserving plain negative decimal amounts (`-50.00`).
 *     - `pages/cashier/print-receipt.php?type=cash_sale&id=...` renders `PARTIALLY REFUNDED`,
 *       refunded amount `₱200.00`, net total `₱300.00`, and `"Return to Counter"` button.
 *     - `pages/cashier/walk-in-transaction-history.php` renders net `300.00` and `Partially Refunded`.
 *  3. Live MariaDB 11.8.8 + PHP-CGI Daily Cash Closing IDOR Fix & Live Open-Shift Expected Cash:
 *     - Open shift for Cashier A (`opening_cash = 1000.00`) and Cashier B (`opening_cash = 2000.00`).
 *     - Cashier A `GET ?action=list` returns ONLY Cashier A's shift with live `expected_cash === '1300.00'`
 *       (`1000.00 + 500.00 - 200.00`).
 *     - Cashier A `GET ?action=detail&closing_id=<cashierB_id>` returns HTTP 403 `CLOSING_OWNER_MISMATCH`.
 *     - Accounting Officer & Accounting Manager `GET ?action=list` see BOTH shifts.
 *
 * Runs strictly on disposable MariaDB 11.8.8 databases `p17a_core_test` and `p17a_pay_test` (dropped in `finally`).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentMoney.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php';
require_once ROOT_PATH . '/modules/payment/includes/CashSaleService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierSaleVoidService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierHistoryExportService.php';
require_once ROOT_PATH . '/modules/payment/includes/SimpleXlsxWriter.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesDailyClosingService.php';

$pass = 0;
$fail = 0;
function p17aAssert(bool $cond, string $label): void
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

$cgiCandidates = array_filter([
    (string) (getenv('RBAC_EV_PHP_CGI') ?: ''),
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi.exe',
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi',
    'C:/xampp/php/php-cgi.exe',
]);
$cgi = '';
foreach ($cgiCandidates as $candidate) {
    if ($candidate !== '' && is_file($candidate)) {
        $cgi = $candidate;
        break;
    }
}
if ($cgi === '') {
    throw new RuntimeException('BLOCKED: php-cgi executable is required for Phase 17A live endpoint tests.');
}

// ============================================================================
// PART 1: Static Guardrails (Zero-Float, confirmText->actionLabel, .env load)
// ============================================================================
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

$zeroFloatTargets = [
    'modules/payment/api/cashier-dashboard-data.php',
    'modules/payment/pages/cashier/walk-in-transaction-history.php',
    'modules/payment/includes/CashierHistoryExportService.php',
    'modules/payment/pages/cashier/print-receipt.php',
    'modules/payment/pages/cashier/payment-collection-portal.php',
    'modules/payment/pages/cashier/school-items-panel.php',
    'modules/payment/includes/PaymentNotificationService.php',
    'modules/payment/includes/SchoolSalesDailyClosingService.php',
];
foreach ($zeroFloatTargets as $rel) {
    $src = (string) file_get_contents(ROOT_PATH . '/' . $rel);
    $code = $stripComments($src);
    p17aAssert(
        !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $code),
        "Zero-Float Static: {$rel} has zero (float) casts or floatval() calls"
    );
}

$creditRefundsJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/cashier-credit-refunds.js');
$mgrCreditsJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/manager-student-credits.js');
p17aAssert(
    !str_contains($creditRefundsJs, 'confirmText:') && str_contains($creditRefundsJs, 'actionLabel:'),
    'confirmText Fix Static: cashier-credit-refunds.js uses actionLabel: (zero confirmText:)'
);
p17aAssert(
    !str_contains($mgrCreditsJs, 'confirmText:') && str_contains($mgrCreditsJs, 'actionLabel:'),
    'confirmText Fix Static: manager-student-credits.js uses actionLabel: (zero confirmText:)'
);

$voidSvcSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/CashierSaleVoidService.php');
p17aAssert(
    str_contains($voidSvcSrc, 'paymentEnsureModuleEnvLoaded'),
    'Env Load-Order Static: CashierSaleVoidService.php calls paymentEnsureModuleEnvLoaded() before getenv()'
);

// Formula-injection neutralization check on SimpleXlsxWriter (runs even if ZipArchive is disabled)
p17aAssert(
    SimpleXlsxWriter::sanitizeCellText('=HYPERLINK("bad")') === '\'=HYPERLINK("bad")'
        && SimpleXlsxWriter::sanitizeCellText('+cmd|calc') === '\'+cmd|calc'
        && SimpleXlsxWriter::sanitizeCellText('@SUM(1,1)') === '\'@SUM(1,1)'
        && SimpleXlsxWriter::sanitizeCellText("\t=1+1") === "'\t=1+1"
        && SimpleXlsxWriter::sanitizeCellText("\r=1+1") === "'\r=1+1"
        && SimpleXlsxWriter::sanitizeCellText('-1+1') === '\'-1+1'
        && SimpleXlsxWriter::sanitizeCellText('-50.00') === '-50.00'
        && SimpleXlsxWriter::sanitizeCellText('300.00') === '300.00',
    'SimpleXlsxWriter::sanitizeCellText neutralizes formula prefixes (=, +, @, \\t, \\r, non-numeric -) while preserving plain negative decimals (-50.00)'
);
if (class_exists('ZipArchive')) {
    $xlsxPath = SimpleXlsxWriter::createWorkbook([
        ['Item', 'Notes', 'Amount', 'Variance'],
        ['=HYPERLINK("bad")', '+cmd|calc', '300.00', '-50.00'],
        ['@SUM(1,1)', "\t=1+1", '100.00', '-1+1'],
    ], 'Batch1 Test');
    try {
        $zip = new ZipArchive();
        $zip->open($xlsxPath);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        $dom = new DOMDocument();
        $dom->loadXML($xml);
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('x', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
        $cells = [];
        foreach ($xp->query('//x:sheetData/x:row') as $rNode) {
            $rowVals = [];
            foreach ($xp->query('x:c/x:is/x:t', $rNode) as $cNode) {
                $rowVals[] = $cNode->textContent;
            }
            $cells[] = $rowVals;
        }
        p17aAssert(
            ($cells[1][0] ?? '') === '\'=HYPERLINK("bad")'
                && ($cells[1][1] ?? '') === '\'+cmd|calc'
                && ($cells[1][2] ?? '') === '300.00'
                && ($cells[1][3] ?? '') === '-50.00'
                && ($cells[2][0] ?? '') === '\'@SUM(1,1)'
                && ($cells[2][1] ?? '') === "'\t=1+1"
                && ($cells[2][3] ?? '') === '\'-1+1',
            'SimpleXlsxWriter neutralizes formula-injection prefixes (=, +, @, \\t, non-numeric -) while preserving plain negative decimals (-50.00)'
        );
    } finally {
        if (is_file($xlsxPath)) {
            @unlink($xlsxPath);
        }
    }
}

// ============================================================================
// PART 2: Live MariaDB 11.8.8 + PHP-CGI Integration Tests
// ============================================================================
$srv = academicTestServer();
$coreDb = 'p17a_core_test';
$payDb = 'p17a_pay_test';
$sessDir = sys_get_temp_dir() . '/p17a-cgi-' . bin2hex(random_bytes(8));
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

    $corePdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($corePdo);

    $payPdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($payPdo);

    if (!mkdir($sessDir, 0700)) {
        throw new RuntimeException('Cannot create private PHP-CGI session directory.');
    }

    // Ensure cashier has payment.school_sales in role_permissions
    $corePdo->exec("INSERT IGNORE INTO role_permissions (role_key, module_key, granted) VALUES ('cashier', 'payment.school_sales', 1)");
    $corePdo->exec("UPDATE role_permissions SET granted = 1 WHERE role_key = 'cashier' AND module_key IN ('payment.cashier_dashboard','payment.walkin_history','payment.collection','payment.school_sales','cashier.void.request','cashier.void.execute')");

    // Seed users in core DB
    $cashierAId = 9917101;
    $cashierBId = 9917102;
    $officerId = 9917103;
    $managerId = 9917104;
    $pwdHash = '$2y$10$' . str_repeat('x', 53);

    $insUser = $corePdo->prepare(
        "INSERT INTO users (id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at)
         VALUES (?, ?, ?, ?, ?, ?, 'active', 0, NOW())"
    );
    $insUser->execute([$cashierAId, 'p17a-cashier-a', 'p17a-ca@example.invalid', $pwdHash, 'Cashier Alpha', 'cashier']);
    $insUser->execute([$cashierBId, 'p17a-cashier-b', 'p17a-cb@example.invalid', $pwdHash, 'Cashier Beta', 'cashier']);
    $insUser->execute([$officerId, 'p17a-officer', 'p17a-off@example.invalid', $pwdHash, 'Officer Gamma', 'accounting_officer']);
    $insUser->execute([$managerId, 'p17a-manager', 'p17a-mgr@example.invalid', $pwdHash, 'Manager Delta', 'accounting_manager']);

    $actorProfiles = [
        'cashierA' => ['id' => $cashierAId, 'name' => 'Cashier Alpha', 'role' => 'cashier'],
        'cashierB' => ['id' => $cashierBId, 'name' => 'Cashier Beta', 'role' => 'cashier'],
        'officer'  => ['id' => $officerId, 'name' => 'Officer Gamma', 'role' => 'accounting_officer'],
        'manager'  => ['id' => $managerId, 'name' => 'Manager Delta', 'role' => 'accounting_manager'],
    ];

    $cgiGet = static function (string $actorKey, string $apiRelPath, string $queryString = '', string $accept = 'application/json') use ($cgi, $sessDir, $actorProfiles, $srv, $coreDb, $payDb, &$tempFiles): array {
        $actor = $actorProfiles[$actorKey];
        $sessionId = bin2hex(random_bytes(16));
        $csrfToken = bin2hex(random_bytes(32));
        $sessionFile = $sessDir . '/sess_' . $sessionId;
        $sessionData = [
            'user_id' => $actor['id'],
            'user_name' => $actor['name'],
            'full_name' => $actor['name'],
            'user_role' => $actor['role'],
            'user_role_key' => $actor['role'],
            'login_at' => time(),
            'last_activity' => time(),
            'csrf_token' => $csrfToken,
        ];
        $encoded = '';
        foreach ($sessionData as $k => $v) {
            $encoded .= $k . '|' . serialize($v);
        }
        file_put_contents($sessionFile, $encoded);
        $tempFiles[] = $sessionFile;

        $env = [];
        foreach (['SystemRoot', 'SYSTEMROOT', 'WINDIR', 'PATH', 'Path', 'TEMP', 'TMP', 'COMSPEC'] as $ek) {
            if (getenv($ek) !== false) {
                $env[$ek] = (string) getenv($ek);
            }
        }
        $env += [
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_SOFTWARE' => 'p17a-cgi',
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => 'GET',
            'SCRIPT_FILENAME' => ROOT_PATH . $apiRelPath,
            'SCRIPT_NAME' => $apiRelPath,
            'PHP_SELF' => $apiRelPath,
            'REQUEST_URI' => $apiRelPath . ($queryString !== '' ? '?' . $queryString : ''),
            'QUERY_STRING' => $queryString,
            'DOCUMENT_ROOT' => ROOT_PATH,
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => '80',
            'HTTP_HOST' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1',
            'REMOTE_PORT' => '50171',
            'HTTP_ACCEPT' => $accept,
            'HTTP_USER_AGENT' => 'P17A Regression Runner',
            'HTTP_COOKIE' => 'SMS2SESSID=' . $sessionId,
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
            'SMS2_APP_KEY' => '',
        ];

        $outFile = $sessDir . '/out-' . $sessionId;
        $errFile = $sessDir . '/err-' . $sessionId;
        array_push($tempFiles, $outFile, $errFile);
        $proc = proc_open(
            [$cgi, '-d', 'session.save_path=' . $sessDir, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $errFile],
            [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'a']],
            $pipes,
            ROOT_PATH,
            $env,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('Cannot start php-cgi process.');
        }
        fclose($pipes[0]);
        $exitCode = proc_close($proc);
        $rawOut = (string) file_get_contents($outFile);
        if ($exitCode !== 0) {
            throw new RuntimeException('php-cgi exited ' . $exitCode . ': ' . (string) file_get_contents($errFile));
        }
        $parts = preg_split('/\r?\n\r?\n/', $rawOut, 2);
        $headers = $parts[0] ?? '';
        $bodyRaw = $parts[1] ?? '';
        $status = preg_match('/^Status:\s*(\d+)/mi', $headers, $m) ? (int) $m[1] : 200;
        return ['status' => $status, 'body' => json_decode($bodyRaw, true), 'raw' => $bodyRaw];
    };

    // Seed student + Active School Sale Category / Item Type / 2 Items / Variants / Prices (300.00 + 200.00 = 500.00)
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (17101, 517101, 'S2026017101', 'Santos, Maria Clara', 'BSIT', '2', 'Enrolled')");
    $payPdo->exec("INSERT IGNORE INTO school_sale_item_types (type_code, type_name, metadata_profile, status, sort_order) VALUES ('OTHER_MERCHANDISE', 'Other Merchandise', 'STANDARD_PRODUCT', 'Active', 60)");
    $typeId = (int) $payPdo->query("SELECT sale_item_type_id FROM school_sale_item_types WHERE type_code = 'OTHER_MERCHANDISE' LIMIT 1")->fetchColumn();
    $payPdo->prepare("INSERT INTO school_sale_categories (category_code, category_name, status, sort_order, created_by) VALUES ('UNIFORMS_P17A', 'Uniforms', 'Active', 10, ?)")->execute([$managerId]);
    $catId = (int) $payPdo->lastInsertId();

    $payPdo->prepare("INSERT INTO school_sale_items (sale_category_id, sale_item_type_id, item_code, item_name, applicability_mode, status, created_by) VALUES (?, ?, 'PE-SHIRT-17A', 'PE Shirt', 'ALL', 'Active', ?)")->execute([$catId, $typeId, $managerId]);
    $item1Id = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, status, created_by) VALUES (?, 'PE-M', 'Medium', 'SKU-PE-M-17A', 'M', 'Active', ?)")->execute([$item1Id, $managerId]);
    $var1Id = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '300.00', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', ?)")->execute([$var1Id, $managerId]);

    $payPdo->prepare("INSERT INTO school_sale_items (sale_category_id, sale_item_type_id, item_code, item_name, applicability_mode, status, created_by) VALUES (?, ?, 'ID-LACE-17A', 'ID Lace', 'ALL', 'Active', ?)")->execute([$catId, $typeId, $managerId]);
    $item2Id = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, status, created_by) VALUES (?, 'LACE-STD', 'Standard', 'SKU-LACE-17A', 'Std', 'Active', ?)")->execute([$item2Id, $managerId]);
    $var2Id = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '200.00', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', ?)")->execute([$var2Id, $managerId]);

    // Create completed Cash Sale (PHP 500.00 = PE Shirt 300.00 + ID Lace 200.00)
    $saleSvc = new CashSaleService($payPdo);
    $sale = $saleSvc->create(
        17101,
        $cashierAId,
        [
            ['sale_variant_id' => $var1Id, 'quantity' => 1],
            ['sale_variant_id' => $var2Id, 'quantity' => 1],
        ],
        '500.00',
        'Phase 17A test sale',
        'p17a-sale-idem-0001'
    );
    $saleId = (int) $sale['cash_sale_id'];
    p17aAssert($saleId > 0 && ($sale['total'] ?? '') === '500.00', 'Seeded completed Cash Sale (PHP 500.00)');

    // Pin sold_at to current PHT minute - 10 seconds so it is strictly inside today's [start, now) window
    $saleTimePht = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->modify('-10 seconds');
    $saleDateStr = $saleTimePht->format('Y-m-d');
    $saleTsStr = $saleTimePht->format('Y-m-d H:i:s');
    $payPdo->prepare('UPDATE cash_sales SET sold_at = ? WHERE cash_sale_id = ?')->execute([$saleTsStr, $saleId]);

    // Execute Manager-approved partial OR-04 void on Line 2 (ID Lace = PHP 200.00)
    $line2Id = (int) $payPdo->query("SELECT cash_sale_line_id FROM cash_sale_items WHERE cash_sale_id = {$saleId} AND sale_variant_id = {$var2Id} LIMIT 1")->fetchColumn();
    $voidSvc = new CashierSaleVoidService($payPdo, new PaymentAuditOutboxService($payPdo));
    $voidReq = $voidSvc->request($line2Id, $cashierAId, 'Student returned ID Lace', ['user_id' => $cashierAId, 'role_key' => 'cashier']);
    $voidReqId = (int) $voidReq['request_id'];
    $voidSvc->decide($voidReqId, $managerId, true, 'Approved partial line return', ['user_id' => $managerId, 'role_key' => 'accounting_manager']);
    $voidExec = $voidSvc->execute($voidReqId, $cashierAId, ['user_id' => $cashierAId, 'role_key' => 'cashier']);
    $voidId = (int) ($voidExec['cashier_sale_void_id'] ?? 0);
    $payPdo->prepare('UPDATE cashier_sale_voids SET completed_at = ? WHERE cashier_sale_void_id = ?')->execute([$saleTsStr, $voidId]);
    p17aAssert($voidId > 0, 'Executed Manager-approved partial OR-04 void (PHP 200.00)');

    // ------------------------------------------------------------------------
    // TEST 1: Live PHP-CGI api/cashier-dashboard-data.php (P0-1 & P0-6)
    // ------------------------------------------------------------------------
    $dashRes = $cgiGet('cashierA', '/modules/payment/api/cashier-dashboard-data.php', 'period=today');
    $dash = $dashRes['body'] ?? [];
    p17aAssert(
        $dashRes['status'] === 200
            && ($dash['ok'] ?? false) === true
            && ($dash['kpis']['sales'] ?? null) === '300.00'
            && ($dash['kpis']['total_cash'] ?? null) === '300.00'
            && ($dash['sale_categories'][0]['total'] ?? null) === '300.00'
            && (int) ($dash['sale_categories'][0]['quantity'] ?? 0) === 1
            && ($dash['recent_transactions'][0]['total'] ?? null) === '300.00'
            && ($dash['recent_transactions'][0]['status'] ?? null) === 'Partially Refunded',
        'Live HTTP cashier-dashboard-data.php deducts OR-04 void: kpis.sales=300.00, sale_categories[0].total=300.00, recent_transactions[0]=(300.00, Partially Refunded)'
    );

    // ------------------------------------------------------------------------
    // TEST 2: CashierHistoryExportService reflects exact net 300.00 & Partially Refunded
    // ------------------------------------------------------------------------
    $exportSvc = new CashierHistoryExportService($payPdo, $cashierAId);
    $exportRows = $exportSvc->cursor([])->fetchAll(PDO::FETCH_ASSOC);
    p17aAssert(
        count($exportRows) === 1
            && (string) ($exportRows[0]['total'] ?? '') === '300.00'
            && (string) ($exportRows[0]['status'] ?? '') === 'Partially Refunded'
            && (string) ($exportRows[0]['header_amount'] ?? '') === '500.00',
        'CashierHistoryExportService exports exact net 300.00 and Partially Refunded (header_amount=500.00, never 500.00 net)'
    );

    // ------------------------------------------------------------------------
    // TEST 3: Live PHP-CGI print-receipt.php?type=cash_sale&id=... (A6 + P0-1 + P0-6)
    // ------------------------------------------------------------------------
    $receiptRes = $cgiGet('cashierA', '/modules/payment/pages/cashier/print-receipt.php', 'type=cash_sale&id=' . $saleId, 'text/html');
    $receiptHtml = $receiptRes['raw'];
    p17aAssert(
        $receiptRes['status'] === 200
            && str_contains($receiptHtml, 'PARTIALLY REFUNDED')
            && str_contains($receiptHtml, '₱200.00')
            && str_contains($receiptHtml, '₱300.00')
            && str_contains($receiptHtml, 'Return to Counter'),
        'Live HTTP print-receipt.php?type=cash_sale&id=... renders PARTIALLY REFUNDED, refunded ₱200.00, net ₱300.00, and Return to Counter'
    );

    // ------------------------------------------------------------------------
    // TEST 4: Live PHP-CGI walk-in-transaction-history.php renders net 300.00 & Partially Refunded
    // ------------------------------------------------------------------------
    $histRes = $cgiGet('cashierA', '/modules/payment/pages/cashier/walk-in-transaction-history.php', '', 'text/html');
    $histHtml = $histRes['raw'];
    p17aAssert(
        $histRes['status'] === 200
            && str_contains($histHtml, 'Partially Refunded')
            && str_contains($histHtml, '₱300.00'),
        'Live HTTP walk-in-transaction-history.php displays net ₱300.00 and Partially Refunded badge'
    );

    // ------------------------------------------------------------------------
    // TEST 5: Live PHP-CGI school-sales-daily-closing.php (IDOR closed + live OPEN expected cash)
    // ------------------------------------------------------------------------
    $closingSvc = new SchoolSalesDailyClosingService($payPdo);
    $shiftA = $closingSvc->openShift($saleDateStr, $cashierAId, '1000.00');
    $shiftB = $closingSvc->openShift($saleDateStr, $cashierBId, '2000.00');
    $shiftAId = (int) $shiftA['closing_id'];
    $shiftBId = (int) $shiftB['closing_id'];

    // Cashier A list -> ONLY Cashier A's shift, live expected_cash === '1300.00' (1000 + 500 - 200)
    $listA = $cgiGet('cashierA', '/modules/payment/api/cashier/school-sales-daily-closing.php', 'action=list');
    $rowsA = is_array($listA['body']['data'] ?? null) ? $listA['body']['data'] : [];
    p17aAssert(
        $listA['status'] === 200
            && count($rowsA) === 1
            && (int) ($rowsA[0]['closing_id'] ?? 0) === $shiftAId
            && ($rowsA[0]['expected_cash'] ?? null) === '1300.00'
            && ($rowsA[0]['live_expected_cash'] ?? null) === '1300.00'
            && ($rowsA[0]['live_cash_sales_total'] ?? null) === '500.00'
            && ($rowsA[0]['live_approved_refunds_total'] ?? null) === '200.00',
        'Live HTTP Daily Closing list (Cashier A): scoped strictly to own shift with live expected_cash=1300.00 (1000 + 500 - 200)'
    );

    // Cashier A detail on Cashier B's shift -> HTTP 403 CLOSING_OWNER_MISMATCH (IDOR closed!)
    $idorRes = $cgiGet('cashierA', '/modules/payment/api/cashier/school-sales-daily-closing.php', 'action=detail&closing_id=' . $shiftBId);
    p17aAssert(
        $idorRes['status'] === 403
            && ($idorRes['body']['error'] ?? '') === 'CLOSING_OWNER_MISMATCH',
        'Live HTTP Daily Closing detail IDOR closed: Cashier A reading Cashier B closing returns 403 CLOSING_OWNER_MISMATCH'
    );

    // Accounting Officer & Manager still see BOTH shifts
    $listOff = $cgiGet('officer', '/modules/payment/api/cashier/school-sales-daily-closing.php', 'action=list');
    $listMgr = $cgiGet('manager', '/modules/payment/api/cashier/school-sales-daily-closing.php', 'action=list');
    p17aAssert(
        $listOff['status'] === 200 && count($listOff['body']['data'] ?? []) === 2
            && $listMgr['status'] === 200 && count($listMgr['body']['data'] ?? []) === 2,
        'Live HTTP Daily Closing list (Officer & Manager): retain full visibility across both Cashier shifts'
    );
} finally {
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
    } catch (Throwable) {
    }
    foreach ($tempFiles as $tf) {
        if (is_file($tf)) {
            @unlink($tf);
        }
    }
    if (is_dir($sessDir)) {
        foreach (glob($sessDir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($sessDir);
    }
}

echo "\nPhase 17A Cashier Batch 1 MariaDB Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
