<?php
declare(strict_types=1);

/**
 * Phase 3 (Database Migration Foundation): Strictly Read-Only Legacy Anomaly Auditor
 * (`DATABASE_PRESERVATION_PLAN.md` Stage 2).
 *
 * Classifies historical data anomalies without EVER deleting, mutating, or silently rewriting records:
 *  - `dq01_blank_payment_status` (BLOCKER): payments with blank or unexpected status
 *  - `allocation_paid_mismatches` (BLOCKER): billing_items.paid_amount != SUM(payment_allocations.allocated_amount)
 *  - `verified_payments_missing_verified_at` (WARNING): verified payments lacking verified_at timestamp
 *  - `unlinked_legacy_billing_items` (INFO_PRESERVE_READONLY): historical billing_items with fee_group_version_id IS NULL
 *  - `historical_discounts` (INFO_PRESERVE_READONLY): billing rows with discount_amount > 0
 *  - `duplicate_hellomoney_references` (INFO_ALLOW_AND_FLAG): multiple concerns sharing a HelloMoney reference
 */
final class LegacyAnomalyAuditor
{
    private const SAMPLE_LIMIT = 50;

    public function __construct(private readonly PDO $paymentPdo) {}

    /** @return array<string,mixed> */
    public function audit(): array
    {
        $anomalies = [
            'dq01_blank_payment_status' => $this->checkBlankPaymentStatus(),
            'allocation_paid_mismatches' => $this->checkAllocationPaidMismatches(),
            'verified_payments_missing_verified_at' => $this->checkVerifiedMissingTimestamp(),
            'unlinked_legacy_billing_items' => $this->checkUnlinkedLegacyBillingItems(),
            'historical_discounts' => $this->checkHistoricalDiscounts(),
            'duplicate_hellomoney_references' => $this->checkDuplicateHelloMoneyRefs(),
        ];

        $hasBlockers = false;
        $hasWarnings = false;
        foreach ($anomalies as $item) {
            if ($item['count'] > 0 && $item['severity'] === 'BLOCKER') {
                $hasBlockers = true;
            }
            if ($item['count'] > 0 && $item['severity'] === 'WARNING') {
                $hasWarnings = true;
            }
        }

        return [
            'audited_at_manila' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format(DateTimeInterface::ATOM),
            'read_only_guarantee' => true,
            'has_blockers' => $hasBlockers,
            'has_warnings' => $hasWarnings,
            'anomalies' => $anomalies,
        ];
    }

    /** @return array{severity:string,handling:string,count:int,sample_ids:list<int|string>} */
    private function checkBlankPaymentStatus(): array
    {
        $cnt = (int) $this->paymentPdo->query(
            "SELECT COUNT(*) FROM payments WHERE payment_status IS NULL OR TRIM(CAST(payment_status AS CHAR)) = ''"
        )->fetchColumn();
        $ids = $cnt > 0
            ? array_map('intval', $this->paymentPdo->query(
                "SELECT payment_id FROM payments WHERE payment_status IS NULL OR TRIM(CAST(payment_status AS CHAR)) = '' ORDER BY payment_id ASC LIMIT " . self::SAMPLE_LIMIT
            )->fetchAll(PDO::FETCH_COLUMN))
            : [];

        return [
            'severity' => 'BLOCKER',
            'handling' => 'Quarantine in exception report; preserve raw row; require Accounting reconciliation before status resolution.',
            'count' => $cnt,
            'sample_ids' => $ids,
        ];
    }

