<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentStaffAccessPolicy.php';

/**
 * Read-only bridge between the existing authoritative SMS2 Core identity and
 * the Payment-only four-role session policy.
 *
 * No password checks, session creation, credential store, or Payment DB writes.
 * Caller supplies the Core session created by existing SMS2 login and a
 * trusted Core generation reader (smsUserKickEpoch). Never accept these
 * values from a request body or client-side claims.
 *
 * Not wired to production routes while institutional G0 remains NO-GO.
 */
final class PaymentStaffIdentityAdapter
{
    /** Read Core's generation without treating an unreadable settings table as zero. */
    public static function readCoreGeneration(PDO $core, int $actorId): int
    {
        if ($actorId < 1) throw new InvalidArgumentException('Invalid Core actor');
        $query = $core->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
        $query->execute(['user_kick_epoch_' . $actorId]);
        $value = $query->fetchColumn();
        if ($value === false) return 0; // Core's untouched initial generation.
        if (!is_string($value) || !preg_match('/^(?:0|[1-9][0-9]*)$/D', $value)) {
            throw new RuntimeException('Core generation unavailable');
        }
        $generation = filter_var($value, FILTER_VALIDATE_INT);
        if ($generation === false || $generation < 0) throw new RuntimeException('Core generation unavailable');
        return $generation;
    }
    private const PORTALS = [
        'mis_admin' => '/modules/payment/pages/mis_admin/overview.php',
        'accounting_admin' => '/modules/payment/pages/accounting_admin/dashboard.php',
        'accounting_officer' => '/modules/payment/pages/accounting/dashboard.php',
        'cashier' => '/modules/payment/pages/cashier/dashboard.php',
    ];

    private Closure $loadActor;
    private Closure $loadGeneration;

    public function __construct(callable $loadActor, callable $loadGeneration)
    {
        $this->loadActor = Closure::fromCallable($loadActor);
        $this->loadGeneration = Closure::fromCallable($loadGeneration);
    }

    /**
     * Optional production-shaped Core read adapter for approved integration.
     * The PDO connection must point at the authoritative Core DB, never
     * the Payment financial DB. The epoch callback is provided by SMS2 Core,
     * not inferred from the users table.
     */
    public static function withCorePdo(PDO $core, callable $coreGeneration): self
    {
        return new self(
            static function (int $actorId) use ($core): ?array {
                $query = $core->prepare(
                    'SELECT id, role_key, status FROM users WHERE id = :actor_id LIMIT 1'
                );
                $query->execute([':actor_id' => $actorId]);
                $row = $query->fetch(PDO::FETCH_ASSOC);
                return is_array($row) ? $row : null;
            },
            $coreGeneration
        );
    }

    /**
     * @param array<string,mixed> $session Trusted server-side PHP session
     * @return array{allowed:bool,reason:string,role:?string,actor_id:?int,portal_path:?string}
     */
    public function evaluate(array $session, int $now): array
    {
        $actorId = filter_var($session['user_id'] ?? null, FILTER_VALIDATE_INT);
        if ($actorId === false || $actorId < 1) {
            return self::denied('AUTHENTICATION_REQUIRED');
        }

        try {
            $actor = ($this->loadActor)($actorId);
            if ($actor !== null && !is_array($actor)) {
                return self::denied('IDENTITY_UNAVAILABLE');
            }
            if (is_array($actor)) {
                $generation = ($this->loadGeneration)($actorId);
                if (!is_int($generation) || $generation < 0) {
                    return self::denied('IDENTITY_UNAVAILABLE');
                }
                $actor['kick_epoch'] = $generation;
            }
        } catch (Throwable) {
            // Do not expose Core DB internals or secrets in user-facing results.
            return self::denied('IDENTITY_UNAVAILABLE');
        }

        $decision = PaymentStaffAccessPolicy::evaluate($session, $actor, $now);
        return [
            'allowed' => $decision['allowed'],
            'reason' => $decision['reason'],
            'role' => $decision['role'],
            'actor_id' => $decision['actor_id'],
            'portal_path' => $decision['allowed'] ? self::PORTALS[$decision['role']] : null,
        ];
    }

    /** @return array{allowed:bool,reason:string,role:null,actor_id:null,portal_path:null} */
    private static function denied(string $reason): array
    {
        return [
            'allowed' => false,
            'reason' => $reason,
            'role' => null,
            'actor_id' => null,
            'portal_path' => null,
        ];
    }
}
