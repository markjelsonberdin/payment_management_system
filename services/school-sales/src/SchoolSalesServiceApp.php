<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/../../../modules/payment/includes/SchoolSalesCategoryManagementService.php';
require_once __DIR__ . '/../../../modules/payment/includes/CashierSchoolSalesCatalogService.php';
require_once __DIR__ . '/../../../modules/payment/includes/SchoolSalesCatalogMutationInfrastructure.php';
require_once __DIR__ . '/../../../modules/payment/includes/SchoolSalesInventoryService.php';
require_once __DIR__ . '/../../../modules/payment/includes/CashSaleService.php';
require_once __DIR__ . '/../../../modules/payment/includes/CashierSaleVoidService.php';
require_once __DIR__ . '/../../../modules/payment/includes/SchoolSalesDailyClosingService.php';

/**
 * Phase 9 (School Sales Service): Standalone HTTP App wrapping authoritative
 * School Sales domain services (SS-BR-01..SS-BR-12 & OR-04).
 *
 * Strictly enforces:
 * - Zero duplicated domain logic, zero PHP floats (`PaymentMoney` integer centavos only).
 * - V-01 clean: zero direct SQL writes to `payments`.
 * - Cash-Only POS enforcement (PayMongo/QRPh/online/partial hard-blocked), atomic stock deduction,
 *   flexible non-hardcoded Category CRUD, append-only inventory movement ledger,
 *   physical return inspection before optional resellable restock, OR-04 Manager-approved void/refund,
 *   Daily Cash Closing with independent Officer verification & Manager discrepancy resolution,
 *   and strictly separated `SCHOOL_SALES_ONLY` reporting.
 * - Transactional outbox events (`school_sales.sale_completed`, `school_sales.void_executed`) carrying `X-Correlation-Id`.
 *
 * Internal HTTP Contracts (`/internal/v1/school-sales/*`, S0-7 HMAC-SHA256):
 *  - GET  /internal/v1/school-sales/categories                       (scope: school-sales:read)
 *  - POST /internal/v1/school-sales/categories                       (scope: school-sales:catalog:write)
 *  - POST /internal/v1/school-sales/categories/{categoryId}/rename   (scope: school-sales:catalog:write)
 *  - POST /internal/v1/school-sales/categories/{categoryId}/status   (scope: school-sales:catalog:write)
 *  - GET  /internal/v1/school-sales/inventory                        (scope: school-sales:read)
 *  - POST /internal/v1/school-sales/inventory/initial-stock          (scope: school-sales:inventory:write)
 *  - POST /internal/v1/school-sales/inventory/stock-in               (scope: school-sales:inventory:write)
 *  - POST /internal/v1/school-sales/inventory/adjustment             (scope: school-sales:inventory:write)
 *  - POST /internal/v1/school-sales/inventory/damage                 (scope: school-sales:inventory:write)
 *  - POST /internal/v1/school-sales/returns/inspect                  (scope: school-sales:inventory:write)
 *  - POST /internal/v1/school-sales/sales                            (scope: school-sales:pos:write)
 *  - POST /internal/v1/school-sales/voids/request                    (scope: school-sales:pos:write)
 *  - POST /internal/v1/school-sales/voids/{requestId}/decide         (scope: school-sales:approval:write)
 *  - POST /internal/v1/school-sales/voids/{requestId}/execute        (scope: school-sales:pos:write)
 *  - POST /internal/v1/school-sales/closings/open                    (scope: school-sales:pos:write)
 *  - POST /internal/v1/school-sales/closings/{closingId}/submit      (scope: school-sales:pos:write)
 *  - POST /internal/v1/school-sales/closings/{closingId}/verify      (scope: school-sales:approval:write)
 *  - POST /internal/v1/school-sales/closings/{closingId}/resolve     (scope: school-sales:approval:write)
 *  - GET  /internal/v1/school-sales/reports/reconciliation           (scope: school-sales:read)
 */
