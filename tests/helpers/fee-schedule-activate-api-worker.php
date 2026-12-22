<?php

declare(strict_types=1);

/*
 * D-1 race worker (pms_payment_db_test only): activates ONE Draft through FeeScheduleApiController, exactly as
 * the HTTP endpoint does, at a given start time, on its own autocommit connection. Prints one JSON line with the
 * HTTP status and error code, so the test can require "one 200 and one 409, never a 500".
 * Usage: php fee-schedule-activate-api-worker.php <versionId> <rowVersion> <startAtMicrotime>
 */

require_once __DIR__ . '/fee-schedule-test-kit.php';

[$versionId, $rowVersion, $startAt] = [(int) ($argv[1] ?? 0), (int) ($argv[2] ?? 0), (float) ($argv[3] ?? 0)];
$pdo = academicTestPdo();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 10');
$kit = new ScheduleKit($pdo);
while (microtime(true) < $startAt) usleep(200);
try {
    $r = $kit->post('activate', ['fee_group_version_id' => $versionId, 'data' => ['row_version' => $rowVersion, 'confirm' => true]]);
    echo json_encode(['status' => $r['status'], 'error' => $r['body']['error'] ?? null, 'message' => $r['body']['message'] ?? null]), "\n";
} catch (Throwable $e) {
    // The controller must never let an exception escape; if one does, the endpoint would answer 500.
    echo json_encode(['status' => 500, 'error' => get_class($e), 'message' => $e->getMessage()]), "\n";
}
