<?php
declare(strict_types=1);

require_once __DIR__ . '/BillingService.php';

/**
 * Legacy category-based bulk billing workflow — RETIRED (Phase 2C / S0-3 / V-10).
 * All active bulk billing runs exclusively through ReadyBillingService + PublishedScheduleBillingWriter.
 * Read-only historical campaign inspection remains available.
 */
final class FeeBillingWorkflow
{
    private PDO $pdo;

    public function __construct(PDO $pdo) { $this->pdo = $pdo; }

    public function available(): bool
    {
        try {
            foreach (['fee_billing_campaigns', 'fee_billing_campaign_items', 'fee_billing_assignments', 'payment_notifications'] as $table) {
                $stmt = $this->pdo->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
                $stmt->execute([$table]);
                if (!$stmt->fetchColumn()) return false;
            }
            return true;
        } catch (Throwable) { return false; }
    }

    public function generationEnabled(): bool { return false; }

    public function submitCategory(int $categoryId, string $year, string $semester, string $level, int $actor): int
    {
        throw new PublishedBillingException('LEGACY_BILLING_RETIRED', 'Legacy category billing is retired. Use the canonical Ready to bill workspace.', 409);
    }

    public function get(int $campaignId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT c.* FROM fee_billing_campaigns c WHERE c.campaign_id = ?');
        $stmt->execute([$campaignId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function list(): array
    {
        return $this->pdo->query('SELECT c.* FROM fee_billing_campaigns c ORDER BY c.submitted_at DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function items(array $campaign): array
    {
        if (empty($campaign['category_id'])) return [];
        $stmt = $this->pdo->prepare('SELECT fee_id, fee_name_snapshot, amount_snapshot FROM fee_billing_campaign_items WHERE campaign_id = ? ORDER BY campaign_item_id');
        $stmt->execute([$campaign['campaign_id']]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function preview(array $campaign, int $limit = 25): array
    {
        throw new PublishedBillingException('LEGACY_BILLING_RETIRED', 'Legacy category billing preview is retired. Use the canonical Ready to bill workspace.', 409);
    }

    public function start(int $campaignId, int $actor): bool
    {
        throw new PublishedBillingException('LEGACY_BILLING_RETIRED', 'Legacy category billing is retired. Use the canonical Ready to bill workspace.', 409);
    }

    public function runChunk(int $campaignId, int $actor, int $chunkSize = 25): array
    {
        throw new PublishedBillingException('LEGACY_BILLING_RETIRED', 'Legacy category billing is retired. Use the canonical Ready to bill workspace.', 409);
    }

    public function retryFailures(int $campaignId): bool
    {
        throw new PublishedBillingException('LEGACY_BILLING_RETIRED', 'Legacy category billing is retired. Use the canonical Ready to bill workspace.', 409);
    }
}
