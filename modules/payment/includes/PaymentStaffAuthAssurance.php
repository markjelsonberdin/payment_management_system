<?php
declare(strict_types=1);

/**
 * Server-side authentication assurance for Payment development routing.
 *
 * Only verified Core TOTP or WebAuthn login completion hooks may stamp the
 * PHP session. Client-provided method flags, passwords and OTP values MUST
 * NOT be used as assurance. Never treat absence of pending_2fa as proof.
 * This does not establish production authorization while G0 is NO-GO.
 */
final class PaymentStaffAuthAssurance
{
    public const SESSION_KEY = 'payment_staff_auth_assurance';

    private const VERIFIED_METHODS = ['totp', 'passkey'];

    /** @param array<string,mixed> $session */
    public static function clear(array &$session): void
    {
        unset($session[self::SESSION_KEY], $session['payment_staff_verified_factor']);
    }

    /**
     * Must be called ONLY after Core has successfully verified the factor and
     * completed/rotated the authenticated session.
     *
     * @param array<string,mixed> $session Trusted server-side PHP session
     */
    public static function stamp(array &$session, string $verifiedMethod, int $now): bool
    {
        self::clear($session);
        if (self::sessionBinding() === null
            || !is_int($session['user_kick_epoch'] ?? null) || $session['user_kick_epoch'] < 0
            || !in_array($verifiedMethod, self::VERIFIED_METHODS, true)
            || !empty($session['pending_2fa']) || !empty($session['must_change_password'])) {
            return false;
        }

        $actorId = self::positiveInteger($session['user_id'] ?? null);
        $loginAt = self::positiveInteger($session['login_at'] ?? null);
        $role = $session['user_role_key'] ?? null;
        if ($actorId === null || $loginAt === null || !is_string($role)
            || !in_array($role, ['mis_admin', 'accounting_admin', 'accounting_officer', 'cashier'], true)
            || $now < $loginAt || $now - $loginAt >= 28800) {
            return false;
        }

        $session[self::SESSION_KEY] = [
            'actor_id' => $actorId,
            'role' => $role,
            'login_at' => $loginAt,
            'verified_at' => $now,
            'method' => $verifiedMethod,
            'session_binding' => self::sessionBinding(),
            'kick_epoch' => $session['user_kick_epoch'],
        ];
        return true;
    }

    /** @param array<string,mixed> $session */
    public static function verified(array $session, int $now): bool
    {
        $proof = $session[self::SESSION_KEY] ?? null;
        $binding = self::sessionBinding();
        if ($binding === null || !is_array($proof)
            || !is_string($proof['session_binding'] ?? null)
            || !hash_equals($binding, $proof['session_binding'])
            || !is_int($session['user_kick_epoch'] ?? null) || $session['user_kick_epoch'] < 0
            || ($proof['kick_epoch'] ?? null) !== $session['user_kick_epoch']
            || !in_array($proof['method'] ?? null, self::VERIFIED_METHODS, true)
            || !is_string($proof['role'] ?? null)
            || !is_string($session['user_role_key'] ?? null)
            || !hash_equals($proof['role'], $session['user_role_key'])
            || !empty($session['pending_2fa'])
            || !empty($session['must_change_password'])) {
            return false;
        }

        $actorId = self::positiveInteger($session['user_id'] ?? null);
        $loginAt = self::positiveInteger($session['login_at'] ?? null);
        $proofActor = self::positiveInteger($proof['actor_id'] ?? null);
        $proofLogin = self::positiveInteger($proof['login_at'] ?? null);
        $verifiedAt = self::positiveInteger($proof['verified_at'] ?? null);

        return $actorId !== null
            && $actorId === $proofActor
            && $loginAt !== null
            && $loginAt === $proofLogin
            && $verifiedAt !== null
            && $verifiedAt >= $loginAt
            && $verifiedAt <= $now
            && $now - $loginAt < 28800;
    }

    private static function positiveInteger(mixed $value): ?int
    {
        if (!is_int($value) || $value <= 0) {
            return null;
        }
        return $value;
    }

    private static function sessionBinding(): ?string
    {
        if (session_status() !== PHP_SESSION_ACTIVE || session_id() === '') {
            return null;
        }
        // Server-side only: a rotated/new session must complete MFA again.
        return hash('sha256', session_id());
    }
}
