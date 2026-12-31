<?php
declare(strict_types=1);

require_once __DIR__ . '/StudentBalanceReadModelService.php';

/**
 * Canonical allocation boundary shared by Cashier, live PayMongo QR Ph, and
 * Accounting Officer-approved Payment Concerns.
 */
final class PaymentAllocationService
{
    public const TUITION_CATEGORY_ID = 1;
    // FTR14-A / T14-1: preserve legacy eligibility; a schedule item needs no legacy category.
    private const ITEM_ELIGIBILITY_SQL = '(bi.fee_group_version_id IS NOT NULL OR fc.category_id IS NOT NULL)';

    private ?bool $authoritativeTablesReady = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * D-1b: lock a billing and ALL of its items before any plain read in a posting transaction (documented lock
     * order: OR sequence -> idempotency claim -> billing -> billing items -> payments / allocations). On MariaDB
     * 11.8 with snapshot isolation, locking these rows only after a plain read could fail with error 1020 if
     * another posting changed them in between. allocatePayment() later re-reads the same rows FOR UPDATE; they
     * are already ours, so that cannot fail. Must be called inside the caller's open transaction.
     *
     * @return array<string,mixed>|null the billing row, or null when it does not exist
     */
    public function lockBillingForPosting(int $billingId): ?array
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException('Billing rows can only be locked inside a transaction.');
        }
        $lock = $this->lockClause();
        $billing = $this->pdo->prepare("SELECT billing_id, student_id, remaining_balance, billing_type FROM billing WHERE billing_id = ?{$lock}");
        $billing->execute([$billingId]);
        $row = $billing->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $items = $this->pdo->prepare("SELECT billing_item_id FROM billing_items WHERE billing_id = ? ORDER BY billing_item_id{$lock}");
        $items->execute([$billingId]);
        $items->fetchAll(PDO::FETCH_COLUMN);
        $summary = $this->authoritativeSummary($billingId);
        if ($summary !== null) {
            $row['remaining_balance'] = (string) $summary['outstanding_balance'];
        }
        return $row;
    }

    /**
     * S0-2b2a: the remaining enrollment balance of a billing, in integer centavos: the sum of remaining_amount over the
     * same items an ENROLLMENT_PRIORITY allocation would fill (enrollment items of this billing; TU-1 includes
     * schedule tuition, TU-2 retains the legacy category-1 exclusion).
     * Built from the same scope query as allocatePayment(), so the Ledger's enrollment minimum (B2-4) and the
     * allocation can never disagree about the scope. Must run inside the posting transaction; the rows are read
     * FOR UPDATE, exactly as the allocation reads them (the Cashier has already locked them, D-1b).
     */
    public function enrollmentPriorityScopeCentavos(int $billingId): int
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException('The enrollment scope can only be read inside a transaction.');
        }
        $summary = $this->authoritativeSummary($billingId);
        [$sql, $params] = $this->eligibleItemQuery('ENROLLMENT_PRIORITY', $billingId, null, 'Walk-in', $this->lockClause(), [], $summary !== null);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $total = 0;
        if ($summary !== null) {
            $authByItem = $this->summaryItemCentavosMap($summary);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $total += $authByItem[(int) $item['billing_item_id']] ?? 0;
            }
            return min($total, (int) $summary['outstanding_balance_centavos']);
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $total += $this->toCentavos($item['remaining_amount'], 'Billing item remaining amount');
        }
        return min($total, $this->billingNetRemainingCentavos($billingId, $this->lockClause()));
    }

    /**
     * S0-2a: $amountPaid also accepts a DECIMAL string ("1500.50"). The Ledger passes a string so no float
     * reaches the allocation. The float form stays for the callers not moved yet (cashier, concerns); both are
     * converted to integer centavos by toCentavos() below, exactly as before.
     *
     * S0-2b2a: context SPECIFIC_ITEMS with $billingItemIds pays several named items of this billing (Cashier walk-in
     * only). Every listed item must belong to the billing, be unpaid and have remaining_amount > 0; one invalid item
     * refuses the whole posting (an item is never dropped silently). The amount may be less than the items' total
     * (the last item is then partly paid), never more. The single-item context SPECIFIC_ITEM is unchanged.
     *
     * @param list<int> $billingItemIds SPECIFIC_ITEMS only
     * @return array{payment_id:int,allocated_amount:string,idempotent_replay:bool}
     */
    public function allocatePayment(
        int $paymentId,
        int $studentId,
        int $billingId,
        string|float $amountPaid,
        string $allocationContext = 'ENROLLMENT_PRIORITY',
        ?int $billingItemId = null,
        array $billingItemIds = []
    ): array {
        $ownsTransaction = false;
        try {
            if (!$this->pdo->inTransaction()) {
                $this->pdo->beginTransaction();
                $ownsTransaction = true;
            }

            $lock = $this->lockClause();
            $paymentStmt = $this->pdo->prepare(
                "SELECT payment_id, student_id, billing_id, transaction_type, payment_method,
                        payment_channel, gateway_environment, payment_intent_id, payment_status,
                        verified_by, verified_at, amount
                 FROM payments WHERE payment_id = :payment_id{$lock}"
            );
            $paymentStmt->execute([':payment_id' => $paymentId]);
            $payment = $paymentStmt->fetch(PDO::FETCH_ASSOC);
            if (!$payment) throw new RuntimeException('Payment record not found.');
            if ((int) $payment['student_id'] !== $studentId || (int) $payment['billing_id'] !== $billingId) {
                throw new RuntimeException('Payment ownership or billing association does not match.');
            }
            if ((string) $payment['payment_status'] !== 'Verified' || empty($payment['verified_at'])) {
                throw new RuntimeException('Only a verified payment can be allocated.');
            }

            $paymentCents = $this->toCentavos($payment['amount'], 'Payment amount');
            $requestedCents = $this->toCentavos($amountPaid, 'Allocation amount');
            if ($paymentCents !== $requestedCents) {
                throw new RuntimeException('Allocation request must equal the verified payment amount.');
            }
            $this->assertEligibleSource($payment);

            $billingStmt = $this->pdo->prepare(
                "SELECT billing_id, student_id FROM billing WHERE billing_id = :billing_id{$lock}"
            );
            $billingStmt->execute([':billing_id' => $billingId]);
            $billing = $billingStmt->fetch(PDO::FETCH_ASSOC);
            if (!$billing) throw new RuntimeException('Billing record not found.');
            if ((int) $billing['student_id'] !== $studentId) {
                throw new RuntimeException('Billing does not belong to the payment student.');
            }

            $existingStmt = $this->pdo->prepare(
                "SELECT pa.billing_item_id, pa.allocated_amount, bi.billing_id
                 FROM payment_allocations pa
                 JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id
                 WHERE pa.payment_id = :payment_id
                 ORDER BY pa.allocation_id{$lock}"
            );
            $existingStmt->execute([':payment_id' => $paymentId]);
            $existing = $existingStmt->fetchAll(PDO::FETCH_ASSOC);
            $alreadyAllocatedCents = 0;
            foreach ($existing as $allocation) {
                if ((int) $allocation['billing_id'] !== $billingId) {
                    throw new RuntimeException('Existing allocation belongs to another billing record.');
                }
                $alreadyAllocatedCents += $this->toCentavos($allocation['allocated_amount'], 'Existing allocation');
            }
            if ($alreadyAllocatedCents > $paymentCents) {
                throw new RuntimeException('Existing allocations exceed the verified payment amount.');
            }
            if ($alreadyAllocatedCents === $paymentCents) {
                if ($ownsTransaction) $this->pdo->commit();
                return [
                    'payment_id' => $paymentId,
                    'allocated_amount' => $this->fromCentavos($paymentCents),
                    'idempotent_replay' => true,
                ];
            }
            if ($alreadyAllocatedCents !== 0) {
                throw new RuntimeException('Partially allocated payment requires financial reconciliation.');
            }

            $summary = $this->authoritativeSummary($billingId);
            if ($summary !== null && $paymentCents > (int) $summary['outstanding_balance_centavos']) {
                throw new RuntimeException('Verified payment exceeds the authoritative payable balance for this billing.');
            }

            [$sql, $params] = $this->eligibleItemQuery(
                $allocationContext,
                $billingId,
                $billingItemId,
                (string) $payment['transaction_type'],
                $lock,
                $billingItemIds,
                $summary !== null
            );
            $itemStmt = $this->pdo->prepare($sql);
            $itemStmt->execute($params);
            $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
            if ($summary !== null) {
                $authByItem = $this->summaryItemCentavosMap($summary);
                $hydratedItems = [];
                foreach ($items as $item) {
                    $itemCents = $authByItem[(int) $item['billing_item_id']] ?? 0;
                    if ($itemCents <= 0) {
                        continue;
                    }
                    $item['remaining_amount'] = $this->fromCentavos($itemCents);
                    $hydratedItems[] = $item;
                }
                $items = $hydratedItems;
            }
            if ($allocationContext === 'SPECIFIC_ITEMS' && count($items) !== count($billingItemIds)) {
                // A listed item is of another billing, already paid, or has nothing left: refuse everything.
                throw new RuntimeException('One or more selected billing items are not payable for this billing.');
            }
            if ($items === []) throw new RuntimeException('No eligible billing items found for allocation.');

            $totalPayableCents = 0;
            foreach ($items as $item) {
                $itemCents = $this->toCentavos($item['remaining_amount'], 'Billing item remaining amount');
                if ($itemCents <= 0) throw new RuntimeException('Allocation target has no positive remaining balance.');
                $totalPayableCents += $itemCents;
            }
            if ($summary === null) {
                $billingCapCents = $this->billingNetRemainingCentavos($billingId, $lock);
                $totalPayableCents = min($totalPayableCents, $billingCapCents);
            }
            if ($paymentCents > $totalPayableCents) {
                throw new RuntimeException('Verified payment exceeds the payable balance in the selected scope.');
            }

            $remainingCents = $paymentCents;
            $insert = $this->pdo->prepare(
                'INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount)
                 VALUES (:payment_id, :billing_item_id, :allocated_amount)'
            );
            foreach ($items as $item) {
                if ($remainingCents === 0) break;
                $itemCents = $this->toCentavos($item['remaining_amount'], 'Billing item remaining amount');
                $allocationCents = min($remainingCents, $itemCents);
                if ($allocationCents <= 0) throw new RuntimeException('Allocation amount must be positive.');
                try {
                    $insert->execute([
                        ':payment_id' => $paymentId,
                        ':billing_item_id' => (int) $item['billing_item_id'],
                        ':allocated_amount' => $this->fromCentavos($allocationCents),
                    ]);
                } catch (PDOException $exception) {
                    if ($this->isUniqueViolation($exception)) {
                        throw new RuntimeException('Duplicate payment-item allocation detected.', 0, $exception);
                    }
                    throw $exception;
                }
                $remainingCents -= $allocationCents;
            }
            if ($remainingCents !== 0) {
                throw new RuntimeException('Payment value could not be fully allocated; no unapplied-credit policy exists.');
            }

            $this->updateBillingSummary($billingId);
            if ($ownsTransaction) $this->pdo->commit();
            return [
                'payment_id' => $paymentId,
                'allocated_amount' => $this->fromCentavos($paymentCents),
                'idempotent_replay' => false,
            ];
        } catch (Throwable $exception) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    /** @param array<string,mixed> $payment */
    private function assertEligibleSource(array $payment): void
    {
        $type = (string) $payment['transaction_type'];
        if ($type === 'Online') {
            if ((string) ($payment['gateway_environment'] ?? '') !== 'live'
                || strcasecmp((string) ($payment['payment_channel'] ?? ''), 'QRPh') !== 0
                || (string) ($payment['payment_method'] ?? '') !== 'Online'
                || trim((string) ($payment['payment_intent_id'] ?? '')) === '') {
                throw new RuntimeException('Online payment is not an authorized live QR Ph settlement.');
            }
            return;
        }
        if ($type === 'Walk-in') {
            if (strcasecmp((string) ($payment['payment_channel'] ?? ''), 'Cash') !== 0
                || (string) ($payment['payment_method'] ?? '') !== 'Walk-in'
                || empty($payment['verified_by'])) {
                throw new RuntimeException('Walk-in payment lacks verified Cashier provenance.');
            }
            return;
        }
        if ($type === 'Payment Concern') {
            if (empty($payment['verified_by'])) {
                throw new RuntimeException('Payment Concern lacks Accounting Officer verification.');
            }
            return;
        }
        throw new RuntimeException('Payment source is not eligible for allocation.');
    }

    /**
     * @param list<int> $itemIds SPECIFIC_ITEMS only
     * @return array{0:string,1:array<string,int>}
     */
    private function eligibleItemQuery(
        string $context,
        int $billingId,
        ?int $targetId,
        string $transactionType,
        string $lock,
        array $itemIds = [],
        bool $includePaidItems = false
    ): array {
        $unpaidFilter = $includePaidItems ? '' : " AND bi.status != 'Paid' AND bi.remaining_amount > 0";
        if ($context !== 'SPECIFIC_ITEMS' && $itemIds !== []) {
            throw new RuntimeException('Only a specific-items allocation takes a list of billing items.');
        }
        if ($context === 'SPECIFIC_ITEMS') {
            // S0-2b2a: several named items, Cashier walk-in only (the portal and the webhook use SPECIFIC_ITEM).
            if ($transactionType !== 'Walk-in') {
                throw new RuntimeException('Several specific items are accepted only for a Cashier walk-in payment.');
            }
            if ($itemIds === [] || !array_is_list($itemIds) || count(array_unique($itemIds)) !== count($itemIds)) {
                throw new RuntimeException('Specific-items allocation needs a list of different billing items.');
            }
            $params = [':billing_id' => $billingId];
            $marks = [];
            foreach ($itemIds as $i => $itemId) {
                if (!is_int($itemId) || $itemId <= 0) throw new RuntimeException('A selected billing item id is not valid.');
                $marks[] = ":item_$i";
                $params[":item_$i"] = $itemId;
            }
            $parts = self::orderedScopeSql();
            return [
                "SELECT bi.billing_item_id, bi.remaining_amount
                 {$parts['joins']}
                 WHERE bi.billing_id = :billing_id AND bi.billing_item_id IN (" . implode(', ', $marks) . ")
                   {$unpaidFilter} AND {$parts['eligible']}
                 {$parts['order']}{$lock}",
                $params,
            ];
        }
        if ($context === 'GENERAL_PRIORITY') {
            $parts = self::orderedScopeSql();
            return [
                "SELECT bi.billing_item_id, bi.remaining_amount
                 {$parts['joins']}
                 WHERE bi.billing_id = :billing_id{$unpaidFilter} AND {$parts['eligible']}
                 {$parts['order']}{$lock}",
                [':billing_id' => $billingId],
            ];
        }
        if ($context === 'ENROLLMENT_PRIORITY') {
            $parts = self::orderedScopeSql();
            return [
                "SELECT bi.billing_item_id, bi.remaining_amount
                 {$parts['joins']}
                 WHERE bi.billing_id = :billing_id
                   AND bi.source_context IN ('Enrollment Assessment', 'Enrollment')
                   {$unpaidFilter} AND {$parts['eligible']}
                   AND (bi.fee_group_version_id IS NOT NULL OR
                       (f.category_id IS NOT NULL AND f.category_id != :tuition_category_id))
                 {$parts['order']}{$lock}",
                [':billing_id' => $billingId, ':tuition_category_id' => self::TUITION_CATEGORY_ID],
            ];
        }
        if ($context === 'SPECIFIC_ITEM') {
            if (!$targetId) throw new RuntimeException('Billing item ID is required for specific-item allocation.');
            $joins = 'FROM billing_items bi JOIN fees f ON bi.fee_id = f.fee_id';
            if ($transactionType === 'Online') $joins = self::orderedScopeSql()['joins'];
            $onlineFilter = $transactionType === 'Online'
                ? ' AND '.self::ITEM_ELIGIBILITY_SQL.' AND (bi.fee_group_version_id IS NOT NULL OR (f.category_id IS NOT NULL AND f.category_id != :tuition_category_id))'
                : '';
            $params = [':billing_id' => $billingId, ':target_id' => $targetId];
            if ($transactionType === 'Online') $params[':tuition_category_id'] = self::TUITION_CATEGORY_ID;
            return [
                "SELECT bi.billing_item_id, bi.remaining_amount
                 {$joins}
                 WHERE bi.billing_id = :billing_id AND bi.billing_item_id = :target_id
                   {$unpaidFilter}{$onlineFilter}{$lock}",
                $params,
            ];
        }
        if ($context === 'CATEGORY_PRIORITY') {
            if (!$targetId) throw new RuntimeException('Category ID is required for category-priority allocation.');
            return [
                "SELECT bi.billing_item_id, bi.remaining_amount
                 FROM billing_items bi JOIN fees f ON bi.fee_id = f.fee_id
                 WHERE bi.billing_id = :billing_id AND f.category_id = :target_id AND bi.fee_group_version_id IS NULL
                   {$unpaidFilter}
                 ORDER BY bi.billing_item_id{$lock}",
                [':billing_id' => $billingId, ':target_id' => $targetId],
            ];
        }
        throw new RuntimeException('Invalid payment allocation context.');
    }

    /** Cashier displays the same order used by all priority allocation scopes. */
    public static function billingItemOrderSql(): string
    {
        return self::orderedScopeSql()['order'];
    }

    /** Cashier payable rows follow the same FTR14-A eligibility as ordered allocation. */
    public static function billingItemEligibilitySql(): string
    {
        return self::ITEM_ELIGIBILITY_SQL;
    }

    /**
     * SPEC-30 L-8, T14-1/T14-2: legacy category priority/item id first; then immutable group priority
     * (NULL last), group id, breakdown order and item id. Legacy snapshots are all NULL, preserving ties.
     * TU-1/TU-3: allocation never reads the tuition marker. TU-2's legacy exception is scope-only.
     * No live catalogue ranking; LEFT JOIN retains schedule fees without legacy categories.
     */
    private static function orderedScopeSql(): array
    {
        return [
            'eligible' => self::ITEM_ELIGIBILITY_SQL,
            'joins' => 'FROM billing_items bi LEFT JOIN fees f ON bi.fee_id = f.fee_id
                        LEFT JOIN fee_categories fc ON f.category_id = fc.category_id',
            'order' => 'ORDER BY (bi.fee_group_version_id IS NOT NULL),
                        CASE WHEN bi.fee_group_version_id IS NULL THEN fc.priority_order END,
                        (bi.allocation_priority_snapshot IS NULL), bi.allocation_priority_snapshot,
                        bi.fee_catalog_group_id_snapshot, bi.line_order_snapshot, bi.billing_item_id',
        ];
    }

    private function updateBillingSummary(int $billingId): void
    {
        $summary = $this->authoritativeSummary($billingId);
        if ($summary !== null) {
            $update = $this->pdo->prepare(
                'UPDATE billing SET remaining_balance = :balance, billing_status = :status,
                 updated_at = CURRENT_TIMESTAMP WHERE billing_id = :billing_id'
            );
            $update->execute([
                ':balance' => (string) $summary['outstanding_balance'],
                ':status' => (string) $summary['billing_status'],
                ':billing_id' => $billingId,
            ]);
            return;
        }

        $remaining = $this->pdo->prepare(
            'SELECT COALESCE(SUM(remaining_amount), 0) FROM billing_items WHERE billing_id = :billing_id'
        );
        $remaining->execute([':billing_id' => $billingId]);
        $remainingCents = $this->toCentavos($remaining->fetchColumn(), 'Billing remaining amount', true);

        $original = $this->pdo->prepare(
            'SELECT total_amount, discount_amount FROM billing WHERE billing_id = :billing_id'
        );
        $original->execute([':billing_id' => $billingId]);
        $billing = $original->fetch(PDO::FETCH_ASSOC);
        if (!$billing) throw new RuntimeException('Billing record disappeared during allocation.');
        $totalCents = $this->toCentavos($billing['total_amount'], 'Billing total', true);
        $discountCents = $this->toCentavos($billing['discount_amount'], 'Billing discount', true);
        $actualRemainingCents = max(0, $remainingCents - $discountCents);
        $netPayableCents = max(0, $totalCents - $discountCents);
        $status = $actualRemainingCents === 0 ? 'Paid'
            : ($actualRemainingCents < $netPayableCents ? 'Partial' : 'Unpaid');

        $update = $this->pdo->prepare(
            'UPDATE billing SET remaining_balance = :balance, billing_status = :status,
             updated_at = CURRENT_TIMESTAMP WHERE billing_id = :billing_id'
        );
        $update->execute([
            ':balance' => $this->fromCentavos($actualRemainingCents),
            ':status' => $status,
            ':billing_id' => $billingId,
        ]);
    }

    /**
     * Authoritative per-item outstanding map (billing_item_id => centavos) when OR-03 adjustments,
     * allocation reversals, or G-3 credit applications exist on the billing; null otherwise.
     *
     * @return array<int,int>|null
     */
    public function authoritativeItemCentavosMap(int $billingId): ?array
    {
        $summary = $this->authoritativeSummary($billingId);
        return $summary === null ? null : $this->summaryItemCentavosMap($summary);
    }

    /**
     * Computes exact net remaining balance for a billing without OR-03/G-3 rows,
     * honoring header `discount_amount` across all locked items of the billing.
     */
    private function billingNetRemainingCentavos(int $billingId, string $lock): int
    {
        $bStmt = $this->pdo->prepare("SELECT discount_amount FROM billing WHERE billing_id = ?{$lock}");
        $bStmt->execute([$billingId]);
        $discountRaw = $bStmt->fetchColumn();
        $discountCents = ($discountRaw !== false && $discountRaw !== null && trim((string) $discountRaw) !== '')
            ? PaymentMoney::fromDecimalString(trim((string) $discountRaw), 999999999999)->toCentavos()
            : 0;

        $iStmt = $this->pdo->prepare("SELECT remaining_amount FROM billing_items WHERE billing_id = ? ORDER BY billing_item_id{$lock}");
        $iStmt->execute([$billingId]);
        $sumRemaining = 0;
        foreach ($iStmt->fetchAll(PDO::FETCH_COLUMN) as $rem) {
            $remStr = trim((string) $rem);
            if ($remStr === '') {
                continue;
            }
            $sumRemaining += PaymentMoney::fromDecimalString($remStr, 999999999999)->toCentavos();
        }
        return max(0, $sumRemaining - $discountCents);
    }

    /** @return array<string,mixed>|null */
    private function authoritativeSummary(int $billingId): ?array
    {
        if (!$this->hasAuthoritativeTables() || !$this->hasBillingLedgerAdjustmentsOrCredits($billingId)) {
            return null;
        }
        return (new StudentBalanceReadModelService($this->pdo))->billingSummary($billingId);
    }

    /**
     * @param array<string,mixed> $summary
     * @return array<int,int>
     */
    private function summaryItemCentavosMap(array $summary): array
    {
        $map = [];
        foreach ((array) ($summary['items'] ?? []) as $row) {
            $map[(int) $row['billing_item_id']] = (int) $row['outstanding_centavos'];
        }
        return $map;
    }

    private function hasAuthoritativeTables(): bool
    {
        if ($this->authoritativeTablesReady !== null) {
            return $this->authoritativeTablesReady;
        }
        try {
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $rows = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
            } else {
                $rows = $this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            }
            $present = [];
            foreach ($rows as $name) {
                $present[strtolower((string) $name)] = true;
            }
            $this->authoritativeTablesReady = isset($present['students'])
                && (isset($present['billing_adjustments'])
                    || isset($present['billing_allocation_reversals'])
                    || isset($present['student_credit_ledger']));
        } catch (Throwable) {
            $this->authoritativeTablesReady = false;
        }
        return $this->authoritativeTablesReady;
    }

    private function hasBillingLedgerAdjustmentsOrCredits(int $billingId): bool
    {
        foreach ([
            'SELECT 1 FROM billing_adjustments WHERE billing_id = ? LIMIT 1',
            'SELECT 1 FROM billing_allocation_reversals WHERE billing_id = ? LIMIT 1',
            "SELECT 1 FROM student_credit_ledger WHERE entry_type = 'CREDIT_APPLICATION' AND applied_billing_id = ? LIMIT 1",
        ] as $sql) {
            try {
                $stmt = $this->pdo->prepare($sql);
                $stmt->execute([$billingId]);
                if ($stmt->fetchColumn() !== false) {
                    return true;
                }
            } catch (Throwable) {
                continue;
            }
        }
        return false;
    }

    private function toCentavos(mixed $value, string $label, bool $allowZero = false): int
    {
        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            throw new RuntimeException($label . ' is invalid.');
        }
        if (is_float($value)) {
            if (!is_finite($value) || abs($value - round($value, 2)) > 0.000001) {
                throw new RuntimeException($label . ' must use at most two decimal places.');
            }
            $normalized = number_format($value, 2, '.', '');
        } else {
            $normalized = trim((string) $value);
        }
        if (!preg_match('/^(0|[1-9][0-9]*)(?:\.([0-9]{1,2}))?$/', $normalized, $matches)) {
            throw new RuntimeException($label . ' must be a nonnegative decimal with at most two places.');
        }
        $cents = ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
        if ($cents < 0 || (!$allowZero && $cents === 0)) {
            throw new RuntimeException($label . ' must be positive.');
        }
        return $cents;
    }

    private function fromCentavos(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    private function lockClause(): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
    }

    private function isUniqueViolation(PDOException $exception): bool
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return str_contains(strtolower($exception->getMessage()), 'unique constraint failed');
        }
        return isset($exception->errorInfo[1]) && (int) $exception->errorInfo[1] === 1062;
    }
}
