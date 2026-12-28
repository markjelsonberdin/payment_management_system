<?php
declare(strict_types=1);

/**
 * Billing Service
 * Legacy direct billing writers are retired (Phase 2C / S0-3 / V-10).
 * All new billing writes flow exclusively through PublishedScheduleBillingWriter + ReadyBillingService.
 * Read-only SOA retrieval hydrates authoritative exact-centavo balances via StudentBalanceReadModelService.
 */
require_once __DIR__ . '/billing/PublishedBillingTermResolver.php';
require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/StudentBalanceReadModelService.php';
require_once __DIR__ . '/StudentCreditLedgerService.php';

class BillingService {
    private const MAX_CENTAVOS = 999999999999; // DECIMAL(12,2)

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
     * Retrieves an authoritative read-only SOA view hydrated from StudentBalanceReadModelService
     * and StudentCreditLedgerService using exact integer centavos (zero PHP floats).
     *
     * Preserves legacy top-level keys + 'breakdown', and exposes canonical
     * 'billing', 'items', 'summary', and 'student_credit' structures.
     *
     * @param int|string $billingId
     * @return array|null
     */
    public function getBillingData($billingId): ?array {
        $id = (int) $billingId;
        if ($id <= 0) {
            return null;
        }

        $stmt = $this->pdo->prepare("
            SELECT b.*, s.student_number, s.full_name
            FROM billing b
            JOIN students s ON b.student_id = s.student_id
            WHERE b.billing_id = :bid
        ");
        $stmt->execute([':bid' => $id]);
        $billingRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$billingRow) {
            return null;
        }

        $readModel = new StudentBalanceReadModelService($this->pdo);
        $readModelSummary = $readModel->billingSummary($id);
        if ($readModelSummary === null) {
            return null;
        }

        $netAdjCentavos = (int) $readModelSummary['debit_adjustments_centavos']
            - (int) $readModelSummary['credit_adjustments_centavos'];
        $summary = $readModelSummary;
        $summary['original_total_centavos'] = (int) $readModelSummary['original_gross_centavos'];
        $summary['original_total'] = (string) $readModelSummary['original_gross'];
        $summary['net_adjustments_centavos'] = $netAdjCentavos;
        $summary['net_adjustments'] = PaymentMoney::signedCentavosToDecimalString($netAdjCentavos);

        $studentId = (int) $billingRow['student_id'];
        $creditBalance = $this->hasTable('student_credit_ledger')
            ? (new StudentCreditLedgerService($this->pdo))->studentCreditBalance($studentId)
            : [
                'student_id' => $studentId,
                'deposits_centavos' => 0,
                'deposits_total' => '0.00',
                'applications_centavos' => 0,
                'applications_total' => '0.00',
                'refunds_centavos' => 0,
                'refunds_total' => '0.00',
                'available_credit_centavos' => 0,
                'available_credit' => '0.00',
                'never_auto_expires' => true,
                'as_of_cutoff' => null,
                'timezone' => 'Asia/Manila',
                'entries' => [],
            ];

        $rmItemsById = [];
        foreach ($readModelSummary['items'] as $rmItem) {
            $rmItemsById[(int) $rmItem['billing_item_id']] = $rmItem;
        }

        $stmtItems = $this->pdo->prepare("
            SELECT bi.billing_item_id,
                   bi.fee_id,
                   bi.fee_name,
                   COALESCE(NULLIF(bi.group_name_snapshot,''), fc.category_name, 'Uncategorized') AS resolved_category_name,
                   COALESCE(bi.allocation_priority_snapshot, fc.priority_order, 999) AS resolved_priority
            FROM billing_items bi
            LEFT JOIN fees f ON bi.fee_id = f.fee_id
            LEFT JOIN fee_categories fc ON f.category_id = fc.category_id
            WHERE bi.billing_id = :bid
            ORDER BY resolved_priority ASC, bi.billing_item_id ASC
        ");
        $stmtItems->execute([':bid' => $id]);
        $itemRows = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

        $enrichedItems = [];
        $groupedItems = [];
        foreach ($itemRows as $row) {
            $itemId = (int) $row['billing_item_id'];
            $cat = (string) ($row['resolved_category_name'] ?? 'Uncategorized');
            $rmItem = $rmItemsById[$itemId] ?? null;
            if ($rmItem === null) {
                continue;
            }

            $itemNetAdjCentavos = (int) $rmItem['debit_adjustments_centavos']
                - (int) $rmItem['credit_adjustments_centavos'];
            $itemPaidAndCreditedCentavos = (int) $rmItem['net_allocated_centavos']
                + (int) $rmItem['credit_applications_centavos'];
            $itemPaidAndCreditedDecimal = PaymentMoney::fromCentavos($itemPaidAndCreditedCentavos, self::MAX_CENTAVOS)->toDecimalString();

            $enriched = [
                'billing_item_id' => $itemId,
                'fee_id' => $rmItem['fee_id'],
                'fee_name' => (string) $rmItem['fee_name'],
                'category_name' => $cat,
                'original_amount_centavos' => (int) $rmItem['original_amount_centavos'],
                'original_amount' => (string) $rmItem['original_amount'],
                'debit_adjustments_centavos' => (int) $rmItem['debit_adjustments_centavos'],
                'debit_adjustments' => (string) $rmItem['debit_adjustments'],
                'credit_adjustments_centavos' => (int) $rmItem['credit_adjustments_centavos'],
                'credit_adjustments' => (string) $rmItem['credit_adjustments'],
                'net_adjustments_centavos' => $itemNetAdjCentavos,
                'net_adjustments' => PaymentMoney::signedCentavosToDecimalString($itemNetAdjCentavos),
                'effective_amount_centavos' => (int) $rmItem['effective_amount_centavos'],
                'effective_amount' => (string) $rmItem['effective_amount'],
                'valid_allocations_centavos' => (int) $rmItem['valid_allocations_centavos'],
                'valid_allocations' => (string) $rmItem['valid_allocations'],
                'allocation_reversals_centavos' => (int) $rmItem['allocation_reversals_centavos'],
                'allocation_reversals' => (string) $rmItem['allocation_reversals'],
                'net_allocated_centavos' => (int) $rmItem['net_allocated_centavos'],
                'net_allocated' => (string) $rmItem['net_allocated'],
                'credit_applications_centavos' => (int) $rmItem['credit_applications_centavos'],
                'credit_applications' => (string) $rmItem['credit_applications'],
                'net_paid_and_credited_centavos' => $itemPaidAndCreditedCentavos,
                'net_paid_and_credited' => $itemPaidAndCreditedDecimal,
                'outstanding_centavos' => (int) $rmItem['outstanding_centavos'],
                'outstanding' => (string) $rmItem['outstanding'],
                'amount' => (string) $rmItem['effective_amount'],
                'paid_amount' => $itemPaidAndCreditedDecimal,
                'remaining_amount' => (string) $rmItem['outstanding'],
                'status' => (string) $rmItem['status'],
                'posted_adjustments' => $rmItem['posted_adjustments'],
                'pending_corrections' => $rmItem['pending_corrections'],
            ];

            $enrichedItems[] = $enriched;
            if (!isset($groupedItems[$cat])) {
                $groupedItems[$cat] = [];
            }
            $groupedItems[$cat][] = $enriched;
        }

        $billingHeader = $billingRow;
        $billingHeader['total_amount'] = $summary['effective_total'];
        $billingHeader['remaining_balance'] = $summary['outstanding_balance'];
        $billingHeader['billing_status'] = $summary['billing_status'];
        $billingHeader['original_total'] = $summary['original_total'];
        $billingHeader['net_adjustments'] = $summary['net_adjustments'];
        $billingHeader['effective_total'] = $summary['effective_total'];
        $billingHeader['net_allocated'] = $summary['net_allocated'];
        $billingHeader['credit_applications'] = $summary['credit_applications'];
        $billingHeader['outstanding_balance'] = $summary['outstanding_balance'];

        $result = $billingHeader;
        $result['billing'] = $billingHeader;
        $result['items'] = $enrichedItems;
        $result['breakdown'] = $groupedItems;
        $result['summary'] = $summary;
        $result['student_credit'] = $creditBalance;

        return $result;
    }

    private function hasTable(string $table): bool {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $q = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");
            $q->execute([$table]);
            return (bool) $q->fetchColumn();
        }
        $q = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $q->execute([$table]);
        return (bool) $q->fetchColumn();
    }
}
