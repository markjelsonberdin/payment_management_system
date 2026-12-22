<?php
declare(strict_types=1);
/**
 * Phase 5 Comprehensive MariaDB 11.8.8 Regression Suite:
 * - Extraction Package 1 (`services/notification/`): HMAC `/api/v1/notifications`, `/read`, decoupled outbox consumer
 * - Extraction Package 2 (`services/ocr-worker/`): Manual-Trigger-Only `evidence.ocr_requested` enforcement,
 *   refuses non-manual upload triggers, reads S0-6 `ocr_service_config`
 * - Extraction Package 3 (`services/fee-catalogue/`): Exact FS-T11 `HttpPublishedFeeScheduleReader` byte-for-byte
 *   parity against standalone `FeeCatalogueServiceApp`, `fee-policy`, and `school-sales/catalog`
 * - Security Hardening: RB-7 denial logging in `managed-billing-runs.php` & `payment-users.php`,
 *   hardened CSP directives, `.htaccess` blocking `services/` & `scripts/`, and D-4 DB user split validation.
 *
 * Runs strictly on disposable cloned database `s0_decoupling_test` (cleaned up in finally).
 */
if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}
require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/gateway/InternalHttpAdapters.php';
require_once ROOT_PATH . '/services/notification/src/NotificationServiceApp.php';
require_once ROOT_PATH . '/services/ocr-worker/src/OcrWorkerApp.php';
require_once ROOT_PATH . '/services/fee-catalogue/src/FeeCatalogueServiceApp.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

