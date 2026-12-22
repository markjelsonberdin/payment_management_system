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
require_once __DIR__ . '/../modules/payment/includes/CashierHistoryExportService.php';
require_once __DIR__ . '/../modules/payment/includes/PaymentExportSnapshot.php';
require_once __DIR__ . '/../modules/payment/includes/SimpleXlsxWriter.php';
$pdo = new PDO($dsn, (string) getenv('ACCOUNTING_REPORTING_TEST_USER'), (string) getenv('ACCOUNTING_REPORTING_TEST_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$identity = $pdo->query('SELECT DATABASE() db, @@hostname host, @@port port')->fetch();
if (($identity['db'] ?? '') !== 'payment_history_test' || ($identity['host'] ?? '') !== 'DESKTOP-UG7P7SR' || (int) ($identity['port'] ?? 0) !== 3307) throw new RuntimeException('UAT database identity mismatch.');
$studentId = (int) $pdo->query("SELECT student_id FROM students WHERE student_number='TEST-UAT-20261022-S001' LIMIT 1")->fetchColumn();
$billingId = (int) $pdo->query("SELECT billing_id FROM billing WHERE student_id={$studentId} ORDER BY billing_id LIMIT 1")->fetchColumn();
$cashierId = (int) $pdo->query("SELECT verified_by FROM payments WHERE transaction_type='Walk-in' AND verified_by IS NOT NULL ORDER BY payment_id LIMIT 1")->fetchColumn();
if ($studentId <= 0 || $billingId <= 0 || $cashierId <= 0) throw new RuntimeException('Synthetic cashier fixtures or identity are missing.');
$tag = 'UHX' . strtoupper(bin2hex(random_bytes(5))) . '-';
$insertPayment = $pdo->prepare("INSERT INTO payments (student_id,billing_id,verified_by,transaction_type,payment_method,amount,cash_received,change_amount,payment_channel,reference_number,payment_status,payment_date,verified_at,remarks) VALUES (?,?,?,'Walk-in','Walk-in',1,1,0,'Cash',?,'Verified',CURDATE(),NOW(),'Synthetic cashier export volume fixture')");
$workbook = null;
try {
    $pdo->beginTransaction();
    for ($i = 1; $i <= 10000; $i++) $insertPayment->execute([$studentId, $billingId, $cashierId, $tag . 'PAY-' . str_pad((string) $i, 5, '0', STR_PAD_LEFT)]);
    $insertPayment->execute([$studentId, $billingId, $cashierId + 1000, $tag . 'OUTSIDE-PAY']);
    $sale = $pdo->prepare("INSERT INTO cash_sales (student_id,cashier_id,receipt_number,academic_year_snapshot,year_level_snapshot,total_amount,cash_received,change_amount,sale_status,remarks,sold_at) VALUES (?, ?, ?, '2026-2027','3',5,5,0,'Completed','Synthetic cashier export volume fixture',NOW())");
    $line = $pdo->prepare("INSERT INTO cash_sale_items (cash_sale_id,category_name_snapshot,item_name_snapshot,unit_price_snapshot,quantity,line_total) VALUES (?, 'UAT', ?, 5, 1, 5)");
    $sale->execute([$studentId, $cashierId, $tag . 'SALE-OWN']); $ownSaleId = (int) $pdo->lastInsertId(); $line->execute([$ownSaleId, '=HYPERLINK("bad")']);
    $sale->execute([$studentId, $cashierId + 1000, $tag . 'SALE-OTHER']); $otherSaleId = (int) $pdo->lastInsertId(); $line->execute([$otherSaleId, 'Out of scope']);
    $pdo->commit();

    PaymentExportSnapshot::begin($pdo, ['payments','students','billing','payment_allocations','billing_items','fees','fee_categories','cash_sales','cash_sale_items']);
    $service = new CashierHistoryExportService($pdo, $cashierId);
    $filters = ['search' => $tag];
    $matching = $service->count($filters);
    if ($matching !== 10001) throw new RuntimeException('Cashier scope should contain 10,000 walk-ins and one school sale; actual=' . $matching);
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $cursor = $service->cursor($filters);
    $exported = 0;
    $refHash = hash_init('sha256');
    $rows = (static function () use ($cursor, $pdo, $matching, $cashierId, &$exported, $refHash): Generator {
        try {
            yield ['Export completeness', 'COMPLETE'];
            yield ['Matching records in consistent snapshot', $matching];
            yield ['Records included', $matching];
            yield ['Snapshot isolation', 'MariaDB InnoDB REPEATABLE READ'];
            yield ['Snapshot started at (PHT)', (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s P')];
            yield [];
            yield ['Transaction Date', 'Reference No.', 'OR No.', 'Student Number', 'Student Name', 'Transaction Type', 'Fee Category / Item', 'Amount', 'Header Amount', 'Allocated Academic Amount', 'Header - Allocation Difference', 'Allocation Integrity', 'Payment Method', 'Status', 'Processed By', 'Remarks'];
            while ($row = $cursor->fetch(PDO::FETCH_ASSOC)) {
                $exported++;
                $reference = (string) ($row['reference'] ?? $row['receipt'] ?? '');
                hash_update($refHash, $reference . "\n");
                $academic = $row['transaction_type'] === 'Academic Payment';
                yield [$row['recorded_at'], $row['reference'], $row['receipt'], $row['student_number'], $row['full_name'], $row['transaction_type'], $row['details'], $row['total'], $row['header_amount'], $academic ? $row['total'] : '', $academic ? $row['amount_difference'] : '', $academic ? ((int) $row['allocation_mismatch'] ? 'MISMATCH' : 'MATCH') : 'N/A — School Sale', 'Cash', $row['status'], 'Synthetic Cashier #' . $cashierId, $row['remarks']];
            }
        } finally {
            $cursor->closeCursor();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    })();
    $started = hrtime(true); memory_reset_peak_usage();
    $workbook = SimpleXlsxWriter::createWorkbook($rows, 'Cashier Transactions');
    if ($exported !== $matching || !$pdo->inTransaction()) throw new RuntimeException('Cashier cursor count did not match snapshot count.');
    $pdo->commit(); $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    $runtimeMs = round((hrtime(true) - $started) / 1e6, 2); $peakBytes = memory_get_peak_usage(true); $bytes = filesize($workbook);

    $zip = new ZipArchive(); if ($zip->open($workbook) !== true) throw new RuntimeException('Cashier XLSX is invalid.');
    foreach (['[Content_Types].xml','xl/workbook.xml','xl/worksheets/sheet1.xml'] as $entry) if ($zip->locateName($entry) === false) throw new RuntimeException('Cashier XLSX missing ' . $entry);
    $zip->close();
    $reader = new XMLReader();
    if (!$reader->open('zip://' . str_replace('\\','/',$workbook) . '#xl/worksheets/sheet1.xml')) throw new RuntimeException('Unable to stream-parse Cashier XLSX.');
    $sheetRows = 0; $dataRows = 0; $hash = hash_init('sha256'); $rowNo = 0; $first = ''; $second = ''; $third = ''; $cellCol = ''; $inCell = false; $formulaSafe = true; $allInline = true;
    while ($reader->read()) {
        if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'row') { $rowNo = (int) $reader->getAttribute('r'); $first = $second = $third = ''; $sheetRows++; }
        elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'c') { if ($reader->getAttribute('t') !== 'inlineStr') $allInline = false; $cellCol = (string) $reader->getAttribute('r'); $inCell = true; }
        elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'c') $inCell = false;
        elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'f') $formulaSafe = false;
        elseif ($inCell && in_array($reader->nodeType,[XMLReader::TEXT,XMLReader::CDATA],true)) { if ($cellCol === 'A'.$rowNo) $first .= $reader->value; if ($cellCol === 'B'.$rowNo) $second .= $reader->value; if ($cellCol === 'C'.$rowNo) $third .= $reader->value; }
        elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'row' && $rowNo >= 8) { $dataRows++; if (str_contains($first,'OUTSIDE') || str_contains($second,'OUTSIDE') || str_contains($third,'OUTSIDE')) throw new RuntimeException('Out-of-scope cashier transaction was exported.'); hash_update($hash, ($second !== '' ? $second : $third) . "\n"); }
    }
    $reader->close();
    $checks = [
        'cashier_only_scope_and_completed_school_sale' => $matching === 10001 && $dataRows === 10001,
        'workbook_all_rows_and_metadata' => $sheetRows === 10008,
        'workbook_cursor_order_identity' => hash_equals(hash_final($refHash), hash_final($hash)),
        'formula_like_description_is_inline_text' => $formulaSafe && $allInline,
        'role_guard_unchanged' => str_contains((string) file_get_contents(__DIR__.'/../modules/payment/api/export-cashier-history.php'), "requirePaymentPermission('payment.walkin_history')"),
    ];
    if (in_array(false, $checks, true)) throw new RuntimeException('Cashier export check failed: ' . json_encode($checks));
    echo 'PASS: ' . json_encode(['rows'=>$matching,'workbook_rows'=>$dataRows,'workbook_bytes'=>$bytes,'duration_ms'=>$runtimeMs,'peak_memory_bytes'=>$peakBytes,'checks'=>$checks], JSON_UNESCAPED_SLASHES) . PHP_EOL;
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    try { $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); } catch (Throwable $ignored) {}
    if (is_string($workbook) && file_exists($workbook)) @unlink($workbook);
    try {
        $pdo->beginTransaction();
        $delItems = $pdo->prepare('DELETE csi FROM cash_sale_items csi JOIN cash_sales cs ON cs.cash_sale_id=csi.cash_sale_id WHERE cs.receipt_number LIKE ?'); $delItems->execute([$tag.'%']);
        $delSales = $pdo->prepare('DELETE FROM cash_sales WHERE receipt_number LIKE ?'); $delSales->execute([$tag.'%']);
        $delAlloc = $pdo->prepare('DELETE pa FROM payment_allocations pa JOIN payments p ON p.payment_id=pa.payment_id WHERE p.reference_number LIKE ?'); $delAlloc->execute([$tag.'%']);
        $delPayments = $pdo->prepare('DELETE FROM payments WHERE reference_number LIKE ?'); $delPayments->execute([$tag.'%']);
        $pdo->commit();
    } catch (Throwable $cleanupError) { if ($pdo->inTransaction()) $pdo->rollBack(); error_log('Cashier export regression cleanup failed.'); throw $cleanupError; }
}
