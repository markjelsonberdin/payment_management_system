<?php
declare(strict_types=1);

/**
 * Payment-only staff boundary. Does not authenticate credentials or mint sessions.
 * All identity inputs must originate from the authoritative Core identity adapter.
 * This policy is intentionally not wired to production routes pending G0 approval.
 */
final class PaymentStaffAccessPolicy
{
    public const STAFF_ROLES = ['mis_admin', 'accounting_admin', 'accounting_officer', 'cashier'];
    private const MAX_IDLE_SECONDS = 1800;
    private const MAX_ABSOLUTE_SECONDS = 28800;

    /** @param array<string,mixed> $session @param array<string,mixed>|null $coreActor
     * @return array{allowed:bool,reason:string,role:?string,actor_id:?int}
     */
    public static function evaluate(array $session, ?array $coreActor, int $now): array
    {
        $deny = static fn(string $reason): array => [
            'allowed' => false, 'reason' => $reason, 'role' => null, 'actor_id' => null,
        ];
        $sessionId = filter_var($session['user_id'] ?? null, FILTER_VALIDATE_INT);
        if ($sessionId === false || $sessionId < 1) {
            return $deny('AUTHENTICATION_REQUIRED');
        }
        // A Core session must not authorize Payment staff while a second-factor
        // challenge or mandatory password change remains outstanding.
        // Presence of a legacy authenticated session must not override these gates.
        if (!empty($session['pending_2fa'])) {
            return $deny('MFA_PENDING');
        }
        if (!empty($session['must_change_password'])) {
            return $deny('PASSWORD_CHANGE_REQUIRED');
        }
        if ($coreActor === null) {
            return $deny('IDENTITY_UNAVAILABLE');
        }
        $coreId = filter_var($coreActor['id'] ?? null, FILTER_VALIDATE_INT);
        if ($coreId === false || $coreId !== $sessionId) {
            return $deny('ACTOR_ID_MISMATCH');
        }
        $role = (string)($coreActor['role_key'] ?? '');
        if (!in_array($role, self::STAFF_ROLES, true)) {
            return $deny('ROLE_NOT_ALLOWED');
        }
        if (!hash_equals($role, (string)($session['user_role_key'] ?? ''))) {
            return $deny('STALE_ROLE');
        }
        if (($coreActor['status'] ?? null) !== 'active') {
            return $deny('INACTIVE_ACCOUNT');
        }
        $loginAt = filter_var($session['login_at'] ?? null, FILTER_VALIDATE_INT);
        $lastActivity = filter_var($session['last_activity'] ?? null, FILTER_VALIDATE_INT);
        if ($loginAt === false || $lastActivity === false || $loginAt < 1 || $lastActivity < $loginAt
            || $loginAt > $now || $lastActivity > $now) {
            return $deny('SESSION_INVALID');
        }
        if ($now - $loginAt >= self::MAX_ABSOLUTE_SECONDS) {
            return $deny('SESSION_ABSOLUTE_EXPIRED');
        }
        if ($now - $lastActivity >= self::MAX_IDLE_SECONDS) {
            return $deny('SESSION_IDLE_EXPIRED');
        }
        if (!isset($session['user_kick_epoch'], $coreActor['kick_epoch'])
            || !is_int($session['user_kick_epoch']) || !is_int($coreActor['kick_epoch'])
            || $session['user_kick_epoch'] !== $coreActor['kick_epoch']) {
            return $deny('SESSION_REVOKED_OR_UNVERIFIED');
        }
        return ['allowed' => true, 'reason' => 'AUTHORIZED_STAFF_SESSION', 'role' => $role, 'actor_id' => $sessionId];
    }
}
