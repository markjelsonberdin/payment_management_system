<?php
declare(strict_types=1);

/**
 * Phase 18H — Student Billing Hardening Wave 1 Live MariaDB 11.8.8 Regression Suite.
 *
 * Verifies all 8 Wave 1 Hardening fixes end-to-end against real MariaDB 11.8.8:
 *   1. CRIT-01: CLI outbox workers load Core DB (`config/database.php`); OutboxDispatcher treats
 *      `core_db_unavailable` with mail enabled as retryable `Failed` (never silent `Delivered`).
 *   2. CRIT-02: StudentCreditRequestService locks `billing` + `billing_items` in canonical order;
 *      StudentBalanceReadModelService sums clamped per-item outstanding so item-1 over-application
 *      never silently wipes out unrelated unpaid item-2.
 *   3. CRIT-03: Discounted billings without OR-03/G-3 rows enforce net billing cap in
 *      `PaymentAllocationService::enrollmentPriorityScopeCentavos()`, `allocatePayment()`,
 *      and `StudentCreditRequestService::assertItemOutstanding()`.
 *   4. HIGH-01: `PublishedScheduleBillingWriter::generate()` atomically enqueues
 *      `billing.notification_requested` inside the billing commit tx; small-bulk sync failure
 *      enqueues durable retry outbox rows; `ManagedBillingNotificationDispatcher` marks `Failed`
 *      when outbound delivery fails instead of prematurely marking `Sent`.
 *   5. HIGH-02: `OutboxDispatcher` persists `_channel_state` on partial delivery failure so retries
 *      never duplicate already-delivered emails or webhooks.
 *   6. HIGH-03: Mid-term fee append via `PublishedScheduleBillingWriter` preserves OR-03/G-3
 *      authoritative `billing.remaining_balance` and `billing_status`.
 *   7. HIGH-06: `BillingCorrectionRequestService::itemSnapshot()` locks `students -> billing -> billing_items`
 *      in canonical global order and posts adjustments cleanly.
 *   8. HIGH-10: `or03-billing-items-trigger-upgrade-migration.sql` upgrades base `payment_db-05.sql`
 *      + `or03-ledger-credit-migration.sql` so OR-03 DEBIT-reopened `Paid` items accept legitimate
 *      collections while still blocking over-allocation with SQLSTATE 45000.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

putenv('APP_ENV=test');
putenv('PAYMENT_MANAGED_BILLING_DEV_CONTEXT_ENABLED=true');

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

$root = dirname(__DIR__);
require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once $root . '/modules/payment/includes/PaymentMoney.php';
require_once $root . '/modules/payment/includes/StudentBalanceReadModelService.php';
require_once $root . '/modules/payment/includes/PaymentAllocationService.php';
require_once $root . '/modules/payment/includes/StudentCreditLedgerService.php';
require_once $root . '/modules/payment/includes/StudentCreditRequestService.php';
require_once $root . '/modules/payment/includes/BillingCorrectionRequestService.php';
require_once $root . '/modules/payment/includes/StudentBillingNotifier.php';
require_once $root . '/modules/payment/includes/ManagedBillingNotificationDispatcher.php';
require_once $root . '/modules/payment/includes/outbox/ServiceEventOutbox.php';
require_once $root . '/modules/payment/includes/outbox/OutboxDispatcher.php';
require_once $root . '/modules/payment/includes/billing/PublishedBillingTermResolver.php';
require_once $root . '/modules/payment/includes/billing/PublishedScheduleBillingWriter.php';

$pass = 0;
$fail = 0;
function p18hCheck(bool $ok, string $label): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
}

// ============================================================================
// PART 1: Static Source & Lock-Order Assertions
// ============================================================================
$workerSrc = (string) file_get_contents($root . '/scripts/outbox-worker.php');
$legacyWorkerSrc = (string) file_get_contents($root . '/modules/payment/dispatch-managed-billing-notifications.php');
$notifWorkerSrc = (string) file_get_contents($root . '/services/notification/worker.php');
p18hCheck(
    str_contains($workerSrc, "config/database.php")
        && str_contains($legacyWorkerSrc, "config/database.php")
        && str_contains($notifWorkerSrc, "config/database.php")
        && str_contains($notifWorkerSrc, "SET time_zone = '+08:00'"),
    'CRIT-01 Static: All CLI notification/outbox workers load Core DB bootstrap & notification worker sets +08:00'
);

$creditReqSrc = (string) file_get_contents($root . '/modules/payment/includes/StudentCreditRequestService.php');
$decStart = strpos($creditReqSrc, 'public function decideRequest(');
$decSlice = $decStart !== false ? substr($creditReqSrc, $decStart, 4000) : '';
$posLockStudent = strpos($decSlice, '$this->lockStudentRow($studentId);');
$posLockBilling = strpos($decSlice, '$this->lockBillingAndItems($studentId, $billingId);');
$posAssertItem = strpos($decSlice, '$this->assertItemOutstanding($studentId, $billingId, $billingItemId, $amountCentavos);');
p18hCheck(
    $posLockStudent !== false && $posLockBilling !== false && $posAssertItem !== false
        && $posLockStudent < $posLockBilling && $posLockBilling < $posAssertItem,
    'CRIT-02 Static: StudentCreditRequestService::decideRequest() locks students -> billing/billing_items BEFORE assertItemOutstanding()'
);

$corrSrc = (string) file_get_contents($root . '/modules/payment/includes/BillingCorrectionRequestService.php');
$snapStart = strpos($corrSrc, 'private function itemSnapshot(');
$snapSlice = $snapStart !== false ? substr($corrSrc, $snapStart, 1800) : '';
$pS = strpos($snapSlice, 'FROM students WHERE student_id = ? FOR UPDATE');
$pB = strpos($snapSlice, 'FROM billing WHERE billing_id = ? FOR UPDATE');
$pI = strpos($snapSlice, 'FROM billing_items WHERE billing_id = ? ORDER BY billing_item_id ASC FOR UPDATE');
p18hCheck(
    $pS !== false && $pB !== false && $pI !== false && $pS < $pB && $pB < $pI,
    'HIGH-06 Static: BillingCorrectionRequestService::itemSnapshot() locks students -> billing -> billing_items in canonical global order'
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 Setup (`p18h_wave1_test`, `p18h_core_test`, `p18h_base_trigger_test`)
// ============================================================================
$srv = academicTestServer();
$payDb = 'p18h_wave1_test';
$coreDb = 'p18h_core_test';
$baseDb = 'or03_ledger_credit_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    academicTestPdoOptions()
);
academicTestApplySession($rootPdo);

$importSql = static function (string $dbName, string $sqlPath, bool $stripDefiner = false) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $tmpPath = null;
    $targetSql = $sqlPath;
    if ($stripDefiner) {
        $raw = (string) file_get_contents($sqlPath);
        $clean = preg_replace('/DEFINER\s*=\s*`[^`]+`@`[^`]+`/i', '', $raw);
        $tmpPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p18h_clean_' . bin2hex(random_bytes(6)) . '.sql';
        file_put_contents($tmpPath, (string) $clean);
        $targetSql = $tmpPath;
    }
    try {
        $cmd = sprintf(
            '"%s" --host=%s --port=%s --user=%s %s %s < %s 2>&1',
            $mysql,
            escapeshellarg($srv['host']),
            escapeshellarg($srv['port']),
            escapeshellarg($srv['user']),
            $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
            escapeshellarg($dbName),
            escapeshellarg($targetSql)
        );
        $out = [];
        exec($cmd, $out, $code);
        if ($code !== 0) {
            throw new RuntimeException("Failed importing {$sqlPath} into {$dbName}: " . implode("\n", $out));
        }
    } finally {
        if ($tmpPath !== null && is_file($tmpPath)) {
            @unlink($tmpPath);
        }
    }
};

try {
    foreach ([$payDb, $coreDb, $baseDb] as $dbName) {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        $rootPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    $importSql($payDb, $root . '/modules/payment/database/staging_payment_schema.sql');
    $importSql($baseDb, $root . '/modules/payment/database/payment_db-05.sql', true);
    $importSql($baseDb, $root . '/modules/payment/database/migrations/or03-ledger-credit-migration.sql');
    $importSql($baseDb, $root . '/modules/payment/database/migrations/or03-billing-items-trigger-upgrade-migration.sql');

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);
    $pdo->exec(
        "ALTER TABLE billing_correction_requests
            ADD COLUMN IF NOT EXISTS source_module ENUM('BILLING','LEDGER','PAYMENT_CONCERN') NOT NULL DEFAULT 'BILLING',
            ADD COLUMN IF NOT EXISTS source_reference_id VARCHAR(120) NULL DEFAULT NULL,
            ADD COLUMN IF NOT EXISTS evidence_reference VARCHAR(120) NOT NULL DEFAULT '',
            ADD COLUMN IF NOT EXISTS evidence_file_ref VARCHAR(255) NOT NULL DEFAULT '',
            ADD COLUMN IF NOT EXISTS evidence_content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
            ADD COLUMN IF NOT EXISTS posted_at DATETIME(6) NULL DEFAULT NULL,
            MODIFY COLUMN status ENUM('PendingManagerReview','ApprovedPendingPosting','Posted','PostingFailed','Rejected','Stale','Cancelled') NOT NULL DEFAULT 'PendingManagerReview'"
    );
    $pdo->exec(
        "ALTER TABLE billing_adjustment_intents
            ADD COLUMN IF NOT EXISTS posting_group_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
            ADD COLUMN IF NOT EXISTS posted_at DATETIME(6) NULL DEFAULT NULL,
            MODIFY COLUMN posting_status ENUM('AwaitingLedgerIntegration','Posted','PostingFailed','Cancelled') NOT NULL DEFAULT 'AwaitingLedgerIntegration'"
    );

    $corePdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($corePdo);
    $corePdo->exec(
        "CREATE TABLE users (
            id INT PRIMARY KEY,
            email VARCHAR(191) NOT NULL,
            full_name VARCHAR(191) NOT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'active'
        )"
    );
    $corePdo->exec("INSERT INTO users (id, email, full_name, status) VALUES (991001, 'ana.wave1@bcp.edu.ph', 'Ana Wave1', 'active'), (991002, 'ben.wave1@bcp.edu.ph', 'Ben Wave1', 'active')");

    $basePdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $baseDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($basePdo);

    // Seed common academic year, open term, categories, fees, students in $payDb
    $pdo->exec("INSERT IGNORE INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1, 'Tuition', 1, 'Active'), (2, 'Miscellaneous', 2, 'Active')");
    $pdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES (2, 'Registration Fee', 1000.00, 1, 'Active')");
    $fee1Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES (2, 'Library Fee', 1000.00, 1, 'Active')");
    $fee2Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES (2, 'Midterm Lab Fee', 500.00, 1, 'Active')");
    $feeMidId = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO academic_years (ay_code, start_date, end_date, created_by) VALUES ('2026-2027', '2026-08-01', '2027-05-31', 1)");
    $ayId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by)
                VALUES ({$ayId}, '1st', '1st Sem 2026-2027', '2026-08-10', '2026-12-20', 'OPEN', '2026-08-10 08:00:00', 1, 1)");
    $termId = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (991001, 'S269910001', 'Ana Wave1', 'BSCS', '1', 'Enrolled')");
    $s1Id = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (991002, 'S269910002', 'Ben Wave1', 'BSCS', '1', 'Enrolled')");
    $s2Id = (int) $pdo->lastInsertId();

    // ========================================================================
    // TEST 1 (CRIT-02): Clamped per-item outstanding prevents cross-item leakage
    // ========================================================================
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                VALUES ({$s1Id}, {$termId}, '2026-2027', '1st', 'Enrollment', 2000.00, 0.00, 2000.00, 'Unpaid')");
    $bCrit02 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$bCrit02}, {$fee1Id}, 'Registration Fee', 'Enrollment Assessment', 1000.00, 0.00, 1000.00, 'Unpaid')");
    $iCrit02A = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$bCrit02}, {$fee2Id}, 'Library Fee', 'Enrollment Assessment', 1000.00, 0.00, 1000.00, 'Unpaid')");
    $iCrit02B = (int) $pdo->lastInsertId();

    // Simulate Item A having both a Verified 1000.00 allocation AND a 1000.00 CREDIT_APPLICATION
    $pdo->exec("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, receipt_number, payment_status, payment_date, verified_at)
                VALUES ({$s1Id}, {$bCrit02}, 101, 'Walk-in', 'Walk-in', 1000.00, 'Cash', 'W1-C02-1', 'OR-W1-C02-1', 'Verified', '2026-09-01', '2026-09-01 10:00:00')");
    $payCrit02 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES ({$payCrit02}, {$iCrit02A}, 1000.00)");
    $pdo->exec("INSERT INTO student_credit_ledger (idempotency_key, student_id, entry_type, source_type, amount, reference_number, reason, actor_user_id, correlation_id)
                VALUES ('w1-c02-dep', {$s1Id}, 'CREDIT_DEPOSIT', 'OVERPAYMENT', 1000.00, 'CR-C02-DEP', 'Test', 101, '11111111-1111-4111-8111-111111111101')");
    $pdo->exec("INSERT INTO student_credit_ledger (idempotency_key, student_id, entry_type, source_type, amount, applied_billing_id, applied_billing_item_id, reference_number, reason, actor_user_id, approved_by, correlation_id)
                VALUES ('w1-c02-app', {$s1Id}, 'CREDIT_APPLICATION', 'OVERPAYMENT', 1000.00, {$bCrit02}, {$iCrit02A}, 'CR-C02-APP', 'Test', 101, 102, '11111111-1111-4111-8111-111111111102')");

    $balCrit02 = (new StudentBalanceReadModelService($pdo))->billingSummary($bCrit02);
    p18hCheck(
        $balCrit02 !== null
            && ($balCrit02['outstanding_balance'] ?? '') === '1000.00'
            && ($balCrit02['billing_status'] ?? '') === 'Partial',
        'CRIT-02 Live: Item-1 over-application does NOT zero out unrelated unpaid Item-2 (outstanding remains 1000.00 Partial)'
    );

    // ========================================================================
    // TEST 2 (CRIT-03): Discounted Billing Cap (No OR-03/G-3 rows)
    // ========================================================================
    $pdo->exec("INSERT INTO billing (student_id, academic_term_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                VALUES ({$s2Id}, {$termId}, '2026-2027', '1st', 'Enrollment', 2000.00, 500.00, 1500.00, 'Unpaid')");
    $bDisc = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$bDisc}, {$fee1Id}, 'Registration Fee', 'Enrollment Assessment', 1000.00, 0.00, 1000.00, 'Unpaid')");
    $iDisc1 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                VALUES ({$bDisc}, {$fee2Id}, 'Library Fee', 'Enrollment Assessment', 1000.00, 0.00, 1000.00, 'Unpaid')");
    $iDisc2 = (int) $pdo->lastInsertId();

    // Pay Item 1 (1000.00) -> true remaining on billing is 500.00 (2000 - 500 discount - 1000 paid)
    $pdo->exec("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, receipt_number, payment_status, payment_date, verified_at)
                VALUES ({$s2Id}, {$bDisc}, 101, 'Walk-in', 'Walk-in', 1000.00, 'Cash', 'W1-D-1', 'OR-W1-D-1', 'Verified', '2026-09-01', '2026-09-01 10:00:00')");
    $pDisc1 = (int) $pdo->lastInsertId();
    $allocSvc = new PaymentAllocationService($pdo);
    $allocSvc->allocatePayment($pDisc1, $s2Id, $bDisc, '1000.00', 'SPECIFIC_ITEM', $iDisc1);

    // 2a. enrollmentPriorityScopeCentavos() must return 50000 (500.00), NOT 100000
    $pdo->beginTransaction();
    $enrScope = $allocSvc->enrollmentPriorityScopeCentavos($bDisc);
    $pdo->rollBack();
    p18hCheck($enrScope === 50000, 'CRIT-03 Live: enrollmentPriorityScopeCentavos() caps discounted billing to true 500.00 (prevents Cashier <1000 lockout)');

    // 2b. StudentCreditRequestService caps application to billing's 500.00 (rejects 1000.00)
    $pdo->exec("INSERT INTO student_credit_ledger (idempotency_key, student_id, entry_type, source_type, amount, reference_number, reason, actor_user_id, correlation_id)
                VALUES ('w1-disc-dep', {$s2Id}, 'CREDIT_DEPOSIT', 'OVERPAYMENT', 1200.00, 'CR-DISC-DEP', 'Test', 101, '11111111-1111-4111-8111-111111111103')");
    $creditReqSvc = new StudentCreditRequestService($pdo);
    $creditBlockedOver = false;
    try {
        $creditReqSvc->submitApplicationRequest($s2Id, $bDisc, $iDisc2, '1000.00', 'CR-OVER-1', 'Should reject above discounted balance', 101, 'w1-cr-over-1');
    } catch (StudentCreditException $e) {
        $creditBlockedOver = ($e->errorCode === 'CREDIT_EXCEEDS_ITEM_BALANCE');
    }
    p18hCheck($creditBlockedOver, 'CRIT-03 Live: StudentCreditRequestService blocks 1000.00 credit application above discounted billing balance (500.00)');

    // 2c. allocatePayment() blocks 1000.00 overpayment and accepts exact 500.00
    $pdo->exec("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, receipt_number, payment_status, payment_date, verified_at)
                VALUES ({$s2Id}, {$bDisc}, 101, 'Walk-in', 'Walk-in', 1000.00, 'Cash', 'W1-D-OVER', 'OR-W1-D-OVER', 'Verified', '2026-09-02', '2026-09-02 10:00:00')");
    $pDiscOver = (int) $pdo->lastInsertId();
    $overpayBlocked = false;
    try {
        $allocSvc->allocatePayment($pDiscOver, $s2Id, $bDisc, '1000.00', 'ENROLLMENT_PRIORITY');
    } catch (RuntimeException $e) {
        $overpayBlocked = str_contains($e->getMessage(), 'exceeds the payable balance');
    }
    p18hCheck($overpayBlocked, 'CRIT-03 Live: allocatePayment() rejects 1000.00 overpayment on discounted billing (500.00 remaining)');

    $pdo->exec("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, receipt_number, payment_status, payment_date, verified_at)
                VALUES ({$s2Id}, {$bDisc}, 101, 'Walk-in', 'Walk-in', 500.00, 'Cash', 'W1-D-OK', 'OR-W1-D-OK', 'Verified', '2026-09-02', '2026-09-02 10:05:00')");
    $pDiscOk = (int) $pdo->lastInsertId();
    $allocOk = $allocSvc->allocatePayment($pDiscOk, $s2Id, $bDisc, '500.00', 'ENROLLMENT_PRIORITY');
    p18hCheck(($allocOk['allocated_amount'] ?? '') === '500.00', 'CRIT-03 Live: allocatePayment() accepts exact 500.00 remaining discounted balance');

    // ========================================================================
    // TEST 3 (CRIT-01 & HIGH-02): Outbox core_db_unavailable retry + per-channel dedupe
    // ========================================================================
    $manilaNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $outbox = new ServiceEventOutbox($pdo);

    // 3a. CRIT-01: mail-enabled notifier with corePdo=null must FAIL (not silently mark Delivered)
    $noCoreNotifier = new StudentBillingNotifier(
        $pdo,
        new StudentPortalWebhookService('', ''),
        null,
        static fn(): array => ['ok' => true]
    );
    $noCoreDisp = new OutboxDispatcher($pdo, new StudentPortalWebhookService('', ''), $noCoreNotifier);
    $pubCrit01 = $outbox->publish(
        ServiceEventOutbox::SERVICE_BILLING,
        ServiceEventOutbox::EVENT_BILLING_NOTIFICATION,
        'w1-crit01-nocore',
        'billing',
        (string) $bCrit02,
        [
            'student_id' => $s1Id,
            'student_number' => 'S269910001',
            'billing_id' => $bCrit02,
            'term_label' => '2026-2027 1st',
            'added_amount' => '500.00',
            'remaining_balance' => '1000.00',
            'event_key' => 'w1-crit01-nocore',
        ]
    );
    $crit01Drain = $noCoreDisp->dispatchOnce('w1-crit01-worker', 10, null, ServiceEventOutbox::EVENT_BILLING_NOTIFICATION, $manilaNow->modify('+10 seconds')->format('Y-m-d H:i:s'));
    $crit01Status = (string) $pdo->query('SELECT status FROM service_event_outbox WHERE event_id = ' . (int) $pubCrit01['event_id'])->fetchColumn();
    p18hCheck(
        ($crit01Drain['failed'] ?? 0) === 1 && $crit01Status === 'Failed',
        'CRIT-01 Live: OutboxDispatcher fails (retries) instead of marking Delivered when core_db_unavailable with mail enabled'
    );
    // Clean up crit01 event so it doesn't interfere with Test 3b
    $pdo->exec("UPDATE service_event_outbox SET status = 'Delivered' WHERE event_id = " . (int) $pubCrit01['event_id']);

    // 3b. HIGH-02: Partial channel failure (Email succeeds, Webhook 503 on try 1, 200 on try 2) sends Email ONCE!
    $whCalls = 0;
    $emCalls = 0;
    $flakyWh = new StudentPortalWebhookService(
        'https://student.bestlinksms2portal.com/webhook.php',
        str_repeat('w', 48),
        static function () use (&$whCalls): array {
            $whCalls++;
            if ($whCalls === 1) {
                return ['status' => 503, 'body' => 'down', 'error' => 'Simulated 503'];
            }
            return ['status' => 200, 'body' => '{"ok":true}', 'error' => null];
        }
    );
    $partialNotifier = new StudentBillingNotifier(
        $pdo,
        $flakyWh,
        $corePdo,
        static function () use (&$emCalls): array {
            $emCalls++;
            return ['ok' => true];
        }
    );
    $partialDisp = new OutboxDispatcher($pdo, $flakyWh, $partialNotifier);
    $pubHigh02 = $outbox->publish(
        ServiceEventOutbox::SERVICE_BILLING,
        ServiceEventOutbox::EVENT_BILLING_NOTIFICATION,
        'w1-high02-partial',
        'billing',
        (string) $bCrit02,
        [
            'student_id' => $s1Id,
            'student_number' => 'S269910001',
            'billing_id' => $bCrit02,
            'term_label' => '2026-2027 1st',
            'added_amount' => '250.00',
            'remaining_balance' => '1000.00',
            'event_key' => 'w1-high02-partial',
        ]
    );
    $try1 = $partialDisp->dispatchOnce('w1-h02', 5, null, ServiceEventOutbox::EVENT_BILLING_NOTIFICATION, $manilaNow->modify('+20 seconds')->format('Y-m-d H:i:s'));
    $try2 = $partialDisp->dispatchOnce('w1-h02', 5, null, ServiceEventOutbox::EVENT_BILLING_NOTIFICATION, $manilaNow->modify('+180 seconds')->format('Y-m-d H:i:s'));
    $h02Status = (string) $pdo->query('SELECT status FROM service_event_outbox WHERE event_id = ' . (int) $pubHigh02['event_id'])->fetchColumn();
    p18hCheck(
        ($try1['failed'] ?? 0) === 1
            && ($try2['delivered'] ?? 0) === 1
            && $h02Status === 'Delivered'
            && $whCalls === 2
            && $emCalls === 1,
        'HIGH-02 Live: Partial retry re-sends ONLY failed webhook (whCalls=2) and NEVER duplicates already-sent email (emCalls=1)'
    );

    // ========================================================================
    // TEST 4 (HIGH-01 & HIGH-03 & HIGH-06): Atomic Outbox + Mid-Term Append after OR-03 Credit
    // ========================================================================
    // Publish v1 schedule (Registration Fee 5000.00) via real ScheduleKit services
    $pdo->exec('INSERT IGNORE INTO academic_calendar_lock (lock_id) VALUES (1)');
    $kit = new ScheduleKit($pdo);
    $grp = $kit->group('Wave1 Misc Group');
    $fLine1 = $kit->breakdown((int) $grp['fee_catalog_group_id'], 'Registration Fee');
    $fLine2 = $kit->breakdown((int) $grp['fee_catalog_group_id'], 'Midterm Lab Fee');
    $rV1 = $kit->post('create_draft', ['data' => [
        'academic_term_id' => $termId,
        'fee_catalog_group_id' => $grp['fee_catalog_group_id'],
        'reason' => 'Wave1 initial schedule',
        'all_programs' => true,
        'programs' => [],
        'all_year_levels' => true,
        'year_levels' => [],
        'lines' => [
            ['fee_id' => $fLine1, 'amount' => '5000.00', 'behavior' => 'Standard', 'programs' => null, 'year_levels' => null],
        ],
    ]]);
    if ($rV1['status'] !== 200) {
        throw new RuntimeException('Wave1 v1 draft failed: ' . json_encode($rV1));
    }
    $v1 = $rV1['body']['data'];
    $act1 = $kit->post('activate', ['fee_group_version_id' => $v1['fee_group_version_id'], 'data' => ['row_version' => $v1['row_version'], 'confirm' => true]]);
    if ($act1['status'] !== 200) {
        throw new RuntimeException('Wave1 v1 activate failed: ' . json_encode($act1));
    }

    // Create a fresh Student 3 for clean schedule billing + OR-03 credit + mid-term append
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (991003, 'S269910003', 'Cara Wave1', 'BSCS', '1', 'Enrolled')");
    $s3Id = (int) $pdo->lastInsertId();

    $writer = new PublishedScheduleBillingWriter($pdo, PublishedBillingTermResolver::fromPdo($pdo));
    $ctx3 = [
        'student_id' => $s3Id,
        'student_number' => 'S269910003',
        'full_name' => 'Cara Wave1',
        'academic_year' => '2026-2027',
        'semester' => '1st',
        'program_code' => 'BSCS',
        'year_level' => '1',
        'financially_eligible' => true,
        'eligibility_source' => 'synthetic',
        'metadata' => ['program_code_canonical' => true],
    ];
    $gen1 = $writer->generate($termId, $ctx3, 101);
    $b3Id = (int) ($gen1['billing_id'] ?? 0);
    $item3Id = (int) ($gen1['items'][0]['billing_item_id'] ?? 0);
    $atomicOutboxId = (int) ($gen1['notification_outbox_event_id'] ?? 0);
    $atomicOutboxRow = $atomicOutboxId > 0
        ? $pdo->query("SELECT status, event_type FROM service_event_outbox WHERE event_id = {$atomicOutboxId}")->fetch(PDO::FETCH_ASSOC)
        : false;
    p18hCheck(
        ($gen1['outcome'] ?? '') === 'ADDED'
            && $atomicOutboxId > 0
            && is_array($atomicOutboxRow)
            && ($atomicOutboxRow['status'] ?? '') === 'Pending'
            && ($atomicOutboxRow['event_type'] ?? '') === ServiceEventOutbox::EVENT_BILLING_NOTIFICATION,
        'HIGH-01 Live: PublishedScheduleBillingWriter::generate() atomically enqueues Pending service_event_outbox row in same tx'
    );

    // Post OR-03 CREDIT reducing 5000.00 -> 3000.00 using BillingCorrectionRequestService (also verifies HIGH-06 canonical lock order!)
    $corrSvc = new BillingCorrectionRequestService($pdo);
    $req = $corrSvc->submitAmountChange($item3Id, 101, 'Officer Wave1', '3000.00', 'Wave1 OR-03 scholarship discount', 'REF-W1-OR03', 'db:evidence_w1_001');
    $posted = $corrSvc->decideAndPost((int) $req['correction_request_id'], 102, 'Manager Wave1', 'Approve', 'Approved');
    p18hCheck(($posted['status'] ?? '') === 'Posted', 'HIGH-06 Live: BillingCorrectionRequestService::decideAndPost() succeeds with canonical students->billing->billing_items lock order');

    // Pay 3000.00 -> authoritative balance is 0.00 (Paid)
    $pdo->exec("INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, receipt_number, payment_status, payment_date, verified_at)
                VALUES ({$s3Id}, {$b3Id}, 101, 'Walk-in', 'Walk-in', 3000.00, 'Cash', 'W1-S3-1', 'OR-W1-S3-1', 'Verified', '2026-09-05', '2026-09-05 10:00:00')");
    $pS3 = (int) $pdo->lastInsertId();
    $allocSvc->allocatePayment($pS3, $s3Id, $b3Id, '3000.00', 'SPECIFIC_ITEM', $item3Id);

    // Now publish v2 schedule adding a 500.00 mid-term fee and append via PublishedScheduleBillingWriter
    $rV2 = $kit->post('create_draft', ['data' => [
        'academic_term_id' => $termId,
        'fee_catalog_group_id' => $grp['fee_catalog_group_id'],
        'reason' => 'Wave1 mid-term lab fee addition',
        'all_programs' => true,
        'programs' => [],
        'all_year_levels' => true,
        'year_levels' => [],
        'lines' => [
            ['fee_id' => $fLine1, 'amount' => '5000.00', 'behavior' => 'Standard', 'programs' => null, 'year_levels' => null],
            ['fee_id' => $fLine2, 'amount' => '500.00', 'behavior' => 'Standard', 'programs' => null, 'year_levels' => null],
        ],
    ]]);
    if ($rV2['status'] !== 200) {
        throw new RuntimeException('Wave1 v2 draft failed: ' . json_encode($rV2));
    }
    $v2 = $rV2['body']['data'];
    $act2 = $kit->post('activate', ['fee_group_version_id' => $v2['fee_group_version_id'], 'data' => ['row_version' => $v2['row_version'], 'confirm' => true]]);
    if ($act2['status'] !== 200) {
        throw new RuntimeException('Wave1 v2 activate failed: ' . json_encode($act2));
    }
    $gen2 = $writer->generate($termId, $ctx3, 101);
    $b3Row = $pdo->query("SELECT total_amount, remaining_balance, billing_status FROM billing WHERE billing_id = {$b3Id}")->fetch(PDO::FETCH_ASSOC);
    p18hCheck(
        ($gen2['outcome'] ?? '') === 'ADDED'
            && ($b3Row['remaining_balance'] ?? '') === '500.00'
            && ($b3Row['billing_status'] ?? '') === 'Partial',
        'HIGH-03 Live: Mid-term fee append on OR-03 adjusted billing writes exact remaining_balance=500.00 Partial (not corrupted 2500.00)'
    );

    // Test HIGH-01 small-bulk sync failure enqueues durable retry outbox rows for BOTH students
    $alwaysFailWh = new StudentPortalWebhookService(
        'https://student.bestlinksms2portal.com/webhook.php',
        str_repeat('z', 48),
        static fn(): array => ['status' => 502, 'body' => 'bad gw', 'error' => 'Simulated 502']
    );
    $smallBulkNotifier = new StudentBillingNotifier(
        $pdo,
        $alwaysFailWh,
        $corePdo,
        static fn(): array => ['ok' => true]
    );
    $sbRes = $smallBulkNotifier->notifyBulkBilledStudents([
        ['student_id' => $s1Id, 'billing_id' => $bCrit02, 'added_amount' => '100.00', 'remaining_balance' => '1000.00', 'fee_names' => ['Fee A']],
        ['student_id' => $s2Id, 'billing_id' => $bDisc, 'added_amount' => '100.00', 'remaining_balance' => '0.00', 'fee_names' => ['Fee A']],
    ], 988, '2026-2027 1st');
    $retryCount = (int) $pdo->query("SELECT COUNT(*) FROM service_event_outbox WHERE idempotency_key LIKE 'ready-run:988:student:%' AND status = 'Pending'")->fetchColumn();
    p18hCheck(
        ($sbRes['mode'] ?? '') === 'sync' && $retryCount === 2,
        'HIGH-01 Live: Small-bulk (<=3) webhook failure & short-circuit enqueues durable Pending retry outbox rows for ALL affected students'
    );

    // Test HIGH-01 ManagedBillingNotificationDispatcher marks Failed (not Sent) on webhook failure
    $pdo->exec("INSERT INTO billing_runs (academic_year, semester, status, initiated_by) VALUES ('2026-2027', '1st', 'Completed', 101)");
    $legacyRunId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO billing_run_assignments (run_id, student_id, student_number, student_full_name, enrollment_status, billing_id, notification_state)
                VALUES ({$legacyRunId}, {$s1Id}, 'S269910001', 'Ana Wave1', 'Enrolled', {$bCrit02}, 'Pending')");
    $pdo->exec("INSERT INTO billing_notification_outbox (run_id, student_id, billing_id, event_key, academic_year, semester, new_assessment_amount, term_remaining_balance, delivery_status)
                VALUES ({$legacyRunId}, {$s1Id}, {$bCrit02}, 'w1-managed-fail-1', '2026-2027', '1st', 100.00, 1000.00, 'Pending')");
    $managedDisp = new ManagedBillingNotificationDispatcher($pdo, 3, 0, 1, $smallBulkNotifier);
    $mdRes = $managedDisp->dispatchDue(1, $legacyRunId);
    $mdStatus = (string) $pdo->query("SELECT delivery_status FROM billing_notification_outbox WHERE event_key = 'w1-managed-fail-1'")->fetchColumn();
    p18hCheck(
        ($mdRes['failed'] ?? 0) === 1 && $mdStatus === 'Failed',
        'HIGH-01 Live: ManagedBillingNotificationDispatcher marks Failed (not premature Sent) when outbound webhook fails'
    );

    // ========================================================================
    // TEST 5 (HIGH-10): Base Production Schema + OR-03 Trigger Upgrade Migration
    // ========================================================================
    $basePdo->exec("INSERT IGNORE INTO fee_categories (category_id, category_name, priority_order, status) VALUES (2, 'Miscellaneous', 2, 'Active')");
    $basePdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES (2, 'Misc Fee', 1000.00, 1, 'Active')");
    $bfId = (int) $basePdo->lastInsertId();
    $basePdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (995001, 'S269950001', 'Base Trigger Student', 'BSCS', '1', 'Enrolled')");
    $bsId = (int) $basePdo->lastInsertId();
    $basePdo->exec("INSERT INTO billing (student_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status)
                    VALUES ({$bsId}, '2026-2027', '1st', 'Enrollment', 1000.00, 0.00, 0.00, 'Paid')");
    $bbId = (int) $basePdo->lastInsertId();
    $basePdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status)
                    VALUES ({$bbId}, {$bfId}, 'Misc Fee', 'Enrollment Assessment', 1000.00, 1000.00, 0.00, 'Paid')");
    $biId = (int) $basePdo->lastInsertId();

    // Post OR-03 DEBIT +500.00 (effective = 1500.00)
    $basePdo->exec("INSERT INTO billing_correction_requests (billing_item_id, billing_id, student_id, correction_type, fee_name_snapshot, original_amount, original_paid_amount, original_remaining_amount, original_item_status, requested_amount, requested_delta, reason, before_snapshot, requested_after_snapshot, correlation_id, status, requested_by, requested_by_name, approved_by, approved_by_name)
                    VALUES ({$biId}, {$bbId}, {$bsId}, 'AMOUNT_CHANGE', 'Misc Fee', 1000.00, 1000.00, 0.00, 'Paid', 1500.00, 500.00, 'Debit reopen', '{}', '{}', '22222222-2222-4222-8222-222222222201', 'Posted', 101, 'Off', 102, 'Mgr')");
    $bReqId = (int) $basePdo->lastInsertId();
    $basePdo->exec("INSERT INTO billing_adjustments (posting_group_key, correction_request_id, billing_item_id, billing_id, student_id, adjustment_type, amount, business_reference, evidence_reference, reason, requested_by, approved_by, posted_by, correlation_id)
                    VALUES ('" . hash('sha256', 'w1-h10-debit') . "', {$bReqId}, {$biId}, {$bbId}, {$bsId}, 'DEBIT', 500.00, 'OR03-H10', 'EV-H10', 'Debit reopen', 101, 102, 102, '22222222-2222-4222-8222-222222222202')");

    // Update paid_amount to 1500.00 (legitimate collection on OR-03 DEBIT-reopened item) -> MUST SUCCEED
    $basePdo->exec("UPDATE billing_items SET paid_amount = 1500.00 WHERE billing_item_id = {$biId}");
    $afterDebitRow = $basePdo->query("SELECT paid_amount, remaining_amount, status FROM billing_items WHERE billing_item_id = {$biId}")->fetch(PDO::FETCH_ASSOC);
    p18hCheck(
        ($afterDebitRow['paid_amount'] ?? '') === '1500.00'
            && ($afterDebitRow['remaining_amount'] ?? '') === '0.00'
            && ($afterDebitRow['status'] ?? '') === 'Paid',
        'HIGH-10 Live: Upgraded before_billing_items_update trigger on payment_db-05 allows 1500.00 collection after +500.00 OR-03 DEBIT'
    );

    // Attempt over-allocation to 1501.00 -> MUST still be blocked with SQLSTATE 45000
    $triggerBlockedOver = false;
    try {
        $basePdo->exec("UPDATE billing_items SET paid_amount = 1501.00 WHERE billing_item_id = {$biId}");
    } catch (PDOException $e) {
        $triggerBlockedOver = ($e->getCode() === '45000');
    }
    p18hCheck($triggerBlockedOver, 'HIGH-10 Live: Upgraded before_billing_items_update trigger still blocks over-allocation (1501.00 > 1500.00) with SQLSTATE 45000');
} finally {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (isset($basePdo) && $basePdo instanceof PDO && $basePdo->inTransaction()) {
        $basePdo->rollBack();
    }
    $allocSvc = $creditReqSvc = $noCoreNotifier = $noCoreDisp = $partialNotifier = $partialDisp = $writer = $corrSvc = $smallBulkNotifier = $managedDisp = $outbox = null;
    $pdo = null;
    $corePdo = null;
    $basePdo = null;
    foreach ([$payDb, $coreDb, $baseDb] as $dbName) {
        try {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        } catch (Throwable) {
        }
    }
}

echo "Phase 18H Billing Hardening Wave 1 Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
