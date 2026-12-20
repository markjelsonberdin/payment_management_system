<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';
require_once __DIR__ . '/../../../modules/payment/includes/FeeSchedulePublishedReader.php';
require_once __DIR__ . '/../../../modules/payment/includes/ServiceSettingsRepository.php';

/**
 * Extraction Package 3: SMS2 Fee Catalogue & Policy Microservice.
 *
 * Exposes the exact read contracts owned by Fee Catalogue & Policy:
 * - GET /internal/v1/terms/{termId}/published-fee-schedule (scope: fee-catalogue:read) — FS-T11 byte-for-byte parity
 * - GET /internal/v1/fee-policy                            (scope: fee-catalogue:fee-policy:read) — S0-6 fee_policy_config
 * - GET /internal/v1/school-sales/catalog                  (scope: fee-catalogue:school-sales:read)
 *
 * Rollback: route `/internal/v1/...` back to monolith `internal/v1/index.php` (`StranglerGatewayRouter`).
 */
final class FeeCatalogueServiceApp
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware
    ) {}

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        $method = strtoupper($request->method);
        $path = rtrim($request->path(), '/') ?: '/';
        $cid = (string) ($request->headers['X-Correlation-Id'] ?? $request->headers['x-correlation-id'] ?? '');

        try {
            if ($method === 'GET' && preg_match('#^/internal/v1/terms/(\d+)/published-fee-schedule$#', $path, $m)) {
                $caller = $this->middleware->authenticate($request, 'fee-catalogue:read');
                $schedule = (new FeeSchedulePublishedReader($this->pdo))->publishedSchedule((int) $m[1]);
                return $this->ok($caller, $schedule);
            }

            if ($method === 'GET' && $path === '/internal/v1/fee-policy') {
                $caller = $this->middleware->authenticate($request, 'fee-catalogue:fee-policy:read');
                $policy = (new ServiceSettingsRepository($this->pdo))
                    ->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', 'absorb_by_school');
                return $this->ok($caller, [
                    'service' => 'sms2-fee-catalogue-service',
                    'fee_policy' => $policy,
                    'owner' => ServiceSettingsRepository::OWNER_FEE_POLICY,
                ]);
            }

            if ($method === 'GET' && $path === '/internal/v1/school-sales/catalog') {
                $caller = $this->middleware->authenticate($request, 'fee-catalogue:school-sales:read');
                $stmt = $this->pdo->query(
                    "SELECT i.sale_item_id, i.item_code, i.item_name, i.status,
                            v.sale_variant_id, v.variant_code, v.variant_name, v.sku, v.status AS variant_status
                     FROM school_sale_items i
                     LEFT JOIN school_sale_item_variants v ON v.sale_item_id = i.sale_item_id
                     WHERE i.status = 'Active'
                     ORDER BY i.sale_item_id ASC, v.sale_variant_id ASC
                     LIMIT 500"
                );
                return $this->ok($caller, [
                    'service' => 'sms2-fee-catalogue-service',
                    'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
                ]);
            }

            return $this->error(404, 'ROUTE_NOT_FOUND', 'Fee Catalogue endpoint not found.', $cid);
        } catch (ServiceAuthException $e) {
            return $this->error($e->httpStatus, $e->errorCode, 'Authentication rejected.', $cid);
        } catch (PublishedFeeScheduleException $e) {
            $status = $e->errorCode === PublishedFeeScheduleException::TERM_NOT_FOUND ? 404 : 422;
            return $this->error($status, $e->errorCode, $e->getMessage(), $cid);
        } catch (GatewayRouteException $e) {
            return $this->error($e->httpStatus, $e->errorCode, $e->getMessage(), $cid);
        } catch (Throwable $e) {
            error_log('FeeCatalogueServiceApp error: ' . $e->getMessage());
            return $this->error(500, 'FEE_CATALOGUE_ERROR', 'Fee catalogue service error.', $cid);
        }
    }

    /** @param array<string,mixed> $data */
    private function ok(VerifiedServiceCaller $caller, array $data): GatewayHttpResponse
    {
        return new GatewayHttpResponse(200, ['ok' => true, 'correlation_id' => $caller->correlationId, 'data' => $data], ['X-Correlation-Id' => $caller->correlationId]);
    }

    private function error(int $status, string $code, string $message, string $cid): GatewayHttpResponse
    {
        return new GatewayHttpResponse($status, ['ok' => false, 'error' => $code, 'message' => $message, 'correlation_id' => $cid !== '' ? $cid : null]);
    }
}
