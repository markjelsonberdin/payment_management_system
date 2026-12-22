<?php
declare(strict_types=1);

/**
 * Phase 1 (P1-07) Live MariaDB 11.8.8 Least-Privilege Enforcement Regression Suite:
 *
 * Applies `database/migrations/d4-ten-service-db-users.sql` (rewritten to isolated disposable
 * test schemas `p1_d4_core_test` / `p1_d4_pay_test` and test accounts `p1_t_*`) on MariaDB 11.8.8
 * and verifies BOTH positive (owned table allowed) and negative (cross-service write & DDL denied)
 * enforcement directly at the database engine level!
 *
 * Cleans up all temporary test users and disposable test schemas in `finally`.
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

$root = dirname(__DIR__);
$srv = academicTestServer();
$pass = 0;
$fail = 0;

function p1PrivAssert(bool $cond, string $label): void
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

$coreDb = 'p1_d4_core_test';
$payDb = 'p1_d4_pay_test';
$secret = 'P1_Test_Secret_987654321!';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$userMap = [
    'svc_deploy_ddl' => 'p1_t_deploy_ddl',
    'svc_identity' => 'p1_t_identity',
    'svc_fee_catalogue' => 'p1_t_fee_cat',
    'svc_financial_core' => 'p1_t_fin_core',
    'svc_cashier' => 'p1_t_cashier',
    'svc_gateway' => 'p1_t_gateway',
    'svc_evidence' => 'p1_t_evidence',
    'svc_notification' => 'p1_t_notif',
    'svc_reporting' => 'p1_t_report',
    'svc_audit' => 'p1_t_audit',
];

$runSqlFile = static function (string $dbName, string $sqlPath) use ($srv): void {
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
    exec($cmd, $out, $code);
    if ($code !== 0) {
        throw new RuntimeException('SQL import failed (' . basename($sqlPath) . '): ' . implode("\n", array_slice($out, 0, 10)));
    }
};

$connectAs = static function (string $user, string $db) use ($srv, $secret): PDO {
    return new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $db),
        $user,
        $secret,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
};

$expectDenied = static function (callable $fn, string $label): void {
    try {
        $fn();
        p1PrivAssert(false, $label . ' (UNEXPECTEDLY SUCCEEDED)');
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        $isPermDenied = str_contains($msg, 'command denied') || str_contains($msg, 'Access denied') || str_contains($msg, '1142') || str_contains($msg, '1044');
        p1PrivAssert($isPermDenied, $label . ' [denied: ' . substr($msg, 0, 80) . ']');
    }
};

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("CREATE DATABASE `{$coreDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $runSqlFile($coreDb, $root . '/database/pms_core_schema.sql');
    $runSqlFile($payDb, $root . '/modules/payment/database/staging_payment_schema.sql');

    // Rewrite d4-ten-service-db-users.sql for isolated test schemas & temporary localhost accounts
    $template = (string) file_get_contents($root . '/database/migrations/d4-ten-service-db-users.sql');
    $rewritten = str_replace(
        ['`pms_core_db`', '`payment_db`', "@'%'"],
        ["`{$coreDb}`", "`{$payDb}`", "@'127.0.0.1'"],
        $template
    );
    foreach ($userMap as $orig => $tmpUser) {
        $rewritten = str_replace("'{$orig}'", "'{$tmpUser}'", $rewritten);
    }
    $rewritten = preg_replace("/IDENTIFIED BY 'CHANGE_ME_[^']+'/i", "IDENTIFIED BY '{$secret}'", $rewritten);

    // Execute every statement cleanly against MariaDB 11.8.8
    $stmtCount = 0;
    foreach (explode(';', $rewritten) as $rawStmt) {
        $clean = trim((string) preg_replace('/^\s*--.*$/m', '', $rawStmt));
        if ($clean === '') {
            continue;
        }
        $rootPdo->exec($clean);
        $stmtCount++;
    }
    p1PrivAssert($stmtCount >= 120, "Executed all {$stmtCount} SQL statements from d4-ten-service-db-users.sql cleanly on MariaDB 11.8.8");

    // 1. svc_reporting: CAN SELECT payments, DENIED INSERT into payments, DENIED DDL
    $repPdo = $connectAs($userMap['svc_reporting'], $payDb);
    p1PrivAssert($repPdo->query('SELECT COUNT(*) FROM payments')->fetchColumn() !== false, 'svc_reporting can SELECT payments');
    $expectDenied(
        static fn() => $repPdo->exec("INSERT INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (1, 'bad', 'bad', 'bad', '/test')"),
        'svc_reporting denied INSERT on payment_notifications'
    );
    $expectDenied(
        static fn() => $repPdo->exec('DROP TABLE payments'),
        'svc_reporting denied DROP TABLE payments'
    );

    // 2. svc_notification: CAN INSERT payment_notifications, DENIED INSERT/UPDATE on payments (V-01!), DENIED ALTER TABLE
    $notifPdo = $connectAs($userMap['svc_notification'], $payDb);
    $notifPdo->exec("INSERT INTO payment_notifications (recipient_user_id, event_key, title, body, target_url) VALUES (999, 'p1-d4-test', 'Test', 'Allowed', '/test')");
    p1PrivAssert(true, 'svc_notification can INSERT into owned payment_notifications');
    $expectDenied(
        static fn() => $notifPdo->exec('SELECT COUNT(*) FROM payments'),
        'svc_notification denied SELECT on unowned payments table'
    );
    $expectDenied(
        static fn() => $notifPdo->exec("DELETE FROM payment_notifications WHERE event_key = 'p1-d4-test'"),
        'svc_notification denied DELETE on payment_notifications'
    );
    $expectDenied(
        static fn() => $notifPdo->exec('ALTER TABLE payment_notifications ADD COLUMN rogue INT'),
        'svc_notification denied ALTER TABLE (zero runtime DDL)'
    );

    // 3. svc_cashier: CAN SELECT official_receipt_sequences, DENIED write to payments (V-01!)
    $cashPdo = $connectAs($userMap['svc_cashier'], $payDb);
    p1PrivAssert($cashPdo->query('SELECT COUNT(*) FROM official_receipt_sequences')->fetchColumn() !== false, 'svc_cashier can SELECT owned official_receipt_sequences');
    $expectDenied(
        static fn() => $cashPdo->exec('SELECT COUNT(*) FROM payments'),
        'svc_cashier denied direct access to payments (must call Financial Core contract per V-01)'
    );

    // 4. svc_financial_core: CAN SELECT payments, DENIED UPDATE/DELETE on append-only payment_posting_keys, DENIED DROP
    $finPdo = $connectAs($userMap['svc_financial_core'], $payDb);
    p1PrivAssert($finPdo->query('SELECT COUNT(*) FROM payments')->fetchColumn() !== false, 'svc_financial_core can SELECT owned payments');
    $expectDenied(
        static fn() => $finPdo->exec('DELETE FROM payment_posting_keys'),
        'svc_financial_core denied DELETE on append-only payment_posting_keys'
    );
    $expectDenied(
        static fn() => $finPdo->exec('DROP TABLE payments'),
        'svc_financial_core denied DROP TABLE (zero runtime DDL)'
    );

    // 5. svc_identity: CAN SELECT roles on coreDb, DENIED paymentDb access
    $idPdo = $connectAs($userMap['svc_identity'], $coreDb);
    p1PrivAssert($idPdo->query('SELECT COUNT(*) FROM roles')->fetchColumn() !== false, 'svc_identity can SELECT owned pms_core_db.roles');
    $expectDenied(
        static fn() => $idPdo->exec("SELECT COUNT(*) FROM `{$payDb}`.`payments`"),
        'svc_identity denied cross-database access to payment_db.payments'
    );

    echo "\nPhase 1 (P1-07) Live MariaDB 11.8.8 Privilege Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    foreach ($userMap as $tmpUser) {
        try {
            $rootPdo->exec("DROP USER IF EXISTS '{$tmpUser}'@'127.0.0.1'");
        } catch (Throwable) {
        }
    }
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
        $rootPdo->exec('FLUSH PRIVILEGES');
    } catch (Throwable) {
    }
}
