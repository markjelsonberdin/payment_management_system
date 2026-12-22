<?php
declare(strict_types=1);

/**
 * Health & Readiness probe for SMS2 Identity & Access Microservice (`services/identity`).
 * Never leaks credentials, hostnames, or SQL exception details.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$mode = strtolower(trim((string) ($_GET['mode'] ?? 'live')));
if ($mode !== 'ready') {
    http_response_code(200);
    echo json_encode(['status' => 'ok', 'service' => 'sms2-identity-service', 'mode' => 'liveness'], JSON_UNESCAPED_SLASHES);
    exit(0);
}

$host = getenv('CORE_DB_HOST') ?: (getenv('SMS2_DB_HOST') ?: '127.0.0.1');
$port = getenv('CORE_DB_PORT') ?: (getenv('SMS2_DB_PORT') ?: '3306');
$dbName = getenv('CORE_DB_NAME') ?: (getenv('SMS2_DB_DATABASE') ?: 'pms_core_db');
$user = getenv('CORE_DB_USER') ?: (getenv('SMS2_DB_USERNAME') ?: '');
$pass = getenv('CORE_DB_PASS') ?: (getenv('SMS2_DB_PASSWORD') ?: '');

$dbUp = false;
$latencyMs = null;
$start = microtime(true);
try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $dbName),
        $user,
        $pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
    );
    $pdo->query('SELECT 1')->fetchColumn();
    $dbUp = true;
    $latencyMs = (int) round((microtime(true) - $start) * 1000);
} catch (Throwable) {
    $dbUp = false;
}

$keysConfigured = trim((string) (getenv('PAYMENT_SERVICE_KEYS') ?: '')) !== '';
$status = $dbUp ? 200 : 503;
http_response_code($status);
echo json_encode([
    'status' => $dbUp ? 'ready' : 'degraded',
    'service' => 'sms2-identity-service',
    'mode' => 'readiness',
    'dependencies' => [
        'core_db' => ['status' => $dbUp ? 'up' : 'down', 'latency_ms' => $latencyMs],
        'service_identity_keys_configured' => $keysConfigured,
    ],
], JSON_UNESCAPED_SLASHES);
