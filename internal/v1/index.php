<?php
declare(strict_types=1);

/**
 * Strangler API Gateway Front Controller for `/internal/v1/...` (Service-to-Service HTTP Contracts)
 */
require_once __DIR__ . '/../../config/config.php';
require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
require_once ROOT_PATH . '/modules/payment/includes/gateway/StranglerGatewayRouter.php';

global $pdo;
$verifier = new ServiceRequestVerifier(new EnvServiceKeyStore());
$middleware = new ServiceGatewayMiddleware($verifier);
$router = new StranglerGatewayRouter($pdo, $middleware);

$request = GatewayHttpRequest::fromGlobals();
$response = $router->handle($request);
$response->emit();
