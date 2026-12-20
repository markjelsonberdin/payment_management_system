<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$wantsReady = (strtolower((string) ($_GET['mode'] ?? '')) === 'ready') || (($_GET['ready'] ?? '') === '1');
if (!$wantsReady) {
    http_response_code(200);
    echo json_encode(['status' => 'ok', 'service' => 'sms2-fee-catalogue-service', 'mode' => 'liveness']);
    exit;
}

try {
    $dsn = (string) (getenv('PAYMENT_DB_DSN') ?: '');
    $user = (string) (getenv('PAYMENT_DB_USER') ?: '');
    $pass = (string) (getenv('PAYMENT_DB_PASS') ?: '');
    if ($dsn === '') {
        throw new RuntimeException('DB_NOT_CONFIGURED');
    }
    $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $ok = (int) $pdo->query('SELECT 1')->fetchColumn() === 1;
    http_response_code($ok ? 200 : 503);
    echo json_encode(['status' => $ok ? 'ready' : 'degraded', 'service' => 'sms2-fee-catalogue-service', 'mode' => 'readiness']);
} catch (Throwable) {
    http_response_code(503);
    echo json_encode(['status' => 'degraded', 'service' => 'sms2-fee-catalogue-service', 'mode' => 'readiness']);
}
