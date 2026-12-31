<?php
declare(strict_types=1);

require_once __DIR__ . '/ServiceGatewayMiddleware.php';
require_once dirname(__DIR__, 4) . '/services/_shared/ServiceStructuredLogger.php';
require_once dirname(__DIR__, 4) . '/api/v1/controllers/StudentPortalRestController.php';
require_once dirname(__DIR__, 4) . '/api/v1/controllers/RegistrarRestController.php';
require_once dirname(__DIR__, 4) . '/api/v1/controllers/CradRestController.php';
require_once dirname(__DIR__, 4) . '/api/v1/controllers/EnrollmentRestController.php';
require_once dirname(__DIR__, 4) . '/api/v1/controllers/NotificationsRestController.php';
require_once dirname(__DIR__, 4) . '/internal/v1/controllers/InternalContractsRestController.php';

/**
 * Strangler API Gateway Router for `/api/v1` (external cross-group REST)
 * and `/internal/v1` (internal service-to-service HTTP contracts).
 *
 * Route implementations are cleanly separated by bounded context under:
 * - `api/v1/controllers/StudentPortalRestController.php`
 * - `api/v1/controllers/RegistrarRestController.php`
 * - `api/v1/controllers/EnrollmentRestController.php`
 * - `api/v1/controllers/NotificationsRestController.php`
 * - `internal/v1/controllers/InternalContractsRestController.php`
 */
