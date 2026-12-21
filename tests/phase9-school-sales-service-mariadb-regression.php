<?php
declare(strict_types=1);

/**
 * Phase 9 (School Sales Service) TDD MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. Standalone `services/school-sales/` structure, Dockerfile, entrypoints, and Compose wiring
 *  2. Zero PHP floats & V-01 clean (zero direct SQL writes to `payments`)
 *  3. S0-7 HMAC enforcement (`401` unsigned, `403` wrong scope, `200`/`201` signed + echoed `X-Correlation-Id`)
 *  4. Flexible Category CRUD (`POST /categories`, `/rename`, `/status`) + duplicate guard (`409`)
 *  5. Inventory Lifecycle (`initial-stock`, `stock-in`, `adjustment`, negative guard `409`, idempotent replay)
 *  6. Cash-Only POS Checkout (`POST /sales` via Registrar `student_number`):
 *     - PayMongo/online method hard-blocked (`422`)
 *     - Partial cash tender blocked (`422`)
 *     - Over-stock checkout blocked (`409`) without deducting stock
 *     - Valid Cash checkout computes exact centavos (`1380.50`, change `119.50`), atomically deducts stock (`13 -> 2`, low-stock),
 *       and emits `school_sales.sale_completed` outbox event carrying `X-Correlation-Id`
 *     - Idempotent replay produces zero duplicate deduction
 *  7. OR-04 Manager-Approved Full-Line Void/Refund + Physical Return Inspection:
 *     - Cashier submits void request -> Manager approves -> Cashier executes refund slip (`school_sales.void_executed` outbox)
 *     - Physical return inspection: `RESELLABLE` restores stock via `RETURN_RESTOCK`
 *  8. Daily Cash Closing & Independent Verification:
 *     - Cashier opens shift (`1000.00`) -> submits closing with shortage (blank remarks rejected `422`, documented remarks accepted `SUBMITTED`)
 *     - Self-verification forbidden (`403`) -> Accounting Officer escalates -> Accounting Manager resolves (`RESOLVED`)
 *  9. Separated `SCHOOL_SALES_ONLY` Sales & Reconciliation Report (`excludes_academic_tuition_and_fees: true`)
 *
 * Runs strictly on disposable MariaDB 11.8.8 database `p9_school_sales_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p9Assert(bool $cond, string $label): void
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

$requiredFiles = [
    'services/school-sales/src/SchoolSalesServiceApp.php',
    'services/school-sales/public/index.php',
    'services/school-sales/public/health.php',
    'services/school-sales/public/.htaccess',
    'services/school-sales/Dockerfile',
    'services/school-sales/README.md',
];
$missing = [];
foreach ($requiredFiles as $rel) {
    $ok = is_file($root . '/' . $rel);
    p9Assert($ok, "File exists: {$rel}");
    if (!$ok) {
        $missing[] = $rel;
    }
}

$compose = is_file($root . '/docker-compose.yml') ? (string) file_get_contents($root . '/docker-compose.yml') : '';
p9Assert(str_contains($compose, 'svc-school-sales:'), 'docker-compose.yml defines svc-school-sales');
p9Assert(str_contains($compose, 'SVC_SCHOOL_SALES_URL:'), 'web-gateway defines SVC_SCHOOL_SALES_URL');

if ($missing !== []) {
    echo "\nPhase 9 School Sales RED Summary: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once $root . '/services/_shared/bootstrap.php';
require_once $root . '/services/school-sales/src/SchoolSalesServiceApp.php';

$appSrc = (string) file_get_contents($root . '/services/school-sales/src/SchoolSalesServiceApp.php');
p9Assert(!preg_match('/\b(floatval|\(float\)|\(double\))\b/i', $appSrc), 'Zero PHP float casts in SchoolSalesServiceApp.php');
p9Assert(!preg_match('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?payments`?\b/i', $appSrc), 'V-01 clean: zero direct SQL writes to payments in SchoolSalesServiceApp.php');
foreach ([
    'school-sales:read',
    'school-sales:catalog:write',
    'school-sales:inventory:write',
    'school-sales:pos:write',
    'school-sales:approval:write',
] as $scope) {
    p9Assert(in_array($scope, EnvServiceKeyStore::KNOWN_SCOPES, true), "EnvServiceKeyStore registers scope {$scope}");
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: Live MariaDB Phase 9 tests skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit($fail === 0 ? 77 : 1);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
$srv = academicTestServer();
$payDb = 'p9_school_sales_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$p9RunSql = static function (string $db, string $sqlPath) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        $srv['port'],
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($db),
        $sqlPath
    );
    exec($cmd, $out, $code);
    if ($code !== 0) {
        throw new RuntimeException('SQL failed (' . basename($sqlPath) . '): ' . implode("\n", $out));
    }
};

$secret = str_repeat('s', 40);
$now = 1798000500;
$keyStore = new EnvServiceKeyStore(json_encode([
    'keys' => [
        [
            'key_id' => 'gw-ss-2026a',
            'client' => 'payment-gateway',
            'secret' => $secret,
            'scopes' => [
                'school-sales:read',
                'school-sales:catalog:write',
                'school-sales:inventory:write',
                'school-sales:pos:write',
                'school-sales:approval:write',
            ],
            'status' => 'active',
        ],
        [
            'key_id' => 'ro-ss-2026a',
            'client' => 'reporting-reader',
            'secret' => $secret,
            'scopes' => ['school-sales:read'],
            'status' => 'active',
        ],
    ],
], JSON_THROW_ON_ERROR));

$signReq = static function (
    string $method,
    string $path,
    string $rawBody,
    string $keyId,
    string $cid,
    string $idem = ''
) use ($secret, $now): GatewayHttpRequest {
    $canon = ServiceRequestSigner::canonical($method, $path, (string) $now, $rawBody, $idem, '');
    $sig = 'v1=' . hash_hmac('sha256', $canon, $secret);
    $headers = [
        'X-Client-Id' => $keyId,
        'X-Timestamp' => (string) $now,
        'X-Correlation-Id' => $cid,
        'X-Signature' => $sig,
    ];
    if ($idem !== '') {
        $headers['Idempotency-Key'] = $idem;
    }
    $parts = explode('?', $path, 2);
    $query = [];
    if (isset($parts[1])) {
        parse_str($parts[1], $query);
    }
    return new GatewayHttpRequest($method, $path, $headers, $rawBody, $query);
};

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $p9RunSql($payDb, $root . '/modules/payment/database/staging_payment_schema.sql');

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->exec("SET time_zone = '+08:00'");

    $adminId = 901;
    $officerId = 902;
    $managerId = 903;
    $cashierId = 905;

    // Seed student + item type for variant testing
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (9901, '2026-990001', 'Liam Santos', 'BSIT', '2', 'Enrolled')");
    $pdo->exec("INSERT IGNORE INTO school_sale_item_types (type_code, type_name, metadata_profile, status, sort_order) VALUES ('OTHER_MERCHANDISE', 'Other Merchandise', 'STANDARD_PRODUCT', 'Active', 60)");
    $typeId = (int) $pdo->query("SELECT sale_item_type_id FROM school_sale_item_types WHERE type_code = 'OTHER_MERCHANDISE' LIMIT 1")->fetchColumn();

    $verifier = new ServiceRequestVerifier($keyStore, 300, static fn(): int => $now);
    $middleware = new ServiceGatewayMiddleware($verifier);
    $app = new SchoolSalesServiceApp($pdo, $middleware);

    // 1. S0-7 HMAC Security: unsigned -> 401, wrong scope -> 403
    $cidAuth = '99999999-9999-4999-8999-999999999901';
    $res401 = $app->handle(new GatewayHttpRequest('GET', '/internal/v1/school-sales/categories', ['X-Correlation-Id' => $cidAuth], '', []));
    p9Assert($res401->status === 401 && ($res401->headers['X-Correlation-Id'] ?? '') === $cidAuth, 'Unsigned GET /categories returns 401 and echoes X-Correlation-Id');

    $catPayload = json_encode(['category_code' => 'LAB_GEAR', 'category_name' => 'Lab Safety Gear', 'sort_order' => 50, 'admin_id' => $adminId], JSON_THROW_ON_ERROR);
    $res403 = $app->handle($signReq('POST', '/internal/v1/school-sales/categories', $catPayload, 'ro-ss-2026a', $cidAuth, 'idem-ss-403'));
    p9Assert($res403->status === 403, 'Read-only key rejected with 403 on POST /categories');

    // 2. Flexible Category CRUD + duplicate check
    $resCat = $app->handle($signReq('POST', '/internal/v1/school-sales/categories', $catPayload, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999902', 'idem-ss-cat1'));
    $catId = (int) ($resCat->body['data']['sale_category_id'] ?? 0);
    p9Assert($resCat->status === 201 && $catId > 0 && ($resCat->body['data']['category_code'] ?? '') === 'LAB_GEAR', 'Flexible non-hardcoded category created (201)');

    $resCatDup = $app->handle($signReq('POST', '/internal/v1/school-sales/categories', $catPayload, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999903', 'idem-ss-cat2'));
    p9Assert($resCatDup->status === 409, 'Duplicate category code rejected with 409');

    $renameBody = json_encode(['category_name' => 'Laboratory Gear', 'sort_order' => 45, 'admin_id' => $adminId], JSON_THROW_ON_ERROR);
    $resRen = $app->handle($signReq('POST', "/internal/v1/school-sales/categories/{$catId}/rename", $renameBody, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999904', 'idem-ss-ren'));
    p9Assert($resRen->status === 200 && ($resRen->body['data']['category_name'] ?? '') === 'Laboratory Gear', 'Category renamed cleanly');

    // Seed active item, variant, and active effective price (125.50)
    $pdo->prepare("INSERT INTO school_sale_items (sale_category_id, sale_item_type_id, item_code, item_name, applicability_mode, status, created_by) VALUES (?, ?, 'GOGGLE-9', 'Lab Goggles', 'ALL', 'Active', ?)")
        ->execute([$catId, $typeId, $adminId]);
    $itemId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO school_sale_item_variants (sale_item_id, variant_code, variant_name, sku, size_label, status, created_by) VALUES (?, 'CLR-STD', 'Clear Standard', 'SKU-GOG-9', 'Standard', 'Active', ?)")
        ->execute([$itemId, $adminId]);
    $variantId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO school_sale_variant_prices (sale_variant_id, amount, currency, effective_from, effective_to, status, created_by) VALUES (?, '125.50', 'PHP', '2020-01-01 00:00:00', NULL, 'Active', ?)")
        ->execute([$variantId, $adminId]);

    // 3. Inventory Lifecycle: Initial 10 (low threshold 3), Stock-In +5 -> 15, Adjustment -2 -> 13, Negative blocked
    $initBody = json_encode(['sale_variant_id' => $variantId, 'initial_qty' => 10, 'low_stock_threshold' => 3, 'admin_id' => $adminId, 'reason' => 'Opening stock', 'idempotency_key' => 'p9-init-1'], JSON_THROW_ON_ERROR);
    $resInit = $app->handle($signReq('POST', '/internal/v1/school-sales/inventory/initial-stock', $initBody, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999905', 'idem-ss-init1'));
    p9Assert($resInit->status === 201 && (int) ($resInit->body['data']['inventory']['available_qty'] ?? 0) === 10, 'Initial stock configured at 10 (threshold 3)');

    $inBody = json_encode(['sale_variant_id' => $variantId, 'qty' => 5, 'admin_id' => $adminId, 'reason' => 'Delivery batch 2', 'idempotency_key' => 'p9-in-2'], JSON_THROW_ON_ERROR);
    $resIn = $app->handle($signReq('POST', '/internal/v1/school-sales/inventory/stock-in', $inBody, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999906', 'idem-ss-in2'));
    p9Assert($resIn->status === 200 && (int) ($resIn->body['data']['inventory']['available_qty'] ?? 0) === 15, 'Stock-in adds +5 -> 15');

    $adjBody = json_encode(['sale_variant_id' => $variantId, 'delta' => -2, 'admin_id' => $adminId, 'reason' => 'Count correction', 'idempotency_key' => 'p9-adj-3'], JSON_THROW_ON_ERROR);
    $resAdj = $app->handle($signReq('POST', '/internal/v1/school-sales/inventory/adjustment', $adjBody, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999907', 'idem-ss-adj3'));
    p9Assert($resAdj->status === 200 && (int) ($resAdj->body['data']['inventory']['available_qty'] ?? 0) === 13, 'Manual adjustment -2 -> 13');

    $adjNeg = json_encode(['sale_variant_id' => $variantId, 'delta' => -50, 'admin_id' => $adminId, 'reason' => 'Overflow test', 'idempotency_key' => 'p9-adj-neg'], JSON_THROW_ON_ERROR);
    $resAdjNeg = $app->handle($signReq('POST', '/internal/v1/school-sales/inventory/adjustment', $adjNeg, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999908', 'idem-ss-adjneg'));
    p9Assert($resAdjNeg->status === 409, 'Negative inventory adjustment blocked (409 INSUFFICIENT_STOCK)');

    // 4. Cash-Only POS Checkout guards & valid exact-centavo sale
    $pmBad = json_encode(['student_number' => '2026-990001', 'cashier_id' => $cashierId, 'items' => [['sale_variant_id' => $variantId, 'quantity' => 1]], 'cash_received' => '125.50', 'payment_method' => 'PayMongo', 'idempotency_key' => 'p9-sale-paymongo-0001'], JSON_THROW_ON_ERROR);
    $resPmBad = $app->handle($signReq('POST', '/internal/v1/school-sales/sales', $pmBad, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999909', 'idem-ss-pmbad'));
    p9Assert($resPmBad->status === 422, 'PayMongo/online method hard-blocked on School Sales (422)');

    $partBad = json_encode(['student_number' => '2026-990001', 'cashier_id' => $cashierId, 'items' => [['sale_variant_id' => $variantId, 'quantity' => 1]], 'cash_received' => '100.00', 'payment_method' => 'Cash', 'idempotency_key' => 'p9-sale-partial-00001'], JSON_THROW_ON_ERROR);
    $resPartBad = $app->handle($signReq('POST', '/internal/v1/school-sales/sales', $partBad, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999910', 'idem-ss-partbad'));
    p9Assert($resPartBad->status === 422, 'Partial cash tender blocked (422)');

    $overBad = json_encode(['student_number' => '2026-990001', 'cashier_id' => $cashierId, 'items' => [['sale_variant_id' => $variantId, 'quantity' => 20]], 'cash_received' => '5000.00', 'payment_method' => 'Cash', 'idempotency_key' => 'p9-sale-overstk-00001'], JSON_THROW_ON_ERROR);
    $resOverBad = $app->handle($signReq('POST', '/internal/v1/school-sales/sales', $overBad, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999911', 'idem-ss-overbad'));
    p9Assert($resOverBad->status === 409, 'Checkout exceeding available stock blocked (409 INSUFFICIENT_STOCK)');

    // Valid Cash-Only sale: 11 x 125.50 = 1380.50; Cash received 1500.00 -> Change 119.50; Stock 13 -> 2 (Low Stock!)
    $cidSale = '99999999-9999-4999-8999-999999999912';
    $saleBody = json_encode(['student_number' => '2026-990001', 'cashier_id' => $cashierId, 'items' => [['sale_variant_id' => $variantId, 'quantity' => 11]], 'cash_received' => '1500.00', 'remarks' => 'Lab gear checkout', 'payment_method' => 'Cash', 'idempotency_key' => 'p9-sale-valid-0000001'], JSON_THROW_ON_ERROR);
    $resSale = $app->handle($signReq('POST', '/internal/v1/school-sales/sales', $saleBody, 'gw-ss-2026a', $cidSale, 'idem-ss-sale1'));
    $cashSaleId = (int) ($resSale->body['data']['cash_sale_id'] ?? 0);
    $outboxSale = $pdo->prepare("SELECT correlation_id FROM service_event_outbox WHERE source_service = 'school_sales' AND event_type = 'school_sales.sale_completed' AND aggregate_id = ?");
    $outboxSale->execute([(string) $cashSaleId]);
    p9Assert(
        $resSale->status === 201
            && ($resSale->body['data']['total'] ?? '') === '1380.50'
            && ($resSale->body['data']['change'] ?? '') === '119.50'
            && (string) $outboxSale->fetchColumn() === $cidSale,
        'Valid Cash checkout computes exact centavos (1380.50, change 119.50) and emits outbox event'
    );

    // Replay returns duplicate=true and stock stays at 2 (low stock!)
    $resSaleRep = $app->handle($signReq('POST', '/internal/v1/school-sales/sales', $saleBody, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999913', 'idem-ss-sale1-rep'));
    $resInvLow = $app->handle($signReq('GET', '/internal/v1/school-sales/inventory?low_stock_only=1', '', 'ro-ss-2026a', '99999999-9999-4999-8999-999999999914'));
    p9Assert(
        $resSaleRep->status === 200
            && ($resSaleRep->body['data']['duplicate'] ?? false) === true
            && count($resInvLow->body['data']['items'] ?? []) === 1
            && (int) ($resInvLow->body['data']['items'][0]['available_qty'] ?? -1) === 2,
        'Sale replay is idempotent and stock atomically deducted to 2 (low-stock alert)'
    );

    // 5. OR-04 Manager-Approved Void/Refund + Physical Return Inspection (RESELLABLE restores stock!)
    $lineId = (int) $pdo->query("SELECT cash_sale_line_id FROM cash_sale_items WHERE cash_sale_id = {$cashSaleId} LIMIT 1")->fetchColumn();
    $vReqBody = json_encode(['cash_sale_line_id' => $lineId, 'cashier_id' => $cashierId, 'reason' => 'Student withdrew lab subject', 'actor_name' => 'Cashier Ana'], JSON_THROW_ON_ERROR);
    $resVReq = $app->handle($signReq('POST', '/internal/v1/school-sales/voids/request', $vReqBody, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999915', 'idem-ss-vreq'));
    $reqId = (int) ($resVReq->body['data']['request_id'] ?? 0);
    p9Assert($resVReq->status === 201 && $reqId > 0, 'Cashier creates OR-04 full-line void request');

    $vDecBody = json_encode(['manager_id' => $managerId, 'approve' => true, 'note' => 'Verified withdrawal slip', 'actor_name' => 'Manager Cruz'], JSON_THROW_ON_ERROR);
    $resVDec = $app->handle($signReq('POST', "/internal/v1/school-sales/voids/{$reqId}/decide", $vDecBody, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999916', 'idem-ss-vdec'));
    p9Assert($resVDec->status === 200 && ($resVDec->body['data']['status'] ?? '') === 'Approved', 'Accounting Manager approves OR-04 void request');

    $cidVExec = '99999999-9999-4999-8999-999999999917';
    $vExecBody = json_encode(['cashier_id' => $cashierId, 'actor_name' => 'Cashier Ana'], JSON_THROW_ON_ERROR);
    $resVExec = $app->handle($signReq('POST', "/internal/v1/school-sales/voids/{$reqId}/execute", $vExecBody, 'gw-ss-2026a', $cidVExec, 'idem-ss-vexec'));
    $voidId = (int) ($resVExec->body['data']['cashier_sale_void_id'] ?? 0);
    $outboxVoid = $pdo->prepare("SELECT correlation_id FROM service_event_outbox WHERE source_service = 'school_sales' AND event_type = 'school_sales.void_executed' AND aggregate_id = ?");
    $outboxVoid->execute([(string) $voidId]);
    p9Assert($resVExec->status === 200 && $voidId > 0 && (string) $outboxVoid->fetchColumn() === $cidVExec, 'Cashier executes approved void refund slip and publishes outbox event');

    // Physical Return Inspection: RESELLABLE restores +11 -> 13!
    $inspBody = json_encode([
        'cashier_sale_void_id' => $voidId,
        'sale_variant_id' => $variantId,
        'returned_quantity' => 11,
        'inspection_result' => 'RESELLABLE',
        'inspection_notes' => 'Factory sealed unopened goggles',
        'inspector_id' => $cashierId,
    ], JSON_THROW_ON_ERROR);
    $resInsp = $app->handle($signReq('POST', '/internal/v1/school-sales/returns/inspect', $inspBody, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999918', 'idem-ss-insp'));
    p9Assert($resInsp->status === 201 && ($resInsp->body['data']['restocked'] ?? false) === true, 'Physical return inspection (RESELLABLE) restores stock via RETURN_RESTOCK');

    // 6. Daily Cash Closing: Opening 1000 + Sales 1380.50 - Refund 1380.50 = Expected 1000.00; Actual 980.00 -> Variance -20.00
    $today = (string) $pdo->query("SELECT DATE(sold_at) FROM cash_sales WHERE cash_sale_id = {$cashSaleId}")->fetchColumn();
    $openBody = json_encode(['business_date' => $today, 'cashier_id' => $cashierId, 'opening_cash' => '1000.00'], JSON_THROW_ON_ERROR);
    $resOpen = $app->handle($signReq('POST', '/internal/v1/school-sales/closings/open', $openBody, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999919', 'idem-ss-open'));
    $closingId = (int) ($resOpen->body['data']['closing_id'] ?? 0);
    p9Assert($resOpen->status === 201 && $closingId > 0 && ($resOpen->body['data']['status'] ?? '') === 'OPEN', 'Cashier shift opened with 1000.00');

    $subBad = json_encode(['cashier_id' => $cashierId, 'actual_cash' => '980.00', 'remarks' => ''], JSON_THROW_ON_ERROR);
    $resSubBad = $app->handle($signReq('POST', "/internal/v1/school-sales/closings/{$closingId}/submit", $subBad, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999920', 'idem-ss-subbad'));
    p9Assert($resSubBad->status === 422, 'Daily closing variance without mandatory explanation rejected (422)');

    $subOk = json_encode(['cashier_id' => $cashierId, 'actual_cash' => '980.00', 'remarks' => 'Shortage of 20.00 noted during drawer count'], JSON_THROW_ON_ERROR);
    $resSubOk = $app->handle($signReq('POST', "/internal/v1/school-sales/closings/{$closingId}/submit", $subOk, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999921', 'idem-ss-subok'));
    p9Assert(
        $resSubOk->status === 200
            && ($resSubOk->body['data']['expected_cash'] ?? '') === '1000.00'
            && ($resSubOk->body['data']['variance_amount'] ?? '') === '-20.00',
        'Daily closing computes exact expected cash (1000.00) and variance (-20.00)'
    );

    // Self-verification blocked -> Officer escalates -> Manager resolves
    $verSelf = json_encode(['officer_id' => $cashierId, 'remarks' => 'Self check', 'escalate' => false], JSON_THROW_ON_ERROR);
    $resVerSelf = $app->handle($signReq('POST', "/internal/v1/school-sales/closings/{$closingId}/verify", $verSelf, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999922', 'idem-ss-verself'));
    p9Assert($resVerSelf->status === 403, 'Cashier self-verification forbidden (403)');

    $verEsc = json_encode(['officer_id' => $officerId, 'remarks' => 'Escalating 20.00 shortage to Manager', 'escalate' => true], JSON_THROW_ON_ERROR);
    $resVerEsc = $app->handle($signReq('POST', "/internal/v1/school-sales/closings/{$closingId}/verify", $verEsc, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999923', 'idem-ss-veresc'));
    p9Assert($resVerEsc->status === 200 && ($resVerEsc->body['data']['status'] ?? '') === 'DISCREPANCY_ESCALATED', 'Accounting Officer escalates discrepancy to Accounting Manager');

    $resBody = json_encode(['manager_id' => $managerId, 'remarks' => 'Variance incident logged and settled'], JSON_THROW_ON_ERROR);
    $resResolve = $app->handle($signReq('POST', "/internal/v1/school-sales/closings/{$closingId}/resolve", $resBody, 'gw-ss-2026a', '99999999-9999-4999-8999-999999999924', 'idem-ss-res'));
    p9Assert($resResolve->status === 200 && ($resResolve->body['data']['status'] ?? '') === 'RESOLVED', 'Accounting Manager resolves escalated discrepancy');

    // 7. Separated SCHOOL_SALES_ONLY Report
    $resRep = $app->handle($signReq('GET', "/internal/v1/school-sales/reports/reconciliation?start_date={$today}&end_date={$today}", '', 'ro-ss-2026a', '99999999-9999-4999-8999-999999999925'));
    p9Assert(
        $resRep->status === 200
            && ($resRep->body['data']['revenue_stream'] ?? '') === 'SCHOOL_SALES_ONLY'
            && ($resRep->body['data']['excludes_academic_tuition_and_fees'] ?? false) === true
            && ($resRep->body['data']['summary']['gross_cash_sales'] ?? '') === '1380.50'
            && ($resRep->body['data']['summary']['approved_cash_refunds'] ?? '') === '1380.50'
            && ($resRep->body['data']['summary']['net_school_sales_cash'] ?? '') === '0.00',
        'Separated SCHOOL_SALES_ONLY report computes exact gross/refund/net totals'
    );
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
}

echo "\nPhase 9 School Sales Service MariaDB 11.8.8 Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
