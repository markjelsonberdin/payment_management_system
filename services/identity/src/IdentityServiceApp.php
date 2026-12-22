<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/IdentityAuthService.php';

/**
 * Phase 2 (ADR-001 Service #1): Standalone Identity & Access Microservice HTTP App.
 *
 * Built on Phase 1 `ServiceHttpKernel`, `ServiceGatewayMiddleware` (S0-7 HMAC-SHA256),
 * `ServiceJsonResponse`, and `ServiceStructuredLogger`.
 *
 * Internal HTTP Contracts (`/internal/v1/identity/*`):
 *  - POST /internal/v1/identity/authenticate                 (scope: identity:auth:verify)
 *  - POST /internal/v1/identity/authorize                    (scope: identity:rbac:read)
 *  - GET  /internal/v1/identity/users/{id}                   (scope: identity:users:read)
 *  - GET  /internal/v1/identity/roles/{roleKey}/permissions  (scope: identity:rbac:read)
 *  - POST /internal/v1/identity/rate-limit/check             (scope: identity:auth:verify)
 */
final class IdentityServiceApp
{
    private readonly IdentityAuthService $authService;
    private readonly ServiceHttpKernel $kernel;

    public function __construct(
        PDO $corePdo,
        private readonly ServiceGatewayMiddleware $middleware,
        ?ServiceStructuredLogger $logger = null
    ) {
        $this->authService = new IdentityAuthService($corePdo);
        $this->kernel = new ServiceHttpKernel('sms2-identity-service', $logger);
        $this->registerRoutes();
    }

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        try {
            return $this->kernel->handle($request);
        } catch (IdentityDomainException $e) {
            return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $request->correlationId());
        }
    }

    private function registerRoutes(): void
    {
        $this->kernel->addRoute('POST', '#^/internal/v1/identity/authenticate$#', function (GatewayHttpRequest $req, array $params, string $cid): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'identity:auth:verify');
            $body = $req->jsonBody();
            $login = (string) ($body['login'] ?? '');
            $password = (string) ($body['password'] ?? '');
            $clientIp = (string) ($body['client_ip'] ?? '');

            $result = $this->authService->authenticate($login, $password, $clientIp);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-identity-service'], $result),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/identity/authorize$#', function (GatewayHttpRequest $req, array $params, string $cid): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'identity:rbac:read');
            $body = $req->jsonBody();
            $userId = (int) ($body['user_id'] ?? 0);
            $permission = trim((string) ($body['permission'] ?? ''));
            if ($userId <= 0 || $permission === '') {
                throw new GatewayRouteException('INVALID_AUTHZ_PAYLOAD', 'user_id and permission are required.', 400);
            }
            $decision = $this->authService->checkPermission($userId, $permission);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-identity-service'], $decision),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/identity/users/(\d+)$#', function (GatewayHttpRequest $req, array $params, string $cid): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'identity:users:read');
            try {
                $profile = $this->authService->getActorProfile((int) $params[1]);
            } catch (IdentityDomainException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-identity-service'], $profile),
                $caller->correlationId
            );
        });

        $this->kernel->addRoute('GET', '#^/internal/v1/identity/roles/([a-z0-9_]{2,40})/permissions$#', function (GatewayHttpRequest $req, array $params, string $cid): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'identity:rbac:read');
            try {
                $perms = $this->authService->effectivePermissionsForRole($params[1]);
            } catch (IdentityDomainException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok([
                'service' => 'sms2-identity-service',
                'role_key' => IdentityRoleCatalog::normalizeRole($params[1]),
                'effective_permissions' => $perms,
            ], $caller->correlationId);
        });

        $this->kernel->addRoute('POST', '#^/internal/v1/identity/rate-limit/check$#', function (GatewayHttpRequest $req, array $params, string $cid): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'identity:auth:verify');
            $body = $req->jsonBody();
            $scopeKey = (string) ($body['scope_key'] ?? '');
            $maxAttempts = (int) ($body['max_attempts'] ?? 60);
            $windowSeconds = (int) ($body['window_seconds'] ?? 60);
            $clientIp = (string) ($body['client_ip'] ?? '');

            try {
                $res = $this->authService->consumeRateLimit($scopeKey, $maxAttempts, $windowSeconds, $clientIp);
            } catch (IdentityDomainException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }

            if (!$res['allowed']) {
                return ServiceJsonResponse::error(
                    429,
                    'RATE_LIMIT_EXCEEDED',
                    'Rate limit exceeded for this scope. Retry after window expires.',
                    $caller->correlationId
                );
            }

            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-identity-service'], $res),
                $caller->correlationId
            );
        });
    }
}
