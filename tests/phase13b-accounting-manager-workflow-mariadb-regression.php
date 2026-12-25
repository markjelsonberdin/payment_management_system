<?php
declare(strict_types=1);

/**
 * Phase 13B Task 1 Live MariaDB 11.8.8 Regression Test:
 * Cross-Portal Staff Notification Helpers (PaymentNotificationService)
 *
 * Runs strictly on disposable schemas `p13b_core_test` and `p13b_pay_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_USER is not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentNotificationService.php';

$pass = 0;
function p13bAssert(bool $cond, string $label): void
{
    global $pass;
    if (!$cond) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    $pass++;
    echo "[PASS] {$label}\n";
}

$srv = academicTestServer();
$coreDb = 'p13b_core_test';
$payDb = 'p13b_pay_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    academicTestPdoOptions()
);
academicTestApplySession($rootPdo);

$importSql = static function (string $dbName, string $sqlPath) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%s --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        escapeshellarg($srv['port']),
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
    foreach ([$coreDb, $payDb] as $db) {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$db}`");
        $rootPdo->exec("CREATE DATABASE `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    $importSql($coreDb, ROOT_PATH . '/database/pms_core_schema.sql');
    $importSql($payDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    $corePdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($corePdo);

    $payPdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($payPdo);

    $ver = (string) $payPdo->query('SELECT VERSION()')->fetchColumn();
    echo "Phase 13B Task 1 MariaDB Regression: ver={$ver}\n";

    // Seed 2 active accounting_manager, 1 inactive accounting_manager, 1 accounting_officer, 1 cashier
    $pwHash = password_hash('TestPass!2026', PASSWORD_BCRYPT);
    $insertUser = $corePdo->prepare(
        'INSERT INTO users (id, username, email, password_hash, full_name, role_key, status) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $mgr1Id = 101;
    $mgr2Id = 102;
    $inactiveMgrId = 103;
    $officerId = 104;
    $cashierUserId = 105;

    $insertUser->execute([$mgr1Id, 'p13b_mgr1', 'mgr1@bcp.test', $pwHash, 'Active Manager 1', 'accounting_manager', 'active']);
    $insertUser->execute([$mgr2Id, 'p13b_mgr2', 'mgr2@bcp.test', $pwHash, 'Active Manager 2', 'accounting_manager', 'active']);
    $insertUser->execute([$inactiveMgrId, 'p13b_mgr_inactive', 'mgr3@bcp.test', $pwHash, 'Inactive Manager', 'accounting_manager', 'inactive']);
    $insertUser->execute([$officerId, 'p13b_officer', 'officer@bcp.test', $pwHash, 'Accounting Officer', 'accounting_officer', 'active']);
    $insertUser->execute([$cashierUserId, 'p13b_cashier', 'cashier@bcp.test', $pwHash, 'Cashier User', 'cashier', 'active']);

    $svc = new PaymentNotificationService($payPdo);

    // 1. notifyAccountingManagers targets only active accounting_manager users
    $sentCount = $svc->notifyAccountingManagers(
        'mgr-void-submit:42',
        'Cashier Void Request #42',
        'Cashier requested PHP 250.00 void.',
        '/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders',
        $corePdo
    );
    p13bAssert($sentCount === 2, 'notifyAccountingManagers returns 2 for 2 active accounting managers');

    $rows = $payPdo->query('SELECT recipient_user_id, event_key, title, body, target_url FROM payment_notifications ORDER BY recipient_user_id ASC')->fetchAll();
    p13bAssert(count($rows) === 2, 'Exactly 2 notification rows inserted in payment_notifications');
    p13bAssert((int) $rows[0]['recipient_user_id'] === $mgr1Id && $rows[0]['event_key'] === 'mgr-void-submit:42:u' . $mgr1Id, 'First row targets active manager 1 with per-user event key');
    p13bAssert((int) $rows[1]['recipient_user_id'] === $mgr2Id && $rows[1]['event_key'] === 'mgr-void-submit:42:u' . $mgr2Id, 'Second row targets active manager 2 with per-user event key');
    p13bAssert($rows[0]['title'] === 'Cashier Void Request #42' && $rows[0]['body'] === 'Cashier requested PHP 250.00 void.' && $rows[0]['target_url'] === '/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders', 'Manager notification stores exact title, body, and target_url');

    // 2. Idempotent replay of notifyAccountingManagers
    $replayCount = $svc->notifyAccountingManagers(
        'mgr-void-submit:42',
        'Cashier Void Request #42',
        'Cashier requested PHP 250.00 void.',
        '/modules/payment/pages/accounting_manager/dashboard.php#managerTaskReminders',
        $corePdo
    );
    p13bAssert($replayCount === 0, 'Re-calling notifyAccountingManagers with same eventKeyPrefix returns 0');
    $totalAfterReplay = (int) $payPdo->query('SELECT COUNT(*) FROM payment_notifications')->fetchColumn();
    p13bAssert($totalAfterReplay === 2, 'Row count remains 2 after idempotent replay');

    // 3. notifyStaffWorkflowDecision first call + replay + exact payload
    $firstDecision = $svc->notifyStaffWorkflowDecision(
        $cashierUserId,
        'cashier-void-decision:42:Approved',
        'Void #42 Approved',
        'Manager approved refund.',
        '/modules/payment/pages/cashier/school-sale-void-requests.php'
    );
    p13bAssert($firstDecision === true, 'notifyStaffWorkflowDecision returns true on first call');

    $replayDecision = $svc->notifyStaffWorkflowDecision(
        $cashierUserId,
        'cashier-void-decision:42:Approved',
        'Void #42 Approved',
        'Manager approved refund.',
        '/modules/payment/pages/cashier/school-sale-void-requests.php'
    );
    p13bAssert($replayDecision === false, 'notifyStaffWorkflowDecision returns false on duplicate replay');

    $stmt = $payPdo->prepare('SELECT recipient_user_id, event_key, title, body, target_url FROM payment_notifications WHERE recipient_user_id = ? AND event_key = ?');
    $stmt->execute([$cashierUserId, 'cashier-void-decision:42:Approved']);
    $decisionRow = $stmt->fetch();
    p13bAssert(is_array($decisionRow), 'Staff workflow decision row exists in payment_notifications');
    p13bAssert(
        $decisionRow['title'] === 'Void #42 Approved'
        && $decisionRow['body'] === 'Manager approved refund.'
        && $decisionRow['target_url'] === '/modules/payment/pages/cashier/school-sale-void-requests.php',
        'Staff workflow decision stores exact title, body, and target_url'
    );

    // 4. Invalid recipient or empty event key returns false without throwing
    p13bAssert($svc->notifyStaffWorkflowDecision(0, 'evt:1', 'T', 'B', '/u') === false, 'Invalid recipient 0 returns false without throwing');
    p13bAssert($svc->notifyStaffWorkflowDecision(-5, 'evt:2', 'T', 'B', '/u') === false, 'Negative recipient returns false without throwing');
    p13bAssert($svc->notifyStaffWorkflowDecision($cashierUserId, '   ', 'T', 'B', '/u') === false, 'Empty/whitespace event key returns false without throwing');
    p13bAssert($svc->notifyAccountingManagers('   ', 'T', 'B', '/u', $corePdo) === 0, 'Empty eventKeyPrefix in notifyAccountingManagers returns 0 without throwing');

    echo "\nPhase 13B Task 1 Summary: {$pass} passed.\n";
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
}
