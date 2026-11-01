<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/payment-policy-session.php';
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffDevLoginHandoff.php';

$now = 1800000000;
$env = [
    'APP_ENV' => 'development',
    'PAYMENT_DEV_ROUTING_ENABLED' => '1',
    'PAYMENT_SYNTHETIC_IDENTITIES_ONLY' => '1',
    'REMOTE_ADDR' => '127.0.0.1',
];
$paths = [
    'mis_admin' => ['/modules/payment/pages/mis_admin/overview.php', 'payment.mis_overview'],
    'accounting_admin' => ['/modules/payment/pages/accounting_admin/dashboard.php', 'report.view'],
    'accounting_officer' => ['/modules/payment/pages/accounting/dashboard.php', 'billing.individual.process'],
    'cashier' => ['/modules/payment/pages/cashier/dashboard.php', 'payment.cashier_dashboard'],
];
$checks = 0;
$check = static function (bool $value, string $message) use (&$checks): void {
    if (!$value) throw new RuntimeException('FAIL: ' . $message);
    ++$checks;
};
$makeSession = static fn(string $role): array => [
    'user_id' => 70,
    'user_role_key' => $role,
    'login_at' => $now - 45,
    'last_activity' => $now - 5,
    'must_change_password' => 0,
    'user_kick_epoch' => 7,
];
$makeIdentity = static fn(string $role, ?string $status = 'active', int $epoch = 7): PaymentStaffIdentityAdapter =>
    new PaymentStaffIdentityAdapter(
        static fn(int $id): array => ['id' => $id, 'role_key' => $role, 'status' => $status],
        static fn(int $id): int => $epoch
    );
$permission = static fn(string $role, string $capability): bool =>
    isset($paths[$role]) && $paths[$role][1] === $capability;

// Simulates the trusted post-verification handler, NOT a password-based login.
foreach ($paths as $role => [$path, $neededPermission]) {
    foreach (['totp', 'passkey'] as $method) {
        $session = $makeSession($role);
        $check(!PaymentStaffAuthAssurance::verified($session, $now),
            "{$role}/{$method}: ordinary Core session has no Payment MFA assurance");
        $result = PaymentStaffDevLoginHandoff::fromVerifiedCoreFactor(
            $session, $method, $makeIdentity($role), $env, $permission, $now
        );
        $check($result['allowed'] && $result['portal_path'] === $path,
            "{$role}/{$method}: routes only to authorized portal");
        $check(PaymentStaffAuthAssurance::verified($session, $now),
            "{$role}/{$method}: verified factor is bound to server session");
    }
}

foreach (['password', 'email_otp', '', 'TOTP'] as $unverifiedMethod) {
    $session = $makeSession('cashier');
    $result = PaymentStaffDevLoginHandoff::fromVerifiedCoreFactor(
        $session, $unverifiedMethod, $makeIdentity('cashier'), $env, $permission, $now
    );
    $check(!$result['allowed'] && $result['reason'] === 'MFA_ASSURANCE_REQUIRED',
        "Unapproved factor cannot authorize: {$unverifiedMethod}");
    $check(!PaymentStaffAuthAssurance::verified($session, $now),
        'Unapproved factor cannot persist assurance');
}
foreach ([
    ['APP_ENV' => 'production'],
    ['PAYMENT_DEV_ROUTING_ENABLED' => '0'],
    ['PAYMENT_SYNTHETIC_IDENTITIES_ONLY' => '0'],
    ['REMOTE_ADDR' => '192.168.0.5'],
] as $unsafeEnv) {
    $session = $makeSession('mis_admin');
    $result = PaymentStaffDevLoginHandoff::fromVerifiedCoreFactor(
        $session, 'totp', $makeIdentity('mis_admin'),
        array_replace($env, $unsafeEnv), $permission, $now
    );
    $check(!$result['allowed'] && $result['reason'] === 'DEV_ROUTE_DISABLED',
        'Unsafe environment denies handoff');
    $check(!PaymentStaffAuthAssurance::verified($session, $now),
        'Unsafe environment never leaves proof');
}
$failedCases = [
    [$makeIdentity('cashier', 'suspended'), $permission, 'INACTIVE_ACCOUNT'],
    [$makeIdentity('cashier', 'active', 8), $permission, 'SESSION_REVOKED_OR_UNVERIFIED'],
    [$makeIdentity('mis_admin'), $permission, 'STALE_ROLE'],
    [$makeIdentity('cashier'), static fn(string $r, string $p): bool => false, 'PERMISSION_DENIED'],
    [$makeIdentity('cashier'), static function (string $r, string $p): never {
        throw new RuntimeException('Sensitive permission internals');
    }, 'PERMISSION_UNAVAILABLE'],
];
foreach ($failedCases as [$identity, $authorize, $expected]) {
    $session = $makeSession('cashier');
    $result = PaymentStaffDevLoginHandoff::fromVerifiedCoreFactor(
        $session, 'totp', $identity, $env, $authorize, $now
    );
    $check(!$result['allowed'] && $result['reason'] === $expected,
        'Failed Core/RBAC handoff denied: ' . $expected);
    $check(!PaymentStaffAuthAssurance::verified($session, $now),
        'Failed handoff clears assurance: ' . $expected);
}
foreach ([
    ['pending_2fa' => ['user_id' => 70]],
    ['must_change_password' => 1],
    ['login_at' => $now - 28800],
] as $incomplete) {
    $session = array_replace($makeSession('cashier'), $incomplete);
    $result = PaymentStaffDevLoginHandoff::fromVerifiedCoreFactor(
        $session, 'passkey', $makeIdentity('cashier'), $env, $permission, $now
    );
    $check(!$result['allowed'], 'Incomplete/expired Core login denied');
    $check(!PaymentStaffAuthAssurance::verified($session, $now),
        'Incomplete Core login cannot retain proof');
}
echo "Payment development login handoff: {$checks} assertions passed.\n";