    /** @return array{severity:string,handling:string,count:int,sample_ids:list<int>} */
    private function checkAllocationPaidMismatches(): array
    {
        $sql = "SELECT bi.billing_item_id
                FROM billing_items bi
                LEFT JOIN (
                    SELECT billing_item_id, COALESCE(SUM(allocated_amount), 0.00) AS alloc_sum
                    FROM payment_allocations
                    GROUP BY billing_item_id
                ) pa ON pa.billing_item_id = bi.billing_item_id
                WHERE bi.paid_amount <> COALESCE(pa.alloc_sum, 0.00)
                ORDER BY bi.billing_item_id ASC";

        $all = array_map('intval', $this->paymentPdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
        return [
            'severity' => 'BLOCKER',
            'handling' => 'Reconcile billing_items.paid_amount against authoritative payment_allocations before Financial Core split.',
            'count' => count($all),
            'sample_ids' => array_slice($all, 0, self::SAMPLE_LIMIT),
        ];
    }

    /** @return array{severity:string,handling:string,count:int,sample_ids:list<int>} */
    private function checkVerifiedMissingTimestamp(): array
    {
        $cnt = (int) $this->paymentPdo->query(
            "SELECT COUNT(*) FROM payments WHERE payment_status = 'Verified' AND verified_at IS NULL"
        )->fetchColumn();
        $ids = $cnt > 0
            ? array_map('intval', $this->paymentPdo->query(
                "SELECT payment_id FROM payments WHERE payment_status = 'Verified' AND verified_at IS NULL ORDER BY payment_id ASC LIMIT " . self::SAMPLE_LIMIT
            )->fetchAll(PDO::FETCH_COLUMN))
            : [];

        return [
            'severity' => 'WARNING',
            'handling' => 'Flag for Accounting review; preserve payment row without guessing verification timestamp.',
            'count' => $cnt,
            'sample_ids' => $ids,
        ];
    }

    /** @return array{severity:string,handling:string,count:int,sample_ids:list<int>} */
    private function checkUnlinkedLegacyBillingItems(): array
    {
        $cnt = (int) $this->paymentPdo->query(
            'SELECT COUNT(*) FROM billing_items WHERE fee_group_version_id IS NULL'
        )->fetchColumn();
        $ids = $cnt > 0
            ? array_map('intval', $this->paymentPdo->query(
                'SELECT billing_item_id FROM billing_items WHERE fee_group_version_id IS NULL ORDER BY billing_item_id ASC LIMIT ' . self::SAMPLE_LIMIT
            )->fetchAll(PDO::FETCH_COLUMN))
            : [];

        return [
            'severity' => 'INFO_PRESERVE_READONLY',
            'handling' => 'Keep fee_group_version_id nullable for pre-v2 historical assessments; never alter billed amount.',
            'count' => $cnt,
            'sample_ids' => $ids,
        ];
    }

    /** @return array{severity:string,handling:string,count:int,sample_ids:list<int>} */
    private function checkHistoricalDiscounts(): array
    {
        $cnt = (int) $this->paymentPdo->query(
            'SELECT COUNT(*) FROM billing WHERE discount_amount > 0.00'
        )->fetchColumn();
        $ids = $cnt > 0
            ? array_map('intval', $this->paymentPdo->query(
                'SELECT billing_id FROM billing WHERE discount_amount > 0.00 ORDER BY billing_id ASC LIMIT ' . self::SAMPLE_LIMIT
            )->fetchAll(PDO::FETCH_COLUMN))
            : [];

        return [
            'severity' => 'INFO_PRESERVE_READONLY',
            'handling' => 'Preserve historical discount_amount read-only for historical balance math; block new discounts.',
            'count' => $cnt,
            'sample_ids' => $ids,
        ];
    }

    /** @return array{severity:string,handling:string,count:int,sample_ids:list<string>} */
    private function checkDuplicateHelloMoneyRefs(): array
    {
        $rows = $this->paymentPdo->query(
            "SELECT hellomoney_reference, COUNT(*) AS cnt
             FROM payment_concern_workflows
             WHERE hellomoney_reference IS NOT NULL AND TRIM(hellomoney_reference) <> ''
             GROUP BY hellomoney_reference
             HAVING COUNT(*) > 1
             ORDER BY hellomoney_reference ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $refs = array_map(static fn(array $r): string => (string) $r['hellomoney_reference'], $rows);
        return [
            'severity' => 'INFO_ALLOW_AND_FLAG',
            'handling' => 'Preserve all concern records under Allow+Flag rule (payment_concern_duplicate_links); never auto-delete or merge.',
            'count' => count($refs),
            'sample_ids' => array_slice($refs, 0, self::SAMPLE_LIMIT),
        ];
    }
}
