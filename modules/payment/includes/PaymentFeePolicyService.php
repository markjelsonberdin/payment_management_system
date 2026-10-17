<?php

declare(strict_types=1);

require_once __DIR__ . '/SchoolSalesCatalogMutationInfrastructure.php';

final class PaymentFeePolicyService
{
    public const POLICIES = ['pass_to_student', 'absorb_by_school'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly SchoolSalesCatalogMutationInfrastructure $mutations
    ) {
    }

    /** @param array{id:int,name:string,role:string} $actor @return array<string,mixed> */
    public function update(mixed $policy, string $correlationId, array $actor): array
    {
        if (!is_string($policy) || !in_array($policy, self::POLICIES, true)) {
            throw new InvalidArgumentException('FEE_POLICY_INVALID');
        }
        CatalogCorrelationId::assertValid($correlationId);
        return $this->mutations->execute($correlationId, ['fee_policy' => $policy], [
            'action' => 'PAYMENT_FEE_POLICY_UPDATED',
            'module_key' => 'payment',
            'entity_type' => 'payment_fee_policy',
            'entity_id' => null,
            'detail' => 'Payment processing fee responsibility policy updated.',
            'before_state' => null,
            'after_state' => ['fee_policy' => $policy],
            'actor_user_id' => $actor['id'],
            'actor_user_name' => $actor['name'],
            'actor_role_key' => $actor['role'],
            'actor_ip_address' => function_exists('smsClientIp') ? smsClientIp() : null,
            'actor_user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ], function (PDO $pdo) use ($policy): CatalogMutationOutcome {
            $lockSql = "SELECT setting_value FROM payment_gateway_settings WHERE setting_key = 'fee_policy'";
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') $lockSql .= ' FOR UPDATE';
            $current = $pdo->query($lockSql)->fetchColumn();
            $before = $current === false ? null : (string) $current;
            $upsert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? 'INSERT INTO payment_gateway_settings (setting_key, setting_value) VALUES (?, ?) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value'
                : 'INSERT INTO payment_gateway_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)';
            $stmt = $pdo->prepare($upsert);
            $stmt->execute(['fee_policy', $policy]);
            return new CatalogMutationOutcome(
                ['fee_policy' => $policy],
                ['before_state' => ['fee_policy' => $before], 'after_state' => ['fee_policy' => $policy]]
            );
        });
    }

    /** @return array{value:string,persisted:bool} */
    public function current(): array
    {
        $stmt = $this->pdo->query("SELECT setting_value FROM payment_gateway_settings WHERE setting_key = 'fee_policy'");
        $value = $stmt->fetchColumn();
        $persisted = $value !== false && in_array((string) $value, self::POLICIES, true);
        return ['value' => $persisted ? (string) $value : 'absorb_by_school', 'persisted' => $persisted];
    }

    /** @return list<array<string,mixed>> */
    public function history(int $limit = 20): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT actor_user_name, actor_role_key, before_state, after_state, created_at,
                    correlation_id, delivery_status
             FROM payment_audit_outbox
             WHERE entity_type = 'payment_fee_policy' AND action = 'PAYMENT_FEE_POLICY_UPDATED'
             ORDER BY created_at DESC, audit_outbox_id DESC LIMIT " . max(1, min(100, $limit))
        );
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$row) {
            foreach (['before_state', 'after_state'] as $field) {
                $decoded = json_decode((string) ($row[$field] ?? ''), true);
                $row[$field] = is_array($decoded) ? $decoded : [];
            }
        }
        unset($row);
        return $rows;
    }
}
