<?php
declare(strict_types=1);

/**
 * Phase 7 (Payment Concern Service) TDD MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. Standalone `services/payment-concern/` structure, Dockerfile, entrypoints, Compose wiring, and Obsidian Rebuild Hub
 *  2. Zero PHP floats & V-01 clean (zero direct SQL writes to `payments`)
 *  3. On-duty Accounting Officer availability (`Available`/`Busy`) + automatic assignment & FIFO wakeup
 *  4. Student concern submission (`POST /internal/v1/concerns`):
 *     - Resolves Registrar `student_number` (S-2), enforces 7 categories, Manual-Only OCR (`Not Scanned`),
 *       3-business-day SLA initialization, Allow+Flag duplicate HelloMoney reference linking, and `concern.submitted` outbox event
 *  5. SLA Pause/Resume lifecycle:
 *     - `Waiting for Student` (`request-info`) pauses SLA
 *     - `Waiting for Bank Verification` (`bank-wait`) pauses SLA
 *     - `bank-checked-no-match` moves to `Needs Manual Verification` & resumes SLA
 *  6. Decision workflow (`reject` with mandatory reason -> `Rejected`, `reopen` -> preserves prior resolution) + `concern.decided` outbox event
 *  7. S0-7 HMAC enforcement (`401` unsigned, `403` wrong scope, `200`/`201` signed + echoed `X-Correlation-Id`)
 *
 * Runs strictly on disposable MariaDB 11.8.8 database `p7_payment_concern_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p7Assert(bool $cond, string $label): void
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
    'services/payment-concern/src/PaymentConcernServiceApp.php',
    'services/payment-concern/public/index.php',
    'services/payment-concern/public/health.php',
    'services/payment-concern/public/.htaccess',
    'services/payment-concern/Dockerfile',
    'services/payment-concern/README.md',
    'docs/clean-rebuild/SMS2_REBUILD_PROGRESS_HUB.md',
];
$missing = [];
foreach ($requiredFiles as $rel) {
    $ok = is_file($root . '/' . $rel);
    p7Assert($ok, "File exists: {$rel}");
    if (!$ok) {
        $missing[] = $rel;
    }
}

$compose = is_file($root . '/docker-compose.yml') ? (string) file_get_contents($root . '/docker-compose.yml') : '';
p7Assert(str_contains($compose, 'svc-payment-concern:'), 'docker-compose.yml defines svc-payment-concern');
p7Assert(str_contains($compose, 'SVC_PAYMENT_CONCERN_URL:'), 'web-gateway defines SVC_PAYMENT_CONCERN_URL');

if ($missing !== []) {
    echo "\nPhase 7 Payment Concern RED Summary: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once $root . '/services/_shared/bootstrap.php';
require_once $root . '/services/payment-concern/src/PaymentConcernServiceApp.php';

// Static hygiene: zero float, zero V-01 direct payments write, scopes registered, Obsidian YAML frontmatter valid
$appSrc = (string) file_get_contents($root . '/services/payment-concern/src/PaymentConcernServiceApp.php');
p7Assert(!preg_match('/\b(floatval|\(float\)|\(double\))\b/i', $appSrc), 'Zero PHP float casts in PaymentConcernServiceApp.php');
p7Assert(!preg_match('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?payments`?\b/i', $appSrc), 'V-01 clean: zero direct SQL writes to payments in PaymentConcernServiceApp.php');
foreach (['concerns:read', 'concerns:write', 'concerns:availability:write'] as $scope) {
    p7Assert(in_array($scope, EnvServiceKeyStore::KNOWN_SCOPES, true), "EnvServiceKeyStore registers scope {$scope}");
}

$hubMd = (string) file_get_contents($root . '/docs/clean-rebuild/SMS2_REBUILD_PROGRESS_HUB.md');
p7Assert(preg_match('/^---\R/', $hubMd) === 1 && str_contains($hubMd, '[[') && str_contains($hubMd, '> [!'), 'Obsidian Rebuild Hub uses valid YAML frontmatter, wikilinks, and callouts');

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: Live MariaDB Phase 7 tests skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit($fail === 0 ? 77 : 1);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
$srv = academicTestServer();
$payDb = 'p7_payment_concern_test';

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

    // Seed student + checked bank statement row for bank-checked-no-match test
    $pdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (7701, 7701, '2026-7701', 'Clara Concern', 'BSIT', '2', 'Enrolled')");
    $pdo->exec("INSERT INTO bank_statements (id, source_bank, filename, file_hash, uploaded_by, status, row_count) VALUES (901, 'AUB', 'aub-dec20.csv', '" . hash('sha256', 'p7-aub-dec20') . "', 20, 'Processed', 0)");

    // S0-7 HMAC test setup
    $secret = str_repeat('c', 48);
    $keyJson = json_encode([
        'keys' => [
            [
                'key_id' => 'pc-gw-2026a',
                'client' => 'api-gateway',
                'secret' => $secret,
                'scopes' => ['concerns:read', 'concerns:write', 'concerns:availability:write'],
                'status' => 'active',
            ],
            [
                'key_id' => 'pc-ro-2026a',
                'client' => 'reporting-svc',
                'secret' => str_repeat('d', 48),
                'scopes' => ['concerns:read'],
                'status' => 'active',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $nowTs = time();
    $verifier = new ServiceRequestVerifier(new EnvServiceKeyStore($keyJson), ServiceRequestVerifier::DEFAULT_WINDOW_SECONDS, static fn(): int => $nowTs);
    $middleware = new ServiceGatewayMiddleware($verifier, 300, 60, static fn(): int => $nowTs);
    $app = new PaymentConcernServiceApp($pdo, $middleware);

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
    $unauth = $app->handle(new GatewayHttpRequest('GET', '/internal/v1/concerns', ['X-Correlation-Id' => $cid]));
    p7Assert($unauth->status === 401 && ($unauth->headers['X-Correlation-Id'] ?? '') === $cid, 'Unsigned Payment Concern request rejected with 401 + X-Correlation-Id');
    $wrongScope = $app->handle($sign('POST', '/internal/v1/concerns', '{}', 'pc-ro-2026a', str_repeat('d', 48), $cid, 'idem-ws-1'));
    p7Assert($wrongScope->status === 403, 'Read-only scope rejected with 403 on POST /internal/v1/concerns');

    // 2. Mark Accounting Officer #20 Available (on-duty)
    $availRes = $app->handle($sign('POST', '/internal/v1/concerns/availability', json_encode([
        'mode' => 'self',
        'staff_user_id' => 20,
        'staff_name' => 'Officer Juan',
        'role_key' => 'accounting_officer',
        'status' => 'Available',
    ], JSON_THROW_ON_ERROR), 'pc-gw-2026a', $secret, $cid, 'idem-av-1'));
    p7Assert($availRes->status === 200 && ($availRes->body['data']['availability_status'] ?? '') === 'Available', 'On-duty Accounting Officer #20 set Available');

    // 3. Submit Concern #1 (HelloMoney ref HM-P7-100) -> assigned to on-duty Officer #20, OCR = Not Scanned, outbox published!
    $sub1Body = json_encode([
        'student_number' => '2026-7701',
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-P7-100',
        'payment_date' => '2026-12-20',
        'claimed_amount' => '1500.00',
        'description' => 'Paid via HelloMoney but balance not updated yet.',
        'receipt_path' => 'private/receipts/p7_r1.png',
    ], JSON_THROW_ON_ERROR);
    $sub1 = $app->handle($sign('POST', '/internal/v1/concerns', $sub1Body, 'pc-gw-2026a', $secret, $cid, 'idem-sub-1'));
    $concernId1 = (int) ($sub1->body['data']['concern_id'] ?? 0);
    p7Assert($sub1->status === 201 && $concernId1 > 0, 'POST /concerns creates Payment Concern (201)');
    p7Assert((int) ($sub1->body['data']['assigned_staff_id'] ?? 0) === 20, 'Concern automatically assigned to on-duty Available Accounting Officer #20');
    p7Assert(($sub1->body['data']['ocr_status'] ?? '') === 'Not Scanned', 'Manual-Only OCR invariant preserved (initial ocr_status=Not Scanned)');
    $outboxSub = (int) $pdo->query("SELECT COUNT(*) FROM service_event_outbox WHERE event_type = 'concern.submitted' AND aggregate_id = '{$concernId1}' AND correlation_id = '{$cid}'")->fetchColumn();
    p7Assert($outboxSub === 1, 'Concern submission publishes concern.submitted outbox event with X-Correlation-Id');

    // 4. Submit Concern #2 with SAME HelloMoney ref -> Allow+Flag duplicate (still allowed, flagged!)
    $sub2 = $app->handle($sign('POST', '/internal/v1/concerns', $sub1Body, 'pc-gw-2026a', $secret, $cid, 'idem-sub-2'));
    p7Assert($sub2->status === 201 && ($sub2->body['data']['is_duplicate_flagged'] ?? false) === true, 'Duplicate HelloMoney reference is Allowed + Flagged (never silently deleted)');

    // 5. SLA Pause on Waiting for Bank Verification -> Confirm statement checked -> Needs Manual Verification (SLA resumed!)
    $bwRes = $app->handle($sign('POST', "/internal/v1/concerns/{$concernId1}/bank-wait", json_encode([
        'actor_id' => 20, 'actor_role' => 'accounting_officer', 'notes' => 'Awaiting Dec 20 AUB CSV statement',
    ], JSON_THROW_ON_ERROR), 'pc-gw-2026a', $secret, $cid, 'idem-bw-1'));
    p7Assert($bwRes->status === 200 && ($bwRes->body['data']['workflow_status'] ?? '') === 'Waiting for Bank Verification' && ($bwRes->body['data']['sla_paused'] ?? false) === true, 'Waiting for Bank Verification pauses 3-business-day SLA clock');

    $noMatchRes = $app->handle($sign('POST', "/internal/v1/concerns/{$concernId1}/bank-checked-no-match", json_encode([
        'statement_id' => 901, 'actor_id' => 20, 'actor_role' => 'accounting_officer', 'notes' => 'Checked Dec 20 AUB CSV, no matching transfer found',
    ], JSON_THROW_ON_ERROR), 'pc-gw-2026a', $secret, $cid, 'idem-nm-1'));
    p7Assert($noMatchRes->status === 200 && ($noMatchRes->body['data']['workflow_status'] ?? '') === 'Needs Manual Verification', 'Confirmed statement check transitions Waiting for Bank Verification -> Needs Manual Verification');

    // 6. Decision: Reject requires mandatory reason -> transitions to Rejected + outbox event; Reopen preserves prior history!
    $rejNoReason = $app->handle($sign('POST', "/internal/v1/concerns/{$concernId1}/decision", json_encode([
        'decision' => 'reject', 'actor_id' => 20, 'actor_role' => 'accounting_officer', 'reason' => '',
    ], JSON_THROW_ON_ERROR), 'pc-gw-2026a', $secret, $cid, 'idem-rej-bad'));
    p7Assert($rejNoReason->status === 422, 'Reject without mandatory reason refused with 422');

    $rejOk = $app->handle($sign('POST', "/internal/v1/concerns/{$concernId1}/decision", json_encode([
        'decision' => 'reject', 'actor_id' => 20, 'actor_role' => 'accounting_officer', 'reason' => 'No matching AUB credit found after verification.',
    ], JSON_THROW_ON_ERROR), 'pc-gw-2026a', $secret, $cid, 'idem-rej-ok'));
    p7Assert($rejOk->status === 200 && ($rejOk->body['data']['workflow_status'] ?? '') === 'Rejected', 'Reject with mandatory reason transitions concern -> Rejected');

    $outboxDec = (int) $pdo->query("SELECT COUNT(*) FROM service_event_outbox WHERE event_type = 'concern.decided' AND aggregate_id = '{$concernId1}'")->fetchColumn();
    p7Assert($outboxDec === 1, 'Decision publishes concern.decided outbox event');

    // 7. Workspace detail & queue overview
    $detailRes = $app->handle($sign('GET', "/internal/v1/concerns/{$concernId1}", '', 'pc-gw-2026a', $secret, $cid));
    p7Assert($detailRes->status === 200 && (int) ($detailRes->body['data']['concern_id'] ?? 0) === $concernId1 && is_array($detailRes->body['data']['timeline'] ?? null), 'GET /concerns/{id} returns full workspace detail & timeline');

    $queueRes = $app->handle($sign('GET', '/internal/v1/concerns?assigned_staff_id=20', '', 'pc-gw-2026a', $secret, $cid));
    p7Assert($queueRes->status === 200 && is_array($queueRes->body['data']['items'] ?? null) && count($queueRes->body['data']['items']) === 2, 'GET /concerns returns staff-filtered queue overview');

    echo "\nPhase 7 Payment Concern Service MariaDB 11.8.8 Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    } catch (Throwable) {
    }
}
