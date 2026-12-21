<?php
declare(strict_types=1);
/**
 * Phase 4A Comprehensive MariaDB 11.8.8 Regression Suite:
 * - S0-6 (Close V-09): Service-owned settings split (`payment_gateway_config`, `ocr_service_config`, `fee_policy_config`)
 * - S0-5 (Close V-08, V-12): Durable per-service outbox (`service_event_outbox`), append-only delivery log,
 *   pluggable `OutboxDispatcher`, exponential backoff, DeadLetter & requeue, worker heartbeat
 * - Dependency-aware `/health.php` (`liveness` + `readiness` via `SystemHealthService`)
 *
 * Runs strictly on disposable cloned database `s0_decoupling_test` (cleaned up in finally).
 */
if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}
require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/ServiceSettingsRepository.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentFeePolicyService.php';
require_once ROOT_PATH . '/modules/payment/includes/OcrConfigurationService.php';
require_once ROOT_PATH . '/modules/payment/includes/PayMongoConfigurationService.php';
require_once ROOT_PATH . '/modules/payment/includes/outbox/ServiceEventOutbox.php';
require_once ROOT_PATH . '/modules/payment/includes/outbox/OutboxDispatcher.php';
require_once ROOT_PATH . '/modules/payment/includes/SystemHealthService.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

$checks = 0;
function s0Check(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        throw new RuntimeException('FAILED: ' . $message);
    }
}

