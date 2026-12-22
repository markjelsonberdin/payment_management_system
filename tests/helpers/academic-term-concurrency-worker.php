<?php

declare(strict_types=1);

/*
 * FS-T4b worker: one process = one PDO connection = one request.
 * Usage: php academic-term-concurrency-worker.php <open|edit_dates> <base64-json-payload> <unix-start-time>
 * Waits until the shared start time, runs the request, prints one JSON line.
 */

require_once __DIR__ . '/academic-term-test-db.php';

[$script, $action, $payloadB64, $startAt] = $argv + [null, null, null, null];
$payload = json_decode((string) base64_decode((string) $payloadB64, true), true, 512, JSON_THROW_ON_ERROR);

$pdo = academicTestPdo();
$svc = academicTestService($pdo);
$actor = academicTestAdmin((int) $payload['actor_id']);

while (microtime(true) < (float) $startAt) usleep(200);
$tStart = microtime(true);
try {
    $result = match ($action) {
        'open' => $svc->openTerm((int) $payload['term_id'], (string) $payload['correlation_id'],
            ['row_version' => (int) $payload['row_version'], 'confirm' => true], $actor),
        'edit_dates' => $svc->updateTerm((int) $payload['term_id'], (string) $payload['correlation_id'],
            ['row_version' => (int) $payload['row_version'], 'reason' => 'FS-T4b race'] + $payload['dates'], $actor),
        default => throw new InvalidArgumentException('Unknown action'),
    };
    $out = ['ok' => true, 'code' => null, 'class' => null, 'details' => null, 'replay' => $result['idempotent_replay']];
} catch (Throwable $e) {
    $out = ['ok' => false, 'code' => $e->getMessage(), 'class' => get_class($e),
        'details' => $e instanceof AcademicTermValidationException ? $e->details : null, 'replay' => null];
}
$out['t_start'] = $tStart;
$out['t_end'] = microtime(true);
$out['term_id'] = (int) $payload['term_id'];
$out['correlation_id'] = (string) $payload['correlation_id'];
echo json_encode($out, JSON_THROW_ON_ERROR), "\n";
