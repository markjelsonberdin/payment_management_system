<?php
declare(strict_types=1);

require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/StudentCreditLedgerService.php';
require_once __DIR__ . '/StudentBalanceReadModelService.php';

/**
 * G-3 Student Credit Request Workflow Service.
 *
 * Orchestrates Maker-Checker requests on top of append-only student_credit_ledger:
 * - CREDIT_APPLICATION: Accounting Officer submits -> Accounting Manager approves & atomically posts.
 * - CREDIT_REFUND: Cashier submits -> Accounting Manager approves -> Cashier executes counter payout.
 *
 * All monetary validation and reservation math uses exact PaymentMoney integer centavos (zero PHP floats).
 */
final class StudentCreditRequestService
{
    private const MAX_CENTAVOS = 999999999999; // DECIMAL(12,2)

    private StudentCreditLedgerService $creditLedger;
    private StudentBalanceReadModelService $balanceService;

    public function __construct(private readonly PDO $pdo)
    {
        $this->creditLedger = new StudentCreditLedgerService($pdo);
        $this->balanceService = new StudentBalanceReadModelService($pdo);
    }

    public function isSchemaReady(): bool
    {
        return $this->tableExists('student_credit_ledger') && $this->tableExists('student_credit_requests');
    }

    public function pendingCount(): int
    {
        if (!$this->isSchemaReady()) {
            return 0;
        }
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM student_credit_requests WHERE status = 'PendingManagerReview'"
        )->fetchColumn();
    }

    /**
     * Search students who currently hold positive available Student Credit.
     *
     * @return list<array<string,mixed>>
     */
    public function searchStudentsWithCredit(string $query = '', int $limit = 25): array
    {
        if (!$this->tableExists('student_credit_ledger')) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $q = trim($query);
        $where = '';
        $params = [];
        if ($q !== '') {
            $where = 'WHERE s.student_number LIKE ? OR s.full_name LIKE ?';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
        }

        $sql = "
            SELECT s.student_id, s.student_number, s.full_name, s.course, s.year_level
            FROM students s
            JOIN (
                SELECT DISTINCT student_id FROM student_credit_ledger
            ) c ON c.student_id = s.student_id
            {$where}
            ORDER BY s.full_name ASC
            LIMIT {$limit}
        ";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $results = [];
        foreach ($rows as $row) {
            $sid = (int) $row['student_id'];
            $bal = $this->creditLedger->studentCreditBalance($sid);
            if ($bal['available_credit_centavos'] <= 0) {
                continue;
            }
            $reserved = $this->reservedCreditCentavos($sid);
            $reservable = max(0, $bal['available_credit_centavos'] - $reserved);
            $results[] = [
                'student_id' => $sid,
                'student_number' => (string) $row['student_number'],
                'full_name' => (string) $row['full_name'],
                'course' => (string) ($row['course'] ?? ''),
                'year_level' => (string) ($row['year_level'] ?? ''),
                'available_credit_centavos' => $bal['available_credit_centavos'],
                'available_credit' => PaymentMoney::fromCentavos($bal['available_credit_centavos'], self::MAX_CENTAVOS)->toDecimalString(),
                'reserved_credit_centavos' => $reserved,
                'reserved_credit' => PaymentMoney::fromCentavos($reserved, self::MAX_CENTAVOS)->toDecimalString(),
                'reservable_credit_centavos' => $reservable,
                'reservable_credit' => PaymentMoney::fromCentavos($reservable, self::MAX_CENTAVOS)->toDecimalString(),
            ];
        }
        return $results;
    }

    /**
     * Full Student Credit summary + unpaid billing items eligible for CREDIT_APPLICATION.
     */
    public function getStudentCreditSummary(int $studentId): array
    {
        if ($studentId <= 0) {
            throw new StudentCreditException('CREDIT_STUDENT_INVALID', 'Valid student_id is required.');
        }
        $sStmt = $this->pdo->prepare('SELECT student_id, student_number, full_name, course, year_level FROM students WHERE student_id = ? LIMIT 1');
        $sStmt->execute([$studentId]);
        $student = $sStmt->fetch(PDO::FETCH_ASSOC);
        if (!$student) {
            throw new StudentCreditException('CREDIT_STUDENT_NOT_FOUND', 'Student record not found.', 404);
        }

        $bal = $this->creditLedger->studentCreditBalance($studentId);
        $reserved = $this->reservedCreditCentavos($studentId);
        $reservable = max(0, $bal['available_credit_centavos'] - $reserved);

        // Load all billings for this student and extract unpaid items using canonical StudentBalanceReadModelService
        $bStmt = $this->pdo->prepare('SELECT billing_id FROM billing WHERE student_id = ? ORDER BY billing_id DESC');
        $bStmt->execute([$studentId]);
        $unpaidItems = [];
        foreach ($bStmt->fetchAll(PDO::FETCH_COLUMN) as $bid) {
            $pos = $this->balanceService->billingSummary((int) $bid);
            if ($pos === null) {
                continue;
            }
            foreach (($pos['items'] ?? []) as $item) {
                $outCentavos = (int) ($item['outstanding_centavos'] ?? 0);
                if ($outCentavos <= 0) {
                    continue;
                }
                $unpaidItems[] = [
                    'billing_id' => (int) $bid,
                    'billing_item_id' => (int) $item['billing_item_id'],
                    'academic_year' => (string) ($pos['academic_year'] ?? ''),
                    'semester' => (string) ($pos['semester'] ?? ''),
                    'fee_name' => (string) ($item['fee_name'] ?? 'Fee Item'),
                    'effective_amount' => (string) ($item['effective_amount'] ?? '0.00'),
                    'outstanding_centavos' => $outCentavos,
                    'outstanding' => PaymentMoney::fromCentavos($outCentavos, self::MAX_CENTAVOS)->toDecimalString(),
                ];
            }
        }

        return [
            'student_id' => $studentId,
            'student_number' => (string) $student['student_number'],
            'full_name' => (string) $student['full_name'],
            'course' => (string) ($student['course'] ?? ''),
            'year_level' => (string) ($student['year_level'] ?? ''),
            'available_credit_centavos' => $bal['available_credit_centavos'],
            'available_credit' => PaymentMoney::fromCentavos($bal['available_credit_centavos'], self::MAX_CENTAVOS)->toDecimalString(),
            'reserved_credit_centavos' => $reserved,
            'reserved_credit' => PaymentMoney::fromCentavos($reserved, self::MAX_CENTAVOS)->toDecimalString(),
            'reservable_credit_centavos' => $reservable,
            'reservable_credit' => PaymentMoney::fromCentavos($reservable, self::MAX_CENTAVOS)->toDecimalString(),
            'unpaid_items' => $unpaidItems,
        ];
    }

    /**
     * Officer submits a Maker-Checker request to apply Student Credit to a specific unpaid billing item.
     */
    public function submitApplicationRequest(
        int $studentId,
        int $billingId,
        int $billingItemId,
        string $amountDecimal,
        string $referenceNumber,
        string $reason,
        int $officerUserId,
        string $idempotencyKey
    ): array {
        $this->requireSchemaReady();
        $amountCentavos = $this->parsePositiveAmount($amountDecimal);
        [$ref, $cleanReason, $cleanIdem] = $this->validateSubmissionFields($studentId, $referenceNumber, $reason, $officerUserId, $idempotencyKey);
        if ($billingId <= 0 || $billingItemId <= 0) {
            throw new StudentCreditException('CREDIT_TARGET_REQUIRED', 'A valid target billing and fee item are required for credit application.');
        }

        $manageTx = !$this->pdo->inTransaction();
        if ($manageTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $existing = $this->findByIdempotencyKey($cleanIdem);
            if ($existing !== null) {
                if ($manageTx) {
                    $this->pdo->commit();
                }
                $existing['replayed'] = true;
                return $existing;
            }

            $this->lockStudentRow($studentId);
            $this->assertReservableCredit($studentId, $amountCentavos);
            $this->assertItemOutstanding($studentId, $billingId, $billingItemId, $amountCentavos);

            $money = PaymentMoney::fromCentavos($amountCentavos, self::MAX_CENTAVOS);
            $ins = $this->pdo->prepare(
                "INSERT INTO student_credit_requests (
                    idempotency_key, request_type, student_id, amount,
                    target_billing_id, target_billing_item_id,
                    reference_number, reason, requested_by, requested_role, status
                ) VALUES (?, 'CREDIT_APPLICATION', ?, ?, ?, ?, ?, ?, ?, 'accounting_officer', 'PendingManagerReview')"
            );
            $ins->execute([
                $cleanIdem,
                $studentId,
                $money->toDecimalString(),
                $billingId,
                $billingItemId,
                $ref,
                $cleanReason,
                $officerUserId,
            ]);
            $reqId = (int) $this->pdo->lastInsertId();
            $detail = $this->findById($reqId);
            if ($manageTx) {
                $this->pdo->commit();
            }
            $detail['replayed'] = false;
            return $detail;
        } catch (Throwable $e) {
            if ($manageTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e instanceof StudentCreditException) {
                throw $e;
            }
            throw new StudentCreditException('CREDIT_REQUEST_FAILED', 'Student credit application request could not be submitted.', 500, $e);
        }
    }

    /**
     * Cashier submits a Maker-Checker request to refund Student Credit in cash.
     */
    public function submitRefundRequest(
        int $studentId,
        string $amountDecimal,
        string $referenceNumber,
        string $reason,
        int $cashierUserId,
        string $idempotencyKey
    ): array {
        $this->requireSchemaReady();
        $amountCentavos = $this->parsePositiveAmount($amountDecimal);
        [$ref, $cleanReason, $cleanIdem] = $this->validateSubmissionFields($studentId, $referenceNumber, $reason, $cashierUserId, $idempotencyKey);

        $manageTx = !$this->pdo->inTransaction();
        if ($manageTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $existing = $this->findByIdempotencyKey($cleanIdem);
            if ($existing !== null) {
                if ($manageTx) {
                    $this->pdo->commit();
                }
                $existing['replayed'] = true;
                return $existing;
            }

            $this->lockStudentRow($studentId);
            $this->assertReservableCredit($studentId, $amountCentavos);

            $money = PaymentMoney::fromCentavos($amountCentavos, self::MAX_CENTAVOS);
            $ins = $this->pdo->prepare(
                "INSERT INTO student_credit_requests (
                    idempotency_key, request_type, student_id, amount,
                    target_billing_id, target_billing_item_id,
                    reference_number, reason, requested_by, requested_role, status
                ) VALUES (?, 'CREDIT_REFUND', ?, ?, NULL, NULL, ?, ?, ?, 'cashier', 'PendingManagerReview')"
            );
            $ins->execute([
                $cleanIdem,
                $studentId,
                $money->toDecimalString(),
                $ref,
                $cleanReason,
                $cashierUserId,
            ]);
            $reqId = (int) $this->pdo->lastInsertId();
            $detail = $this->findById($reqId);
            if ($manageTx) {
                $this->pdo->commit();
            }
            $detail['replayed'] = false;
            return $detail;
        } catch (Throwable $e) {
            if ($manageTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e instanceof StudentCreditException) {
                throw $e;
            }
            throw new StudentCreditException('CREDIT_REFUND_REQUEST_FAILED', 'Student credit refund request could not be submitted.', 500, $e);
        }
    }

    /**
     * Accounting Manager approves or rejects a pending Student Credit request.
     * - CREDIT_APPLICATION + Approve -> atomically posts CREDIT_APPLICATION ledger entry and marks Executed.
     * - CREDIT_REFUND + Approve -> marks Approved (awaiting Cashier physical payout execution).
     * - Reject -> marks Rejected and releases credit reservation.
     */
    public function decideRequest(int $requestId, string $decision, string $remarks, int $managerUserId): array
    {
        $this->requireSchemaReady();
        if ($requestId <= 0 || $managerUserId <= 0) {
            throw new StudentCreditException('CREDIT_DECISION_INVALID', 'Valid request ID and manager ID are required.');
        }
        $cleanDecision = trim($decision);
        if (!in_array($cleanDecision, ['Approve', 'Reject'], true)) {
            throw new StudentCreditException('CREDIT_DECISION_INVALID', 'Decision must be Approve or Reject.');
        }
        $cleanRemarks = trim($remarks);
        if ($cleanRemarks === '' || mb_strlen($cleanRemarks) > 500) {
            throw new StudentCreditException('CREDIT_REMARKS_REQUIRED', 'Mandatory decision remarks are required (max 500 chars).');
        }

        $manageTx = !$this->pdo->inTransaction();
        if ($manageTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $reqStmt = $this->pdo->prepare('SELECT * FROM student_credit_requests WHERE request_id = ? FOR UPDATE');
            $reqStmt->execute([$requestId]);
            $req = $reqStmt->fetch(PDO::FETCH_ASSOC);
            if (!$req) {
                throw new StudentCreditException('CREDIT_REQUEST_NOT_FOUND', 'Student credit request not found.', 404);
            }
            if ((string) $req['status'] !== 'PendingManagerReview') {
                throw new StudentCreditException('CREDIT_REQUEST_NOT_PENDING', 'This request has already been decided.', 409);
            }
            $requesterId = (int) $req['requested_by'];
            if ($requesterId === $managerUserId) {
                throw new StudentCreditException('CREDIT_MAKER_CANNOT_APPROVE', 'Maker-Checker violation: requester cannot approve or reject their own credit request.', 403);
            }

            $studentId = (int) $req['student_id'];
            $this->lockStudentRow($studentId);
            $amountCentavos = PaymentMoney::fromDecimalString((string) $req['amount'], self::MAX_CENTAVOS)->toCentavos();

            if ($cleanDecision === 'Reject') {
                $this->pdo->prepare(
                    "UPDATE student_credit_requests
                     SET status = 'Rejected', reviewed_by = ?, decision_remarks = ?, reviewed_at = CURRENT_TIMESTAMP
                     WHERE request_id = ? AND status = 'PendingManagerReview'"
                )->execute([$managerUserId, $cleanRemarks, $requestId]);
            } elseif ((string) $req['request_type'] === 'CREDIT_APPLICATION') {
                $billingId = (int) $req['target_billing_id'];
                $billingItemId = (int) $req['target_billing_item_id'];
                // Canonical global lock order: students -> billing -> billing_items (prevents payment+credit race & deadlocks)
                $this->lockBillingAndItems($studentId, $billingId);
                $this->assertItemOutstanding($studentId, $billingId, $billingItemId, $amountCentavos);

                $entry = $this->creditLedger->recordAuthorizedApplication(
                    $studentId,
                    $amountCentavos,
                    $billingId,
                    $billingItemId,
                    (string) $req['reference_number'],
                    (string) $req['reason'],
                    $requesterId,
                    $managerUserId,
                    'credit-req-app:' . $requestId
                );

                $this->pdo->prepare(
                    "UPDATE student_credit_requests
                     SET status = 'Executed',
                         reviewed_by = ?,
                         decision_remarks = ?,
                         reviewed_at = CURRENT_TIMESTAMP,
                         executed_by = ?,
                         execution_reference = ?,
                         executed_at = CURRENT_TIMESTAMP,
                         credit_entry_id = ?
                     WHERE request_id = ? AND status = 'PendingManagerReview'"
                )->execute([
                    $managerUserId,
                    $cleanRemarks,
                    $managerUserId,
                    (string) $req['reference_number'],
                    (int) $entry['credit_entry_id'],
                    $requestId,
                ]);
            } else {
                // CREDIT_REFUND: verify available credit still covers this refund before marking Approved
                $bal = $this->creditLedger->studentCreditBalance($studentId, null, true);
                if ($amountCentavos > $bal['available_credit_centavos']) {
                    throw new StudentCreditException('INSUFFICIENT_STUDENT_CREDIT', 'Available Student Credit is no longer sufficient to approve this refund.', 409);
                }
                $this->pdo->prepare(
                    "UPDATE student_credit_requests
                     SET status = 'Approved', reviewed_by = ?, decision_remarks = ?, reviewed_at = CURRENT_TIMESTAMP
                     WHERE request_id = ? AND status = 'PendingManagerReview'"
                )->execute([$managerUserId, $cleanRemarks, $requestId]);
            }

            $detail = $this->findById($requestId);
            if ($manageTx) {
                $this->pdo->commit();
            }
            return $detail;
        } catch (Throwable $e) {
            if ($manageTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e instanceof StudentCreditException) {
                throw $e;
            }
            throw new StudentCreditException('CREDIT_DECISION_FAILED', 'Student credit decision could not be recorded.', 500, $e);
        }
    }

    /**
     * Cashier executes a Manager-approved CREDIT_REFUND payout and posts immutable CREDIT_REFUND ledger entry.
     */
    public function executeApprovedRefund(int $requestId, string $executionReference, int $cashierUserId): array
    {
        $this->requireSchemaReady();
        if ($requestId <= 0 || $cashierUserId <= 0) {
            throw new StudentCreditException('CREDIT_EXECUTION_INVALID', 'Valid request ID and cashier ID are required.');
        }
        $cleanRef = trim($executionReference);
        if ($cleanRef === '' || mb_strlen($cleanRef) > 120) {
            throw new StudentCreditException('CREDIT_REFERENCE_REQUIRED', 'A cash disbursement / refund slip reference is required.');
        }

        $manageTx = !$this->pdo->inTransaction();
        if ($manageTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $reqStmt = $this->pdo->prepare('SELECT * FROM student_credit_requests WHERE request_id = ? FOR UPDATE');
            $reqStmt->execute([$requestId]);
            $req = $reqStmt->fetch(PDO::FETCH_ASSOC);
            if (!$req) {
                throw new StudentCreditException('CREDIT_REQUEST_NOT_FOUND', 'Student credit refund request not found.', 404);
            }
            if ((string) $req['request_type'] !== 'CREDIT_REFUND') {
                throw new StudentCreditException('CREDIT_EXECUTION_INVALID', 'Only approved CREDIT_REFUND requests can be executed by Cashier.', 422);
            }
            if ((string) $req['status'] !== 'Approved') {
                throw new StudentCreditException('CREDIT_REFUND_NOT_APPROVED', 'This refund request is not in Approved state.', 409);
            }
            $approverId = (int) ($req['reviewed_by'] ?? 0);
            if ($approverId <= 0 || $approverId === $cashierUserId) {
                throw new StudentCreditException('CREDIT_MAKER_CANNOT_APPROVE', 'Maker-Checker violation: approving Manager cannot execute their own approved refund.', 403);
            }

            $studentId = (int) $req['student_id'];
            $this->lockStudentRow($studentId);
            $amountCentavos = PaymentMoney::fromDecimalString((string) $req['amount'], self::MAX_CENTAVOS)->toCentavos();

            $entry = $this->creditLedger->recordExecutedRefund(
                $studentId,
                $amountCentavos,
                $cleanRef,
                (string) $req['reason'],
                $cashierUserId,
                $approverId,
                'credit-req-ref:' . $requestId
            );

            $this->pdo->prepare(
                "UPDATE student_credit_requests
                 SET status = 'Executed',
                     executed_by = ?,
                     execution_reference = ?,
                     executed_at = CURRENT_TIMESTAMP,
                     credit_entry_id = ?
                 WHERE request_id = ? AND status = 'Approved'"
            )->execute([
                $cashierUserId,
                $cleanRef,
                (int) $entry['credit_entry_id'],
                $requestId,
            ]);

            $detail = $this->findById($requestId);
            if ($manageTx) {
                $this->pdo->commit();
            }
            return $detail;
        } catch (Throwable $e) {
            if ($manageTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($e instanceof StudentCreditException) {
                throw $e;
            }
            throw new StudentCreditException('CREDIT_REFUND_EXECUTE_FAILED', 'Approved student credit refund could not be executed.', 500, $e);
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listRequests(?string $status = null, ?string $type = null, ?int $requestedBy = null, int $limit = 50): array
    {
        if (!$this->isSchemaReady()) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $where = ['1=1'];
        $params = [];
        if ($status !== null && in_array($status, ['PendingManagerReview', 'Approved', 'Rejected', 'Executed'], true)) {
            $where[] = 'r.status = ?';
            $params[] = $status;
        }
        if ($type !== null && in_array($type, ['CREDIT_APPLICATION', 'CREDIT_REFUND'], true)) {
            $where[] = 'r.request_type = ?';
            $params[] = $type;
        }
        if ($requestedBy !== null && $requestedBy > 0) {
            $where[] = 'r.requested_by = ?';
            $params[] = $requestedBy;
        }

        $sql = 'SELECT r.*, s.student_number, s.full_name, s.course,
                       b.academic_year, b.semester, bi.fee_name AS target_fee_name
                FROM student_credit_requests r
                JOIN students s ON s.student_id = r.student_id
                LEFT JOIN billing b ON b.billing_id = r.target_billing_id
                LEFT JOIN billing_items bi ON bi.billing_item_id = r.target_billing_item_id
                WHERE ' . implode(' AND ', $where) . "
                ORDER BY r.created_at DESC, r.request_id DESC
                LIMIT {$limit}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return array_map([$this, 'normalizeRow'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listRecentDecisions(int $limit = 20): array
    {
        if (!$this->isSchemaReady()) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $sql = "SELECT r.*, s.student_number, s.full_name, s.course,
                       b.academic_year, b.semester, bi.fee_name AS target_fee_name
                FROM student_credit_requests r
                JOIN students s ON s.student_id = r.student_id
                LEFT JOIN billing b ON b.billing_id = r.target_billing_id
                LEFT JOIN billing_items bi ON bi.billing_item_id = r.target_billing_item_id
                WHERE r.status IN ('Approved','Rejected','Executed') AND r.reviewed_at IS NOT NULL
                ORDER BY r.reviewed_at DESC, r.request_id DESC
                LIMIT {$limit}";
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        return array_map([$this, 'normalizeRow'], $rows);
    }

    private function reservedCreditCentavos(int $studentId): int
    {
        if (!$this->tableExists('student_credit_requests')) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            "SELECT amount FROM student_credit_requests
             WHERE student_id = ? AND status IN ('PendingManagerReview', 'Approved')"
        );
        $stmt->execute([$studentId]);
        $sum = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $raw) {
            $sum += PaymentMoney::fromDecimalString((string) $raw, self::MAX_CENTAVOS)->toCentavos();
        }
        return $sum;
    }

    private function assertReservableCredit(int $studentId, int $requestedCentavos): void
    {
        $bal = $this->creditLedger->studentCreditBalance($studentId, null, true);
        $reserved = $this->reservedCreditCentavos($studentId);
        $reservable = max(0, $bal['available_credit_centavos'] - $reserved);
        if ($requestedCentavos > $reservable) {
            throw new StudentCreditException(
                'INSUFFICIENT_RESERVABLE_CREDIT',
                'Requested amount exceeds available unreserved Student Credit (PHP ' . PaymentMoney::fromCentavos($reservable, self::MAX_CENTAVOS)->toDecimalString() . ').',
                409
            );
        }
    }

    private function assertItemOutstanding(int $studentId, int $billingId, int $billingItemId, int $amountCentavos): void
    {
        $pos = $this->balanceService->billingSummary($billingId);
        if ($pos === null || (int) ($pos['student_id'] ?? 0) !== $studentId) {
            throw new StudentCreditException('CREDIT_TARGET_MISMATCH', 'Target billing does not belong to the selected student.', 422);
        }
        $matched = null;
        foreach (($pos['items'] ?? []) as $item) {
            if ((int) $item['billing_item_id'] === $billingItemId) {
                $matched = $item;
                break;
            }
        }
        if ($matched === null) {
            throw new StudentCreditException('CREDIT_TARGET_NOT_FOUND', 'Target billing item was not found on the selected billing.', 404);
        }
        $itemOut = (int) ($matched['outstanding_centavos'] ?? 0);
        $billingOut = (int) ($pos['outstanding_balance_centavos'] ?? 0);
        $out = min($itemOut, $billingOut);
        if ($out <= 0 || $amountCentavos > $out) {
            throw new StudentCreditException(
                'CREDIT_EXCEEDS_ITEM_BALANCE',
                'Credit application amount exceeds the target fee item outstanding balance (PHP ' . PaymentMoney::fromCentavos(max(0, $out), self::MAX_CENTAVOS)->toDecimalString() . ').',
                409
            );
        }
    }

    private function lockBillingAndItems(int $studentId, int $billingId): void
    {
        if ($billingId <= 0) {
            throw new StudentCreditException('CREDIT_TARGET_MISMATCH', 'Target billing does not belong to the selected student.', 422);
        }
        $lock = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $bStmt = $this->pdo->prepare('SELECT billing_id, student_id FROM billing WHERE billing_id = ?' . $lock);
        $bStmt->execute([$billingId]);
        $bRow = $bStmt->fetch(PDO::FETCH_ASSOC);
        if (!$bRow || (int) $bRow['student_id'] !== $studentId) {
            throw new StudentCreditException('CREDIT_TARGET_MISMATCH', 'Target billing does not belong to the selected student.', 422);
        }
        $iStmt = $this->pdo->prepare('SELECT billing_item_id FROM billing_items WHERE billing_id = ? ORDER BY billing_item_id ASC' . $lock);
        $iStmt->execute([$billingId]);
        $iStmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function lockStudentRow(int $studentId): void
    {
        $q = $this->pdo->prepare('SELECT student_id FROM students WHERE student_id = ? FOR UPDATE');
        $q->execute([$studentId]);
        if (!$q->fetchColumn()) {
            throw new StudentCreditException('CREDIT_STUDENT_NOT_FOUND', 'Student record not found.', 404);
        }
    }

    private function parsePositiveAmount(string $amountDecimal): int
    {
        try {
            $money = PaymentMoney::fromDecimalString(trim($amountDecimal), self::MAX_CENTAVOS);
        } catch (Throwable $e) {
            throw new StudentCreditException('CREDIT_AMOUNT_INVALID', 'Amount must be a valid positive decimal (e.g., 500.00).');
        }
        if ($money->isZero()) {
            throw new StudentCreditException('CREDIT_AMOUNT_INVALID', 'Amount must be greater than 0.00.');
        }
        return $money->toCentavos();
    }

    /** @return array{0:string,1:string,2:string} */
    private function validateSubmissionFields(int $studentId, string $referenceNumber, string $reason, int $actorId, string $idempotencyKey): array
    {
        if ($studentId <= 0 || $actorId <= 0) {
            throw new StudentCreditException('CREDIT_ACTOR_INVALID', 'Valid student and staff user IDs are required.');
        }
        $ref = trim($referenceNumber);
        $cleanReason = trim($reason);
        $cleanIdem = trim($idempotencyKey);
        if ($ref === '' || mb_strlen($ref) > 120) {
            throw new StudentCreditException('CREDIT_REFERENCE_REQUIRED', 'A reference number (e.g., form or voucher #) is required.');
        }
        if ($cleanReason === '' || mb_strlen($cleanReason) > 500) {
            throw new StudentCreditException('CREDIT_REASON_REQUIRED', 'A mandatory reason is required.');
        }
        if ($cleanIdem === '' || mb_strlen($cleanIdem) > 128) {
            throw new StudentCreditException('CREDIT_IDEMPOTENCY_REQUIRED', 'A valid idempotency key is required.');
        }
        return [$ref, $cleanReason, $cleanIdem];
    }

    private function findByIdempotencyKey(string $key): ?array
    {
        $stmt = $this->pdo->prepare('SELECT request_id FROM student_credit_requests WHERE idempotency_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $id = $stmt->fetchColumn();
        return $id ? $this->findById((int) $id) : null;
    }

    private function findById(int $requestId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.*, s.student_number, s.full_name, s.course,
                    b.academic_year, b.semester, bi.fee_name AS target_fee_name
             FROM student_credit_requests r
             JOIN students s ON s.student_id = r.student_id
             LEFT JOIN billing b ON b.billing_id = r.target_billing_id
             LEFT JOIN billing_items bi ON bi.billing_item_id = r.target_billing_item_id
             WHERE r.request_id = ? LIMIT 1'
        );
        $stmt->execute([$requestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new StudentCreditException('CREDIT_REQUEST_NOT_FOUND', 'Student credit request not found.', 404);
        }
        return $this->normalizeRow($row);
    }

    private function normalizeRow(array $row): array
    {
        $cents = PaymentMoney::fromDecimalString((string) $row['amount'], self::MAX_CENTAVOS)->toCentavos();
        $row['request_id'] = (int) $row['request_id'];
        $row['student_id'] = (int) $row['student_id'];
        $row['target_billing_id'] = $row['target_billing_id'] === null ? null : (int) $row['target_billing_id'];
        $row['target_billing_item_id'] = $row['target_billing_item_id'] === null ? null : (int) $row['target_billing_item_id'];
        $row['requested_by'] = (int) $row['requested_by'];
        $row['reviewed_by'] = $row['reviewed_by'] === null ? null : (int) $row['reviewed_by'];
        $row['executed_by'] = $row['executed_by'] === null ? null : (int) $row['executed_by'];
        $row['credit_entry_id'] = $row['credit_entry_id'] === null ? null : (int) $row['credit_entry_id'];
        $row['amount_centavos'] = $cents;
        $row['amount'] = PaymentMoney::fromCentavos($cents, self::MAX_CENTAVOS)->toDecimalString();
        return $row;
    }

    private function requireSchemaReady(): void
    {
        if (!$this->isSchemaReady()) {
            throw new StudentCreditException(
                'CREDIT_SCHEMA_NOT_READY',
                'Student credit request table is not installed yet. Import stage_c_student_credit_requests_additive.sql first.',
                503
            );
        }
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    }
}
