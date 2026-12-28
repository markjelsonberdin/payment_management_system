<?php
declare(strict_types=1);

/**
 * Phase 17C (Cashier Portal Hardening — Batch 3) Live MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. Static UI / No-Float / Enum / P1-5 Guardrails:
 *     - ZERO standalone 'NON_RESELLABLE' outside 'DAMAGED_NON_RESELLABLE' in school-items-panel.php
 *       and school-sales-closing-workspace.js.
 *     - DAMAGED_NON_RESELLABLE, #ssRetVoidPicker, #ssDenomCounterWrap, #ssLiveClosingPreview,
 *       Quick Tender bar (data-quick-tender), SKU Enter-to-Add handler, and d.summary report fix exist.
 *     - ZERO (float) / floatval() in CashierSchoolSalesCatalogService.php, school-items-panel.php,
 *       and school-sale-voids.php.
 *     - ZERO parseFloat( / .toFixed( in school-sales-closing-workspace.js and school-items-panel.php JS.
 *  2. Live MariaDB 11.8.8 + PHP-CGI Live Stock Sync (A1 / P1-1 / P0-6):
 *     - Seed active School Sale item with Variant A (available_qty=2, low_stock_threshold=3),
 *       Variant B (available_qty=0, low_stock_threshold=2), and Variant C (untracked).
 *     - CashierSchoolSalesCatalogService & live HTTP api/cashier-school-sales-catalog.php return:
 *       Variant A -> stock_status=LOW_STOCK, available_qty=2, exact decimal price string;
 *       Variant B -> stock_status=OUT_OF_STOCK, available_qty=0;
 *       Variant C -> tracked=false, stock_status=UNTRACKED, available_qty=null.
 *  3. Real-Time Checkout -> Stock Drop -> Accounting Admin Alert:
 *     - CashSaleService::create() checkout of qty 2 on Variant A drops catalog live stock immediately
 *       to available_qty=0 (OUT_OF_STOCK) and triggers Accounting Admin alert + notification.
 *  4. Return Inspection DAMAGED_NON_RESELLABLE & Auto-Fill Picker (P0-2 & A5):
 *     - Execute OR-04 void on Variant A for cashierA and another void for cashierB.
 *     - Live HTTP GET api/cashier/school-sale-voids.php?action=uninspected_returns as cashierA
 *       returns ONLY cashierA's voided variant (zero IDOR).
 *     - Live HTTP POST api/accounting/school-sales-inventory.php (action=inspect_return,
 *       inspection_result=DAMAGED_NON_RESELLABLE) returns HTTP 200, keeps available_qty=0
 *       (damaged item NOT restocked), and removes that void line from uninspected_returns.
 *
 * Runs strictly on disposable MariaDB 11.8.8 databases `p17c_core_test` and `p17c_pay_test` (dropped in `finally`).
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
require_once ROOT_PATH . '/modules/payment/includes/CashierSchoolSalesCatalogService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesInventoryService.php';
require_once ROOT_PATH . '/modules/payment/includes/SchoolSalesInventoryAlertService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashSaleService.php';
require_once ROOT_PATH . '/modules/payment/includes/CashierSaleVoidService.php';

$pass = 0;
$fail = 0;
function p17cAssert(bool $cond, string $label): void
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
    throw new RuntimeException('BLOCKED: php-cgi executable is required for Phase 17C live endpoint tests.');
}

// ============================================================================
// PART 1: Static UI / No-Float / Enum / P1-5 Guardrails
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
    'modules/payment/includes/CashierSchoolSalesCatalogService.php',
    'modules/payment/pages/cashier/school-items-panel.php',
    'modules/payment/api/cashier/school-sale-voids.php',
];
foreach ($zeroFloatTargets as $rel) {
    $src = (string) file_get_contents(ROOT_PATH . '/' . $rel);
    $code = $stripComments($src);
    p17cAssert(
        !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $code),
        "Zero-Float Static: {$rel} has zero (float) casts or floatval() calls"
    );
}

$panelPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/cashier/school-items-panel.php');
$workspaceJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/school-sales-closing-workspace.js');

// Zero standalone NON_RESELLABLE (outside DAMAGED_NON_RESELLABLE)
p17cAssert(
    !preg_match('/(?<!DAMAGED_)NON_RESELLABLE/', $panelPhp)
        && str_contains($panelPhp, 'DAMAGED_NON_RESELLABLE'),
    'P0-2 Enum Static: school-items-panel.php uses DAMAGED_NON_RESELLABLE with zero standalone NON_RESELLABLE'
);
p17cAssert(
    !preg_match('/(?<!DAMAGED_)NON_RESELLABLE/', $workspaceJs)
        && str_contains($workspaceJs, 'DAMAGED_NON_RESELLABLE'),
    'P0-2 Enum Static: school-sales-closing-workspace.js uses DAMAGED_NON_RESELLABLE with zero standalone NON_RESELLABLE'
);

// Batch 3 UI hooks
p17cAssert(
    str_contains($panelPhp, 'id="ssRetVoidPicker"')
        && str_contains($panelPhp, 'id="ssDenomCounterWrap"')
        && str_contains($panelPhp, 'id="ssLiveClosingPreview"')
        && str_contains($panelPhp, 'data-quick-tender="exact"')
        && str_contains($panelPhp, 'data-quick-tender="100000"')
        && (str_contains($panelPhp, "ev.key === 'Enter'") || str_contains($panelPhp, "ev.key !== 'Enter'"))
        && str_contains($panelPhp, 'OUT_OF_STOCK')
        && str_contains($panelPhp, 'LOW_STOCK'),
    'Batch 3 UI Hooks: school-items-panel.php includes #ssRetVoidPicker, #ssDenomCounterWrap, #ssLiveClosingPreview, Quick Tender, SKU Enter-to-Add, and Live Stock status badges'
);

// P1-5 report keys & zero-float JS in workspace + panel
p17cAssert(
    str_contains($workspaceJs, 'd.summary')
        && str_contains($workspaceJs, 'net_school_sales_cash')
        && str_contains($workspaceJs, 'ssRetVoidPicker')
        && str_contains($workspaceJs, 'uninspected_returns')
        && str_contains($workspaceJs, 'ssDenomCounterWrap')
        && str_contains($workspaceJs, 'ssLiveClosingPreview'),
    'Batch 3 Workspace JS: school-sales-closing-workspace.js fixes P1-5 (d.summary / net_school_sales_cash) and wires return picker, denomination counter, and live closing preview'
);
p17cAssert(
    !preg_match('/\bparseFloat\s*\(|\.toFixed\s*\(/', $workspaceJs)
        && !preg_match('/\bparseFloat\s*\(|\.toFixed\s*\(/', $panelPhp),
    'Zero-Float JS Static: school-sales-closing-workspace.js and school-items-panel.php have zero parseFloat() or .toFixed()'
);
p17cAssert(
    str_contains($workspaceJs, "actualInput.value = anyEntered ? centsToPlainDecimal(totalCents) : ''")
        && str_contains($workspaceJs, "String(picked.status) === 'OPEN'")
        && str_contains($workspaceJs, "firstOpenClosing ? String(firstOpenClosing.closing_id) : ''"),
    'Review Fix Static: denomination backspace clears #ssCloseActualCash and live closing preview restricts to OPEN shifts'
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 + PHP-CGI Integration Tests
// ============================================================================
$srv = academicTestServer();
$coreDb = 'p17c_core_test';
$payDb = 'p17c_pay_test';
$sessDir = sys_get_temp_dir() . '/p17c-cgi-' . bin2hex(random_bytes(8));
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

    // Ensure Cashier permissions are granted in Core DB
    $corePdo->exec("INSERT IGNORE INTO role_permissions (role_key, module_key, granted) VALUES ('cashier', 'payment.school_sales', 1)");
    $corePdo->exec("INSERT IGNORE INTO role_permissions (role_key, module_key, granted) VALUES ('cashier', 'cashier.void.request', 1)");
    $corePdo->exec("INSERT IGNORE INTO role_permissions (role_key, module_key, granted) VALUES ('cashier', 'cashier.void.execute', 1)");
    $corePdo->exec("UPDATE role_permissions SET granted = 1 WHERE role_key = 'cashier' AND module_key IN ('payment.school_sales','cashier.void.request','cashier.void.execute')");

    $cashierAId = 9917301;
    $cashierBId = 9917302;
    $adminId = 9917303;
    $managerId = 9917304;
    $pwdHash = '$2y$10$' . str_repeat('x', 53);

    $insUser = $corePdo->prepare(
        "INSERT INTO users (id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at)
         VALUES (?, ?, ?, ?, ?, ?, 'active', 0, NOW())"
    );
    $insUser->execute([$cashierAId, 'p17c-cashier-a', 'p17c-ca@example.invalid', $pwdHash, 'Cashier Alpha', 'cashier']);
    $insUser->execute([$cashierBId, 'p17c-cashier-b', 'p17c-cb@example.invalid', $pwdHash, 'Cashier Beta', 'cashier']);
    $insUser->execute([$adminId, 'p17c-admin', 'p17c-adm@example.invalid', $pwdHash, 'Admin Gamma', 'accounting_admin']);
    $insUser->execute([$managerId, 'p17c-manager', 'p17c-mgr@example.invalid', $pwdHash, 'Manager Delta', 'accounting_manager']);

    $actorProfiles = [
        'cashierA' => ['id' => $cashierAId, 'name' => 'Cashier Alpha', 'role' => 'cashier'],
        'cashierB' => ['id' => $cashierBId, 'name' => 'Cashier Beta', 'role' => 'cashier'],
        'admin'    => ['id' => $adminId, 'name' => 'Admin Gamma', 'role' => 'accounting_admin'],
        'manager'  => ['id' => $managerId, 'name' => 'Manager Delta', 'role' => 'accounting_manager'],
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
            'SERVER_SOFTWARE' => 'p17c-cgi',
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
            'REMOTE_PORT' => '50173',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => 'P17C Regression Runner',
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

    // Seed Student + School Sale Item with Variant A (LOW_STOCK: qty 2, threshold 3),
    // Variant B (OUT_OF_STOCK: qty 0, threshold 2), and Variant C (UNTRACKED)
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (17301, 517301, 'S2026017301', 'Reyes, Juan Carlos', 'BSIT', '3', 'Enrolled')");
    $payPdo->exec("INSERT IGNORE INTO school_sale_item_types (type_code, type_name, metadata_profile, status, sort_order) VALUES ('OTHER_MERCHANDISE', 'Other Merchandise', 'STANDARD_PRODUCT', 'Active', 60)");
    $typeId = (int) $payPdo->query("SELECT sale_item_type_id FROM school_sale_item_types WHERE type_code = 'OTHER_MERCHANDISE' LIMIT 1")->fetchColumn();
    $payPdo->prepare("INSERT INTO school_sale_categories (category_code, category_name, status, sort_order, created_by) VALUES ('UNIFORMS_P17C', 'Uniforms', 'Active', 10, ?)")->execute([$adminId]);
    $catId = (int) $payPdo->lastInsertId();

    $payPdo->prepare("INSERT INTO school_sale_items (sale_category_id, sale_item_type_id, item_code, item_name, applicability_mode, status, created_by) VALUES (?, ?, 'LAB-GOWN-17C', 'Lab Gown', 'ALL', 'Active', ?)")->execute([$catId, $typeId, $adminId]);
    $itemId = (int) $payPdo->lastInsertId();

    // Variant A: available_qty = 2, low_stock_threshold = 3 -> LOW_STOCK
    $payPdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, sort_order, status, created_by) VALUES (?, 'LG-M', 'Medium', 'SKU-LG-M-17C', 'M', 1, 'Active', ?)")->execute([$itemId, $adminId]);
    $varAId = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '250.50', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', ?)")->execute([$varAId, $adminId]);
    $payPdo->prepare("INSERT INTO school_sales_inventory (sale_variant_id, available_qty, low_stock_threshold, updated_by) VALUES (?, 2, 3, ?)")->execute([$varAId, $adminId]);

    // Variant B: available_qty = 0, low_stock_threshold = 2 -> OUT_OF_STOCK
    $payPdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, sort_order, status, created_by) VALUES (?, 'LG-L', 'Large', 'SKU-LG-L-17C', 'L', 2, 'Active', ?)")->execute([$itemId, $adminId]);
    $varBId = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '275.00', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', ?)")->execute([$varBId, $adminId]);
    $payPdo->prepare("INSERT INTO school_sales_inventory (sale_variant_id, available_qty, low_stock_threshold, updated_by) VALUES (?, 0, 2, ?)")->execute([$varBId, $adminId]);

    // Variant C: Untracked (no row in school_sales_inventory)
    $payPdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, sort_order, status, created_by) VALUES (?, 'LG-XL', 'Extra Large', 'SKU-LG-XL-17C', 'XL', 3, 'Active', ?)")->execute([$itemId, $adminId]);
    $varCId = (int) $payPdo->lastInsertId();
    $payPdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '300.00', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', ?)")->execute([$varCId, $adminId]);

    // ========================================================================
    // TEST 1: Live Stock Sync via Catalog Service & Live PHP-CGI Catalog API
    // ========================================================================
    $catalogSvc = new CashierSchoolSalesCatalogService($payPdo);
    $svcList = $catalogSvc->listSellableItems(17301);
    $svcVariants = [];
    foreach ($svcList['items'][0]['variants'] ?? [] as $v) {
        $svcVariants[(int) $v['variant_id']] = $v;
    }
    p17cAssert(
        ($svcVariants[$varAId]['inventory']['tracked'] ?? null) === true
            && ($svcVariants[$varAId]['inventory']['available_qty'] ?? null) === 2
            && ($svcVariants[$varAId]['inventory']['low_stock_threshold'] ?? null) === 3
            && ($svcVariants[$varAId]['inventory']['stock_status'] ?? null) === 'LOW_STOCK'
            && ($svcVariants[$varAId]['current_price']['amount'] ?? null) === '250.50'
            && ($svcVariants[$varBId]['inventory']['tracked'] ?? null) === true
            && ($svcVariants[$varBId]['inventory']['available_qty'] ?? null) === 0
            && ($svcVariants[$varBId]['inventory']['stock_status'] ?? null) === 'OUT_OF_STOCK'
            && ($svcVariants[$varCId]['inventory']['tracked'] ?? null) === false
            && array_key_exists('available_qty', $svcVariants[$varCId]['inventory'] ?? [])
            && $svcVariants[$varCId]['inventory']['available_qty'] === null
            && ($svcVariants[$varCId]['inventory']['stock_status'] ?? null) === 'UNTRACKED',
        'Catalog Service Live Stock Sync: Variant A=LOW_STOCK(2, 250.50), Variant B=OUT_OF_STOCK(0), Variant C=UNTRACKED(null)'
    );

    $catHttp = $cgiRequest('GET', 'cashierA', '/modules/payment/api/cashier-school-sales-catalog.php', 'action=items&student_id=17301');
    $httpVariants = [];
    foreach ($catHttp['body']['data']['items'][0]['variants'] ?? [] as $v) {
        $httpVariants[(int) $v['variant_id']] = $v;
    }
    p17cAssert(
        $catHttp['status'] === 200
            && ($catHttp['body']['ok'] ?? false) === true
            && ($httpVariants[$varAId]['inventory']['stock_status'] ?? null) === 'LOW_STOCK'
            && ($httpVariants[$varAId]['inventory']['available_qty'] ?? null) === 2
            && ($httpVariants[$varBId]['inventory']['stock_status'] ?? null) === 'OUT_OF_STOCK'
            && ($httpVariants[$varBId]['inventory']['available_qty'] ?? null) === 0,
        'Live HTTP api/cashier-school-sales-catalog.php exposes live tracked inventory & stock_status'
    );

    // ========================================================================
    // TEST 2: Real-Time Checkout -> Stock Drop (0) -> Accounting Admin Alert
    // ========================================================================
    $saleSvc = new CashSaleService($payPdo, $corePdo);
    $saleA = $saleSvc->create(
        17301,
        $cashierAId,
        [['sale_variant_id' => $varAId, 'quantity' => 2]],
        '501.00',
        'Checkout exhausting Variant A stock',
        'p17c-sale-exhaust-0001'
    );
    $saleAId = (int) ($saleA['cash_sale_id'] ?? 0);
    p17cAssert($saleAId > 0 && ($saleA['total'] ?? '') === '501.00', 'CashSaleService::create() succeeded for qty 2 on Variant A (501.00)');

    $catAfter = $cgiRequest('GET', 'cashierA', '/modules/payment/api/cashier-school-sales-catalog.php', 'action=items&student_id=17301');
    $afterVariants = [];
    foreach ($catAfter['body']['data']['items'][0]['variants'] ?? [] as $v) {
        $afterVariants[(int) $v['variant_id']] = $v;
    }
    $alertRow = $payPdo->query("SELECT alert_state, last_qty FROM school_sales_inventory_alerts WHERE sale_variant_id = {$varAId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $notifStmt = $payPdo->prepare("SELECT COUNT(*) FROM payment_notifications WHERE recipient_user_id = ? AND event_key LIKE ?");
    $notifStmt->execute([$adminId, "ss-inv-alert:{$varAId}:%"]);
    $adminNotifCount = (int) $notifStmt->fetchColumn();

    p17cAssert(
        ($afterVariants[$varAId]['inventory']['available_qty'] ?? null) === 0
            && ($afterVariants[$varAId]['inventory']['stock_status'] ?? null) === 'OUT_OF_STOCK'
            && ($alertRow['alert_state'] ?? null) === 'OUT_OF_STOCK'
            && (int) ($alertRow['last_qty'] ?? -1) === 0
            && $adminNotifCount >= 1,
        'Real-Time Checkout -> Catalog immediately reflects OUT_OF_STOCK (0) and Accounting Admin alert + notification created'
    );

    // ========================================================================
    // TEST 3: Return Inspection DAMAGED_NON_RESELLABLE & Auto-Fill Picker (P0-2 & A5)
    // ========================================================================
    // Also create a sale for cashierB on Variant C so we verify strict Cashier scoping (zero IDOR!)
    $saleB = $saleSvc->create(
        17301,
        $cashierBId,
        [['sale_variant_id' => $varCId, 'quantity' => 1]],
        '300.00',
        'Cashier B sale for IDOR test',
        'p17c-sale-cashierb-0001'
    );
    $saleBId = (int) ($saleB['cash_sale_id'] ?? 0);

    $voidSvc = new CashierSaleVoidService($payPdo, new PaymentAuditOutboxService($payPdo));

    // Void for cashierA (Variant A, qty 2)
    $lineAId = (int) $payPdo->query("SELECT cash_sale_line_id FROM cash_sale_items WHERE cash_sale_id = {$saleAId} LIMIT 1")->fetchColumn();
    $reqA = $voidSvc->request($lineAId, $cashierAId, 'Damaged seams on returned Lab Gown', ['user_id' => $cashierAId, 'role_key' => 'cashier']);
    $voidSvc->decide((int) $reqA['request_id'], $managerId, true, 'Approved refund', ['user_id' => $managerId, 'role_key' => 'accounting_manager']);
    $execA = $voidSvc->execute((int) $reqA['request_id'], $cashierAId, ['user_id' => $cashierAId, 'role_key' => 'cashier']);
    $voidAId = (int) ($execA['cashier_sale_void_id'] ?? 0);

    // Void for cashierB (Variant C, qty 1)
    $lineBId = (int) $payPdo->query("SELECT cash_sale_line_id FROM cash_sale_items WHERE cash_sale_id = {$saleBId} LIMIT 1")->fetchColumn();
    $reqB = $voidSvc->request($lineBId, $cashierBId, 'Wrong size returned', ['user_id' => $cashierBId, 'role_key' => 'cashier']);
    $voidSvc->decide((int) $reqB['request_id'], $managerId, true, 'Approved refund B', ['user_id' => $managerId, 'role_key' => 'accounting_manager']);
    $execB = $voidSvc->execute((int) $reqB['request_id'], $cashierBId, ['user_id' => $cashierBId, 'role_key' => 'cashier']);
    $voidBId = (int) ($execB['cashier_sale_void_id'] ?? 0);

    p17cAssert($voidAId > 0 && $voidBId > 0, "Executed OR-04 voids for cashierA (#{$voidAId}) and cashierB (#{$voidBId})");

    // GET uninspected_returns as cashierA -> ONLY cashierA's voided variant
    $pickerA = $cgiRequest('GET', 'cashierA', '/modules/payment/api/cashier/school-sale-voids.php', 'action=uninspected_returns');
    $pickerItems = is_array($pickerA['body']['items'] ?? null) ? $pickerA['body']['items'] : [];
    p17cAssert(
        $pickerA['status'] === 200
            && ($pickerA['body']['ok'] ?? false) === true
            && count($pickerItems) === 1
            && (int) ($pickerItems[0]['void_id'] ?? 0) === $voidAId
            && (int) ($pickerItems[0]['sale_id'] ?? 0) === $saleAId
            && (int) ($pickerItems[0]['sale_variant_id'] ?? 0) === $varAId
            && (int) ($pickerItems[0]['quantity_refunded'] ?? 0) === 2
            && ($pickerItems[0]['item_name'] ?? '') === 'Lab Gown'
            && ($pickerItems[0]['variant_name'] ?? '') === 'Medium'
            && ($pickerItems[0]['receipt_number'] ?? '') !== ''
            && ($pickerItems[0]['completed_at'] ?? '') !== '',
        'Live HTTP GET school-sale-voids.php?action=uninspected_returns returns ONLY cashierA voided variant (zero IDOR)'
    );

    // POST inspect_return with DAMAGED_NON_RESELLABLE -> HTTP 200, stock stays 0
    $inspRes = $cgiRequest('POST', 'cashierA', '/modules/payment/api/accounting/school-sales-inventory.php', '', [
        'action' => 'inspect_return',
        'cashier_sale_void_id' => $voidAId,
        'sale_variant_id' => $varAId,
        'returned_quantity' => 2,
        'inspection_result' => 'DAMAGED_NON_RESELLABLE',
        'inspection_notes' => 'Torn fabric inspected at counter — non-resellable',
    ]);
    $availAfterInsp = (int) $payPdo->query("SELECT available_qty FROM school_sales_inventory WHERE sale_variant_id = {$varAId}")->fetchColumn();
    p17cAssert(
        $inspRes['status'] === 200
            && ($inspRes['body']['ok'] ?? false) === true
            && ($inspRes['body']['data']['restocked'] ?? true) === false
            && $availAfterInsp === 0,
        'Live HTTP POST school-sales-inventory.php inspect_return (DAMAGED_NON_RESELLABLE) returns HTTP 200 and keeps available_qty=0 (no restock)'
    );

    // Second GET uninspected_returns as cashierA -> voidA is no longer listed!
    $pickerAfter = $cgiRequest('GET', 'cashierA', '/modules/payment/api/cashier/school-sale-voids.php', 'action=uninspected_returns');
    $pickerItemsAfter = is_array($pickerAfter['body']['items'] ?? null) ? $pickerAfter['body']['items'] : [];
    p17cAssert(
        $pickerAfter['status'] === 200
            && ($pickerAfter['body']['ok'] ?? false) === true
            && count($pickerItemsAfter) === 0,
        'Live HTTP GET uninspected_returns excludes already-inspected void line on subsequent fetch'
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

echo "\nPhase 17C Cashier Batch 3 MariaDB Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
