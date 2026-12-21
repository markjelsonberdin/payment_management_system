<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/../../../modules/payment/includes/bank_recon/BankReconciliationService.php';
require_once __DIR__ . '/../../../modules/payment/includes/bank_recon/BankReconciliationWorkflowService.php';

/**
 * Phase 8 (Bank Reconciliation Service): Standalone HTTP App wrapping authoritative
 * `BankReconciliationService` & `BankReconciliationWorkflowService`.
 *
 * Strictly enforces:
 * - Zero duplicated reconciliation logic, zero PHP floats (`PaymentMoney` integer centavos only).
 * - V-01 clean: zero direct SQL writes to `payments` (confirming a Pending payment match never auto-posts/allocates).
 * - AUB CSV SHA-256 duplicate file rejection, exact duplicate row skipping, near-duplicate flagging,
 *   atomic rollback on malformed CSV, 1-to-many shared bank row <-> Payment Concern linking,
 *   exception lifecycle, Not Applicable with mandatory reason, completion blocking & reopen with mandatory reason.
 * - Transactional outbox events (`reconciliation.statement_imported`, `reconciliation.completed`) with `X-Correlation-Id`.
 *
 * Internal HTTP Contracts (`/internal/v1/bank-reconciliation/*`, S0-7 HMAC-SHA256):
 *  - POST /internal/v1/bank-reconciliation/statements/import                  (scope: bank-recon:import)
 *  - GET  /internal/v1/bank-reconciliation/statements/{statementId}/overview  (scope: bank-recon:read)
 *  - POST /internal/v1/bank-reconciliation/statements/{statementId}/complete  (scope: bank-recon:write)
 *  - POST /internal/v1/bank-reconciliation/statements/{statementId}/reopen    (scope: bank-recon:write)
 *  - GET  /internal/v1/bank-reconciliation/transactions                       (scope: bank-recon:read)
 *  - GET  /internal/v1/bank-reconciliation/rows/{bankRowId}                   (scope: bank-recon:read)
 *  - POST /internal/v1/bank-reconciliation/rows/{bankRowId}/evaluate          (scope: bank-recon:write)
 *  - POST /internal/v1/bank-reconciliation/rows/{bankRowId}/confirm-match     (scope: bank-recon:write)
 *  - POST /internal/v1/bank-reconciliation/rows/{bankRowId}/unlink-match      (scope: bank-recon:write)
 *  - POST /internal/v1/bank-reconciliation/rows/{bankRowId}/investigate       (scope: bank-recon:write)
 *  - POST /internal/v1/bank-reconciliation/rows/{bankRowId}/not-applicable    (scope: bank-recon:write)
 *  - POST /internal/v1/bank-reconciliation/rows/{bankRowId}/link-concern      (scope: bank-recon:write)
 *  - GET  /internal/v1/bank-reconciliation/payments/search                    (scope: bank-recon:read)
 *  - GET  /internal/v1/bank-reconciliation/audit                              (scope: bank-recon:read)
 */