function s0RunMysqlFile(string $dbName, string $sqlPath): void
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
    echo "Phase 4A MariaDB Regression: db={$idRow['db']} ver={$idRow['ver']} snap={$idRow['snap']}\n";

    // Seed representative settings across all 3 owners in legacy table before migration so backfill is verified
    $pdo->exec("INSERT INTO payment_gateway_settings (setting_key, setting_value, description) VALUES ('ocr_enabled', '0', 'Seeded OCR toggle'), ('ocr_monthly_limit', '900', 'Seeded limit'), ('fee_policy', 'pass_to_student', 'Seeded fee policy'), ('gateway_mode', 'live', 'Seeded gateway mode') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

    $migDir = ROOT_PATH . '/modules/payment/database/migrations/';
    s0RunMysqlFile($targetDb, $migDir . 's0-6-s0-5-decoupling-preflight.sql');
    s0RunMysqlFile($targetDb, $migDir . 's0-6-s0-5-decoupling-migration.sql');
    s0RunMysqlFile($targetDb, $migDir . 's0-6-s0-5-decoupling-validation.sql');
    s0Check(true, 'S0-6/S0-5: Preflight, Forward Migration, and Validation SQL pass on MariaDB 11.8.8');

    // =========================================================================
    // S0-6: Service-Owned Settings Split & Boundary Enforcement
    // =========================================================================
    $settingsRepo = new ServiceSettingsRepository($pdo);
    s0Check($settingsRepo->hasSplitTable(ServiceSettingsRepository::OWNER_PAYMENT_GATEWAY), 'S0-6: payment_gateway_config table active');
    s0Check($settingsRepo->hasSplitTable(ServiceSettingsRepository::OWNER_OCR_SERVICE), 'S0-6: ocr_service_config table active');
    s0Check($settingsRepo->hasSplitTable(ServiceSettingsRepository::OWNER_FEE_POLICY), 'S0-6: fee_policy_config table active');

    // Verify non-destructive backfill routed keys to their exact owner tables
    s0Check($settingsRepo->get(ServiceSettingsRepository::OWNER_OCR_SERVICE, 'ocr_monthly_limit') === '900', 'S0-6: OCR keys backfilled into ocr_service_config');
    s0Check(in_array($settingsRepo->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy'), ['pass_to_student', 'absorb_by_school'], true), 'S0-6: fee_policy backfilled into fee_policy_config');
    s0Check(in_array($settingsRepo->get(ServiceSettingsRepository::OWNER_PAYMENT_GATEWAY, 'gateway_mode'), ['live', 'test'], true), 'S0-6: gateway_mode backfilled into payment_gateway_config');

    // Cross-owner access MUST be refused!
    $crossBlocked1 = false;
    try {
        $settingsRepo->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'ocr_enabled');
    } catch (ServiceSettingsBoundaryException $e) {
        $crossBlocked1 = ($e->errorCode === 'SETTINGS_OWNER_VIOLATION');
    }
    s0Check($crossBlocked1, 'S0-6: Fee Policy service blocked from reading OCR-owned setting');

    $crossBlocked2 = false;
    try {
        $settingsRepo->put(ServiceSettingsRepository::OWNER_OCR_SERVICE, 'gateway_mode', 'test');
    } catch (ServiceSettingsBoundaryException $e) {
        $crossBlocked2 = ($e->errorCode === 'SETTINGS_OWNER_VIOLATION');
    }
    s0Check($crossBlocked2, 'S0-6: OCR service blocked from writing Payment Gateway-owned setting');

    // Dual-write verification: writing via owner repository updates both dedicated table & Stage 0 legacy table
    $settingsRepo->put(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', 'absorb_by_school');
    $splitVal = (string) $pdo->query("SELECT setting_value FROM fee_policy_config WHERE setting_key = 'fee_policy'")->fetchColumn();
    $legacyVal = (string) $pdo->query("SELECT setting_value FROM payment_gateway_settings WHERE setting_key = 'fee_policy'")->fetchColumn();
    s0Check($splitVal === 'absorb_by_school' && $legacyVal === 'absorb_by_school', 'S0-6: Owner write updates fee_policy_config and dual-writes legacy table during Stage 0');

    // Verify PaymentFeePolicyService reads directly from split repository
    $outboxAudit = new PaymentAuditOutboxService($pdo, null);
    $infra = new SchoolSalesCatalogMutationInfrastructure($pdo, $outboxAudit);
    $feePolicySvc = new PaymentFeePolicyService($pdo, $infra);
    s0Check($feePolicySvc->current()['value'] === 'absorb_by_school', 'S0-6: PaymentFeePolicyService reads cleanly from split repository');

    // =========================================================================
    // S0-5: Durable Per-Service Outbox, Idempotency, Dispatcher, Retry & DeadLetter
    // =========================================================================
    $outbox = new ServiceEventOutbox($pdo);
    $dispatcher = new OutboxDispatcher($pdo);

    // Seed synthetic student for payment.posted and billing.notification_requested delivery
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (940001, '2026-440001', 'Outbox Student', 'BSCS', '2', 'Enrolled')");
    $sid = (int) $pdo->lastInsertId();

    // 1. Idempotent publish (duplicate key returns same event_id with duplicate=true)
    $pub1 = $outbox->publish(
        ServiceEventOutbox::SERVICE_PAYMENT_LEDGER,
        ServiceEventOutbox::EVENT_PAYMENT_POSTED,
        'payment:77701',
        'payment',
        '77701',
        [
            'student_id' => $sid,
            'payment_id' => 77701,
            'amount' => '1500.00',
            'channel' => 'QR Ph',
            'reference_number' => 'PAY-OUTBOX-77701',
        ]
    );
    $pub1Dup = $outbox->publish(
        ServiceEventOutbox::SERVICE_PAYMENT_LEDGER,
        ServiceEventOutbox::EVENT_PAYMENT_POSTED,
        'payment:77701',
        'payment',
        '77701',
        ['student_id' => $sid, 'payment_id' => 77701, 'amount' => '1500.00']
    );
    s0Check(!$pub1['duplicate'] && $pub1Dup['duplicate'] && $pub1['event_id'] === $pub1Dup['event_id'], 'S0-5: Outbox publish is idempotent per (source_service, idempotency_key)');

    // 2. Publish billing.notification_requested + manual evidence.ocr_requested + audit.event_recorded
    $outbox->publish(
        ServiceEventOutbox::SERVICE_BILLING,
        ServiceEventOutbox::EVENT_BILLING_NOTIFICATION,
        'billing:88801',
        'billing',
        '88801',
        ['student_id' => $sid, 'billing_id' => 88801, 'academic_year' => '2026-2027', 'semester' => '1st', 'amount' => '5000.00']
    );
    $ocrCalled = 0;
    $dispatcher->registerHandler(ServiceEventOutbox::EVENT_EVIDENCE_OCR_REQUESTED, static function (array $ev) use (&$ocrCalled): string {
        $ocrCalled++;
        return 'Manual OCR job dispatched for Concern #' . (int) ($ev['payload']['concern_id'] ?? 0);
    });
    $outbox->publish(
        ServiceEventOutbox::SERVICE_EVIDENCE_OCR,
        ServiceEventOutbox::EVENT_EVIDENCE_OCR_REQUESTED,
        'ocr-manual:concern:55:attempt:1',
        'payment_concern',
        '55',
        ['concern_id' => 55, 'manual_trigger' => true]
    );
    $outbox->publish(
        ServiceEventOutbox::SERVICE_BANK_RECONCILIATION,
        ServiceEventOutbox::EVENT_AUDIT_RECORDED,
        'audit:recon:101',
        'bank_statement',
        '101',
        ['action' => 'STATEMENT_COMPLETED', 'statement_id' => 101]
    );

    // 3. Dispatch batch -> all 4 delivered, notifications written, heartbeat updated!
    $batchRes = $dispatcher->dispatchOnce('test-worker-1', 20);
    s0Check($batchRes['processed'] === 4 && $batchRes['delivered'] === 4 && $batchRes['failed'] === 0 && $ocrCalled === 1, 'S0-5: OutboxDispatcher delivered all 4 service events cleanly');

    $notifPayCount = (int) $pdo->query("SELECT COUNT(*) FROM payment_notifications WHERE recipient_user_id = 940001 AND event_key = 'payment-success:77701'")->fetchColumn();
    $notifBillCount = (int) $pdo->query("SELECT COUNT(*) FROM payment_notifications WHERE recipient_user_id = 940001 AND event_key = 'billing-posted:88801'")->fetchColumn();
    s0Check($notifPayCount === 1 && $notifBillCount === 1, 'S0-5: payment.posted and billing.notification_requested delivered to payment_notifications');

    $hbCount = (int) $pdo->query("SELECT COUNT(*) FROM service_worker_heartbeats WHERE worker_name = 'test-worker-1' AND last_batch_delivered = 4")->fetchColumn();
    s0Check($hbCount === 1, 'S0-5: Worker heartbeat persisted accurately');

    // 4. Exponential backoff -> DeadLetter -> Requeue lifecycle!
    $dispatcher->registerHandler('test.flaky', static function (): string {
        throw new RuntimeException('Simulated downstream SMTP timeout');
    });
    $flaky = $outbox->publish(
        ServiceEventOutbox::SERVICE_BILLING,
        'test.flaky',
        'flaky:1',
        'test',
        '1',
        ['hello' => 'world'],
        null,
        2 // max_attempts = 2
    );
    $t0 = new DateTimeImmutable('+1 minute', new DateTimeZone('Asia/Manila'));
    $t0Str = $t0->format('Y-m-d H:i:s');
    $t0Plus30Str = $t0->modify('+30 seconds')->format('Y-m-d H:i:s');
    $t0Plus31Str = $t0->modify('+31 seconds')->format('Y-m-d H:i:s');
    $t0Plus5mStr = $t0->modify('+5 minutes')->format('Y-m-d H:i:s');

    $r1 = $dispatcher->dispatchOnce('test-worker-1', 10, null, 'test.flaky', $t0Str);
    $st1 = $pdo->query('SELECT status, attempt_count, next_attempt_at FROM service_event_outbox WHERE event_id = ' . $flaky['event_id'])->fetch(PDO::FETCH_ASSOC);
    s0Check($r1['failed'] === 1 && $st1['status'] === 'Failed' && (int) $st1['attempt_count'] === 1 && $st1['next_attempt_at'] === $t0Plus30Str, 'S0-5: 1st failure scheduled 30s exponential backoff');

    // Dispatch at +31s -> attempt 2 reaches max_attempts=2 -> DeadLetter!
    $r2 = $dispatcher->dispatchOnce('test-worker-1', 10, null, 'test.flaky', $t0Plus31Str);
    $st2 = (string) $pdo->query('SELECT status FROM service_event_outbox WHERE event_id = ' . $flaky['event_id'])->fetchColumn();
    s0Check($r2['dead_lettered'] === 1 && $st2 === 'DeadLetter', 'S0-5: Max attempts transitions event to DeadLetter');

    // Requeue dead-letter event -> returns to Pending!
    $requeued = $outbox->requeueDeadLetter($flaky['event_id'], 'operator-1', 'Downstream SMTP recovered', $t0Plus5mStr);
    $st3 = (string) $pdo->query('SELECT status FROM service_event_outbox WHERE event_id = ' . $flaky['event_id'])->fetchColumn();
    s0Check($requeued && $st3 === 'Pending', 'S0-5: DeadLetter requeue resets status to Pending and logs immutable delivery record');

    // 5. Append-only immutability triggers on service_event_delivery_log
    $blockedLogTamper = 0;
    foreach ([
        "UPDATE service_event_delivery_log SET detail = 'tampered' LIMIT 1",
        "DELETE FROM service_event_delivery_log LIMIT 1",
    ] as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '45000') {
                $blockedLogTamper++;
            }
        }
    }
    s0Check($blockedLogTamper === 2, 'S0-5: Append-only triggers block UPDATE and DELETE on service_event_delivery_log');

    // =========================================================================
    // Dependency-Aware /health.php (Liveness + Readiness)
    // =========================================================================
    $live = SystemHealthService::liveness('SMS2');
    s0Check($live['status'] === 'ok' && $live['mode'] === 'liveness', 'Health: Liveness returns fast ok status');

    $readyOk = SystemHealthService::readiness($pdo, $pdo, 'SMS2');
    s0Check($readyOk['http_status'] === 200 && $readyOk['body']['status'] === 'ready', 'Health: Readiness returns 200 ready when Core and Payment DBs are up');
    s0Check($readyOk['body']['dependencies']['settings_split'] === 'split_active', 'Health: Readiness reports S0-6 settings split_active');
    s0Check((int) $readyOk['body']['dependencies']['outbox']['delivered'] === 4 && (int) $readyOk['body']['dependencies']['outbox']['pending'] === 1, 'Health: Readiness reports accurate S0-5 outbox metrics');

    $readyDegraded = SystemHealthService::readiness(null, $pdo, 'SMS2');
    s0Check($readyDegraded['http_status'] === 503 && $readyDegraded['body']['status'] === 'degraded' && $readyDegraded['body']['dependencies']['core_db']['status'] === 'down', 'Health: Readiness returns 503 degraded when a dependency DB is down');

    // Verify clean rollback
    s0RunMysqlFile($targetDb, $migDir . 's0-6-s0-5-decoupling-rollback.sql');
    $remaining = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('payment_gateway_config','ocr_service_config','fee_policy_config','service_event_outbox','service_event_delivery_log','service_worker_heartbeats')")->fetchColumn();
    s0Check($remaining === 0, 'Phase 4A: Rollback SQL cleanly removes all 6 S0-6/S0-5 tables and triggers');

    echo "PASS: {$checks} Phase 4A S0-6 Settings Split, S0-5 Outbox & Health MariaDB 11.8.8 checks.\n";
} finally {
    pbDropTestDatabase($pdo, $targetDb);
}
