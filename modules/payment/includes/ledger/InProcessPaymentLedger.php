<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentLedgerPosting.php';
require_once __DIR__ . '/../PaymentAllocationService.php';

/*
 * S0-2a: the in-process Ledger. The only class that posts PayMongo payments.
 *
 * It owns the `payments` writes that the webhook used to do itself. It does NOT own the PayMongo event table
 * (`paymongo_transactions` belongs to the Payment Gateway), so event de-duplication stays in the webhook.
 *
 * Idempotency (no new table, no new key): the key of a gateway posting is the payment attempt's reference
 * number. `payments.reference_number` is already UNIQUE, so the attempt row itself is the idempotency record:
 *   - the row is locked FOR UPDATE by that key, so two identical posts run one after the other;
 *   - the first one posts; the second finds it Verified and gets the first result back (a replay);
 *   - a replay whose body differs (student, billing, amount, provider total) is refused with 409.
 *
 * S0-2b: the Cashier walk-in posts here too (source CASHIER). Its key is the official receipt number the caller has
 * just used (S2B-2), stored in the same UNIQUE `payments.reference_number`, so again no new table or key. See
 * postCashier() for the replay rules.
 *
 * S0-2b2a: this class is the only writer of the Ledger-owned, append-only tables payment_allocation_selections and
 * payment_selection_items (B2-2). A CASHIER posting stores its selection in the posting transaction, and a replay
 * compares it. The enrollment minimum (B2-4) is checked here for CASHIER ENROLLMENT_PRIORITY postings.
 *
 * S0-2c: the Accounting Officer's payment concern Verify posts here too (source CONCERN). Its key "concern:{id}" lives
 * in the Ledger-owned, append-only table payment_posting_keys (C-2); this class is its only writer as well. The bank
 * reference stays in payments.reference_number. See postConcern().
 */
