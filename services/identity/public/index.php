<?php
declare(strict_types=1);

/**
 * HTTP Front Controller for Standalone SMS2 Identity & Access Microservice (`services/identity`).
 */
require_once __DIR__ . '/../src/IdentityServiceApp.php';

$host = getenv('CORE_DB_HOST') ?: (getenv('SMS2_DB_HOST') ?: '127.0.0.1');
$port = getenv('CORE_DB_PORT') ?: (getenv('SMS2_DB_PORT') ?: '3306');
$dbName = getenv('CORE_DB_NAME') ?: (getenv('SMS2_DB_DATABASE') ?: 'pms_core_db');
$user = getenv('CORE_DB_USER') ?: (getenv('SMS2_DB_USERNAME') ?: '');
$pass = getenv('CORE_DB_PASS') ?: (getenv('SMS2_DB_PASSWORD') ?: '');

$logger = new ServiceStructuredLogger('sms2-identity-service');
$request = GatewayHttpRequest::fromGlobals();
$cid = $request->correlationId();

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $dbName),
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $pdo->exec("SET time_zone = '+08:00'");
} catch (Throwable $e) {
    $logger->error('Identity Core DB connection unavailable', $cid, ['exception_class' => get_class($e)]);
    ServiceJsonResponse::error(503, 'IDENTITY_DB_UNAVAILABLE', 'Identity service database is temporarily unavailable.', $cid)->emit();
    exit(0);
}

$verifier = new ServiceRequestVerifier(new EnvServiceKeyStore());
$middleware = new ServiceGatewayMiddleware($verifier);
$app = new IdentityServiceApp($pdo, $middleware, $logger);
$app->handle($request)->emit();
