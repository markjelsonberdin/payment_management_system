<?php
declare(strict_types=1);

require_once __DIR__ . '/ServiceGatewayMiddleware.php';
require_once dirname(__DIR__) . '/PaymentMoney.php';
require_once dirname(__DIR__) . '/StudentBalanceReadModelService.php';
require_once dirname(__DIR__) . '/FeeSchedulePublishedReader.php';
require_once dirname(__DIR__) . '/BillingTermActivityReader.php';
require_once dirname(__DIR__) . '/PaymentTermCloseBlockerReader.php';
require_once dirname(__DIR__) . '/ServiceSettingsRepository.php';
require_once dirname(__DIR__) . '/PaymentConcernWorkflowService.php';
require_once dirname(__DIR__) . '/outbox/ServiceEventOutbox.php';
require_once dirname(__DIR__) . '/ledger/InProcessPaymentLedger.php';

/**
 * Phase 4B (S0-4 / S0-7 Slice 2): Strangler API Gateway Router for `/api/v1` and `/internal/v1`.
 *
 * Architectural guarantees:
 * - Every route requires an explicit HMAC-SHA256 verified caller & exact scope from EnvServiceKeyStore::KNOWN_SCOPES.
 * - Student endpoints (`/api/v1/me/...`) resolve student identity strictly from signed `X-Student-Ref` (never path IDs).
 * - Zero PHP floating-point arithmetic: all financial figures are exact DECIMAL strings + integer centavos.
 * - Closes V-07: SMS2 Core reads/marks notifications over `/api/v1/notifications` instead of direct Payment DB SQL.
 * - Internal routes mirror in-process PHP interfaces (`PublishedFeeScheduleReader`, `TermActivityReader`,
 *   `TermCloseBlockerReader`, `PaymentLedgerPosting`) with identical contract payloads.
 */
