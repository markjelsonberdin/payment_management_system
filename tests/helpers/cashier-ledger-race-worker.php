<?php

declare(strict_types=1);

/*
 * S0-2b race worker (pms_payment_db_test only): one process submits ONE cashier walk-in form at a shared start time,
 * exactly through CashierWalkInPaymentService (the production path), on its own autocommit connection. Prints one
 * JSON line: the receipt and the replay flag on success, or what the page would show (PaymentSafeError) with the
 * HTTP-like status 409 (busy), 422 (validation) or 500 (anything else; must never happen).
 * Usage: php cashier-ledger-race-worker.php <startAt> <cashierId> <studentId> <billingId> <amount> <idempotencyKey>
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
require_once __DIR__ . '/cashier-ledger-test-kit.php';

[$startAt, $cashierId, $studentId, $billingId, $amount, $key] = [(float) ($argv[1] ?? 0), (int) ($argv[2] ?? 0), (int) ($argv[3] ?? 0),
    (int) ($argv[4] ?? 0), (string) ($argv[5] ?? ''), (string) ($argv[6] ?? '')];
$pdo = academicTestPdo();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
$form = s02bKitForm($studentId, $billingId, $amount, $amount, 'GENERAL_PRIORITY', ['remarks' => 'S02B-TEST race'], $key);
while (microtime(true) < $startAt) usleep(200);
try {
    $r = (new CashierWalkInPaymentService($pdo))->post($form, $cashierId);
    echo json_encode(['status' => 200, 'receipt' => $r['receipt_number'], 'payment_id' => $r['payment_id'], 'replay' => $r['replay']]), "\n";
} catch (Throwable $e) {
    $safe = PaymentSafeError::forUser($e, 's02b-race-test');
    $status = ['busy' => 409, 'validation' => 422][$safe['kind']] ?? 500;
    echo json_encode(['status' => $status, 'kind' => $safe['kind'], 'message' => $safe['message'], 'class' => get_class($e),
        'driver' => $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? 0) : null]), "\n";
}
