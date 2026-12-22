<?php

/**
 * D-1b: cashier walk-in payment posting, moved out of pages/cashier/payment-collection-portal.php unchanged in
 * behaviour, so the page and the two-cashier race test run the same code.
 *
 * Lock order inside the one write transaction (documented in OfficialReceiptService):
 *   1. OR sequence row (FOR UPDATE)             - first, before any plain read
 *   2. cashier idempotency claim (insert + FOR UPDATE)
 *   3. billing and ALL its items (FOR UPDATE)
 *   then the validation reads, then the OR number is used, and the payment is posted and allocated.
 * On any failure the whole transaction rolls back: the OR number is not used and no gap is left. A replayed
 * submission (same idempotency key) commits without using an OR number.
 *
 * S0-2b: this service no longer writes `payments` or `payment_allocations`. At the point where it used to insert the
 * row, it hands the Ledger one postPayment(CASHIER) command inside this same transaction (lock order unchanged). The
 * Ledger key is the receipt number just used (S2B-2). The form key and its fingerprint stay here, in
 * cashier_payment_idempotency, owned by Collections & Cashier. Money is integer centavos on this path (no float).
 *
 * S0-2b2a: several items (`item_ids[]`, SPECIFIC_ITEM context) are accepted for the new Cashier screen; today's screen
 * is unchanged and never sends them. The Ledger stores the selection and enforces the enrollment minimum (B2-4).
 */
require_once __DIR__ . '/OfficialReceiptService.php';
require_once __DIR__ . '/PaymentAllocationService.php';
require_once __DIR__ . '/PaymentSecurityService.php';
require_once __DIR__ . '/ledger/InProcessPaymentLedger.php';