final class StranglerGatewayRouter
{
    private const MAX_CENTAVOS = 999999999999;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware
    ) {}

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        $method = strtoupper($request->method);
        $path = rtrim($request->path(), '/') ?: '/';
        $correlationId = (string) ($request->headers['X-Correlation-Id'] ?? $request->headers['x-correlation-id'] ?? '');

        try {
            // =================================================================
            // /api/v1 — External Cross-Group REST API
            // =================================================================

            // Student Portal: GET /api/v1/me/billing
            if ($method === 'GET' && $path === '/api/v1/me/billing') {
                $caller = $this->middleware->authenticate($request, 'student:self');
                return $this->handleStudentBilling($caller, $request);
            }

            // Student Portal: GET /api/v1/me/billing/{termId}/soa
            if ($method === 'GET' && preg_match('#^/api/v1/me/billing/(\d+)/soa$#', $path, $m)) {
                $caller = $this->middleware->authenticate($request, 'student:self');
                return $this->handleStudentTermSoa($caller, (int) $m[1], $request);
            }

            // Student Portal: GET /api/v1/me/payments
            if ($method === 'GET' && $path === '/api/v1/me/payments') {
                $caller = $this->middleware->authenticate($request, 'student:self');
                return $this->handleStudentPayments($caller);
            }

            // Student Portal: POST /api/v1/me/payment-intents
            if ($method === 'POST' && $path === '/api/v1/me/payment-intents') {
                $caller = $this->middleware->authenticate($request, 'student:self');
                return $this->handleCreatePaymentIntent($caller, $request);
            }

            // Student Portal: POST /api/v1/me/payment-intents/{ref}/cancel
            if ($method === 'POST' && preg_match('#^/api/v1/me/payment-intents/([A-Za-z0-9._:-]{1,100})/cancel$#', $path, $m)) {
                $caller = $this->middleware->authenticate($request, 'student:self');
                return $this->handleCancelPaymentIntent($caller, $m[1]);
            }

            // Student Portal: POST /api/v1/me/payment-intents/{ref}/resume
            if ($method === 'POST' && preg_match('#^/api/v1/me/payment-intents/([A-Za-z0-9._:-]{1,100})/resume$#', $path, $m)) {
                $caller = $this->middleware->authenticate($request, 'student:self');
                return $this->handleResumePaymentIntent($caller, $m[1]);
            }

            // Student Portal: GET /api/v1/me/payment-concerns
            if ($method === 'GET' && $path === '/api/v1/me/payment-concerns') {
                $caller = $this->middleware->authenticate($request, 'student:self');
                return $this->handleListStudentConcerns($caller);
            }

            // Student Portal: POST /api/v1/me/payment-concerns
            if ($method === 'POST' && $path === '/api/v1/me/payment-concerns') {
                $caller = $this->middleware->authenticate($request, 'student:self');
                return $this->handleSubmitStudentConcern($caller, $request);
            }

            // Registrar: GET /api/v1/registrar/students/{studentRef}/financial-clearance
            if ($method === 'GET' && preg_match('#^/api/v1/registrar/students/([A-Za-z0-9-]{1,32})/financial-clearance$#', $path, $m)) {
                $caller = $this->middleware->authenticate($request, 'billing:students:read');
                return $this->handleRegistrarClearance($caller, $m[1]);
            }

            // Registrar: POST /api/v1/registrar/students/sync
            if ($method === 'POST' && $path === '/api/v1/registrar/students/sync') {
                $caller = $this->middleware->authenticate($request, 'enrollment:events:write');
                return $this->handleRegistrarStudentSync($caller, $request);
            }

            // Enrollment: POST /api/v1/enrollment/payment-step-events
            if ($method === 'POST' && $path === '/api/v1/enrollment/payment-step-events') {
                $caller = $this->middleware->authenticate($request, 'enrollment:events:write');
                return $this->handleEnrollmentStepEvent($caller, $request);
            }

            // SMS2 Core (Closes V-07): GET /api/v1/notifications
            if ($method === 'GET' && $path === '/api/v1/notifications') {
                $caller = $this->middleware->authenticate($request, 'notifications:read');
                return $this->handleGetNotifications($caller, $request);
            }

            // SMS2 Core (Closes V-07): POST /api/v1/notifications/read
            if ($method === 'POST' && $path === '/api/v1/notifications/read') {
                $caller = $this->middleware->authenticate($request, 'notifications:read');
                return $this->handleMarkNotificationsRead($caller, $request);
            }

            // =================================================================
            // /internal/v1 — Service-to-Service HTTP Contracts
            // =================================================================

            // Fee Catalogue: GET /internal/v1/terms/{termId}/published-fee-schedule
            if ($method === 'GET' && preg_match('#^/internal/v1/terms/(\d+)/published-fee-schedule$#', $path, $m)) {
                $caller = $this->middleware->authenticate($request, 'fee-catalogue:read');
                return $this->handleInternalPublishedSchedule($caller, (int) $m[1]);
            }

            // Fee Policy: GET /internal/v1/fee-policy
            if ($method === 'GET' && $path === '/internal/v1/fee-policy') {
                $caller = $this->middleware->authenticate($request, 'fee-catalogue:fee-policy:read');
                return $this->handleInternalFeePolicy($caller);
            }

            // School Sales Catalog: GET /internal/v1/school-sales/catalog
            if ($method === 'GET' && $path === '/internal/v1/school-sales/catalog') {
                $caller = $this->middleware->authenticate($request, 'fee-catalogue:school-sales:read');
                return $this->handleInternalSchoolSalesCatalog($caller);
            }

            // Billing Term Activity: GET /internal/v1/billing/term-activity
            if ($method === 'GET' && $path === '/internal/v1/billing/term-activity') {
                $caller = $this->middleware->authenticate($request, 'billing:term-activity:read');
                return $this->handleInternalTermActivity($caller, $request);
            }

            // Billing Student Balance: GET /internal/v1/billing/students/{studentRef}/balance
            if ($method === 'GET' && preg_match('#^/internal/v1/billing/students/([A-Za-z0-9-]{1,32})/balance$#', $path, $m)) {
                $caller = $this->middleware->authenticate($request, 'billing:balance:read');
                return $this->handleInternalStudentBalance($caller, $m[1], $request);
            }

            // Ledger Close Blockers: POST /internal/v1/ledger/close-blockers
            if ($method === 'POST' && $path === '/internal/v1/ledger/close-blockers') {
                $caller = $this->middleware->authenticate($request, 'ledger:close-blockers:read');
                return $this->handleInternalCloseBlockers($caller, $request);
            }

            // Ledger Pending Status Change: POST /internal/v1/ledger/pending-status
            if ($method === 'POST' && $path === '/internal/v1/ledger/pending-status') {
                $caller = $this->middleware->authenticate($request, 'ledger:pending-status:write');
                return $this->handleInternalPendingStatus($caller, $request);
            }

            // Ledger Posted Payment Read: GET /internal/v1/ledger/posted-payments/{paymentId}
            if ($method === 'GET' && preg_match('#^/internal/v1/ledger/posted-payments/(\d+)$#', $path, $m)) {
                $caller = $this->middleware->authenticate($request, 'ledger:posted-payments:read');
                return $this->handleInternalPostedPayment($caller, (int) $m[1]);
            }

            return $this->error(404, 'ROUTE_NOT_FOUND', 'The requested gateway endpoint does not exist.', $correlationId);
        } catch (ServiceAuthException $e) {
            error_log('Gateway auth failure [' . $e->errorCode . ']: ' . $e->reason);
            return $this->error($e->httpStatus, $e->errorCode, $this->safeAuthMessage($e->errorCode), $correlationId);
        } catch (GatewayRouteException $e) {
            return $this->error($e->httpStatus, $e->errorCode, $e->getMessage(), $correlationId);
        } catch (PublishedFeeScheduleException $e) {
            $status = $e->errorCode === PublishedFeeScheduleException::TERM_NOT_FOUND ? 404 : 422;
            return $this->error($status, $e->errorCode, $e->getMessage(), $correlationId);
        } catch (PaymentConcernWorkflowException $e) {
            return $this->error($e->httpStatus, $e->errorCode, $e->getMessage(), $correlationId);
        } catch (LedgerPostingException $e) {
            return $this->error($e->httpStatus, $e->errorCode, $e->getMessage(), $correlationId);
        } catch (Throwable $e) {
            error_log('Gateway unexpected error [' . get_class($e) . ']: ' . $e->getMessage());
            return $this->error(500, 'INTERNAL_GATEWAY_ERROR', 'Unable to process the gateway request.', $correlationId);
        }
    }

    // =========================================================================
    // External /api/v1 Handlers
    // =========================================================================

    private function handleStudentBilling(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $asOf = isset($request->query['as_of']) ? trim((string) $request->query['as_of']) : null;
        $summary = (new StudentBalanceReadModelService($this->pdo))
            ->studentAccountSummary($student['student_id'], $asOf !== '' ? $asOf : null);

        return $this->ok($caller, [
            'student_number' => $student['student_number'],
            'full_name' => $student['full_name'],
            'account_summary' => $summary,
        ]);
    }

    private function handleStudentTermSoa(VerifiedServiceCaller $caller, int $termId, GatewayHttpRequest $request): GatewayHttpResponse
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

        return $this->ok($caller, [
            'student_number' => $student['student_number'],
            'academic_term_id' => $termId,
            'soa' => $soa,
        ]);
    }

    private function handleStudentPayments(VerifiedServiceCaller $caller): GatewayHttpResponse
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
        return $this->ok($caller, [
            'student_number' => $student['student_number'],
            'payments' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }

    private function handleCreatePaymentIntent(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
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

        // Idempotent replay keyed by Idempotency-Key -> payments.reference_number
        $ref = 'INT-' . substr(hash('sha256', $caller->client . '|' . $student['student_number'] . '|' . $caller->idempotencyKey), 0, 24);

        $existingStmt = $this->pdo->prepare(
            'SELECT payment_id, billing_id, amount, payment_channel, payment_status, reference_number, expires_at
             FROM payments WHERE reference_number = ? LIMIT 1'
        );
        $existingStmt->execute([$ref]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            return $this->ok($caller, [
                'idempotent_replay' => true,
                'intent' => $existing,
            ], 200);
        }

        // Validate billing belongs to the verified student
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

        return $this->ok($caller, [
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

    private function handleCancelPaymentIntent(VerifiedServiceCaller $caller, string $reference): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $stmt = $this->pdo->prepare(
            "SELECT payment_id, payment_status FROM payments WHERE reference_number = ? AND student_id = ? LIMIT 1"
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

        return $this->ok($caller, [
            'reference_number' => $reference,
            'payment_id' => (int) $row['payment_id'],
            'payment_status' => 'Cancelled',
            'changed' => $changed > 0,
        ]);
    }

    private function handleResumePaymentIntent(VerifiedServiceCaller $caller, string $reference): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $stmt = $this->pdo->prepare(
            "SELECT payment_id, billing_id, amount, payment_channel, payment_status, reference_number, checkout_session_id, expires_at
             FROM payments
             WHERE reference_number = ? AND student_id = ?
             LIMIT 1"
        );
        $stmt->execute([$reference, $student['student_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new GatewayRouteException('PAYMENT_INTENT_NOT_FOUND', 'Payment intent not found for this student.', 404);
        }
        if ((string) $row['payment_status'] !== 'Pending') {
            throw new GatewayRouteException('PAYMENT_INTENT_NOT_RESUMABLE', 'Only Pending payment intents can be resumed (status: ' . $row['payment_status'] . ').', 409);
        }
        return $this->ok($caller, ['resumable' => true, 'intent' => $row]);
    }

    private function handleListStudentConcerns(VerifiedServiceCaller $caller): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $hasWf = $this->tableExists('payment_concern_workflows');
        if ($hasWf) {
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
                "SELECT concern_id, verification_status, ocr_status, remarks, submitted_at
                 FROM payment_concerns WHERE student_id = ? ORDER BY concern_id DESC LIMIT 50"
            );
        }
        $stmt->execute([$student['student_id']]);
        return $this->ok($caller, [
            'student_number' => $student['student_number'],
            'concerns' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }

    private function handleSubmitStudentConcern(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, (string) $caller->studentRef);
        $body = $request->jsonBody();
        $res = (new PaymentConcernWorkflowService($this->pdo))->submitConcern(
            $student['student_id'],
            $student['student_number'],
            $body
        );
        return $this->ok($caller, $res, 201);
    }

    private function handleRegistrarClearance(VerifiedServiceCaller $caller, string $studentRef): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentRef);
        $summary = (new StudentBalanceReadModelService($this->pdo))->studentAccountSummary($student['student_id']);
        $totalOutstandingCentavos = (int) ($summary['consolidated_outstanding_centavos'] ?? 0);
        return $this->ok($caller, [
            'student_number' => $student['student_number'],
            'full_name' => $student['full_name'],
            'financially_cleared' => $totalOutstandingCentavos === 0,
            'consolidated_outstanding' => $summary['consolidated_outstanding'] ?? '0.00',
            'consolidated_outstanding_centavos' => $totalOutstandingCentavos,
            'available_student_credit' => $summary['student_credit']['available_credit'] ?? '0.00',
            'terms_count' => count($summary['terms'] ?? []),
        ]);
    }

    private function handleRegistrarStudentSync(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $body = $request->jsonBody();
        $studentNumber = trim((string) ($body['student_number'] ?? ''));
        $fullName = trim((string) ($body['full_name'] ?? ''));
        $program = trim((string) ($body['program_code'] ?? $body['course'] ?? ''));
        $yearLevel = trim((string) ($body['year_level'] ?? ''));
        $status = trim((string) ($body['enrollment_status'] ?? 'Enrolled'));

        if ($studentNumber === '' || $fullName === '' || $program === '' || $yearLevel === '') {
            throw new GatewayRouteException('INVALID_STUDENT_PAYLOAD', 'student_number, full_name, program_code, and year_level are required.');
        }

        $stmt = $this->pdo->prepare('SELECT student_id FROM students WHERE student_number = ? LIMIT 1');
        $stmt->execute([$studentNumber]);
        $existingId = $stmt->fetchColumn();

        if ($existingId !== false) {
            $this->pdo->prepare(
                'UPDATE students SET full_name = ?, course = ?, year_level = ?, status = ? WHERE student_id = ?'
            )->execute([$fullName, $program, $yearLevel, $status, (int) $existingId]);
            $action = 'updated';
            $studentId = (int) $existingId;
        } else {
            $userId = (int) ($body['user_id'] ?? 0);
            $this->pdo->prepare(
                'INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([$userId > 0 ? $userId : 0, $studentNumber, $fullName, $program, $yearLevel, $status]);
            $action = 'created';
            $studentId = (int) $this->pdo->lastInsertId();
        }

        return $this->ok($caller, [
            'action' => $action,
            'student_number' => $studentNumber,
            'student_id' => $studentId,
            'synced_at_utc' => gmdate('c'),
        ], $action === 'created' ? 201 : 200);
    }

    private function handleEnrollmentStepEvent(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $body = $request->jsonBody();
        $studentNumber = trim((string) ($body['student_number'] ?? ''));
        $eventType = trim((string) ($body['event_type'] ?? 'enrollment.ready_for_payment'));
        $academicYear = trim((string) ($body['academic_year'] ?? ''));
        $semester = trim((string) ($body['semester'] ?? ''));

        if ($studentNumber === '' || $academicYear === '' || $semester === '') {
            throw new GatewayRouteException('INVALID_ENROLLMENT_EVENT', 'student_number, academic_year, and semester are required.');
        }

        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentNumber);

        $outboxResult = null;
        if ($this->tableExists('service_event_outbox')) {
            $outboxResult = (new ServiceEventOutbox($this->pdo))->publish(
                ServiceEventOutbox::SERVICE_BILLING,
                $eventType,
                'enrollment:' . $caller->idempotencyKey,
                'student_enrollment',
                $studentNumber . ':' . $academicYear . ':' . $semester,
                [
                    'student_number' => $studentNumber,
                    'student_id' => $student['student_id'],
                    'academic_year' => $academicYear,
                    'semester' => $semester,
                    'program_code' => $body['program_code'] ?? $student['course'],
                    'year_level' => $body['year_level'] ?? $student['year_level'],
                    'source_client' => $caller->client,
                ],
                $caller->correlationId
            );
        }

        return $this->ok($caller, [
            'accepted' => true,
            'student_number' => $studentNumber,
            'academic_year' => $academicYear,
            'semester' => $semester,
            'outbox' => $outboxResult,
        ], ($outboxResult && !empty($outboxResult['duplicate'])) ? 200 : 201);
    }

    private function handleGetNotifications(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $userId = (int) ($request->query['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new GatewayRouteException('INVALID_USER_ID', 'Query parameter user_id is required.', 400);
        }
        $unreadOnly = ((string) ($request->query['unread_only'] ?? '0')) === '1';
        $limit = max(1, min(100, (int) ($request->query['limit'] ?? 30)));

        $sql = 'SELECT notification_id, recipient_user_id, event_key, title, body, target_url, created_at, read_at
                FROM payment_notifications
                WHERE recipient_user_id = ?';
        if ($unreadOnly) {
            $sql .= ' AND read_at IS NULL';
        }
        $sql .= ' ORDER BY created_at DESC, notification_id DESC LIMIT ' . $limit;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$userId]);
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $this->ok($caller, [
            'user_id' => $userId,
            'count' => count($items),
            'items' => $items,
        ]);
    }

    private function handleMarkNotificationsRead(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $body = $request->jsonBody();
        $userId = (int) ($body['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new GatewayRouteException('INVALID_USER_ID', 'user_id is required.', 400);
        }
        $eventKey = trim((string) ($body['event_key'] ?? ''));

        if ($eventKey !== '') {
            $stmt = $this->pdo->prepare(
                'UPDATE payment_notifications SET read_at = COALESCE(read_at, CURRENT_TIMESTAMP) WHERE recipient_user_id = ? AND event_key = ?'
            );
            $stmt->execute([$userId, $eventKey]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE payment_notifications SET read_at = CURRENT_TIMESTAMP WHERE recipient_user_id = ? AND read_at IS NULL'
            );
            $stmt->execute([$userId]);
        }

        return $this->ok($caller, [
            'user_id' => $userId,
            'marked_count' => $stmt->rowCount(),
        ]);
    }

    // =========================================================================
    // Internal /internal/v1 Handlers (Exact PHP Interface Parity)
    // =========================================================================

    private function handleInternalPublishedSchedule(VerifiedServiceCaller $caller, int $termId): GatewayHttpResponse
    {
        $schedule = (new FeeSchedulePublishedReader($this->pdo))->publishedSchedule($termId);
        return $this->ok($caller, $schedule);
    }

    private function handleInternalFeePolicy(VerifiedServiceCaller $caller): GatewayHttpResponse
    {
        $repo = new ServiceSettingsRepository($this->pdo);
        $policy = $repo->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', 'absorb_by_school');
        return $this->ok($caller, [
            'fee_policy' => $policy,
            'owner' => ServiceSettingsRepository::OWNER_FEE_POLICY,
        ]);
    }

    private function handleInternalSchoolSalesCatalog(VerifiedServiceCaller $caller): GatewayHttpResponse
    {
        $stmt = $this->pdo->query(
            "SELECT i.sale_item_id, i.item_code, i.item_name, i.status,
                    v.sale_variant_id, v.variant_code, v.variant_name, v.sku, v.status AS variant_status
             FROM school_sale_items i
             LEFT JOIN school_sale_item_variants v ON v.sale_item_id = i.sale_item_id
             WHERE i.status = 'Active'
             ORDER BY i.sale_item_id ASC, v.sale_variant_id ASC
             LIMIT 500"
        );
        return $this->ok($caller, ['items' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    private function handleInternalTermActivity(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $ayCode = trim((string) ($request->query['ay_code'] ?? ''));
        $semester = trim((string) ($request->query['semester'] ?? ''));
        if ($ayCode === '' || $semester === '') {
            throw new GatewayRouteException('INVALID_TERM_QUERY', 'ay_code and semester query parameters are required.', 400);
        }
        $hasActivity = (new BillingTermActivityReader($this->pdo))->hasFinancialActivity($ayCode, $semester);
        return $this->ok($caller, [
            'ay_code' => $ayCode,
            'semester' => $semester,
            'has_financial_activity' => $hasActivity,
        ]);
    }

    private function handleInternalStudentBalance(VerifiedServiceCaller $caller, string $studentRef, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentRef);
        $asOf = isset($request->query['as_of']) ? trim((string) $request->query['as_of']) : null;
        $summary = (new StudentBalanceReadModelService($this->pdo))
            ->studentAccountSummary($student['student_id'], $asOf !== '' ? $asOf : null);
        return $this->ok($caller, $summary);
    }

    private function handleInternalCloseBlockers(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $term = $request->jsonBody();
        foreach (['academic_term_id', 'ay_code', 'semester_type', 'start_date', 'end_date'] as $field) {
            if (!isset($term[$field]) || trim((string) $term[$field]) === '') {
                throw new GatewayRouteException('INVALID_TERM_PAYLOAD', "Missing required field '{$field}'.", 400);
            }
        }
        $blockers = (new PaymentTermCloseBlockerReader($this->pdo))->closeBlockers($term);
        return $this->ok($caller, ['blockers' => $blockers]);
    }

    private function handleInternalPendingStatus(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $body = $request->jsonBody();
        $paymentId = (int) ($body['payment_id'] ?? 0);
        $studentId = (int) ($body['student_id'] ?? 0);
        $newStatus = trim((string) ($body['new_status'] ?? ''));

        if ($paymentId <= 0 || $studentId <= 0 || !in_array($newStatus, ['Cancelled', 'Expired', 'Failed'], true)) {
            throw new GatewayRouteException('INVALID_PENDING_STATUS', 'Valid payment_id, student_id, and target status are required.');
        }

        $changeKind = match ($newStatus) {
            'Cancelled' => PendingStatusChangeCommand::MARK_CANCELLED,
            'Expired' => PendingStatusChangeCommand::MARK_EXPIRED_BY_ID,
            'Failed' => PendingStatusChangeCommand::MARK_INIT_FAILED,
        };
        $remarks = $changeKind === PendingStatusChangeCommand::MARK_INIT_FAILED
            ? trim((string) ($body['remarks'] ?? 'Marked failed via internal gateway'))
            : null;

        $this->pdo->beginTransaction();
        try {
            $changed = (new InProcessPaymentLedger($this->pdo))->changePendingStatus(
                new PendingStatusChangeCommand(
                    change: $changeKind,
                    paymentId: $paymentId,
                    remarks: $remarks
                )
            );
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $this->ok($caller, ['payment_id' => $paymentId, 'status' => $newStatus, 'changed' => $changed > 0]);
    }

    private function handleInternalPostedPayment(VerifiedServiceCaller $caller, int $paymentId): GatewayHttpResponse
    {
        $pStmt = $this->pdo->prepare(
            "SELECT payment_id, student_id, billing_id, transaction_type, payment_method, payment_channel,
                    amount, reference_number, receipt_number, payment_status, payment_date, verified_at
             FROM payments WHERE payment_id = ? LIMIT 1"
        );
        $pStmt->execute([$paymentId]);
        $payment = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$payment) {
            throw new GatewayRouteException('PAYMENT_NOT_FOUND', 'Payment record not found.', 404);
        }
        $aStmt = $this->pdo->prepare(
            'SELECT allocation_id, billing_item_id, allocated_amount, allocated_at FROM payment_allocations WHERE payment_id = ? ORDER BY allocation_id ASC'
        );
        $aStmt->execute([$paymentId]);
        $payment['allocations'] = $aStmt->fetchAll(PDO::FETCH_ASSOC);
        return $this->ok($caller, $payment);
    }

    // =========================================================================
    // Envelope Helpers
    // =========================================================================

    /** @param array<string,mixed> $data */
    private function ok(VerifiedServiceCaller $caller, array $data, int $status = 200): GatewayHttpResponse
    {
        return new GatewayHttpResponse(
            $status,
            [
                'ok' => true,
                'correlation_id' => $caller->correlationId,
                'data' => $data,
            ],
            ['X-Correlation-Id' => $caller->correlationId]
        );
    }

    private function error(int $status, string $code, string $message, string $correlationId): GatewayHttpResponse
    {
        $headers = $correlationId !== '' ? ['X-Correlation-Id' => $correlationId] : [];
        return new GatewayHttpResponse(
            $status,
            [
                'ok' => false,
                'error' => $code,
                'message' => $message,
                'correlation_id' => $correlationId !== '' ? $correlationId : null,
            ],
            $headers
        );
    }

    private function safeAuthMessage(string $code): string
    {
        return match ($code) {
            'SERVICE_AUTH_REQUIRED' => 'Signed service authentication headers are required.',
            'SERVICE_AUTH_FAILED' => 'Service authentication failed.',
            'SCOPE_NOT_GRANTED' => 'This client key does not hold the required API scope.',
            'INVALID_CORRELATION_ID' => 'X-Correlation-Id must be a valid UUID v4.',
            'IDEMPOTENCY_KEY_REQUIRED' => 'Idempotency-Key header is required on write requests.',
            'STUDENT_REF_REQUIRED' => 'X-Student-Ref header (Registrar student number) is required for student:self routes.',
            'STUDENT_REF_NOT_ALLOWED' => 'X-Student-Ref is only permitted on student:self routes.',
            'SERVICE_AUTH_UNAVAILABLE' => 'Service authentication store is temporarily unavailable.',
            default => 'Authentication rejected.',
        };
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
