<?php
declare(strict_types=1);
/**
 * Phase 4B Comprehensive MariaDB 11.8.8 Regression Suite:
 * - S0-7 Slice 2: ServiceGatewayMiddleware (HMAC-SHA256, scope enforcement, rate limiting, fail-closed)
 * - /api/v1 External Cross-Group REST APIs:
 *     - Student Portal (/api/v1/me/billing, /soa, /payments, /payment-intents, /resume, /cancel, /payment-concerns)
 *     - Registrar (/api/v1/registrar/students/{ref}/financial-clearance, /sync)
 *     - Enrollment (/api/v1/enrollment/payment-step-events -> durable S0-5 outbox)
 *     - SMS2 Core (/api/v1/notifications + /read — Closes V-07)
 * - /internal/v1 Service-to-Service HTTP Contracts & Interface Parity:
 *     - HttpPublishedFeeScheduleReader vs FeeSchedulePublishedReader
 *     - HttpTermActivityReader vs BillingTermActivityReader
 *     - HttpTermCloseBlockerReader vs PaymentTermCloseBlockerReader
 *     - Fee Policy, School Sales Catalog, Student Balance, Posted Payment
 *
 * Runs strictly on disposable cloned database `s0_decoupling_test` (cleaned up in finally).
 */
if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}
require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/gateway/StranglerGatewayRouter.php';
require_once ROOT_PATH . '/modules/payment/includes/gateway/InternalHttpAdapters.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

$checks = 0;
function gwCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

function gwRunMysqlFile(string $dbName, string $sqlPath): void
{
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $s = academicTestServer();
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($s['host']),
        $s['port'],
        escapeshellarg($s['user']),
        $s['pass'] !== '' ? '--password=' . escapeshellarg($s['pass']) : '',
        escapeshellarg($dbName),
        $sqlPath
    );
    exec($cmd, $out, $code);
    if ($code !== 0) {
        throw new RuntimeException('SQL failed (' . basename($sqlPath) . '): ' . implode("\n", $out));
    }
}

$targetDb = 's0_decoupling_test';
$pdo = pbCloneTestDatabase('pms_payment_db_test', $targetDb, ['payment_gateway_settings']);
$tmpFiles = [];

