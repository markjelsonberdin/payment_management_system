<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/IntegrationGatewayService.php';

/**
 * Phase 6 (Integration Service): Standalone HTTP App for External Integrations
 * (PayMongo QR Ph Webhooks, Manual-Only Google Cloud Vision OCR, AUB CSV, HMA/BCP Registrar Bridge).
 *
 * Endpoints (`/internal/v1/integrations/*`):
 *  - GET  /internal/v1/integrations/status                  (S0-7 scope: integrations:read)
 *  - POST /internal/v1/integrations/paymongo/webhooks       (Paymongo-Signature HMAC verified)
 *  - POST /internal/v1/integrations/ocr/manual-scan         (S0-7 scope: integrations:ocr:trigger)
 *  - POST /internal/v1/integrations/aub/validate-csv        (S0-7 scope: integrations:aub:validate)
 *  - POST /internal/v1/integrations/registrar/students/sync (S0-7 scope: enrollment:events:write)
 */
final class IntegrationServiceApp
{
    private readonly IntegrationGatewayService $service;
    private readonly ServiceHttpKernel $kernel;

    public function __construct(
        PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware,
        ?ServiceStructuredLogger $logger = null
    ) {
        $this->service = new IntegrationGatewayService($pdo);
        $this->kernel = new ServiceHttpKernel('sms2-integration-service', $logger);
        $this->registerRoutes();
    }

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        return $this->kernel->handle($request);
    }

    private function registerRoutes(): void
    {
        $this->kernel->addRoute('GET', '#^/internal/v1/integrations/status$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'integrations:read');
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-integration-service'], $this->service->getIntegrationStatus()),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/integrations/paymongo/webhooks$#', function (GatewayHttpRequest $req, array $m, string $cid): GatewayHttpResponse {
            $sig = '';
            foreach ($req->headers as $name => $val) {
                if (strcasecmp((string) $name, 'Paymongo-Signature') === 0) {
                    $sig = (string) $val;
                    break;
                }
            }
            $result = $this->service->ingestPayMongoWebhook($req->rawBody, $sig, $cid);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-integration-service'], $result),
                $cid
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/integrations/ocr/manual-scan$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'integrations:ocr:trigger');
            $result = $this->service->enqueueManualOcrScan($req->jsonBody(), $caller->correlationId);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-integration-service'], $result),
                $caller->correlationId,
                202
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/integrations/aub/validate-csv$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'integrations:aub:validate');
            $body = $req->jsonBody();
            $result = $this->service->validateAubCsvUpload(
                (string) ($body['filename'] ?? ''),
                (string) ($body['csv_content'] ?? '')
            );
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-integration-service'], $result),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/integrations/registrar/students/sync$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'enrollment:events:write');
            $result = $this->service->syncRegistrarStudent($req->jsonBody(), $caller->correlationId);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-integration-service'], $result),
                $caller->correlationId,
                $result['action'] === 'created' ? 201 : 200
            );
        });
    }
}
