<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffAccessPolicy.php';

$count = 0;
$check = static function (bool $ok, string $label) use (&$count): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $count++;
};
$now = 1800000000;
$baseSession = ['user_id' => 19, 'user_role_key' => 'cashier', 'login_at' => $now - 100,
    'last_activity' => $now - 10, 'user_kick_epoch' => 3];
$baseActor = ['id' => 19, 'role_key' => 'cashier', 'status' => 'active', 'kick_epoch' => 3];
$run = static fn(array $changes = [], ?array $actor = null, bool $useNull = false): array =>
    PaymentStaffAccessPolicy::evaluate(array_replace($baseSession, $changes),
        $useNull ? null : ($actor ?? $baseActor), $now);
foreach (PaymentStaffAccessPolicy::STAFF_ROLES as $role) {
    $result = $run(['user_role_key' => $role], array_replace($baseActor, ['role_key' => $role]));
    $check($result['allowed'] && $result['role'] === $role, "Allowed canonical staff: {$role}");
}
foreach (['student', 'superadmin', 'admin', 'finance', '', 'payment_admin'] as $role) {
    $check($run(['user_role_key' => $role], array_replace($baseActor, ['role_key' => $role]))['reason'] === 'ROLE_NOT_ALLOWED', "Rejected {$role}");
}
$cases = [
    [$run(['user_id' => null]), 'AUTHENTICATION_REQUIRED'],
    [$run(['pending_2fa' => ['user_id' => 19]]), 'MFA_PENDING'],
    [$run(['must_change_password' => 1]), 'PASSWORD_CHANGE_REQUIRED'],
    [$run([], null, true), 'IDENTITY_UNAVAILABLE'],
    [$run([], array_replace($baseActor, ['id' => 20])), 'ACTOR_ID_MISMATCH'],
    [$run(['user_role_key' => 'mis_admin']), 'STALE_ROLE'],
    [$run([], array_replace($baseActor, ['status' => 'disabled'])), 'INACTIVE_ACCOUNT'],
    [$run(['login_at' => 0]), 'SESSION_INVALID'],
    [$run(['login_at' => $now + 5]), 'SESSION_INVALID'],
    [$run(['last_activity' => $now + 5]), 'SESSION_INVALID'],
    [$run(['login_at' => $now - 28800, 'last_activity' => $now - 1]), 'SESSION_ABSOLUTE_EXPIRED'],
    [$run(['login_at' => $now - 2000, 'last_activity' => $now - 1800]), 'SESSION_IDLE_EXPIRED'],
    [$run(['user_kick_epoch' => 2]), 'SESSION_REVOKED_OR_UNVERIFIED'],
    [$run(['user_kick_epoch' => null]), 'SESSION_REVOKED_OR_UNVERIFIED'],
    [$run([], array_replace($baseActor, ['kick_epoch' => null])), 'SESSION_REVOKED_OR_UNVERIFIED'],
];
foreach ($cases as $index => [$result, $reason]) {
    $check(!$result['allowed'] && $result['reason'] === $reason, "Denied test {$index}: {$reason}");
}
echo "Payment staff access policy: {$count} assertions passed.\n";
