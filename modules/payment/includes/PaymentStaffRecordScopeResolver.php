<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentStaffObjectScopePolicy.php';
require_once __DIR__ . '/PaymentStaffRecordScopeReader.php';

/**
 * Adapter for an approved assignment reader. No reader means no record access.
 * Deliberately not wired to live routes until Accounting/MIS scope approval.
 */
final class PaymentStaffRecordScopeResolver
{
    public function __construct(private ?PaymentStaffRecordScopeReader $reader = null) {}

    public function evaluate(
        int $actorId,
        string $role,
        string $capability,
        string $objectType,
        int $objectId,
        callable $permissionGranted
    ): array {
        return PaymentStaffObjectScopePolicy::evaluate(
            $actorId, $role, $capability, $objectType, $objectId,
            $permissionGranted,
            fn(int $id, string $r, string $type, int $object, string $permission): bool =>
                $this->reader?->allows($id, $r, $permission, $type, $object) === true
        );
    }
}
