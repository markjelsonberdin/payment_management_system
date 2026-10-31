<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffIdentityAdapter.php';

if (!extension_loaded('pdo_sqlite')) {
    throw new RuntimeException('This regression requires pdo_sqlite on the isolated CI runner.');
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, role_key TEXT NOT NULL, status TEXT NOT NULL)');
$insert = $pdo->prepare('INSERT INTO users (id, role_key, status) VALUES (?, ?, ?)');
$insert->execute([21, 'mis_admin', 'active']);
$insert->execute([22, 'cashier', 'suspended']);
$now = 1800000000;
$generationReads = 0;
$adapter = PaymentStaffIdentityAdapter::withCorePdo($pdo,
    static function (int $id) use (&$generationReads): int {
        $generationReads++;
        return 7;
    });
$session = [
    'user_id' => 21, 'user_role_key' => 'mis_admin',
    'login_at' => $now - 80, 'last_activity' => $now - 5, 'user_kick_epoch' => 7
];
$assertions = 0;
$check = static function (bool $condition, string $message) use (&$assertions): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    $assertions++;
};
$ok = $adapter->evaluate($session, $now);
$check($ok['allowed'] && $ok['portal_path'] === '/modules/payment/pages/mis_admin/overview.php',
    'Active MIS Admin receives intended route');
$check($generationReads === 1, 'Core generation was verified once');
$denied = $adapter->evaluate(array_replace($session, [
    'user_id' => 22, 'user_role_key' => 'cashier'
]), $now);
$check($denied['reason'] === 'INACTIVE_ACCOUNT', 'Suspended user denied');
$denied = $adapter->evaluate(array_replace($session, ['user_id' => 23]), $now);
$check($denied['reason'] === 'IDENTITY_UNAVAILABLE', 'Missing Core identity denied');
$pdo->exec("UPDATE users SET role_key = 'accounting_admin' WHERE id = 21");
$denied = $adapter->evaluate($session, $now);
$check($denied['reason'] === 'STALE_ROLE', 'Changed Core role invalidates session');
$pdo->exec("UPDATE users SET status = 'inactive' WHERE id = 21");
$denied = $adapter->evaluate(array_replace($session, ['user_role_key' => 'accounting_admin']), $now);
$check($denied['reason'] === 'INACTIVE_ACCOUNT', 'Disabled Core identity denied');
echo "Payment Core PDO synthetic boundary: {$assertions} assertions passed.\n";
