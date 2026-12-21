<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentConcernWorkflowService.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentConcernAvailabilityService.php';

/**
 * Phase 7 (Payment Concern Service): Standalone HTTP App wrapping authoritative
 * `PaymentConcernWorkflowService` & `PaymentConcernAvailabilityService`.
 *
 * Strictly preserves:
 * - Zero duplicated workflow logic, zero PHP floats, V-01 clean (zero direct SQL writes to `payments`).
 * - Exact 7 categories & 7 workflow statuses; Manual-Only OCR (`Not Scanned`);
 *   3-business-day SLA pause/resume; Allow+Flag duplicate HelloMoney links;
 *   Option A vs OR-03 Manager correction boundary; outbox events carrying `X-Correlation-Id`.
 *
 * Internal HTTP Contracts (`/internal/v1/concerns/*`, authenticated via S0-7 HMAC-SHA256):
 *  - GET  /internal/v1/concerns                              (scope: concerns:read)
 *  - GET  /internal/v1/concerns/{concernId}                  (scope: concerns:read)
 *  - POST /internal/v1/concerns                              (scope: concerns:write)
 *  - POST /internal/v1/concerns/{concernId}/request-info     (scope: concerns:write)
 *  - POST /internal/v1/concerns/{concernId}/bank-wait        (scope: concerns:write)
 *  - POST /internal/v1/concerns/{concernId}/bank-checked-no-match (scope: concerns:write)
 *  - POST /internal/v1/concerns/{concernId}/decision         (scope: concerns:write)
 *  - POST /internal/v1/concerns/availability                 (scope: concerns:availability:write)
 */
