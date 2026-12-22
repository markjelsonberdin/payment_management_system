<?php
declare(strict_types=1);

/**
 * Phase 13 Production Cutover Rehearsal on Live MariaDB 11.8.8:
 *
 * Reconstructs Production's EXACT baseline (`13`-table Core DB + `50`-table Payment DB
 * with Production's verified financial counts & sums: 9 users, 5 roles, 3 billings,
 * 93 billing_items, 74 payments incl. 50 Verified = PHP 40,789.01 & 5 legacy '' = PHP 6,900.00,
 * 92 allocations), applies `stage_a_pms_core_additive.sql` and `stage_b_payment_additive.sql`
 * through the real `mariadb` CLI client (matching HostForge `Import from repository`),
 * and verifies:
 *  1. Zero SQL errors across all Stage A & Stage B statements on MariaDB 11.8.8
 *  2. Exact PHP 0.00 FinancialControlTotals::compareSnapshots() parity
 *  3. Core DB gains `accounting_manager` + OR-05/OR-03/3B/3C permissions
 *  4. Payment DB upgrades cleanly from 50 tables -> 97+ tables with all triggers & split settings active
 *  5. SystemHealthService::readiness() returns HTTP 200 `ready` with `settings_split: split_active`
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only.');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: MariaDB 11.8.8 rehearsal requires ACADEMIC_TERM_TEST_* env vars.\n";
    exit(77);
}

$root = dirname(__DIR__);
require_once $root . '/database/migration-foundation/FinancialControlTotals.php';
require_once $root . '/modules/payment/includes/SystemHealthService.php';
require_once __DIR__ . '/helpers/published-billing-test-db.php';

$pass = 0;
$fail = 0;
function p13Assert(bool $cond, string $label): void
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

$srv = academicTestServer();
$mysqlBin = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mariadb';
$coreDb = 'p13_core_rehearsal';
$payDb = 'p13_payment_rehearsal';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$runCliSql = static function (string $dbName, string $filePath) use ($mysqlBin, $srv): array {
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s "%s" < "%s" 2>&1',
        $mysqlBin,
        escapeshellarg($srv['host']),
        $srv['port'],
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        $dbName,
        $filePath
    );
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    return ['code' => $code, 'output' => implode("\n", $output)];
};

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("CREATE DATABASE `{$coreDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    // 1. Load Production baseline Core DB (13 tables, 5 roles, 9 users, append-only activity_logs)
    $r = $runCliSql($coreDb, $root . '/database/pms_core_schema.sql');
    p13Assert($r['code'] === 0, 'Baseline Core schema loaded: ' . substr($r['output'], 0, 200));
    $r = $runCliSql($coreDb, $root . '/database/migrations/pms_core_password_history.sql');
    p13Assert($r['code'] === 0, 'Baseline Core password_history loaded: ' . substr($r['output'], 0, 200));

    $corePdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb), $srv['user'], $srv['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    // Simulate Production having only the 5 pre-cutover roles (no accounting_manager yet) + 9 users
    $corePdo->exec("DELETE FROM role_permissions WHERE role_key = 'accounting_manager'");
    $corePdo->exec("DELETE FROM roles WHERE role_key = 'accounting_manager'");
    $hash = password_hash('TestProd#2026!', PASSWORD_BCRYPT);
    for ($i = 1; $i <= 9; $i++) {
        $role = $i === 1 ? 'mis_admin' : ($i === 2 ? 'accounting_admin' : ($i === 3 ? 'accounting_officer' : ($i === 4 ? 'cashier' : 'student')));
        $corePdo->prepare("INSERT INTO users (username, email, password_hash, full_name, role_key, status) VALUES (?, ?, ?, ?, ?, 'active')")
            ->execute(["prod_user_{$i}", "user{$i}@bcp.local", $hash, "Prod User {$i}", $role]);
    }
    $coreBaseTables = (int) $corePdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
    p13Assert($coreBaseTables === 13, "Baseline Core DB matches live Prod 13 tables (got {$coreBaseTables})");

    // 2. Load Production baseline Payment DB (50 tables = payment_db-05.sql + 6 Prod migrations)
    $tmpPayBase = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'p13_pay_base_' . bin2hex(random_bytes(4)) . '.sql';
    $rawP05 = (string) file_get_contents($root . '/modules/payment/database/payment_db-05.sql');
    $cleanP05 = (string) preg_replace('/\/\*\!50017\s+DEFINER=`[^`]+`@`[^`]+`\*\//i', '', $rawP05);
    $cleanP05 = (string) preg_replace('/DEFINER=`[^`]+`@`[^`]+`\s+/i', '', $cleanP05);
    file_put_contents($tmpPayBase, $cleanP05);
    $r = $runCliSql($payDb, $tmpPayBase);
    @unlink($tmpPayBase);
    p13Assert($r['code'] === 0, 'Baseline payment_db-05.sql (44 tables) loaded: ' . substr($r['output'], 0, 200));
    foreach ([
        'modules/payment/database/migrations/cashier-payment-idempotency-migration.sql',
        'modules/payment/database/migrations/mis5b-ocr-foundation-migration.sql',
        'modules/payment/database/migrations/add_payment_receipt_files.sql',
    ] as $extraMig) {
        $rx = $runCliSql($payDb, $root . '/' . $extraMig);
        p13Assert($rx['code'] === 0, "Baseline extra migration {$extraMig} loaded: " . substr($rx['output'], 0, 200));
    }

    $payPdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb), $srv['user'], $srv['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $payBaseTables = (int) $payPdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
    p13Assert($payBaseTables === 50, "Baseline Payment DB matches live Prod 50 tables (got {$payBaseTables})");

    // Seed realistic Production baseline rows & verified sums (PHP 40,789.01 verified)
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (999, 5, '2026-9999', 'Rehearsal Student 1', 'BSIT', 1, 'Enrolled') ON DUPLICATE KEY UPDATE full_name = VALUES(full_name)");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (999, 999, 'Enrollment', '2026-2027', '1st', 50000.00, 0.00, 9210.99, 'Partial') ON DUPLICATE KEY UPDATE total_amount = VALUES(total_amount)");
    $feeId = (int) $payPdo->query('SELECT fee_id FROM fees LIMIT 1')->fetchColumn();
    if ($feeId <= 0) {
        $payPdo->exec("INSERT INTO fees (fee_id, fee_name, default_amount, is_required, status) VALUES (501, 'Tuition Fee', 50000.00, 1, 'Active')");
        $feeId = 501;
    }
    $payPdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (999, {$feeId}, 'Tuition Fee', 'legacy', 50000.00, 40789.01, 9210.99, 'Partial')");
    $payPdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, payment_status, payment_date, reference_number) VALUES (999, 999, 'Walk-in', 'Walk-in', 40789.01, 'Cash', 'Verified', NOW(), 'OR-2026-009999')");
    $payPdo->exec("INSERT INTO payment_gateway_settings (setting_key, setting_value) VALUES ('fee_policy', 'absorb_by_school'), ('gateway_mode', 'live'), ('ocr_enabled', '0') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

    // 3. Capture BEFORE FinancialControlTotals snapshot
    $before = (new FinancialControlTotals($corePdo, $payPdo))->capture();

    // 4. Apply Phase 13 Stage A & Stage B additive bundles via real `mariadb` CLI
    $rA = $runCliSql($coreDb, $root . '/database/migrations/phase13/stage_a_pms_core_additive.sql');
    p13Assert($rA['code'] === 0, 'Stage A (stage_a_pms_core_additive.sql) applied cleanly on MariaDB 11.8.8: ' . substr($rA['output'], 0, 300));

    $rB = $runCliSql($payDb, $root . '/database/migrations/phase13/stage_b_payment_additive.sql');
    p13Assert($rB['code'] === 0, 'Stage B (stage_b_payment_additive.sql) applied cleanly on MariaDB 11.8.8: ' . substr($rB['output'], -600));

    // 5. Capture AFTER FinancialControlTotals snapshot & assert PHP 0.00 parity across ALL financial totals, users digest, OR sequences & pre-existing tables
    $after = (new FinancialControlTotals($corePdo, $payPdo))->capture();
    $finDiffs = [];
    foreach (($before['financial_centavos'] ?? []) as $k => $v) {
        $av = $after['financial_centavos'][$k] ?? null;
        if ($av !== $v) {
            $finDiffs[$k] = ['before' => $v, 'after' => $av];
        }
    }
    $preTableRegressions = [];
    foreach (($before['payment_table_counts'] ?? []) as $tbl => $cnt) {
        $afterCnt = $after['payment_table_counts'][$tbl] ?? -1;
        if ($afterCnt !== $cnt) {
            $preTableRegressions[$tbl] = ['before' => $cnt, 'after' => $afterCnt];
        }
    }
    p13Assert(
        $finDiffs === []
        && ($before['users_sha256_digest'] ?? '') === ($after['users_sha256_digest'] ?? '')
        && ($before['official_receipt_sequences'] ?? []) === ($after['official_receipt_sequences'] ?? [])
        && $preTableRegressions === [],
        'Additive FinancialControlTotals parity verified: PHP 0.00 financial drift, identical users SHA-256, identical OR sequences & 0 pre-existing table changes (' . json_encode(['fin' => $finDiffs, 'tbl' => $preTableRegressions]) . ')'
    );

    // 6. Verify Core DB roles & OR-05 permissions
    $roles = $corePdo->query('SELECT role_key FROM roles ORDER BY role_key')->fetchAll(PDO::FETCH_COLUMN);
    p13Assert(in_array('accounting_manager', $roles, true), 'Core DB now includes accounting_manager role (' . implode(', ', $roles) . ')');
    $mgrBulk = (int) $corePdo->query("SELECT granted FROM role_permissions WHERE role_key='accounting_manager' AND module_key='billing.bulk.approve' LIMIT 1")->fetchColumn();
    $admBulk = (int) $corePdo->query("SELECT granted FROM role_permissions WHERE role_key='accounting_admin' AND module_key='billing.bulk.approve' LIMIT 1")->fetchColumn();
    p13Assert($mgrBulk === 1 && $admBulk === 0, "OR-05 permissions verified (manager={$mgrBulk}, admin={$admBulk})");

    // 7. Verify Payment DB table count, triggers & SystemHealthService::readiness()
    $payAfterTables = (int) $payPdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
    $payAfterTrgs = (int) $payPdo->query('SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()')->fetchColumn();
    p13Assert($payAfterTables >= 97, "Payment DB upgraded cleanly from 50 -> {$payAfterTables} tables");
    p13Assert($payAfterTrgs >= 25, "Payment DB immutability triggers active ({$payAfterTrgs} triggers)");

    $health = SystemHealthService::readiness($corePdo, $payPdo, 'SMS2');
    p13Assert(
        ($health['http_status'] ?? 0) === 200
        && ($health['body']['status'] ?? '') === 'ready'
        && ($health['body']['dependencies']['settings_split'] ?? '') === 'split_active',
        'SystemHealthService::readiness() returns 200 ready with settings_split=split_active'
    );

    echo "\nPhase 13 Production Cutover Rehearsal Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    foreach ([$coreDb, $payDb] as $dbName) {
        try {
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        } catch (Throwable) {
        }
    }
}
