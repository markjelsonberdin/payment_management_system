<?php
declare(strict_types=1);

/**
 * HTTP Front Controller for Standalone SMS2 Reporting & Analytics Microservice (`services/reporting`).
 * Connects strictly using least-privilege SELECT-only `svc_reporting` DB credentials.
 */
require_once __DIR__ . '/../src/ReportingServiceApp.php';

$host = getenv('PAYMENT_DB_HOST') ?: '127.0.0.1';
$port = getenv('PAYMENT_DB_PORT') ?: '3306';
$dbName = getenv('PAYMENT_DB_NAME') ?: (getenv('PAYMENT_DB_DATABASE') ?: 'payment_db');
$user = getenv('PAYMENT_DB_USER') ?: '';
$pass = getenv('PAYMENT_DB_PASS') ?: '';

$logger = new ServiceStructuredLogger('sms2-reporting-service');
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
    $logger->error('Reporting DB connection unavailable', $cid, ['exception_class' => get_class($e)]);
    ServiceJsonResponse::error(503, 'REPORTING_DB_UNAVAILABLE', 'Reporting database is temporarily unavailable.', $cid)->emit();
    exit(0);
}

$verifier = new ServiceRequestVerifier(new EnvServiceKeyStore());
$middleware = new ServiceGatewayMiddleware($verifier);
$app = new ReportingServiceApp($pdo, $middleware, $logger);
$app->handle($request)->emit();
