<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentStaffDevRoutingGate.php';

/**
 * Isolated development handoff from a TRUSTED SMS2 Core factor-verification
 * completion into the four-role Payment portal routing policy.
 *
 * This has no HTTP endpoint, does not verify passwords/OTP/passkey credentials,
 * and is NOT connected to SMS2 Core login handlers or production pages.
 * Callers must never use request-body method names as proof of authentication.
 * Production identity ownership and G0 approval remain outstanding.
 */
final class PaymentStaffDevLoginHandoff
{
    /**
     * Invoke only AFTER authoritative Core has verified TOTP/WebAuthn, rotated
     * the PHP session, and populated its server-side login/session fields.
     *
     * @param array<string,mixed> $session Trusted server-side Core PHP session
     * @param array<string,string> $environment Server-owned development switches
     * @return array{allowed:bool,reason:string,portal_path:?string}
     */
    public static function fromVerifiedCoreFactor(
        array &$session,
        string $verifiedMethod,
        PaymentStaffIdentityAdapter $identity,
        array $environment,
        callable $permissionGranted,
        int $now
    ): array {
        $deny = static fn(string $reason): array => [
            'allowed' => false,
            'reason' => $reason,
            'portal_path' => null,
        ];

        // Do not stamp even a valid factor when outside a verified isolated
        // development environment. Loopback alone is not proof of isolation.
        if (($environment['APP_ENV'] ?? '') !== 'development'
            || ($environment['PAYMENT_DEV_ROUTING_ENABLED'] ?? '') !== '1'
            || ($environment['PAYMENT_SYNTHETIC_IDENTITIES_ONLY'] ?? '') !== '1'
            || !in_array(($environment['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true)) {
            PaymentStaffAuthAssurance::clear($session);
            return $deny('DEV_ROUTE_DISABLED');
        }

        if (!PaymentStaffAuthAssurance::stamp($session, $verifiedMethod, $now)) {
            return $deny('MFA_ASSURANCE_REQUIRED');
        }

        $decision = PaymentStaffDevRoutingGate::evaluate(
            $identity,
            $session,
            $environment,
            $permissionGranted,
            $now
        );
        if (!$decision['allowed']) {
            // A failed identity/permission boundary must not leave a usable
            // payment assurance record in a retained Core session.
            PaymentStaffAuthAssurance::clear($session);
        }

        return $decision;
    }
}
