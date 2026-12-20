<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentMoney.php';
require_once __DIR__ . '/../../../modules/payment/includes/StudentBalanceReadModelService.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentConcernWorkflowService.php';
require_once __DIR__ . '/../../../modules/payment/includes/ledger/InProcessPaymentLedger.php';

/**
 * External REST API Controller — Student Portal (`/api/v1/me/*`, scope: `student:self`).
 * Resolves student identity strictly from HMAC-signed `X-Student-Ref` (never path IDs).
 * Routes all `payments` mutations strictly through `InProcessPaymentLedger` (V-01 closed).
 */
final class StudentPortalRestController
{
    private const MAX_CENTAVOS = 999999999999;

    public function __construct(private readonly PDO $pdo) {}

    public function getBilling(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $asOf = isset($request->query['as_of']) ? trim((string) $request->query['as_of']) : null;
        $summary = (new StudentBalanceReadModelService($this->pdo))
            ->studentAccountSummary($student['student_id'], $asOf !== '' ? $asOf : null);

        return self::ok($caller, [
            'student_number' => $student['student_number'],
            'full_name' => $student['full_name'],
            'account_summary' => $summary,
        ]);
    }

    public function getTermSoa(VerifiedServiceCaller $caller, int $termId, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $stmt = $this->pdo->prepare(
            'SELECT billing_id FROM billing WHERE student_id = ? AND academic_term_id = ? ORDER BY billing_id DESC LIMIT 1'
        );
        $stmt->execute([$student['student_id'], $termId]);
        $billingId = (int) $stmt->fetchColumn();
        if ($billingId <= 0) {
            throw new GatewayRouteException('BILLING_NOT_FOUND', 'No billing assessment found for this student and academic term.', 404);
        }
        $asOf = isset($request->query['as_of']) ? trim((string) $request->query['as_of']) : null;
        $soa = (new StudentBalanceReadModelService($this->pdo))
            ->billingSummary($billingId, $asOf !== '' ? $asOf : null);

        return self::ok($caller, [
            'student_number' => $student['student_number'],
            'academic_term_id' => $termId,
            'soa' => $soa,
        ]);
    }

