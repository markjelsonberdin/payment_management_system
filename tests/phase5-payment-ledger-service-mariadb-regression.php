<?php
declare(strict_types=1);

/**
 * Phase 5 (Payment Service — ADR-001 Service #6: Payment & Ledger) TDD MariaDB 11.8.8 Suite:
 *
 * Verifies:
 *  1. Standalone `services/payment-ledger/` package structure, Dockerfile, entrypoints, and docker-compose wiring
 *  2. Zero PHP float arithmetic AND strict V-01 compliance (zero direct SQL writes to `payments` — all writes delegate to InProcessPaymentLedger)
 *  3. Online gateway flow: createPendingAttempt -> postPayment (live, exact allocation + outbox `payment.posted` with X-Correlation-Id)
 *     -> idempotent replay (`replayed=true`) -> tampered replay (`409 IDEMPOTENCY_CONFLICT`)
 *  4. Walk-in Cashier flow: postPayment (`CASHIER`, OR number key, exact centavo change calculation, allocation breakdown, outbox event)
 *  5. Pending-only status transitions: `MARK_CANCELLED` cancels Pending attempt, never mutates Verified payment (`changed=0`)
 *  6. Authoritative digital receipt (`GET /internal/v1/ledger/payments/{id}/receipt`) & student payment history (`S-2`)
 *  7. Separate non-expiring Student Credit Ledger (`G-3`: `POST /credits/deposit` + idempotent replay + `GET /students/{ref}/credits`)
 *  8. S0-7 HMAC enforcement (`401` unsigned, `403` wrong scope, `200`/`201` signed + echoed `X-Correlation-Id`)
 *
 * Runs strictly on disposable MariaDB 11.8.8 database `p5_payment_ledger_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p5Assert(bool $cond, string $label): void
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
    'services/payment-ledger/src/PaymentLedgerService.php',
    'services/payment-ledger/src/PaymentLedgerServiceApp.php',
    'services/payment-ledger/public/index.php',
    'services/payment-ledger/public/health.php',
    'services/payment-ledger/public/.htaccess',
    'services/payment-ledger/Dockerfile',
    'services/payment-ledger/README.md',
];
$missing = [];
foreach ($requiredFiles as $rel) {
    $ok = is_file($root . '/' . $rel);
    p5Assert($ok, "File exists: {$rel}");
    if (!$ok) {
        $missing[] = $rel;
    }
}

$compose = is_file($root . '/docker-compose.yml') ? (string) file_get_contents($root . '/docker-compose.yml') : '';
p5Assert(str_contains($compose, 'svc-payment-ledger:'), 'docker-compose.yml defines svc-payment-ledger');
p5Assert(str_contains($compose, 'SVC_PAYMENT_LEDGER_URL:'), 'web-gateway defines SVC_PAYMENT_LEDGER_URL');

if ($missing !== []) {
    echo "\nPhase 5 Payment Service RED Summary: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once $root . '/services/_shared/bootstrap.php';
require_once $root . '/services/payment-ledger/src/PaymentLedgerService.php';
require_once $root . '/services/payment-ledger/src/PaymentLedgerServiceApp.php';

// Static hygiene: zero float casts and zero direct SQL writes to `payments` (V-01!)
foreach (['PaymentLedgerService.php', 'PaymentLedgerServiceApp.php'] as $f) {
    $src = (string) file_get_contents($root . '/services/payment-ledger/src/' . $f);
    p5Assert(!preg_match('/\b(floatval|\(float\)|\(double\))\b/i', $src), "Zero PHP float casts in {$f}");
    p5Assert(!preg_match('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?payments`?\b/i', $src), "V-01 clean: zero direct SQL writes to payments in {$f}");
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: Live MariaDB Phase 5 tests skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit($fail === 0 ? 77 : 1);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
$srv = academicTestServer();
$payDb = 'p5_payment_ledger_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $schemaPath = $root . '/modules/payment/database/staging_payment_schema.sql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        $srv['port'],
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($payDb),
        $schemaPath
    );
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('Failed to import staging_payment_schema.sql: ' . implode("\n", array_slice($out, 0, 10)));
    }

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec("SET time_zone = '+08:00'");

    // Seed Student + Billing + 2 Eligible Billing Items (Misc/Enrollment 1500.00 + Lab 500.00 = 2000.00)
    $pdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (5001, 5001, '2026-5001', 'Pedro Payment', 'BSIT', '2', 'Enrolled')");
    $pdo->exec("INSERT INTO fee_categories (category_id, category_name, priority_order) VALUES (2, 'Miscellaneous', 1), (3, 'Laboratory', 2)");
    $pdo->exec("INSERT INTO fees (fee_id, category_id, fee_name, default_amount) VALUES (51, 2, 'Miscellaneous Fee', '1500.00'), (52, 3, 'Lab Fee', '500.00')");
    $pdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (5101, 5001, 'Assessment', '2026-2027', '1st', '2000.00', '0.00', '2000.00', 'Unpaid')");
    $pdo->exec(
        "INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES
            (5201, 5101, 51, 'Miscellaneous Fee', 'Enrollment', '1500.00', '0.00', '1500.00', 'Unpaid'),
            (5202, 5101, 52, 'Lab Fee', 'Assessment', '500.00', '0.00', '500.00', 'Unpaid')"
    );

    // S0-7 HMAC setup
    $secret = str_repeat('p', 48);
    $keyJson = json_encode([
        'keys' => [
            [
                'key_id' => 'pl-gw-2026a',
                'client' => 'api-gateway',
                'secret' => $secret,
                'scopes' => ['ledger:payments:write', 'ledger:pending-status:write', 'ledger:posted-payments:read', 'payments:read'],
                'status' => 'active',
            ],
            [
                'key_id' => 'pl-read-2026a',
                'client' => 'reporting-svc',
                'secret' => str_repeat('q', 48),
                'scopes' => ['payments:read'],
                'status' => 'active',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $nowTs = 1797860000;
    $verifier = new ServiceRequestVerifier(new EnvServiceKeyStore($keyJson), ServiceRequestVerifier::DEFAULT_WINDOW_SECONDS, static fn(): int => $nowTs);
    $middleware = new ServiceGatewayMiddleware($verifier, 300, 60, static fn(): int => $nowTs);
    $app = new PaymentLedgerServiceApp($pdo, $middleware);

    $sign = static function (string $method, string $path, string $body, string $keyId, string $sec, string $cid, ?string $idem = null) use ($nowTs): GatewayHttpRequest {
        $headers = [
            'X-Client-Id' => $keyId,
            'X-Timestamp' => (string) $nowTs,
            'X-Correlation-Id' => $cid,
        ];
        if ($idem !== null) {
            $headers['Idempotency-Key'] = $idem;
        }
        $canon = ServiceRequestSigner::canonical($method, $path, (string) $nowTs, $body, $idem ?? '', '');
        $headers['X-Signature'] = 'v1=' . hash_hmac('sha256', $canon, $sec);
        return new GatewayHttpRequest($method, $path, $headers, $body);
    };

    $cid = ServiceCorrelation::generateUuidV4();

    // 1. Unsigned -> 401; Wrong scope -> 403
    $unauth = $app->handle(new GatewayHttpRequest('GET', '/internal/v1/ledger/students/2026-5001/payments', ['X-Correlation-Id' => $cid]));
    p5Assert($unauth->status === 401 && ($unauth->headers['X-Correlation-Id'] ?? '') === $cid, 'Unsigned Payment Ledger request rejected with 401 + X-Correlation-Id');

    $wrongScope = $app->handle($sign('POST', '/internal/v1/ledger/payments', '{}', 'pl-read-2026a', str_repeat('q', 48), $cid, 'idem-ws-1'));
    p5Assert($wrongScope->status === 403, 'Read-only scope rejected with 403 on POST /ledger/payments');

    // 2. Online Gateway Flow: create Pending QRPh attempt -> post live -> replay -> conflict
    $pendingBody = json_encode([
        'student_id' => 5001,
        'billing_id' => 5101,
        'allocation_context' => 'SPECIFIC_ITEM',
        'billing_item_id' => 5201,
        'amount' => '1000.00',
        'processing_fee' => '0.00',
        'checkout_total' => '1000.00',
        'payment_channel' => 'QRPh',
        'reference_number' => 'PM-P5-LIVE-1001',
        'environment' => 'live',
        'qr_expiry_minutes' => 30,
    ], JSON_THROW_ON_ERROR);
    $pRes = $app->handle($sign('POST', '/internal/v1/ledger/pending-attempts', $pendingBody, 'pl-gw-2026a', $secret, $cid, 'idem-pa-1'));
    $gwPaymentId = (int) ($pRes->body['data']['payment_id'] ?? 0);
    p5Assert($pRes->status === 201 && $gwPaymentId > 0, 'POST /pending-attempts creates Pending QRPh attempt via InProcessPaymentLedger');

    // Attach authoritative PayMongo QR PaymentIntent ID before live settlement (assertEligibleSource provenance guard!)
    $attachRes = $app->handle($sign('POST', '/internal/v1/ledger/pending-status', json_encode([
        'change' => 'ATTACH_QR_INTENT',
        'payment_id' => $gwPaymentId,
        'provider_reference' => 'pi_live_p5_1001',
        'secondary_reference' => 'pm_qrph_p5_1001',
    ], JSON_THROW_ON_ERROR), 'pl-gw-2026a', $secret, $cid, 'idem-attach-1'));
    p5Assert($attachRes->status === 200 && ($attachRes->body['data']['changed'] ?? 0) === 1, 'ATTACH_QR_INTENT binds PayMongo payment_intent_id to Pending QRPh attempt');

    $postGwBody = json_encode([
        'source' => 'GATEWAY',
        'idempotency_key' => 'PM-P5-LIVE-1001',
        'student_id' => 5001,
        'billing_id' => 5101,
        'amount' => '1000.00',
        'provider_total_centavos' => 100000,
    ], JSON_THROW_ON_ERROR);
    $gwPost1 = $app->handle($sign('POST', '/internal/v1/ledger/payments', $postGwBody, 'pl-gw-2026a', $secret, $cid, 'idem-post-gw-1'));
    p5Assert($gwPost1->status === 200 && ($gwPost1->body['data']['status'] ?? '') === 'Verified' && ($gwPost1->body['data']['replayed'] ?? true) === false, 'POST /payments (GATEWAY live) posts Verified payment and allocates');
    p5Assert(($gwPost1->body['data']['allocation_applied'] ?? false) === true && count($gwPost1->body['data']['allocations'] ?? []) === 1, 'Gateway posting allocates 1000.00 cleanly across payment_allocations');

    $outboxGw = (int) $pdo->query("SELECT COUNT(*) FROM service_event_outbox WHERE event_type = 'payment.posted' AND aggregate_id = '{$gwPaymentId}' AND correlation_id = '{$cid}'")->fetchColumn();
    p5Assert($outboxGw === 1, 'Gateway posting publishes payment.posted outbox event with matching X-Correlation-Id');

    // Idempotent replay
    $gwReplay = $app->handle($sign('POST', '/internal/v1/ledger/payments', $postGwBody, 'pl-gw-2026a', $secret, $cid, 'idem-post-gw-2'));
    p5Assert($gwReplay->status === 200 && ($gwReplay->body['data']['replayed'] ?? false) === true, 'Identical gateway replay returns replayed=true without duplicate allocation');

    // Conflicting replay (different amount on same key) -> 409 IDEMPOTENCY_CONFLICT
    $badReplayBody = json_encode([
        'source' => 'GATEWAY',
        'idempotency_key' => 'PM-P5-LIVE-1001',
        'student_id' => 5001,
        'billing_id' => 5101,
        'amount' => '999.00',
        'provider_total_centavos' => 99900,
    ], JSON_THROW_ON_ERROR);
    $gwConflict = $app->handle($sign('POST', '/internal/v1/ledger/payments', $badReplayBody, 'pl-gw-2026a', $secret, $cid, 'idem-post-gw-3'));
    p5Assert($gwConflict->status === 409 && ($gwConflict->body['error'] ?? '') === 'IDEMPOTENCY_CONFLICT', 'Tampered replay rejected with 409 IDEMPOTENCY_CONFLICT');

    // 3. Cashier Walk-In Flow (exact centavo change 600.00 - 500.00 = 100.00, SPECIFIC_ITEMS [5202])
    $cashBody = json_encode([
        'source' => 'CASHIER',
        'idempotency_key' => 'OR-2026-000501',
        'student_id' => 5001,
        'billing_id' => 5101,
        'amount' => '500.00',
        'actor_user_id' => 40,
        'cash_received' => '600.00',
        'selection' => ['type' => 'SPECIFIC_ITEMS', 'billing_item_ids' => [5202]],
        'remarks' => 'Walk-in lab fee payment',
    ], JSON_THROW_ON_ERROR);
    $cashRes = $app->handle($sign('POST', '/internal/v1/ledger/payments', $cashBody, 'pl-gw-2026a', $secret, $cid, 'idem-cash-1'));
    $cashPaymentId = (int) ($cashRes->body['data']['payment_id'] ?? 0);
    p5Assert($cashRes->status === 200 && $cashPaymentId > 0 && ($cashRes->body['data']['change_amount'] ?? '') === '100.00', 'POST /payments (CASHIER) posts Verified walk-in with exact change 100.00');

    // 4. Pending-only status transitions: create 2nd pending attempt -> cancel it; attempt cancel on Verified -> changed=0!
    $p2Body = json_encode([
        'student_id' => 5001, 'billing_id' => 5101, 'allocation_context' => 'SPECIFIC_ITEM', 'billing_item_id' => 5201,
        'amount' => '500.00', 'processing_fee' => '0.00', 'checkout_total' => '500.00', 'payment_channel' => 'QRPh',
        'reference_number' => 'PM-P5-CANCEL-1002', 'environment' => 'live',
    ], JSON_THROW_ON_ERROR);
    $p2Id = (int) ($app->handle($sign('POST', '/internal/v1/ledger/pending-attempts', $p2Body, 'pl-gw-2026a', $secret, $cid, 'idem-pa-2'))->body['data']['payment_id'] ?? 0);
    $cancelRes = $app->handle($sign('POST', '/internal/v1/ledger/pending-status', json_encode(['change' => 'MARK_CANCELLED', 'payment_id' => $p2Id]), 'pl-gw-2026a', $secret, $cid, 'idem-ps-1'));
    $cancelVerifiedRes = $app->handle($sign('POST', '/internal/v1/ledger/pending-status', json_encode(['change' => 'MARK_CANCELLED', 'payment_id' => $gwPaymentId]), 'pl-gw-2026a', $secret, $cid, 'idem-ps-2'));
    p5Assert($cancelRes->status === 200 && ($cancelRes->body['data']['changed'] ?? 0) === 1, 'MARK_CANCELLED cancels Pending payment attempt');
    p5Assert($cancelVerifiedRes->status === 200 && ($cancelVerifiedRes->body['data']['changed'] ?? -1) === 0, 'MARK_CANCELLED never mutates already-Verified payment (changed=0)');

    // 5. Digital Receipt & Student Payment History
    $rcptRes = $app->handle($sign('GET', "/internal/v1/ledger/payments/{$cashPaymentId}/receipt", '', 'pl-gw-2026a', $secret, $cid));
    p5Assert($rcptRes->status === 200 && ($rcptRes->body['data']['payment']['reference_number'] ?? '') === 'OR-2026-000501' && count($rcptRes->body['data']['allocations'] ?? []) === 1, 'GET /payments/{id}/receipt returns authoritative digital receipt & allocation breakdown');

    $histRes = $app->handle($sign('GET', '/internal/v1/ledger/students/2026-5001/payments', '', 'pl-gw-2026a', $secret, $cid));
    p5Assert($histRes->status === 200 && ($histRes->body['data']['verified_total_centavos'] ?? 0) === 150000, 'GET /students/{ref}/payments returns exact verified_total_centavos=150000 (1000+500)');

    // 6. Separate Non-Expiring Student Credit Ledger (G-3)
    $credBody = json_encode([
        'student_id' => 5001,
        'amount' => '75.50',
        'source_type' => 'OVERPAYMENT',
        'reference_number' => 'CR-P5-001',
        'reason' => 'Verified excess payment held as non-expiring student credit',
        'actor_user_id' => 40,
        'idempotency_key' => 'credit-dep-p5-1',
    ], JSON_THROW_ON_ERROR);
    $cd1 = $app->handle($sign('POST', '/internal/v1/ledger/credits/deposit', $credBody, 'pl-gw-2026a', $secret, $cid, 'idem-cd-1'));
    $cd2 = $app->handle($sign('POST', '/internal/v1/ledger/credits/deposit', $credBody, 'pl-gw-2026a', $secret, $cid, 'idem-cd-2'));
    p5Assert($cd1->status === 201 && ($cd1->body['data']['replayed'] ?? true) === false, 'POST /credits/deposit records immutable CREDIT_DEPOSIT');
    p5Assert($cd2->status === 200 && ($cd2->body['data']['replayed'] ?? false) === true, 'Duplicate POST /credits/deposit replays idempotently');

    $credList = $app->handle($sign('GET', '/internal/v1/ledger/students/2026-5001/credits', '', 'pl-gw-2026a', $secret, $cid));
    p5Assert($credList->status === 200 && ($credList->body['data']['credit_balance_centavos'] ?? 0) === 7550, 'GET /students/{ref}/credits returns exact separate credit balance 7550 centavos (PHP 75.50)');

    echo "\nPhase 5 Payment Service MariaDB 11.8.8 Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    } catch (Throwable) {
    }
}