final class BankReconciliationServiceApp
{
    private readonly BankReconciliationService $importer;
    private readonly BankReconciliationWorkflowService $workflow;
    private readonly ServiceEventOutbox $outbox;
    private readonly ServiceHttpKernel $kernel;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware,
        ?ServiceStructuredLogger $logger = null
    ) {
        $this->importer = new BankReconciliationService($pdo);
        $this->workflow = new BankReconciliationWorkflowService($pdo);
        $this->outbox = new ServiceEventOutbox($pdo);
        $this->kernel = new ServiceHttpKernel('sms2-bank-reconciliation-service', $logger);
        $this->registerRoutes();
    }

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        return $this->kernel->handle($request);
    }

    private function registerRoutes(): void
    {
        $this->kernel->addRoute('POST', '#^/internal/v1/bank-reconciliation/statements/import$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:import');
            $body = $req->jsonBody();

            $filename = trim((string) ($body['filename'] ?? ''));
            $csvContent = (string) ($body['csv_content'] ?? '');
            $uploaderId = (int) ($body['uploader_id'] ?? 0);

            if ($filename === '' || trim($csvContent) === '' || $uploaderId <= 0) {
                return ServiceJsonResponse::error(
                    422,
                    'INVALID_STATEMENT_CSV',
                    'filename, non-empty csv_content, and positive uploader_id are required.',
                    $caller->correlationId
                );
            }

            $tmpPath = tempnam(sys_get_temp_dir(), 'sms2_aub_');
            if ($tmpPath === false) {
                return ServiceJsonResponse::error(500, 'IMPORT_STORAGE_ERROR', 'Unable to stage CSV for import.', $caller->correlationId);
            }

            try {
                file_put_contents($tmpPath, $csvContent);
                $result = $this->importer->importAUBStatement($tmpPath, $uploaderId, $filename);
                $statementId = (int) ($result['statement_id'] ?? 0);
                if ($statementId > 0) {
                    $this->outbox->publish(
                        ServiceEventOutbox::SERVICE_BANK_RECONCILIATION,
                        'reconciliation.statement_imported',
                        "bank-statement-imported:{$statementId}",
                        'bank_statement',
                        (string) $statementId,
                        [
                            'statement_id' => $statementId,
                            'filename' => $filename,
                            'uploader_id' => $uploaderId,
                            'rows_imported' => (int) ($result['rows_imported'] ?? 0),
                            'rows_skipped_exact_duplicate' => (int) ($result['rows_skipped_exact_duplicate'] ?? 0),
                            'rows_flagged_near_duplicate' => (int) ($result['rows_flagged_near_duplicate'] ?? 0),
                        ],
                        $caller->correlationId
                    );
                }

                return ServiceJsonResponse::ok(
                    array_merge(['service' => 'sms2-bank-reconciliation-service'], $result),
                    $caller->correlationId,
                    201
                );
            } catch (PDOException|Error $e) {
                throw $e;
            } catch (Throwable $e) {
                $msg = $e->getMessage();
                if (stripos($msg, 'already been uploaded') !== false) {
                    return ServiceJsonResponse::error(409, 'DUPLICATE_STATEMENT_FILE', $msg, $caller->correlationId);
                }
                return ServiceJsonResponse::error(422, 'INVALID_STATEMENT_CSV', $msg, $caller->correlationId);
            } finally {
                if (is_file($tmpPath)) {
                    @unlink($tmpPath);
                }
            }
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/bank-reconciliation/statements/(\d+)/overview$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:read');
            try {
                $overview = $this->workflow->getStatementOverview((int) $m[1]);
            } catch (BankReconciliationWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service'], $overview),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/bank-reconciliation/statements/(\d+)/complete$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:write');
            $statementId = (int) $m[1];
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->completeStatement(
                    $statementId,
                    (int) ($body['actor_id'] ?? 0),
                    (string) ($body['actor_role'] ?? '')
                );
                $this->outbox->publish(
                    ServiceEventOutbox::SERVICE_BANK_RECONCILIATION,
                    ServiceEventOutbox::EVENT_RECONCILIATION_COMPLETED,
                    "bank-statement-completed:{$statementId}:{$caller->correlationId}",
                    'bank_statement',
                    (string) $statementId,
                    [
                        'statement_id' => $statementId,
                        'completed_by' => (int) ($body['actor_id'] ?? 0),
                        'completed_at' => $res['completed_at'] ?? null,
                        'total_transactions' => (int) ($res['total_transactions'] ?? 0),
                    ],
                    $caller->correlationId
                );
            } catch (BankReconciliationWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service'], $res),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/bank-reconciliation/statements/(\d+)/reopen$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:write');
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->reopenStatement(
                    (int) $m[1],
                    (int) ($body['actor_id'] ?? 0),
                    (string) ($body['actor_role'] ?? ''),
                    (string) ($body['reason'] ?? '')
                );
            } catch (BankReconciliationWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service'], $res),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/bank-reconciliation/transactions$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:read');
            $list = $this->workflow->listTransactions([
                'statement_id' => isset($req->query['statement_id']) && $req->query['statement_id'] !== '' ? (int) $req->query['statement_id'] : null,
                'status' => (string) ($req->query['status'] ?? ''),
                'near_duplicate_only' => ($req->query['near_duplicate_only'] ?? '0') === '1',
                'q' => (string) ($req->query['q'] ?? ''),
                'page' => (int) ($req->query['page'] ?? 1),
                'page_size' => (int) ($req->query['page_size'] ?? 25),
            ]);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service', 'rows' => $list['items']], $list),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/bank-reconciliation/rows/(\d+)$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:read');
            try {
                $detail = $this->workflow->getRowDetail((int) $m[1]);
            } catch (BankReconciliationWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service'], $detail),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/bank-reconciliation/rows/(\d+)/evaluate$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:write');
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->evaluateRowCandidates(
                    (int) $m[1],
                    true,
                    isset($body['actor_id']) ? (int) $body['actor_id'] : null
                );
            } catch (BankReconciliationWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service'], $res),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/bank-reconciliation/rows/(\d+)/confirm-match$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:write');
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->confirmMatch(
                    (int) $m[1],
                    (int) ($body['payment_id'] ?? 0),
                    (int) ($body['actor_id'] ?? 0),
                    (string) ($body['actor_role'] ?? ''),
                    (string) ($body['notes'] ?? ''),
                    !empty($body['discrepancy_resolved'])
                );
            } catch (BankReconciliationWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service'], $res),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/bank-reconciliation/rows/(\d+)/unlink-match$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:write');
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->unlinkMatch(
                    (int) $m[1],
                    (int) ($body['actor_id'] ?? 0),
                    (string) ($body['actor_role'] ?? ''),
                    (string) ($body['reason'] ?? '')
                );
            } catch (BankReconciliationWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service'], $res),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/bank-reconciliation/rows/(\d+)/investigate$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:write');
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->investigateException(
                    (int) $m[1],
                    (int) ($body['actor_id'] ?? 0),
                    (string) ($body['actor_role'] ?? ''),
                    (string) ($body['notes'] ?? '')
                );
            } catch (BankReconciliationWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service'], $res),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/bank-reconciliation/rows/(\d+)/not-applicable$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:write');
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->markNotApplicable(
                    (int) $m[1],
                    (int) ($body['actor_id'] ?? 0),
                    (string) ($body['actor_role'] ?? ''),
                    (string) ($body['reason'] ?? '')
                );
            } catch (BankReconciliationWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service'], $res),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/bank-reconciliation/rows/(\d+)/link-concern$#', function (GatewayHttpRequest $req, array $m): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:write');
            $body = $req->jsonBody();
            try {
                $res = $this->workflow->linkConcernToBankRow(
                    (int) $m[1],
                    (int) ($body['concern_id'] ?? 0),
                    (int) ($body['actor_id'] ?? 0),
                    (string) ($body['actor_role'] ?? ''),
                    (string) ($body['notes'] ?? '')
                );
            } catch (BankReconciliationWorkflowException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-bank-reconciliation-service'], $res),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/bank-reconciliation/payments/search$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:read');
            $hits = $this->workflow->searchCandidatePayments([
                'query' => (string) ($req->query['query'] ?? ''),
                'amount' => (string) ($req->query['amount'] ?? ''),
                'payment_status' => (string) ($req->query['payment_status'] ?? ''),
                'only_unmatched' => ($req->query['include_matched'] ?? '0') !== '1',
            ]);
            return ServiceJsonResponse::ok(
                ['service' => 'sms2-bank-reconciliation-service', 'payments' => $hits, 'count' => count($hits)],
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/bank-reconciliation/audit$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'bank-recon:read');
            $sid = isset($req->query['statement_id']) && $req->query['statement_id'] !== '' ? (int) $req->query['statement_id'] : null;
            $rid = isset($req->query['bank_row_id']) && $req->query['bank_row_id'] !== '' ? (int) $req->query['bank_row_id'] : null;
            $events = $this->workflow->getAuditHistory($sid, $rid);
            return ServiceJsonResponse::ok(
                ['service' => 'sms2-bank-reconciliation-service', 'events' => $events, 'count' => count($events)],
                $caller->correlationId
            );
        });
    }
}
