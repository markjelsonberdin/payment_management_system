<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/AcademicFinanceReadService.php';
require_once __DIR__ . '/AcademicFinanceApprovalService.php';

/**
 * Phase 4 (Academic Finance Service): Standalone Microservice HTTP App
 * combining Fee Setup & Academic Terms + Billing & OR-05/OR-03 Management.
 *
 * Internal HTTP Contracts (`/internal/v1/academic-finance/*`, authenticated via S0-7 HMAC):
 *  - GET  /internal/v1/academic-finance/terms                          (scope: fee-catalogue:read)
 *  - GET  /internal/v1/academic-finance/terms/{termId}/published-schedule (scope: fee-catalogue:read)
 *  - GET  /internal/v1/academic-finance/fee-groups                     (scope: fee-catalogue:read)
 *  - GET  /internal/v1/academic-finance/billing/runs                   (scope: billing:read)
 *  - GET  /internal/v1/academic-finance/billing/runs/{runId}           (scope: billing:read)
 *  - POST /internal/v1/academic-finance/billing/runs/{runId}/decision  (scope: billing:approval:write)
 *  - GET  /internal/v1/academic-finance/students/{ref}/assessments     (scope: billing:balance:read)
 *  - GET  /internal/v1/academic-finance/corrections                    (scope: billing:read)
 */
final class AcademicFinanceServiceApp
{
    private readonly AcademicFinanceReadService $readService;
    private readonly AcademicFinanceApprovalService $approvalService;
    private readonly ServiceHttpKernel $kernel;

    public function __construct(
        PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware,
        ?ServiceStructuredLogger $logger = null
    ) {
        $this->readService = new AcademicFinanceReadService($pdo);
        $this->approvalService = new AcademicFinanceApprovalService($pdo);
        $this->kernel = new ServiceHttpKernel('sms2-academic-finance-service', $logger);
        $this->registerRoutes();
    }

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        return $this->kernel->handle($request);
    }

    private function registerRoutes(): void
    {
        $this->kernel->addRoute('GET', '#^/internal/v1/academic-finance/terms$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'fee-catalogue:read');
            return ServiceJsonResponse::ok([
                'service' => 'sms2-academic-finance-service',
                'terms' => $this->readService->listAcademicTerms(),
            ], $caller->correlationId);
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/academic-finance/terms/(\d+)/published-schedule$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'fee-catalogue:read');
            try {
                $schedule = $this->readService->publishedScheduleForTerm((int) $m[1]);
            } catch (PublishedFeeScheduleException $e) {
                $status = $e->errorCode === PublishedFeeScheduleException::TERM_NOT_FOUND ? 404 : 422;
                return ServiceJsonResponse::error($status, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok($schedule, $caller->correlationId);
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/academic-finance/fee-groups$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'fee-catalogue:read');
            $statusFilter = isset($req->query['status']) ? trim((string) $req->query['status']) : null;
            return ServiceJsonResponse::ok([
                'service' => 'sms2-academic-finance-service',
                'groups' => $this->readService->listFeeGroups($statusFilter),
            ], $caller->correlationId);
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/academic-finance/billing/runs$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'billing:read');
            $status = isset($req->query['status']) ? trim((string) $req->query['status']) : null;
            $termId = isset($req->query['term_id']) && ctype_digit((string) $req->query['term_id']) ? (int) $req->query['term_id'] : null;
            $limit = isset($req->query['limit']) ? (int) $req->query['limit'] : 50;
            return ServiceJsonResponse::ok([
                'service' => 'sms2-academic-finance-service',
                'runs' => $this->readService->listBulkBillingRuns($status, $termId, $limit),
            ], $caller->correlationId);
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/academic-finance/billing/runs/(\d+)$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'billing:read');
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-academic-finance-service'], $this->readService->getBulkBillingRunDetail((int) $m[1])),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/academic-finance/billing/runs/(\d+)/decision$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'billing:approval:write');
            $body = $req->jsonBody();
            $result = $this->approvalService->decideBulkBillingRun(
                (int) $m[1],
                (string) ($body['decision'] ?? ''),
                (int) ($body['actor_id'] ?? 0),
                (string) ($body['actor_name'] ?? ''),
                (string) ($body['remarks'] ?? ''),
                $caller->correlationId
            );
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-academic-finance-service'], $result),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/academic-finance/students/([A-Za-z0-9-]{1,32})/assessments$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'billing:balance:read');
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-academic-finance-service'], $this->readService->getStudentAssessments($m[1])),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/academic-finance/corrections$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'billing:read');
            $status = isset($req->query['status']) ? trim((string) $req->query['status']) : null;
            $limit = isset($req->query['limit']) ? (int) $req->query['limit'] : 50;
            return ServiceJsonResponse::ok([
                'service' => 'sms2-academic-finance-service',
                'requests' => $this->readService->listCorrectionRequests($status, $limit),
            ], $caller->correlationId);
        });
    }
}