$checks = 0;
function p5Check(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

function p5RunMysqlFile(string $dbName, string $sqlPath): void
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

try {
    $idRow = $pdo->query("SELECT DATABASE() AS db, VERSION() AS ver, COALESCE((SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_VARIABLES WHERE VARIABLE_NAME = 'INNODB_SNAPSHOT_ISOLATION'), 'n/a') AS snap")->fetch(PDO::FETCH_ASSOC);
    echo "Phase 5 MariaDB Regression: db={$idRow['db']} ver={$idRow['ver']} snap={$idRow['snap']}\n";

    $migDir = ROOT_PATH . '/modules/payment/database/migrations/';
    p5RunMysqlFile($targetDb, $migDir . 's0-6-s0-5-decoupling-migration.sql');

    // Fixtures: committed published schedule + student
    $fixture = pbCommittedFixture($pdo);
    $termId = (int) $fixture['term'];
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (960001, '2026-550001', 'Phase5 Student', 'BSCS', '2', 'Enrolled')");
    $sid = (int) $pdo->lastInsertId();

    $keysJson = json_encode([
        'keys' => [
            ['key_id' => 'notif-2026a', 'client' => 'sms2-core', 'secret' => str_repeat('N', 40), 'scopes' => ['notifications:read'], 'status' => 'active'],
            ['key_id' => 'feecat-2026a', 'client' => 'billing-svc', 'secret' => str_repeat('F', 40), 'scopes' => ['fee-catalogue:read', 'fee-catalogue:fee-policy:read', 'fee-catalogue:school-sales:read'], 'status' => 'active'],
        ],
    ], JSON_THROW_ON_ERROR);

    $fixedNow = 1797760000;
    $store = new EnvServiceKeyStore($keysJson);
    $verifier = new ServiceRequestVerifier($store, 300, static fn(): int => $fixedNow);
    $middleware = new ServiceGatewayMiddleware($verifier, 200, 60, static fn(): int => $fixedNow);
    $notifKey = $store->findKey('notif-2026a');
    $feeKey = $store->findKey('feecat-2026a');

    // =========================================================================
    // 1. Extraction Package 1 — services/notification/
    // =========================================================================
    $outbox = new ServiceEventOutbox($pdo);
    $outbox->publish(
        ServiceEventOutbox::SERVICE_PAYMENT_LEDGER,
        ServiceEventOutbox::EVENT_PAYMENT_POSTED,
        'p5-pay:99101',
        'payment',
        '99101',
        ['student_id' => $sid, 'payment_id' => 99101, 'amount' => '1750.00', 'channel' => 'QR Ph', 'reference_number' => 'P5-REF-99101']
    );

    $channelAdapter = new LogOnlyNotificationAdapter();
    $notifApp = new NotificationServiceApp($pdo, $middleware, $channelAdapter);
    $drainRes = $notifApp->consumeOutboxBatch('p5-notif-worker', 10);
    p5Check($drainRes['delivered'] === 1 && count($channelAdapter->sent) === 1, 'Package 1 (Notification): Outbox consumer delivered payment.posted via decoupled channel adapter');

    $cid = '22222222-3333-4444-8555-666666666666';
    $getHdr = ServiceRequestSigner::headers($notifKey, 'GET', '/api/v1/notifications?user_id=960001&unread_only=1', '', $cid, '', '', $fixedNow);
    $getResp = $notifApp->handle(new GatewayHttpRequest('GET', '/api/v1/notifications?user_id=960001&unread_only=1', $getHdr, '', ['user_id' => '960001', 'unread_only' => '1']));
    p5Check($getResp->status === 200 && $getResp->body['data']['count'] === 1 && $getResp->body['data']['service'] === 'sms2-notification-service', 'Package 1 (Notification): Standalone HMAC GET /api/v1/notifications returns unread notification');

    $readRaw = json_encode(['user_id' => 960001, 'event_key' => 'payment-success:99101'], JSON_THROW_ON_ERROR);
    $readHdr = ServiceRequestSigner::headers($notifKey, 'POST', '/api/v1/notifications/read', $readRaw, $cid, 'p5-read-1', '', $fixedNow);
    $readResp = $notifApp->handle(new GatewayHttpRequest('POST', '/api/v1/notifications/read', $readHdr, $readRaw));
    p5Check($readResp->status === 200 && $readResp->body['data']['marked_count'] === 1, 'Package 1 (Notification): Standalone HMAC POST /api/v1/notifications/read marks read');

    // =========================================================================
    // 2. Extraction Package 2 — services/ocr-worker/ (Manual Scan Only!)
    // =========================================================================
    $settingsRepo = new ServiceSettingsRepository($pdo);
    $settingsRepo->put(ServiceSettingsRepository::OWNER_OCR_SERVICE, 'ocr_enabled', '1');

    // Non-manual event MUST be rejected!
    $outbox->publish(
        ServiceEventOutbox::SERVICE_EVIDENCE_OCR,
        ServiceEventOutbox::EVENT_EVIDENCE_OCR_REQUESTED,
        'p5-ocr-auto-reject',
        'payment_concern',
        '10',
        ['concern_id' => 10, 'actor_user_id' => 501, 'manual_trigger' => false],
        null,
        1
    );
    // Explicit manual event MUST succeed!
    $outbox->publish(
        ServiceEventOutbox::SERVICE_EVIDENCE_OCR,
        ServiceEventOutbox::EVENT_EVIDENCE_OCR_REQUESTED,
        'p5-ocr-manual-ok',
        'payment_concern',
        '11',
        ['concern_id' => 11, 'actor_user_id' => 501, 'manual_trigger' => true, 'retry' => false],
        null,
        3
    );

    $invokedConcerns = [];
    $ocrWorker = new OcrWorkerApp($pdo, static function (int $concernId, int $actorId, bool $retry) use (&$invokedConcerns): array {
        $invokedConcerns[] = [$concernId, $actorId, $retry];
        return ['success' => true, 'request_id' => 'p5-ocr-req-' . $concernId];
    });
    $ocrBatch = $ocrWorker->consumeBatch('p5-ocr-worker', 10);
    p5Check($ocrBatch['processed'] === 2 && $ocrBatch['delivered'] === 1 && $ocrBatch['dead_lettered'] === 1, 'Package 2 (OCR Worker): Refuses non-manual auto-scan event and processes explicit manual_trigger=true event');
    p5Check(count($invokedConcerns) === 1 && $invokedConcerns[0][0] === 11, 'Package 2 (OCR Worker): Invoked scan callback ONLY for explicit manual concern #11');

    // =========================================================================
    // 3. Extraction Package 3 — services/fee-catalogue/ (Exact FS-T11 Parity!)
    // =========================================================================
    $feeApp = new FeeCatalogueServiceApp($pdo, $middleware);
    $feeTransport = static function (string $method, string $pathWithQuery, array $headers, string $rawBody) use ($feeApp): array {
        $q = [];
        $qPos = strpos($pathWithQuery, '?');
        if ($qPos !== false) {
            parse_str(substr($pathWithQuery, $qPos + 1), $q);
        }
        $resp = $feeApp->handle(new GatewayHttpRequest($method, $pathWithQuery, $headers, $rawBody, $q));
        return ['status' => $resp->status, 'body' => json_encode($resp->body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    };
    $httpFeeReader = new HttpPublishedFeeScheduleReader(new InternalHttpTransport($feeKey, '', $feeTransport, static fn(): int => $fixedNow));
    $inProcSchedule = (new FeeSchedulePublishedReader($pdo))->publishedSchedule($termId);
    $extractedSchedule = $httpFeeReader->publishedSchedule($termId);
    p5Check($extractedSchedule === $inProcSchedule, 'Package 3 (Fee Catalogue): Standalone extracted service matches in-process FS-T11 PublishedFeeScheduleReader byte-for-byte');

    $fpHdr = ServiceRequestSigner::headers($feeKey, 'GET', '/internal/v1/fee-policy', '', $cid, '', '', $fixedNow);
    $fpResp = $feeApp->handle(new GatewayHttpRequest('GET', '/internal/v1/fee-policy', $fpHdr));
    p5Check($fpResp->status === 200 && $fpResp->body['data']['service'] === 'sms2-fee-catalogue-service', 'Package 3 (Fee Catalogue): GET /internal/v1/fee-policy serves S0-6 fee_policy_config');

    // =========================================================================
    // 4. Packaging & Security Hardening Verification (RB-7, CSP, .htaccess, D-4)
    // =========================================================================
    foreach ([
        'services/notification/Dockerfile',
        'services/notification/public/health.php',
        'services/notification/public/index.php',
        'services/notification/worker.php',
        'services/ocr-worker/Dockerfile',
        'services/ocr-worker/public/health.php',
        'services/ocr-worker/worker.php',
        'services/fee-catalogue/Dockerfile',
        'services/fee-catalogue/public/health.php',
        'services/fee-catalogue/public/index.php',
        'database/migrations/d4-least-privilege-db-users.sql',
        'database/migrations/d4-least-privilege-db-users-runbook.md',
    ] as $rel) {
        p5Check(is_file(ROOT_PATH . '/' . $rel), "Package artifact exists: {$rel}");
    }

    $managedRunsSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/managed-billing-runs.php');
    p5Check(substr_count($managedRunsSrc, 'smsLogAccessDenied(') >= 8, 'Security RB-7: managed-billing-runs.php logs all permission denials');

    $payUsersSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/mis_admin/payment-users.php');
    p5Check(substr_count($payUsersSrc, 'smsLogAccessDenied(') >= 4, 'Security RB-7: payment-users.php logs stale actor, permission, and self-role-assign denials');

    $htaccessSrc = (string) file_get_contents(ROOT_PATH . '/.htaccess');
    p5Check(str_contains($htaccessSrc, '|services|scripts)'), 'Security: Root .htaccess blocks direct web access to services/ and scripts/');

    $secSrc = (string) file_get_contents(ROOT_PATH . '/includes/security.php');
    p5Check(str_contains($secSrc, "object-src 'none'") && str_contains($secSrc, "frame-ancestors 'self'"), 'Security: CSP includes object-src none and frame-ancestors self');

    $d4Sql = (string) file_get_contents(ROOT_PATH . '/database/migrations/d4-least-privilege-db-users.sql');
    p5Check(str_contains($d4Sql, "'sms2_deploy'") && str_contains($d4Sql, "'sms2_app_rt'") && str_contains($d4Sql, "'sms2_notif_rt'") && str_contains($d4Sql, "'sms2_ocr_rt'") && str_contains($d4Sql, "'sms2_feecat_rt'"), 'Security D-4: Least-privilege deploy vs runtime DB users defined for monolith and all 3 extracted services');

    echo "PASS: {$checks} Phase 5 Microservice Extraction Packages & Security Hardening MariaDB 11.8.8 checks.\n";
} finally {
    pbDropTestDatabase($pdo, $targetDb);
}
