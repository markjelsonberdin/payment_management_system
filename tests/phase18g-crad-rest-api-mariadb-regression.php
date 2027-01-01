<?php
declare(strict_types=1);

/**
 * Phase 18G Live MariaDB 11.8.8 Regression Suite — CRAD Read-Only REST API v1 (`/api/v1/crad/*`).
 *
 * Verifies:
 *  1. Zero PHP (float)/floatval()/round()/number_format() casts in CradRestController.php.
 *  2. Canonical `crad:fees:read` & `crad:payments:read` scopes registered in EnvServiceKeyStore.
 *  3. GET /api/v1/crad/fees returns active CRAD-RES1 & CRAD-RES2 catalog items and NEVER non-CRAD Tuition.
 *  4. GET /api/v1/crad/students/S269990001/fees enforces strict data minimization (Tuition excluded),
 *     canonical ^S[0-9]{9}$ student_number resolution, and 3-part clearance gate:
 *     - Unpaid -> crad_cleared=false, remaining_balance="1500.00", payment_status="Unpaid"
 *     - Partial verified -> crad_cleared=false, remaining_balance="500.00", payment_status="Partial"
 *     - Full verified -> crad_cleared=true, remaining_balance="0.00", payment_status="Paid"
 *  5. GET /api/v1/crad/payments/status returns CRAD-allocated payments only (never Tuition-only payments),
 *     sets allow_crad_progress correctly, and rejects empty query with 400 INVALID_QUERY.
 *  6. GET /api/v1/crad/payments supports updated_since incremental polling & cursor pagination,
 *     and rejects invalid timestamps with 422 INVALID_TIMESTAMP.
 *  7. Strict RBAC scope isolation: Student Portal key gets 403 SCOPE_NOT_GRANTED on CRAD endpoints;
 *     unsigned request gets 401; unknown student gets 404 STUDENT_NOT_FOUND.
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/gateway/StranglerGatewayRouter.php';

$pass = 0;
$fail = 0;
function p18gCheck(bool $ok, string $label): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

// 1. Static zero-float & scope guardrails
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

$cradCode = $stripComments((string) file_get_contents(ROOT_PATH . '/api/v1/controllers/CradRestController.php'));
p18gCheck(
    !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(|\bround\s*\(|\bnumber_format\s*\(/i', $cradCode),
    'Static Zero-Float: CradRestController.php has zero (float)/floatval/round/number_format'
);
p18gCheck(
    in_array('crad:fees:read', EnvServiceKeyStore::KNOWN_SCOPES, true)
    && in_array('crad:payments:read', EnvServiceKeyStore::KNOWN_SCOPES, true),
    'EnvServiceKeyStore registers crad:fees:read and crad:payments:read scopes'
);

// 2. Live MariaDB 11.8.8 Setup (`p18g_crad_api_test`)
$srv = academicTestServer();
$testDb = 'p18g_crad_api_test';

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
        throw new RuntimeException('SQL import failed: ' . implode("\n", array_slice($out, 0, 10)));
    }
};

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
    $rootPdo->exec("CREATE DATABASE `{$testDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $importSql($testDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $testDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);

    // Seed fees: Tuition (non-CRAD), CRAD-RES1 (Research 1), CRAD-RES2 (Research 2)
    $pdo->exec("INSERT IGNORE INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1, 'Tuition', 1, 'Active'), (2, 'Non-Academic', 2, 'Active')");
    $pdo->exec("INSERT INTO fees (category_id, fee_code, fee_name, description, default_amount, is_required, status) VALUES
        (1, 'TUI-001', 'Tuition Fee', 'Undergraduate Tuition', 5000.00, 1, 'Active'),
        (2, 'CRAD-RES1', 'Research 1', 'Research 1 Proposal & Clearance Fee', 1500.00, 1, 'Active'),
        (2, 'CRAD-RES2', 'Research 2', 'Research 2 Final Defense & Clearance Fee', 2000.00, 1, 'Active')");

    $feeIds = [];
    foreach ($pdo->query("SELECT fee_code, fee_id FROM fees WHERE fee_code IN ('TUI-001','CRAD-RES1','CRAD-RES2')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $feeIds[$r['fee_code']] = (int) $r['fee_id'];
    }

    // Seed canonical ^S[0-9]{9}$ test student S269990001
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status)
                VALUES (9901, 'S269990001', 'Demo Student CRAD', 'BSIT', '4', 'Enrolled')");
    $studentId = (int) $pdo->lastInsertId();

    // Seed billing with Tuition (5000) + CRAD-RES1 (1500) + CRAD-RES2 (2000)
    $pdo->prepare("INSERT INTO billing (student_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status, created_at)
                   VALUES (?, '2026-2027', '1st', 'Enrollment', 8500.00, 0.00, 8500.00, 'Unpaid', '2026-08-15 09:00:00')")->execute([$studentId]);
    $billingId = (int) $pdo->lastInsertId();

    $insItem = $pdo->prepare("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (?, ?, ?, 'Enrollment Assessment', ?, 0.00, ?, 'Unpaid')");
    $insItem->execute([$billingId, $feeIds['TUI-001'], 'Tuition Fee', '5000.00', '5000.00']);
    $tuitionItemId = (int) $pdo->lastInsertId();
    $insItem->execute([$billingId, $feeIds['CRAD-RES1'], 'Research 1', '1500.00', '1500.00']);
    $res1ItemId = (int) $pdo->lastInsertId();
    $insItem->execute([$billingId, $feeIds['CRAD-RES2'], 'Research 2', '2000.00', '2000.00']);
    $res2ItemId = (int) $pdo->lastInsertId();

    // Configure HMAC service keys: CRAD client vs Student Portal client
    $cradSecret = str_repeat('c', 48);
    $studentSecret = str_repeat('s', 48);
    $keysJson = json_encode([
        'keys' => [
            [
                'key_id' => 'crad-test-2026a',
                'client' => 'crad-service',
                'secret' => $cradSecret,
                'scopes' => ['crad:fees:read', 'crad:payments:read'],
                'status' => 'active',
            ],
            [
                'key_id' => 'student-portal-2026a',
                'client' => 'student-portal',
                'secret' => $studentSecret,
                'scopes' => ['student:self'],
                'status' => 'active',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $now = 1798700000;
    $clock = static fn (): int => $now;
    $keyStore = new EnvServiceKeyStore($keysJson);
    $verifier = new ServiceRequestVerifier($keyStore, 300, $clock);
    $middleware = new ServiceGatewayMiddleware($verifier, 100, 100, $clock);
    $router = new StranglerGatewayRouter($pdo, $middleware);

    $signedGet = static function (string $pathWithQuery, string $keyId, string $secret) use ($now, $router): GatewayHttpResponse {
        $corr = sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
        $canonical = implode("\n", ['PMS-HMAC-v1', 'GET', $pathWithQuery, (string) $now, hash('sha256', ''), '', '']);
        $sig = 'v1=' . hash_hmac('sha256', $canonical, $secret);
        $req = new GatewayHttpRequest(
            'GET',
            $pathWithQuery,
            [
                'X-Client-Id' => $keyId,
                'X-Timestamp' => (string) $now,
                'X-Correlation-Id' => $corr,
                'X-Signature' => $sig,
            ],
            ''
        );
        return $router->handle($req);
    };

    // Test 1: GET /api/v1/crad/fees returns CRAD-RES1 & CRAD-RES2 only (never TUI-001)
    $rCatalog = $signedGet('/api/v1/crad/fees', 'crad-test-2026a', $cradSecret);
    $catCodes = array_column($rCatalog->body['data']['fees'] ?? [], 'fee_code');
    p18gCheck($rCatalog->status === 200 && in_array('CRAD-RES1', $catCodes, true) && in_array('CRAD-RES2', $catCodes, true), 'GET /crad/fees returns CRAD-RES1 and CRAD-RES2');
    p18gCheck(!in_array('TUI-001', $catCodes, true), 'GET /crad/fees strictly excludes non-CRAD Tuition (TUI-001)');
    p18gCheck(($rCatalog->headers['Cache-Control'] ?? '') === 'no-store', 'GET /crad/fees returns Cache-Control: no-store');

    // Test 2: GET /api/v1/crad/students/S269990001/fees (Unpaid state + Privacy isolation)
    $rUnpaid = $signedGet('/api/v1/crad/students/s269990001/fees', 'crad-test-2026a', $cradSecret);
    $assessments = $rUnpaid->body['data']['assessments'] ?? [];
    $aCodes = array_column($assessments, 'fee_code');
    p18gCheck($rUnpaid->status === 200 && ($rUnpaid->body['data']['student_number'] ?? '') === 'S269990001', 'GET /crad/students/{student_number}/fees resolves ^S[0-9]{9}$ case-insensitively');
    p18gCheck(count($assessments) === 2 && !in_array('TUI-001', $aCodes, true), 'Student CRAD fees exclude Tuition Fee (2 CRAD items only)');
    p18gCheck(($rUnpaid->body['data']['all_crad_fees_cleared'] ?? true) === false, 'Unpaid student has all_crad_fees_cleared=false');
    p18gCheck(($assessments[0]['crad_cleared'] ?? true) === false && ($assessments[0]['remaining_balance'] ?? '') === '1500.00' && ($assessments[0]['payment_status'] ?? '') === 'Unpaid', 'Unpaid CRAD-RES1 reports crad_cleared=false, remaining_balance=1500.00, status=Unpaid');

    // Post a Tuition-only verified payment (5000.00) — must NEVER appear in CRAD payments or clear CRAD fees
    $pdo->prepare("INSERT INTO payments (billing_id, student_id, amount, payment_method, payment_channel, transaction_type, payment_status, reference_number, receipt_number, payment_date, verified_by, verified_at, created_at)
                   VALUES (?, ?, '5000.00', 'Walk-in', 'Cash', 'Walk-in', 'Verified', 'REF-TUI-01', 'OR-2026-000001', '2026-08-16', 1, '2026-08-16 10:00:00', '2026-08-16 10:00:00')")->execute([$billingId, $studentId]);
    $tuiPayId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES (?, ?, '5000.00')")->execute([$tuiPayId, $tuitionItemId]);

    // Post a Partial Verified payment on CRAD-RES1 (1000.00 of 1500.00)
    $pdo->prepare("INSERT INTO payments (billing_id, student_id, amount, payment_method, payment_channel, transaction_type, payment_status, reference_number, receipt_number, payment_date, verified_by, verified_at, created_at)
                   VALUES (?, ?, '1000.00', 'Walk-in', 'Cash', 'Walk-in', 'Verified', 'REF-CRAD-PART', 'OR-2026-000002', '2026-08-17', 1, '2026-08-17 11:00:00', '2026-08-17 11:00:00')")->execute([$billingId, $studentId]);
    $partPayId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES (?, ?, '1000.00')")->execute([$partPayId, $res1ItemId]);

    // Test 3: Partial payment MUST keep crad_cleared=false
    $rPartial = $signedGet('/api/v1/crad/students/S269990001/fees?fee_code=CRAD-RES1', 'crad-test-2026a', $cradSecret);
    $res1Part = $rPartial->body['data']['assessments'][0] ?? [];
    p18gCheck(
        $rPartial->status === 200
        && ($res1Part['crad_cleared'] ?? true) === false
        && ($res1Part['remaining_balance'] ?? '') === '500.00'
        && ($res1Part['payment_status'] ?? '') === 'Partial',
        'Partial CRAD-RES1 payment reports crad_cleared=false, remaining_balance=500.00, status=Partial'
    );

    // Post remaining 500.00 Verified on CRAD-RES1 (full settlement!)
    $pdo->prepare("INSERT INTO payments (billing_id, student_id, amount, payment_method, payment_channel, transaction_type, payment_status, reference_number, receipt_number, payment_date, verified_by, verified_at, created_at)
                   VALUES (?, ?, '500.00', 'Walk-in', 'Cash', 'Walk-in', 'Verified', 'REF-CRAD-FULL', 'OR-2026-000003', '2026-08-18', 1, '2026-08-18 14:30:00', '2026-08-18 14:30:00')")->execute([$billingId, $studentId]);
    $fullPayId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES (?, ?, '500.00')")->execute([$fullPayId, $res1ItemId]);

    // Test 4: Full verified CRAD-RES1 meets all 3 clearance criteria; CRAD-RES2 still unpaid -> all_crad_fees_cleared=false
    $rFullRes1 = $signedGet('/api/v1/crad/students/S269990001/fees', 'crad-test-2026a', $cradSecret);
    $byCode = [];
    foreach ($rFullRes1->body['data']['assessments'] ?? [] as $a) {
        $byCode[$a['fee_code']] = $a;
    }
    p18gCheck(
        ($byCode['CRAD-RES1']['crad_cleared'] ?? false) === true
        && ($byCode['CRAD-RES1']['remaining_balance'] ?? '') === '0.00'
        && in_array($byCode['CRAD-RES1']['payment_status'] ?? '', ['Paid', 'Verified'], true),
        'Fully paid CRAD-RES1 satisfies 3-part clearance gate (crad_cleared=true, 0.00, Paid/Verified)'
    );
    p18gCheck(
        ($byCode['CRAD-RES2']['crad_cleared'] ?? true) === false
        && ($rFullRes1->body['data']['all_crad_fees_cleared'] ?? true) === false,
        'Unpaid CRAD-RES2 keeps all_crad_fees_cleared=false'
    );

    // Test 5: GET /api/v1/crad/payments/status returns CRAD payments only (Tuition payment REF-TUI-01 excluded -> 404)
    $rStatusTui = $signedGet('/api/v1/crad/payments/status?reference_number=REF-TUI-01', 'crad-test-2026a', $cradSecret);
    p18gCheck($rStatusTui->status === 404, 'GET /crad/payments/status hides non-CRAD Tuition payment (404)');

    $rStatusCrad = $signedGet('/api/v1/crad/payments/status?reference_number=REF-CRAD-FULL', 'crad-test-2026a', $cradSecret);
    $txFull = $rStatusCrad->body['data']['transactions'][0] ?? [];
    p18gCheck(
        $rStatusCrad->status === 200
        && ($txFull['receipt_number'] ?? '') === 'OR-2026-000003'
        && ($txFull['allow_crad_progress'] ?? false) === true
        && ($txFull['crad_amount'] ?? '') === '500.00',
        'GET /crad/payments/status returns verified CRAD receipt metadata and allow_crad_progress=true'
    );
    p18gCheck(
        isset($txFull['payment_date'])
        && str_starts_with((string) $txFull['payment_date'], '2026-08-18')
        && str_ends_with((string) $txFull['payment_date'], '+08:00')
        && ($txFull['confirmation_number'] ?? '') === 'REF-CRAD-FULL',
        'GET /crad/payments/status includes ISO +08:00 payment_date and confirmation_number fallback to reference_number'
    );

    // Online PayMongo Verified payment on CRAD-RES2 (partial 500.00) must expose payment_intent_id as confirmation_number
    $pdo->prepare("INSERT INTO payments (billing_id, student_id, amount, payment_method, payment_channel, transaction_type, gateway_environment, payment_status, reference_number, payment_intent_id, receipt_number, payment_date, verified_by, verified_at, created_at)
                   VALUES (?, ?, '500.00', 'Online', 'QRPh', 'Online', 'live', 'Verified', 'PAY-CRAD-QR-001', 'pi_crad_verify_001', NULL, '2026-08-19', 1, '2026-08-19 09:15:00', '2026-08-19 09:10:00')")->execute([$billingId, $studentId]);
    $qrPayId = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES (?, ?, '500.00')")->execute([$qrPayId, $res2ItemId]);

    $rStatusQr = $signedGet('/api/v1/crad/payments/status?reference_number=PAY-CRAD-QR-001', 'crad-test-2026a', $cradSecret);
    $txQr = $rStatusQr->body['data']['transactions'][0] ?? [];
    p18gCheck(
        $rStatusQr->status === 200
        && ($txQr['confirmation_number'] ?? '') === 'pi_crad_verify_001'
        && str_starts_with((string) ($txQr['payment_date'] ?? ''), '2026-08-19')
        && ($txQr['allow_crad_progress'] ?? true) === false,
        'Online CRAD payment exposes payment_intent_id as confirmation_number and keeps allow_crad_progress=false when partial'
    );

    $rStatusEmpty = $signedGet('/api/v1/crad/payments/status', 'crad-test-2026a', $cradSecret);
    p18gCheck($rStatusEmpty->status === 400 && ($rStatusEmpty->body['error'] ?? '') === 'INVALID_QUERY', 'GET /crad/payments/status rejects empty query with 400 INVALID_QUERY');

    // Test 6: GET /api/v1/crad/payments incremental polling + pagination + bad timestamp
    $rFeed = $signedGet('/api/v1/crad/payments?updated_since=2026-08-17T00:00:00%2B08:00&limit=1', 'crad-test-2026a', $cradSecret);
    $txs1 = $rFeed->body['data']['transactions'] ?? [];
    p18gCheck(
        $rFeed->status === 200
        && count($txs1) === 1
        && ($rFeed->body['data']['has_more'] ?? false) === true
        && ($rFeed->body['data']['next_cursor'] ?? 0) === $partPayId,
        'GET /crad/payments paginates deterministically with has_more=true and next_cursor'
    );

    $rFeedPage2 = $signedGet('/api/v1/crad/payments?updated_since=2026-08-17T00:00:00%2B08:00&limit=10&cursor=' . $partPayId, 'crad-test-2026a', $cradSecret);
    $txs2 = $rFeedPage2->body['data']['transactions'] ?? [];
    p18gCheck(
        $rFeedPage2->status === 200
        && count($txs2) === 2
        && ($txs2[0]['reference_number'] ?? '') === 'REF-CRAD-FULL'
        && ($txs2[1]['reference_number'] ?? '') === 'PAY-CRAD-QR-001'
        && ($rFeedPage2->body['data']['has_more'] ?? true) === false,
        'GET /crad/payments cursor page 2 returns remaining CRAD payments in order and has_more=false'
    );

    $rBadTs = $signedGet('/api/v1/crad/payments?updated_since=not-a-timestamp', 'crad-test-2026a', $cradSecret);
    p18gCheck($rBadTs->status === 422 && ($rBadTs->body['error'] ?? '') === 'INVALID_TIMESTAMP', 'GET /crad/payments rejects malformed updated_since with 422 INVALID_TIMESTAMP');

    // Test 7: Security boundaries (403 wrong scope, 401 unsigned, 404 unknown student)
    $rWrongScope = $signedGet('/api/v1/crad/students/S269990001/fees', 'student-portal-2026a', $studentSecret);
    p18gCheck($rWrongScope->status === 403 && ($rWrongScope->body['error'] ?? '') === 'SCOPE_NOT_GRANTED', 'Student Portal key is denied CRAD routes with 403 SCOPE_NOT_GRANTED');

    $rUnsigned = $router->handle(new GatewayHttpRequest('GET', '/api/v1/crad/fees', [], ''));
    p18gCheck($rUnsigned->status === 401, 'Unsigned GET /crad/fees rejected with 401');

    $rUnknown = $signedGet('/api/v1/crad/students/S999999999/fees', 'crad-test-2026a', $cradSecret);
    p18gCheck($rUnknown->status === 404 && ($rUnknown->body['error'] ?? '') === 'STUDENT_NOT_FOUND', 'Unknown ^S[0-9]{9}$ returns 404 STUDENT_NOT_FOUND');

    // Sending X-Student-Ref on a non-student:self CRAD route must be refused (400 STUDENT_REF_NOT_ALLOWED)
    $corrRef = '33333333-4444-4555-8666-777777777777';
    $canonRef = implode("\n", ['PMS-HMAC-v1', 'GET', '/api/v1/crad/fees', (string) $now, hash('sha256', ''), '', 'S269990001']);
    $rBadRefHeader = $router->handle(new GatewayHttpRequest(
        'GET',
        '/api/v1/crad/fees',
        [
            'X-Client-Id' => 'crad-test-2026a',
            'X-Timestamp' => (string) $now,
            'X-Correlation-Id' => $corrRef,
            'X-Student-Ref' => 'S269990001',
            'X-Signature' => 'v1=' . hash_hmac('sha256', $canonRef, $cradSecret),
        ],
        ''
    ));
    p18gCheck(
        $rBadRefHeader->status === 400 && ($rBadRefHeader->body['error'] ?? '') === 'STUDENT_REF_NOT_ALLOWED',
        'Sending X-Student-Ref on CRAD route returns 400 STUDENT_REF_NOT_ALLOWED'
    );
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
}

echo "Phase 18G CRAD REST API v1 Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
