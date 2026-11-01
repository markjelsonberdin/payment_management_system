<?php
declare(strict_types=1);
require_once __DIR__ . '/fixtures/PaymentCoreFixtureEvidenceGate.php';
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffRecordScopeResolver.php';

$n = 0;
$check = static function (bool $ok, string $label) use (&$n): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $n++;
};
$root = sys_get_temp_dir();
$file = tempnam($root, 'core-schema-');
if ($file === false) throw new RuntimeException('Temporary fixture unavailable');
try {
    file_put_contents($file, '-- synthetic schema evidence marker only; not executable DDL');
    $hash = hash_file('sha256', $file);
    $base = [
        'root' => $root, 'schema_file' => $file, 'schema_sha256' => $hash,
        'host' => '127.0.0.1', 'database' => 'sms2_core_test',
        'schema_owner_reference' => 'synthetic-review-reference',
        'fixture_authority_reference' => 'synthetic-fixture-reference',
    ];
    $gate = static fn(array $change = []): array => PaymentCoreFixtureEvidenceGate::assess(array_replace($base, $change));
    $check($gate()['status'] === 'OFFLINE_CANDIDATE_ONLY', 'Complete metadata never authorizes provisioning');
    $check($gate(['schema_file' => $root . DIRECTORY_SEPARATOR . 'absent.sql'])['status'] === 'BLOCKED', 'Missing schema evidence blocks');
    $check($gate(['schema_sha256' => str_repeat('0', 64)])['reason'] === 'SCHEMA_HASH_MISMATCH', 'Wrong schema hash blocks');
    $check($gate(['host' => 'localhost'])['status'] === 'BLOCKED', 'Unapproved host blocks');
    $check($gate(['database' => 'sms2_db'])['status'] === 'BLOCKED', 'Non-test database blocks');
    $check($gate(['schema_owner_reference' => ''])['status'] === 'BLOCKED', 'Missing schema owner evidence blocks');
    $check($gate(['fixture_authority_reference' => ''])['status'] === 'BLOCKED', 'Missing fixture authority blocks');
    $check($gate(['root' => $root . DIRECTORY_SEPARATOR . 'other-root'])['status'] === 'BLOCKED', 'Schema outside approved evidence root blocks');
} finally {
    unlink($file);
}

$reader = new class implements PaymentStaffRecordScopeReader {
    public function allows(int $actorId, string $role, string $capability, string $objectType, int $objectId): bool {
        return true; // Deliberately permissive reader: policy must still deny unknown types/roles.
    }
};
$resolver = new PaymentStaffRecordScopeResolver($reader);
$grant = static fn(): bool => true;
foreach (['mis_admin', 'accounting_admin', 'accounting_officer', 'cashier'] as $role) {
    foreach (['ledger', 'export', 'receipt', 'shift'] as $type) {
        $check(!$resolver->evaluate(11, $role, 'ledger.export', $type, 22, $grant)['allowed'], "Unapproved {$role}/{$type} scope denied");
    }
}
$check($resolver->evaluate(11, 'cashier', 'payment.collection', 'payment', 22, static fn(): bool => false)['reason'] === 'PERMISSION_DENIED', 'Denied capability blocks even permissive reader');
echo "Payment Phase 2C fixture evidence and scope: {$n} assertions passed.\n";
