<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

require_once __DIR__ . '/src/NotificationServiceApp.php';
$coreDbBootstrap = dirname(__DIR__, 2) . '/config/database.php';
if (is_file($coreDbBootstrap)) {
    require_once $coreDbBootstrap;
}

$dsn = (string) (getenv('PAYMENT_DB_DSN') ?: '');
$user = (string) (getenv('PAYMENT_DB_USER') ?: '');
$pass = (string) (getenv('PAYMENT_DB_PASS') ?: '');
if ($dsn === '') {
    fwrite(STDERR, "PAYMENT_DB_DSN is required.\n");
    exit(2);
}

$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("SET time_zone = '+08:00'");

$opts = getopt('', ['limit:', 'worker-id:']);
$limit = isset($opts['limit']) ? max(1, min(200, (int) $opts['limit'])) : 25;
$workerId = isset($opts['worker-id']) && is_string($opts['worker-id']) && trim($opts['worker-id']) !== ''
    ? trim($opts['worker-id'])
    : ('notification-worker-' . getmypid());

$app = new NotificationServiceApp($pdo, new ServiceGatewayMiddleware(new ServiceRequestVerifier(new EnvServiceKeyStore())));
$res = $app->consumeOutboxBatch($workerId, $limit);
echo json_encode(['ok' => true, 'result' => $res], JSON_UNESCAPED_SLASHES) . "\n";
