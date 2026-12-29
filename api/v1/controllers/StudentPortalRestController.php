<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentMoney.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentReportingScope.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentChannelService.php';
require_once __DIR__ . '/../../../modules/payment/includes/ConvenienceFeeService.php';
require_once __DIR__ . '/../../../modules/payment/includes/ServiceSettingsRepository.php';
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

    /** @var array<string,array{label:string,percentage_rate:string,fixed_fee:string}> */
    private const CHANNEL_METADATA = [
        'qrph'  => ['label' => 'QR Ph',        'percentage_rate' => '1.34%',  'fixed_fee' => '0.00'],
        'gcash' => ['label' => 'GCash',        'percentage_rate' => '2.23%',  'fixed_fee' => '0.00'],
        'maya'  => ['label' => 'Maya',         'percentage_rate' => '1.79%',  'fixed_fee' => '0.00'],
        'card'  => ['label' => 'Card / Debit', 'percentage_rate' => '3.125%', 'fixed_fee' => '13.39'],
    ];

    /** @var array<string,bool> */
    private array $tableExistsCache = [];
    /** @var array<string,bool> */
    private array $columnExistsCache = [];

    public function __construct(private readonly PDO $pdo) {}

    public function getPaymentSummary(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $asOf = isset($request->query['as_of']) ? trim((string) $request->query['as_of']) : null;
        $summary = (new StudentBalanceReadModelService($this->pdo))
            ->studentAccountSummary($student['student_id'], $asOf !== '' ? $asOf : null);

        $termStatuses = $this->loadTermStatuses($summary['terms']);
        $hasFeeGroupCol = $this->columnExists('billing_items', 'fee_group_version_id');

        foreach ($summary['terms'] as &$term) {
            $termId = $term['academic_term_id'];
            $term['term_status'] = ($termId !== null && isset($termStatuses[(int) $termId]))
                ? $termStatuses[(int) $termId]
                : null;

            $enrollmentScopeCentavos = $this->computeEnrollmentScopeRemainingCentavos($term, $hasFeeGroupCol);
            $enrollmentMinCentavos = min(100000, $enrollmentScopeCentavos);
            $term['enrollment_scope_remaining_centavos'] = $enrollmentScopeCentavos;
            $term['enrollment_scope_remaining'] = self::centavosToDecimal($enrollmentScopeCentavos);
            $term['enrollment_minimum_centavos'] = $enrollmentMinCentavos;
            $term['enrollment_minimum'] = self::centavosToDecimal($enrollmentMinCentavos);
        }
        unset($term);

        $summary['open_terms'] = array_values(array_filter(
            $summary['terms'],
            static fn(array $t): bool => (int) ($t['outstanding_balance_centavos'] ?? 0) > 0
        ));

        $activeEnv = $this->resolveActiveEnvironment();
        $availableChannels = $this->buildAvailableChannels($activeEnv);
        $pendingIntents = $this->loadActivePendingIntents($student['student_id'], $activeEnv);

        return self::ok($caller, [
            'student_number' => $student['student_number'],
            'full_name' => $student['full_name'],
            'course' => $student['course'],
            'year_level' => $student['year_level'],
            'account_summary' => $summary,
            'active_environment' => $activeEnv,
            'available_channels' => $availableChannels,
            'pending_intents' => $pendingIntents,
        ]);
    }

    public function getBillingSoa(VerifiedServiceCaller $caller, int $billingId, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $ownStmt = $this->pdo->prepare('SELECT billing_id FROM billing WHERE billing_id = ? AND student_id = ? LIMIT 1');
        $ownStmt->execute([$billingId, $student['student_id']]);
        if (!$ownStmt->fetchColumn()) {
            throw new GatewayRouteException('BILLING_NOT_FOUND', 'No billing assessment found for this student.', 404);
        }

        $asOf = isset($request->query['as_of']) ? trim((string) $request->query['as_of']) : null;
        $soa = (new StudentBalanceReadModelService($this->pdo))
            ->billingSummary($billingId, $asOf !== '' ? $asOf : null);
        if ($soa === null) {
            throw new GatewayRouteException('BILLING_NOT_FOUND', 'No billing assessment found for this student.', 404);
        }

        $official = PaymentReportingScope::officialCondition('p');
        $pStmt = $this->pdo->prepare(
            "SELECT p.payment_id, p.billing_id, p.transaction_type, p.payment_method, p.payment_channel,
                    p.amount, p.processing_fee, p.checkout_total, p.reference_number, p.receipt_number,
                    p.payment_status, p.payment_date, p.verified_at, p.created_at
             FROM payments p
             WHERE p.billing_id = ? AND p.student_id = ? AND {$official}
             ORDER BY p.verified_at DESC, p.payment_id DESC"
        );
        $pStmt->execute([$billingId, $student['student_id']]);
        $officialPayments = [];
        foreach ($pStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $officialPayments[] = $this->normalizePaymentRow($row);
        }

        return self::ok($caller, [
            'student_number' => $student['student_number'],
            'full_name' => $student['full_name'],
            'billing_id' => $billingId,
            'soa' => $soa,
            'official_payments' => $officialPayments,
        ]);
    }

    public function getPaymentHistory(VerifiedServiceCaller $caller): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $activeEnv = $this->resolveActiveEnvironment();
        $official = PaymentReportingScope::officialCondition('p');

        $stmt = $this->pdo->prepare(
            "SELECT p.payment_id, p.billing_id, p.transaction_type, p.payment_method, p.payment_channel,
                    p.gateway_environment, p.amount, p.processing_fee, p.checkout_total,
                    p.reference_number, p.receipt_number, p.payment_status, p.payment_date,
                    p.verified_at, p.expires_at, p.created_at
             FROM payments p
             WHERE p.student_id = ?
               AND (
                   {$official}
                   OR (p.payment_status IN ('Pending','Failed','Cancelled','Expired')
                       AND (p.gateway_environment = ? OR (p.transaction_type <> 'Online' AND p.gateway_environment IS NULL)))
               )
             ORDER BY p.payment_id DESC
             LIMIT 100"
        );
        $stmt->execute([$student['student_id'], $activeEnv]);
        $payments = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $payments[] = $this->normalizePaymentRow($row);
        }

        $schoolSales = $this->loadStudentSchoolSales($student['student_id']);

        return self::ok($caller, [
            'student_number' => $student['student_number'],
            'full_name' => $student['full_name'],
            'active_environment' => $activeEnv,
            'payments' => $payments,
            'school_sales' => $schoolSales,
        ]);
    }

    public function getReceipt(VerifiedServiceCaller $caller, string $type, int $id): GatewayHttpResponse
    {
        $normalizedType = strtolower(trim($type));
        if (!in_array($normalizedType, ['payment', 'cash_sale'], true)) {
            throw new GatewayRouteException('INVALID_RECEIPT_TYPE', 'Receipt type must be payment or cash_sale.', 400);
        }
        if ($id <= 0) {
            throw new GatewayRouteException('INVALID_RECEIPT_ID', 'A positive integer receipt ID is required.', 400);
        }

        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);

        if ($normalizedType === 'payment') {
            return $this->getPaymentReceipt($caller, $student, $id);
        }
        return $this->getCashSaleReceipt($caller, $student, $id);
    }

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
        $official = PaymentReportingScope::officialCondition('p');
        $stmt = $this->pdo->prepare(
            "SELECT p.payment_id, p.billing_id, p.transaction_type, p.payment_method, p.payment_channel,
                    p.amount, p.processing_fee, p.checkout_total, p.reference_number, p.receipt_number,
                    p.payment_status, p.payment_date, p.verified_at, p.created_at
             FROM payments p
             WHERE p.student_id = ?
               AND (p.payment_status <> 'Verified' OR {$official})
             ORDER BY p.payment_id DESC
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

    /**
     * @param array{student_id:int,user_id:int,student_number:string,full_name:string,course:string,year_level:string,status:string} $student
     */
    private function getPaymentReceipt(VerifiedServiceCaller $caller, array $student, int $paymentId): GatewayHttpResponse
    {
        $official = PaymentReportingScope::officialCondition('p');
        $stmt = $this->pdo->prepare(
            "SELECT p.payment_id, p.billing_id, p.transaction_type, p.payment_method, p.payment_channel,
                    p.amount, p.processing_fee, p.checkout_total, p.reference_number, p.receipt_number,
                    p.payment_status, p.payment_date, p.verified_at, p.remarks, p.created_at,
                    b.academic_year, b.semester, b.billing_type
             FROM payments p
             JOIN billing b ON b.billing_id = p.billing_id
             WHERE p.payment_id = ? AND p.student_id = ? AND {$official}
             LIMIT 1"
        );
        $stmt->execute([$paymentId, $student['student_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new GatewayRouteException('RECEIPT_NOT_FOUND', 'Official payment receipt not found.', 404);
        }

        $allocStmt = $this->pdo->prepare(
            'SELECT pa.allocation_id, pa.billing_item_id, bi.fee_name, bi.source_context, pa.allocated_amount
             FROM payment_allocations pa
             JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id
             WHERE pa.payment_id = ?
             ORDER BY pa.allocation_id ASC'
        );
        $allocStmt->execute([$paymentId]);
        $allocations = [];
        foreach ($allocStmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $allocations[] = [
                'allocation_id' => (int) $a['allocation_id'],
                'billing_item_id' => (int) $a['billing_item_id'],
                'fee_name' => (string) $a['fee_name'],
                'source_context' => (string) ($a['source_context'] ?? ''),
                'allocated_amount' => self::normalizeDecimal((string) $a['allocated_amount']),
            ];
        }

        $reprintCount = $this->loadReprintCount('payment', $paymentId);

        return self::ok($caller, [
            'receipt_type' => 'payment',
            'payment_id' => (int) $row['payment_id'],
            'billing_id' => (int) $row['billing_id'],
            'student_number' => $student['student_number'],
            'full_name' => $student['full_name'],
            'academic_year' => (string) $row['academic_year'],
            'semester' => (string) $row['semester'],
            'billing_type' => (string) $row['billing_type'],
            'transaction_type' => (string) $row['transaction_type'],
            'payment_method' => (string) $row['payment_method'],
            'payment_channel' => (string) $row['payment_channel'],
            'amount' => self::normalizeDecimal((string) $row['amount']),
            'processing_fee' => $row['processing_fee'] !== null ? self::normalizeDecimal((string) $row['processing_fee']) : '0.00',
            'checkout_total' => $row['checkout_total'] !== null ? self::normalizeDecimal((string) $row['checkout_total']) : self::normalizeDecimal((string) $row['amount']),
            'reference_number' => $row['reference_number'] !== null ? (string) $row['reference_number'] : null,
            'receipt_number' => $row['receipt_number'] !== null ? (string) $row['receipt_number'] : null,
            'payment_status' => (string) $row['payment_status'],
            'payment_date' => (string) $row['payment_date'],
            'verified_at' => $row['verified_at'] !== null ? (string) $row['verified_at'] : null,
            'remarks' => $row['remarks'] !== null ? (string) $row['remarks'] : null,
            'reprint_count' => $reprintCount,
            'allocations' => $allocations,
        ]);
    }

    /**
     * @param array{student_id:int,user_id:int,student_number:string,full_name:string,course:string,year_level:string,status:string} $student
     */
    private function getCashSaleReceipt(VerifiedServiceCaller $caller, array $student, int $cashSaleId): GatewayHttpResponse
    {
        if (!$this->tableExists('cash_sales') || !$this->tableExists('cash_sale_items')) {
            throw new GatewayRouteException('RECEIPT_NOT_FOUND', 'School sale receipt not found.', 404);
        }

        $stmt = $this->pdo->prepare(
            "SELECT cash_sale_id, student_id, receipt_number, academic_year_snapshot, year_level_snapshot,
                    total_amount, cash_received, change_amount, sale_status, remarks, sold_at, created_at
             FROM cash_sales
             WHERE cash_sale_id = ? AND student_id = ? AND sale_status = 'Completed'
             LIMIT 1"
        );
        $stmt->execute([$cashSaleId, $student['student_id']]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sale) {
            throw new GatewayRouteException('RECEIPT_NOT_FOUND', 'School sale receipt not found.', 404);
        }

        $hydrated = $this->hydrateSchoolSales([$sale])[0];
        $voids = [];
        if ($this->tableExists('cashier_sale_voids')) {
            $vStmt = $this->pdo->prepare(
                "SELECT cashier_sale_void_id, refund_slip_number, refund_total, cash_refunded, reason, completed_at
                 FROM cashier_sale_voids
                 WHERE original_cash_sale_id = ? AND status = 'Completed'
                 ORDER BY completed_at ASC, cashier_sale_void_id ASC"
            );
            $vStmt->execute([$cashSaleId]);
            foreach ($vStmt->fetchAll(PDO::FETCH_ASSOC) as $v) {
                $voids[] = [
                    'cashier_sale_void_id' => (int) $v['cashier_sale_void_id'],
                    'refund_slip_number' => (string) $v['refund_slip_number'],
                    'refund_total' => self::normalizeDecimal((string) $v['refund_total']),
                    'cash_refunded' => self::normalizeDecimal((string) $v['cash_refunded']),
                    'reason' => (string) $v['reason'],
                    'completed_at' => (string) $v['completed_at'],
                ];
            }
        }

        $reprintCount = $this->loadReprintCount('cash_sale', $cashSaleId);

        return self::ok($caller, [
            'receipt_type' => 'cash_sale',
            'cash_sale_id' => $cashSaleId,
            'student_number' => $student['student_number'],
            'full_name' => $student['full_name'],
            'receipt_number' => $hydrated['receipt_number'],
            'sold_at' => $hydrated['sold_at'],
            'gross_total' => $hydrated['gross_total'],
            'refunded_total' => $hydrated['refunded_total'],
            'net_total' => $hydrated['net_total'],
            'status' => $hydrated['status'],
            'cash_received' => self::normalizeDecimal((string) $sale['cash_received']),
            'change_amount' => self::normalizeDecimal((string) $sale['change_amount']),
            'remarks' => $sale['remarks'] !== null ? (string) $sale['remarks'] : null,
            'reprint_count' => $reprintCount,
            'items' => $hydrated['items'],
            'voids' => $voids,
        ]);
    }

    /**
     * @param list<array<string,mixed>> $terms
     * @return array<int,string>
     */
    private function loadTermStatuses(array $terms): array
    {
        if (!$this->tableExists('academic_terms')) {
            return [];
        }
        $ids = [];
        foreach ($terms as $t) {
            if (isset($t['academic_term_id']) && $t['academic_term_id'] !== null) {
                $ids[] = (int) $t['academic_term_id'];
            }
        }
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT academic_term_id, status FROM academic_terms WHERE academic_term_id IN ({$marks})");
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['academic_term_id']] = (string) $row['status'];
        }
        return $map;
    }

    /** @param array<string,mixed> $term */
    private function computeEnrollmentScopeRemainingCentavos(array $term, bool $hasFeeGroupCol): int
    {
        $billingId = (int) ($term['billing_id'] ?? 0);
        $billingOutstanding = (int) ($term['outstanding_balance_centavos'] ?? 0);
        if ($billingId <= 0 || $billingOutstanding <= 0) {
            return 0;
        }
        $itemOutstanding = [];
        foreach ((array) ($term['items'] ?? []) as $it) {
            $itemOutstanding[(int) $it['billing_item_id']] = (int) $it['outstanding_centavos'];
        }
        $eligibilityExpr = $hasFeeGroupCol
            ? '(bi.fee_group_version_id IS NOT NULL OR (f.category_id IS NOT NULL AND f.category_id != 1))'
            : '(f.category_id IS NOT NULL AND f.category_id != 1)';
        $stmt = $this->pdo->prepare(
            "SELECT bi.billing_item_id
             FROM billing_items bi
             LEFT JOIN fees f ON f.fee_id = bi.fee_id
             WHERE bi.billing_id = ?
               AND bi.source_context IN ('Enrollment Assessment', 'Enrollment')
               AND {$eligibilityExpr}"
        );
        $stmt->execute([$billingId]);
        $scopeCentavos = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $iid) {
            $scopeCentavos += $itemOutstanding[(int) $iid] ?? 0;
        }
        return min($scopeCentavos, $billingOutstanding);
    }

    private function resolveActiveEnvironment(): string
    {
        if (!$this->tableExists('payment_gateway_settings')) {
            return 'test';
        }
        try {
            return (new PaymentChannelService($this->pdo))->getActiveEnvironment();
        } catch (Throwable) {
            return 'test';
        }
    }

    /** @return list<array<string,mixed>> */
    private function buildAvailableChannels(string $activeEnv): array
    {
        $channelService = new PaymentChannelService($this->pdo);
        $adminSettings = $this->tableExists('payment_gateway_settings')
            ? $channelService->getAdminSettings($activeEnv)
            : ['qrph' => true, 'gcash' => $activeEnv === 'test', 'maya' => $activeEnv === 'test', 'card' => $activeEnv === 'test'];

        $allowed = $activeEnv === 'live' ? ['qrph'] : ['qrph', 'gcash', 'maya', 'card'];
        $feePolicy = (new ServiceSettingsRepository($this->pdo))
            ->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', 'absorb_by_school') ?? 'absorb_by_school';
        if (!in_array($feePolicy, ['pass_to_student', 'absorb_by_school'], true)) {
            $feePolicy = 'absorb_by_school';
        }

        $feeService = new ConvenienceFeeService();
        $channels = [];
        foreach ($allowed as $code) {
            if (empty($adminSettings[$code])) {
                continue;
            }
            $meta = self::CHANNEL_METADATA[$code];
            $sample = $feeService->calculateFeeExact('1000.00', $code, $feePolicy);
            $channels[] = [
                'code' => $code,
                'label' => $meta['label'],
                'enabled' => true,
                'fee_policy' => $feePolicy,
                'fee_rule' => [
                    'policy' => $feePolicy,
                    'percentage_rate' => $meta['percentage_rate'],
                    'fixed_fee' => $meta['fixed_fee'],
                    'sample_1000_processing_fee' => $sample['processing_fee'],
                    'sample_1000_checkout_total' => $sample['checkout_total'],
                ],
            ];
        }
        return $channels;
    }

    /** @return list<array<string,mixed>> */
    private function loadActivePendingIntents(int $studentId, string $activeEnv): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT payment_id, billing_id, amount, processing_fee, checkout_total,
                    payment_channel, allocation_context, billing_item_id,
                    reference_number, checkout_session_id, payment_intent_id,
                    gateway_environment, payment_status, expires_at, created_at
             FROM payments
             WHERE student_id = ?
               AND payment_status = 'Pending'
               AND (expires_at IS NULL OR expires_at > NOW())
               AND gateway_environment = ?
             ORDER BY payment_id DESC
             LIMIT 20"
        );
        $stmt->execute([$studentId, $activeEnv]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'payment_id' => (int) $row['payment_id'],
                'billing_id' => (int) $row['billing_id'],
                'amount' => self::normalizeDecimal((string) $row['amount']),
                'processing_fee' => $row['processing_fee'] !== null ? self::normalizeDecimal((string) $row['processing_fee']) : '0.00',
                'checkout_total' => $row['checkout_total'] !== null ? self::normalizeDecimal((string) $row['checkout_total']) : self::normalizeDecimal((string) $row['amount']),
                'payment_channel' => (string) $row['payment_channel'],
                'allocation_context' => (string) ($row['allocation_context'] ?? 'ENROLLMENT_PRIORITY'),
                'billing_item_id' => $row['billing_item_id'] !== null ? (int) $row['billing_item_id'] : null,
                'reference_number' => $row['reference_number'] !== null ? (string) $row['reference_number'] : null,
                'checkout_session_id' => $row['checkout_session_id'] !== null ? (string) $row['checkout_session_id'] : null,
                'payment_intent_id' => $row['payment_intent_id'] !== null ? (string) $row['payment_intent_id'] : null,
                'gateway_environment' => (string) ($row['gateway_environment'] ?? $activeEnv),
                'payment_status' => (string) $row['payment_status'],
                'expires_at' => $row['expires_at'] !== null ? (string) $row['expires_at'] : null,
                'created_at' => (string) $row['created_at'],
            ];
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function loadStudentSchoolSales(int $studentId): array
    {
        if (!$this->tableExists('cash_sales') || !$this->tableExists('cash_sale_items')) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            "SELECT cash_sale_id, receipt_number, total_amount, cash_received, change_amount, sale_status, remarks, sold_at
             FROM cash_sales
             WHERE student_id = ? AND sale_status = 'Completed'
             ORDER BY sold_at DESC, cash_sale_id DESC
             LIMIT 100"
        );
        $stmt->execute([$studentId]);
        $sales = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $sales === [] ? [] : $this->hydrateSchoolSales($sales);
    }

    /**
     * Hydrates completed School Sales with exact centavo OR-04 net totals & line-item breakdown.
     *
     * @param list<array<string,mixed>> $sales
     * @return list<array<string,mixed>>
     */
    private function hydrateSchoolSales(array $sales): array
    {
        $saleIds = array_map(static fn(array $s): int => (int) $s['cash_sale_id'], $sales);
        $marks = implode(',', array_fill(0, count($saleIds), '?'));

        $itemStmt = $this->pdo->prepare(
            "SELECT cash_sale_line_id, cash_sale_id, item_name_snapshot, variant_name_snapshot,
                    quantity, unit_price_snapshot, line_total
             FROM cash_sale_items
             WHERE cash_sale_id IN ({$marks})
             ORDER BY cash_sale_line_id ASC"
        );
        $itemStmt->execute($saleIds);
        $itemsBySale = [];
        foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $itemsBySale[(int) $row['cash_sale_id']][] = $row;
        }

        $reversalsByLine = [];
        if ($this->tableExists('cashier_sale_voids') && $this->tableExists('cash_sale_line_reversals')) {
            $revStmt = $this->pdo->prepare(
                "SELECT r.original_cash_sale_line_id, r.quantity_snapshot, r.refunded_line_total
                 FROM cash_sale_line_reversals r
                 JOIN cashier_sale_voids v ON v.cashier_sale_void_id = r.cashier_sale_void_id
                 WHERE v.status = 'Completed' AND r.original_cash_sale_id IN ({$marks})"
            );
            $revStmt->execute($saleIds);
            foreach ($revStmt->fetchAll(PDO::FETCH_ASSOC) as $rev) {
                $lid = (int) $rev['original_cash_sale_line_id'];
                if (!isset($reversalsByLine[$lid])) {
                    $reversalsByLine[$lid] = ['qty' => 0, 'centavos' => 0];
                }
                $reversalsByLine[$lid]['qty'] += (int) $rev['quantity_snapshot'];
                $reversalsByLine[$lid]['centavos'] += PaymentMoney::fromDecimalString((string) $rev['refunded_line_total'], self::MAX_CENTAVOS)->toCentavos();
            }
        }

        $result = [];
        foreach ($sales as $sale) {
            $saleId = (int) $sale['cash_sale_id'];
            $grossCentavos = PaymentMoney::fromDecimalString((string) $sale['total_amount'], self::MAX_CENTAVOS)->toCentavos();
            $refundedCentavos = 0;
            $lineEntries = [];

            foreach ($itemsBySale[$saleId] ?? [] as $line) {
                $lid = (int) $line['cash_sale_line_id'];
                $lineGrossCentavos = PaymentMoney::fromDecimalString((string) $line['line_total'], self::MAX_CENTAVOS)->toCentavos();
                $lineRefundedCentavos = $reversalsByLine[$lid]['centavos'] ?? 0;
                $lineRefundedQty = $reversalsByLine[$lid]['qty'] ?? 0;
                $lineNetCentavos = max(0, $lineGrossCentavos - $lineRefundedCentavos);
                $refundedCentavos += $lineRefundedCentavos;

                $lineEntries[] = [
                    'cash_sale_line_id' => $lid,
                    'item_name' => (string) $line['item_name_snapshot'],
                    'variant_name' => $line['variant_name_snapshot'] !== null ? (string) $line['variant_name_snapshot'] : null,
                    'quantity' => (int) $line['quantity'],
                    'refunded_quantity' => $lineRefundedQty,
                    'unit_price' => self::normalizeDecimal((string) $line['unit_price_snapshot']),
                    'gross_line_total' => self::centavosToDecimal($lineGrossCentavos),
                    'refunded_line_total' => self::centavosToDecimal($lineRefundedCentavos),
                    'net_line_total' => self::centavosToDecimal($lineNetCentavos),
                ];
            }

            $netCentavos = max(0, $grossCentavos - $refundedCentavos);
            if ($refundedCentavos <= 0) {
                $status = 'Completed';
            } elseif ($netCentavos <= 0) {
                $status = 'Voided / Refunded';
            } else {
                $status = 'Partially Refunded';
            }

            $result[] = [
                'cash_sale_id' => $saleId,
                'receipt_number' => (string) $sale['receipt_number'],
                'sold_at' => (string) $sale['sold_at'],
                'gross_total' => self::centavosToDecimal($grossCentavos),
                'refunded_total' => self::centavosToDecimal($refundedCentavos),
                'net_total' => self::centavosToDecimal($netCentavos),
                'status' => $status,
                'items' => $lineEntries,
            ];
        }
        return $result;
    }

    private function loadReprintCount(string $recordType, int $recordId): int
    {
        if (!$this->tableExists('cashier_receipt_print_events')) {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM cashier_receipt_print_events WHERE record_type = ? AND record_id = ?'
        );
        $stmt->execute([$recordType, $recordId]);
        $totalPrints = (int) $stmt->fetchColumn();
        return max(0, $totalPrints - 1);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function normalizePaymentRow(array $row): array
    {
        $amount = self::normalizeDecimal((string) ($row['amount'] ?? '0.00'));
        $row['payment_id'] = (int) $row['payment_id'];
        $row['billing_id'] = (int) $row['billing_id'];
        $row['amount'] = $amount;
        $row['processing_fee'] = ($row['processing_fee'] ?? null) !== null
            ? self::normalizeDecimal((string) $row['processing_fee'])
            : null;
        $row['checkout_total'] = ($row['checkout_total'] ?? null) !== null
            ? self::normalizeDecimal((string) $row['checkout_total'])
            : null;
        return $row;
    }

    private static function normalizeDecimal(string $raw): string
    {
        return PaymentMoney::fromDecimalString($raw, self::MAX_CENTAVOS)->toDecimalString();
    }

    private static function centavosToDecimal(int $centavos): string
    {
        return PaymentMoney::fromCentavos($centavos, self::MAX_CENTAVOS)->toDecimalString();
    }

    /** @param array<string,mixed> $data */
    private static function ok(VerifiedServiceCaller $caller, array $data, int $status = 200): GatewayHttpResponse
    {
        return new GatewayHttpResponse(
            $status,
            ['ok' => true, 'correlation_id' => $caller->correlationId, 'data' => $data],
            [
                'X-Correlation-Id' => $caller->correlationId,
                'Cache-Control' => 'no-store',
            ]
        );
    }

    private function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableExistsCache)) {
            return $this->tableExistsCache[$table];
        }
        try {
            $stmt = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
            $stmt->execute([$table]);
            return $this->tableExistsCache[$table] = (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return $this->tableExistsCache[$table] = false;
        }
    }

    private function columnExists(string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (array_key_exists($key, $this->columnExistsCache)) {
            return $this->columnExistsCache[$key];
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1'
            );
            $stmt->execute([$table, $column]);
            return $this->columnExistsCache[$key] = (bool) $stmt->fetchColumn();
        } catch (Throwable) {
            return $this->columnExistsCache[$key] = false;
        }
    }
}