final class InProcessPaymentLedger implements PaymentLedgerPosting
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function postPayment(PostPaymentCommand $command): LedgerPostingResult
    {
        $this->requireCallerTransaction();
        if ($command->source === PostPaymentCommand::SOURCE_CASHIER) {
            return $this->postCashier($command);
        }
        if ($command->source === PostPaymentCommand::SOURCE_CONCERN) {
            return $this->postConcern($command);
        }
        if ($command->source !== PostPaymentCommand::SOURCE_GATEWAY) {
            throw new LedgerPostingException('SOURCE_NOT_MOVED', 'This posting source does not use the Ledger yet.');
        }

        // 1. Lock the attempt by its key. Every later read of this row in the transaction sees the locked
        //    version, and a concurrent post with the same key waits here until we commit or roll back.
        $payment = $this->lockAttemptByKey($command->idempotencyKey);
        if ($payment === null) {
            throw new LedgerPostingException('PAYMENT_NOT_FOUND', 'No payment attempt matches the idempotency key.');
        }

        // 2. Already posted: a replay. Same body -> the first result; different body -> conflict. Nothing is written.
        if ((string) $payment['payment_status'] === 'Verified') {
            if (!$this->sameBody($payment, $command)) {
                throw new LedgerPostingException('IDEMPOTENCY_CONFLICT', 'This key was already posted with different values.', 409);
            }
            return $this->resultFor($payment, true);
        }

        // 3. Only an online attempt that is still open can be posted by the gateway. Expired is allowed on
        //    purpose: PayMongo can confirm a payment after the QR deadline (late reconciliation, as before).
        if (!in_array((string) $payment['payment_status'], ['Pending', 'Expired'], true)
            || (string) $payment['transaction_type'] !== 'Online') {
            throw new LedgerPostingException('INVALID_STATE', 'The payment attempt cannot be posted in its current state.', 409);
        }
        if (!$this->sameBody($payment, $command)) {
            throw new LedgerPostingException('POSTING_MISMATCH', 'The posting does not match the payment attempt (student, billing, amount or provider total).');
        }

        // 4. Post. Same statement as the webhook used before S0-2a.
        $this->pdo->prepare("UPDATE payments SET payment_status = 'Verified', verified_at = CURRENT_TIMESTAMP WHERE payment_id = :pid")
            ->execute([':pid' => (int) $payment['payment_id']]);

        // 5. Allocate. Same rule as before: only an explicitly LIVE attempt may change student billing. A TEST
        //    attempt stays a verified technical transaction with no allocation. The allocation service locks
        //    billing -> billing items -> allocations itself (lock order unchanged) and checks the amounts.
        $shouldAllocate = ($payment['gateway_environment'] ?? null) === 'live';
        if ($shouldAllocate) {
            (new PaymentAllocationService($this->pdo))->allocatePayment(
                (int) $payment['payment_id'],
                (int) $payment['student_id'],
                (int) $payment['billing_id'],
                $command->amount,                        // DECIMAL string, never float
                (string) $payment['allocation_context'],
                $payment['billing_item_id'] !== null ? (int) $payment['billing_item_id'] : null
            );
        }

        $result = $this->resultFor($payment, false);

        // 6. Defence in depth (CLAUDE.md §7): the allocations of this payment must never exceed it, and a live
        //    payment must be allocated in full (there is no unapplied-credit policy). If either fails, the caller
        //    rolls back the whole transaction.
        $allocated = 0;
        foreach ($result->allocations as $allocation) {
            $allocated += LedgerMoney::storedToCentavos($allocation['amount']);
        }
        if ($allocated > $command->amountCentavos || ($shouldAllocate && $allocated !== $command->amountCentavos)) {
            throw new LedgerPostingException('ALLOCATION_EXCEEDS_PAYMENT', 'The allocation does not match the payment amount.', 422);
        }
        return $result;
    }

    /**
     * S0-2b: a Cashier walk-in payment. Runs at the point where CashierWalkInPaymentService used to insert the row
     * itself: after the receipt number was used, inside the caller's transaction, so the D-1b lock order is kept
     * (OR sequence -> idempotency claim -> billing -> billing items -> payments / allocations). The OR sequence row
     * is locked by this transaction, so no other transaction can hold the same new receipt number.
     *
     * Replay (S0-2b2a, AC-30.01, AC-30.02): the selection is stored with the payment, so a replay compares it too
     * (type, target, item list in order). A Cashier row posted before S0-2b2a has no selection row (B2-3, no
     * backfill): it is compared on the body only, as in S0-2b, and the result says selectionCompared = false. No
     * selection is invented for it. The remarks are still not stored on a separate record; the Collections claim
     * fingerprint (cashier_payment_idempotency.request_fingerprint) keeps guarding them.
     */
    private function postCashier(PostPaymentCommand $command): LedgerPostingResult
    {
        $selection = $command->selection;
        $tender = $command->tender;
        if ($selection === null || $tender === null || $command->actorUserId === null) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A cashier posting needs an allocation selection and the cash received.');
        }

        // 1. Lock by key. A missing key is locked too (gap lock on the UNIQUE index) until the caller commits.
        $stmt = $this->pdo->prepare(
            'SELECT payment_id, student_id, billing_id, verified_by, transaction_type, payment_method, payment_channel,
                    payment_status, amount, cash_received, change_amount, reference_number
             FROM payments WHERE reference_number = :reference_number FOR UPDATE'
        );
        $stmt->execute([':reference_number' => $command->idempotencyKey]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        // 2. Already posted with this receipt number: same body and same stored selection -> the first result;
        //    anything else -> 409. Nothing is written.
        if ($existing !== false) {
            if (!$this->sameCashierBody($existing, $command)) {
                throw new LedgerPostingException('IDEMPOTENCY_CONFLICT', 'This receipt number was already posted with different values.', 409);
            }
            // Review S2A-1: the selection is read with a LOCKING read (FOR UPDATE), like the payment row above. A plain
            // read would use this transaction's snapshot (REPEATABLE READ, or snapshot isolation), which can be older
            // than the commit that created the payment and its selection, so a replay could miss a committed
            // selection and compare the body only. A locking read always sees the latest committed rows.
            $stored = $this->storedSelection((int) $existing['payment_id']);
            if ($stored !== null && !$this->sameSelection($stored, $selection)) {
                throw new LedgerPostingException('IDEMPOTENCY_CONFLICT', 'This receipt number was already posted with a different selection.', 409);
            }
            $storedChange = $existing['change_amount'] === null ? null : LedgerMoney::fromCentavos(LedgerMoney::storedToCentavos($existing['change_amount']));
            return $this->resultFor($existing, true, $storedChange, $stored !== null);
        }

        // 2b. Enrollment minimum (B2-4, AC-30.09, AC-31.07), before anything is written. The scope total comes from
        //     the allocation service (the same scope query it allocates with). An amount ABOVE the scope is left to
        //     the allocation, which refuses it as before; an empty scope too ("No eligible billing items").
        if ($selection->type === AllocationSelection::ENROLLMENT_PRIORITY) {
            $scopeCentavos = (new PaymentAllocationService($this->pdo))->enrollmentPriorityScopeCentavos($command->billingId);
            $this->assertEnrollmentMinimum($command->amountCentavos, $scopeCentavos);
        }

        // 3. Change in integer centavos (no float). Excess cash is always change (no credit yet, SPEC-31 K-5).
        $changeCentavos = $tender->cashReceivedCentavos - $command->amountCentavos;
        if ($changeCentavos < 0) {
            throw new LedgerPostingException('INVALID_AMOUNT', 'Cash received cannot be less than the amount.');
        }
        $changeAmount = LedgerMoney::fromCentavos($changeCentavos);

        // 4. Insert: the same columns and values as the statement CashierWalkInPaymentService ran before S0-2b.
        //    allocation_context is NOT set (S2B-3): the column default stays, exactly as before (known gap, S0-2b2).
        $insert = $this->pdo->prepare("
            INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, cash_received, change_amount, payment_channel, reference_number, payment_status, payment_date, receipt_number, remarks, verified_at)
            VALUES (:student_id, :billing_id, :verified_by, 'Walk-in', 'Walk-in', :amount, :cash_received, :change_amount, :channel, :ref, 'Verified', CURDATE(), :receipt, :remarks, CURRENT_TIMESTAMP)
        ");
        $insert->execute([
            ':student_id' => $command->studentId, ':billing_id' => $command->billingId, ':verified_by' => $command->actorUserId,
            ':amount' => $command->amount, ':cash_received' => $tender->cashReceived, ':change_amount' => $changeAmount,
            ':channel' => 'Cash', ':ref' => $command->idempotencyKey, ':receipt' => $command->idempotencyKey, ':remarks' => $command->remarks,
        ]);
        $paymentId = (int) $this->pdo->lastInsertId();

        // 4b. Store the selection (B2-2) in this transaction, right after the payment and before the allocation, so a
        //     rollback removes both together.
        $this->storeSelection($paymentId, PostPaymentCommand::SOURCE_CASHIER, $selection);

        // 5. Allocate through the allocation service only (S0-2a rule 4), with the legacy pair of the selection and,
        //    for several items, the item list.
        [$allocationContext, $allocationTargetId] = $selection->toAllocationContext();
        (new PaymentAllocationService($this->pdo))->allocatePayment(
            $paymentId,
            $command->studentId,
            $command->billingId,
            $command->amount,                        // DECIMAL string, never float
            $allocationContext,
            $allocationTargetId,
            $selection->allocationItemIds()
        );

        $result = $this->resultFor(
            ['payment_id' => $paymentId, 'reference_number' => $command->idempotencyKey, 'amount' => $command->amount],
            false,
            $changeAmount
        );

        // 6. Defence in depth (AC-30.05): a walk-in payment is always allocated in full, never more.
        $allocated = 0;
        foreach ($result->allocations as $allocation) {
            $allocated += LedgerMoney::storedToCentavos($allocation['amount']);
        }
        if ($allocated !== $command->amountCentavos) {
            throw new LedgerPostingException('ALLOCATION_EXCEEDS_PAYMENT', 'The allocation does not match the payment amount.', 422);
        }
        return $result;
    }

    /**
     * B2-4: scope >= PHP 1,000.00 -> amount >= PHP 1,000.00; scope below that -> amount = scope exactly. Integer
     * centavos only. Amounts above the scope, and an empty scope, are refused later by the allocation (as before).
     */
    private function assertEnrollmentMinimum(int $amountCentavos, int $scopeCentavos): void
    {
        if ($scopeCentavos <= 0 || $amountCentavos >= $scopeCentavos) {
            return;
        }
        $minimum = PostPaymentCommand::ENROLLMENT_MINIMUM_CENTAVOS;
        if ($scopeCentavos >= $minimum && $amountCentavos < $minimum) {
            throw new LedgerPostingException('BELOW_ENROLLMENT_MINIMUM',
                'Enrollment payment must be at least ₱' . LedgerMoney::formatCentavos($minimum) . '.', 422);
        }
        if ($scopeCentavos < $minimum) {
            throw new LedgerPostingException('BELOW_ENROLLMENT_MINIMUM',
                'Enrollment payment must be exactly the remaining enrollment balance of ₱' . LedgerMoney::formatCentavos($scopeCentavos) . '.', 422);
        }
    }

    /** S0-2b2a: one selection row, plus one item row per listed item (in the order given) for SPECIFIC_ITEMS. */
    private function storeSelection(int $paymentId, string $source, AllocationSelection $selection): void
    {
        $this->pdo->prepare(
            'INSERT INTO payment_allocation_selections (payment_id, posting_source, selection_type, category_id, fee_catalog_group_id)
             VALUES (:payment_id, :source, :type, :category_id, :group_id)'
        )->execute([
            ':payment_id' => $paymentId, ':source' => $source, ':type' => $selection->type,
            ':category_id' => $selection->categoryId(), ':group_id' => $selection->feeCatalogGroupId(),
        ]);
        if ($selection->type !== AllocationSelection::SPECIFIC_ITEMS) {
            return;
        }
        $item = $this->pdo->prepare('INSERT INTO payment_selection_items (payment_id, billing_item_id, `position`) VALUES (:payment_id, :item_id, :position)');
        foreach ($selection->billingItemIds as $i => $itemId) {
            $item->execute([':payment_id' => $paymentId, ':item_id' => $itemId, ':position' => $i + 1]);
        }
    }

    /**
     * The stored selection of a payment, or null when it has none (posted before S0-2b2a, B2-3).
     * Both reads are locking reads (FOR UPDATE, review S2A-1), so they see the latest committed selection even when
     * this transaction's snapshot is older. The rows are append-only, so the lock only waits for an uncommitted writer.
     * @return array{type:string,category_id:?int,fee_catalog_group_id:?int,items:list<int>}|null
     */
    private function storedSelection(int $paymentId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT selection_type, category_id, fee_catalog_group_id FROM payment_allocation_selections WHERE payment_id = :payment_id FOR UPDATE');
        $stmt->execute([':payment_id' => $paymentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $items = $this->pdo->prepare('SELECT billing_item_id FROM payment_selection_items WHERE payment_id = :payment_id ORDER BY `position` FOR UPDATE');
        $items->execute([':payment_id' => $paymentId]);
        return [
            'type' => (string) $row['selection_type'],
            'category_id' => $row['category_id'] === null ? null : (int) $row['category_id'],
            'fee_catalog_group_id' => $row['fee_catalog_group_id'] === null ? null : (int) $row['fee_catalog_group_id'],
            'items' => array_map('intval', $items->fetchAll(PDO::FETCH_COLUMN)),
        ];
    }

    /** Type, target and the item list in order must all be equal. */
    private function sameSelection(array $stored, AllocationSelection $selection): bool
    {
        return $stored['type'] === $selection->type
            && $stored['category_id'] === $selection->categoryId()
            && $stored['fee_catalog_group_id'] === $selection->feeCatalogGroupId()
            && $stored['items'] === $selection->billingItemIds;
    }

    /** The "body" of a Cashier posting: a verified cash walk-in by this cashier, for this student, billing, amount and cash. */
    private function sameCashierBody(array $payment, PostPaymentCommand $command): bool
    {
        return (string) $payment['transaction_type'] === 'Walk-in'
            && (string) $payment['payment_method'] === 'Walk-in'
            && (string) $payment['payment_channel'] === 'Cash'
            && (string) $payment['payment_status'] === 'Verified'
            && (int) $payment['student_id'] === $command->studentId
            && (int) $payment['billing_id'] === $command->billingId
            && (int) $payment['verified_by'] === $command->actorUserId
            && LedgerMoney::storedToCentavos($payment['amount']) === $command->amountCentavos
            && $payment['cash_received'] !== null
            && $command->tender !== null
            && LedgerMoney::storedToCentavos($payment['cash_received']) === $command->tender->cashReceivedCentavos;
    }

    /**
     * S0-2c: an Accounting Officer's payment concern Verify (C-1). Runs inside the caller's transaction, at the point where
     * PaymentConcernService::verifyConcern used to insert the row itself: after the concern row, the reference scan and
     * the billing and all its items are locked (D-1b order). The key "concern:{id}" lives in payment_posting_keys (C-2);
     * the concern row lock already serializes two Verifies of the same concern, the key makes a replay explicit.
     */
    private function postConcern(PostPaymentCommand $command): LedgerPostingResult
    {
        $selection = $command->selection;
        $concern = $command->concern;
        if ($selection === null || $concern === null || $command->actorUserId === null) {
            throw new LedgerPostingException('INVALID_COMMAND', 'A concern posting needs an allocation selection, the concern evidence and the Officer.');
        }

        // 1. Lock the key. A missing key is gap-locked on the PRIMARY KEY until the caller commits.
        $keyStmt = $this->pdo->prepare('SELECT posting_source, payment_id FROM payment_posting_keys WHERE posting_key = :key FOR UPDATE');
        $keyStmt->execute([':key' => $command->idempotencyKey]);
        $key = $keyStmt->fetch(PDO::FETCH_ASSOC);

        // 2. Replay: same body and same stored selection -> the first result; anything else -> 409. Nothing is written.
        //    Every read here is a locking read (review S2A-1), so it sees the latest committed rows.
        if ($key !== false) {
            if ((string) $key['posting_source'] !== PostPaymentCommand::SOURCE_CONCERN) {
                throw new LedgerPostingException('IDEMPOTENCY_CONFLICT', 'This key was already posted by another source.', 409);
            }
            $paymentStmt = $this->pdo->prepare(
                'SELECT payment_id, student_id, billing_id, verified_by, transaction_type, payment_method, payment_channel,
                        payment_status, amount, reference_number, payment_date
                 FROM payments WHERE payment_id = :pid FOR UPDATE'
            );
            $paymentStmt->execute([':pid' => (int) $key['payment_id']]);
            $payment = $paymentStmt->fetch(PDO::FETCH_ASSOC);
            $stored = $payment === false ? null : $this->storedSelection((int) $payment['payment_id']);
            if ($payment === false || !$this->sameConcernBody($payment, $command, $concern) || $stored === null || !$this->sameSelection($stored, $selection)) {
                throw new LedgerPostingException('IDEMPOTENCY_CONFLICT', 'This concern was already posted with different values.', 409);
            }
            return $this->resultFor($payment, true, null, true);
        }

        // 3. Insert the Verified row: the same columns as the INSERT PaymentConcernService ran before S0-2c, with the C-7
        //    values the dashboard and the history page read. payments.reference_number is UNIQUE, so a second row with
        //    the same bank reference still fails at the database, as before.
        $insert = $this->pdo->prepare("
            INSERT INTO payments (student_id, billing_id, amount, payment_date, payment_channel, reference_number, payment_status, verified_by, verified_at, transaction_type, payment_method)
            VALUES (:student_id, :billing_id, :amount, :payment_date, 'Bank', :reference, 'Verified', :verified_by, CURRENT_TIMESTAMP, 'Payment Concern', 'Bank Transfer')
        ");
        $insert->execute([
            ':student_id' => $command->studentId, ':billing_id' => $command->billingId, ':amount' => $command->amount,
            ':payment_date' => $concern->transactionDate, ':reference' => $concern->bankReference, ':verified_by' => $command->actorUserId,
        ]);
        $paymentId = (int) $this->pdo->lastInsertId();

        // 4. The selection (posting_source CONCERN) and the key, before the allocation, so a rollback removes all three.
        $this->storeSelection($paymentId, PostPaymentCommand::SOURCE_CONCERN, $selection);
        $this->pdo->prepare("INSERT INTO payment_posting_keys (posting_key, posting_source, payment_id) VALUES (:key, 'CONCERN', :payment_id)")
            ->execute([':key' => $command->idempotencyKey, ':payment_id' => $paymentId]);

        // 5. Allocate through the allocation service only (S0-2a rule 4): ALL_OUTSTANDING (C-3), amount as a DECIMAL string.
        [$allocationContext, $allocationTargetId] = $selection->toAllocationContext();
        (new PaymentAllocationService($this->pdo))->allocatePayment(
            $paymentId,
            $command->studentId,
            $command->billingId,
            $command->amount,                        // DECIMAL string, never float
            $allocationContext,
            $allocationTargetId,
            $selection->allocationItemIds()
        );

        $result = $this->resultFor(['payment_id' => $paymentId, 'reference_number' => $concern->bankReference, 'amount' => $command->amount], false);

        // 6. Defence in depth (AC-30.05): a concern payment is always allocated in full (no unapplied credit), never more.
        $allocated = 0;
        foreach ($result->allocations as $allocation) {
            $allocated += LedgerMoney::storedToCentavos($allocation['amount']);
        }
        if ($allocated !== $command->amountCentavos) {
            throw new LedgerPostingException('ALLOCATION_EXCEEDS_PAYMENT', 'The allocation does not match the payment amount.', 422);
        }
        return $result;
    }

    /** The "body" of a concern posting: a verified Bank Transfer concern payment by this Officer with this evidence. */
    private function sameConcernBody(array $payment, PostPaymentCommand $command, ConcernEvidence $concern): bool
    {
        return (string) $payment['transaction_type'] === 'Payment Concern'
            && (string) $payment['payment_method'] === 'Bank Transfer'
            && (string) $payment['payment_channel'] === 'Bank'
            && (string) $payment['payment_status'] === 'Verified'
            && (int) $payment['student_id'] === $command->studentId
            && (int) $payment['billing_id'] === $command->billingId
            && (int) $payment['verified_by'] === $command->actorUserId
            && LedgerMoney::storedToCentavos($payment['amount']) === $command->amountCentavos
            && (string) $payment['reference_number'] === $concern->bankReference
            && (string) $payment['payment_date'] === $concern->transactionDate;
    }

    public function changePendingStatus(PendingStatusChangeCommand $command): int
    {
        $this->requireCallerTransaction();
        // The SQL below is moved unchanged from the webhook (only Pending rows are touched).
        switch ($command->change) {
            case PendingStatusChangeCommand::NOTE_TEST_ATTEMPT_FAILED:
                $stmt = $this->pdo->prepare(
                    "UPDATE payments
                     SET remarks = CASE
                         WHEN COALESCE(remarks, '') LIKE '%[PayMongo test attempt failed]%' THEN remarks
                         ELSE CONCAT(COALESCE(remarks, ''), ' [PayMongo test attempt failed]')
                     END
                     WHERE payment_id = :payment_id
                       AND payment_status = 'Pending'"
                );
                $stmt->execute([':payment_id' => $command->paymentId]);
                return $stmt->rowCount();

            case PendingStatusChangeCommand::MARK_FAILED:
                $stmt = $this->pdo->prepare("UPDATE payments SET payment_status = 'Failed' WHERE payment_intent_id = :pi_id AND payment_status = 'Pending'");
                $stmt->execute([':pi_id' => $command->providerReference]);
                return $stmt->rowCount();

            case PendingStatusChangeCommand::MARK_EXPIRED:
                // Older schemas may lack the Expired state or the QR method id column; keep the old fallbacks.
                $hasPaymentMethodColumn = (bool) $this->pdo->query("SHOW COLUMNS FROM payments LIKE 'payment_method_id'")->fetch(PDO::FETCH_ASSOC);
                $statusColumn = $this->pdo->query("SHOW COLUMNS FROM payments LIKE 'payment_status'")->fetch(PDO::FETCH_ASSOC);
                $supportsExpiredState = stripos((string) ($statusColumn['Type'] ?? ''), "'Expired'") !== false;
                // Two placeholder names (:pi_id, :pm_id) for the same value: a repeated name only works with
                // emulated prepares, and the Ledger must work with native prepares too.
                $expiryLookup = $hasPaymentMethodColumn
                    ? '(payment_intent_id = :pi_id OR payment_method_id = :pm_id)'
                    : 'payment_intent_id = :pi_id';
                $expiryParams = [':pi_id' => $command->providerReference, ':event_environment' => $command->environment];
                if ($hasPaymentMethodColumn) $expiryParams[':pm_id'] = $command->providerReference;
                $expiryStatusAssignment = $supportsExpiredState ? "payment_status = 'Expired'," : '';
                $stmt = $this->pdo->prepare(
                    "UPDATE payments
                     SET {$expiryStatusAssignment}
                         remarks = CASE
                             WHEN COALESCE(remarks, '') LIKE '%[QR Expired]%' THEN remarks
                             ELSE CONCAT(COALESCE(remarks,''), ' [QR Expired]')
                         END
                     WHERE {$expiryLookup}
                       AND gateway_environment = :event_environment
                       AND payment_status = 'Pending'"
                );
                $stmt->execute($expiryParams);
                return $stmt->rowCount();

            case PendingStatusChangeCommand::ATTACH_PROVIDER_INTENT:
                // Hosted Checkout may create a fresh payment intent after a failed try. The caller has already
                // bound the event to this attempt (session id + reference) under the row lock.
                $stmt = $this->pdo->prepare(
                    "UPDATE payments SET payment_intent_id = :intent_id
                     WHERE payment_id = :payment_id AND payment_status IN ('Pending', 'Expired')"
                );
                $stmt->execute([':intent_id' => $command->providerReference, ':payment_id' => $command->paymentId]);
                return $stmt->rowCount();

            case PendingStatusChangeCommand::ATTACH_CHECKOUT_SESSION:
                $stmt = $this->pdo->prepare(
                    "UPDATE payments
                     SET checkout_session_id = :session_id, payment_intent_id = :intent_id
                     WHERE payment_id = :payment_id AND payment_status = 'Pending'"
                );
                $stmt->execute([
                    ':session_id' => $command->providerReference,
                    ':intent_id' => $command->secondaryReference,
                    ':payment_id' => $command->paymentId,
                ]);
                return $stmt->rowCount();

            case PendingStatusChangeCommand::ATTACH_QR_INTENT:
                $hasPaymentMethodColumn = $command->secondaryReference !== null
                    && (bool) $this->pdo->query("SHOW COLUMNS FROM payments LIKE 'payment_method_id'")->fetch(PDO::FETCH_ASSOC);
                $pmClause = $hasPaymentMethodColumn ? ', payment_method_id = :payment_method_id' : '';
                $stmt = $this->pdo->prepare(
                    "UPDATE payments
                     SET payment_intent_id = :payment_intent_id{$pmClause}
                     WHERE payment_id = :payment_id AND payment_status = 'Pending'"
                );
                $params = [
                    ':payment_intent_id' => $command->providerReference,
                    ':payment_id' => $command->paymentId,
                ];
                if ($hasPaymentMethodColumn) {
                    $params[':payment_method_id'] = $command->secondaryReference;
                }
                $stmt->execute($params);
                return $stmt->rowCount();

            case PendingStatusChangeCommand::MARK_INIT_FAILED:
                $stmt = $this->pdo->prepare(
                    "UPDATE payments
                     SET payment_status = 'Failed', remarks = :remarks
                     WHERE payment_id = :payment_id AND payment_status = 'Pending'"
                );
                $stmt->execute([
                    ':remarks' => $command->remarks,
                    ':payment_id' => $command->paymentId,
                ]);
                return $stmt->rowCount();

            case PendingStatusChangeCommand::MARK_CANCELLED:
                $stmt = $this->pdo->prepare(
                    "UPDATE payments
                     SET payment_status = 'Cancelled', payment_date = NOW()
                     WHERE payment_id = :payment_id AND payment_status = 'Pending'"
                );
                $stmt->execute([':payment_id' => $command->paymentId]);
                return $stmt->rowCount();

            case PendingStatusChangeCommand::MARK_EXPIRED_IF_DUE:
                $stmt = $this->pdo->prepare(
                    "UPDATE payments
                     SET payment_status = 'Expired'
                     WHERE payment_id = :payment_id
                       AND payment_status = 'Pending'
                       AND expires_at <= NOW()"
                );
                $stmt->execute([':payment_id' => $command->paymentId]);
                return $stmt->rowCount();

            case PendingStatusChangeCommand::MARK_EXPIRED_BY_ID:
                $stmt = $this->pdo->prepare(
                    "UPDATE payments
                     SET payment_status = 'Expired'
                     WHERE payment_id = :payment_id AND payment_status = 'Pending'"
                );
                $stmt->execute([':payment_id' => $command->paymentId]);
                return $stmt->rowCount();

            case PendingStatusChangeCommand::REPLACE_CHECKOUT_SESSION:
                $stmt = $this->pdo->prepare(
                    "UPDATE payments
                     SET checkout_session_id = :cs_id, payment_intent_id = :intent_id, reference_number = :ref
                     WHERE payment_id = :payment_id AND payment_status = 'Pending'"
                );
                $stmt->execute([
                    ':cs_id' => $command->providerReference,
                    ':intent_id' => $command->secondaryReference,
                    ':ref' => $command->replacementReference,
                    ':payment_id' => $command->paymentId,
                ]);
                return $stmt->rowCount();
        }
        throw new LedgerPostingException('INVALID_COMMAND', 'Unknown pending status change.');
    }

    public function createPendingGatewayAttempt(CreatePendingGatewayAttemptCommand $command): int
    {
        $this->requireCallerTransaction();
        $expiryExpression = $command->qrExpiryMinutes !== null
            ? 'DATE_ADD(NOW(), INTERVAL ' . $command->qrExpiryMinutes . ' MINUTE)'
            : 'NULL';
        $stmt = $this->pdo->prepare(
            "INSERT INTO payments
                (student_id, billing_id, category_id, allocation_context, billing_item_id,
                 transaction_type, payment_method, amount, processing_fee, checkout_total,
                 payment_channel, reference_number, payment_status, payment_date, expires_at, gateway_environment)
             VALUES
                (:student_id, :billing_id, :category_id, :allocation_context, :billing_item_id,
                 'Online', 'Online', :amount, :processing_fee, :checkout_total,
                 :payment_channel, :reference_number, 'Pending', CURDATE(), {$expiryExpression}, :gateway_environment)"
        );
        $stmt->execute([
            ':student_id' => $command->studentId,
            ':billing_id' => $command->billingId,
            ':category_id' => $command->categoryId,
            ':allocation_context' => $command->allocationContext,
            ':billing_item_id' => $command->billingItemId,
            ':amount' => $command->amount,
            ':processing_fee' => $command->processingFee,
            ':checkout_total' => $command->checkoutTotal,
            ':payment_channel' => $command->paymentChannel,
            ':reference_number' => $command->referenceNumber,
            ':gateway_environment' => $command->environment,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function requireCallerTransaction(): void
    {
        // The Ledger never opens its own transaction: posting must commit or roll back together with the
        // caller's other writes (event record, audit outbox). Refusing here makes a missing transaction loud.
        if (!$this->pdo->inTransaction()) {
            throw new LedgerPostingException('NO_ACTIVE_TRANSACTION', 'The Ledger must run inside the caller\'s transaction.', 500);
        }
    }

    /** @return array<string,mixed>|null */
    private function lockAttemptByKey(string $key): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT payment_id, student_id, billing_id, transaction_type, payment_status, amount, checkout_total,
                    gateway_environment, allocation_context, billing_item_id, reference_number
             FROM payments WHERE reference_number = :reference_number FOR UPDATE'
        );
        $stmt->execute([':reference_number' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** The "body" of a gateway posting: who, which billing, how much, and what PayMongo charged. */
    private function sameBody(array $payment, PostPaymentCommand $command): bool
    {
        return (int) $payment['student_id'] === $command->studentId
            && (int) $payment['billing_id'] === $command->billingId
            && LedgerMoney::storedToCentavos($payment['amount']) === $command->amountCentavos
            && $payment['checkout_total'] !== null
            && LedgerMoney::storedToCentavos($payment['checkout_total']) === $command->providerTotalCentavos;
    }

    /** Builds the result from the stored rows, so a replay returns exactly what the first post produced. */
    private function resultFor(array $payment, bool $replayed, ?string $changeAmount = null, ?bool $selectionCompared = null): LedgerPostingResult
    {
        $stmt = $this->pdo->prepare(
            'SELECT billing_item_id, allocated_amount FROM payment_allocations WHERE payment_id = :pid ORDER BY allocation_id'
        );
        $stmt->execute([':pid' => (int) $payment['payment_id']]);
        $allocations = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $allocations[] = [
                'billing_item_id' => (int) $row['billing_item_id'],
                'amount' => LedgerMoney::fromCentavos(LedgerMoney::storedToCentavos($row['allocated_amount'])),
            ];
        }
        return new LedgerPostingResult(
            (int) $payment['payment_id'],
            (string) $payment['reference_number'],
            'Verified',
            LedgerMoney::fromCentavos(LedgerMoney::storedToCentavos($payment['amount'])),
            $allocations !== [],
            $allocations,
            $replayed,
            $changeAmount,
            $selectionCompared
        );
    }
}
