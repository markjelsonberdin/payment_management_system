<?php
declare(strict_types=1);

/**
 * Phase 4A / Phase 1 (P1-05 / Q-6): Durable CLI Outbox Worker & Periodic Sweep Daemon.
 *
 * Usage:
 *   Single-shot mode (backward compatible):
 *     php scripts/outbox-worker.php --once [--limit=25] [--service=payment_ledger] [--event-type=payment.posted] [--worker-id=worker-1] [--run-sweeps]
 *
 *   Continuous daemon mode (HostForge background worker container — zero external brokers or OS cron):
 *     php scripts/outbox-worker.php --daemon [--sleep=3] [--sweep-interval=60] [--max-ticks=0] [--limit=25] [--worker-id=sms2-worker-1]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

require_once __DIR__ . '/../config/config.php';
if (is_file(ROOT_PATH . '/config/database.php')) {
    require_once ROOT_PATH . '/config/database.php';
}
require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
require_once ROOT_PATH . '/services/_shared/bootstrap.php';
require_once ROOT_PATH . '/modules/payment/includes/outbox/OutboxDispatcher.php';
require_once ROOT_PATH . '/modules/payment/includes/outbox/OutboxPeriodicSweeps.php';

$opts = getopt('', [
    'once',
    'daemon',
    'sleep:',
    'max-ticks:',
    'sweep-interval:',
    'run-sweeps',
    'limit:',
    'service:',
    'event-type:',
    'worker-id:',
]);

$isDaemon = isset($opts['daemon']) && !isset($opts['once']);
$sleepSeconds = isset($opts['sleep']) ? max(1, min(60, (int) $opts['sleep'])) : 3;
$maxTicks = isset($opts['max-ticks']) ? max(0, (int) $opts['max-ticks']) : ($isDaemon ? 0 : 1);
$sweepInterval = isset($opts['sweep-interval']) ? max(10, min(3600, (int) $opts['sweep-interval'])) : 60;
$forceSweeps = isset($opts['run-sweeps']);

$limit = isset($opts['limit']) ? max(1, min(200, (int) $opts['limit'])) : 25;
$service = isset($opts['service']) && is_string($opts['service']) ? trim($opts['service']) : null;
$eventType = isset($opts['event-type']) && is_string($opts['event-type']) ? trim($opts['event-type']) : null;
$workerId = isset($opts['worker-id']) && is_string($opts['worker-id']) && trim($opts['worker-id']) !== ''
    ? trim($opts['worker-id'])
    : ('sms2-outbox-' . gethostname() . '-' . getmypid());

$logger = new ServiceStructuredLogger('sms2-outbox-worker');

global $pdo;
if (!($pdo instanceof PDO)) {
    $logger->error('Payment database connection unavailable', null, ['worker_id' => $workerId]);
    exit(2);
}

$stopRequested = false;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $handleSignal = static function () use (&$stopRequested): void {
        $stopRequested = true;
    };
    pcntl_signal(SIGTERM, $handleSignal);
    pcntl_signal(SIGINT, $handleSignal);
}

try {
    $dispatcher = new OutboxDispatcher($pdo);
    $sweeps = new OutboxPeriodicSweeps($pdo, $logger);
    $lastSweepAt = 0;
    $tick = 0;

    while (!$stopRequested) {
        $tick++;
        $nowTs = time();
        $result = $dispatcher->dispatchOnce($workerId, $limit, $service, $eventType);
        $sweepResult = null;

        if ($forceSweeps || ($isDaemon && ($nowTs - $lastSweepAt) >= $sweepInterval)) {
            $sweepResult = $sweeps->runAll(ServiceCorrelation::generateUuidV4());
            $lastSweepAt = $nowTs;
        }

        $payload = ['ok' => true, 'tick' => $tick, 'result' => $result];
        if ($sweepResult !== null) {
            $payload['sweeps'] = $sweepResult;
        }
        echo json_encode($payload, JSON_UNESCAPED_SLASHES) . "\n";

        if (!$isDaemon || ($maxTicks > 0 && $tick >= $maxTicks)) {
            break;
        }
        sleep($sleepSeconds);
    }

    exit(0);
} catch (Throwable $e) {
    $logger->error('Outbox worker fatal error', null, [
        'worker_id' => $workerId,
        'exception_class' => get_class($e),
        'message' => $e->getMessage(),
    ]);
    exit(1);
}
