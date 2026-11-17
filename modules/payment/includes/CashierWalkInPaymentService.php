<?php

/**
 * D-1b: cashier walk-in payment posting, moved out of pages/cashier/payment-collection-portal.php unchanged in
 * behaviour, so the page and the two-cashier race test run the same code.
 *
 * Lock order inside the one write transaction (documented in OfficialReceiptService):
 *   1. OR sequence row (FOR UPDATE)             - first, before any plain read
 *   2. cashier idempotency claim (insert + FOR UPDATE)
 *   3. billing and ALL its items (FOR UPDATE)
 *   then the validation reads, then the OR number is used, the payment inserted, and allocated.
 * On any failure the whole transaction rolls back: the OR number is not used and no gap is left. A replayed
 * submission (same idempotency key) commits without using an OR number.
 */
require_once __DIR__ . '/OfficialReceiptService.php';
require_once __DIR__ . '/PaymentAllocationService.php';
require_once __DIR__ . '/PaymentSecurityService.php';

final class CashierWalkInPaymentService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string,mixed> $post the submitted form fields
     * @return array{payment_id:int,receipt_number:string,student_id:int,billing_id:int,amount:float,payment_context:string,replay:bool}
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
        $amount_paid = self::money($post['amount_paid'] ?? null, 'Amount applied');
        $cashReceivedInput = $post['cash_received'] ?? '';
        if (!is_scalar($cashReceivedInput)) {
            throw new InvalidArgumentException('Cash received must be a valid amount.');
        }
        $cashReceivedInput = trim((string) $cashReceivedInput);
        $cash_received = $cashReceivedInput === '' ? $amount_paid : self::money($cashReceivedInput, 'Cash received');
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
        $requestFingerprint = hash('sha256', json_encode([
            'student_id' => (int) $student_id,
            'billing_id' => (int) $billing_id,
            'amount_paid' => number_format($amount_paid, 2, '.', ''),
            'cash_received' => number_format($cash_received, 2, '.', ''),
            'payment_context' => $payment_context,
            'category_id' => $category_id,
            'item_id' => $item_id,
            'remarks' => $remarks,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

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
            (new PaymentSecurityService($this->pdo))->validatePaymentContext(
                $payment_context,
                $amount_paid,
                (float) $bill['remaining_balance'],
                $bill,
                $payment_context === 'SPECIFIC_ITEM' ? $item_id : null,
                $category_id
            );
            if ($amount_paid <= 0) {
                throw new Exception('Please enter a valid payment amount.');
            }
            if ($cash_received < $amount_paid) {
                throw new Exception('Cash received (₱' . number_format($cash_received, 2) . ') cannot be less than the amount applied to balance (₱' . number_format($amount_paid, 2) . ').');
            }
            $change_amount = round($cash_received - $amount_paid, 2);

            // 4. Use the locked OR number (rolled back with everything else if a later step fails).
            $reference_number = $receipts->consume();

            $stmtPayment = $this->pdo->prepare("
                INSERT INTO payments (student_id, billing_id, verified_by, transaction_type, payment_method, amount, cash_received, change_amount, payment_channel, reference_number, payment_status, payment_date, receipt_number, remarks, verified_at)
                VALUES (:student_id, :billing_id, :verified_by, 'Walk-in', 'Walk-in', :amount, :cash_received, :change_amount, :channel, :ref, 'Verified', CURDATE(), :receipt, :remarks, CURRENT_TIMESTAMP)
            ");
            $stmtPayment->execute([
                ':student_id' => $student_id, ':billing_id' => $billing_id, ':verified_by' => $cashierId, ':amount' => $amount_paid,
                ':cash_received' => $cash_received, ':change_amount' => $change_amount, ':channel' => $payment_channel,
                ':ref' => $reference_number, ':receipt' => $reference_number, ':remarks' => $remarks,
            ]);
            $payment_id = (int) $this->pdo->lastInsertId();

            $allocationTargetId = $payment_context === 'SPECIFIC_ITEM' ? $item_id : $category_id;
            $allocationService->allocatePayment($payment_id, (int) $student_id, (int) $billing_id, $amount_paid, $payment_context, $allocationTargetId);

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
            throw $e;
        }
    }

    private static function money(mixed $value, string $field): float
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException($field . ' must be a valid amount.');
        }
        $raw = trim((string) $value);
        if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $raw)) {
            throw new InvalidArgumentException($field . ' must be a positive amount with up to two decimal places.');
        }
        return (float) $raw;
    }
}
