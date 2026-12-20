<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/FeeCatalogueServiceApp.php';

$dsn = (string) (getenv('PAYMENT_DB_DSN') ?: '');
$user = (string) (getenv('PAYMENT_DB_USER') ?: '');
$pass = (string) (getenv('PAYMENT_DB_PASS') ?: '');
if ($dsn === '') {
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => 'SERVICE_NOT_CONFIGURED']);
    exit;
}

$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$middleware = new ServiceGatewayMiddleware(new ServiceRequestVerifier(new EnvServiceKeyStore()));
$app = new FeeCatalogueServiceApp($pdo, $middleware);
$app->handle(GatewayHttpRequest::fromGlobals())->emit();
