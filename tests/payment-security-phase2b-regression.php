<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffIdentityAdapter.php';
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffRecordScopeResolver.php';
require_once __DIR__ . '/fixtures/PaymentSyntheticCoreActorContract.php';

$count = 0;
$check = static function (bool $ok, string $message) use (&$count): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
    $count++;
};
$now = 1800000000;
$core = PaymentSyntheticCoreActorContract::create();
$adapter = PaymentStaffIdentityAdapter::withCorePdo(
    $core,
    static fn(int $id): int => PaymentStaffIdentityAdapter::readCoreGeneration($core, $id)
);
foreach (PaymentSyntheticCoreActorContract::ROLES as $id => $role) {
    $session = PaymentSyntheticCoreActorContract::session($id, $role, $now);
    $check($adapter->evaluate($session, $now)['allowed'], "Synthetic {$role} contract accepted");
}
$session = PaymentSyntheticCoreActorContract::session(101, 'mis_admin', $now);
$check($adapter->evaluate(array_replace($session, ['user_id' => 999]), $now)['reason'] === 'IDENTITY_UNAVAILABLE', 'Missing actor denied');
$core->exec("UPDATE users SET status='disabled' WHERE id=101");
$check($adapter->evaluate($session, $now)['reason'] === 'INACTIVE_ACCOUNT', 'Disabled actor denied');
$core->exec("UPDATE users SET status='active', role_key='cashier' WHERE id=101");
$check($adapter->evaluate($session, $now)['reason'] === 'STALE_ROLE', 'Stale role denied');
$core->exec("UPDATE users SET role_key='mis_admin' WHERE id=101");
$core->exec("UPDATE system_settings SET setting_value='2' WHERE setting_key='user_kick_epoch_101'");
$check($adapter->evaluate($session, $now)['reason'] === 'SESSION_REVOKED_OR_UNVERIFIED', 'Revoked session denied');
$core->exec('DROP TABLE system_settings');
$check($adapter->evaluate($session, $now)['reason'] === 'IDENTITY_UNAVAILABLE', 'Unavailable generation reader denied');

$permission = static fn(string $role, string $capability): bool =>
    $role === 'accounting_officer' && $capability === 'billing.individual.review';
$reader = new class implements PaymentStaffRecordScopeReader {
    public function allows(int $actorId, string $role, string $capability, string $objectType, int $objectId): bool {
        return $actorId === 103 && $role === 'accounting_officer'
            && $capability === 'billing.individual.review' && $objectType === 'billing' && $objectId === 501;
    }
};
$resolver = new PaymentStaffRecordScopeResolver($reader);
$decide = static fn(int $actor, string $role, string $capability, string $type, int $object) =>
    $resolver->evaluate($actor, $role, $capability, $type, $object, $permission);
$check($decide(103, 'accounting_officer', 'billing.individual.review', 'billing', 501)['allowed'], 'Explicit synthetic assignment accepted');
$check($decide(103, 'accounting_officer', 'billing.individual.review', 'billing', 502)['reason'] === 'OBJECT_SCOPE_DENIED', 'Cross-record access denied');
$check($decide(104, 'cashier', 'billing.individual.review', 'billing', 501)['reason'] === 'PERMISSION_DENIED', 'Denied permission rejected');
$check($decide(102, 'accounting_admin', 'billing.individual.review', 'billing', 501)['reason'] === 'PERMISSION_DENIED', 'No universal accounting access');
$check($decide(103, 'accounting_officer', 'billing.individual.review', 'ledger', 501)['reason'] === 'OBJECT_TYPE_NOT_ALLOWED', 'Unknown type denied');
$check($decide(103, 'accounting_officer', 'billing.individual.review', 'billing', 0)['reason'] === 'INVALID_CONTEXT', 'Invalid object denied');
$check((new PaymentStaffRecordScopeResolver())->evaluate(103, 'accounting_officer', 'billing.individual.review', 'billing', 501, $permission)['reason'] === 'OBJECT_SCOPE_DENIED', 'Missing reader denies');
$broken = new class implements PaymentStaffRecordScopeReader {
    public function allows(int $actorId, string $role, string $capability, string $objectType, int $objectId): bool {
        throw new RuntimeException('Reader unavailable');
    }
};
$check((new PaymentStaffRecordScopeResolver($broken))->evaluate(103, 'accounting_officer', 'billing.individual.review', 'billing', 501, $permission)['reason'] === 'SCOPE_UNAVAILABLE', 'Unavailable reader denies');
echo "Payment Phase 2B synthetic contract and scope: {$count} assertions passed.\n";
