<?php
/**
 * Payment Concern Service
 * Handles submission, retrieval, and verification of payment concerns.
 */
require_once __DIR__ . '/PaymentAllocationService.php';
require_once __DIR__ . '/PaymentNotificationService.php';

class PaymentConcernService {
    private $pdo;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    /**
     * Submits a new payment concern.
     * 
     * @param string $studentNumber
     * @param string $issueType
     * @param string $referenceNo
     * @param string $remarks
     * @param string $receiptPath
     * @return int concern_id
     */
    public function submitConcern($studentNumber, $issueType, $referenceNo, $remarks, $receiptPath) {
        try {
            $this->pdo->beginTransaction();

            $stmtStud = $this->pdo->prepare("SELECT student_id FROM students WHERE student_number = :snum LIMIT 1");
            $stmtStud->execute([':snum' => $studentNumber]);
            $student = $stmtStud->fetch(PDO::FETCH_ASSOC);

            if (!$student) {
                throw new Exception("Student record not found.");
            }
            $studentId = $student['student_id'];

            $paymentId = null;
            if (!empty($referenceNo)) {
                $stmtPay = $this->pdo->prepare("SELECT payment_id FROM payments WHERE reference_number = :ref AND student_id = :sid LIMIT 1");
                $stmtPay->execute([':ref' => $referenceNo, ':sid' => $studentId]);
                $payRow = $stmtPay->fetch(PDO::FETCH_ASSOC);
                if ($payRow) {
                    $paymentId = $payRow['payment_id'];
                }
            }

            $combinedRemarks = "[$issueType] " . $remarks;
            $stmtInsert = $this->pdo->prepare("
                INSERT INTO payment_concerns (student_id, payment_id, receipt_path, verification_status, ocr_status, remarks) 
                VALUES (:sid, :pid, :rpath, 'Pending', 'Processing', :rem)
            ");
            $stmtInsert->execute([
                ':sid'   => $studentId,
                ':pid'   => $paymentId,
                ':rpath' => $receiptPath,
                ':rem'   => $combinedRemarks
            ]);

            $concernId = $this->pdo->lastInsertId();

            $this->pdo->commit();
            return $concernId;
            
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Retrieves all concerns for a specific student.
     */
    public function getStudentConcerns($studentId) {
        $stmt = $this->pdo->prepare("
            SELECT pc.*, p.amount, p.payment_date 
            FROM payment_concerns pc
            LEFT JOIN payments p ON pc.payment_id = p.payment_id
            WHERE pc.student_id = :sid
            ORDER BY pc.submitted_at DESC
        ");
        $stmt->execute([':sid' => $studentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Retrieves all concerns for the Cashier/Accounting Queue
     */
    public function getQueue() {
        $stmt = $this->pdo->prepare("
            SELECT pc.*, p.amount as payment_amount, p.billing_id, p.payment_channel, 
                   s.student_number, s.full_name,
                   o.ocr_result_id, o.extracted_amount, o.bank_name, o.confidence_score,
                   o.reference_number as ocr_ref, o.transaction_date, o.extraction_status
            FROM payment_concerns pc
            LEFT JOIN payments p ON pc.payment_id = p.payment_id
            JOIN students s ON pc.student_id = s.student_id
            LEFT JOIN ocr_results o ON pc.concern_id = o.concern_id
            ORDER BY pc.submitted_at DESC
        ");
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Verifies or rejects a payment concern (Phase 7H / 7I)
     */
    public function verifyConcern($concernId, $action, $reviewerId, $remarks, $billingId = null, $verifiedData = []) {
        if (!in_array($action, ['Verify', 'Reject', 'Hold'], true)) {
            throw new Exception('Invalid concern decision.');
        }
        try {
            $this->pdo->beginTransaction();

            $stmtGet = $this->pdo->prepare("SELECT payment_id, student_id, verification_status, ocr_status FROM payment_concerns WHERE concern_id = :cid FOR UPDATE");
            $stmtGet->execute([':cid' => $concernId]);
            $concern = $stmtGet->fetch(PDO::FETCH_ASSOC);
            
            if (!$concern) {
                throw new Exception("Payment concern not found.");
            }
            if (!in_array($concern['verification_status'], ['Pending', 'On Hold'], true)) {
                throw new Exception("This concern has already been processed (Status: {$concern['verification_status']}).");
            }

            $paymentId = $concern['payment_id'];
            $studentId = $concern['student_id'];

            if ($action === 'Hold') {
                if ($remarks === '') {
                    throw new Exception('An investigation reason is required to hold this concern.');
                }
                $hold = $this->pdo->prepare("UPDATE payment_concerns SET verification_status = 'On Hold', hold_reason = ?, held_by = ?, held_at = CURRENT_TIMESTAMP WHERE concern_id = ?");
                $hold->execute([$remarks, $reviewerId, $concernId]);
            } elseif ($action === 'Reject') {
                if ($remarks === '') {
                    throw new Exception('A rejection reason is required.');
                }
                $reject = $this->pdo->prepare("UPDATE payment_concerns SET verification_status = 'Rejected', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, remarks = CONCAT(COALESCE(remarks, ''), '\n[Review] ', ?), hold_reason = NULL, held_by = NULL, held_at = NULL WHERE concern_id = ?");
                $reject->execute([$reviewerId, $remarks, $concernId]);
                // Rejecting a concern must not reverse or reject an existing payment.
            } else {
                // OCR is supporting evidence only. Accounting may complete a manual
                // review when OCR is disabled, unavailable, partial, or failed.
                if (($verifiedData['review_confirmed'] ?? false) !== true) throw new Exception('Confirm that the original receipt and available evidence were reviewed.');
                $amount = filter_var($verifiedData['amount'] ?? null, FILTER_VALIDATE_FLOAT);
                $reference = strtoupper(trim((string)($verifiedData['reference_number'] ?? '')));
                $date = trim((string)($verifiedData['transaction_date'] ?? ''));
                $channel = trim((string)($verifiedData['payment_channel'] ?? ''));
                if ($amount === false || $amount <= 0 || $reference === '' || !preg_match('/^20\d{2}-\d{2}-\d{2}$/',$date)) throw new Exception('Verified amount, reference, and transaction date are required.');
                if (!in_array($channel,['GCash','Maya','PayMongo','Bank Transfer','Other'],true)) throw new Exception('Select a valid payment channel.');
                if (strtotime($date) > time() + 86400) throw new Exception('Transaction date cannot be in the future.');

                $existingVerified = $this->pdo->prepare("SELECT payment_id FROM payments WHERE UPPER(TRIM(reference_number)) = ? AND payment_status = 'Verified' AND payment_id <> ? LIMIT 1 FOR UPDATE");
                $existingVerified->execute([$reference, (int)$paymentId]);
                if ($existingVerified->fetchColumn()) {
                    throw new Exception('A verified payment already uses this reference. Investigate before posting another.');
                }

                if ($paymentId) {
                    $stmtPay = $this->pdo->prepare("SELECT * FROM payments WHERE payment_id = ? AND student_id = ? FOR UPDATE");
                    $stmtPay->execute([$paymentId, $studentId]);
                    $payment = $stmtPay->fetch(PDO::FETCH_ASSOC);
                    if (!$payment || $payment['payment_status'] !== 'Pending' || $payment['transaction_type'] !== 'Payment Concern') throw new Exception('Linked payment is not an unposted concern payment.');
                    if (abs((float)$payment['amount']-(float)$amount)>0.005 || strtoupper(trim((string)$payment['reference_number']))!==$reference || $payment['payment_date']!==$date) throw new Exception('Reviewed values differ from the linked payment. Hold the concern and investigate.');
                    $billingId = (int)$payment['billing_id'];
                    // D-1b lock order (billing -> billing items -> allocations) BEFORE any plain read, so the
                    // allocation below can never be refused with MariaDB 11.8 error 1020.
                    if (!(new PaymentAllocationService($this->pdo))->lockBillingForPosting($billingId)) {
                        throw new Exception('The billing of the linked payment was not found.');
                    }
                    $allocated = $this->pdo->prepare("SELECT allocation_id FROM payment_allocations WHERE payment_id = ? FOR UPDATE");
                    $allocated->execute([$paymentId]);
                    if ($allocated->fetchAll(PDO::FETCH_COLUMN) !== []) {
                        throw new Exception('This payment already has allocations.');
                    }
                    $this->pdo->prepare("UPDATE payments SET payment_status = 'Verified', verified_by = ?, verified_at = CURRENT_TIMESTAMP WHERE payment_id = ?")
                        ->execute([$reviewerId, $paymentId]);
                } else {
                    if (!$billingId) {
                        throw new Exception('Select the student billing to credit before approval.');
                    }
                    // The chosen billing must belong to the concern's student.
                    // D-1b: billing and all its items locked before the allocation reads.
                    $lockedBilling = (new PaymentAllocationService($this->pdo))->lockBillingForPosting((int) $billingId);
                    if (!$lockedBilling || (int) $lockedBilling['student_id'] !== (int) $studentId) {
                        throw new Exception('No billing owned by this student is available for the concern.');
                    }
                    $insert = $this->pdo->prepare("INSERT INTO payments (student_id, billing_id, amount, payment_date, payment_channel, reference_number, payment_status, verified_by, verified_at, transaction_type, payment_method) VALUES (?, ?, ?, ?, ?, ?, 'Verified', ?, CURRENT_TIMESTAMP, 'Payment Concern', ?)");
                    $insert->execute([$studentId, $billingId, $amount, $date, $channel, $reference, $reviewerId, $channel]);
                    $paymentId = (int)$this->pdo->lastInsertId();
                }
                $allocationService = new PaymentAllocationService($this->pdo);
                $allocationService->allocatePayment($paymentId, $studentId, $billingId, (float)$amount);
                $approve = $this->pdo->prepare("UPDATE payment_concerns SET payment_id = ?, verification_status = 'Verified', reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, hold_reason = NULL, held_by = NULL, held_at = NULL WHERE concern_id = ?");
                $approve->execute([$paymentId, $reviewerId, $concernId]);
            }

            $this->pdo->commit();
            if ($action === 'Verify' && !empty($paymentId)) {
                $noticePayment = $this->pdo->prepare("SELECT student_id, payment_id, amount, payment_channel, reference_number FROM payments WHERE payment_id = ? AND payment_status = 'Verified' LIMIT 1");
                $noticePayment->execute([$paymentId]);
                $postedPayment = $noticePayment->fetch(PDO::FETCH_ASSOC);
                if ($postedPayment) {
                    (new PaymentNotificationService($this->pdo))->notifyVerifiedPayment(
                        (int) $postedPayment['student_id'],
                        (int) $postedPayment['payment_id'],
                        (float) $postedPayment['amount'],
                        'Verified payment concern (' . (string) $postedPayment['payment_channel'] . ')',
                        (string) $postedPayment['reference_number']
                    );
                }
            }
            return true;
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