final class StranglerGatewayRouter
{
    private readonly StudentPortalRestController $studentPortal;
    private readonly RegistrarRestController $registrar;
    private readonly CradRestController $crad;
    private readonly EnrollmentRestController $enrollment;
    private readonly NotificationsRestController $notifications;
    private readonly InternalContractsRestController $internal;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware,
        ?callable $payMongoCheckoutFactory = null
    ) {
        $this->studentPortal = new StudentPortalRestController($pdo, $payMongoCheckoutFactory);
        $this->registrar = new RegistrarRestController($pdo);
        $this->crad = new CradRestController($pdo);
        $this->enrollment = new EnrollmentRestController($pdo);
        $this->notifications = new NotificationsRestController($pdo);
        $this->internal = new InternalContractsRestController($pdo);
    }

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        $method = strtoupper($request->method);
        $path = rtrim($request->path(), '/') ?: '/';
        $correlationId = $request->correlationId();
        $logger = new ServiceStructuredLogger('sms2-api-gateway');

        try {
            // =================================================================
            // /api/v1 — External Cross-Group REST API
            // =================================================================

            if ($method === 'GET' && $path === '/api/v1/me/billing') {
                return $this->studentPortal->getBilling($this->middleware->authenticate($request, 'student:self'), $request);
            }
            if ($method === 'GET' && preg_match('#^/api/v1/me/billing/(\d+)/soa$#', $path, $m)) {
                return $this->studentPortal->getTermSoa($this->middleware->authenticate($request, 'student:self'), (int) $m[1], $request);
            }
            if ($method === 'GET' && $path === '/api/v1/me/payments') {
                return $this->studentPortal->getPayments($this->middleware->authenticate($request, 'student:self'));
            }
            if ($method === 'GET' && $path === '/api/v1/me/payments/summary') {
                return $this->studentPortal->getPaymentSummary($this->middleware->authenticate($request, 'student:self'), $request);
            }
            if ($method === 'GET' && preg_match('#^/api/v1/me/payments/soa/(\d+)$#', $path, $m)) {
                return $this->studentPortal->getBillingSoa($this->middleware->authenticate($request, 'student:self'), (int) $m[1], $request);
            }
            if ($method === 'GET' && $path === '/api/v1/me/payments/history') {
                return $this->studentPortal->getPaymentHistory($this->middleware->authenticate($request, 'student:self'));
            }
            if ($method === 'GET' && preg_match('#^/api/v1/me/payments/receipt/([A-Za-z0-9_-]+)/(\d+)$#', $path, $m)) {
                return $this->studentPortal->getReceipt($this->middleware->authenticate($request, 'student:self'), $m[1], (int) $m[2]);
            }
            if ($method === 'POST' && $path === '/api/v1/me/payments/checkout') {
                return $this->studentPortal->createCheckout($this->middleware->authenticate($request, 'student:self'), $request);
            }
            if ($method === 'GET' && preg_match('#^/api/v1/me/payments/checkout/([A-Za-z0-9._:-]{1,100})/status$#', $path, $m)) {
                return $this->studentPortal->getCheckoutStatus($this->middleware->authenticate($request, 'student:self'), $m[1]);
            }
            if ($method === 'POST' && preg_match('#^/api/v1/me/payments/checkout/([A-Za-z0-9._:-]{1,100})/cancel$#', $path, $m)) {
                return $this->studentPortal->cancelPaymentIntent($this->middleware->authenticate($request, 'student:self'), $m[1]);
            }
            if ($method === 'GET' && $path === '/api/v1/me/payments/concerns') {
                return $this->studentPortal->listPaymentConcerns($this->middleware->authenticate($request, 'student:self'));
            }
            if ($method === 'GET' && preg_match('#^/api/v1/me/payments/concerns/(\d+)$#', $path, $m)) {
                return $this->studentPortal->getConcernDetail($this->middleware->authenticate($request, 'student:self'), (int) $m[1]);
            }
            if ($method === 'POST' && $path === '/api/v1/me/payments/concerns') {
                return $this->studentPortal->submitPaymentConcern($this->middleware->authenticate($request, 'student:self'), $request);
            }
            if ($method === 'POST' && preg_match('#^/api/v1/me/payments/concerns/(\d+)/reply$#', $path, $m)) {
                return $this->studentPortal->replyToConcern($this->middleware->authenticate($request, 'student:self'), (int) $m[1], $request);
            }
            if ($method === 'POST' && $path === '/api/v1/me/payment-intents') {
                return $this->studentPortal->createPaymentIntent($this->middleware->authenticate($request, 'student:self'), $request);
            }
            if ($method === 'POST' && preg_match('#^/api/v1/me/payment-intents/([A-Za-z0-9._:-]{1,100})/cancel$#', $path, $m)) {
                return $this->studentPortal->cancelPaymentIntent($this->middleware->authenticate($request, 'student:self'), $m[1]);
            }
            if ($method === 'POST' && preg_match('#^/api/v1/me/payment-intents/([A-Za-z0-9._:-]{1,100})/resume$#', $path, $m)) {
                return $this->studentPortal->resumePaymentIntent($this->middleware->authenticate($request, 'student:self'), $m[1]);
            }
            if ($method === 'GET' && $path === '/api/v1/me/payment-concerns') {
                return $this->studentPortal->listConcerns($this->middleware->authenticate($request, 'student:self'));
            }
            if ($method === 'POST' && $path === '/api/v1/me/payment-concerns') {
                return $this->studentPortal->submitConcern($this->middleware->authenticate($request, 'student:self'), $request);
            }

            if ($method === 'GET' && preg_match('#^/api/v1/registrar/students/([A-Za-z0-9-]{1,32})/financial-clearance$#', $path, $m)) {
                return $this->registrar->getFinancialClearance($this->middleware->authenticate($request, 'billing:students:read'), $m[1]);
            }
            if ($method === 'POST' && $path === '/api/v1/registrar/students/sync') {
                return $this->registrar->syncStudent($this->middleware->authenticate($request, 'enrollment:events:write'), $request);
            }

            if ($method === 'GET' && $path === '/api/v1/crad/fees') {
                return $this->crad->getFeesCatalog($this->middleware->authenticate($request, 'crad:fees:read'), $request);
            }
            if ($method === 'GET' && preg_match('#^/api/v1/crad/students/([A-Za-z0-9-]{1,32})/fees$#', $path, $m)) {
                return $this->crad->getStudentFees($this->middleware->authenticate($request, 'crad:fees:read'), $m[1], $request);
            }
            if ($method === 'GET' && $path === '/api/v1/crad/payments/status') {
                return $this->crad->getPaymentStatus($this->middleware->authenticate($request, 'crad:payments:read'), $request);
            }
            if ($method === 'GET' && $path === '/api/v1/crad/payments') {
                return $this->crad->listPayments($this->middleware->authenticate($request, 'crad:payments:read'), $request);
            }

            if ($method === 'POST' && $path === '/api/v1/enrollment/payment-step-events') {
                return $this->enrollment->receivePaymentStepEvent($this->middleware->authenticate($request, 'enrollment:events:write'), $request);
            }

            if ($method === 'GET' && $path === '/api/v1/notifications') {
                return $this->notifications->listNotifications($this->middleware->authenticate($request, 'notifications:read'), $request);
            }
            if ($method === 'POST' && $path === '/api/v1/notifications/read') {
                return $this->notifications->markRead($this->middleware->authenticate($request, 'notifications:read'), $request);
            }

            // =================================================================
            // /internal/v1 — Internal Service-to-Service HTTP Contracts
            // =================================================================

            if ($method === 'GET' && preg_match('#^/internal/v1/terms/(\d+)/published-fee-schedule$#', $path, $m)) {
                return $this->internal->getPublishedSchedule($this->middleware->authenticate($request, 'fee-catalogue:read'), (int) $m[1]);
            }
            if ($method === 'GET' && $path === '/internal/v1/fee-policy') {
                return $this->internal->getFeePolicy($this->middleware->authenticate($request, 'fee-catalogue:fee-policy:read'));
            }
            if ($method === 'GET' && $path === '/internal/v1/school-sales/catalog') {
                return $this->internal->getSchoolSalesCatalog($this->middleware->authenticate($request, 'fee-catalogue:school-sales:read'));
            }
            if ($method === 'GET' && $path === '/internal/v1/billing/term-activity') {
                return $this->internal->getTermActivity($this->middleware->authenticate($request, 'billing:term-activity:read'), $request);
            }
            if ($method === 'GET' && preg_match('#^/internal/v1/billing/students/([A-Za-z0-9-]{1,32})/balance$#', $path, $m)) {
                return $this->internal->getStudentBalance($this->middleware->authenticate($request, 'billing:balance:read'), $m[1], $request);
            }
            if ($method === 'POST' && $path === '/internal/v1/ledger/close-blockers') {
                return $this->internal->getCloseBlockers($this->middleware->authenticate($request, 'ledger:close-blockers:read'), $request);
            }
            if ($method === 'POST' && $path === '/internal/v1/ledger/pending-status') {
                return $this->internal->updatePendingStatus($this->middleware->authenticate($request, 'ledger:pending-status:write'), $request);
            }
            if ($method === 'GET' && preg_match('#^/internal/v1/ledger/posted-payments/(\d+)$#', $path, $m)) {
                return $this->internal->getPostedPayment($this->middleware->authenticate($request, 'ledger:posted-payments:read'), (int) $m[1]);
            }

            return $this->error(404, 'ROUTE_NOT_FOUND', 'The requested gateway endpoint does not exist.', $correlationId);
        } catch (ServiceAuthException $e) {
            $logger->warning('Gateway auth failure', $correlationId, ['error_code' => $e->errorCode, 'reason' => $e->reason]);
            return $this->error($e->httpStatus, $e->errorCode, $this->safeAuthMessage($e->errorCode), $correlationId);
        } catch (GatewayRouteException $e) {
            return $this->error($e->httpStatus, $e->errorCode, $e->getMessage(), $correlationId);
        } catch (PublishedFeeScheduleException $e) {
            $status = $e->errorCode === PublishedFeeScheduleException::TERM_NOT_FOUND ? 404 : 422;
            return $this->error($status, $e->errorCode, $e->getMessage(), $correlationId);
        } catch (PaymentConcernWorkflowException $e) {
            return $this->error($e->httpStatus, $e->errorCode, $e->getMessage(), $correlationId);
        } catch (StudentCreditException $e) {
            return $this->error($e->httpStatus, $e->errorCode, $e->getMessage(), $correlationId);
        } catch (LedgerPostingException $e) {
            return $this->error($e->httpStatus, $e->errorCode, $e->getMessage(), $correlationId);
        } catch (Throwable $e) {
            $logger->error('Gateway unexpected error', $correlationId, ['exception_class' => get_class($e), 'code' => $e->getCode()]);
            return $this->error(500, 'INTERNAL_GATEWAY_ERROR', 'Unable to process the gateway request.', $correlationId);
        }
    }

    private function error(int $status, string $code, string $message, string $correlationId): GatewayHttpResponse
    {
        $headers = ['Cache-Control' => 'no-store'];
        if ($correlationId !== '') {
            $headers['X-Correlation-Id'] = $correlationId;
        }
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
}
