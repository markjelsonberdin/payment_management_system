<?php
declare(strict_types=1);

/**
 * Phase 1 (P1-05) TDD MariaDB 11.8.8 Regression Suite:
 * - OutboxPeriodicSweeps:
 *   1. 7-calendar-day Bulk Billing approval expiration (`ready_billing_runs` SUBMITTED/RESUBMITTED -> EXPIRED, idempotent)
 *   2. 3-business-day Payment Concern SLA overdue alerting (`payment_concern_sla_tracking`, respects paused WAITING_STUDENT/WAITING_BANK, zero duplicate outbox rows across repeat runs)
 *   3. Dead-letter queue alert counting via ServiceEventOutbox::metrics()
 * - scripts/outbox-worker.php CLI flags (--once, --daemon, --sleep, --max-ticks, --sweep-interval, --run-sweeps)
 *
 * Runs strictly on disposable cloned database `p1_outbox_sweeps_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p1SweepAssert(bool $cond, string $label): void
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

$sweepsFile = $root . '/modules/payment/includes/outbox/OutboxPeriodicSweeps.php';
p1SweepAssert(is_file($sweepsFile), 'OutboxPeriodicSweeps.php exists');

$workerSrc = (string) file_get_contents($root . '/scripts/outbox-worker.php');
p1SweepAssert(str_contains($workerSrc, "'daemon'"), 'scripts/outbox-worker.php supports --daemon flag');
p1SweepAssert(str_contains($workerSrc, "'sleep:'"), 'scripts/outbox-worker.php supports --sleep option');
p1SweepAssert(str_contains($workerSrc, "'max-ticks:'"), 'scripts/outbox-worker.php supports --max-ticks option');
p1SweepAssert(str_contains($workerSrc, "'sweep-interval:'"), 'scripts/outbox-worker.php supports --sweep-interval option');
p1SweepAssert(str_contains($workerSrc, "'run-sweeps'"), 'scripts/outbox-worker.php supports --run-sweeps flag');
p1SweepAssert(!preg_match('/\b(Redis|AMQP|RabbitMQ)\b/i', $workerSrc), 'scripts/outbox-worker.php uses zero Redis/RabbitMQ dependencies');

if (!is_file($sweepsFile)) {
    echo "\nResult: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once $root . '/services/_shared/bootstrap.php';
require_once $root . '/modules/payment/includes/outbox/OutboxPeriodicSweeps.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: MariaDB checks skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit($fail === 0 ? 77 : 1);
}

$targetDb = 'p1_outbox_sweeps_test';
$srv = academicTestServer();
$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$rootPdo->exec("DROP DATABASE IF EXISTS `{$targetDb}`");
$rootPdo->exec("CREATE DATABASE `{$targetDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
$schemaPath = $root . '/modules/payment/database/staging_payment_schema.sql';
$importCmd = sprintf(
    '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
    $mysql,
    escapeshellarg($srv['host']),
    $srv['port'],
    escapeshellarg($srv['user']),
    $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
    escapeshellarg($targetDb),
    $schemaPath
);
exec($importCmd, $importOut, $importRc);
if ($importRc !== 0) {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$targetDb}`");
    throw new RuntimeException('Failed to import staging_payment_schema.sql: ' . implode("\n", array_slice($importOut, 0, 10)));
}

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $targetDb),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$pdo->exec("SET time_zone = '+08:00'");

try {

    // Seed academic year + term for ready_billing_runs FK (satisfying all CHECK constraints)
    $pdo->exec("INSERT IGNORE INTO academic_years (academic_year_id, ay_code, start_date, end_date, created_by) VALUES (901, '2026-2027', '2026-08-01', '2027-05-31', 10)");
    $pdo->exec("INSERT IGNORE INTO academic_terms (academic_term_id, academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by) VALUES (901, 901, '1st', '1st Semester AY 2026-2027', '2026-08-01', '2026-12-20', 'OPEN', '2026-08-01 08:00:00', 10, 10)");

    // Seed 2 Bulk Billing runs: 1 expired SUBMITTED, 1 active future SUBMITTED
    $reqHash1 = hash('sha256', 'p1-expired-run-1');
    $reqHash2 = hash('sha256', 'p1-active-run-2');
    $sessHash = hash('sha256', 'p1-sess');
    $manHash = hash('sha256', 'p1-manifest');
    $pdo->prepare(
        "INSERT INTO ready_billing_runs (
            academic_term_id, operation, revision_no, actor_id, submitted_by, submitted_at, expires_at,
            request_key, session_hash, manifest_hash, confirmed_manifest, status
         ) VALUES
            (901, 'Generate', 1, 10, 10, DATE_SUB(NOW(), INTERVAL 8 DAY), DATE_SUB(NOW(), INTERVAL 1 DAY), ?, ?, ?, '{}', 'SUBMITTED'),
            (901, 'Generate', 1, 10, 10, NOW(), DATE_ADD(NOW(), INTERVAL 5 DAY), ?, ?, ?, '{}', 'SUBMITTED')"
    )->execute([$reqHash1, $sessHash, $manHash, $reqHash2, $sessHash, $manHash]);

    $expiredRunId = (int) $pdo->query("SELECT run_id FROM ready_billing_runs WHERE request_key = '{$reqHash1}'")->fetchColumn();
    $activeRunId = (int) $pdo->query("SELECT run_id FROM ready_billing_runs WHERE request_key = '{$reqHash2}'")->fetchColumn();

    // Seed student + 2 Payment Concerns:
    //  - Concern A: Under Review, SLA overdue (unpaused) -> MUST emit exactly 1 alert
    //  - Concern B: Waiting for Bank Verification, SLA paused -> MUST NOT emit alert
    $pdo->exec("INSERT IGNORE INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (9001, 9001, '2026-9001', 'Test Student One', 'BSIT', '1st Year', 'Active')");
    $pdo->exec(
        "INSERT INTO payment_concerns (concern_id, student_id, receipt_path, verification_status, ocr_status)
         VALUES
            (9101, 9001, 'private/test/r9101.png', 'Pending', 'Not Scanned'),
            (9102, 9001, 'private/test/r9102.png', 'Pending', 'Not Scanned')"
    );
    $pdo->exec(
        "INSERT INTO payment_concern_workflows (
            concern_id, student_number_snapshot, concern_category, hellomoney_reference,
            claimed_payment_date, claimed_amount, concern_description, workflow_status, assigned_staff_id
         ) VALUES
            (9101, '2026-9001', 'Payment Not Reflected', 'HM-OVERDUE-1', '2026-12-10', '1500.00', 'Overdue unpaused concern', 'Under Review', 20),
            (9102, '2026-9001', 'Bank Transfer Verification', 'HM-PAUSED-2', '2026-12-10', '2000.00', 'Paused bank wait concern', 'Waiting for Bank Verification', 20)"
    );
    $pdo->exec(
        "INSERT INTO payment_concern_sla_tracking (
            concern_id, target_business_days, started_at, sla_due_at, is_paused, pause_reason, paused_at, completed_at
         ) VALUES
            (9101, 3, '2026-12-10 09:00:00', '2026-12-15 09:00:00', 0, NULL, NULL, NULL),
            (9102, 3, '2026-12-10 09:00:00', '2026-12-15 09:00:00', 1, 'WAITING_BANK', '2026-12-12 10:00:00', NULL)"
    );

    // Seed 1 DeadLetter outbox row to test dead_letter alert counter
    $outbox = new ServiceEventOutbox($pdo);
    $dlPub = $outbox->publish(
        ServiceEventOutbox::SERVICE_PAYMENT_LEDGER,
        ServiceEventOutbox::EVENT_PAYMENT_POSTED,
        'p1-deadletter-seed-1',
        'payment',
        '777',
        ['payment_id' => 777, 'student_id' => 9001, 'amount' => '100.00'],
        ServiceCorrelation::generateUuidV4(),
        1
    );
    $outbox->claimBatch('seed-worker', 5, ServiceEventOutbox::SERVICE_PAYMENT_LEDGER);
    $outbox->markFailed($dlPub['event_id'], 'seed-worker', 'Simulated fatal error');

    $logs = [];
    $logger = new ServiceStructuredLogger('sms2-outbox-worker-test', static function (string $line) use (&$logs): void {
        $logs[] = $line;
    });
    $sweeps = new OutboxPeriodicSweeps($pdo, $logger);

    // Run sweep #1
    $cid1 = ServiceCorrelation::generateUuidV4();
    $res1 = $sweeps->runAll($cid1, '2026-12-21 10:00:00');
    p1SweepAssert($res1['expired_billing_runs'] === 1, 'Sweep #1 expires exactly 1 overdue Bulk Billing run');
    p1SweepAssert($res1['overdue_concerns_detected'] === 1, 'Sweep #1 detects exactly 1 overdue unpaused Payment Concern (ignores paused)');
    p1SweepAssert($res1['overdue_concern_alerts_published'] === 1, 'Sweep #1 publishes exactly 1 SLA overdue outbox alert');
    p1SweepAssert($res1['dead_letter_count'] === 1, 'Sweep #1 reports dead_letter_count === 1');

    $expiredStatus = (string) $pdo->query("SELECT status FROM ready_billing_runs WHERE run_id = {$expiredRunId}")->fetchColumn();
    $activeStatus = (string) $pdo->query("SELECT status FROM ready_billing_runs WHERE run_id = {$activeRunId}")->fetchColumn();
    p1SweepAssert($expiredStatus === 'EXPIRED', 'Overdue run transitioned to EXPIRED');
    p1SweepAssert($activeStatus === 'SUBMITTED', 'Non-expired run remains SUBMITTED');

    // Run sweep #2 immediately — MUST be 100% idempotent (0 new expirations, 0 new duplicate alerts)
    $cid2 = ServiceCorrelation::generateUuidV4();
    $res2 = $sweeps->runAll($cid2, '2026-12-21 10:05:00');
    p1SweepAssert($res2['expired_billing_runs'] === 0, 'Sweep #2 expires 0 runs (idempotent)');
    p1SweepAssert($res2['overdue_concerns_detected'] === 1, 'Sweep #2 still sees 1 overdue unpaused concern');
    p1SweepAssert($res2['overdue_concern_alerts_published'] === 0, 'Sweep #2 publishes 0 duplicate SLA alerts (idempotency_key dedupe)');

    $alertRows = (int) $pdo->query("SELECT COUNT(*) FROM service_event_outbox WHERE idempotency_key LIKE 'concern-sla-overdue:9101:%'")->fetchColumn();
    $pausedRows = (int) $pdo->query("SELECT COUNT(*) FROM service_event_outbox WHERE idempotency_key LIKE 'concern-sla-overdue:9102:%'")->fetchColumn();
    p1SweepAssert($alertRows === 1, 'Exactly 1 SLA overdue outbox row exists for concern #9101');
    p1SweepAssert($pausedRows === 0, 'Zero SLA overdue outbox rows created for paused concern #9102');
    p1SweepAssert(count($logs) >= 2, 'Structured logger emitted dead-letter warning entries');

    echo "\nPhase 1 (P1-05) Outbox Periodic Sweeps Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$targetDb}`");
}
