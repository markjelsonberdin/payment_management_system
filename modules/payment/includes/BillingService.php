<?php
/**
 * Billing Service
 * Legacy direct billing writers are retired (Phase 2C / S0-3 / V-10).
 * All new billing writes flow exclusively through PublishedScheduleBillingWriter + ReadyBillingService.
 * Read-only SOA retrieval remains available for historical records.
 */
require_once __DIR__ . '/billing/PublishedBillingTermResolver.php';

class BillingService {
    private $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function generateBilling($studentId, $academicYear, $semester, $billingType, $feeIds, $discountAmount = 0.00, $generatedBy = null, ?string $itemContext = null) {
        throw new PublishedBillingException('LEGACY_BILLING_RETIRED', 'Direct legacy billing generation is retired. Use the canonical Ready to bill workspace.', 409);
    }

    public function appendFeesToBilling($billingId, $feeIds, $context, $addedBy = null) {
        throw new PublishedBillingException('LEGACY_BILLING_RETIRED', 'Direct legacy billing append is retired. Use the canonical Ready to bill workspace.', 409);
    }

    /**
     * Retrieves a structured billing invoice for read-only SOA inspection.
     *
     * @param int $billingId
     * @return array|null
     */
    public function getBillingData($billingId) {
        $stmt = $this->pdo->prepare("
            SELECT b.*, s.student_number, s.full_name
            FROM billing b
            JOIN students s ON b.student_id = s.student_id
            WHERE b.billing_id = :bid
        ");
        $stmt->execute([':bid' => $billingId]);
        $billing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$billing) {
            return null;
        }

        $stmtItems = $this->pdo->prepare("
            SELECT bi.*, COALESCE(NULLIF(bi.group_name_snapshot,''), fc.category_name, 'Uncategorized') AS resolved_category_name,
                   COALESCE(bi.allocation_priority_snapshot, fc.priority_order, 999) AS resolved_priority
            FROM billing_items bi
            LEFT JOIN fees f ON bi.fee_id = f.fee_id
            LEFT JOIN fee_categories fc ON f.category_id = fc.category_id
            WHERE bi.billing_id = :bid
            ORDER BY resolved_priority ASC, bi.billing_item_id ASC
        ");
        $stmtItems->execute([':bid' => $billingId]);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        $groupedItems = [];
        foreach ($items as $item) {
            $cat = $item['resolved_category_name'] ?? 'Uncategorized';
            if (!isset($groupedItems[$cat])) {
                $groupedItems[$cat] = [];
            }
            $groupedItems[$cat][] = [
                'billing_item_id' => $item['billing_item_id'],
                'fee_name' => $item['fee_name'],
                'amount' => $item['amount'],
                'paid_amount' => $item['paid_amount'],
                'remaining_amount' => $item['remaining_amount'],
                'status' => $item['status']
            ];
        }

        $billing['breakdown'] = $groupedItems;
        return $billing;
    }
}