    public function getPayments(VerifiedServiceCaller $caller): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $stmt = $this->pdo->prepare(
            "SELECT payment_id, billing_id, transaction_type, payment_method, payment_channel,
                    amount, processing_fee, checkout_total, reference_number, receipt_number,
                    payment_status, payment_date, verified_at, created_at
             FROM payments
             WHERE student_id = ?
             ORDER BY payment_id DESC
             LIMIT 100"
        );
        $stmt->execute([$student['student_id']]);
        return self::ok($caller, [
            'student_number' => $student['student_number'],
            'payments' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }

    public function createPaymentIntent(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $body = $request->jsonBody();
        $billingId = (int) ($body['billing_id'] ?? 0);
        $amountRaw = trim((string) ($body['amount'] ?? ''));
        $channel = trim((string) ($body['payment_channel'] ?? 'QRPh'));
        $context = strtoupper(trim((string) ($body['allocation_context'] ?? 'ENROLLMENT_PRIORITY')));

        if ($billingId <= 0) {
            throw new GatewayRouteException('INVALID_BILLING_ID', 'A valid billing_id is required.');
        }
        if (!in_array($channel, ['QRPh', 'GCash', 'Maya', 'Visa', 'Mastercard', 'PayMongo'], true)) {
            throw new GatewayRouteException('UNSUPPORTED_CHANNEL', 'Unsupported online payment channel.');
        }
        if (!in_array($context, ['ENROLLMENT_PRIORITY', 'SPECIFIC_ITEM'], true)) {
            throw new GatewayRouteException('INVALID_ALLOCATION_CONTEXT', 'Allocation context must be ENROLLMENT_PRIORITY or SPECIFIC_ITEM.');
        }
        try {
            $money = PaymentMoney::fromDecimalString($amountRaw, self::MAX_CENTAVOS);
        } catch (Throwable) {
            throw new GatewayRouteException('INVALID_AMOUNT', 'Enter a positive DECIMAL amount with up to two decimal places.');
        }
        if ($money->toCentavos() <= 0) {
            throw new GatewayRouteException('INVALID_AMOUNT', 'Amount must be greater than zero.');
        }

        $ref = 'INT-' . substr(hash('sha256', $caller->client . '|' . $student['student_number'] . '|' . $caller->idempotencyKey), 0, 24);

        $existingStmt = $this->pdo->prepare(
            'SELECT payment_id, billing_id, amount, payment_channel, payment_status, reference_number, expires_at
             FROM payments WHERE reference_number = ? LIMIT 1'
        );
        $existingStmt->execute([$ref]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            return self::ok($caller, [
                'idempotent_replay' => true,
                'intent' => $existing,
            ], 200);
        }

        $bStmt = $this->pdo->prepare('SELECT billing_id, remaining_balance FROM billing WHERE billing_id = ? AND student_id = ? LIMIT 1');
        $bStmt->execute([$billingId, $student['student_id']]);
        $billing = $bStmt->fetch(PDO::FETCH_ASSOC);
        if (!$billing) {
            throw new GatewayRouteException('BILLING_NOT_FOUND', 'Selected billing does not belong to the verified student.', 404);
        }
        $remaining = PaymentMoney::fromDecimalString((string) $billing['remaining_balance'], self::MAX_CENTAVOS);
        if ($money->toCentavos() > $remaining->toCentavos()) {
            throw new GatewayRouteException('AMOUNT_EXCEEDS_BALANCE', 'Payment intent amount exceeds remaining billing balance.');
        }

        $expiresAt = (new DateTimeImmutable('+30 minutes', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');

        $this->pdo->beginTransaction();
        try {
            $paymentId = (new InProcessPaymentLedger($this->pdo))->createPendingGatewayAttempt(
                new CreatePendingGatewayAttemptCommand(
                    studentId: $student['student_id'],
                    billingId: $billingId,
                    categoryId: null,
                    allocationContext: $context,
                    billingItemId: null,
                    amount: $money->toDecimalString(),
                    processingFee: '0.00',
                    checkoutTotal: $money->toDecimalString(),
                    paymentChannel: $channel,
                    referenceNumber: $ref,
                    environment: 'test',
                    qrExpiryMinutes: 30
                )
            );
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return self::ok($caller, [
            'idempotent_replay' => false,
            'intent' => [
                'payment_id' => $paymentId,
                'billing_id' => $billingId,
                'amount' => $money->toDecimalString(),
                'payment_channel' => $channel,
                'payment_status' => 'Pending',
                'reference_number' => $ref,
                'expires_at' => $expiresAt,
            ],
        ], 201);
    }

    public function cancelPaymentIntent(VerifiedServiceCaller $caller, string $reference): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $stmt = $this->pdo->prepare(
            'SELECT payment_id, payment_status FROM payments WHERE reference_number = ? AND student_id = ? LIMIT 1'
        );
        $stmt->execute([$reference, $student['student_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new GatewayRouteException('PAYMENT_INTENT_NOT_FOUND', 'Payment intent not found for this student.', 404);
        }

        $this->pdo->beginTransaction();
        try {
            $changed = (new InProcessPaymentLedger($this->pdo))->changePendingStatus(
                new PendingStatusChangeCommand(
                    change: PendingStatusChangeCommand::MARK_CANCELLED,
                    paymentId: (int) $row['payment_id']
                )
            );
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return self::ok($caller, [
            'reference_number' => $reference,
            'payment_id' => (int) $row['payment_id'],
            'payment_status' => 'Cancelled',
            'changed' => $changed > 0,
        ]);
    }

    public function resumePaymentIntent(VerifiedServiceCaller $caller, string $reference): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $stmt = $this->pdo->prepare(
            'SELECT payment_id, billing_id, amount, payment_channel, payment_status, reference_number, checkout_session_id, expires_at
             FROM payments
             WHERE reference_number = ? AND student_id = ?
             LIMIT 1'
        );
        $stmt->execute([$reference, $student['student_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new GatewayRouteException('PAYMENT_INTENT_NOT_FOUND', 'Payment intent not found for this student.', 404);
        }
        if ((string) $row['payment_status'] !== 'Pending') {
            throw new GatewayRouteException('PAYMENT_INTENT_NOT_RESUMABLE', 'Only Pending payment intents can be resumed (status: ' . $row['payment_status'] . ').', 409);
        }
        return self::ok($caller, ['resumable' => true, 'intent' => $row]);
    }

    public function listConcerns(VerifiedServiceCaller $caller): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        if ($this->tableExists('payment_concern_workflows')) {
            $stmt = $this->pdo->prepare(
                "SELECT pcw.concern_id, pcw.concern_category, pcw.hellomoney_reference, pcw.claimed_amount,
                        pcw.claimed_payment_date, pcw.workflow_status, pcw.is_duplicate_flagged,
                        pcw.resolution_summary, pcw.rejection_reason, pc.ocr_status, pc.submitted_at
                 FROM payment_concern_workflows pcw
                 INNER JOIN payment_concerns pc ON pc.concern_id = pcw.concern_id
                 WHERE pc.student_id = ?
                 ORDER BY pcw.concern_id DESC
                 LIMIT 50"
            );
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT concern_id, verification_status, ocr_status, remarks, submitted_at
                 FROM payment_concerns WHERE student_id = ? ORDER BY concern_id DESC LIMIT 50'
            );
        }
        $stmt->execute([$student['student_id']]);
        return self::ok($caller, [
            'student_number' => $student['student_number'],
            'concerns' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }

    public function submitConcern(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $res = (new PaymentConcernWorkflowService($this->pdo))->submitConcern(
            $student['student_id'],
            $student['student_number'],
            $request->jsonBody()
        );
        return self::ok($caller, $res, 201);
    }

    /** @param array<string,mixed> $data */
    private static function ok(VerifiedServiceCaller $caller, array $data, int $status = 200): GatewayHttpResponse
    {
        return new GatewayHttpResponse(
            $status,
            ['ok' => true, 'correlation_id' => $caller->correlationId, 'data' => $data],
            ['X-Correlation-Id' => $caller->correlationId]
        );
    }

    private function tableExists(string $table): bool
    {
        try {
            $stmt = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
            $stmt->execute([$table]);
            return (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return false;
        }
    }
}
