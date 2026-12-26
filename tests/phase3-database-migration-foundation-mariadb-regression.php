<?php
declare(strict_types=1);

/**
 * Phase 3 (Database Migration Foundation) TDD MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. `FinancialControlTotals`: captures all 13 Core + 97 Payment table counts + exact integer-centavo
 *     financial totals (zero PHP float) + deterministic SHA-256 user identity digest.
 *  2. `FinancialControlTotals::compareSnapshots()`: passes on identical totals and BLOCKS cutover
 *     on a 1-centavo (₱0.01) deviation or row-count drop.
 *  3. `LegacyAnomalyAuditor`: strictly read-only detection of unlinked legacy billing items,
 *     historical discounts, allocation-vs-paid mismatches (BLOCKER), missing verified_at (WARNING),
 *     and duplicate HelloMoney references (Allow+Flag) without modifying any source rows.
 *  4. `ServiceDataMigrator`: production-DB target safety guard, idempotent per-service table copy,
 *     exact count + SHA-256 row-digest parity verification across MariaDB schemas.
 *  5. `scripts/db-migration-reconcile.php` CLI presence & contract.
 *
 * Runs strictly on disposable MariaDB 11.8.8 schemas (`p3_mig_core_test`, `p3_mig_pay_test`,
 * `p3_mig_target_notif_test`), all dropped cleanly in `finally`.
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p3Assert(bool $cond, string $label): void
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

$required = [
    'database/migration-foundation/FinancialControlTotals.php',
    'database/migration-foundation/LegacyAnomalyAuditor.php',
    'database/migration-foundation/ServiceDataMigrator.php',
    'scripts/db-migration-reconcile.php',
];
$missing = [];
foreach ($required as $rel) {
    $ok = is_file($root . '/' . $rel);
    p3Assert($ok, "File exists: {$rel}");
    if (!$ok) {
        $missing[] = $rel;
    }
}

if ($missing !== []) {
    echo "\nPhase 3 Migration Foundation RED Summary: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once $root . '/modules/payment/includes/PaymentMoney.php';
require_once $root . '/database/migration-foundation/FinancialControlTotals.php';
require_once $root . '/database/migration-foundation/LegacyAnomalyAuditor.php';
require_once $root . '/database/migration-foundation/ServiceDataMigrator.php';

// No-float static hygiene check on FinancialControlTotals.php
$totalsSrc = (string) file_get_contents($root . '/database/migration-foundation/FinancialControlTotals.php');
p3Assert(!preg_match('/\b(floatval|\(float\)|\(double\))\b/i', $totalsSrc), 'FinancialControlTotals.php uses zero PHP float casts');

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: Live MariaDB Phase 3 tests skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit($fail === 0 ? 77 : 1);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
$srv = academicTestServer();
$coreDb = 'p3_mig_core_test';
$payDb = 'p3_mig_pay_test';
$targetNotifDb = 'p3_mig_target_notif_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$importSql = static function (string $dbName, string $sqlPath) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        $srv['port'],
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($dbName),
        $sqlPath
    );
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('SQL import failed (' . basename($sqlPath) . '): ' . implode("\n", array_slice($out, 0, 10)));
    }
};

try {
    foreach ([$coreDb, $payDb, $targetNotifDb] as $db) {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$db}`");
        $rootPdo->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    $importSql($coreDb, $root . '/database/pms_core_schema.sql');
    $importSql($payDb, $root . '/modules/payment/database/staging_payment_schema.sql');

    $corePdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb), $srv['user'], $srv['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $payPdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb), $srv['user'], $srv['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $targetNotifPdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $targetNotifDb), $srv['user'], $srv['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    // Seed Core user + Payment realistic legacy + active records
    $corePdo->prepare("INSERT INTO users (id, username, email, password_hash, full_name, role_key, status) VALUES (501, 'p3_officer', 'p3@bcp.edu.ph', ?, 'Phase 3 Officer', 'accounting_officer', 'active')")
        ->execute([password_hash('Phase3Pass!2026', PASSWORD_BCRYPT)]);

    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (801, 501, '2026-8001', 'Student Preservation', 'BSIT', '2', 'Enrolled')");
    $payPdo->exec("INSERT INTO fee_categories (category_id, category_name) VALUES (1, 'Academic')");
    $payPdo->exec("INSERT INTO fees (fee_id, category_id, fee_name, default_amount) VALUES (10, 1, 'Legacy Tuition', '1500.00')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (201, 801, 'Assessment', '2026-2027', '1st', '1500.00', '100.00', '400.00', 'Partial')");
    // Legacy billing item (fee_group_version_id IS NULL) seeded with 100.00 pre-existing paid_amount;
    // inserting 900.00 allocation triggers paid_amount -> 1000.00 (<= 1500.00), reproducing a 100.00 legacy mismatch!
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_group_version_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (301, 201, 10, NULL, 'Legacy Tuition', 'legacy_seed', '1500.00', '100.00', '1400.00', 'Partial')");
    // Verified walk-in payment missing verified_at -> anomaly detector MUST flag WARNING
    $payPdo->exec("INSERT INTO payments (payment_id, student_id, billing_id, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date, verified_at) VALUES (401, 801, 201, 'Walk-in', 'Walk-in', '900.00', 'Cash', 'REF-P3-401', 'Verified', '2026-12-18', NULL)");
    $payPdo->exec("INSERT INTO payment_allocations (allocation_id, payment_id, billing_item_id, allocated_amount) VALUES (501, 401, 301, '900.00')");
    // Credit deposit
    $payPdo->exec("INSERT INTO student_credit_ledger (idempotency_key, student_id, entry_type, source_type, amount, reference_number, reason, actor_user_id, correlation_id) VALUES ('p3-cred-1', 801, 'CREDIT_DEPOSIT', 'OVERPAYMENT', '50.25', 'CR-P3-1', 'Test credit', 501, '550e8400-e29b-41d4-a716-446655440000')");
    // OR sequence + notifications for per-service migration test
    $payPdo->exec("INSERT INTO official_receipt_sequences (sequence_key, next_number) VALUES ('OR-2026', 1042)");
    $payPdo->exec("INSERT INTO payment_notifications (notification_id, recipient_user_id, event_key, title, body, target_url) VALUES (701, 501, 'p3:evt:1', 'Notice 1', 'Body 1', '/n1'), (702, 501, 'p3:evt:2', 'Notice 2', 'Body 2', '/n2')");
    // Duplicate HelloMoney concerns (Allow+Flag)
    $payPdo->exec("INSERT INTO payment_concerns (concern_id, student_id, receipt_path, verification_status, ocr_status) VALUES (601, 801, 'p/1.png', 'Pending', 'Not Scanned'), (602, 801, 'p/2.png', 'Pending', 'Not Scanned')");
    $payPdo->exec("INSERT INTO payment_concern_workflows (concern_id, student_number_snapshot, concern_category, hellomoney_reference, claimed_payment_date, claimed_amount, concern_description, workflow_status) VALUES (601, '2026-8001', 'Payment Not Reflected', 'HM-DUP-999', '2026-12-18', '900.00', 'First', 'Submitted'), (602, '2026-8001', 'Duplicate Payment', 'HM-DUP-999', '2026-12-18', '900.00', 'Second', 'Submitted')");

    // 1. Capture Stage 1 Centavo-Exact Control Totals
    $totals = new FinancialControlTotals($corePdo, $payPdo);
    $snap1 = $totals->capture();
    p3Assert(count($snap1['core_table_counts']) === 13, 'Captured exact row counts for all 13 Core tables');
    p3Assert(count($snap1['payment_table_counts']) === 98, 'Captured exact row counts for all 98 Payment tables');
    p3Assert($snap1['financial_centavos']['billing_total_amount'] === 150000, 'billing.total_amount captured as exact 150000 centavos');
    p3Assert($snap1['financial_centavos']['billing_discount_amount'] === 10000, 'billing.discount_amount captured as exact 10000 centavos');
    p3Assert($snap1['financial_centavos']['payments_verified_amount'] === 90000, 'payments Verified amount captured as exact 90000 centavos');
    p3Assert($snap1['financial_centavos']['payment_allocations_amount'] === 90000, 'payment_allocations sum captured as exact 90000 centavos');
    p3Assert($snap1['financial_centavos']['student_credit_net_balance'] === 5025, 'student_credit_ledger net balance captured as exact 5025 centavos');
    p3Assert(($snap1['official_receipt_sequences']['OR-2026'] ?? 0) === 1042, 'official_receipt_sequences next_number captured accurately');
    p3Assert(preg_match('/^[a-f0-9]{64}$/', (string) ($snap1['digests']['users_sha256'] ?? '')) === 1, 'users deterministic SHA-256 digest captured');

    // 2. Parity Gate: identical passes, 1-centavo (₱0.01) deviation BLOCKS!
    $parityOk = FinancialControlTotals::compareSnapshots($snap1, $snap1);
    p3Assert($parityOk['parity_passed'] === true && $parityOk['discrepancies'] === [], 'Identical snapshots pass centavo-exact parity gate');

    $tampered = $snap1;
    $tampered['financial_centavos']['payment_allocations_amount'] = 90001; // +₱0.01 deviation
    $parityFail = FinancialControlTotals::compareSnapshots($snap1, $tampered);
    p3Assert($parityFail['parity_passed'] === false && count($parityFail['discrepancies']) === 1, '1-centavo (₱0.01) deviation BLOCKS migration cutover');

    // 3. Stage 2 Legacy Anomaly Auditor (strictly read-only!)
    $auditor = new LegacyAnomalyAuditor($payPdo);
    $report = $auditor->audit();
    p3Assert($report['anomalies']['unlinked_legacy_billing_items']['count'] === 1, 'Detects 1 unlinked legacy billing item (INFO_PRESERVE_READONLY)');
    p3Assert($report['anomalies']['historical_discounts']['count'] === 1, 'Detects 1 historical discount billing row (INFO_PRESERVE_READONLY)');
    p3Assert($report['anomalies']['allocation_paid_mismatches']['count'] === 1 && $report['anomalies']['allocation_paid_mismatches']['severity'] === 'BLOCKER', 'Detects 1 allocation-vs-paid_amount mismatch as BLOCKER');
    p3Assert($report['anomalies']['verified_payments_missing_verified_at']['count'] === 1 && $report['anomalies']['verified_payments_missing_verified_at']['severity'] === 'WARNING', 'Detects 1 verified payment missing verified_at as WARNING');
    p3Assert($report['anomalies']['duplicate_hellomoney_references']['count'] === 1, 'Detects 1 duplicate HelloMoney reference group (Allow+Flag)');
    p3Assert($report['has_blockers'] === true, 'Report marks has_blockers=true when BLOCKER anomaly exists');

    // Verify auditor mutated ZERO rows
    $snapAfterAudit = $totals->capture();
    p3Assert(FinancialControlTotals::compareSnapshots($snap1, $snapAfterAudit)['parity_passed'] === true, 'LegacyAnomalyAuditor is 100% read-only (zero rows mutated)');

    // 4. Stage 3 ServiceDataMigrator: production guard + idempotent copy + SHA-256 parity
    $migrator = new ServiceDataMigrator();
    $prodBlocked = false;
    try {
        $migrator->copyAndVerify($payPdo, $targetNotifPdo, ['payment_notifications'], 'payment_db', false);
    } catch (InvalidArgumentException $e) {
        $prodBlocked = str_contains($e->getMessage(), 'REFUSED');
    }
    p3Assert($prodBlocked, 'ServiceDataMigrator refuses protected production target database name payment_db');

    // Create target service schema table from source SHOW CREATE TABLE
    $ddl = (string) $payPdo->query('SHOW CREATE TABLE `payment_notifications`')->fetch(PDO::FETCH_NUM)[1];
    $targetNotifPdo->exec($ddl);

    $mig1 = $migrator->copyAndVerify($payPdo, $targetNotifPdo, ['payment_notifications'], $targetNotifDb);
    p3Assert($mig1['parity_passed'] === true, 'Per-service migration of payment_notifications passes count + SHA-256 digest parity');
    p3Assert($mig1['tables']['payment_notifications']['source_count'] === 2 && $mig1['tables']['payment_notifications']['target_count'] === 2, 'Copied exact 2 notification rows');
    p3Assert($mig1['tables']['payment_notifications']['source_sha256'] === $mig1['tables']['payment_notifications']['target_sha256'], 'Source and target SHA-256 row digests match byte-for-byte');

    // Re-run migration -> 100% idempotent!
    $mig2 = $migrator->copyAndVerify($payPdo, $targetNotifPdo, ['payment_notifications'], $targetNotifDb);
    p3Assert($mig2['parity_passed'] === true && $mig2['tables']['payment_notifications']['rows_inserted'] === 0, 'Repeat migration is 100% idempotent (0 duplicate rows inserted)');

    echo "\nPhase 3 Database Migration Foundation MariaDB 11.8.8 Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    foreach ([$coreDb, $payDb, $targetNotifDb] as $db) {
        try {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$db}`");
        } catch (Throwable) {
        }
    }
}
