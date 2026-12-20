<?php
declare(strict_types=1);

/**
 * HostForge Health Check Endpoint (Liveness + Dependency-Aware Readiness)
 * - Default (`GET /health.php`): lightweight liveness probe — zero DB connections, zero sessions, zero includes.
 * - Readiness (`GET /health.php?mode=ready` or `?ready=1`): stateless dependency probe (Core DB, Payment DB,
 *   S0-6 settings split status, S0-5 outbox backlog metrics, S0-7 service identity availability). Never leaks secrets.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$mode = strtolower(trim((string) ($_GET['mode'] ?? '')));
$wantsReady = ($mode === 'ready') || (($_GET['ready'] ?? '') === '1');

if (!$wantsReady) {
    http_response_code(200);
    echo json_encode(['status' => 'ok', 'service' => 'SMS2', 'mode' => 'liveness']);
    exit;
}

try {
    require_once __DIR__ . '/config/config.php';
    require_once __DIR__ . '/config/database.php';
    require_once __DIR__ . '/modules/payment/includes/SystemHealthService.php';

    $corePdo = function_exists('db') ? db() : null;
    $paymentPdo = null;
    try {
        require_once __DIR__ . '/modules/payment/database/db_connect.php';
        if (isset($pdo) && $pdo instanceof PDO) {
            $paymentPdo = $pdo;
        }
    } catch (Throwable) {
        $paymentPdo = null;
    }

    $result = SystemHealthService::readiness($corePdo, $paymentPdo, 'SMS2');
    http_response_code($result['http_status']);
    echo json_encode($result['body'], JSON_UNESCAPED_SLASHES);
} catch (Throwable) {
    http_response_code(503);
    echo json_encode([
        'status' => 'degraded',
        'service' => 'SMS2',
        'mode' => 'readiness',
    ]);
}
