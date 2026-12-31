<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentMoney.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentReportingScope.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentChannelService.php';
require_once __DIR__ . '/../../../modules/payment/includes/ConvenienceFeeService.php';
require_once __DIR__ . '/../../../modules/payment/includes/ServiceSettingsRepository.php';
require_once __DIR__ . '/../../../modules/payment/includes/StudentBalanceReadModelService.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentValidationService.php';
require_once __DIR__ . '/../../../modules/payment/includes/paymongo/PayMongoService.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentConcernWorkflowService.php';
require_once __DIR__ . '/../../../modules/payment/includes/ocr/PrivateReceiptStorageService.php';
require_once __DIR__ . '/../../../modules/payment/includes/ledger/InProcessPaymentLedger.php';

/**
 * External REST API Controller — Student Portal (`/api/v1/me/*`, scope: `student:self`).
 * Resolves student identity strictly from HMAC-signed `X-Student-Ref` (never path IDs).
 * Routes all `payments` mutations strictly through `InProcessPaymentLedger` (V-01 closed).
 */
final class StudentPortalRestController
{
    private const MAX_CENTAVOS = 999999999999;
    private const QR_EXPIRY_MINUTES = 10;
    private const MAX_RECEIPT_BYTES = PrivateReceiptStorageService::MAX_BYTES;
    private const MAX_RECEIPT_BASE64_LEN = 6990508; // ceil(5 MiB / 3) * 4

    /** @var array<string,string> */
    private const CHANNEL_LABELS = [
        'card'  => 'Visa',
        'gcash' => 'GCash',
        'maya'  => 'Maya',
        'qrph'  => 'QRPh',
    ];

    /** @var array<string,string> */
    private const ALLOWED_RECEIPT_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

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
    private readonly ?Closure $payMongoCheckoutFactory;

    public function __construct(
        private readonly PDO $pdo,
        ?callable $payMongoCheckoutFactory = null
    ) {
        $this->payMongoCheckoutFactory = $payMongoCheckoutFactory !== null
            ? Closure::fromCallable($payMongoCheckoutFactory)
            : null;
    }