final class CashierWalkInPaymentService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string,mixed> $post the submitted form fields
     * @return array{payment_id:int,receipt_number:string,student_id:int,billing_id:int,amount:string,payment_context:string,replay:bool}
     *         amount is a normalized DECIMAL string (e.g. "1500.00") since S0-2b; it was a float before
     */
    public function post(array $post, int $cashierId): array
    {
        if ($cashierId <= 0) {
            throw new RuntimeException('Cashier account required.');
        }
        $billing_id = $post['billing_id'] ?? '';
        $student_id = $post['student_id'] ?? '';
        if (!is_scalar($billing_id) || !preg_match('/^\d+$/D', (string) $billing_id)) {
            throw new InvalidArgumentException('Billing record is required. Refresh and select the student again.');
        }
        if (!is_scalar($student_id) || !preg_match('/^\d+$/D', (string) $student_id)) {
            throw new InvalidArgumentException('Student record is required.');
        }
        $amountCentavos = self::money($post['amount_paid'] ?? null, 'Amount applied');
        $cashReceivedInput = $post['cash_received'] ?? '';
        if (!is_scalar($cashReceivedInput)) {
            throw new InvalidArgumentException('Cash received must be a valid amount.');
        }
        $cashReceivedInput = trim((string) $cashReceivedInput);
        $cashCentavos = $cashReceivedInput === '' ? $amountCentavos : self::money($cashReceivedInput, 'Cash received');
        $amount_paid = LedgerMoney::fromCentavos($amountCentavos);     // DECIMAL string, e.g. "1500.00"
        $cash_received = LedgerMoney::fromCentavos($cashCentavos);
        $payment_context = $post['payment_context'] ?? 'GENERAL_PRIORITY';
        $categoryInput = $post['category_id'] ?? null;
        $itemInput = $post['item_id'] ?? null;
        $category_id = $categoryInput !== null && is_scalar($categoryInput) && preg_match('/^\d+$/D', (string) $categoryInput) ? (int) $categoryInput : null;
        $item_id = $itemInput !== null && is_scalar($itemInput) && preg_match('/^\d+$/D', (string) $itemInput) ? (int) $itemInput : null;
        $idempotencyInput = $post['idempotency_key'] ?? '';
        $idempotency_key = is_scalar($idempotencyInput) ? strtolower(trim((string) $idempotencyInput)) : '';
        // Cashier collection is cash-only. Never accept channel or OR data from the browser.
        $payment_channel = 'Cash';
        $remarksInput = $post['remarks'] ?? '';
        if (!is_scalar($remarksInput)) {
            throw new InvalidArgumentException('Remarks must be plain text.');
        }
        $remarks = trim((string) $remarksInput);
        if ((int) $student_id <= 0) {
            throw new Exception('Student record is required.');
        }
        if (!preg_match('/^[a-f0-9]{64}$/D', $idempotency_key)) {
            throw new RuntimeException('This payment form expired. Refresh the page and try again.');
        }
        if (!is_string($payment_context) || !in_array($payment_context, ['GENERAL_PRIORITY', 'ENROLLMENT_PRIORITY', 'CATEGORY_PRIORITY', 'SPECIFIC_ITEM'], true)) {
            throw new InvalidArgumentException('Select a valid payment context.');
        }
        $item_ids = self::itemIds($post, $payment_context);   // S0-2b2a: null when the form sends no item_ids[]
        // The fingerprint text must stay byte-identical to the one stored before S0-2b ("1500.00"), so a form sent
        // just before a deploy still replays. fromCentavos() gives the same text number_format($float, 2, '.', '') gave.
        // S0-2b2a: without item_ids the fields are exactly as before (byte-identical); with item_ids one canonical
        // field is added at the end: the ids as integers, in the order sent.
        $fingerprintFields = [
            'student_id' => (int) $student_id,
            'billing_id' => (int) $billing_id,
            'amount_paid' => $amount_paid,
            'cash_received' => $cash_received,
            'payment_context' => $payment_context,
            'category_id' => $category_id,
            'item_id' => $item_id,
            'remarks' => $remarks,
        ];
        if ($item_ids !== null) {
            $fingerprintFields['item_ids'] = $item_ids;
        }
        $requestFingerprint = hash('sha256', json_encode($fingerprintFields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $receipts = new OfficialReceiptService($this->pdo);
        $receipts->ensureSequence();   // the year's row exists before the transaction (uses no number)
        $this->pdo->beginTransaction();
        try {
            // 1. OR sequence first (D-1b): no plain read before it, and two cashiers post one after the other.
            $receipts->lock();

            // 2. Claim this exact cashier submission. The unique key serializes simultaneous retries.
            $claim = $this->pdo->prepare("INSERT INTO cashier_payment_idempotency (cashier_user_id, idempotency_key, request_fingerprint, payment_id)
                VALUES (?, ?, ?, NULL)
                ON DUPLICATE KEY UPDATE idempotency_key = VALUES(idempotency_key)");
            $claim->execute([$cashierId, $idempotency_key, $requestFingerprint]);
            $claimLookup = $this->pdo->prepare('SELECT request_fingerprint, payment_id FROM cashier_payment_idempotency WHERE cashier_user_id = ? AND idempotency_key = ? FOR UPDATE');
            $claimLookup->execute([$cashierId, $idempotency_key]);
            $claimRow = $claimLookup->fetch(PDO::FETCH_ASSOC);
            if (!$claimRow || !hash_equals((string) $claimRow['request_fingerprint'], $requestFingerprint)) {
                throw new RuntimeException('This payment form was already used for different payment details. Refresh and review the student and amount.');
            }
            if ((int) ($claimRow['payment_id'] ?? 0) > 0) {
                $existingPayment = $this->pdo->prepare("SELECT payment_id, receipt_number FROM payments WHERE payment_id = ? AND verified_by = ? AND transaction_type = 'Walk-in' AND payment_channel = 'Cash' AND payment_status = 'Verified' LIMIT 1");
                $existingPayment->execute([(int) $claimRow['payment_id'], $cashierId]);
                $existing = $existingPayment->fetch(PDO::FETCH_ASSOC);
                if (!$existing) {
                    throw new RuntimeException('The prior payment record needs review. No additional payment was posted.');
                }
                $this->pdo->commit();   // replay: the OR sequence was only locked, never advanced
                return ['payment_id' => (int) $existing['payment_id'], 'receipt_number' => (string) $existing['receipt_number'], 'student_id' => (int) $student_id,
                    'billing_id' => (int) $billing_id, 'amount' => $amount_paid, 'payment_context' => $payment_context, 'replay' => true];
            }

            // 3. Billing and all its items, locked before the validation reads.
            $allocationService = new PaymentAllocationService($this->pdo);
            $bill = $allocationService->lockBillingForPosting((int) $billing_id);
            if (!$bill) {
                throw new Exception('Billing record not found.');
            }

            // Validation reads (plain reads are safe now: every row this posting will change is already locked).
            if ($item_ids === null) {
                (new PaymentSecurityService($this->pdo))->validatePaymentContext(
                    $payment_context,
                    $amountCentavos,
                    LedgerMoney::storedToCentavos($bill['remaining_balance']),
                    $bill,
                    $payment_context === 'SPECIFIC_ITEM' ? $item_id : null,
                    $category_id
                );
            } else {
                // S0-2b2a, several items: the billing-level checks here (same messages). Each item (this billing,
                // unpaid, remaining > 0) and the selected total are checked by the allocation, which refuses the
                // whole posting when one item is not payable (rolled back: no OR number is used).
                if ($amountCentavos <= 0) {
                    throw new Exception('Invalid Payment Amount: Must be greater than zero.');
                }
                if ($amountCentavos > LedgerMoney::storedToCentavos($bill['remaining_balance'])) {
                    throw new Exception('Invalid Payment Amount: Amount cannot exceed the outstanding balance.');
                }
            }
            if ($amountCentavos <= 0) {
                throw new Exception('Please enter a valid payment amount.');
            }
            if ($cashCentavos < $amountCentavos) {
                throw new Exception('Cash received (₱' . LedgerMoney::formatCentavos($cashCentavos) . ') cannot be less than the amount applied to balance (₱' . LedgerMoney::formatCentavos($amountCentavos) . ').');
            }

            // 4. Use the locked OR number (rolled back with everything else if a later step fails).
            $reference_number = $receipts->consume();

            // 5. The Ledger posts the walk-in payment and allocates it, inside this transaction (S0-2b). Its key is the
            //    receipt number just used; the change is computed there in centavos.
            $posting = (new InProcessPaymentLedger($this->pdo))->postPayment(new PostPaymentCommand(
                source: PostPaymentCommand::SOURCE_CASHIER,
                idempotencyKey: $reference_number,
                studentId: (int) $student_id,
                billingId: (int) $billing_id,
                amount: $amount_paid,
                actorUserId: $cashierId,
                selection: self::selection($payment_context, $category_id, $item_id, $item_ids),
                tender: new CashierTender($cash_received),
                remarks: $remarks
            ));
            $payment_id = $posting->paymentId;

            $completeClaim = $this->pdo->prepare('UPDATE cashier_payment_idempotency SET payment_id = ? WHERE cashier_user_id = ? AND idempotency_key = ? AND payment_id IS NULL');
            $completeClaim->execute([$payment_id, $cashierId, $idempotency_key]);
            if ($completeClaim->rowCount() !== 1) {
                throw new RuntimeException('Unable to finalize the cashier payment request. The payment was not committed.');
            }
            $this->pdo->commit();
            return ['payment_id' => $payment_id, 'receipt_number' => $reference_number, 'student_id' => (int) $student_id, 'billing_id' => (int) $billing_id,
                'amount' => $amount_paid, 'payment_context' => $payment_context, 'replay' => false];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // S0-2b2a: the enrollment minimum is a business rule the Cashier must read, so its safe Ledger message
            // is shown as a validation message (a LedgerPostingException is otherwise shown as a generic error).
            if ($e instanceof LedgerPostingException && $e->errorCode === 'BELOW_ENROLLMENT_MINIMUM') {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
            throw $e;
        }
    }

    /**
     * S0-2b2a: the optional `item_ids[]` list (several items, SPECIFIC_ITEM context). Null when the form does not send
     * it, so today's screen and its fingerprint are unchanged. Refused before any database work: a mix with `item_id`,
     * a list for another context, an empty list, a non-integer, a duplicate, or more than AllocationSelection::MAX_ITEMS.
     *
     * @param array<string,mixed> $post
     * @return list<int>|null
     */
    private static function itemIds(array $post, string $context): ?array
    {
        if (!array_key_exists('item_ids', $post)) {
            return null;
        }
        $raw = $post['item_ids'];
        $single = $post['item_id'] ?? null;
        if ($single !== null && $single !== '') {
            throw new InvalidArgumentException('Invalid Context: Send either one item or a list of items, not both.');
        }
        if ($context !== 'SPECIFIC_ITEM') {
            throw new InvalidArgumentException('Invalid Context: A list of items is only allowed for SPECIFIC_ITEM context.');
        }
        if (!is_array($raw) || !array_is_list($raw) || $raw === []) {
            throw new InvalidArgumentException('Invalid Context: Select at least one item.');
        }
        if (count($raw) > AllocationSelection::MAX_ITEMS) {
            throw new InvalidArgumentException('Invalid Context: Select at most ' . AllocationSelection::MAX_ITEMS . ' items.');
        }
        $ids = [];
        foreach ($raw as $value) {
            if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value) || (int) $value > 4294967295) {
                throw new InvalidArgumentException('Invalid Context: Each selected item must be a valid item.');
            }
            $ids[] = (int) $value;
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new InvalidArgumentException('Invalid Context: An item is selected more than once.');
        }
        return $ids;
    }

    /**
     * The submitted amount as integer centavos. Same accepted text and same messages as before S0-2b; it no longer
     * returns a float. Zero passes here and is refused by the validation, as before.
     */
    private static function money(mixed $value, string $field): int
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException($field . ' must be a valid amount.');
        }
        $raw = trim((string) $value);
        if (!preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', $raw, $m)) {
            throw new InvalidArgumentException($field . ' must be a positive amount with up to two decimal places.');
        }
        return ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    /**
     * The screen's payment context as a Ledger allocation selection. The validation has already refused a missing
     * category or item, so the targets here are positive. GENERAL and ENROLLMENT take no target (the allocation
     * service ignored one before, too).
     */
    private static function selection(string $context, ?int $categoryId, ?int $itemId, ?array $itemIds = null): AllocationSelection
    {
        if ($itemIds !== null) {
            return AllocationSelection::specificItems($itemIds);   // S0-2b2a: several items (SPECIFIC_ITEM context only)
        }
        return match ($context) {
            'ENROLLMENT_PRIORITY' => AllocationSelection::enrollmentPriority(),
            'CATEGORY_PRIORITY' => AllocationSelection::legacyCategory((int) $categoryId),
            'SPECIFIC_ITEM' => AllocationSelection::specificItems([(int) $itemId]),
            default => AllocationSelection::allOutstanding(),   // GENERAL_PRIORITY
        };
    }
}
