<?php
declare(strict_types=1);
require_once __DIR__ . '/PaymentStaffIdentityAdapter.php';
require_once __DIR__ . '/PaymentStaffAuthAssurance.php';

/**
 * Default-OFF Payment staff route guard for isolated DEVELOPMENT ONLY.
 * This is a secondary gate; existing per-endpoint RBAC and object ownership
 * checks remain mandatory. Does not modify credentials, sessions, DB or data.
 */
final class PaymentStaffDevRouteEnforcement
{
    private const STAFF_ROLES = ['mis_admin','accounting_admin','accounting_officer','cashier'];

    /** @param array<string,string> $environment */
    public static function enabled(array $environment): bool
    {
        return ($environment['APP_ENV'] ?? '') === 'development'
            && ($environment['PAYMENT_DEV_AUTH_BRIDGE_ENABLED'] ?? '') === '1'
            && ($environment['PAYMENT_DEV_ROUTING_ENABLED'] ?? '') === '1'
            && ($environment['PAYMENT_STAFF_MFA_ENFORCEMENT'] ?? '') === '1'
            && ($environment['PAYMENT_SYNTHETIC_IDENTITIES_ONLY'] ?? '') === '1'
            && in_array(($environment['REMOTE_ADDR'] ?? ''), ['127.0.0.1','::1'], true);
    }

    public static function target(string $script, string $role): bool
    {
        if (!in_array($role, self::STAFF_ROLES, true)) return false;
        $path = str_replace('\\', '/', $script);
        if (preg_match('~(?:^|/)modules/payment/api/paymongo/webhook\\.php$~D', $path)) return false;
        return (bool) preg_match('~(?:^|/)modules/payment/(?:pages/[^?]+\\.php|api/[^?]+\\.php|index\\.php)$~D', $path);
    }

    /**
     * @param array<string,mixed> $session
     * @param array<string,string> $environment
     * @return array{allowed:bool,reason:string}
     */
    public static function evaluate(
        array $session, string $script, array $environment,
        ?array $actor, ?int $currentEpoch, int $now
    ): array {
        if (!self::enabled($environment)
            || !self::target($script, (string)($session['user_role_key'] ?? ''))) {
            return ['allowed' => true, 'reason' => 'NOT_IN_SCOPE'];
        }
        if (!PaymentStaffAuthAssurance::verified($session, $now)) {
            return ['allowed' => false, 'reason' => 'MFA_ASSURANCE_REQUIRED'];
        }
        if ($actor === null || !is_int($currentEpoch)) {
            return ['allowed' => false, 'reason' => 'CORE_IDENTITY_UNAVAILABLE'];
        }
        $actor['kick_epoch'] = $currentEpoch;
        $decision = PaymentStaffAccessPolicy::evaluate($session, $actor, $now);
        return ['allowed' => $decision['allowed'], 'reason' => $decision['reason']];
    }

    /**
     * Called from shared Core requireAuth() and requirePaymentPermission().
     * Server-side environment only; no client-supplied flags or tokens.
     */
    public static function enforceCurrentRequest(): void
    {
        $session = is_array($_SESSION ?? null) ? $_SESSION : [];
        $script = (string)($_SERVER['SCRIPT_NAME'] ?? '');
        $role = (string)($session['user_role_key'] ?? '');
        $env = [
            'APP_ENV' => (string)(getenv('APP_ENV') ?: ''),
            'PAYMENT_DEV_AUTH_BRIDGE_ENABLED' => (string)(getenv('PAYMENT_DEV_AUTH_BRIDGE_ENABLED') ?: ''),
            'PAYMENT_DEV_ROUTING_ENABLED' => (string)(getenv('PAYMENT_DEV_ROUTING_ENABLED') ?: ''),
            'PAYMENT_STAFF_MFA_ENFORCEMENT' => (string)(getenv('PAYMENT_STAFF_MFA_ENFORCEMENT') ?: ''),
            'PAYMENT_SYNTHETIC_IDENTITIES_ONLY' => (string)(getenv('PAYMENT_SYNTHETIC_IDENTITIES_ONLY') ?: ''),
            'REMOTE_ADDR' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        ];
        if (!self::enabled($env) || !self::target($script, $role)) return;
        $actor = null;
        $generation = null;
        try {
            $userId = $session['user_id'] ?? null;
            if (is_int($userId) && $userId > 0 && function_exists('db')) {
                $core = db();
                if ($core instanceof PDO) {
                    $query = $core->prepare('SELECT id,role_key,status FROM users WHERE id = ? LIMIT 1');
                    $query->execute([$userId]);
                    $row = $query->fetch(PDO::FETCH_ASSOC);
                    $actor = is_array($row) ? $row : null;
                    if (function_exists('smsUserKickEpoch')) {
                        $generation = smsUserKickEpoch($userId);
                    }
                }
            }
        } catch (Throwable) {
            // No Core exception information exposed in an HTTP response.
        }
        $decision = self::evaluate($session, $script, $env, $actor, $generation, time());
        if (!$decision['allowed']) {
            http_response_code(403);
            header('Cache-Control: no-store');
            header('Content-Type: text/plain; charset=utf-8');
            exit('403 Forbidden: Payment staff security verification required.');
        }
    }
}
