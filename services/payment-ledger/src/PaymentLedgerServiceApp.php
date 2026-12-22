<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/PaymentLedgerService.php';

/**
 * Phase 5 (Payment Service — ADR-001 Service #6): Standalone Payment & Ledger HTTP App.
 *
 * Internal HTTP Contracts (`/internal/v1/ledger/*`, authenticated via S0-7 HMAC-SHA256):
 *  - POST /internal/v1/ledger/payments                        (scope: ledger:payments:write)
 *  - POST /internal/v1/ledger/pending-attempts                (scope: ledger:payments:write)
 *  - POST /internal/v1/ledger/pending-status                  (scope: ledger:pending-status:write)
 *  - GET  /internal/v1/ledger/payments/{paymentId}/receipt    (scope: ledger:posted-payments:read)
 *  - GET  /internal/v1/ledger/students/{studentRef}/payments  (scope: payments:read)
 *  - GET  /internal/v1/ledger/students/{studentRef}/credits   (scope: payments:read)
 *  - POST /internal/v1/ledger/credits/deposit                 (scope: ledger:payments:write)
 */
final class PaymentLedgerServiceApp
{
    private readonly PaymentLedgerService $service;
    private readonly ServiceHttpKernel $kernel;

    public function __construct(
        PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware,
        ?ServiceStructuredLogger $logger = null
    ) {
        $this->service = new PaymentLedgerService($pdo);
        $this->kernel = new ServiceHttpKernel('sms2-payment-ledger-service', $logger);
        $this->registerRoutes();
    }

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        return $this->kernel->handle($request);
    }

    private function registerRoutes(): void
    {
        $this->kernel->addRoute('POST', '#^/internal/v1/ledger/payments$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'ledger:payments:write');
            try {
                $res = $this->service->postPayment($req->jsonBody(), $caller->correlationId);
            } catch (LedgerPostingException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-payment-ledger-service'], $res),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/ledger/pending-attempts$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'ledger:payments:write');
            try {
                $res = $this->service->createPendingAttempt($req->jsonBody());
            } catch (LedgerPostingException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-payment-ledger-service'], $res),
                $caller->correlationId,
                201
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/ledger/pending-status$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'ledger:pending-status:write');
            try {
                $res = $this->service->changePendingStatus($req->jsonBody());
            } catch (LedgerPostingException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-payment-ledger-service'], $res),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/ledger/payments/(\d+)/receipt$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'ledger:posted-payments:read');
            $receipt = $this->service->getPaymentReceipt((int) $m[1]);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-payment-ledger-service'], $receipt),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/ledger/students/([A-Za-z0-9-]{1,32})/payments$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'payments:read');
            $limit = isset($req->query['limit']) ? (int) $req->query['limit'] : 50;
            $history = $this->service->listStudentPayments($m[1], $limit);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-payment-ledger-service'], $history),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/ledger/students/([A-Za-z0-9-]{1,32})/credits$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'payments:read');
            $credits = $this->service->getStudentCreditLedger($m[1]);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-payment-ledger-service'], $credits),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/ledger/credits/deposit$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'ledger:payments:write');
            try {
                $res = $this->service->recordCreditDeposit($req->jsonBody(), $caller->correlationId);
            } catch (StudentCreditException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            } catch (InvalidArgumentException|OverflowException $e) {
                return ServiceJsonResponse::error(422, 'INVALID_CREDIT_AMOUNT', $e->getMessage(), $caller->correlationId);
            }
            $replayed = !empty($res['replayed']);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-payment-ledger-service'], $res),
                $caller->correlationId,
                $replayed ? 200 : 201
            );
        });
    }
}