try {
    $idRow = $pdo->query("SELECT DATABASE() AS db, VERSION() AS ver, COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch(PDO::FETCH_ASSOC);
    echo "Phase 4B MariaDB Regression: db={$idRow['db']} ver={$idRow['ver']} snap={$idRow['snap']}\n";

    // Apply Phase 2D OR-03, Phase 3B Concern, and Phase 4A S0-6/S0-5 migrations on cloned DB
    $migDir = ROOT_PATH . '/modules/payment/database/migrations/';
    foreach (['or03-ledger-credit-migration.sql', 'payment-concern-rebuild-migration.sql', 's0-6-s0-5-decoupling-migration.sql'] as $sqlFile) {
        $raw = (string) file_get_contents($migDir . $sqlFile);
        $patched = str_replace("'pms_payment_db_test'", "'pms_payment_db_test','s0_decoupling_test'", $raw);
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gw4b_' . bin2hex(random_bytes(4)) . '.sql';
        file_put_contents($tmp, $patched);
        $tmpFiles[] = $tmp;
        gwRunMysqlFile($targetDb, $tmp);
    }

    // Create published fee schedule fixture using pbCommittedFixture
    $fixture = pbCommittedFixture($pdo);
    $termId = (int) $fixture['term'];

    // Create a student, billing, billing_item, notification, and verified payment
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (950001, '2026-770001', 'Gateway Student One', 'BSCS', '2', 'Enrolled')");
    $sid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO fee_categories (category_name, priority_order, status) VALUES ('GW Tuition', 1, 'Active')");
    $catId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES ($catId, 'Tuition GW', 4000.00, 1, 'Active')");
    $feeId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, remaining_balance, billing_status) VALUES ($sid, $termId, '2609-2610', '1st', 'Assessment', 4000.00, 4000.00, 'Unpaid')");
    $bid = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES ($bid, $feeId, 'Tuition GW', 'Assessment', 4000.00, 0.00, 4000.00, 'Unpaid')");
    $pdo->exec("INSERT INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (950001, 'gw-test:1', 'Billing Ready', 'Your billing is ready.', '/modules/student-portal/pages/account-balance.php')");

    // Build test keys JSON for all 5 consumers (Student Portal, Registrar, Enrollment, Core, Internal)
    $keysJson = json_encode([
        'keys' => [
            ['key_id' => 'portal-2026a', 'client' => 'student-portal', 'secret' => str_repeat('P', 40), 'scopes' => ['student:self'], 'status' => 'active'],
            ['key_id' => 'registrar-2026a', 'client' => 'registrar', 'secret' => str_repeat('R', 40), 'scopes' => ['billing:students:read', 'enrollment:events:write'], 'status' => 'active'],
            ['key_id' => 'enrollment-2026a', 'client' => 'enrollment', 'secret' => str_repeat('E', 40), 'scopes' => ['enrollment:events:write'], 'status' => 'active'],
            ['key_id' => 'core-2026a', 'client' => 'sms2-core', 'secret' => str_repeat('C', 40), 'scopes' => ['notifications:read'], 'status' => 'active'],
            ['key_id' => 'internal-2026a', 'client' => 'payment-internal', 'secret' => str_repeat('I', 40), 'scopes' => [
                'fee-catalogue:read',
                'fee-catalogue:fee-policy:read',
                'fee-catalogue:school-sales:read',
                'billing:term-activity:read',
                'billing:balance:read',
                'ledger:close-blockers:read',
                'ledger:pending-status:write',
                'ledger:posted-payments:read',
            ], 'status' => 'active'],
        ],
    ], JSON_THROW_ON_ERROR);

    $fixedNow = 1797755000;
    $store = new EnvServiceKeyStore($keysJson);
    $verifier = new ServiceRequestVerifier($store, 300, static fn(): int => $fixedNow);
    $middleware = new ServiceGatewayMiddleware($verifier, 200, 60, static fn(): int => $fixedNow);
    $router = new StranglerGatewayRouter($pdo, $middleware);

    $portalKey = $store->findKey('portal-2026a');
    $regKey = $store->findKey('registrar-2026a');
    $enrKey = $store->findKey('enrollment-2026a');
    $coreKey = $store->findKey('core-2026a');
    $intKey = $store->findKey('internal-2026a');

    $dispatch = static function (
        ServiceKey $key,
        string $method,
        string $pathWithQuery,
        ?array $body = null,
        string $idemp = '',
        string $studentRef = ''
    ) use ($router, $fixedNow): GatewayHttpResponse {
        $raw = $body !== null ? json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : '';
        $cid = '11111111-2222-4333-8444-555555555555';
        $headers = ServiceRequestSigner::headers($key, $method, $pathWithQuery, $raw, $cid, $idemp, $studentRef, $fixedNow);
        $q = [];
        $qPos = strpos($pathWithQuery, '?');
        if ($qPos !== false) {
            parse_str(substr($pathWithQuery, $qPos + 1), $q);
        }
        return $router->handle(new GatewayHttpRequest($method, $pathWithQuery, $headers, $raw, $q));
    };

    // 1. Auth Fail-Closed checks (401 missing auth, 403 wrong scope, 400 missing X-Student-Ref)
    $unauth = $router->handle(new GatewayHttpRequest('GET', '/api/v1/me/billing', []));
    gwCheck($unauth->status === 401 && $unauth->body['error'] === 'SERVICE_AUTH_REQUIRED', 'Auth: Unauthenticated request returns 401');

    $wrongScope = $dispatch($coreKey, 'GET', '/api/v1/registrar/students/2026-770001/financial-clearance');
    gwCheck($wrongScope->status === 403 && $wrongScope->body['error'] === 'SCOPE_NOT_GRANTED', 'Auth: Wrong scope returns 403 SCOPE_NOT_GRANTED');

    $noStudentRef = $dispatch($portalKey, 'GET', '/api/v1/me/billing');
    gwCheck($noStudentRef->status === 400 && $noStudentRef->body['error'] === 'STUDENT_REF_REQUIRED', 'Auth: student:self without X-Student-Ref returns 400');

    // 2. Student Portal /api/v1/me/... endpoints
    $meBill = $dispatch($portalKey, 'GET', '/api/v1/me/billing', null, '', '2026-770001');
    gwCheck($meBill->status === 200 && $meBill->body['data']['student_number'] === '2026-770001' && $meBill->body['data']['account_summary']['consolidated_outstanding'] === '4000.00', 'Student Portal: GET /api/v1/me/billing returns exact-centavo summary');

    $meSoa = $dispatch($portalKey, 'GET', "/api/v1/me/billing/{$termId}/soa", null, '', '2026-770001');
    gwCheck($meSoa->status === 200 && $meSoa->body['data']['soa']['outstanding_balance'] === '4000.00', 'Student Portal: GET /api/v1/me/billing/{termId}/soa returns term SOA');

    $meIntent1 = $dispatch($portalKey, 'POST', '/api/v1/me/payment-intents', [
        'billing_id' => $bid,
        'amount' => '1500.00',
        'payment_channel' => 'QRPh',
    ], 'portal-intent-001', '2026-770001');
    gwCheck($meIntent1->status === 201 && $meIntent1->body['data']['idempotent_replay'] === false, 'Student Portal: POST /api/v1/me/payment-intents creates Pending intent');
    $intentRef = (string) $meIntent1->body['data']['intent']['reference_number'];

    // Idempotent replay with same Idempotency-Key returns 200 replay with identical reference!
    $meIntentReplay = $dispatch($portalKey, 'POST', '/api/v1/me/payment-intents', [
        'billing_id' => $bid,
        'amount' => '1500.00',
        'payment_channel' => 'QRPh',
    ], 'portal-intent-001', '2026-770001');
    gwCheck($meIntentReplay->status === 200 && $meIntentReplay->body['data']['idempotent_replay'] === true && $meIntentReplay->body['data']['intent']['reference_number'] === $intentRef, 'Student Portal: POST /payment-intents replays idempotently');

    $meResume = $dispatch($portalKey, 'POST', "/api/v1/me/payment-intents/{$intentRef}/resume", [], 'portal-resume-001', '2026-770001');
    gwCheck($meResume->status === 200 && $meResume->body['data']['resumable'] === true, 'Student Portal: POST /payment-intents/{ref}/resume returns resumable intent');

    $meCancel = $dispatch($portalKey, 'POST', "/api/v1/me/payment-intents/{$intentRef}/cancel", [], 'portal-cancel-001', '2026-770001');
    gwCheck($meCancel->status === 200 && $meCancel->body['data']['payment_status'] === 'Cancelled', 'Student Portal: POST /payment-intents/{ref}/cancel transitions Pending->Cancelled via Ledger');

    $mePay = $dispatch($portalKey, 'GET', '/api/v1/me/payments', null, '', '2026-770001');
    gwCheck($mePay->status === 200 && count($mePay->body['data']['payments']) === 1, 'Student Portal: GET /api/v1/me/payments returns payment history');

    $meConcernPost = $dispatch($portalKey, 'POST', '/api/v1/me/payment-concerns', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-GW-001',
        'payment_date' => '2026-12-19',
        'claimed_amount' => '1500.00',
        'description' => 'Submitted from external Student Portal via /api/v1',
    ], 'portal-concern-001', '2026-770001');
    gwCheck($meConcernPost->status === 201 && $meConcernPost->body['data']['ocr_status'] === 'Not Scanned', 'Student Portal: POST /api/v1/me/payment-concerns submits concern with Manual Scan Only');

    $meConcernList = $dispatch($portalKey, 'GET', '/api/v1/me/payment-concerns', null, '', '2026-770001');
    gwCheck($meConcernList->status === 200 && count($meConcernList->body['data']['concerns']) === 1, 'Student Portal: GET /api/v1/me/payment-concerns lists student concerns');

    // 3. Registrar Integration
    $regClear = $dispatch($regKey, 'GET', '/api/v1/registrar/students/2026-770001/financial-clearance');
    gwCheck($regClear->status === 200 && $regClear->body['data']['financially_cleared'] === false && $regClear->body['data']['consolidated_outstanding'] === '4000.00', 'Registrar: GET financial-clearance returns exact balance and clearance flag');

    $regSync = $dispatch($regKey, 'POST', '/api/v1/registrar/students/sync', [
        'student_number' => '2026-770099',
        'full_name' => 'Registrar Synced Student',
        'program_code' => 'BSIT',
        'year_level' => '1',
        'enrollment_status' => 'Enrolled',
    ], 'reg-sync-001');
    gwCheck($regSync->status === 201 && $regSync->body['data']['action'] === 'created', 'Registrar: POST /students/sync creates canonical student profile');

    // 4. Enrollment Integration -> Durable S0-5 Outbox
    $enrEv = $dispatch($enrKey, 'POST', '/api/v1/enrollment/payment-step-events', [
        'student_number' => '2026-770001',
        'academic_year' => '2609-2610',
        'semester' => '1st',
        'event_type' => 'enrollment.ready_for_payment',
    ], 'enr-step-001');
    gwCheck($enrEv->status === 201 && $enrEv->body['data']['accepted'] === true && !empty($enrEv->body['data']['outbox']['event_id']), 'Enrollment: POST /payment-step-events enqueues durable S0-5 outbox event');

    // 5. SMS2 Core Notifications (Closes V-07!)
    $coreNotifs = $dispatch($coreKey, 'GET', '/api/v1/notifications?user_id=950001&unread_only=1');
    gwCheck($coreNotifs->status === 200 && $coreNotifs->body['data']['count'] === 1, 'SMS2 Core (V-07 closed): GET /api/v1/notifications reads payment_notifications via REST');

    $coreMarkRead = $dispatch($coreKey, 'POST', '/api/v1/notifications/read', ['user_id' => 950001, 'event_key' => 'gw-test:1'], 'core-read-001');
    gwCheck($coreMarkRead->status === 200 && $coreMarkRead->body['data']['marked_count'] === 1, 'SMS2 Core (V-07 closed): POST /api/v1/notifications/read marks notification read');

    $coreNotifsAfter = $dispatch($coreKey, 'GET', '/api/v1/notifications?user_id=950001&unread_only=1');
    gwCheck($coreNotifsAfter->status === 200 && $coreNotifsAfter->body['data']['count'] === 0, 'SMS2 Core (V-07 closed): Unread count is now 0');

    // 6. /internal/v1 HTTP Adapters — Exact Parity with In-Process PHP Implementations!
    $inMemoryTransport = static function (string $method, string $pathWithQuery, array $headers, string $rawBody) use ($router): array {
        $q = [];
        $qPos = strpos($pathWithQuery, '?');
        if ($qPos !== false) {
            parse_str(substr($pathWithQuery, $qPos + 1), $q);
        }
        $resp = $router->handle(new GatewayHttpRequest($method, $pathWithQuery, $headers, $rawBody, $q));
        return ['status' => $resp->status, 'body' => json_encode($resp->body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    };
    $httpTransport = new InternalHttpTransport($intKey, '', $inMemoryTransport, static fn(): int => $fixedNow);

    // 6a. PublishedFeeScheduleReader parity
    $inProcSchedule = (new FeeSchedulePublishedReader($pdo))->publishedSchedule($termId);
    $httpSchedule = (new HttpPublishedFeeScheduleReader($httpTransport))->publishedSchedule($termId);
    gwCheck($httpSchedule === $inProcSchedule, 'Internal Parity: HttpPublishedFeeScheduleReader matches in-process FeeSchedulePublishedReader byte-for-byte');

    // 6b. TermActivityReader parity
    $inProcAct = (new BillingTermActivityReader($pdo))->hasFinancialActivity('2609-2610', '1st');
    $httpAct = (new HttpTermActivityReader($httpTransport))->hasFinancialActivity('2609-2610', '1st');
    gwCheck($httpAct === $inProcAct && $httpAct === true, 'Internal Parity: HttpTermActivityReader matches in-process BillingTermActivityReader');

    // 6c. TermCloseBlockerReader parity
    $termArg = ['academic_term_id' => $termId, 'ay_code' => '2609-2610', 'semester_type' => '1st', 'start_date' => '2609-08-01', 'end_date' => '2609-12-20'];
    $inProcBlockers = (new PaymentTermCloseBlockerReader($pdo))->closeBlockers($termArg);
    $httpBlockers = (new HttpTermCloseBlockerReader($httpTransport))->closeBlockers($termArg);
    gwCheck($httpBlockers === $inProcBlockers, 'Internal Parity: HttpTermCloseBlockerReader matches in-process PaymentTermCloseBlockerReader');

    // 6d. Fee Policy, School Sales Catalog, Student Balance
    $fpResp = $dispatch($intKey, 'GET', '/internal/v1/fee-policy');
    gwCheck($fpResp->status === 200 && isset($fpResp->body['data']['fee_policy']), 'Internal: GET /internal/v1/fee-policy returns S0-6 fee policy');

    $ssResp = $dispatch($intKey, 'GET', '/internal/v1/school-sales/catalog');
    gwCheck($ssResp->status === 200 && is_array($ssResp->body['data']['items']), 'Internal: GET /internal/v1/school-sales/catalog returns catalog items');

    $balResp = $dispatch($intKey, 'GET', '/internal/v1/billing/students/2026-770001/balance');
    gwCheck($balResp->status === 200 && $balResp->body['data']['consolidated_outstanding'] === '4000.00', 'Internal: GET /internal/v1/billing/students/{ref}/balance returns exact balance');

    // 7. Rate-limit check (429)
    $tightMw = new ServiceGatewayMiddleware($verifier, 2, 2, static fn(): int => $fixedNow);
    $tightRouter = new StranglerGatewayRouter($pdo, $tightMw);
    $callTight = static function () use ($tightRouter, $coreKey, $fixedNow): GatewayHttpResponse {
        $cid = '11111111-2222-4333-8444-555555555555';
        $headers = ServiceRequestSigner::headers($coreKey, 'GET', '/api/v1/notifications?user_id=950001', '', $cid, '', '', $fixedNow);
        return $tightRouter->handle(new GatewayHttpRequest('GET', '/api/v1/notifications?user_id=950001', $headers, '', ['user_id' => '950001']));
    };
    gwCheck($callTight()->status === 200 && $callTight()->status === 200 && $callTight()->status === 429, 'Rate Limit: 3rd request within minute returns 429 RATE_LIMIT_EXCEEDED');

    echo "PASS: {$checks} Phase 4B Strangler API Gateway (/api/v1 & /internal/v1) & S0-7 MariaDB 11.8.8 checks.\n";
} finally {
    foreach ($tmpFiles as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    pbDropTestDatabase($pdo, $targetDb);
}
