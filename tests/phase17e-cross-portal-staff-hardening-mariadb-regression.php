<?php
declare(strict_types=1);

/**
 * Phase 17E (Cross-Portal Staff Hardening Hotfix) Live MariaDB 11.8.8 Regression Suite:
 *
 * Verifies all 2 Critical + 3 Important cross-portal hardening fixes:
 *  1. Critical #1 (`inspect_return` anti-inflation & anti-IDOR):
 *     - Fabricated `cashier_sale_void_id` fails `404 VOID_NOT_FOUND`.
 *     - Uncompleted (`Pending`) void fails `409 VOID_NOT_COMPLETED`.
 *     - Cashier B attempting to inspect Cashier A's completed void fails `403 VOID_OWNER_MISMATCH`.
 *     - Mismatched `sale_variant_id` fails `422 RETURN_VARIANT_MISMATCH`.
 *     - `returned_quantity > quantity_snapshot` fails `422 RETURN_QUANTITY_EXCEEDS_VOID`.
 *     - Valid Cashier A inspection with matching variant & qty succeeds (`200`), restocks exact qty
 *       when `RESELLABLE`, and duplicate inspection is safely blocked from double-restocking!
 *  2. Critical #2 (Cross-Portal OR-03 + G-3 Financial Alignment & Zero Floats):
 *     - Seed term billing (`5000.00`), post OR-03 DEBIT (`+500.00`), OR-03 CREDIT (`-1000.00`),
 *       verified official payment (`2000.00`), and G-3 `CREDIT_APPLICATION` (`500.00`)
 *       -> effective assessed = `4500.00`, outstanding = `2000.00`, net paid = `2000.00`, credit_applied = `500.00`.
 *     - `AccountingReportingService` & `AccountingReportingPageService` return exact effective assessed
 *       `'4500.00'`, outstanding `'2000.00'`, credit_applied `'500.00'`, and progress reconciles (`0` drift).
 *     - `PaymentHistoryService::getLedgerSummariesByBillingIds()` returns authoritative
 *       `total_amount = '4500.00'` and `remaining_balance = '2000.00'` (plus `paid_amount = '2500.00'`).
 *     - Live HTTP `api/cashier-dashboard-data.php` Collection Efficiency reflects authoritative
 *       OR-03/G-3 denominator (`4500.00`) and numerator (`2500.00` -> `55.56%`).
 *  3. Important #3 (Bulk Billing KPI Summary > 100 runs):
 *     - Seed 105 `SUBMITTED` runs (`100.00` each -> `10500.00`) + 2 `RETURNED_FOR_CORRECTION` + 1 `APPROVED_PENDING_POSTING`.
 *     - `ReadyBillingService::listRuns()` returns `kpi_summary.pending_review_count === 105` (NOT truncated to 100),
 *       `kpi_summary.pending_assessment_total === '10500.00'`, `approved_queue_count === 1`, `returned_count === 2`,
 *       and `total_runs === 108`.
 *  4. Important #4 & #5 static guardrails:
 *     - `payment-concern-workspace.js` uses `tone:` (not `type:` / `cancelLabel:`) in `askConfirm()` and
 *       `payment-concern-portal.php` loads `payment-concern-workspace.js?v=5`.
 *     - `export-cashier-history.php` includes `cashier_sale_voids` and `cash_sale_line_reversals`.
 *     - Zero `(float)` / `floatval()` remain in `AccountingReportingService.php`,
 *       `OnlinePaymentVerificationService.php`, `ManagedBillingNotificationDispatcher.php`,
 *       `PaymentAdminReportingService.php`, and `PayMongoService.php`.
 *
 * Runs strictly on disposable MariaDB 11.8.8 databases `p17e_core_test` and `p17e_pay_test` (dropped in `finally`).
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
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesInventoryService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashSaleService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierSaleVoidService.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingCorrectionRequestService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentCreditLedgerService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentBalanceReadModelService.php';
require_once ROOT_PATH . '/modules/payment/includes/AccountingReportingService.php';
require_once ROOT_PATH . '/modules/payment/includes/AccountingReportingPageService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentHistoryService.php';
require_once ROOT_PATH . '/modules/payment/includes/billing/ready/ReadyBillingRepository.php';
require_once ROOT_PATH . '/modules/payment/includes/billing/ready/ReadyBillingService.php';

$pass = 0;
$fail = 0;
function p17eAssert(bool $cond, string $label): void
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
    throw new RuntimeException('BLOCKED: php-cgi executable is required for Phase 17E live endpoint tests.');
}

// ============================================================================
// PART 1: Important #4 & #5 Static Guardrails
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

$concernJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/payment-concern-workspace.js');
$concernPortal = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/payment-concern-portal.php');
$askStart = strpos($concernJs, 'async function askConfirm(');
$askEnd = $askStart !== false ? strpos($concernJs, 'function money(', $askStart) : false;
$askBody = ($askStart !== false && $askEnd !== false) ? substr($concernJs, $askStart, $askEnd - $askStart) : '';

p17eAssert(
    $askBody !== ''
        && str_contains($askBody, 'tone:')
        && !str_contains($askBody, 'cancelLabel:')
        && !preg_match('/\btype\s*:/', $askBody)
        && (bool) preg_match('/payment-concern-workspace\.js\?v=([5-9]|\d{2,})/', $concernPortal),
    'Important #4 Static: payment-concern-workspace.js askConfirm() passes tone: (no type:/cancelLabel:) and portal loads (>=v5)'
);

$exportCashier = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/export-cashier-history.php');
p17eAssert(
    str_contains($exportCashier, 'cashier_sale_voids')
        && str_contains($exportCashier, 'cash_sale_line_reversals'),
    'Important #5 Static: export-cashier-history.php includes cashier_sale_voids and cash_sale_line_reversals in snapshot tables'
);

$bulkApprovalsPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php');
p17eAssert(
    str_contains($bulkApprovalsPhp, 'kpi_summary')
        && !str_contains($bulkApprovalsPhp, 'Number(money.toCentavos'),
    'Important #3 Static: bulk-billing-approvals.php consumes server kpi_summary and removes Number(BigInt) cast'
);

$zeroFloatFiles = [
    'modules/payment/includes/AccountingReportingService.php',
    'modules/payment/includes/OnlinePaymentVerificationService.php',
    'modules/payment/includes/ManagedBillingNotificationDispatcher.php',
    'modules/payment/includes/PaymentAdminReportingService.php',
    'modules/payment/includes/paymongo/PayMongoService.php',
];
foreach ($zeroFloatFiles as $rel) {
    $code = $stripComments((string) file_get_contents(ROOT_PATH . '/' . $rel));
    p17eAssert(
        !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $code),
        "Important #5 Zero-Float Static: {$rel} has zero (float) casts or floatval() calls"
    );
}

// ============================================================================
// PART 2: Live MariaDB 11.8.8 + PHP-CGI Tests
// ============================================================================
$srv = academicTestServer();
$coreDb = 'p17e_core_test';
$payDb = 'p17e_pay_test';
$sessDir = sys_get_temp_dir() . '/p17e-cgi-' . bin2hex(random_bytes(8));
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

    // Seed core staff actors
    $cashierAId = 9917501;
    $cashierBId = 9917502;
    $officerId = 9917503;
    $adminId = 9917504;
    $managerId = 9917505;
    $pwdHash = '$2y$10$' . str_repeat('x', 53);

    $insUser = $corePdo->prepare(
        "INSERT INTO users (id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at)
         VALUES (?, ?, ?, ?, ?, ?, 'active', 0, NOW())"
    );
    $insUser->execute([$cashierAId, 'p17e-cashier-a', 'p17e-ca@example.invalid', $pwdHash, 'Cashier Alpha', 'cashier']);
    $insUser->execute([$cashierBId, 'p17e-cashier-b', 'p17e-cb@example.invalid', $pwdHash, 'Cashier Beta', 'cashier']);
    $insUser->execute([$officerId, 'p17e-officer', 'p17e-off@example.invalid', $pwdHash, 'Officer Gamma', 'accounting_officer']);
    $insUser->execute([$adminId, 'p17e-admin', 'p17e-adm@example.invalid', $pwdHash, 'Admin Delta', 'accounting_admin']);
    $insUser->execute([$managerId, 'p17e-manager', 'p17e-mgr@example.invalid', $pwdHash, 'Manager Epsilon', 'accounting_manager']);

    foreach (['payment.cashier_dashboard', 'payment.school_sales', 'cashier.void.request', 'cashier.void.execute'] as $perm) {
        $corePdo->prepare("INSERT INTO role_permissions (role_key, module_key, granted) VALUES ('cashier', ?, 1) ON DUPLICATE KEY UPDATE granted = 1")->execute([$perm]);
    }

    $actorProfiles = [
        'cashierA' => ['id' => $cashierAId, 'name' => 'Cashier Alpha', 'role' => 'cashier'],
        'cashierB' => ['id' => $cashierBId, 'name' => 'Cashier Beta', 'role' => 'cashier'],
        'manager'  => ['id' => $managerId, 'name' => 'Manager Epsilon', 'role' => 'accounting_manager'],
    ];

    $cgiRequest = static function (string $method, string $actorKey, string $apiRelPath, string $queryString = '', ?array $jsonBody = null) use ($cgi, $sessDir, $actorProfiles, $srv, $coreDb, $payDb, &$tempFiles): array {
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

        $bodyStr = '';
        if ($jsonBody !== null) {
            $jsonBody['csrf_token'] = $csrfToken;
            $bodyStr = json_encode($jsonBody, JSON_THROW_ON_ERROR);
        }

        $env = [];
        foreach (['SystemRoot', 'SYSTEMROOT', 'WINDIR', 'PATH', 'Path', 'TEMP', 'TMP', 'COMSPEC'] as $ek) {
            if (getenv($ek) !== false) {
                $env[$ek] = (string) getenv($ek);
            }
        }
        $env += [
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_SOFTWARE' => 'p17e-cgi',
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => strtoupper($method),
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
            'REMOTE_PORT' => '50175',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => 'P17E Regression Runner',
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
            'PAYMENT_SCHOOL_SALES_SELLING_ENABLED' => 'true',
            'PAYMENT_SCHOOL_SALES_VOID_ENABLED' => 'true',
            'APP_ENV' => 'test',
            'SMS2_APP_KEY' => '',
        ];
        if (strtoupper($method) === 'POST') {
            $env['CONTENT_TYPE'] = 'application/json';
            $env['CONTENT_LENGTH'] = (string) strlen($bodyStr);
            $env['HTTP_X_CSRF_TOKEN'] = $csrfToken;
        }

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
        if ($bodyStr !== '') {
            fwrite($pipes[0], $bodyStr);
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

    // ========================================================================
    // CRITICAL #1: inspect_return anti-inflation & anti-IDOR
    // ========================================================================
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (17501, 517501, 'S2026017501', 'Cruz, Elena Mae', 'BSIT', '2', 'Enrolled')");
    $payPdo->exec("INSERT IGNORE INTO school_sale_item_types (type_code, type_name, metadata_profile, status, sort_order) VALUES ('OTHER_MERCHANDISE', 'Other Merchandise', 'STANDARD_PRODUCT', 'Active', 60)");
    $typeId = (int) $payPdo->query("SELECT sale_item_type_id FROM school_sale_item_types WHERE type_code = 'OTHER_MERCHANDISE' LIMIT 1")->fetchColumn();
    $payPdo->prepare("INSERT INTO school_sale_categories (category_code, category_name, status, sort_order, created_by) VALUES ('UNIFORMS_P17E', 'Uniforms', 'Active', 10, ?)")->execute([$adminId]);
    $catId = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_items (sale_category_id, sale_item_type_id, item_code, item_name, applicability_mode, status, created_by) VALUES (?, ?, 'PE-P17E', 'PE Polo', 'ALL', 'Active', ?)")->execute([$catId, $typeId, $adminId]);
    $itemId = (int) $payPdo->lastInsertId();

    // Variant 1 (initial stock 10) & Variant 2 (unrelated variant, initial stock 10)
    $payPdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, sort_order, status, created_by) VALUES (?, 'V1', 'Medium', 'SKU-P17E-V1', 'M', 1, 'Active', ?)")->execute([$itemId, $adminId]);
    $var1Id = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '200.00', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', ?)")->execute([$var1Id, $adminId]);
    $payPdo->prepare("INSERT INTO school_sales_inventory (sale_variant_id, available_qty, low_stock_threshold, updated_by) VALUES (?, 10, 2, ?)")->execute([$var1Id, $adminId]);

    $payPdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, sort_order, status, created_by) VALUES (?, 'V2', 'Large', 'SKU-P17E-V2', 'L', 2, 'Active', ?)")->execute([$itemId, $adminId]);
    $var2Id = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '220.00', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', ?)")->execute([$var2Id, $adminId]);
    $payPdo->prepare("INSERT INTO school_sales_inventory (sale_variant_id, available_qty, low_stock_threshold, updated_by) VALUES (?, 10, 2, ?)")->execute([$var2Id, $adminId]);

    // Cashier A sells qty 2 of Variant 1 -> stock becomes 8; Manager approves & Cashier A executes void for qty 2
    $saleSvc = new CashSaleService($payPdo, $corePdo);
    $saleA = $saleSvc->create(17501, $cashierAId, [['sale_variant_id' => $var1Id, 'quantity' => 2]], '400.00', 'Sale for P17E', 'p17e-sale-a-0001');
    $saleAId = (int) $saleA['cash_sale_id'];
    $lineAId = (int) $payPdo->query("SELECT cash_sale_line_id FROM cash_sale_items WHERE cash_sale_id = {$saleAId} LIMIT 1")->fetchColumn();

    $voidSvc = new CashierSaleVoidService($payPdo, new PaymentAuditOutboxService($payPdo));
    $reqA = $voidSvc->request($lineAId, $cashierAId, 'Customer returned PE Polo', ['user_id' => $cashierAId, 'role_key' => 'cashier']);
    $voidSvc->decide((int) $reqA['request_id'], $managerId, true, 'Approved refund', ['user_id' => $managerId, 'role_key' => 'accounting_manager']);
    $execA = $voidSvc->execute((int) $reqA['request_id'], $cashierAId, ['user_id' => $cashierAId, 'role_key' => 'cashier']);
    $voidAId = (int) $execA['cashier_sale_void_id'];

    // 1a. Fabricated void_id -> 404 VOID_NOT_FOUND
    $rNotFound = $cgiRequest('POST', 'cashierA', '/modules/payment/api/accounting/school-sales-inventory.php', '', [
        'action' => 'inspect_return',
        'cashier_sale_void_id' => 999999,
        'sale_variant_id' => $var1Id,
        'returned_quantity' => 1,
        'inspection_result' => 'RESELLABLE',
        'inspection_notes' => 'Fabricated void attempt',
    ]);
    p17eAssert(
        $rNotFound['status'] === 404 && ($rNotFound['body']['error'] ?? '') === 'VOID_NOT_FOUND',
        'Critical #1a: Fabricated void_id fails with 404 VOID_NOT_FOUND'
    );

    // 1b. Pending (uncompleted) void -> 409 VOID_NOT_COMPLETED (verified on disposable test DB with temporary Pending status)
    $payPdo->exec("ALTER TABLE cashier_sale_voids MODIFY COLUMN status ENUM('Pending','Completed') NOT NULL DEFAULT 'Completed'");
    $origTxId = (int) $payPdo->query("SELECT cashier_transaction_id FROM cash_sales WHERE cash_sale_id = {$saleAId}")->fetchColumn();
    $payPdo->prepare("INSERT INTO cashier_sale_voids(original_cashier_transaction_id,original_cash_sale_id,cashier_user_id,refund_slip_number,refund_total,cash_refunded,reason,idempotency_key,correlation_id,status) VALUES(?,?,?,'VOID-P17E-PEND','200.00','200.00','Pending test','p17e-pend-void','11111111-1111-4111-8111-111111111199','Pending')")
        ->execute([$origTxId, $saleAId, $cashierAId]);
    $pendingVoidId = (int) $payPdo->lastInsertId();

    $rPending = $cgiRequest('POST', 'cashierA', '/modules/payment/api/accounting/school-sales-inventory.php', '', [
        'action' => 'inspect_return',
        'cashier_sale_void_id' => $pendingVoidId,
        'sale_variant_id' => $var1Id,
        'returned_quantity' => 1,
        'inspection_result' => 'RESELLABLE',
        'inspection_notes' => 'Attempt on uncompleted void',
    ]);
    p17eAssert(
        $rPending['status'] === 409 && ($rPending['body']['error'] ?? '') === 'VOID_NOT_COMPLETED',
        'Critical #1b: Uncompleted (Pending) void fails with 409 VOID_NOT_COMPLETED'
    );

    // 1c. Cashier B attempting to inspect Cashier A's completed void -> 403 VOID_OWNER_MISMATCH
    $rIdor = $cgiRequest('POST', 'cashierB', '/modules/payment/api/accounting/school-sales-inventory.php', '', [
        'action' => 'inspect_return',
        'cashier_sale_void_id' => $voidAId,
        'sale_variant_id' => $var1Id,
        'returned_quantity' => 2,
        'inspection_result' => 'RESELLABLE',
        'inspection_notes' => 'Cross-cashier IDOR attempt',
    ]);
    p17eAssert(
        $rIdor['status'] === 403 && ($rIdor['body']['error'] ?? '') === 'VOID_OWNER_MISMATCH',
        'Critical #1c: Cashier B inspecting Cashier A void fails with 403 VOID_OWNER_MISMATCH'
    );

    // 1d. Mismatched sale_variant_id -> 422 RETURN_VARIANT_MISMATCH
    $rMismatchVar = $cgiRequest('POST', 'cashierA', '/modules/payment/api/accounting/school-sales-inventory.php', '', [
        'action' => 'inspect_return',
        'cashier_sale_void_id' => $voidAId,
        'sale_variant_id' => $var2Id,
        'returned_quantity' => 1,
        'inspection_result' => 'RESELLABLE',
        'inspection_notes' => 'Wrong variant restock attempt',
    ]);
    p17eAssert(
        $rMismatchVar['status'] === 422 && ($rMismatchVar['body']['error'] ?? '') === 'RETURN_VARIANT_MISMATCH',
        'Critical #1d: Mismatched sale_variant_id fails with 422 RETURN_VARIANT_MISMATCH'
    );

    // 1e. returned_quantity > quantity_snapshot -> 422 RETURN_QUANTITY_EXCEEDS_VOID
    $rOverQty = $cgiRequest('POST', 'cashierA', '/modules/payment/api/accounting/school-sales-inventory.php', '', [
        'action' => 'inspect_return',
        'cashier_sale_void_id' => $voidAId,
        'sale_variant_id' => $var1Id,
        'returned_quantity' => 99,
        'inspection_result' => 'RESELLABLE',
        'inspection_notes' => 'Inflated quantity attempt',
    ]);
    p17eAssert(
        $rOverQty['status'] === 422 && ($rOverQty['body']['error'] ?? '') === 'RETURN_QUANTITY_EXCEEDS_VOID',
        'Critical #1e: returned_quantity > refunded qty fails with 422 RETURN_QUANTITY_EXCEEDS_VOID'
    );

    // Verify stock is still untouched at 8 after all 5 blocked attacks
    $qtyBeforeValid = (int) $payPdo->query("SELECT available_qty FROM school_sales_inventory WHERE sale_variant_id = {$var1Id}")->fetchColumn();
    p17eAssert($qtyBeforeValid === 8, 'Critical #1: Stock remains untouched at 8 after all 5 blocked exploit attempts');

    // 1f. Valid Cashier A inspection with matching variant & qty=2 -> HTTP 200, restocks 8 -> 10, duplicate does NOT double-restock
    $rValid = $cgiRequest('POST', 'cashierA', '/modules/payment/api/accounting/school-sales-inventory.php', '', [
        'action' => 'inspect_return',
        'cashier_sale_void_id' => $voidAId,
        'sale_variant_id' => $var1Id,
        'returned_quantity' => 2,
        'inspection_result' => 'RESELLABLE',
        'inspection_notes' => 'Unopened sealed uniforms verified at counter',
    ]);
    $qtyAfterValid = (int) $payPdo->query("SELECT available_qty FROM school_sales_inventory WHERE sale_variant_id = {$var1Id}")->fetchColumn();
    $rDup = $cgiRequest('POST', 'cashierA', '/modules/payment/api/accounting/school-sales-inventory.php', '', [
        'action' => 'inspect_return',
        'cashier_sale_void_id' => $voidAId,
        'sale_variant_id' => $var1Id,
        'returned_quantity' => 2,
        'inspection_result' => 'RESELLABLE',
        'inspection_notes' => 'Duplicate restock attempt',
    ]);
    $qtyAfterDup = (int) $payPdo->query("SELECT available_qty FROM school_sales_inventory WHERE sale_variant_id = {$var1Id}")->fetchColumn();
    p17eAssert(
        $rValid['status'] === 200
            && ($rValid['body']['ok'] ?? false) === true
            && ($rValid['body']['data']['restocked'] ?? false) === true
            && $qtyAfterValid === 10
            && ($rDup['body']['data']['replayed'] ?? false) === true
            && $qtyAfterDup === 10,
        'Critical #1f: Valid Cashier A inspection succeeds (200), restocks exact qty (8 -> 10), and duplicate is safely idempotent (zero double-restock)'
    );

    // ========================================================================
    // CRITICAL #2: Cross-Portal OR-03 + G-3 Financial Alignment
    // ========================================================================
    $payPdo->exec("
        ALTER TABLE billing_correction_requests
            MODIFY COLUMN correction_type ENUM('AMOUNT_CHANGE','PAYMENT_CONCERN_POSTED_CORRECTION') NOT NULL DEFAULT 'AMOUNT_CHANGE',
            ADD COLUMN IF NOT EXISTS source_module ENUM('BILLING','LEDGER','PAYMENT_CONCERN') NOT NULL DEFAULT 'BILLING' AFTER correction_type,
            ADD COLUMN IF NOT EXISTS source_reference_id VARCHAR(120) NULL DEFAULT NULL AFTER source_module,
            ADD COLUMN IF NOT EXISTS evidence_reference VARCHAR(120) NOT NULL DEFAULT '' AFTER reason,
            ADD COLUMN IF NOT EXISTS evidence_file_ref VARCHAR(255) NOT NULL DEFAULT '' AFTER evidence_reference,
            ADD COLUMN IF NOT EXISTS evidence_content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER evidence_file_ref,
            MODIFY COLUMN status ENUM('PendingManagerReview','ApprovedPendingPosting','Posted','PostingFailed','Rejected','Stale','Cancelled') NOT NULL DEFAULT 'PendingManagerReview',
            ADD COLUMN IF NOT EXISTS posted_at DATETIME(6) NULL DEFAULT NULL AFTER decided_at,
            DROP CONSTRAINT IF EXISTS chk_billing_correction_request_amounts,
            ADD CONSTRAINT chk_billing_correction_request_amounts CHECK (original_amount > 0 AND original_paid_amount >= 0 AND original_remaining_amount >= 0 AND requested_amount >= 0)
    ");
    $payPdo->exec("
        ALTER TABLE billing_adjustment_intents
            MODIFY COLUMN posting_status ENUM('AwaitingLedgerIntegration','Posted','PostingFailed','Cancelled') NOT NULL DEFAULT 'AwaitingLedgerIntegration',
            ADD COLUMN IF NOT EXISTS posting_group_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER posting_block_reason,
            ADD COLUMN IF NOT EXISTS posted_at DATETIME(6) NULL DEFAULT NULL AFTER posting_group_key
    ");

    $payPdo->exec("INSERT INTO academic_years (academic_year_id, ay_code, start_date, end_date, created_by) VALUES (17501, '2026-2027', '2026-08-01', '2027-05-31', {$managerId})");
    $payPdo->exec(
        "INSERT INTO academic_terms (academic_term_id, academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by)
         VALUES (17511, 17501, '1st', 'AY 2026-2027 1st Sem', '2026-08-01', '2026-12-20', 'OPEN', '2026-08-01 08:00:00', {$managerId}, {$managerId})"
    );
    $payPdo->exec("INSERT IGNORE INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1, 'Tuition', 1, 'Active'), (2, 'Laboratory', 2, 'Active')");
    $payPdo->exec("INSERT INTO fees (fee_id, category_id, fee_name, default_amount, is_required, status) VALUES (17501, 1, 'Tuition Fee', '3000.00', 1, 'Active'), (17502, 2, 'Lab Fee', '2000.00', 1, 'Active')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, academic_term_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (17501, 17501, 17511, 'Enrollment', '2026-2027', '1st', '5000.00', '0.00', '5000.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (17501, 17501, 17501, 'Tuition Fee', 'Enrollment', '3000.00', '0.00', '3000.00', 'Unpaid'), (17502, 17501, 17502, 'Lab Fee', 'Enrollment', '2000.00', '0.00', '2000.00', 'Unpaid')");

    $nowPht = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $todayDateStr = $nowPht->format('Y-m-d');
    $eventTs = $nowPht->modify('-20 seconds')->format('Y-m-d H:i:s');

    // Post OR-03 DEBIT (+500.00 on Lab Fee 2000 -> 2500) & OR-03 CREDIT (-1000.00 on Tuition 3000 -> 2000) -> Effective = 4500.00
    $corrSvc = new BillingCorrectionRequestService($payPdo);
    $drReq = $corrSvc->submitAmountChange(17502, $officerId, 'Officer Gamma', '2500.00', 'Additional lab units', 'MEMO-P17E-DR', 'evidence/p17e-dr.pdf');
    $corrSvc->decide((int) $drReq['correction_request_id'], $managerId, 'Manager Epsilon', 'approve', 'Verified lab memo');
    $corrSvc->postApprovedAdjustment((int) $drReq['correction_request_id'], $managerId, 'Manager Epsilon');

    $crReq = $corrSvc->submitAmountChange(17501, $officerId, 'Officer Gamma', '2000.00', 'Academic grant reduction', 'MEMO-P17E-CR', 'evidence/p17e-cr.pdf');
    $corrSvc->decide((int) $crReq['correction_request_id'], $managerId, 'Manager Epsilon', 'approve', 'Verified grant');
    $corrSvc->postApprovedAdjustment((int) $crReq['correction_request_id'], $managerId, 'Manager Epsilon');

    // Verified official payment of 2000.00 allocated to Tuition item
    $payPdo->prepare("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, gateway_environment, reference_number, receipt_number, payment_status, payment_date, verified_at, verified_by) VALUES (17501, 17501, 'Walk-in', 'Walk-in', '2000.00', 'Cash', 'live', 'REF-P17E-2000', 'OR-P17E-2000', 'Verified', ?, ?, ?)")
        ->execute([$todayDateStr, $eventTs, $cashierAId]);
    $pay2000Id = (int) $payPdo->lastInsertId();
    $payPdo->prepare('INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES (?, 17501, \'2000.00\')')->execute([$pay2000Id]);

    // G-3 Student Credit Deposit (500.00) + CREDIT_APPLICATION (500.00) applied to Lab Fee item 17502 -> Outstanding = 2000.00
    $creditSvc = new StudentCreditLedgerService($payPdo);
    $creditSvc->recordDeposit(17501, 50000, 'OVERPAYMENT', 'CRED-DEP-P17E', 'Prior overpayment carried forward', $officerId, 'p17e-cred-dep-0001');
    $creditSvc->recordAuthorizedApplication(17501, 50000, 17501, 17502, 'CRED-APP-P17E', 'Apply student credit to Lab Fee', $officerId, $managerId, 'p17e-cred-app-0001');
    // Allow 1 second so append-only effective_posted_at is strictly before CashierReportingPeriod's current_end_exclusive
    sleep(1);

    // 2a. AccountingReportingService & AccountingReportingPageService
    $repSvc = new AccountingReportingService($payPdo);
    $repCore = $repSvc->report(['academic_year' => '2026-2027', 'semester' => '1st', 'period' => 'today']);
    $pageSvc = new AccountingReportingPageService($payPdo);
    $repDash = $pageSvc->loadForDashboard(['academic_year' => '2026-2027', 'semester' => '1st', 'period' => 'today']);

    $assessedC = PaymentMoney::signedCentavosFromDecimal((string) ($repDash['kpis']['net_assessed_amount'] ?? '0.00'));
    $termPaidC = PaymentMoney::signedCentavosFromDecimal((string) ($repDash['kpis']['term_to_date_collections'] ?? '0.00'));
    $creditAppC = PaymentMoney::signedCentavosFromDecimal((string) ($repDash['kpis']['credit_applied'] ?? '0.00'));
    $outstandingC = PaymentMoney::signedCentavosFromDecimal((string) ($repDash['kpis']['outstanding_balance'] ?? '0.00'));
    $drift = $assessedC - ($termPaidC + $creditAppC) - $outstandingC;

    p17eAssert(
        ($repCore['kpis']['net_assessed_amount'] ?? null) === '4500.00'
            && ($repCore['kpis']['outstanding_balance'] ?? null) === '2000.00'
            && ($repDash['kpis']['net_assessed_amount'] ?? null) === '4500.00'
            && ($repDash['kpis']['outstanding_balance'] ?? null) === '2000.00'
            && ($repDash['kpis']['term_to_date_collections'] ?? null) === '2000.00'
            && ($repDash['kpis']['credit_applied'] ?? null) === '500.00'
            && $drift === 0
            && ($repDash['dashboard_metrics']['progress']['available'] ?? false) === true,
        'Critical #2a: AccountingReportingService & PageService reconcile OR-03 + G-3 to exact centavos (assessed=4500.00, paid=2000.00, credit_applied=500.00, outstanding=2000.00, drift=0)'
    );

    // 2b. PaymentHistoryService::getLedgerSummariesByBillingIds()
    $histSvc = new PaymentHistoryService($payPdo);
    $ledgers = $histSvc->getLedgerSummariesByBillingIds([17501]);
    $l17501 = $ledgers[17501] ?? [];
    p17eAssert(
        ($l17501['total_amount'] ?? null) === '4500.00'
            && ($l17501['remaining_balance'] ?? null) === '2000.00'
            && ($l17501['opening_balance'] ?? null) === '4500.00'
            && ($l17501['closing_balance'] ?? null) === '2000.00'
            && ($l17501['paid_amount'] ?? null) === '2500.00'
            && ($l17501['billing_status'] ?? null) === 'Partial',
        'Critical #2b: PaymentHistoryService::getLedgerSummariesByBillingIds() returns authoritative total_amount=4500.00, remaining_balance=2000.00, paid_amount=2500.00'
    );

    // 2c. Live HTTP api/cashier-dashboard-data.php Collection Efficiency (2500 / 4500 = 55.56%)
    $dashHttp = $cgiRequest('GET', 'cashierA', '/modules/payment/api/cashier-dashboard-data.php', 'period=today');
    $effPct = $dashHttp['body']['collection_efficiency']['percentage'] ?? null;
    p17eAssert(
        $dashHttp['status'] === 200
            && ($dashHttp['body']['ok'] ?? false) === true
            && $effPct === '55.56',
        'Critical #2c: Live HTTP cashier-dashboard-data.php Collection Efficiency reflects OR-03/G-3 math (2500.00 / 4500.00 = 55.56%, got ' . var_export($effPct, true) . ')'
    );

    // 2d. Regression for PaymentHistoryService::getPaginatedPayments() (intact payment rows, never overwritten)
    $pagedPayments = $histSvc->getPaginatedPayments(['academic_year' => '2026-2027', 'semester' => '1st']);
    p17eAssert(
        count($pagedPayments) === 1
            && (int) ($pagedPayments[0]['payment_id'] ?? 0) === $pay2000Id
            && (int) ($pagedPayments[0]['billing_id'] ?? 0) === 17501
            && ($pagedPayments[0]['student_number'] ?? '') === 'S2026017501'
            && PaymentMoney::signedCentavosFromDecimal((string) ($pagedPayments[0]['applied_amount'] ?? '0.00')) === 200000,
        'Fix Round 1 Critical #1: PaymentHistoryService::getPaginatedPayments() returns intact payment rows with payment_id, billing_id, student_number, and applied_amount'
    );

    // 2e. Real OR-03 excess-payment billing_allocation_reversals (same-period + separate-period reversal-only category)
    // Reduce Tuition item 17501 from 2000.00 -> 1500.00 (-500.00) while 2000.00 Cash was already paid:
    // BillingCorrectionRequestService atomically posts:
    //   - billing_adjustments CREDIT 500.00 -> effective_assessed drops 4500.00 -> 4000.00
    //   - billing_allocation_reversals 500.00 -> net_paid drops 2000.00 -> 1500.00
    //   - student_credit_ledger CREDIT_DEPOSIT 500.00; credit_applied remains 500.00; outstanding remains 2000.00
    //   - Efficiency = (1500.00 + 500.00) / 4000.00 = 50.00%
    $revReq = $corrSvc->submitAmountChange(17501, $officerId, 'Officer Gamma', '1500.00', 'Tuition excess reversal to student credit', 'MEMO-P17E-REV', 'evidence/p17e-rev.pdf');
    $corrSvc->decide((int) $revReq['correction_request_id'], $managerId, 'Manager Epsilon', 'approve', 'Approved excess reversal');
    $corrSvc->postApprovedAdjustment((int) $revReq['correction_request_id'], $managerId, 'Manager Epsilon');
    sleep(1);

    $revRowCount = (int) $payPdo->query('SELECT COUNT(*) FROM billing_allocation_reversals WHERE billing_id = 17501')->fetchColumn();
    p17eAssert($revRowCount === 1, 'Fix Round 1 Setup: OR-03 excess CREDIT atomically inserted 1 billing_allocation_reversals row (500.00)');

    // Same-period assertions (both payment and reversal occurred today)
    $histSummarySame = $histSvc->getPaymentSummary(['academic_year' => '2026-2027', 'semester' => '1st']);
    $histCatsSame = array_column($histSvc->getCategoryTotals(['academic_year' => '2026-2027', 'semester' => '1st']), 'total', 'label');
    p17eAssert(
        ($histSummarySame['total_collections'] ?? null) === '1500.00'
            && ($histSummarySame['today_collections'] ?? null) === '1500.00'
            && ($histCatsSame['Tuition'] ?? null) === '1500.00',
        'Fix Round 1 Same-Period (PaymentHistoryService): getPaymentSummary & getCategoryTotals deduct 500.00 reversal (2000.00 -> 1500.00)'
    );

    $repSame = $pageSvc->loadForDashboard(['academic_year' => '2026-2027', 'semester' => '1st', 'period' => 'today']);
    $sameCats = array_column($repSame['fee_categories'] ?? [], 'total', 'label');
    $sameMethods = array_column($repSame['payment_methods'] ?? [], 'total', 'label');
    p17eAssert(
        ($repSame['kpis']['net_assessed_amount'] ?? null) === '4000.00'
            && ($repSame['kpis']['outstanding_balance'] ?? null) === '2000.00'
            && ($repSame['kpis']['official_academic_collections'] ?? null) === '1500.00'
            && ($repSame['kpis']['term_to_date_collections'] ?? null) === '1500.00'
            && ($repSame['kpis']['credit_applied'] ?? null) === '500.00'
            && ($sameCats['Tuition'] ?? null) === '1500.00'
            && ($sameMethods['Cash'] ?? null) === '1500.00'
            && ($repSame['reconciliation']['categories_match'] ?? false) === true
            && ($repSame['reconciliation']['payment_methods_match'] ?? false) === true
            && ($repSame['reconciliation']['payment_method_total'] ?? null) === '1500.00'
            && ($repSame['reconciliation']['status'] ?? '') === 'matched'
            && ($repSame['dashboard_metrics']['progress']['available'] ?? false) === true
            && str_contains((string) ($repSame['data_basis']['gross_net'] ?? ''), 'billing_allocation_reversals'),
        'Fix Round 1 Same-Period (Reporting): exact net totals (4000/1500/500/2000), Cash & Tuition=1500.00, direct reconciliation matched, updated data_basis'
    );

    $dashRevHttp = $cgiRequest('GET', 'cashierA', '/modules/payment/api/cashier-dashboard-data.php', 'period=today');
    $effRevPct = $dashRevHttp['body']['collection_efficiency']['percentage'] ?? null;
    p17eAssert(
        $dashRevHttp['status'] === 200 && $effRevPct === '50.00',
        'Fix Round 1 Cashier Efficiency: cashier-dashboard-data.php reflects posted reversal (2000.00 / 4000.00 = 50.00%, got ' . var_export($effRevPct, true) . ')'
    );

    // Separate-period (reversal-only period & reversal-only category): move payment to yesterday, keep reversal today!
    $yesterdayTs = $nowPht->modify('-1 day')->format('Y-m-d H:i:s');
    $payPdo->prepare('UPDATE payments SET verified_at = ?, payment_date = ? WHERE payment_id = ?')
        ->execute([$yesterdayTs, substr($yesterdayTs, 0, 10), $pay2000Id]);

    $histSummarySep = $histSvc->getPaymentSummary(['academic_year' => '2026-2027', 'semester' => '1st', 'date_range' => 'today']);
    $histCatsSep = array_column($histSvc->getCategoryTotals(['academic_year' => '2026-2027', 'semester' => '1st', 'date_range' => 'today']), 'total', 'label');
    p17eAssert(
        ($histSummarySep['total_collections'] ?? null) === '-500.00'
            && ($histSummarySep['today_collections'] ?? null) === '-500.00'
            && ($histCatsSep['Tuition'] ?? null) === '-500.00',
        'Fix Round 1 Separate-Period (PaymentHistoryService): reversal-only category/period retained as Tuition=-500.00 (never silently dropped)'
    );

    $repSep = $pageSvc->loadForDashboard(['academic_year' => '2026-2027', 'semester' => '1st', 'period' => 'today']);
    $sepCats = array_column($repSep['fee_categories'] ?? [], 'total', 'label');
    $sepMethods = array_column($repSep['payment_methods'] ?? [], 'total', 'label');
    p17eAssert(
        ($repSep['kpis']['official_academic_collections'] ?? null) === '-500.00'
            && ($repSep['kpis']['term_to_date_collections'] ?? null) === '1500.00'
            && ($sepCats['Tuition'] ?? null) === '-500.00'
            && ($sepMethods['Cash'] ?? null) === '-500.00'
            && ($repSep['reconciliation']['categories_match'] ?? false) === true
            && ($repSep['reconciliation']['payment_methods_match'] ?? false) === true
            && ($repSep['reconciliation']['category_total'] ?? null) === '-500.00'
            && ($repSep['reconciliation']['payment_method_total'] ?? null) === '-500.00'
            && ($repSep['reconciliation']['status'] ?? '') === 'matched'
            && ($repSep['dashboard_metrics']['progress']['available'] ?? false) === true,
        'Fix Round 1 Separate-Period (Reporting): reversal-only period retains Tuition=-500.00 & Cash=-500.00, direct reconciliation matched, term-to-date=1500.00'
    );

    // 2f. Fix Round 2: Multi-method, multi-period chronological LIFO pool depletion & future-payment isolation
    // Separate term (2025-2026 2nd) so Day 1..Day 4 custom date windows stay deterministic:
    //   Day 1 (2026-11-10): Cash 1000.00 (10:00) + live QR Ph 1000.00 (11:00) on Item 17503 (2000.00 total)
    //   Day 2 (2026-11-11 10:00): Reversal 1 (1000.00, payment_allocation_id=NULL) -> attributes -1000.00 to QR Ph, 0.00 to Cash
    //   Day 3 (2026-11-12 10:00): Reversal 2 (1000.00, payment_allocation_id=NULL) -> QR Ph depleted by Day 2, cascades LIFO to Cash (-1000.00 Cash, 0.00 QR Ph)
    //   Day 4 (2026-11-13 10:00): Future QR Ph payment (1000.00) -> MUST NOT leak back into Day 2 or Day 3!
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (17502, 17501, 'Enrollment', '2025-2026', '2nd', '3000.00', '0.00', '3000.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (17503, 17502, 17501, 'Tuition Fee', 'Enrollment', '3000.00', '0.00', '3000.00', 'Unpaid')");

    // Day 1: Cash 1000.00 (10:00) + QR Ph 1000.00 (11:00)
    $payPdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, gateway_environment, reference_number, receipt_number, payment_status, payment_date, verified_at, verified_by) VALUES (17501, 17502, 'Walk-in', 'Walk-in', '1000.00', 'Cash', 'live', 'REF-P17E-D1-CASH', 'OR-P17E-D1-CASH', 'Verified', '2026-11-10', '2026-11-10 10:00:00', {$cashierAId})");
    $pD1Cash = (int) $payPdo->lastInsertId();
    $payPdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES ({$pD1Cash}, 17503, '1000.00')");

    $payPdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, gateway_environment, payment_intent_id, reference_number, receipt_number, payment_status, payment_date, verified_at, verified_by) VALUES (17501, 17502, 'Online', 'Online', '1000.00', 'QRPh', 'live', 'pi_p17e_d1_qrph', 'REF-P17E-D1-QRPH', 'OR-P17E-D1-QRPH', 'Verified', '2026-11-10', '2026-11-10 11:00:00', {$cashierAId})");
    $pD1Qr = (int) $payPdo->lastInsertId();
    $payPdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES ({$pD1Qr}, 17503, '1000.00')");

    // Day 4: Future live QR Ph payment (1000.00) on 2026-11-13
    $payPdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, gateway_environment, payment_intent_id, reference_number, receipt_number, payment_status, payment_date, verified_at, verified_by) VALUES (17501, 17502, 'Online', 'Online', '1000.00', 'QRPh', 'live', 'pi_p17e_d4_qrph', 'REF-P17E-D4-QRPH', 'OR-P17E-D4-QRPH', 'Verified', '2026-11-13', '2026-11-13 10:00:00', {$cashierAId})");
    $pD4Qr = (int) $payPdo->lastInsertId();
    $payPdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES ({$pD4Qr}, 17503, '1000.00')");

    // Seed 2 parent correction requests & adjustments, plus Day 2 & Day 3 billing_allocation_reversals (payment_allocation_id = NULL)
    $insBcr = $payPdo->prepare("INSERT INTO billing_correction_requests (billing_id, billing_item_id, student_id, correction_type, source_module, fee_name_snapshot, original_amount, original_paid_amount, original_remaining_amount, original_item_status, requested_amount, requested_delta, reason, evidence_reference, evidence_file_ref, before_snapshot, requested_after_snapshot, status, requested_by, requested_by_name, approved_by, approved_by_name, correlation_id) VALUES (17502, 17503, 17501, 'AMOUNT_CHANGE', 'BILLING', 'Tuition Fee', '3000.00', '2000.00', '1000.00', 'Partial', ?, '-1000.00', ?, ?, 'evidence/lifo.pdf', '{}', '{}', 'Posted', ?, 'Officer Gamma', ?, 'Manager Epsilon', ?)");
    $insAdj = $payPdo->prepare("INSERT INTO billing_adjustments (posting_group_key, correction_request_id, billing_item_id, billing_id, student_id, adjustment_type, amount, business_reference, evidence_reference, reason, requested_by, approved_by, posted_by, effective_posted_at, correlation_id) VALUES (?, ?, 17503, 17502, 17501, 'CREDIT', '1000.00', ?, ?, ?, ?, ?, ?, ?, ?)");
    $insBar = $payPdo->prepare("INSERT INTO billing_allocation_reversals (posting_group_key, adjustment_id, billing_item_id, billing_id, student_id, payment_allocation_id, reversed_amount, reason, effective_posted_at, correlation_id) VALUES (?, ?, 17503, 17502, 17501, NULL, '1000.00', ?, ?, ?)");

    $pgkD2 = hash('sha256', 'p17e-lifo-d2');
    $cidD2 = '17e20000-0000-4000-8000-000000000002';
    $insBcr->execute(['2000.00', 'LIFO Day 2 reversal', 'MEMO-LIFO-D2', $officerId, $managerId, $cidD2]);
    $bcrD2 = (int) $payPdo->lastInsertId();
    $insAdj->execute([$pgkD2, $bcrD2, 'ADJ-LIFO-D2', 'MEMO-LIFO-D2', 'LIFO Day 2 credit', $officerId, $managerId, $managerId, '2026-11-11 10:00:00.000000', $cidD2]);
    $adjD2 = (int) $payPdo->lastInsertId();
    $insBar->execute([$pgkD2, $adjD2, 'LIFO Day 2 excess reversal', '2026-11-11 10:00:00.000000', $cidD2]);

    $pgkD3 = hash('sha256', 'p17e-lifo-d3');
    $cidD3 = '17e30000-0000-4000-8000-000000000003';
    $insBcr->execute(['1000.00', 'LIFO Day 3 reversal', 'MEMO-LIFO-D3', $officerId, $managerId, $cidD3]);
    $bcrD3 = (int) $payPdo->lastInsertId();
    $insAdj->execute([$pgkD3, $bcrD3, 'ADJ-LIFO-D3', 'MEMO-LIFO-D3', 'LIFO Day 3 credit', $officerId, $managerId, $managerId, '2026-11-12 10:00:00.000000', $cidD3]);
    $adjD3 = (int) $payPdo->lastInsertId();
    $insBar->execute([$pgkD3, $adjD3, 'LIFO Day 3 excess reversal', '2026-11-12 10:00:00.000000', $cidD3]);

    // Query Day 2 (2026-11-11): QR Ph = -1000.00, Cash = 0.00 (Day 4 payment excluded!)
    $repD2 = $pageSvc->loadForDashboard(['academic_year' => '2025-2026', 'semester' => '2nd', 'period' => 'custom', 'start_date' => '2026-11-11', 'end_date' => '2026-11-11']);
    $d2Methods = array_column($repD2['payment_methods'] ?? [], 'total', 'label');
    p17eAssert(
        ($repD2['kpis']['official_academic_collections'] ?? null) === '-1000.00'
            && ($d2Methods['QR Ph'] ?? null) === '-1000.00'
            && ($d2Methods['Cash'] ?? null) === '0.00'
            && ($repD2['reconciliation']['payment_methods_match'] ?? false) === true
            && ($repD2['reconciliation']['status'] ?? '') === 'matched',
        'Fix Round 2 LIFO Day 2: Reversal 1 attributes -1000.00 to newest Day 1 QR Ph (Cash=0.00), future Day 4 excluded, reconciliation matched'
    );

    // Query Day 3 (2026-11-12): QR Ph pool already depleted by Day 2 -> cascades LIFO to Cash = -1000.00, QR Ph = 0.00!
    $repD3 = $pageSvc->loadForDashboard(['academic_year' => '2025-2026', 'semester' => '2nd', 'period' => 'custom', 'start_date' => '2026-11-12', 'end_date' => '2026-11-12']);
    $d3Methods = array_column($repD3['payment_methods'] ?? [], 'total', 'label');
    p17eAssert(
        ($repD3['kpis']['official_academic_collections'] ?? null) === '-1000.00'
            && ($d3Methods['Cash'] ?? null) === '-1000.00'
            && ($d3Methods['QR Ph'] ?? null) === '0.00'
            && ($repD3['reconciliation']['payment_methods_match'] ?? false) === true
            && ($repD3['reconciliation']['status'] ?? '') === 'matched',
        'Fix Round 2 LIFO Day 3: Prior Day 2 depletion cascades Reversal 2 to Cash=-1000.00 (QR Ph=0.00), future Day 4 isolated, reconciliation matched'
    );

    // Query Day 2..Day 4 combined window (2026-11-11..2026-11-13): Day 4 QR Ph (+1000) must NOT absorb Day 2 or Day 3 reversals!
    // Expected: Day 4 QR Ph (+1000) + Day 2 QR Ph (-1000) = 0.00; Day 3 Cash (-1000) = -1000.00; net total = -1000.00!
    $repD24 = $pageSvc->loadForDashboard(['academic_year' => '2025-2026', 'semester' => '2nd', 'period' => 'custom', 'start_date' => '2026-11-11', 'end_date' => '2026-11-13']);
    $d24Methods = array_column($repD24['payment_methods'] ?? [], 'total', 'label');
    p17eAssert(
        ($repD24['kpis']['official_academic_collections'] ?? null) === '-1000.00'
            && ($d24Methods['Cash'] ?? null) === '-1000.00'
            && ($d24Methods['QR Ph'] ?? null) === '0.00'
            && ($repD24['reconciliation']['payment_methods_match'] ?? false) === true
            && ($repD24['reconciliation']['status'] ?? '') === 'matched',
        'Fix Round 2 LIFO Day 2..4 Intra-Window: Day 4 payment cannot absorb earlier Day 2/3 reversals (Cash=-1000.00, QR Ph=0.00, matched)'
    );

    // ========================================================================
    // IMPORTANT #3: Bulk Billing KPI Summary > 100 Runs (No Silent Truncation)
    // ========================================================================
    $insRun = $payPdo->prepare(
        "INSERT INTO ready_billing_runs (
            academic_term_id, operation, revision_no, actor_id, submitted_by, submitted_by_name_snapshot,
            submitted_at, expires_at, request_key, session_hash, manifest_hash, confirmed_manifest,
            duplicate_report_json, summary_json, status
        ) VALUES (17511, 'Generate', 1, ?, ?, 'Officer Gamma', NOW(), DATE_ADD(NOW(), INTERVAL 7 DAY), ?, ?, ?, '{}', '[]', ?, ?)"
    );
    $sessHash = hash('sha256', 'p17e-session');
    $manifestHash = hash('sha256', 'p17e-manifest');
    $summary100 = json_encode(['total_students' => 1, 'included_count' => 1, 'held_count' => 0, 'total_amount_centavos' => 10000, 'total_amount' => '100.00'], JSON_THROW_ON_ERROR);

    for ($i = 1; $i <= 105; $i++) {
        $reqKey = hash('sha256', 'p17e-bulk-sub-' . $i);
        $insRun->execute([$officerId, $officerId, $reqKey, $sessHash, $manifestHash, $summary100, 'SUBMITTED']);
    }
    for ($i = 1; $i <= 2; $i++) {
        $reqKey = hash('sha256', 'p17e-bulk-ret-' . $i);
        $insRun->execute([$officerId, $officerId, $reqKey, $sessHash, $manifestHash, $summary100, 'RETURNED_FOR_CORRECTION']);
    }
    $insRun->execute([$officerId, $officerId, hash('sha256', 'p17e-bulk-app-1'), $sessHash, $manifestHash, $summary100, 'APPROVED_PENDING_POSTING']);

    $readyRepo = new ReadyBillingRepository($payPdo);
    $kpiDirect = method_exists($readyRepo, 'runKpiSummary') ? $readyRepo->runKpiSummary() : [];
    $sessionArr = [];
    $termReader = new class implements PublishedBillingTermReader {
        public function resolve(?int $academicTermId, ?string $academicYear = null, ?string $semester = null): ?array { return ['academic_term_id' => 17511, 'ay_code' => '2026-2027', 'semester_type' => '1st', 'status' => 'OPEN']; }
    };
    $cohortProvider = new class implements ReadyBillingCohortProvider {
        public function students(array $term): array { return []; }
    };
    $readySvc = new ReadyBillingService($payPdo, $termReader, $cohortProvider, $sessionArr, 'p17e-test-session-key');
    $listed = $readySvc->listRuns(['page' => 1, 'page_size' => 50, 'status' => 'SUBMITTED,RESUBMITTED'], $managerId, '17e00000-0000-4000-8000-000000000001');
    $kpi = $listed['kpi_summary'] ?? [];

    p17eAssert(
        count($listed['runs'] ?? []) === 50
            && (int) ($kpi['pending_review_count'] ?? -1) === 105
            && ($kpi['pending_assessment_total'] ?? null) === '10500.00'
            && (int) ($kpi['approved_queue_count'] ?? -1) === 1
            && (int) ($kpi['returned_count'] ?? -1) === 2
            && (int) ($kpi['total_runs'] ?? -1) === 108
            && $kpi === $kpiDirect,
        'Important #3: ReadyBillingService::listRuns() returns uncapped kpi_summary across >100 runs (pending=105, total=10500.00, approved=1, returned=2, total_runs=108)'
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

echo "\nPhase 17E Cross-Portal Staff Hardening Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
