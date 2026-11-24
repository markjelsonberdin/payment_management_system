<?php
declare(strict_types=1);
set_time_limit(0);
$dsn = (string) getenv('ACCOUNTING_REPORTING_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=([^;]+)/i', $dsn, $dbm) || strtolower(trim($dbm[1])) !== 'payment_history_test') {
    echo "SKIP: ACCOUNTING_REPORTING_TEST_DSN does not name the payment_history_test UAT database. No database access was attempted.\n"; exit(77);
}
if (!preg_match('/(?:^|[;:])host=([^;]+)/i', $dsn, $hm) || !in_array(strtolower(trim($hm[1])), ['127.0.0.1','localhost'], true)
    || !preg_match('/(?:^|;)port=([^;]+)/i', $dsn, $pm) || trim($pm[1]) !== '3307') {
    fwrite(STDERR, "BLOCKED: exact local payment_history_test DSN required.\n"); exit(2);
}
require_once __DIR__ . '/../modules/payment/includes/PaymentHistoryService.php';
require_once __DIR__ . '/../modules/payment/includes/PaymentExportSnapshot.php';
require_once __DIR__ . '/../modules/payment/includes/SimpleXlsxWriter.php';
$credentials = [(string) getenv('ACCOUNTING_REPORTING_TEST_USER'), (string) getenv('ACCOUNTING_REPORTING_TEST_PASS')];
$connect = static fn(): PDO => new PDO($dsn, $credentials[0], $credentials[1], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$writer = $connect();
$guard = $writer->query('SELECT DATABASE() db, @@hostname host, @@port port')->fetch();
if (($guard['db'] ?? '') !== 'payment_history_test' || ($guard['host'] ?? '') !== 'DESKTOP-UG7P7SR' || (int) ($guard['port'] ?? 0) !== 3307) throw new RuntimeException('UAT database identity mismatch.');
$studentId = (int) $writer->query("SELECT student_id FROM students WHERE student_number='TEST-UAT-20261022-S001' LIMIT 1")->fetchColumn();
$billingId = (int) $writer->query("SELECT billing_id FROM billing WHERE student_id={$studentId} ORDER BY billing_id LIMIT 1")->fetchColumn();
$billingItemId = (int) $writer->query("SELECT billing_item_id FROM billing_items WHERE billing_id={$billingId} ORDER BY billing_item_id LIMIT 1")->fetchColumn();
$tag = 'UCR' . strtoupper(bin2hex(random_bytes(5))) . '-';
$updateRef = $tag . 'B-UPDATE';
$insertPayment = $writer->prepare("INSERT INTO payments (student_id,billing_id,transaction_type,payment_method,amount,payment_channel,gateway_environment,reference_number,payment_status,payment_date,remarks) VALUES (?,?,'Walk-in','Walk-in',1.00,'Cash',NULL,?,'Pending',CURDATE(),'Synthetic snapshot concurrency fixture')");
$exportPdo = $connect();
$concurrentPdo = $connect();
$file = null;
try {
    $writer->beginTransaction();
    foreach (['A-FIRST','B-UPDATE','C-LAST'] as $suffix) $insertPayment->execute([$studentId, $billingId, $tag . $suffix]);
    $writer->commit();

    PaymentExportSnapshot::begin($exportPdo, ['payments', 'students', 'billing', 'payment_allocations', 'billing_items', 'fees']);
    $service = new PaymentHistoryService($exportPdo);
    $filters = ['search' => $tag, 'status' => 'Pending'];
    $snapshotCount = $service->getTotalPaymentsCount($filters);
    $exportPdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $cursor = $service->getExportCursor($filters, 'reference', 'ASC');
    $first = $cursor->fetch(PDO::FETCH_ASSOC);
    if (($first['reference_number'] ?? '') !== $tag . 'A-FIRST') throw new RuntimeException('Unexpected deterministic first row.');

    // Mutate a not-yet-fetched row and insert a new matching row from another committed connection.
    $concurrentPdo->beginTransaction();
    $update = $concurrentPdo->prepare("UPDATE payments SET payment_status='Verified', verified_by=5, verified_at=NOW() WHERE reference_number=?");
    $update->execute([$updateRef]);
    if ($update->rowCount() !== 1) throw new RuntimeException('Concurrent verification fixture update failed.');
    $allocation = $concurrentPdo->prepare('INSERT INTO payment_allocations (payment_id,billing_item_id,allocated_amount) SELECT payment_id,?,1.00 FROM payments WHERE reference_number=?');
    $allocation->execute([$billingItemId, $updateRef]);
    $insertPayment->execute([$studentId, $billingId, $tag . 'D-INSERT']);
    $concurrentPdo->commit();

    $exported = [$first];
    while ($row = $cursor->fetch(PDO::FETCH_ASSOC)) $exported[] = $row;
    $cursor->closeCursor();
    $exportPdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    $snapshotRowsCorrect = count($exported) === $snapshotCount
        && array_column($exported, 'reference_number') === [$tag . 'A-FIRST', $tag . 'B-UPDATE', $tag . 'C-LAST']
        && $exported[1]['payment_status'] === 'Pending'
        && $exported[1]['applied_amount'] === null;
    if (!$snapshotRowsCorrect) throw new RuntimeException('Export cursor did not preserve its point-in-time state.');
    $exportPdo->commit();

    // Two independent read-only export requests can overlap and see the same stable authorized scope.
    $a = $connect(); $b = $connect();
    PaymentExportSnapshot::begin($a, ['payments','students','billing','payment_allocations','billing_items','fees']);
    PaymentExportSnapshot::begin($b, ['payments','students','billing','payment_allocations','billing_items','fees']);
    $sa = new PaymentHistoryService($a); $sb = new PaymentHistoryService($b);
    $stableFilters = ['search' => $tag];
    $ca = $sa->getTotalPaymentsCount($stableFilters); $cb = $sb->getTotalPaymentsCount($stableFilters);
    $a->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false); $b->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $qa = $sa->getExportCursor($stableFilters, 'reference', 'ASC'); $qb = $sb->getExportCursor($stableFilters, 'reference', 'ASC');
    $idsA = []; $idsB = [];
    while (true) {
        $ra = $qa->fetch(PDO::FETCH_ASSOC); $rb = $qb->fetch(PDO::FETCH_ASSOC);
        if ($ra === false && $rb === false) break;
        if ($ra !== false) $idsA[] = (int) $ra['payment_id'];
        if ($rb !== false) $idsB[] = (int) $rb['payment_id'];
    }
    $qa->closeCursor(); $qb->closeCursor(); $a->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); $b->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    $a->commit(); $b->commit();
    $concurrentExportsEqual = $ca === $cb && count($idsA) === $ca && $idsA === $idsB;
    if (!$concurrentExportsEqual) throw new RuntimeException('Overlapping read-only exports did not match.');

    $checks = ['insert_during_export_excluded' => !in_array($tag . 'D-INSERT', array_column($exported, 'reference_number'), true), 'status_and_verification_change_stayed_at_snapshot' => $snapshotRowsCorrect, 'allocation_change_stayed_at_snapshot' => $exported[1]['applied_amount'] === null, 'concurrent_export_requests_match' => $concurrentExportsEqual];
    echo 'PASS: ' . json_encode($checks, JSON_UNESCAPED_SLASHES) . PHP_EOL;
} finally {
    foreach ([$exportPdo, $concurrentPdo] as $connection) {
        try { if ($connection->inTransaction()) $connection->rollBack(); $connection->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); } catch (Throwable $ignored) {}
    }
    foreach ([$writer, $concurrentPdo] as $connection) {
        try {
            $connection->beginTransaction();
            $delAlloc = $connection->prepare('DELETE pa FROM payment_allocations pa JOIN payments p ON p.payment_id=pa.payment_id WHERE p.reference_number LIKE ?');
            $delAlloc->execute([$tag . '%']);
            $delPay = $connection->prepare('DELETE FROM payments WHERE reference_number LIKE ?'); $delPay->execute([$tag . '%']);
            $connection->commit();
        } catch (Throwable $ignored) { if ($connection->inTransaction()) $connection->rollBack(); }
    }
    if (is_string($file) && file_exists($file)) @unlink($file);
}
