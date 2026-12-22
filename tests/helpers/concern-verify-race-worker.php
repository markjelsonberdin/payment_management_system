<?php

declare(strict_types=1);

/*
 * S0-2c race worker (pms_payment_db_test only): one process verifies ONE payment concern at a shared start time,
 * exactly through PaymentConcernService::verifyConcern (the production path), on its own connection. Prints one JSON
 * line: ok, or what the page would show (PaymentSafeError) with the HTTP-like status 409 (busy), 422 (validation) or
 * 500 (anything else; must never happen), plus the MariaDB error number of a PDOException (1020, 1213, ...).
 * Usage: php concern-verify-race-worker.php <startAt> <concernId> <officerId> <billingId> <amount> <reference> <date>
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/concern-ledger-test-kit.php';
require_once S02C_CODE_ROOT . '/modules/payment/includes/PaymentSafeError.php';

[$startAt, $concernId, $officerId, $billingId, $amount, $reference, $date] = [(float) ($argv[1] ?? 0), (int) ($argv[2] ?? 0), (int) ($argv[3] ?? 0),
    (int) ($argv[4] ?? 0), (string) ($argv[5] ?? ''), (string) ($argv[6] ?? ''), (string) ($argv[7] ?? '')];
$pdo = academicTestPdo();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
while (microtime(true) < $startAt) usleep(200);
try {
    (new PaymentConcernService($pdo))->verifyConcern($concernId, 'Verify', $officerId, '', $billingId, s02cKitEvidence($amount, $reference, 'Bank Transfer', $date));
    echo json_encode(['status' => 200]), "\n";
} catch (Throwable $e) {
    $safe = PaymentSafeError::forUser($e, 's02c-race-test');
    $status = ['busy' => 409, 'validation' => 422][$safe['kind']] ?? 500;
    $cause = $e;
    while ($cause->getPrevious() !== null && !($cause instanceof PDOException)) $cause = $cause->getPrevious();
    echo json_encode(['status' => $status, 'kind' => $safe['kind'], 'message' => $safe['message'], 'class' => get_class($e),
        'driver' => $cause instanceof PDOException ? (int) ($cause->errorInfo[1] ?? 0) : null]), "\n";
}