final class SchoolSalesServiceApp
{
    private readonly SchoolSalesCategoryManagementService $categories;
    private readonly SchoolSalesInventoryService $inventory;
    private readonly CashSaleService $sales;
    private readonly CashierSaleVoidService $voids;
    private readonly SchoolSalesDailyClosingService $closings;
    private readonly ServiceEventOutbox $outbox;
    private readonly ServiceHttpKernel $kernel;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware,
        ?ServiceStructuredLogger $logger = null
    ) {
        $this->categories = new SchoolSalesCategoryManagementService($pdo);
        $this->inventory = new SchoolSalesInventoryService($pdo);
        $this->sales = new CashSaleService($pdo);
        $this->voids = new CashierSaleVoidService($pdo, new PaymentAuditOutboxService($pdo));
        $this->closings = new SchoolSalesDailyClosingService($pdo);
        $this->outbox = new ServiceEventOutbox($pdo);
        $this->kernel = new ServiceHttpKernel('sms2-school-sales-service', $logger);
        $this->registerRoutes();
    }

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        return $this->kernel->handle($request);
    }

    private function registerRoutes(): void
    {
        // --- Categories (SS-BR-01) ---
        $this->kernel->addRoute('GET', '#^/internal/v1/school-sales/categories$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:read');
            $activeOnly = ($req->query['active_only'] ?? '0') === '1';
            $list = $this->categories->listCategories($activeOnly);
            return ServiceJsonResponse::ok(
                ['service' => 'sms2-school-sales-service', 'categories' => $list, 'count' => count($list)],
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/categories$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:catalog:write');
            $body = $req->jsonBody();
            try {
                $cat = $this->categories->createCategory(
                    (string) ($body['category_code'] ?? ''),
                    (string) ($body['category_name'] ?? ''),
                    (int) ($body['sort_order'] ?? 0),
                    (int) ($body['admin_id'] ?? 0)
                );
            } catch (SchoolSalesCategoryException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $cat), $caller->correlationId, 201);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/categories/(\d+)/rename$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:catalog:write');
            $body = $req->jsonBody();
            try {
                $cat = $this->categories->renameCategory(
                    (int) $m[1],
                    (string) ($body['category_name'] ?? ''),
                    isset($body['sort_order']) ? (int) $body['sort_order'] : null,
                    (int) ($body['admin_id'] ?? 0)
                );
            } catch (SchoolSalesCategoryException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $cat), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/categories/(\d+)/status$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:catalog:write');
            $body = $req->jsonBody();
            try {
                $cat = $this->categories->setCategoryStatus(
                    (int) $m[1],
                    (string) ($body['status'] ?? ''),
                    (int) ($body['admin_id'] ?? 0)
                );
            } catch (SchoolSalesCategoryException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $cat), $caller->correlationId);
        });

        // --- Inventory & Physical Return Inspection (SS-BR-06 & SS-BR-10) ---
        $this->kernel->addRoute('GET', '#^/internal/v1/school-sales/inventory$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:read');
            $lowOnly = ($req->query['low_stock_only'] ?? '0') === '1';
            $items = $this->inventory->stockOverview($lowOnly);
            return ServiceJsonResponse::ok(
                ['service' => 'sms2-school-sales-service', 'items' => $items, 'count' => count($items)],
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/inventory/initial-stock$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:inventory:write');
            $body = $req->jsonBody();
            try {
                $res = $this->inventory->configureInitialStock(
                    (int) ($body['sale_variant_id'] ?? 0),
                    (int) ($body['initial_qty'] ?? 0),
                    (int) ($body['low_stock_threshold'] ?? 0),
                    (int) ($body['admin_id'] ?? 0),
                    (string) ($body['reason'] ?? ''),
                    (string) ($body['idempotency_key'] ?? '')
                );
            } catch (SchoolSalesInventoryException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-school-sales-service'], $res),
                $caller->correlationId,
                ($res['replayed'] ?? false) ? 200 : 201
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/inventory/stock-in$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:inventory:write');
            $body = $req->jsonBody();
            try {
                $res = $this->inventory->recordStockIn(
                    (int) ($body['sale_variant_id'] ?? 0),
                    (int) ($body['qty'] ?? 0),
                    (int) ($body['admin_id'] ?? 0),
                    (string) ($body['reason'] ?? ''),
                    (string) ($body['idempotency_key'] ?? ''),
                    isset($body['low_stock_threshold']) ? (int) $body['low_stock_threshold'] : null
                );
            } catch (SchoolSalesInventoryException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $res), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/inventory/adjustment$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:inventory:write');
            $body = $req->jsonBody();
            try {
                $res = $this->inventory->recordManualAdjustment(
                    (int) ($body['sale_variant_id'] ?? 0),
                    (int) ($body['delta'] ?? 0),
                    (int) ($body['admin_id'] ?? 0),
                    (string) ($body['reason'] ?? ''),
                    (string) ($body['idempotency_key'] ?? ''),
                    isset($body['low_stock_threshold']) ? (int) $body['low_stock_threshold'] : null
                );
            } catch (SchoolSalesInventoryException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $res), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/inventory/damage$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:inventory:write');
            $body = $req->jsonBody();
            try {
                $res = $this->inventory->reportDamageOrDiscrepancy(
                    (int) ($body['sale_variant_id'] ?? 0),
                    (int) ($body['damaged_qty'] ?? 0),
                    (int) ($body['cashier_id'] ?? 0),
                    (string) ($body['reason'] ?? ''),
                    (string) ($body['idempotency_key'] ?? '')
                );
            } catch (SchoolSalesInventoryException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $res), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/returns/inspect$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:inventory:write');
            $body = $req->jsonBody();
            try {
                $res = $this->inventory->inspectReturnAndMaybeRestock(
                    (int) ($body['cashier_sale_void_id'] ?? 0),
                    (int) ($body['sale_variant_id'] ?? 0),
                    (int) ($body['returned_quantity'] ?? 0),
                    (string) ($body['inspection_result'] ?? ''),
                    (string) ($body['inspection_notes'] ?? ''),
                    (int) ($body['inspector_id'] ?? 0),
                    $caller->correlationId
                );
            } catch (SchoolSalesInventoryException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-school-sales-service'], $res),
                $caller->correlationId,
                ($res['replayed'] ?? false) ? 200 : 201
            );
        });

        // --- Cash-Only POS Checkout (SS-BR-04, SS-BR-07, SS-BR-08, SS-BR-09) ---
        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/sales$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:pos:write');
            $body = $req->jsonBody();
            $studentNumber = trim((string) ($body['student_number'] ?? ''));
            if ($studentNumber === '') {
                throw new GatewayRouteException('STUDENT_NUMBER_REQUIRED', 'student_number is required.', 400);
            }
            $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentNumber);

            try {
                $sale = $this->sales->create(
                    $student['student_id'],
                    (int) ($body['cashier_id'] ?? 0),
                    is_array($body['items'] ?? null) ? $body['items'] : [],
                    (string) ($body['cash_received'] ?? ''),
                    (string) ($body['remarks'] ?? ''),
                    (string) ($body['idempotency_key'] ?? ''),
                    (string) ($body['payment_method'] ?? 'Cash')
                );
                $cashSaleId = (int) ($sale['cash_sale_id'] ?? 0);
                if ($cashSaleId > 0 && !($sale['duplicate'] ?? false)) {
                    $this->outbox->publish(
                        ServiceEventOutbox::SERVICE_SCHOOL_SALES,
                        'school_sales.sale_completed',
                        "school-sale-completed:{$cashSaleId}",
                        'cash_sale',
                        (string) $cashSaleId,
                        [
                            'cash_sale_id' => $cashSaleId,
                            'student_number' => $student['student_number'],
                            'cashier_id' => (int) ($body['cashier_id'] ?? 0),
                            'receipt_number' => $sale['receipt_number'] ?? null,
                            'total' => $sale['total'] ?? '0.00',
                            'payment_method' => 'Cash',
                        ],
                        $caller->correlationId
                    );
                }
            } catch (PDOException $e) {
                throw $e;
            } catch (SchoolSalesInventoryException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            } catch (InvalidArgumentException $e) {
                return ServiceJsonResponse::error(422, 'CASH_SALE_INVALID', $e->getMessage(), $caller->correlationId);
            } catch (RuntimeException $e) {
                return ServiceJsonResponse::error(422, 'CASH_SALE_REJECTED', $e->getMessage(), $caller->correlationId);
            }

            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-school-sales-service'], $sale),
                $caller->correlationId,
                ($sale['duplicate'] ?? false) ? 200 : 201
            );
        });

        // --- OR-04 Manager-Approved Void / Refund Workflow ---
        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/voids/request$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:pos:write');
            $body = $req->jsonBody();
            try {
                $res = $this->voids->request(
                    (int) ($body['cash_sale_line_id'] ?? 0),
                    (int) ($body['cashier_id'] ?? 0),
                    (string) ($body['reason'] ?? ''),
                    [
                        'user_name' => (string) ($body['actor_name'] ?? 'Cashier'),
                        'role_key' => 'cashier',
                    ]
                );
            } catch (CashierSaleVoidException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-school-sales-service'], $res),
                $caller->correlationId,
                ($res['duplicate_request'] ?? false) ? 200 : 201
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/voids/(\d+)/decide$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:approval:write');
            $body = $req->jsonBody();
            try {
                $res = $this->voids->decide(
                    (int) $m[1],
                    (int) ($body['manager_id'] ?? 0),
                    !empty($body['approve']),
                    (string) ($body['note'] ?? ''),
                    [
                        'user_name' => (string) ($body['actor_name'] ?? 'Accounting Manager'),
                        'role_key' => 'accounting_manager',
                    ]
                );
            } catch (CashierSaleVoidException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $res), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/voids/(\d+)/execute$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:pos:write');
            $body = $req->jsonBody();
            try {
                $res = $this->voids->execute(
                    (int) $m[1],
                    (int) ($body['cashier_id'] ?? 0),
                    [
                        'user_name' => (string) ($body['actor_name'] ?? 'Cashier'),
                        'role_key' => 'cashier',
                    ]
                );
                $voidId = (int) ($res['cashier_sale_void_id'] ?? 0);
                if ($voidId > 0 && !($res['duplicate_execution'] ?? false)) {
                    $this->outbox->publish(
                        ServiceEventOutbox::SERVICE_SCHOOL_SALES,
                        'school_sales.void_executed',
                        "school-sale-void-executed:{$voidId}",
                        'cashier_sale_void',
                        (string) $voidId,
                        [
                            'cashier_sale_void_id' => $voidId,
                            'request_id' => (int) $m[1],
                            'cashier_id' => (int) ($body['cashier_id'] ?? 0),
                            'refund_total' => $res['refund_total'] ?? '0.00',
                        ],
                        $caller->correlationId
                    );
                }
            } catch (CashierSaleVoidException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $res), $caller->correlationId);
        });

        // --- Daily Cash Closing & Independent Verification (SS-BR-11) ---
        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/closings/open$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:pos:write');
            $body = $req->jsonBody();
            try {
                $res = $this->closings->openShift(
                    (string) ($body['business_date'] ?? ''),
                    (int) ($body['cashier_id'] ?? 0),
                    (string) ($body['opening_cash'] ?? ''),
                    $caller->correlationId
                );
            } catch (SchoolSalesClosingException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $res), $caller->correlationId, 201);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/closings/(\d+)/submit$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:pos:write');
            $body = $req->jsonBody();
            try {
                $res = $this->closings->submitClosing(
                    (int) $m[1],
                    (int) ($body['cashier_id'] ?? 0),
                    (string) ($body['actual_cash'] ?? ''),
                    (string) ($body['remarks'] ?? ''),
                    $caller->correlationId
                );
            } catch (SchoolSalesClosingException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $res), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/closings/(\d+)/verify$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:approval:write');
            $body = $req->jsonBody();
            try {
                $res = $this->closings->verifyClosing(
                    (int) $m[1],
                    (int) ($body['officer_id'] ?? 0),
                    (string) ($body['remarks'] ?? ''),
                    !empty($body['escalate']),
                    $caller->correlationId
                );
            } catch (SchoolSalesClosingException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $res), $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/school-sales/closings/(\d+)/resolve$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:approval:write');
            $body = $req->jsonBody();
            try {
                $res = $this->closings->resolveEscalatedDiscrepancy(
                    (int) $m[1],
                    (int) ($body['manager_id'] ?? 0),
                    (string) ($body['remarks'] ?? ''),
                    $caller->correlationId
                );
            } catch (SchoolSalesClosingException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $res), $caller->correlationId);
        });

        // --- Separated School Sales & Reconciliation Report (SS-BR-12) ---
        $this->kernel->addRoute('GET', '#^/internal/v1/school-sales/reports/reconciliation$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'school-sales:read');
            $start = trim((string) ($req->query['start_date'] ?? ''));
            $end = trim((string) ($req->query['end_date'] ?? ''));
            try {
                $report = $this->closings->salesAndReconciliationReport($start, $end);
            } catch (SchoolSalesClosingException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(array_merge(['service' => 'sms2-school-sales-service'], $report), $caller->correlationId);
        });
    }
}
