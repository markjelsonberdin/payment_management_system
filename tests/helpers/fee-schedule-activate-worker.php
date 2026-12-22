<?php

declare(strict_types=1);

/*
 * FS-T8 race worker (pms_payment_db_test only): activates ONE Draft at a given start time with its own
 * correlation id, so two processes try to activate the same Draft at the same moment. Prints the outcome.
 * Usage: php fee-schedule-activate-worker.php <versionId> <rowVersion> <startAtMicrotime>
 */

require_once __DIR__ . '/fee-schedule-test-kit.php';

[$versionId, $rowVersion, $startAt] = [(int) ($argv[1] ?? 0), (int) ($argv[2] ?? 0), (float) ($argv[3] ?? 0)];
$pdo = academicTestPdo();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 10');
$kit = new ScheduleKit($pdo);
while (microtime(true) < $startAt) usleep(200);
try {
    $kit->schedule->activate($versionId, ScheduleKit::cid(), ['row_version' => $rowVersion, 'confirm' => true], $kit->admin);
    echo "OK\n";
} catch (Throwable $e) {
    echo get_class($e), ':', $e->getMessage(), "\n";
}
