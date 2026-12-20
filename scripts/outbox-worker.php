<?php
declare(strict_types=1);

/**
 * Phase 4A (S0-5): Durable CLI Outbox Worker
 *
 * Usage:
 *   php scripts/outbox-worker.php --once [--limit=25] [--service=payment_ledger] [--event-type=payment.posted] [--worker-id=worker-1]
 *
 * Designed for HostForge cron, systemd timers, or container worker loops without holding browser HTTP requests.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
require_once ROOT_PATH . '/modules/payment/includes/outbox/OutboxDispatcher.php';

$opts = getopt('', ['once', 'limit:', 'service:', 'event-type:', 'worker-id:']);
$limit = isset($opts['limit']) ? max(1, min(200, (int) $opts['limit'])) : 25;
$service = isset($opts['service']) && is_string($opts['service']) ? trim($opts['service']) : null;
$eventType = isset($opts['event-type']) && is_string($opts['event-type']) ? trim($opts['event-type']) : null;
$workerId = isset($opts['worker-id']) && is_string($opts['worker-id']) && trim($opts['worker-id']) !== ''
    ? trim($opts['worker-id'])
    : ('sms2-outbox-' . gethostname() . '-' . getmypid());

global $pdo;
if (!($pdo instanceof PDO)) {
    fwrite(STDERR, "ERROR: Payment database connection unavailable.\n");
    exit(2);
}

try {
    $dispatcher = new OutboxDispatcher($pdo);
    $result = $dispatcher->dispatchOnce($workerId, $limit, $service, $eventType);
    echo json_encode(['ok' => true, 'result' => $result], JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_SLASHES) . "\n");
    exit(1);
}
