<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentStaffDevLoginHandoff.php';

/**
 * Default-off bridge from already verified SMS2 Core TOTP / passkey completion.
 *
 * The real handlers invoke this only AFTER successful factor verification and
 * smsCompleteLoginSession(). No separate Payment credentials or staff registry.
 *
 * IMPORTANT: Development-only. These environment toggles are not proof that a
 * machine/DB is isolated; the operator must verify that independently.
 * G0 remains NO-GO for production identity integration and deployment.
 */
final class PaymentStaffDevCoreLoginBridge
{
    private const STAFF_ROLES = ['mis_admin', 'accounting_admin', 'accounting_officer', 'cashier'];

    /** Only trusted handler code may invoke this AFTER a verified TOTP result.
     * @return array{allowed:bool,reason:string,portal_path:?string}|null
     */
    public static function afterVerifiedTotp(): ?array
    {
        return self::fromCurrentCore('totp');
    }

    /** Only trusted handler code may invoke this AFTER WebAuthn assertion verification.
     * @return array{allowed:bool,reason:string,portal_path:?string}|null
     */
    public static function afterVerifiedPasskey(): ?array
    {
        return self::fromCurrentCore('passkey');
    }

    /** @return array{allowed:bool,reason:string,portal_path:?string}|null */
    private static function fromCurrentCore(string $method): ?array
    {
        $env = [
            'APP_ENV' => (string) (getenv('APP_ENV') ?: ''),
            'PAYMENT_DEV_AUTH_BRIDGE_ENABLED' => (string) (getenv('PAYMENT_DEV_AUTH_BRIDGE_ENABLED') ?: ''),
            'PAYMENT_DEV_ROUTING_ENABLED' => (string) (getenv('PAYMENT_DEV_ROUTING_ENABLED') ?: ''),
            'PAYMENT_SYNTHETIC_IDENTITIES_ONLY' => (string) (getenv('PAYMENT_SYNTHETIC_IDENTITIES_ONLY') ?: ''),
            'REMOTE_ADDR' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
        ];

        if (!self::enabled($env) || !self::staffSession($_SESSION)) {
            return null;
        }
        // No Core changes, no Payment DB writes. The existing SMS2 Core
        // functions remain the source of identity, revocation and permissions.
        try {
            $core = function_exists('db') ? db() : null;
            return self::evaluate(
                $method,
                $_SESSION,
                $env,
                $core instanceof PDO ? $core : null,
                static fn(int $id): int => PaymentStaffIdentityAdapter::readCoreGeneration($core, $id),
                static fn(string $role, string $capability): bool =>
                    paymentEffectivePermission($role, $capability),
                time()
            );
        } catch (Throwable) {
            PaymentStaffAuthAssurance::clear($_SESSION);
            return self::denied('CORE_AUTH_UNAVAILABLE');
        }
    }

    /** @param array<string,string> $env */
    public static function enabled(array $env): bool
    {
        return ($env['APP_ENV'] ?? '') === 'development'
            && ($env['PAYMENT_DEV_AUTH_BRIDGE_ENABLED'] ?? '') === '1'
            && ($env['PAYMENT_DEV_ROUTING_ENABLED'] ?? '') === '1'
            && ($env['PAYMENT_SYNTHETIC_IDENTITIES_ONLY'] ?? '') === '1'
            && in_array(($env['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true);
    }

    /**
     * Testable bridge equivalent to the runtime Core integration.
     * Requires the caller to have JUST verified the factor server-side.
     * Rejects all other methods, including password and email OTP.
     *
     * @param array<string,mixed> $session
     * @param array<string,string> $env
     * @return array{allowed:bool,reason:string,portal_path:?string}|null
     */
    public static function evaluate(
        string $method,
        array &$session,
        array $env,
        ?PDO $core,
        callable $generation,
        callable $permissionGranted,
        int $now
    ): ?array {
        if (!self::enabled($env) || !self::staffSession($session)) {
            return null;
        }
        if (!in_array($method, ['totp', 'passkey'], true)) {
            PaymentStaffAuthAssurance::clear($session);
            return self::denied('UNTRUSTED_FACTOR');
        }
        if (!$core instanceof PDO) {
            PaymentStaffAuthAssurance::clear($session);
            return self::denied('CORE_AUTH_UNAVAILABLE');
        }
        $identity = PaymentStaffIdentityAdapter::withCorePdo($core, $generation);
        return PaymentStaffDevLoginHandoff::fromVerifiedCoreFactor(
            $session, $method, $identity, $env, $permissionGranted, $now
        );
    }

    /** @param array<string,mixed> $session */
    private static function staffSession(array $session): bool
    {
        return in_array(($session['user_role_key'] ?? null), self::STAFF_ROLES, true);
    }

    /** @return array{allowed:false,reason:string,portal_path:null} */
    private static function denied(string $reason): array
    {
        return ['allowed' => false, 'reason' => $reason, 'portal_path' => null];
    }
}
