<?php
declare(strict_types=1);
require_once __DIR__ . '/PaymentStaffIdentityAdapter.php';
require_once __DIR__ . '/PaymentStaffAuthAssurance.php';

/**
 * Offline/isolated routing decision only, NOT an HTTP endpoint.
 * Explicitly disabled by default. Does not bypass the Core login flow,
 * MFA, or the existing server-side payment permission system.
 */
final class PaymentStaffDevRoutingGate
{
    private const PORTAL_PERMISSION = [
        'mis_admin' => 'payment.mis_overview',
        'accounting_admin' => 'report.view',
        'accounting_officer' => 'billing.individual.process',
        'cashier' => 'payment.cashier_dashboard',
    ];

    /** @param array<string,mixed> $session
     * @param array<string,string> $environment
     * @return array{allowed:bool,reason:string,portal_path:?string}
     */
    public static function evaluate(
        PaymentStaffIdentityAdapter $identity,
        array $session,
        array $environment,
        callable $permissionGranted,
        int $now
    ): array {
        $deny = static fn(string $why): array =>
            ['allowed' => false, 'reason' => $why, 'portal_path' => null];
        if (($environment['PAYMENT_DEV_ROUTING_ENABLED'] ?? '') !== '1'
            || ($environment['APP_ENV'] ?? '') !== 'development'
            || ($environment['PAYMENT_SYNTHETIC_IDENTITIES_ONLY'] ?? '') !== '1') {
            return $deny('DEV_ROUTE_DISABLED');
        }
        // An isolated machine/DB must additionally be verified by the test operator.
        // Neither loopback nor a DB name alone establishes isolation.
        if (!in_array(($environment['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true)) {
            return $deny('LOCAL_REQUEST_REQUIRED');
        }
        if (!PaymentStaffAuthAssurance::verified($session, $now)) {
            return $deny('MFA_ASSURANCE_REQUIRED');
        }
        $decision = $identity->evaluate($session, $now);
        if (!$decision['allowed']) {
            return $deny($decision['reason']);
        }
        $role = $decision['role'];
        $permission = self::PORTAL_PERMISSION[$role] ?? null;
        if ($permission === null) {
            return $deny('ROLE_NOT_ALLOWED');
        }
        try {
            if ($permissionGranted($role, $permission) !== true) {
                return $deny('PERMISSION_DENIED');
            }
        } catch (Throwable) {
            return $deny('PERMISSION_UNAVAILABLE');
        }
        return ['allowed' => true, 'reason' => 'AUTHORIZED_DEV_ROUTE',
            'portal_path' => $decision['portal_path']];
    }
}