final class PaymentConcernServiceApp
{
    private readonly PaymentConcernWorkflowService $workflow;
    private readonly PaymentConcernAvailabilityService $availability;
    private readonly ServiceEventOutbox $outbox;
    private readonly ServiceHttpKernel $kernel;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware,
        ?ServiceStructuredLogger $logger = null
    ) {
        $this->workflow = new PaymentConcernWorkflowService($pdo);
        $this->availability = new PaymentConcernAvailabilityService($pdo);
        $this->outbox = new ServiceEventOutbox($pdo);
        $this->kernel = new ServiceHttpKernel('sms2-payment-concern-service', $logger);
        $this->registerRoutes();
    }

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        return $this->kernel->handle($request);
    }

    private function registerRoutes(): void
    {
        $this->kernel->addRoute('GET', '#^/internal/v1/concerns$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'concerns:read');
            $assignedId = isset($req->query['assigned_staff_id']) && ctype_digit((string) $req->query['assigned_staff_id'])
                ? (int) $req->query['assigned_staff_id']
                : null;
            $status = isset($req->query['status']) && trim((string) $req->query['status']) !== ''
                ? trim((string) $req->query['status'])
                : null;
            $overview = $this->workflow->getQueueOverview($assignedId, $status);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-payment-concern-service'], $overview),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/concerns/(\d+)$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'concerns:read');
            try {
                $detail = $this->workflow->getWorkspaceDetail((int) $m[1]);
            } catch (PaymentConcernWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-payment-concern-service'], $detail),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/concerns$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'concerns:write');
            $body = $req->jsonBody();
            $studentNumber = trim((string) ($body['student_number'] ?? ''));
            if ($studentNumber === '') {
                throw new GatewayRouteException('STUDENT_NUMBER_REQUIRED', 'student_number is required.', 400);
            }
            $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentNumber);

            try {
                $created = $this->workflow->submitConcern($student['student_id'], $student['student_number'], $body);
                $concernId = (int) ($created['concern_id'] ?? 0);
                if ($concernId > 0) {
                    $this->outbox->publish(
                        ServiceEventOutbox::SERVICE_EVIDENCE_OCR,
                        'concern.submitted',
                        "concern-submitted:{$concernId}",
                        'payment_concern',
                        (string) $concernId,
                        [
                            'concern_id' => $concernId,
                            'student_id' => $student['student_id'],
                            'student_number' => $student['student_number'],
                            'assigned_staff_id' => $created['assigned_staff_id'] ?? null,
                            'workflow_status' => $created['workflow_status'] ?? 'Submitted',
                            'is_duplicate_flagged' => (bool) ($created['is_duplicate_flagged'] ?? false),
                        ],
                        $caller->correlationId
                    );
                }
            } catch (PaymentConcernWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }

            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-payment-concern-service', 'ocr_status' => 'Not Scanned'], $created),
                $caller->correlationId,
                201
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/concerns/(\d+)/request-info$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'concerns:write');
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->requestInformation(
                    (int) $m[1],
                    (int) ($body['actor_id'] ?? 0),
                    (string) ($body['actor_role'] ?? ''),
                    (string) ($body['message'] ?? '')
                );
            } catch (PaymentConcernWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-payment-concern-service'], $res), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/concerns/(\d+)/bank-wait$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'concerns:write');
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->markWaitingForBankVerification(
                    (int) $m[1],
                    (int) ($body['actor_id'] ?? 0),
                    (string) ($body['actor_role'] ?? ''),
                    (string) ($body['notes'] ?? '')
                );
            } catch (PaymentConcernWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-payment-concern-service'], $res), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/concerns/(\d+)/bank-checked-no-match$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'concerns:write');
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->confirmBankStatementCheckedNoMatch(
                    (int) $m[1],
                    (int) ($body['statement_id'] ?? 0),
                    (int) ($body['actor_id'] ?? 0),
                    (string) ($body['actor_role'] ?? ''),
                    (string) ($body['notes'] ?? '')
                );
            } catch (PaymentConcernWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-payment-concern-service'], $res), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/concerns/(\d+)/decision$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'concerns:write');
            $concernId = (int) $m[1];
            $body = $req->jsonBody();
            $decision = strtolower(trim((string) ($body['decision'] ?? '')));
            $actorId = (int) ($body['actor_id'] ?? 0);
            $actorRole = (string) ($body['actor_role'] ?? '');
            $reason = (string) ($body['reason'] ?? $body['resolution_summary'] ?? '');

            try {
                $res = match ($decision) {
                    'resolve' => $this->workflow->resolveConcern($concernId, $actorId, $actorRole, $reason),
                    'reject' => $this->workflow->rejectConcern($concernId, $actorId, $actorRole, $reason),
                    'reopen' => $this->workflow->reopenConcern($concernId, $actorId, $actorRole, $reason),
                    default => throw new PaymentConcernWorkflowException('INVALID_DECISION', 'Decision must be resolve, reject, or reopen.', 422),
                };

                $this->outbox->publish(
                    ServiceEventOutbox::SERVICE_EVIDENCE_OCR,
                    'concern.decided',
                    "concern-decided:{$concernId}:{$decision}:{$caller->correlationId}",
                    'payment_concern',
                    (string) $concernId,
                    [
                        'concern_id' => $concernId,
                        'decision' => $decision,
                        'workflow_status' => $res['workflow_status'] ?? null,
                        'actor_id' => $actorId,
                    ],
                    $caller->correlationId
                );
            } catch (PaymentConcernWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }

            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-payment-concern-service'], $res), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/concerns/availability$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'concerns:availability:write');
            $body = $req->jsonBody();
            $mode = strtolower(trim((string) ($body['mode'] ?? 'self')));

            try {
                if ($mode === 'override') {
                    $res = $this->availability->adminOverrideStatus(
                        (int) ($body['admin_user_id'] ?? 0),
                        (string) ($body['admin_role_key'] ?? ''),
                        (int) ($body['target_staff_user_id'] ?? 0),
                        (string) ($body['target_staff_name'] ?? ''),
                        (string) ($body['status'] ?? ''),
                        (string) ($body['reason'] ?? '')
                    );
                } else {
                    $res = $this->availability->setOwnStatus(
                        (int) ($body['staff_user_id'] ?? 0),
                        (string) ($body['staff_name'] ?? ''),
                        (string) ($body['role_key'] ?? ''),
                        (string) ($body['status'] ?? '')
                    );
                }
            } catch (PaymentConcernAvailabilityException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }

            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-payment-concern-service'], $res), $caller->correlationId);
        });
    }
}
