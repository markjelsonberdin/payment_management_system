<?php
declare(strict_types=1);

/**
 * Default-deny Payment staff object scope policy, separate from role grants.
 * Repository callbacks should query approved assignments/organizational scope.
 * An unconfigured or ambiguous scope is NEVER treated as universal access.
 * This policy is not yet wired to production because Accounting ownership
 * of staff-to-record assignments has not been approved.
 */
final class PaymentStaffObjectScopePolicy
{
    private const STAFF=['mis_admin','accounting_admin','accounting_officer','cashier'];
    private const TYPES=['student','billing','payment','concern'];
    public static function evaluate(
        int $actorId,
        string $role,
        string $capability,
        string $objectType,
        int $objectId,
        callable $permissionGranted,
        callable $objectScopeGranted
    ): array {
        $deny=static fn(string $reason): array=>['allowed'=>false,'reason'=>$reason];
        if ($actorId<=0 || $objectId<=0 || $capability==='') return $deny('INVALID_CONTEXT');
        if (!in_array($role,self::STAFF,true)) return $deny('ROLE_NOT_ALLOWED');
        if (!in_array($objectType,self::TYPES,true)) return $deny('OBJECT_TYPE_NOT_ALLOWED');
        try {
            if ($permissionGranted($role,$capability)!==true) return $deny('PERMISSION_DENIED');
            // The scope callback must return explicit boolean true.
            if ($objectScopeGranted($actorId,$role,$objectType,$objectId,$capability)!==true)
                return $deny('OBJECT_SCOPE_DENIED');
        } catch (Throwable) {
            return $deny('SCOPE_UNAVAILABLE');
        }
        return ['allowed'=>true,'reason'=>'AUTHORIZED'];
    }
}
