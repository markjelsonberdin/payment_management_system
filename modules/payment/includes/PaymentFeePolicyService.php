<?php

declare(strict_types=1);

require_once __DIR__ . '/SchoolSalesCatalogMutationInfrastructure.php';
require_once __DIR__ . '/ServiceSettingsRepository.php';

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
            $repo = new ServiceSettingsRepository($pdo);
            $before = $repo->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy');
            $repo->put(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', $policy, 'pass_to_student or absorb_by_school');
            return new CatalogMutationOutcome(
                ['fee_policy' => $policy],
                ['before_state' => ['fee_policy' => $before], 'after_state' => ['fee_policy' => $policy]]
            );
        });
    }

    /** @return array{value:string,persisted:bool} */
    public function current(): array
    {
        $repo = new ServiceSettingsRepository($this->pdo);
        $value = $repo->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy');
        $persisted = $value !== null && in_array($value, self::POLICIES, true);
        return ['value' => $persisted ? $value : 'absorb_by_school', 'persisted' => $persisted];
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