    public function getPaymentSummary(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $asOf = self::extractAsOfQuery($request);
        $summary = (new StudentBalanceReadModelService($this->pdo))
            ->studentAccountSummary($student['student_id'], $asOf);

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
            $term = $this->enrichSoaTermItems($term);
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

        $asOf = self::extractAsOfQuery($request);
        $soa = (new StudentBalanceReadModelService($this->pdo))
            ->billingSummary($billingId, $asOf);
        if ($soa === null) {
            throw new GatewayRouteException('BILLING_NOT_FOUND', 'No billing assessment found for this student.', 404);
        }
        $soa = $this->enrichSoaTermItems($soa);

        $official = PaymentReportingScope::officialCondition('p');
        $asOfCutoff = isset($soa['as_of_cutoff']) && is_string($soa['as_of_cutoff']) && $soa['as_of_cutoff'] !== ''
            ? $soa['as_of_cutoff']
            : null;
        $sql = "SELECT p.payment_id, p.billing_id, p.transaction_type, p.payment_method, p.payment_channel,
                       p.amount, p.processing_fee, p.checkout_total, p.reference_number, p.receipt_number,
                       p.payment_status, p.payment_date, p.verified_at, p.created_at
                FROM payments p
                WHERE p.billing_id = ? AND p.student_id = ? AND {$official}";
        $params = [$billingId, $student['student_id']];
        if ($asOfCutoff !== null) {
            $sql .= ' AND COALESCE(p.verified_at, p.created_at) <= ?';
            $params[] = $asOfCutoff;
        }
        $sql .= ' ORDER BY p.verified_at DESC, p.payment_id DESC';
        $pStmt = $this->pdo->prepare($sql);
        $pStmt->execute($params);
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

    public function createCheckout(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $body = $request->jsonBody();

        $billingId = self::parsePositiveIntField($body, 'billing_id', 'PAYMENT_VALIDATION_FAILED', 'A valid billing_id is required.', true);
        $categoryId = self::parsePositiveIntField($body, 'category_id', 'PAYMENT_VALIDATION_FAILED', 'category_id must be a positive integer.', false);
        $billingItemId = self::parsePositiveIntField($body, 'billing_item_id', 'PAYMENT_VALIDATION_FAILED', 'billing_item_id must be a positive integer.', false);

        if (array_key_exists('amount', $body) && $body['amount'] !== null && !is_string($body['amount']) && !is_int($body['amount'])) {
            throw new GatewayRouteException('PAYMENT_VALIDATION_FAILED', 'Enter a positive DECIMAL amount with up to two decimal places.', 422);
        }
        $amountRaw = isset($body['amount']) ? trim((string) $body['amount']) : '';
        $channel = strtolower(trim(self::parseStringField($body, 'channel', 'PAYMENT_VALIDATION_FAILED', 'Channel must be one of qrph, gcash, maya, or card.')));
        $allocationContext = strtoupper(trim(self::parseStringField($body, 'allocation_context', 'PAYMENT_VALIDATION_FAILED', 'Allocation context must be ENROLLMENT_PRIORITY or SPECIFIC_ITEM.', 'ENROLLMENT_PRIORITY')));
        if ($allocationContext === '') {
            $allocationContext = 'ENROLLMENT_PRIORITY';
        }
        $rawSuccessUrl = self::parseOptionalStringField($body, 'success_url', 'PAYMENT_VALIDATION_FAILED', 'success_url must be a valid URL string.');
        $rawCancelUrl = self::parseOptionalStringField($body, 'cancel_url', 'PAYMENT_VALIDATION_FAILED', 'cancel_url must be a valid URL string.');

        $amountMoney = null;
        if ($amountRaw !== '') {
            try {
                $parsedMoney = PaymentMoney::fromDecimalString($amountRaw, PaymentMoney::maxCentavosForDecimal(10, 2));
                if ($parsedMoney->toCentavos() > 0) {
                    $amountMoney = $parsedMoney;
                }
            } catch (Throwable) {
                $amountMoney = null;
            }
        }
        $channelLabel = self::CHANNEL_LABELS[$channel] ?? '';

        $referenceNumber = 'PAY-' . strtoupper(substr(
            hash('sha256', $caller->client . '|' . $student['student_number'] . '|' . $caller->idempotencyKey),
            0,
            20
        ));

        // Fast-path idempotent replay check before validation / duplicate-pending guard
        $existingRecord = $this->findCheckoutRecordByReference($referenceNumber, $student['student_id']);
        if ($existingRecord !== null) {
            self::assertCheckoutReplayMatches($existingRecord, $billingId ?? 0, $amountMoney, $channelLabel, $allocationContext, $billingItemId);
            return self::ok($caller, [
                'idempotent_replay' => true,
                'checkout' => $existingRecord['checkout'],
            ], 200);
        }

        if ($billingId === null || $billingId <= 0) {
            throw new GatewayRouteException('PAYMENT_VALIDATION_FAILED', 'A valid billing_id is required.', 422);
        }
        // Strict 404 ownership guard before PaymentValidationService (no cross-student 422 oracle)
        $ownBillingStmt = $this->pdo->prepare('SELECT billing_id FROM billing WHERE billing_id = ? AND student_id = ? LIMIT 1');
        $ownBillingStmt->execute([$billingId, $student['student_id']]);
        if (!$ownBillingStmt->fetchColumn()) {
            throw new GatewayRouteException('BILLING_NOT_FOUND', 'Billing record not found.', 404);
        }
        if ($channelLabel === '') {
            throw new GatewayRouteException('PAYMENT_VALIDATION_FAILED', 'Channel must be one of qrph, gcash, maya, or card.', 422);
        }
        if (!in_array($allocationContext, ['ENROLLMENT_PRIORITY', 'SPECIFIC_ITEM'], true)) {
            throw new GatewayRouteException('PAYMENT_VALIDATION_FAILED', 'Allocation context must be ENROLLMENT_PRIORITY or SPECIFIC_ITEM.', 422);
        }
        if ($amountMoney === null) {
            throw new GatewayRouteException('PAYMENT_VALIDATION_FAILED', 'Enter a positive DECIMAL amount with up to two decimal places.', 422);
        }
        $amountDecimal = $amountMoney->toDecimalString();

        // Authoritative OR-03 / G-3 validation
        $validation = (new PaymentValidationService($this->pdo))->validatePaymentRequest(
            $student['student_id'],
            $billingId,
            $amountDecimal,
            $channel,
            $allocationContext,
            $billingItemId
        );
        if (empty($validation['valid'])) {
            throw new GatewayRouteException(
                'PAYMENT_VALIDATION_FAILED',
                (string) ($validation['error'] ?? 'Payment validation failed.'),
                422
            );
        }

        // Redirect URL allowlist (anti-open-redirect)
        $successUrl = $this->resolveSafeRedirectUrl($rawSuccessUrl, $referenceNumber, false);
        $cancelUrl = $this->resolveSafeRedirectUrl($rawCancelUrl, $referenceNumber, true);

        // Exact fee calculation & environment
        $env = $this->resolveActiveEnvironment();
        $feePolicy = (new ServiceSettingsRepository($this->pdo))
            ->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', 'absorb_by_school') ?? 'absorb_by_school';
        if (!in_array($feePolicy, ['pass_to_student', 'absorb_by_school'], true)) {
            $feePolicy = 'absorb_by_school';
        }
        $feeData = (new ConvenienceFeeService())->calculateFeeExact($amountDecimal, $channel, $feePolicy);

        // Phase A: Short DB transaction under students FOR UPDATE — re-check idempotent replay,
        // enforce duplicate-pending guard, create Pending attempt via Ledger, then COMMIT before PayMongo HTTP!
        $this->pdo->beginTransaction();
        try {
            $lockStmt = $this->pdo->prepare('SELECT student_id FROM students WHERE student_id = ? FOR UPDATE');
            $lockStmt->execute([$student['student_id']]);

            // Re-check idempotent replay inside the row lock to close concurrent replay race
            $lockedExisting = $this->findCheckoutRecordByReference($referenceNumber, $student['student_id']);
            if ($lockedExisting !== null) {
                self::assertCheckoutReplayMatches($lockedExisting, $billingId, $amountMoney, $channelLabel, $allocationContext, $billingItemId);
                $this->pdo->rollBack();
                return self::ok($caller, [
                    'idempotent_replay' => true,
                    'checkout' => $lockedExisting['checkout'],
                ], 200);
            }

            // Check for an existing active Pending attempt on the same target
            if ($allocationContext === 'SPECIFIC_ITEM') {
                $pendStmt = $this->pdo->prepare(
                    "SELECT payment_id, reference_number
                     FROM payments
                     WHERE student_id = ? AND billing_id = ? AND allocation_context = 'SPECIFIC_ITEM'
                       AND billing_item_id = ? AND payment_status = 'Pending'
                       AND gateway_environment = ? AND (expires_at IS NULL OR expires_at > NOW())
                     LIMIT 1"
                );
                $pendStmt->execute([$student['student_id'], $billingId, $billingItemId, $env]);
            } else {
                $pendStmt = $this->pdo->prepare(
                    "SELECT payment_id, reference_number
                     FROM payments
                     WHERE student_id = ? AND billing_id = ? AND allocation_context = 'ENROLLMENT_PRIORITY'
                       AND payment_status = 'Pending'
                       AND gateway_environment = ? AND (expires_at IS NULL OR expires_at > NOW())
                     LIMIT 1"
                );
                $pendStmt->execute([$student['student_id'], $billingId, $env]);
            }

            $existingPending = $pendStmt->fetch(PDO::FETCH_ASSOC);
            if ($existingPending) {
                $this->pdo->rollBack();
                return new GatewayHttpResponse(
                    409,
                    [
                        'ok' => false,
                        'error' => 'PENDING_PAYMENT_EXISTS',
                        'message' => 'An active pending payment already exists for this billing target.',
                        'existing_reference' => (string) $existingPending['reference_number'],
                        'correlation_id' => $caller->correlationId,
                    ],
                    [
                        'X-Correlation-Id' => $caller->correlationId,
                        'Cache-Control' => 'no-store',
                    ]
                );
            }

            // V-01 closed: insert Pending attempt strictly through InProcessPaymentLedger
            $ledger = new InProcessPaymentLedger($this->pdo);
            $paymentId = $ledger->createPendingGatewayAttempt(new CreatePendingGatewayAttemptCommand(
                studentId: $student['student_id'],
                billingId: $billingId,
                categoryId: $categoryId,
                allocationContext: $allocationContext,
                billingItemId: $billingItemId,
                amount: $feeData['amount_applied'],
                processingFee: $feeData['processing_fee'],
                checkoutTotal: $feeData['checkout_total'],
                paymentChannel: $channelLabel,
                referenceNumber: $referenceNumber,
                environment: $env,
                qrExpiryMinutes: $channel === 'qrph' ? self::QR_EXPIRY_MINUTES : null
            ));

            $expStmt = $this->pdo->prepare('SELECT expires_at FROM payments WHERE payment_id = ? LIMIT 1');
            $expStmt->execute([$paymentId]);
            $expVal = $expStmt->fetchColumn();
            $expiresAt = ($expVal !== false && $expVal !== null) ? (string) $expVal : null;

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        // Phase B: External PayMongo provider call strictly OUTSIDE DB transaction
        $description = 'Payment for Billing ID #' . $billingId;
        try {
            $artifacts = $this->initiatePayMongoCheckout(
                $channel,
                $feeData['checkout_total'],
                $description,
                $referenceNumber,
                $successUrl,
                $cancelUrl,
                self::QR_EXPIRY_MINUTES * 60
            );
        } catch (Throwable) {
            $this->markCheckoutInitFailed($paymentId, 'PayMongo checkout initialization failed.');
            throw new GatewayRouteException(
                'PAYMENT_PROVIDER_UNAVAILABLE',
                'Online payment provider is currently unavailable. Please try again shortly.',
                502
            );
        }

        $paymentIntentId = isset($artifacts['payment_intent_id']) && is_string($artifacts['payment_intent_id']) && $artifacts['payment_intent_id'] !== ''
            ? $artifacts['payment_intent_id']
            : null;
        $paymentMethodId = isset($artifacts['payment_method_id']) && is_string($artifacts['payment_method_id']) && $artifacts['payment_method_id'] !== ''
            ? $artifacts['payment_method_id']
            : null;
        $checkoutSessionId = isset($artifacts['checkout_session_id']) && is_string($artifacts['checkout_session_id']) && $artifacts['checkout_session_id'] !== ''
            ? $artifacts['checkout_session_id']
            : null;
        $qrImage = isset($artifacts['qr_image']) && is_string($artifacts['qr_image']) && $artifacts['qr_image'] !== ''
            ? $artifacts['qr_image']
            : null;
        $checkoutUrl = isset($artifacts['checkout_url']) && is_string($artifacts['checkout_url']) && $artifacts['checkout_url'] !== ''
            ? $artifacts['checkout_url']
            : null;

        if (($channel === 'qrph' && $paymentIntentId === null) || ($channel !== 'qrph' && $checkoutSessionId === null)) {
            $this->bestEffortExpireCheckoutSession($checkoutSessionId);
            $this->markCheckoutInitFailed($paymentId, 'PayMongo returned incomplete checkout artifacts.');
            throw new GatewayRouteException(
                'PAYMENT_PROVIDER_UNAVAILABLE',
                'Online payment provider is currently unavailable. Please try again shortly.',
                502
            );
        }

        // Phase C: Short DB transaction attaching provider artifacts to the Pending row
        try {
            $this->pdo->beginTransaction();
            $ledger = new InProcessPaymentLedger($this->pdo);
            if ($channel === 'qrph') {
                $attached = $ledger->changePendingStatus(new PendingStatusChangeCommand(
                    change: PendingStatusChangeCommand::ATTACH_QR_INTENT,
                    paymentId: $paymentId,
                    providerReference: $paymentIntentId,
                    secondaryReference: $paymentMethodId
                ));
            } else {
                $attached = $ledger->changePendingStatus(new PendingStatusChangeCommand(
                    change: PendingStatusChangeCommand::ATTACH_CHECKOUT_SESSION,
                    paymentId: $paymentId,
                    providerReference: $checkoutSessionId,
                    secondaryReference: $paymentIntentId
                ));
            }
            if ($attached !== 1) {
                throw new RuntimeException('Checkout artifacts could not be attached to pending attempt.');
            }
            $this->pdo->commit();
        } catch (Throwable) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->bestEffortExpireCheckoutSession($checkoutSessionId);
            $this->markCheckoutInitFailed($paymentId, 'Failed to attach PayMongo checkout artifacts.');
            throw new GatewayRouteException(
                'PAYMENT_PROVIDER_UNAVAILABLE',
                'Online payment provider is currently unavailable. Please try again shortly.',
                502
            );
        }

        return self::ok($caller, [
            'idempotent_replay' => false,
            'checkout' => [
                'payment_id' => $paymentId,
                'billing_id' => $billingId,
                'reference_number' => $referenceNumber,
                'payment_channel' => $channelLabel,
                'gateway_environment' => $env,
                'payment_status' => 'Pending',
                'amount' => $feeData['amount_applied'],
                'processing_fee' => $feeData['processing_fee'],
                'checkout_total' => $feeData['checkout_total'],
                'expires_at' => $expiresAt,
                'qr_image' => $qrImage,
                'checkout_url' => $checkoutUrl,
                'payment_intent_id' => $paymentIntentId,
                'checkout_session_id' => $checkoutSessionId,
            ],
        ], 201);
    }

    public function getCheckoutStatus(VerifiedServiceCaller $caller, string $reference): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $official = PaymentReportingScope::officialCondition('p');
        $stmt = $this->pdo->prepare(
            "SELECT p.payment_id, p.billing_id, p.reference_number, p.payment_status, p.payment_channel,
                    p.gateway_environment, p.amount, p.processing_fee, p.checkout_total,
                    p.receipt_number, p.verified_at, p.expires_at,
                    (p.expires_at IS NOT NULL AND p.expires_at <= NOW()) AS is_past_expiry,
                    ({$official}) AS is_official_verified
             FROM payments p
             WHERE p.reference_number = ? AND p.student_id = ?
             LIMIT 1"
        );
        $stmt->execute([$reference, $student['student_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new GatewayRouteException('PAYMENT_INTENT_NOT_FOUND', 'Payment intent not found for this student.', 404);
        }

        $status = (string) $row['payment_status'];
        if ($status === 'Pending' && (int) $row['is_past_expiry'] === 1) {
            $this->pdo->beginTransaction();
            try {
                $changed = (new InProcessPaymentLedger($this->pdo))->changePendingStatus(
                    new PendingStatusChangeCommand(
                        change: PendingStatusChangeCommand::MARK_EXPIRED_IF_DUE,
                        paymentId: (int) $row['payment_id']
                    )
                );
                $this->pdo->commit();
                if ($changed > 0) {
                    $status = 'Expired';
                }
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
        }

        return self::ok($caller, [
            'payment_id' => (int) $row['payment_id'],
            'billing_id' => (int) $row['billing_id'],
            'reference_number' => (string) $row['reference_number'],
            'payment_status' => $status,
            'payment_channel' => (string) $row['payment_channel'],
            'gateway_environment' => $row['gateway_environment'] !== null ? (string) $row['gateway_environment'] : null,
            'amount' => self::normalizeDecimal((string) $row['amount']),
            'processing_fee' => $row['processing_fee'] !== null
                ? self::normalizeDecimal((string) $row['processing_fee'])
                : '0.00',
            'checkout_total' => $row['checkout_total'] !== null
                ? self::normalizeDecimal((string) $row['checkout_total'])
                : self::normalizeDecimal((string) $row['amount']),
            'receipt_number' => $row['receipt_number'] !== null ? (string) $row['receipt_number'] : null,
            'verified_at' => $row['verified_at'] !== null ? (string) $row['verified_at'] : null,
            'expires_at' => $row['expires_at'] !== null ? (string) $row['expires_at'] : null,
            'is_official_verified' => $status === 'Verified' && (int) $row['is_official_verified'] === 1,
        ]);
    }

    public function listPaymentConcerns(VerifiedServiceCaller $caller): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $stmt = $this->pdo->prepare(
            "SELECT pcw.concern_id, pcw.concern_category, pcw.hellomoney_reference,
                    pcw.claimed_aub_reference AS aub_reference, pcw.claimed_amount,
                    pcw.claimed_payment_date, pcw.workflow_status, pcw.is_duplicate_flagged,
                    pcw.resolution_summary, pcw.rejection_reason, pc.ocr_status,
                    pc.submitted_at, pcw.updated_at
             FROM payment_concern_workflows pcw
             INNER JOIN payment_concerns pc ON pc.concern_id = pcw.concern_id
             WHERE pc.student_id = ?
             ORDER BY pcw.concern_id DESC
             LIMIT 50"
        );
        $stmt->execute([$student['student_id']]);
        $concerns = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $wfStatus = (string) $row['workflow_status'];
            $concerns[] = [
                'concern_id' => (int) $row['concern_id'],
                'concern_category' => (string) $row['concern_category'],
                'hellomoney_reference' => (string) $row['hellomoney_reference'],
                'aub_reference' => $row['aub_reference'] !== null ? (string) $row['aub_reference'] : null,
                'claimed_amount' => self::normalizeDecimal((string) $row['claimed_amount']),
                'claimed_payment_date' => (string) $row['claimed_payment_date'],
                'workflow_status' => $wfStatus,
                'can_reply' => $wfStatus === 'Waiting for Student',
                'is_duplicate_flagged' => (int) $row['is_duplicate_flagged'] === 1,
                'resolution_summary' => $row['resolution_summary'] !== null ? (string) $row['resolution_summary'] : null,
                'rejection_reason' => $row['rejection_reason'] !== null ? (string) $row['rejection_reason'] : null,
                'ocr_status' => (string) $row['ocr_status'],
                'submitted_at' => (string) $row['submitted_at'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }

        return self::ok($caller, [
            'student_number' => $student['student_number'],
            'concerns' => $concerns,
        ]);
    }

    public function getConcernDetail(VerifiedServiceCaller $caller, int $concernId): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $ownStmt = $this->pdo->prepare(
            "SELECT pc.concern_id, pc.receipt_path, pc.ocr_status, pc.submitted_at, pcw.updated_at
             FROM payment_concerns pc
             INNER JOIN payment_concern_workflows pcw ON pcw.concern_id = pc.concern_id
             WHERE pc.concern_id = ? AND pc.student_id = ?
             LIMIT 1"
        );
        $ownStmt->execute([$concernId, $student['student_id']]);
        $ownRow = $ownStmt->fetch(PDO::FETCH_ASSOC);
        if (!$ownRow) {
            throw new GatewayRouteException('CONCERN_NOT_FOUND', 'Payment concern not found.', 404);
        }

        $detail = (new PaymentConcernWorkflowService($this->pdo))->getWorkspaceDetail($concernId);
        $wfStatus = (string) $detail['workflow_status'];
        $submitted = (array) ($detail['student_submitted'] ?? []);
        $resolution = (array) ($detail['resolution'] ?? []);

        $receiptMeta = $this->loadSafeReceiptMetadata($concernId, (string) ($ownRow['receipt_path'] ?? ''));
        [$safeTimeline, $latestOfficerRequest] = $this->projectStudentSafeTimeline((array) ($detail['timeline'] ?? []));

        return self::ok($caller, [
            'concern_id' => $concernId,
            'concern_category' => (string) ($submitted['concern_category'] ?? ''),
            'hellomoney_reference' => (string) ($submitted['hellomoney_reference'] ?? ''),
            'aub_reference' => $submitted['claimed_aub_reference'] !== null ? (string) $submitted['claimed_aub_reference'] : null,
            'claimed_amount' => self::normalizeDecimal((string) ($submitted['claimed_amount'] ?? '0.00')),
            'claimed_payment_date' => (string) ($submitted['claimed_payment_date'] ?? ''),
            'description' => (string) ($submitted['description'] ?? ''),
            'workflow_status' => $wfStatus,
            'can_reply' => $wfStatus === 'Waiting for Student',
            'is_duplicate_flagged' => (bool) ($detail['is_duplicate_flagged'] ?? false),
            'ocr_status' => (string) $ownRow['ocr_status'],
            'resolution_summary' => $resolution['resolution_summary'] !== null ? (string) $resolution['resolution_summary'] : null,
            'resolved_at' => $resolution['resolved_at'] !== null ? (string) $resolution['resolved_at'] : null,
            'rejection_reason' => $resolution['rejection_reason'] !== null ? (string) $resolution['rejection_reason'] : null,
            'rejected_at' => $resolution['rejected_at'] !== null ? (string) $resolution['rejected_at'] : null,
            'submitted_at' => (string) $ownRow['submitted_at'],
            'updated_at' => (string) $ownRow['updated_at'],
            'latest_officer_request' => $latestOfficerRequest,
            'receipt' => $receiptMeta,
            'timeline' => $safeTimeline,
        ]);
    }

    public function submitPaymentConcern(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $body = $request->jsonBody();

        // Explicit allowlist ONLY with scalar guards — never forward raw client flags
        $payload = self::buildAllowedConcernPayload($body);

        $decodedReceiptBytes = null;
        if (array_key_exists('receipt_attachment', $body) && $body['receipt_attachment'] !== null) {
            $decodedReceiptBytes = self::decodeBase64ReceiptAttachment($body['receipt_attachment']);
        }
        $receiptSha256 = $decodedReceiptBytes !== null ? hash('sha256', $decodedReceiptBytes) : null;

        $normalizedClaimedAmount = trim((string) $payload['claimed_amount']);
        if ($normalizedClaimedAmount !== '') {
            try {
                $normalizedClaimedAmount = PaymentMoney::fromDecimalString($normalizedClaimedAmount, self::MAX_CENTAVOS)->toDecimalString();
            } catch (Throwable) {
            }
        }

        $op = 'concern_submit';
        $scopedKey = hash('sha256', $op . ':' . $student['student_id'] . ':0:' . $caller->idempotencyKey);
        $canonicalPayload = [
            'concern_category' => trim((string) $payload['concern_category']),
            'hellomoney_reference' => strtoupper(trim((string) $payload['hellomoney_reference'])),
            'aub_reference' => strtoupper(trim((string) $payload['aub_reference'])),
            'payment_date' => trim((string) $payload['payment_date']),
            'claimed_amount' => $normalizedClaimedAmount,
            'description' => trim((string) $payload['description']),
            'receipt_sha256' => $receiptSha256,
        ];
        $requestFingerprint = hash('sha256', json_encode($canonicalPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $storedReceiptRef = null;
        $this->pdo->beginTransaction();
        try {
            $lockStmt = $this->pdo->prepare('SELECT student_id FROM students WHERE student_id = ? FOR UPDATE');
            $lockStmt->execute([$student['student_id']]);

            $existingIdem = $this->findConcernIdempotencyRecord($student['student_id'], $scopedKey);
            if ($existingIdem !== null) {
                $storedFp = (string) ($existingIdem['metadata']['request_fingerprint'] ?? '');
                if ($storedFp === '' || !hash_equals($storedFp, $requestFingerprint)) {
                    $this->pdo->rollBack();
                    throw new GatewayRouteException(
                        'IDEMPOTENCY_CONFLICT',
                        'Idempotency-Key was already used with a different concern payload.',
                        409
                    );
                }
                $replayPayload = $this->loadStudentSafeConcernSubmission($existingIdem['concern_id'], $student['student_id']);
                $this->pdo->rollBack();
                return self::ok($caller, array_merge($replayPayload, ['idempotent_replay' => true]), 200);
            }

            if ($decodedReceiptBytes !== null) {
                $storedReceiptRef = $this->storeValidatedReceiptBytes($decodedReceiptBytes);
                $payload['receipt_path'] = $storedReceiptRef;
            }

            $res = (new PaymentConcernWorkflowService($this->pdo))->submitConcern(
                $student['student_id'],
                $student['student_number'],
                $payload
            );

            $this->recordConcernIdempotencyEvent((int) $res['concern_id'], [
                'op' => $op,
                'scoped_key' => $scopedKey,
                'request_fingerprint' => $requestFingerprint,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($storedReceiptRef !== null) {
                (new PrivateReceiptStorageService(null, $this->pdo))->discardNew($storedReceiptRef);
            }
            throw $e;
        }

        return self::ok($caller, self::projectStudentSafeConcernSubmission($res), 201);
    }

    public function replyToConcern(VerifiedServiceCaller $caller, int $concernId, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $ownStmt = $this->pdo->prepare(
            "SELECT pc.concern_id
             FROM payment_concerns pc
             INNER JOIN payment_concern_workflows pcw ON pcw.concern_id = pc.concern_id
             WHERE pc.concern_id = ? AND pc.student_id = ?
             LIMIT 1"
        );
        $ownStmt->execute([$concernId, $student['student_id']]);
        if (!$ownStmt->fetchColumn()) {
            throw new GatewayRouteException('CONCERN_NOT_FOUND', 'Payment concern not found.', 404);
        }

        $body = $request->jsonBody();
        $msgKey = array_key_exists('message', $body) ? 'message' : 'response';
        $message = trim(self::parseStringField($body, $msgKey, 'INVALID_REQUEST_FIELD', 'Reply message must be a string.'));

        $decodedReceiptBytes = null;
        if (array_key_exists('receipt_attachment', $body) && $body['receipt_attachment'] !== null) {
            $decodedReceiptBytes = self::decodeBase64ReceiptAttachment($body['receipt_attachment']);
        }
        $receiptSha256 = $decodedReceiptBytes !== null ? hash('sha256', $decodedReceiptBytes) : null;

        $op = 'concern_reply';
        $scopedKey = hash('sha256', $op . ':' . $student['student_id'] . ':' . $concernId . ':' . $caller->idempotencyKey);
        $canonicalPayload = [
            'concern_id' => $concernId,
            'message' => $message,
            'receipt_sha256' => $receiptSha256,
        ];
        $requestFingerprint = hash('sha256', json_encode($canonicalPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $newReceiptRef = null;
        $this->pdo->beginTransaction();
        try {
            $lockStmt = $this->pdo->prepare('SELECT student_id FROM students WHERE student_id = ? FOR UPDATE');
            $lockStmt->execute([$student['student_id']]);

            $existingIdem = $this->findConcernIdempotencyRecord($student['student_id'], $scopedKey);
            if ($existingIdem !== null) {
                $storedFp = (string) ($existingIdem['metadata']['request_fingerprint'] ?? '');
                if ($storedFp === '' || !hash_equals($storedFp, $requestFingerprint)) {
                    $this->pdo->rollBack();
                    throw new GatewayRouteException(
                        'IDEMPOTENCY_CONFLICT',
                        'Idempotency-Key was already used with a different concern reply payload.',
                        409
                    );
                }
                $wfStmt = $this->pdo->prepare('SELECT workflow_status FROM payment_concern_workflows WHERE concern_id = ? LIMIT 1');
                $wfStmt->execute([$concernId]);
                $wfStatus = (string) ($wfStmt->fetchColumn() ?: ($existingIdem['metadata']['workflow_status'] ?? 'Under Review'));
                $prevStatus = (string) ($existingIdem['metadata']['previous_status'] ?? 'Waiting for Student');
                $this->pdo->rollBack();

                return self::ok($caller, [
                    'concern_id' => $concernId,
                    'previous_status' => $prevStatus,
                    'workflow_status' => $wfStatus,
                    'idempotent_replay' => true,
                ], 200);
            }

            if ($decodedReceiptBytes !== null) {
                $newReceiptRef = $this->storeValidatedReceiptBytes($decodedReceiptBytes);
            }

            $res = (new PaymentConcernWorkflowService($this->pdo))->recordStudentResponse(
                $concernId,
                $student['student_id'],
                $message,
                $newReceiptRef
            );

            $this->recordConcernIdempotencyEvent($concernId, [
                'op' => $op,
                'scoped_key' => $scopedKey,
                'request_fingerprint' => $requestFingerprint,
                'previous_status' => (string) ($res['previous_status'] ?? 'Waiting for Student'),
                'workflow_status' => (string) ($res['workflow_status'] ?? 'Under Review'),
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($newReceiptRef !== null) {
                (new PrivateReceiptStorageService(null, $this->pdo))->discardNew($newReceiptRef);
            }
            throw $e;
        }

        return self::ok($caller, array_merge($res, ['idempotent_replay' => false]), 200);
    }

    public function getBilling(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $asOf = self::extractAsOfQuery($request);
        $summary = (new StudentBalanceReadModelService($this->pdo))
            ->studentAccountSummary($student['student_id'], $asOf);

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
        $asOf = self::extractAsOfQuery($request);
        $soa = (new StudentBalanceReadModelService($this->pdo))
            ->billingSummary($billingId, $asOf);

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
        $billingId = self::parsePositiveIntField($body, 'billing_id', 'INVALID_BILLING_ID', 'A valid billing_id is required.', true) ?? 0;
        if (array_key_exists('amount', $body) && $body['amount'] !== null && !is_string($body['amount']) && !is_int($body['amount'])) {
            throw new GatewayRouteException('INVALID_AMOUNT', 'Enter a positive DECIMAL amount with up to two decimal places.');
        }
        $amountRaw = isset($body['amount']) ? trim((string) $body['amount']) : '';
        $channel = trim(self::parseStringField($body, 'payment_channel', 'UNSUPPORTED_CHANNEL', 'Unsupported online payment channel.', 'QRPh'));
        $context = strtoupper(trim(self::parseStringField($body, 'allocation_context', 'INVALID_ALLOCATION_CONTEXT', 'Allocation context must be ENROLLMENT_PRIORITY or SPECIFIC_ITEM.', 'ENROLLMENT_PRIORITY')));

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

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'SELECT payment_id, payment_status FROM payments WHERE reference_number = ? AND student_id = ? LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([$reference, $student['student_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $this->pdo->rollBack();
                throw new GatewayRouteException('PAYMENT_INTENT_NOT_FOUND', 'Payment intent not found for this student.', 404);
            }
            if ((string) $row['payment_status'] === 'Verified') {
                $this->pdo->rollBack();
                throw new GatewayRouteException('PAYMENT_ALREADY_VERIFIED', 'A verified payment cannot be cancelled.', 409);
            }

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
            'payment_status' => $changed > 0 ? 'Cancelled' : (string) $row['payment_status'],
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
        $payload = self::buildAllowedConcernPayload($request->jsonBody());
        $res = (new PaymentConcernWorkflowService($this->pdo))->submitConcern(
            $student['student_id'],
            $student['student_number'],
            $payload
        );
        return self::ok($caller, self::projectStudentSafeConcernSubmission($res), 201);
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

    /**
     * Validates optional redirect URLs against STUDENT_PORTAL_URL (anti-open-redirect).
     */
    private function resolveSafeRedirectUrl(?string $candidate, string $referenceNumber, bool $isCancel): string
    {
        $portalUrl = trim((string) (getenv('STUDENT_PORTAL_URL') ?: ''));
        if ($portalUrl !== '') {
            $default = rtrim($portalUrl, '/') . '/payment/return.php?ref=' . rawurlencode($referenceNumber)
                . ($isCancel ? '&cancel=1' : '');
        } else {
            $base = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
            $default = $isCancel
                ? $base . '/modules/student-portal/pages/payment-history.php?cancel=1'
                : $base . '/modules/student-portal/pages/payment-success.php?ref=' . rawurlencode($referenceNumber);
        }

        if ($candidate === null || $candidate === '' || $portalUrl === '') {
            return $default;
        }
        // Reject ASCII control characters and backslashes to prevent header/parser confusion
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $candidate) === 1) {
            return $default;
        }

        $candParts = parse_url($candidate);
        $portalParts = parse_url($portalUrl);
        if (!is_array($candParts) || !is_array($portalParts)) {
            return $default;
        }
        if (isset($candParts['user']) || isset($candParts['pass'])) {
            return $default;
        }

        $candScheme = strtolower((string) ($candParts['scheme'] ?? ''));
        $candHost = strtolower((string) ($candParts['host'] ?? ''));
        $portalScheme = strtolower((string) ($portalParts['scheme'] ?? ''));
        $portalHost = strtolower((string) ($portalParts['host'] ?? ''));

        if ($candScheme === '' || $candHost === '' || $portalScheme === '' || $portalHost === '') {
            return $default;
        }

        $isLocalhost = in_array($candHost, ['localhost', '127.0.0.1', '[::1]'], true);
        if ($candScheme !== 'https' && !($candScheme === 'http' && $isLocalhost)) {
            return $default;
        }

        $candPort = $candParts['port'] ?? null;
        $portalPort = $portalParts['port'] ?? null;
        if ($candScheme !== $portalScheme || $candHost !== $portalHost || $candPort !== $portalPort) {
            return $default;
        }

        return $candidate;
    }

    /**
     * Looks up an existing student-owned checkout attempt by deterministic reference_number,
     * returning both the student-safe checkout payload and canonical replay comparison fields.
     *
     * @return array{
     *   billing_id:int,
     *   amount:string,
     *   payment_channel:string,
     *   allocation_context:string,
     *   billing_item_id:?int,
     *   checkout:array<string,mixed>
     * }|null
     */
    private function findCheckoutRecordByReference(string $referenceNumber, int $studentId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT payment_id, billing_id, reference_number, payment_channel, gateway_environment,
                    payment_status, amount, processing_fee, checkout_total, expires_at,
                    payment_intent_id, checkout_session_id, allocation_context, billing_item_id
             FROM payments
             WHERE reference_number = ? AND student_id = ?
             LIMIT 1'
        );
        $stmt->execute([$referenceNumber, $studentId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return null;
        }
        $normalizedAmount = self::normalizeDecimal((string) $existing['amount']);
        return [
            'billing_id' => (int) $existing['billing_id'],
            'amount' => $normalizedAmount,
            'payment_channel' => (string) $existing['payment_channel'],
            'allocation_context' => strtoupper(trim((string) ($existing['allocation_context'] ?? 'ENROLLMENT_PRIORITY'))) ?: 'ENROLLMENT_PRIORITY',
            'billing_item_id' => $existing['billing_item_id'] !== null ? (int) $existing['billing_item_id'] : null,
            'checkout' => [
                'payment_id' => (int) $existing['payment_id'],
                'billing_id' => (int) $existing['billing_id'],
                'reference_number' => (string) $existing['reference_number'],
                'payment_channel' => (string) $existing['payment_channel'],
                'gateway_environment' => (string) ($existing['gateway_environment'] ?? 'test'),
                'payment_status' => (string) $existing['payment_status'],
                'amount' => $normalizedAmount,
                'processing_fee' => $existing['processing_fee'] !== null
                    ? self::normalizeDecimal((string) $existing['processing_fee'])
                    : '0.00',
                'checkout_total' => $existing['checkout_total'] !== null
                    ? self::normalizeDecimal((string) $existing['checkout_total'])
                    : $normalizedAmount,
                'expires_at' => $existing['expires_at'] !== null ? (string) $existing['expires_at'] : null,
                'qr_image' => null,
                'checkout_url' => null,
                'payment_intent_id' => $existing['payment_intent_id'] !== null ? (string) $existing['payment_intent_id'] : null,
                'checkout_session_id' => $existing['checkout_session_id'] !== null ? (string) $existing['checkout_session_id'] : null,
            ],
        ];
    }

    /**
     * Verifies that an idempotent checkout replay matches all persisted request parameters
     * (exact integer centavos via PaymentMoney); throws 409 IDEMPOTENCY_CONFLICT on mismatch.
     *
     * @param array{billing_id:int,amount:string,payment_channel:string,allocation_context:string,billing_item_id:?int} $existingRecord
     */
    private static function assertCheckoutReplayMatches(
        array $existingRecord,
        int $billingId,
        ?PaymentMoney $amountMoney,
        string $channelLabel,
        string $allocationContext,
        ?int $billingItemId
    ): void {
        $existingCentavos = PaymentMoney::fromDecimalString($existingRecord['amount'], PaymentMoney::maxCentavosForDecimal(10, 2))->toCentavos();
        if (
            $existingRecord['billing_id'] !== $billingId
            || $amountMoney === null
            || $existingCentavos !== $amountMoney->toCentavos()
            || $existingRecord['payment_channel'] !== $channelLabel
            || $existingRecord['allocation_context'] !== $allocationContext
            || $existingRecord['billing_item_id'] !== $billingItemId
        ) {
            throw new GatewayRouteException(
                'IDEMPOTENCY_CONFLICT',
                'Idempotency-Key was already used for a checkout with different parameters.',
                409
            );
        }
    }

    /**
     * Looks up a previously recorded Student API idempotency timeline event scoped to the student.
     *
     * @return array{concern_id:int,metadata:array<string,mixed>}|null
     */
    private function findConcernIdempotencyRecord(int $studentId, string $scopedKey): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT e.concern_id, e.metadata_json
             FROM payment_concern_timeline_events e
             INNER JOIN payment_concerns pc ON pc.concern_id = e.concern_id
             WHERE pc.student_id = ?
               AND e.event_type = 'StudentApiIdempotency'
               AND JSON_UNQUOTE(JSON_EXTRACT(e.metadata_json, '$.scoped_key')) = ?
             LIMIT 1"
        );
        $stmt->execute([$studentId, $scopedKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $decoded = is_string($row['metadata_json'] ?? null) ? json_decode($row['metadata_json'], true) : [];
        return [
            'concern_id' => (int) $row['concern_id'],
            'metadata' => is_array($decoded) ? $decoded : [],
        ];
    }

    /**
     * Appends an internal Student API idempotency marker row into `payment_concern_timeline_events`
     * (excluded from student-visible timelines by `projectStudentSafeTimeline()`).
     *
     * @param array<string,mixed> $metadata
     */
    private function recordConcernIdempotencyEvent(int $concernId, array $metadata): void
    {
        $this->pdo->prepare(
            "INSERT INTO payment_concern_timeline_events (
                concern_id, event_type, actor_user_id, actor_role, previous_status, new_status, summary, metadata_json
             ) VALUES (?, 'StudentApiIdempotency', NULL, 'student_api', NULL, NULL, 'Student API idempotency key recorded.', ?)"
        )->execute([
            $concernId,
            json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * Reconstructs the strictly student-safe concern submission payload for idempotent replays.
     *
     * @return array<string,mixed>
     */
    private function loadStudentSafeConcernSubmission(int $concernId, int $studentId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT pcw.concern_id, pcw.student_number_snapshot AS student_number,
                    pcw.concern_category, pcw.workflow_status, pc.ocr_status,
                    pcw.is_duplicate_flagged, pcw.queued_at, sla.sla_due_at
             FROM payment_concern_workflows pcw
             INNER JOIN payment_concerns pc ON pc.concern_id = pcw.concern_id
             LEFT JOIN payment_concern_sla_tracking sla ON sla.concern_id = pcw.concern_id
             WHERE pcw.concern_id = ? AND pc.student_id = ?
             LIMIT 1"
        );
        $stmt->execute([$concernId, $studentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new GatewayRouteException('CONCERN_NOT_FOUND', 'Payment concern not found.', 404);
        }
        return self::projectStudentSafeConcernSubmission($row);
    }

    /**
     * Marks a newly created Pending attempt as Failed via Ledger when provider initialization fails,
     * ensuring the failed attempt never blocks subsequent retries.
     */
    private function markCheckoutInitFailed(int $paymentId, string $remarks): void
    {
        try {
            if (!$this->pdo->inTransaction()) {
                $this->pdo->beginTransaction();
            }
            (new InProcessPaymentLedger($this->pdo))->changePendingStatus(new PendingStatusChangeCommand(
                change: PendingStatusChangeCommand::MARK_INIT_FAILED,
                paymentId: $paymentId,
                remarks: $remarks
            ));
            $this->pdo->commit();
        } catch (Throwable) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
    }

    private function bestEffortExpireCheckoutSession(?string $checkoutSessionId): void
    {
        if ($checkoutSessionId === null || $this->payMongoCheckoutFactory !== null) {
            return;
        }
        if (!preg_match('/^cs_[A-Za-z0-9]+$/', $checkoutSessionId)) {
            return;
        }
        try {
            (new PayMongoService())->expireCheckoutSession($checkoutSessionId);
        } catch (Throwable) {
        }
    }

    /**
     * Builds an explicit allowlisted concern submission payload with strict scalar guards
     * (blocks mass-assignment of internal workflow flags and PHP array-to-string warnings).
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private static function buildAllowedConcernPayload(array $body): array
    {
        $aubKey = array_key_exists('aub_reference', $body) ? 'aub_reference' : 'claimed_aub_reference';
        $dateKey = array_key_exists('payment_date', $body) ? 'payment_date' : 'claimed_payment_date';
        $descKey = array_key_exists('description', $body) ? 'description' : 'student_remarks';

        if (array_key_exists('claimed_amount', $body) && $body['claimed_amount'] !== null && !is_string($body['claimed_amount']) && !is_int($body['claimed_amount'])) {
            throw new GatewayRouteException('INVALID_REQUEST_FIELD', 'claimed_amount must be a numeric decimal string.', 422);
        }

        return [
            'concern_category' => self::parseStringField($body, 'concern_category', 'INVALID_REQUEST_FIELD', 'concern_category must be a string.'),
            'hellomoney_reference' => self::parseStringField($body, 'hellomoney_reference', 'INVALID_REQUEST_FIELD', 'hellomoney_reference must be a string.'),
            'aub_reference' => self::parseStringField($body, $aubKey, 'INVALID_REQUEST_FIELD', 'aub_reference must be a string.'),
            'payment_date' => self::parseStringField($body, $dateKey, 'INVALID_REQUEST_FIELD', 'payment_date must be a string.'),
            'claimed_amount' => isset($body['claimed_amount']) ? (string) $body['claimed_amount'] : '',
            'description' => self::parseStringField($body, $descKey, 'INVALID_REQUEST_FIELD', 'description must be a string.'),
        ];
    }

    private static function extractAsOfQuery(GatewayHttpRequest $request): ?string
    {
        if (!array_key_exists('as_of', $request->query) || $request->query['as_of'] === null) {
            return null;
        }
        if (!is_string($request->query['as_of'])) {
            throw new GatewayRouteException('AS_OF_DATE_INVALID', 'Invalid as_of query parameter; expected YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.', 422);
        }
        $trimmed = trim($request->query['as_of']);
        return $trimmed !== '' ? $trimmed : null;
    }

    /** @param array<string,mixed> $body */
    private static function parsePositiveIntField(
        array $body,
        string $key,
        string $errorCode,
        string $message,
        bool $allowMissingAsNull
    ): ?int {
        if (!array_key_exists($key, $body) || $body[$key] === null || $body[$key] === '') {
            return $allowMissingAsNull ? null : null;
        }
        $val = $body[$key];
        if (is_int($val)) {
            if ($val > 0) {
                return $val;
            }
            throw new GatewayRouteException($errorCode, $message, 422);
        }
        if (is_string($val)) {
            $trimmed = trim($val);
            if ($trimmed === '') {
                return null;
            }
            if (ctype_digit($trimmed) && (int) $trimmed > 0) {
                return (int) $trimmed;
            }
        }
        throw new GatewayRouteException($errorCode, $message, 422);
    }

    /** @param array<string,mixed> $body */
    private static function parseStringField(
        array $body,
        string $key,
        string $errorCode,
        string $message,
        string $default = ''
    ): string {
        if (!array_key_exists($key, $body) || $body[$key] === null) {
            return $default;
        }
        if (!is_string($body[$key])) {
            throw new GatewayRouteException($errorCode, $message, 422);
        }
        return $body[$key];
    }

    /** @param array<string,mixed> $body */
    private static function parseOptionalStringField(
        array $body,
        string $key,
        string $errorCode,
        string $message
    ): ?string {
        if (!array_key_exists($key, $body) || $body[$key] === null) {
            return null;
        }
        if (!is_string($body[$key])) {
            throw new GatewayRouteException($errorCode, $message, 422);
        }
        $trimmed = trim($body[$key]);
        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Projects concern submission output to strictly student-safe fields
     * (never leaks related_duplicate_concern_ids, assigned_staff_id, or assignment_type).
     *
     * @param array<string,mixed> $res
     * @return array<string,mixed>
     */
    private static function projectStudentSafeConcernSubmission(array $res): array
    {
        return [
            'concern_id' => (int) ($res['concern_id'] ?? 0),
            'student_number' => (string) ($res['student_number'] ?? ''),
            'concern_category' => (string) ($res['concern_category'] ?? ''),
            'workflow_status' => (string) ($res['workflow_status'] ?? 'Submitted'),
            'ocr_status' => (string) ($res['ocr_status'] ?? 'Not Scanned'),
            'is_duplicate_flagged' => (bool) ($res['is_duplicate_flagged'] ?? false),
            'sla_due_at' => (string) ($res['sla_due_at'] ?? ''),
            'queued_at' => isset($res['queued_at']) && $res['queued_at'] !== null ? (string) $res['queued_at'] : null,
        ];
    }

    /**
     * Initiates PayMongo QR Ph Payment Intent or Hosted Checkout Session (or uses injected factory in tests).
     *
     * @return array{payment_intent_id:?string,payment_method_id:?string,checkout_session_id:?string,qr_image:?string,checkout_url:?string}
     */
    private function initiatePayMongoCheckout(
        string $channel,
        string $checkoutTotal,
        string $description,
        string $referenceNumber,
        string $successUrl,
        string $cancelUrl,
        int $qrExpirySeconds
    ): array {
        if ($this->payMongoCheckoutFactory !== null) {
            return ($this->payMongoCheckoutFactory)(
                $channel,
                $checkoutTotal,
                $description,
                $referenceNumber,
                $successUrl,
                $cancelUrl,
                $qrExpirySeconds
            );
        }

        $payMongo = new PayMongoService();
        if ($channel !== 'qrph') {
            $payMongoType = ['maya' => 'paymaya'][$channel] ?? $channel;
            $session = $payMongo->createCheckoutSession(
                $checkoutTotal,
                $description,
                $referenceNumber,
                $successUrl,
                $cancelUrl,
                [$payMongoType],
                $referenceNumber
            );
            $sessionId = (string) ($session['data']['id'] ?? '');
            $checkoutUrl = (string) ($session['data']['attributes']['checkout_url'] ?? '');
            $checkoutUrlParts = $checkoutUrl !== '' ? parse_url($checkoutUrl) : false;
            if ($sessionId === '' || !is_array($checkoutUrlParts)
                || strtolower((string) ($checkoutUrlParts['scheme'] ?? '')) !== 'https'
                || strtolower((string) ($checkoutUrlParts['host'] ?? '')) !== 'checkout.paymongo.com') {
                if (preg_match('/^cs_[A-Za-z0-9]+$/', $sessionId)) {
                    try {
                        $payMongo->expireCheckoutSession($sessionId);
                    } catch (Throwable) {
                    }
                }
                throw new RuntimeException('PayMongo returned an invalid checkout session.');
            }
            $sessionIntentId = $session['data']['attributes']['payment_intent']['id']
                ?? $session['data']['attributes']['payment_intent_id']
                ?? null;

            return [
                'checkout_session_id' => $sessionId,
                'payment_intent_id' => is_string($sessionIntentId) && $sessionIntentId !== '' ? $sessionIntentId : null,
                'payment_method_id' => null,
                'qr_image' => null,
                'checkout_url' => $checkoutUrl,
            ];
        }

        $intentRes = $payMongo->createPaymentIntent(
            $checkoutTotal,
            $description,
            ['reference_number' => $referenceNumber],
            $referenceNumber
        );
        $paymentIntentId = (string) ($intentRes['data']['id'] ?? '');
        $clientKey = (string) ($intentRes['data']['attributes']['client_key'] ?? '');
        if ($paymentIntentId === '' || $clientKey === '') {
            throw new RuntimeException('Failed to generate Payment Intent from PayMongo.');
        }

        $methodRes = $payMongo->createQrPaymentMethod($qrExpirySeconds);
        $paymentMethodId = (string) ($methodRes['data']['id'] ?? '');
        if ($paymentMethodId === '') {
            throw new RuntimeException('Failed to create QR Ph Payment Method.');
        }

        $attachRes = $payMongo->attachPaymentIntent($paymentIntentId, $paymentMethodId, $clientKey);
        $qrImage = (string) ($attachRes['data']['attributes']['next_action']['code']['image_url'] ?? '');
        if ($qrImage === '') {
            throw new RuntimeException('Failed to retrieve QR image from PayMongo attachment response.');
        }

        return [
            'payment_intent_id' => $paymentIntentId,
            'payment_method_id' => $paymentMethodId,
            'checkout_session_id' => null,
            'qr_image' => $qrImage,
            'checkout_url' => null,
        ];
    }

    /**
     * Decodes and size-checks a base64 receipt attachment in memory (zero DB writes yet,
     * allowing idempotency checks to run before storing any blob).
     *
     * @param mixed $attachment
     */
    private static function decodeBase64ReceiptAttachment(mixed $attachment): string
    {
        if (!is_array($attachment)) {
            throw new GatewayRouteException('INVALID_RECEIPT_ATTACHMENT', 'receipt_attachment must be an object with filename and content_base64.', 422);
        }
        $rawBase64 = $attachment['content_base64'] ?? null;
        if (!is_string($rawBase64) || trim($rawBase64) === '') {
            throw new GatewayRouteException('INVALID_RECEIPT_ATTACHMENT', 'receipt_attachment.content_base64 is required.', 422);
        }

        // Pre-decode base64 length bound (prevents unbounded decode allocation)
        $compact = preg_replace('/[\r\n\t ]+/', '', $rawBase64);
        if (!is_string($compact) || $compact === '') {
            throw new GatewayRouteException('INVALID_RECEIPT_ATTACHMENT', 'Receipt attachment is not valid base64 content.', 422);
        }
        if (strlen($compact) > self::MAX_RECEIPT_BASE64_LEN) {
            throw new GatewayRouteException('RECEIPT_TOO_LARGE', 'Receipt attachment must not exceed 5 MB.', 422);
        }

        $decoded = base64_decode($compact, true);
        if ($decoded === false || strlen($decoded) === 0) {
            throw new GatewayRouteException('INVALID_RECEIPT_ATTACHMENT', 'Receipt attachment is not valid base64 content.', 422);
        }
        if (strlen($decoded) > self::MAX_RECEIPT_BYTES) {
            throw new GatewayRouteException('RECEIPT_TOO_LARGE', 'Receipt attachment must not exceed 5 MB.', 422);
        }

        return $decoded;
    }

    /**
     * Validates raw receipt bytes against the canonical PrivateReceiptStorageService policy
     * (JPEG/PNG/WebP images, max 5 MB) and persists exclusively via PrivateReceiptStorageService::storeBytes().
     */
    private function storeValidatedReceiptBytes(string $decoded): string
    {
        try {
            return (new PrivateReceiptStorageService(null, $this->pdo))->storeBytes($decoded);
        } catch (ReceiptStorageException $e) {
            throw match ($e->getMessage()) {
                'RECEIPT_SIZE_INVALID' => new GatewayRouteException('RECEIPT_TOO_LARGE', 'Receipt attachment must not exceed 5 MB.', 422),
                'RECEIPT_TYPE_INVALID' => new GatewayRouteException('UNSUPPORTED_RECEIPT_TYPE', 'Receipt attachment must be a valid JPEG, PNG, or WebP image.', 422),
                'RECEIPT_IMAGE_INVALID' => new GatewayRouteException('INVALID_RECEIPT_ATTACHMENT', 'Image receipt attachment is corrupted or invalid.', 422),
                default => new GatewayRouteException('RECEIPT_STORAGE_UNAVAILABLE', 'Private receipt storage is temporarily unavailable.', 503),
            };
        }
    }

    /**
     * Returns student-safe receipt metadata without exposing raw storage paths or DB file IDs.
     *
     * @return array{has_receipt:bool,file_name:?string,mime_type:?string,file_size:?int}
     */
    private function loadSafeReceiptMetadata(int $concernId, string $receiptPath): array
    {
        $clean = trim($receiptPath);
        if ($clean === '') {
            return ['has_receipt' => false, 'file_name' => null, 'mime_type' => null, 'file_size' => null];
        }

        if (str_starts_with($clean, PrivateReceiptStorageService::DB_PREFIX) && $this->tableExists('payment_receipt_files')) {
            $fileId = substr($clean, strlen(PrivateReceiptStorageService::DB_PREFIX));
            if (preg_match('/^[a-f0-9]{48}$/', $fileId)) {
                $stmt = $this->pdo->prepare('SELECT mime_type, byte_size FROM payment_receipt_files WHERE file_id = ? LIMIT 1');
                $stmt->execute([$fileId]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    $mime = (string) $row['mime_type'];
                    $ext = self::ALLOWED_RECEIPT_MIMES[$mime] ?? 'bin';
                    return [
                        'has_receipt' => true,
                        'file_name' => 'receipt_' . $concernId . '.' . $ext,
                        'mime_type' => $mime,
                        'file_size' => (int) $row['byte_size'],
                    ];
                }
            }
        }

        return [
            'has_receipt' => true,
            'file_name' => 'receipt_' . $concernId,
            'mime_type' => null,
            'file_size' => null,
        ];
    }

    /**
     * Filters concern timeline events to student-safe milestones, officer info requests,
     * student replies, and resolution/rejection outcomes.
     *
     * @param list<array<string,mixed>> $rawTimeline
     * @return array{0:list<array<string,mixed>>,1:?array{message:string,requested_at:string}}
     */
    private function projectStudentSafeTimeline(array $rawTimeline): array
    {
        $safe = [];
        $latestOfficerRequest = null;

        foreach ($rawTimeline as $ev) {
            $type = (string) ($ev['event_type'] ?? '');
            $meta = [];
            if (isset($ev['metadata_json']) && is_string($ev['metadata_json']) && $ev['metadata_json'] !== '') {
                $decoded = json_decode($ev['metadata_json'], true);
                if (is_array($decoded)) {
                    $meta = $decoded;
                }
            }

            $entry = match ($type) {
                'CONCERN_SUBMITTED' => [
                    'event_type' => $type,
                    'actor' => 'student',
                    'status' => (string) ($ev['new_status'] ?? 'Submitted'),
                    'summary' => 'Payment concern submitted.',
                    'message' => null,
                    'created_at' => (string) ($ev['created_at'] ?? ''),
                ],
                'AUTO_ASSIGNED' => [
                    'event_type' => $type,
                    'actor' => 'system',
                    'status' => (string) ($ev['new_status'] ?? 'Under Review'),
                    'summary' => 'Assigned to Accounting for review.',
                    'message' => null,
                    'created_at' => (string) ($ev['created_at'] ?? ''),
                ],
                'QUEUED_UNASSIGNED' => [
                    'event_type' => $type,
                    'actor' => 'system',
                    'status' => (string) ($ev['new_status'] ?? 'Submitted'),
                    'summary' => 'Queued for Accounting review.',
                    'message' => null,
                    'created_at' => (string) ($ev['created_at'] ?? ''),
                ],
                'INFORMATION_REQUESTED' => [
                    'event_type' => $type,
                    'actor' => 'accounting',
                    'status' => 'Waiting for Student',
                    'summary' => 'Accounting requested additional information.',
                    'message' => isset($meta['message_to_student']) ? (string) $meta['message_to_student'] : (string) ($ev['summary'] ?? ''),
                    'created_at' => (string) ($ev['created_at'] ?? ''),
                ],
                'STUDENT_RESPONDED' => [
                    'event_type' => $type,
                    'actor' => 'student',
                    'status' => (string) ($ev['new_status'] ?? 'Under Review'),
                    'summary' => 'Student submitted a reply.',
                    'message' => isset($meta['response']) ? (string) $meta['response'] : null,
                    'created_at' => (string) ($ev['created_at'] ?? ''),
                ],
                'WAITING_FOR_BANK_VERIFICATION' => [
                    'event_type' => $type,
                    'actor' => 'accounting',
                    'status' => 'Waiting for Bank Verification',
                    'summary' => 'Pending bank statement verification.',
                    'message' => null,
                    'created_at' => (string) ($ev['created_at'] ?? ''),
                ],
                'APPLIED_TO_BILLING' => [
                    'event_type' => $type,
                    'actor' => 'accounting',
                    'status' => (string) ($ev['new_status'] ?? 'Under Review'),
                    'summary' => 'Verified payment was applied to your billing.',
                    'message' => null,
                    'created_at' => (string) ($ev['created_at'] ?? ''),
                ],
                'CONCERN_RESOLVED' => [
                    'event_type' => $type,
                    'actor' => 'accounting',
                    'status' => 'Resolved',
                    'summary' => 'Payment concern resolved.',
                    'message' => isset($meta['resolution_summary']) ? (string) $meta['resolution_summary'] : null,
                    'created_at' => (string) ($ev['created_at'] ?? ''),
                ],
                'CONCERN_REJECTED' => [
                    'event_type' => $type,
                    'actor' => 'accounting',
                    'status' => 'Rejected',
                    'summary' => 'Payment concern rejected.',
                    'message' => isset($meta['rejection_reason']) ? (string) $meta['rejection_reason'] : null,
                    'created_at' => (string) ($ev['created_at'] ?? ''),
                ],
                'CONCERN_REOPENED' => [
                    'event_type' => $type,
                    'actor' => 'accounting',
                    'status' => 'Under Review',
                    'summary' => 'Payment concern reopened for further review.',
                    'message' => null,
                    'created_at' => (string) ($ev['created_at'] ?? ''),
                ],
                default => null,
            };

            if ($entry === null) {
                continue;
            }
            $safe[] = $entry;
            if ($type === 'INFORMATION_REQUESTED') {
                $latestOfficerRequest = [
                    'message' => (string) ($entry['message'] ?? ''),
                    'requested_at' => (string) $entry['created_at'],
                ];
            }
        }

        return [$safe, $latestOfficerRequest];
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
     * Enriches SOA / term items with additive fee category, section bucket (`tuition` | `miscellaneous` | `supplementary`),
     * source_context, online_payable flag, billing_date, and last_payment_date for Student Portal SOA grouping.
     * Strictly additive — preserves all existing item keys with zero PHP float math.
     *
     * @param array<string,mixed> $term
     * @return array<string,mixed>
     */
    private function enrichSoaTermItems(array $term): array
    {
        $items = (array) ($term['items'] ?? []);
        if ($items === []) {
            return $term;
        }

        $billingId = (int) ($term['billing_id'] ?? 0);
        $billingCreatedAt = (string) ($term['created_at'] ?? '');
        $hasGroups = $this->tableExists('fee_catalog_groups');
        $hasCats = $this->tableExists('fee_categories');
        $hasGroupCol = $this->columnExists('fees', 'fee_catalog_group_id');

        $metaByItem = [];
        if ($billingId > 0) {
            $select = 'bi.billing_item_id, bi.source_context, bi.added_at, f.category_id, f.fee_code';
            $joins = 'LEFT JOIN fees f ON f.fee_id = bi.fee_id';
            if ($hasGroups && $hasGroupCol) {
                $select .= ', g.category_code, g.group_code, g.group_name';
                $joins .= ' LEFT JOIN fee_catalog_groups g ON g.fee_catalog_group_id = f.fee_catalog_group_id';
            }
            if ($hasCats) {
                $select .= ', fc.category_name';
                $joins .= ' LEFT JOIN fee_categories fc ON fc.category_id = f.category_id';
            }
            $st = $this->pdo->prepare("SELECT {$select} FROM billing_items bi {$joins} WHERE bi.billing_id = ?");
            $st->execute([$billingId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $metaByItem[(int) $r['billing_item_id']] = $r;
            }
        }

        $lastPayDateByItem = [];
        if ($billingId > 0 && $this->tableExists('payment_allocations')) {
            $official = PaymentReportingScope::officialCondition('p');
            $pSt = $this->pdo->prepare(
                "SELECT pa.billing_item_id, MAX(COALESCE(p.verified_at, p.payment_date, p.created_at)) AS last_paid_at
                 FROM payment_allocations pa
                 JOIN payments p ON p.payment_id = pa.payment_id
                 WHERE p.billing_id = ? AND {$official}
                 GROUP BY pa.billing_item_id"
            );
            $pSt->execute([$billingId]);
            foreach ($pSt->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                $lastPayDateByItem[(int) $pr['billing_item_id']] = $pr['last_paid_at'] !== null ? (string) $pr['last_paid_at'] : null;
            }
        }

        $miscKeywords = ['MISC', 'REGISTRATION', 'LIBRARY', 'ATHLETIC', 'MEDICAL', 'DENTAL', 'CULTURAL', 'GUIDANCE', 'ENERGY', 'INTERNET', 'INSURANCE', 'COMMUNITY EXTENSION', 'SMS360', 'STUDENT DEVELOPMENT'];
        foreach ($items as &$item) {
            $iid = (int) ($item['billing_item_id'] ?? 0);
            $m = $metaByItem[$iid] ?? [];
            $feeName = (string) ($item['fee_name'] ?? '');
            $feeUpper = strtoupper($feeName);
            $catId = isset($m['category_id']) ? (int) $m['category_id'] : 0;
            $catName = trim((string) ($m['category_name'] ?? ''));
            $groupName = trim((string) ($m['group_name'] ?? ''));
            $catCodeRaw = strtoupper(trim((string) ($m['category_code'] ?? '')));
            $sourceContext = trim((string) ($m['source_context'] ?? ''));

            $isTuition = ($catId === 1)
                || $catCodeRaw === 'ACADEMIC'
                || str_contains(strtoupper($catName), 'TUITION')
                || str_contains(strtoupper($groupName), 'TUITION')
                || str_contains($feeUpper, 'TUITION');

            $categoryCode = $isTuition ? 'ACADEMIC' : 'NON_ACADEMIC';
            if ($isTuition) {
                $bucket = 'tuition';
                $resolvedGroup = $groupName !== '' ? $groupName : ($catName !== '' ? $catName : 'Tuition & Academic Fees');
            } else {
                $hay = strtoupper($groupName . ' ' . $catName . ' ' . $feeName);
                $isMisc = false;
                foreach ($miscKeywords as $kw) {
                    if (str_contains($hay, $kw)) {
                        $isMisc = true;
                        break;
                    }
                }
                $isSuppContext = $sourceContext !== '' && !in_array($sourceContext, ['Enrollment Assessment', 'Enrollment'], true);
                if ($isMisc && !$isSuppContext && !str_contains($hay, 'SUPP') && !str_contains($hay, 'CRAD') && !str_contains($hay, 'RESEARCH') && !str_contains($hay, 'RFID') && !str_contains($hay, 'SSC') && !str_contains($hay, 'LABORATORY')) {
                    $bucket = 'miscellaneous';
                    $resolvedGroup = $groupName !== '' ? $groupName : ($catName !== '' ? $catName : 'Miscellaneous Fees');
                } else {
                    $bucket = 'supplementary';
                    $resolvedGroup = $groupName !== '' ? $groupName : ($catName !== '' ? $catName : 'Supplementary Fees');
                }
            }

            $item['category_code'] = $categoryCode;
            $item['group_name'] = $resolvedGroup;
            $item['section_bucket'] = $bucket;
            $item['source_context'] = $sourceContext !== '' ? $sourceContext : 'Enrollment Assessment';
            $item['online_payable'] = !$isTuition;
            $item['billing_date'] = !empty($m['added_at']) ? (string) $m['added_at'] : ($billingCreatedAt !== '' ? $billingCreatedAt : null);
            $item['last_payment_date'] = $lastPayDateByItem[$iid] ?? null;
        }
        unset($item);

        $term['items'] = $items;
        return $term;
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
