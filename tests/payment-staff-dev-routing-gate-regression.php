<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/payment-policy-session.php';
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffDevRoutingGate.php';
$now = 1800000000;
$session = ['user_id' => 5, 'user_role_key' => 'mis_admin', 'login_at' => $now - 120,
    'last_activity' => $now - 10, 'user_kick_epoch' => 2];
$noProofSession = $session;
PaymentStaffAuthAssurance::stamp($session, 'totp', $now - 10);
$identity = new PaymentStaffIdentityAdapter(
    static fn(int $id): array => ['id' => $id, 'role_key' => 'mis_admin', 'status' => 'active'],
    static fn(int $id): int => 2
);
$env = ['APP_ENV' => 'development', 'PAYMENT_DEV_ROUTING_ENABLED' => '1',
    'PAYMENT_SYNTHETIC_IDENTITIES_ONLY' => '1', 'REMOTE_ADDR' => '127.0.0.1'];
$okPermissions = static fn(string $role, string $permission): bool =>
    $role === 'mis_admin' && $permission === 'payment.mis_overview';
$tests = 0;
$check = static function (bool $value, string $label) use (&$tests): void {
    if (!$value) throw new RuntimeException('FAIL: ' . $label);
    $tests++;
};
$run = static fn(array $envChange, ?callable $permission = null, ?array $sess = null): array =>
    PaymentStaffDevRoutingGate::evaluate($identity, $sess ?? $session,
        array_replace($env, $envChange), $permission ?? $okPermissions, $now);
$r = $run([], null, $noProofSession);
$check($r['reason'] === 'MFA_ASSURANCE_REQUIRED', 'Password-only login cannot enter Payment portal');
$r = $run([]);
$check($r['allowed'] && $r['portal_path'] === '/modules/payment/pages/mis_admin/overview.php',
    'Development-only authorized portal decision');
foreach ([
    ['PAYMENT_DEV_ROUTING_ENABLED' => '0'],
    ['PAYMENT_DEV_ROUTING_ENABLED' => 'true'],
    ['APP_ENV' => 'production'],
    ['PAYMENT_SYNTHETIC_IDENTITIES_ONLY' => '0'],
] as $disabled) {
    $r = $run($disabled);
    $check(!$r['allowed'] && $r['reason'] === 'DEV_ROUTE_DISABLED' && $r['portal_path'] === null,
        'Default-off development control');
}
foreach (['192.168.1.2', '10.0.0.3', ''] as $addr) {
    $r = $run(['REMOTE_ADDR' => $addr]);
    $check($r['reason'] === 'LOCAL_REQUEST_REQUIRED', 'Reject non-loopback access');
}
$r = $run([], static fn(string $r, string $p): bool => false);
$check($r['reason'] === 'PERMISSION_DENIED', 'Role alone cannot authorize portal');
$r = $run([], static function (string $r, string $p): never {
    throw new RuntimeException('Internal permission error');
});
$check($r['reason'] === 'PERMISSION_UNAVAILABLE', 'Permission lookup errors denied');
$r = $run([], null, array_replace($session, ['user_kick_epoch' => 1]));
$check($r['reason'] === 'MFA_ASSURANCE_REQUIRED', 'Changed session epoch invalidates its assurance first');
$revokedIdentity = new PaymentStaffIdentityAdapter(
    static fn(int $id): array => ['id'=>$id,'role_key'=>'mis_admin','status'=>'active'],
    static fn(int $id): int => 3
);
$r = PaymentStaffDevRoutingGate::evaluate($revokedIdentity, $session, $env, $okPermissions, $now);
$check($r['reason'] === 'SESSION_REVOKED_OR_UNVERIFIED', 'Authoritative generation change revokes an intact proof');
$r = $run([], null, array_replace($session, ['pending_2fa' => ['user_id' => 5]]));
$check($r['reason'] === 'MFA_ASSURANCE_REQUIRED', 'Pending MFA cannot reach Payment portal');
$r = $run([], null, array_replace($session, ['must_change_password' => 1]));
$check($r['reason'] === 'MFA_ASSURANCE_REQUIRED', 'Mandatory password change prevents portal routing');
$r = $run([], null, array_replace($session, ['user_id' => null]));
$check($r['reason'] === 'MFA_ASSURANCE_REQUIRED', 'Anonymous users denied before identity lookup');
echo "Payment staff dev routing gate: {$tests} assertions passed.\n";
