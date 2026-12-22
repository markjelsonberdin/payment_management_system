<?php

declare(strict_types=1);

/*
 * D-1b race worker (pms_payment_db_test only): one cashier posts ONE walk-in payment or ONE school-item sale at
 * a given start time on its own autocommit connection, exactly through the production service. Prints one JSON
 * line: the OR number on success, or what the page would show (PaymentSafeError) with the HTTP-like status
 * 409 (busy), 422 (validation), or 500 (anything else; must never happen).
 * Usage: php cashier-or-race-worker.php walkin|sale <cashierId> <studentId> <billingId|variantId> <startAtMicrotime>
 */

require_once __DIR__ . '/cashier-or-race-kit.php';

[$mode, $cashierId, $studentId, $target, $startAt] = [(string) ($argv[1] ?? ''), (int) ($argv[2] ?? 0), (int) ($argv[3] ?? 0), (int) ($argv[4] ?? 0), (float) ($argv[5] ?? 0)];
$pdo = academicTestPdo();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
while (microtime(true) < $startAt) usleep(200);
try {
    if ($mode === 'walkin') {
        $r = (new CashierWalkInPaymentService($pdo))->post(orKitWalkIn($studentId, $target), $cashierId);
        echo json_encode(['status' => 200, 'receipt' => $r['receipt_number'], 'payment_id' => $r['payment_id']]), "\n";
    } else {
        $r = (new CashSaleService($pdo))->create($studentId, $cashierId, [['sale_variant_id' => $target, 'quantity' => 1]], 150.00, 'D1B-TEST', bin2hex(random_bytes(16)));
        echo json_encode(['status' => 200, 'receipt' => $r['receipt_number'], 'cash_sale_id' => $r['cash_sale_id']]), "\n";
    }
} catch (Throwable $e) {
    $safe = PaymentSafeError::forUser($e, 'or-race-test');
    $status = ['busy' => 409, 'validation' => 422][$safe['kind']] ?? 500;
    echo json_encode(['status' => $status, 'kind' => $safe['kind'], 'message' => $safe['message'], 'class' => get_class($e)]), "\n";
}
