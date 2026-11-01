<?php
declare(strict_types=1);
require_once __DIR__ . '/PaymentStaffAuthAssurance.php';
require_once __DIR__ . '/PaymentStaffAccessPolicy.php';

/** Compatibility facade: all callers share one Core-completion assurance. */
final class PaymentStaffMfaGate
{
    public const KEY = PaymentStaffAuthAssurance::SESSION_KEY;
    public static function enabled(array $env): bool
    {
        return ($env['APP_ENV'] ?? '') === 'development'
            && ($env['PAYMENT_STAFF_MFA_ENFORCEMENT'] ?? '') === '1'
            && ($env['PAYMENT_SYNTHETIC_IDENTITIES_ONLY'] ?? '') === '1'
            && in_array(($env['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true);
    }
    public static function staff(array $session): bool
    {
        return in_array($session['user_role_key'] ?? null, PaymentStaffAccessPolicy::STAFF_ROLES, true);
    }
    public static function clear(array &$session): void
    {
        PaymentStaffAuthAssurance::clear($session);
    }
    public static function stamp(array &$session, string $factor, int $now): bool
    {
        return PaymentStaffAuthAssurance::stamp($session, $factor, $now);
    }
    public static function check(array $session, int $now, ?array $actor, ?int $currentEpoch): string
    {
        if (!self::staff($session)) return 'ROLE_NOT_ALLOWED';
        if (!empty($session['pending_2fa'])) return 'MFA_PENDING';
        if (!empty($session['must_change_password'])) return 'PASSWORD_CHANGE_REQUIRED';
        if (!PaymentStaffAuthAssurance::verified($session, $now)) return 'MFA_REQUIRED';
        if ($actor !== null) $actor['kick_epoch'] = $currentEpoch;
        $decision = PaymentStaffAccessPolicy::evaluate($session, $actor, $now);
        if ($decision['allowed']) return 'ALLOWED';
        return match ($decision['reason']) {
            'SESSION_REVOKED_OR_UNVERIFIED' => 'SESSION_REVOKED',
            'IDENTITY_UNAVAILABLE', 'ACTOR_ID_MISMATCH', 'STALE_ROLE', 'INACTIVE_ACCOUNT' => 'ACTOR_STALE',
            'SESSION_INVALID', 'SESSION_IDLE_EXPIRED', 'SESSION_ABSOLUTE_EXPIRED' => 'SESSION_EXPIRED',
            default => $decision['reason'],
        };
    }
}
