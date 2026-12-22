<?php
declare(strict_types=1);

require_once __DIR__ . '/ServiceCorrelation.php';
require_once __DIR__ . '/ServiceStructuredLogger.php';
require_once __DIR__ . '/ServiceJsonResponse.php';

/**
 * Phase 1 (P1-01 / P1-02): Lightweight reusable HTTP front controller for extracted SMS2 services.
 *
 * Guarantees:
 * - Every request receives a validated UUID v4 `X-Correlation-Id` (preserved or generated).
 * - Every response (2xx, 4xx, 5xx) echoes `X-Correlation-Id` in headers and JSON body.
 * - `ServiceAuthException` & `GatewayRouteException` map to safe HTTP envelopes.
 * - Uncaught `Throwable` is logged as structured JSON to stderr and returns a generic HTTP 500
 *   without leaking stack traces, SQL errors, credentials, or internal file paths.
 */
final class ServiceHttpKernel
{
    /** @var list<array{method:string,pattern:string,handler:callable}> */
    private array $routes = [];

    private readonly ServiceStructuredLogger $logger;

    public function __construct(
        private readonly string $serviceName,
        ?ServiceStructuredLogger $logger = null
    ) {
        $this->logger = $logger ?? new ServiceStructuredLogger($serviceName);
    }

    /**
     * @param callable(GatewayHttpRequest,array<int,string>,string):GatewayHttpResponse $handler
     */
    public function addRoute(string $method, string $regexPattern, callable $handler): self
    {
        $this->routes[] = [
            'method' => strtoupper(trim($method)),
            'pattern' => $regexPattern,
            'handler' => $handler,
        ];
        return $this;
    }

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        $method = strtoupper($request->method);
        $path = rtrim($request->path(), '/') ?: '/';
        $cid = ServiceCorrelation::resolveFromHeaders($request->headers);

        try {
            foreach ($this->routes as $route) {
                if ($route['method'] !== $method) {
                    continue;
                }
                if (preg_match($route['pattern'], $path, $matches) === 1) {
                    $response = ($route['handler'])($request, $matches, $cid);
                    if (!($response instanceof GatewayHttpResponse)) {
                        throw new RuntimeException('Route handler must return GatewayHttpResponse.');
                    }
                    if (!isset($response->headers['X-Correlation-Id'])) {
                        $headers = array_merge($response->headers, ['X-Correlation-Id' => $cid]);
                        return new GatewayHttpResponse($response->status, $response->body, $headers);
                    }
                    return $response;
                }
            }

            return ServiceJsonResponse::error(404, 'ROUTE_NOT_FOUND', 'Requested service endpoint was not found.', $cid);
        } catch (ServiceAuthException $e) {
            $this->logger->warning('Service request authentication rejected', $cid, [
                'method' => $method,
                'path' => $path,
                'error_code' => $e->errorCode,
                'http_status' => $e->httpStatus,
                'reason' => $e->reason,
            ]);
            return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, 'Authentication rejected.', $cid);
        } catch (GatewayRouteException $e) {
            return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $cid);
        } catch (Throwable $e) {
            $this->logger->error('Unhandled service exception', $cid, [
                'method' => $method,
                'path' => $path,
                'exception_class' => get_class($e),
                'code' => $e->getCode(),
                'file' => basename($e->getFile()),
                'line' => $e->getLine(),
            ]);
            return ServiceJsonResponse::error(
                500,
                'SERVICE_INTERNAL_ERROR',
                'An unexpected service error occurred. Please retry or reference the correlation ID.',
                $cid
            );
        }
    }

    public function serviceName(): string
    {
        return $this->serviceName;
    }
}
