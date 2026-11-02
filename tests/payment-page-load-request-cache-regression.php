<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('This regression requires CLI execution.');

$sessionDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.sms2-page-load-' . bin2hex(random_bytes(8));
if (!mkdir($sessionDirectory, 0700)) throw new RuntimeException('Unable to create isolated test session directory.');
session_save_path($sessionDirectory);

require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';

$checks = 0;
function cacheCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
}

final class CountingPdo extends PDO
{
    public int $prepares = 0;
    public bool $failNext = false;
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->failNext) {
            $this->failNext = false;
            throw new PDOException('Injected read failure');
        }
        $this->prepares++;
        return parent::prepare($query, $options);
    }
}

$pdo = new CountingPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE role_permissions (role_key TEXT, module_key TEXT, granted INTEGER)');
$pdo->exec("INSERT INTO role_permissions VALUES ('cashier','payment.collection',1),('cashier','ledger.view',1),('cashier','LEDGER.VIEW',0),('cashier','report.view',1),('finance','report.view',0)");

try {
    smsForgetPermissionCache();
    $rows = smsRolePermissionRows($pdo, ['cashier']);
    smsRolePermissionRows($pdo, ['cashier']);
    smsRolePermissionRows($pdo, ['cashier']);
    cacheCheck($pdo->prepares === 1, 'Repeated permission reads in one request must use one query');
    smsRolePermissionRows($pdo, ['finance']);
    cacheCheck($pdo->prepares === 2, 'Each role must be read separately');

    cacheCheck(smsLowestGrantFromRows($rows, ['payment.collection']) === 1, 'A lone grant must allow');
    cacheCheck(smsLowestGrantFromRows($rows, ['ledger.view']) === 0, 'A deny row must win over a grant, whatever its letter case');
    cacheCheck(smsLowestGrantFromRows($rows, ['alias.key', 'report.view']) === 1, 'Any equivalent key must match');
    cacheCheck(smsLowestGrantFromRows($rows, ['nothing.here']) === null, 'No matching row must be distinguishable from a deny');
    cacheCheck(smsLowestGrantFromRows([], ['payment.collection']) === null, 'An empty role must have no grant');

    $pdo->exec("UPDATE role_permissions SET granted=0 WHERE module_key='payment.collection'");
    smsForgetPermissionCache();
    $fresh = smsRolePermissionRows($pdo, ['cashier']);
    cacheCheck(smsLowestGrantFromRows($fresh, ['payment.collection']) === 0, 'Forgetting the cache must expose a revoked grant in the same request');

    smsForgetPermissionCache();
    $pdo->failNext = true;
    $threw = false;
    try {
        smsRolePermissionRows($pdo, ['cashier']);
    } catch (PDOException $e) {
        $threw = true;
    }
    cacheCheck($threw, 'A failed permission read must reach the caller so it can fail closed');
    cacheCheck(smsRolePermissionRows($pdo, ['cashier']) !== [], 'A failed permission read must not be cached');

    $source = static fn(string $file): string => (string) file_get_contents(ROOT_PATH . '/' . $file);
    cacheCheck(str_contains($source('modules/payment/includes/PaymentPermissionManagementService.php'), 'smsForgetPermissionCache()'), 'The MIS permission writer must clear the request cache');
    cacheCheck(str_contains($source('modules/user-management/includes/save-permissions.php'), 'smsForgetPermissionCache()'), 'The Super Admin permission writer must clear the request cache');

    foreach (['api/notifications.php', 'modules/payment/api/mis_admin/overview.php', 'modules/payment/api/mis_admin/security-monitoring.php'] as $file) {
        $code = $source($file);
        $release = strpos($code, 'smsReleaseSessionLock()');
        cacheCheck($release !== false && $release > strpos($code, 'requireAuth();'), "$file must release the session lock only after authentication");
    }
    $statusPoll = $source('modules/student-portal/api/check-payment-status.php');
    cacheCheck(strpos($statusPoll, 'smsReleaseSessionLock()') > strpos($statusPoll, "userCanAccessModule('student_portal')"), 'The payment status poll must release the session lock only after its access check');
    $notifications = $source('api/notifications.php');
    cacheCheck(strpos($notifications, 'smsReleaseSessionLock()') > strpos($notifications, 'requireCsrf()'), 'Notification POST must keep the session open for its read-state write');

    $docker = $source('Dockerfile');
    cacheCheck(str_contains($docker, 'zip opcache') && str_contains($docker, 'opcache.enable=1'), 'The production image must enable OPcache');
    cacheCheck(!str_contains($source('includes/header.php'), '@latest'), 'Shared CSS must load from a pinned CDN version');
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    foreach (scandir($sessionDirectory) as $entry) {
        if ($entry !== '.' && $entry !== '..') unlink($sessionDirectory . DIRECTORY_SEPARATOR . $entry);
    }
    rmdir($sessionDirectory);
}
echo "PAYMENT PAGE LOAD REQUEST CACHE REGRESSION: PASS ({$checks} checks)\n";
