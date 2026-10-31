<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffIdentityAdapter.php';

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $message);
    }
    $checks++;
};
$now = 1800000000;
$actor = ['id' => 47, 'role_key' => 'cashier', 'status' => 'active'];
$session = [
    'user_id' => 47, 'user_role_key' => 'cashier',
    'login_at' => $now - 200, 'last_activity' => $now - 20,
    'user_kick_epoch' => 9,
];
$make = static function (?array $foundActor, mixed $generation = 9) use (&$checks): PaymentStaffIdentityAdapter {
    return new PaymentStaffIdentityAdapter(
        static fn(int $id): ?array => $foundActor,
        static fn(int $id): mixed => $generation
    );
};

$routes = [
    'mis_admin' => '/modules/payment/pages/mis_admin/overview.php',
    'accounting_admin' => '/modules/payment/pages/accounting_admin/dashboard.php',
    'accounting_officer' => '/modules/payment/pages/accounting/dashboard.php',
    'cashier' => '/modules/payment/pages/cashier/dashboard.php',
];
foreach ($routes as $role => $path) {
    $found = array_replace($actor, ['role_key' => $role]);
    $decision = $make($found)->evaluate(array_replace($session, ['user_role_key' => $role]), $now);
    $check($decision['allowed'] === true, 'Approved Core staff role accepted: ' . $role);
    $check($decision['role'] === $role && $decision['portal_path'] === $path,
        'Approved role routes only to its own Payment portal: ' . $role);
}
foreach (['student', 'superadmin', 'finance', 'payment_admin', ''] as $role) {
    $result = $make(array_replace($actor, ['role_key' => $role]))
        ->evaluate(array_replace($session, ['user_role_key' => $role]), $now);
    $check($result['reason'] === 'ROLE_NOT_ALLOWED' && $result['portal_path'] === null,
        'Non-Payment staff role denied: ' . $role);
}
$denied = [
    [$make(null), $session, 'IDENTITY_UNAVAILABLE'],
    [$make($actor), array_replace($session, ['pending_2fa' => ['user_id' => 47]]), 'MFA_PENDING'],
    [$make($actor), array_replace($session, ['must_change_password' => 1]), 'PASSWORD_CHANGE_REQUIRED'],
    [$make(array_replace($actor, ['id' => 48])), $session, 'ACTOR_ID_MISMATCH'],
    [$make($actor), array_replace($session, ['user_role_key' => 'mis_admin']), 'STALE_ROLE'],
    [$make(array_replace($actor, ['status' => 'suspended'])), $session, 'INACTIVE_ACCOUNT'],
    [$make($actor, 8), $session, 'SESSION_REVOKED_OR_UNVERIFIED'],
    [$make($actor, '9'), $session, 'IDENTITY_UNAVAILABLE'],
    [$make($actor, null), $session, 'IDENTITY_UNAVAILABLE'],
    [$make($actor, -1), $session, 'IDENTITY_UNAVAILABLE'],
    [$make($actor), array_replace($session, ['login_at' => $now - 2000, 'last_activity' => $now - 1800]), 'SESSION_IDLE_EXPIRED'],
    [$make($actor), array_replace($session, ['login_at' => $now - 28800]), 'SESSION_ABSOLUTE_EXPIRED'],
    [$make($actor), array_replace($session, ['user_id' => null]), 'AUTHENTICATION_REQUIRED'],
    [$make($actor), array_replace($session, ['user_id' => 'hello']), 'AUTHENTICATION_REQUIRED'],
    [$make($actor), array_replace($session, ['user_kick_epoch' => null]), 'SESSION_REVOKED_OR_UNVERIFIED'],
];
foreach ($denied as $index => [$service, $login, $reason]) {
    $result = $service->evaluate($login, $now);
    $check(!$result['allowed'] && $result['reason'] === $reason && $result['portal_path'] === null,
        'Fail-closed case ' . $index . ': ' . $reason);
}
$failCore = new PaymentStaffIdentityAdapter(
    static function (int $id): never { throw new RuntimeException('Internal DB diagnostics'); },
    static fn(int $id): int => 9
);
$result = $failCore->evaluate($session, $now);
$check($result['reason'] === 'IDENTITY_UNAVAILABLE' && !array_key_exists('detail', $result),
    'Core lookup exception is redacted and fails closed.');

$failEpoch = new PaymentStaffIdentityAdapter(
    static fn(int $id): array => $actor,
    static function (int $id): never { throw new RuntimeException('Secret exception'); }
);
$result = $failEpoch->evaluate($session, $now);
$check($result['reason'] === 'IDENTITY_UNAVAILABLE' && $result['portal_path'] === null,
    'Core generation read failure is denied.');

$called = false;
$noSession = new PaymentStaffIdentityAdapter(
    static function (int $id) use (&$called): ?array { $called = true; return null; },
    static fn(int $id): int => 9
);
$check($noSession->evaluate([], $now)['reason'] === 'AUTHENTICATION_REQUIRED' && !$called,
    'No DB/Core identity reads for anonymous session.');

echo "Payment staff Core identity adapter: {$checks} assertions passed.\n";
