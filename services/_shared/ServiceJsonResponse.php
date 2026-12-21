<?php
declare(strict_types=1);

require_once __DIR__ . '/../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';

/**
 * Phase 1 (P1-01 / P1-02): Standardized safe JSON response builder for all SMS2 microservices.
 *
 * Always echoes `X-Correlation-Id` in both HTTP response headers and JSON body.
 */
final class ServiceJsonResponse
{
    /**
     * @param array<string,mixed>  $data
     * @param array<string,string> $extraHeaders
     */
    public static function ok(array $data, string $correlationId, int $status = 200, array $extraHeaders = []): GatewayHttpResponse
    {
        $headers = array_merge($extraHeaders, ['X-Correlation-Id' => $correlationId]);
        return new GatewayHttpResponse(
            $status,
            [
                'ok' => true,
                'correlation_id' => $correlationId,
                'data' => $data,
            ],
            $headers
        );
    }

    /**
     * @param array<string,string> $extraHeaders
     */
    public static function error(
        int $status,
        string $errorCode,
        string $safeMessage,
        string $correlationId,
        array $extraHeaders = []
    ): GatewayHttpResponse {
        $headers = array_merge($extraHeaders, ['X-Correlation-Id' => $correlationId]);
        return new GatewayHttpResponse(
            $status,
            [
                'ok' => false,
                'error' => $errorCode,
                'message' => $safeMessage,
                'correlation_id' => $correlationId,
            ],
            $headers
        );
    }
}
