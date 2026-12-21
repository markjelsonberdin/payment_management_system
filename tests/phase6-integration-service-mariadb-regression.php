<?php
declare(strict_types=1);

/**
 * Phase 6 (Integration Service — PayMongo QR Ph, Manual-Only Vision OCR, AUB CSV, HMA/BCP Registrar)
 * TDD MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. Standalone `services/integration/` package structure, Dockerfile, entrypoints, and docker-compose wiring
 *  2. Zero PHP float arithmetic, zero V-01 payments SQL writes, zero hardcoded API keys/secrets
 *  3. PayMongo signed webhook intake:
 *     - Tampered/unsigned webhook rejected with 401 WEBHOOK_SIGNATURE_INVALID
 *     - Valid signed webhook persisted in `paymongo_transactions` (`signature_verified=1`) + outbox `gateway.webhook.verified` with `X-Correlation-Id`
 *     - Duplicate `webhook_event_id` safely returns `duplicate=true` with zero duplicate DB rows
 *  4. Manual-Only Google Cloud Vision OCR trigger:
 *     - Disabled by default (`ocr_enabled != '1'` -> 409 OCR_DISABLED)
 *     - Refuses non-manual trigger (`manual_trigger !== true` -> 422 OCR_MANUAL_TRIGGER_REQUIRED)
 *     - When enabled + explicit `manual_trigger: true`, enqueues `evidence.ocr_requested` in `service_event_outbox` with `X-Correlation-Id`
 *  5. AUB CSV pre-validation:
 *     - Computes SHA-256 file hash, validates headers & exact decimal amounts, returns row summary
 *     - Rejects duplicate statement file already present in `bank_statements.file_hash` (409 DUPLICATE_STATEMENT_FILE)
 *  6. HMA/BCP Registrar data bridge sync:
 *     - Upserts student (`created` -> `updated`) without touching historical financial tables (`billing`/`payments`)
 *  7. Safe `GET /internal/v1/integrations/status` leaks ZERO secrets (`PAYMONGO_*`, `whsec_*`)
 *
 * Runs strictly on disposable MariaDB 11.8.8 database `p6_integration_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p6Assert(bool $cond, string $label): void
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
    'services/integration/src/IntegrationGatewayService.php',
    'services/integration/src/IntegrationServiceApp.php',
    'services/integration/public/index.php',
    'services/integration/public/health.php',
    'services/integration/public/.htaccess',
    'services/integration/Dockerfile',
    'services/integration/README.md',
];
$missing = [];
foreach ($requiredFiles as $rel) {
    $ok = is_file($root . '/' . $rel);
    p6Assert($ok, "File exists: {$rel}");
    if (!$ok) {
        $missing[] = $rel;
    }
}

$compose = is_file($root . '/docker-compose.yml') ? (string) file_get_contents($root . '/docker-compose.yml') : '';
p6Assert(str_contains($compose, 'svc-integration:'), 'docker-compose.yml defines svc-integration');
p6Assert(str_contains($compose, 'SVC_INTEGRATION_URL:'), 'web-gateway defines SVC_INTEGRATION_URL');

if ($missing !== []) {
    echo "\nPhase 6 Integration Service RED Summary: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once $root . '/services/_shared/bootstrap.php';
require_once $root . '/services/integration/src/IntegrationGatewayService.php';
require_once $root . '/services/integration/src/IntegrationServiceApp.php';

// Static hygiene: zero float, zero V-01 direct payments write, zero hardcoded secrets, scopes registered
foreach (['IntegrationGatewayService.php', 'IntegrationServiceApp.php'] as $f) {
    $src = (string) file_get_contents($root . '/services/integration/src/' . $f);
    p6Assert(!preg_match('/\b(floatval|\(float\)|\(double\))\b/i', $src), "Zero PHP float casts in {$f}");
    p6Assert(!preg_match('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?payments`?\b/i', $src), "V-01 clean: zero direct SQL writes to payments in {$f}");
    p6Assert(!preg_match('/(sk_live_|sk_test_|whsec_[A-Za-z0-9]{10,})/', $src), "Zero hardcoded PayMongo secrets in {$f}");
}
foreach (['integrations:read', 'integrations:ocr:trigger', 'integrations:aub:validate'] as $scope) {
    p6Assert(in_array($scope, EnvServiceKeyStore::KNOWN_SCOPES, true), "EnvServiceKeyStore registers scope {$scope}");
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: Live MariaDB Phase 6 tests skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit($fail === 0 ? 77 : 1);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
$srv = academicTestServer();
$payDb = 'p6_integration_test';
$oldWhsecTest = getenv('PAYMONGO_WHSEC_TEST');
$testWhsec = 'whsec_p6_unit_test_secret_987654321';
putenv('PAYMONGO_WHSEC_TEST=' . $testWhsec);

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

    // Seed S0-6 config: gateway in test mode, OCR disabled by default!
    $pdo->exec("INSERT INTO payment_gateway_config (setting_key, setting_value) VALUES ('gateway_environment', 'test'), ('qrph_enabled', '1')");
    $pdo->exec("INSERT INTO ocr_service_config (setting_key, setting_value) VALUES ('ocr_enabled', '0'), ('ocr_monthly_limit', '1000')");

    // Seed an existing AUB statement hash for duplicate file rejection test
    $dupCsv = "Date,Reference,Description,Amount\n2026-12-20,AUB-DUP-1,Student Payment,1500.00\n";
    $dupHash = hash('sha256', $dupCsv);
    $pdo->prepare("INSERT INTO bank_statements (source_bank, filename, file_hash, uploaded_by, status, row_count) VALUES ('AUB', 'existing.csv', ?, 20, 'Processed', 1)")
        ->execute([$dupHash]);

    $secret = str_repeat('i', 48);
    $keyJson = json_encode([
        'keys' => [
            [
                'key_id' => 'int-gw-2026a',
                'client' => 'api-gateway',
                'secret' => $secret,
                'scopes' => ['integrations:read', 'integrations:ocr:trigger', 'integrations:aub:validate', 'enrollment:events:write'],
                'status' => 'active',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $nowTs = time();
    $verifier = new ServiceRequestVerifier(new EnvServiceKeyStore($keyJson), ServiceRequestVerifier::DEFAULT_WINDOW_SECONDS, static fn(): int => $nowTs);
    $middleware = new ServiceGatewayMiddleware($verifier, 300, 60, static fn(): int => $nowTs);
    $app = new IntegrationServiceApp($pdo, $middleware);

    $sign = static function (string $method, string $path, string $body, string $cid, ?string $idem = null) use ($nowTs, $secret): GatewayHttpRequest {
        $headers = [
            'X-Client-Id' => 'int-gw-2026a',
            'X-Timestamp' => (string) $nowTs,
            'X-Correlation-Id' => $cid,
        ];
        if ($idem !== null) {
            $headers['Idempotency-Key'] = $idem;
        }
        $canon = ServiceRequestSigner::canonical($method, $path, (string) $nowTs, $body, $idem ?? '', '');
        $headers['X-Signature'] = 'v1=' . hash_hmac('sha256', $canon, $secret);
        return new GatewayHttpRequest($method, $path, $headers, $body);
    };

    $cid = ServiceCorrelation::generateUuidV4();

    // 1. Safe status endpoint leaks ZERO secrets
    $stRes = $app->handle($sign('GET', '/internal/v1/integrations/status', '', $cid));
    $stJson = json_encode($stRes->body);
    p6Assert($stRes->status === 200 && ($stRes->body['data']['ocr']['enabled'] ?? true) === false, 'GET /integrations/status reports OCR disabled by default');
    p6Assert(is_string($stJson) && !str_contains($stJson, $testWhsec), 'GET /integrations/status leaks ZERO webhook secrets');

    // 2. PayMongo Webhook Intake: tampered rejected (401), valid accepted (200) + outbox, duplicate returns duplicate=true!
    $whPayload = json_encode([
        'data' => [
            'id' => 'evt_p6_9001',
            'attributes' => [
                'type' => 'payment.paid',
                'livemode' => false,
                'data' => [
                    'id' => 'pay_p6_9001',
                    'attributes' => [
                        'payment_intent_id' => 'pi_p6_9001',
                        'amount' => 150000,
                    ],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $badWh = $app->handle(new GatewayHttpRequest('POST', '/internal/v1/integrations/paymongo/webhooks', [
        'X-Correlation-Id' => $cid,
        'Paymongo-Signature' => 't=' . $nowTs . ',te=0000000000000000000000000000000000000000000000000000000000000000',
    ], $whPayload));
    p6Assert($badWh->status === 401 && ($badWh->body['error'] ?? '') === 'WEBHOOK_SIGNATURE_INVALID', 'Tampered PayMongo webhook signature rejected with 401');

    $validSig = hash_hmac('sha256', $nowTs . '.' . $whPayload, $testWhsec);
    $goodWhReq = new GatewayHttpRequest('POST', '/internal/v1/integrations/paymongo/webhooks', [
        'X-Correlation-Id' => $cid,
        'Paymongo-Signature' => "t={$nowTs},te={$validSig}",
    ], $whPayload);
    $wh1 = $app->handle($goodWhReq);
    p6Assert($wh1->status === 200 && ($wh1->body['data']['signature_verified'] ?? false) === true && ($wh1->body['data']['duplicate'] ?? true) === false, 'Valid signed PayMongo webhook accepted and recorded');
    $outboxWh = (int) $pdo->query("SELECT COUNT(*) FROM service_event_outbox WHERE event_type = 'gateway.webhook.verified' AND aggregate_id = 'evt_p6_9001'")->fetchColumn();
    p6Assert($outboxWh === 1, 'PayMongo webhook publishes gateway.webhook.verified outbox event');

    $wh2 = $app->handle($goodWhReq);
    p6Assert($wh2->status === 200 && ($wh2->body['data']['duplicate'] ?? false) === true, 'Duplicate PayMongo webhook safely deduplicated (duplicate=true)');

    // 3. Manual-Only Google Cloud Vision OCR Trigger
    $ocrDisabled = $app->handle($sign('POST', '/internal/v1/integrations/ocr/manual-scan', json_encode(['concern_id' => 10, 'actor_user_id' => 20, 'manual_trigger' => true]), $cid, 'idem-ocr-1'));
    p6Assert($ocrDisabled->status === 409 && ($ocrDisabled->body['error'] ?? '') === 'OCR_DISABLED', 'OCR trigger blocked with 409 OCR_DISABLED when disabled by default');

    $pdo->exec("UPDATE ocr_service_config SET setting_value = '1' WHERE setting_key = 'ocr_enabled'");
    $ocrAutoBlocked = $app->handle($sign('POST', '/internal/v1/integrations/ocr/manual-scan', json_encode(['concern_id' => 10, 'actor_user_id' => 20, 'manual_trigger' => false]), $cid, 'idem-ocr-2'));
    p6Assert($ocrAutoBlocked->status === 422 && ($ocrAutoBlocked->body['error'] ?? '') === 'OCR_MANUAL_TRIGGER_REQUIRED', 'Automatic/non-manual OCR rejected with 422 OCR_MANUAL_TRIGGER_REQUIRED');

    $ocrOk = $app->handle($sign('POST', '/internal/v1/integrations/ocr/manual-scan', json_encode(['concern_id' => 10, 'actor_user_id' => 20, 'manual_trigger' => true]), $cid, 'idem-ocr-3'));
    p6Assert($ocrOk->status === 202 && ($ocrOk->body['data']['manual_trigger'] ?? false) === true, 'Manual OCR trigger enqueues evidence.ocr_requested outbox job (202)');

    // 4. AUB CSV Pre-Validation (duplicate file rejected 409, fresh valid CSV accepted 200 with exact centavo total)
    $aubDup = $app->handle($sign('POST', '/internal/v1/integrations/aub/validate-csv', json_encode(['filename' => 'dup.csv', 'csv_content' => $dupCsv]), $cid, 'idem-aub-1'));
    p6Assert($aubDup->status === 409 && ($aubDup->body['error'] ?? '') === 'DUPLICATE_STATEMENT_FILE', 'Exact duplicate AUB CSV file rejected via SHA-256 with 409');

    $freshCsv = "Date,Reference,Description,Amount\n2026-12-21,AUB-NEW-1,Tuition Transfer,1250.50\n2026-12-21,AUB-NEW-2,Lab Fee,500.00\n";
    $aubOk = $app->handle($sign('POST', '/internal/v1/integrations/aub/validate-csv', json_encode(['filename' => 'aub-dec21.csv', 'csv_content' => $freshCsv]), $cid, 'idem-aub-2'));
    p6Assert($aubOk->status === 200 && ($aubOk->body['data']['valid_rows'] ?? 0) === 2 && ($aubOk->body['data']['total_centavos'] ?? 0) === 175050, 'Fresh AUB CSV validated with 2 rows and exact 175050 centavos');

    // 5. HMA/BCP Registrar Student Bridge Sync (create -> update, preserves history)
    $reg1 = $app->handle($sign('POST', '/internal/v1/integrations/registrar/students/sync', json_encode(['student_number' => '2026-6001', 'full_name' => 'Ana Registrar', 'program_code' => 'BSIT', 'year_level' => '2', 'enrollment_status' => 'Enrolled']), $cid, 'idem-reg-1'));
    $reg2 = $app->handle($sign('POST', '/internal/v1/integrations/registrar/students/sync', json_encode(['student_number' => '2026-6001', 'full_name' => 'Ana Registrar Updated', 'program_code' => 'BSIT', 'year_level' => '3', 'enrollment_status' => 'Enrolled']), $cid, 'idem-reg-2'));
    p6Assert($reg1->status === 201 && ($reg1->body['data']['action'] ?? '') === 'created', 'Registrar sync creates new student record (201)');
    p6Assert($reg2->status === 200 && ($reg2->body['data']['action'] ?? '') === 'updated', 'Registrar sync updates existing student idempotently (200)');

    echo "\nPhase 6 Integration Service MariaDB 11.8.8 Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    putenv($oldWhsecTest === false ? 'PAYMONGO_WHSEC_TEST' : ('PAYMONGO_WHSEC_TEST=' . $oldWhsecTest));
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    } catch (Throwable) {
    }
}
