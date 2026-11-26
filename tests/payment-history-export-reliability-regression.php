<?php
declare(strict_types=1);

// Isolated end-to-end export check. It writes only tagged synthetic records to payment_history_test and removes them in finally.
set_time_limit(0);
$dsn = (string) getenv('ACCOUNTING_REPORTING_TEST_DSN');
if (!preg_match('/(?:^|;)dbname=([^;]+)/i', $dsn, $databaseMatch)
    || strtolower(trim($databaseMatch[1])) !== 'payment_history_test') {
    echo "SKIP: ACCOUNTING_REPORTING_TEST_DSN does not name the payment_history_test UAT database. No database access was attempted.\n";
    exit(77);
}
if (!preg_match('/(?:^|[;:])host=([^;]+)/i', $dsn, $hostMatch)
    || !in_array(strtolower(trim($hostMatch[1])), ['127.0.0.1', 'localhost'], true)
    || !preg_match('/(?:^|;)port=([^;]+)/i', $dsn, $portMatch)
    || trim($portMatch[1]) !== '3307') {
    fwrite(STDERR, "BLOCKED: configure the exact local payment_history_test DSN on port 3307.\n");
    exit(2);
}
require_once __DIR__ . '/../modules/payment/includes/PaymentHistoryService.php';
require_once __DIR__ . '/../modules/payment/includes/PaymentExportSnapshot.php';
require_once __DIR__ . '/../modules/payment/includes/SimpleXlsxWriter.php';

$rowsRequested = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT);
if ($rowsRequested === false || $rowsRequested < 0 || $rowsRequested > 50000) {
    fwrite(STDERR, "Usage: php tests/payment-history-export-reliability-regression.php ROWS (0..50000)\n");
    exit(2);
}
$pdo = new PDO($dsn, (string) getenv('ACCOUNTING_REPORTING_TEST_USER'), (string) getenv('ACCOUNTING_REPORTING_TEST_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$identity = $pdo->query('SELECT DATABASE() db, @@hostname host, @@port port')->fetch();
if (($identity['db'] ?? '') !== 'payment_history_test' || ($identity['host'] ?? '') !== 'DESKTOP-UG7P7SR' || (int) ($identity['port'] ?? 0) !== 3307) {
    fwrite(STDERR, "BLOCKED: connected MariaDB identity differs from the isolated UAT target.\n");
    exit(2);
}
$studentId = (int) $pdo->query("SELECT student_id FROM students WHERE student_number='TEST-UAT-20261022-S001' LIMIT 1")->fetchColumn();
$billingId = (int) $pdo->query("SELECT billing_id FROM billing WHERE student_id={$studentId} ORDER BY billing_id LIMIT 1")->fetchColumn();
if ($studentId <= 0 || $billingId <= 0) throw new RuntimeException('Synthetic student/billing fixtures are missing.');
$tag = 'UH' . strtoupper(bin2hex(random_bytes(5)));
$search = $tag . '-';
$insert = $pdo->prepare("INSERT INTO payments (student_id,billing_id,transaction_type,payment_method,amount,payment_channel,gateway_environment,reference_number,payment_status,payment_date,remarks) VALUES (?,?,'Online','Online',1.00,'QRPh','test',?,'Pending',CURDATE(),'Synthetic rollback-scope export fixture')");
$workbook = null;
$result = null;
try {
    $pdo->beginTransaction();
    for ($i = 1; $i <= $rowsRequested; $i++) $insert->execute([$studentId, $billingId, $search . str_pad((string) $i, 6, '0', STR_PAD_LEFT)]);
    $pdo->commit();

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    PaymentExportSnapshot::begin($pdo, ['payments', 'students', 'billing', 'payment_allocations', 'billing_items', 'fees']);
    $service = new PaymentHistoryService($pdo);
    $filters = ['search' => $search, 'status' => 'Pending'];
    $matching = $service->getTotalPaymentsCount($filters);
    if ($matching !== $rowsRequested) throw new RuntimeException('Matching count differs from the synthetic test size.');
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $cursor = $service->getExportCursor($filters, 'reference', 'ASC');
    $exported = 0;
    $referenceHash = hash_init('sha256');
    $body = (static function () use ($cursor, $pdo, &$exported, $referenceHash): Generator {
        try {
            yield ['Export completeness', 'COMPLETE'];
            yield ['Matching records in consistent snapshot', ''];
            yield ['Records included', ''];
            yield ['Snapshot isolation', 'MariaDB InnoDB REPEATABLE READ'];
            yield ['Snapshot started at (PHT)', (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s P')];
            yield [];
            yield ['OR / Ref No.', 'Receipt No.', 'Student Number', 'Student Name', 'Course', 'Transaction Type', 'Payment Channel', 'Applied Allocation Amount', 'Processing Fee', 'Checkout / Cash Received', 'Status', 'Legacy Payment Date', 'Created At (Attempt)', 'Verified At (Official)', 'Remarks', 'Payment Header Amount', 'Environment', 'Reporting Date'];
            while ($row = $cursor->fetch(PDO::FETCH_ASSOC)) {
                $exported++;
                hash_update($referenceHash, (string) $row['reference_number'] . "\n");
                yield [(string) $row['reference_number'], (string) ($row['receipt_number'] ?? ''), (string) $row['student_number'], (string) $row['full_name'], (string) $row['course'], (string) $row['transaction_type'], (string) $row['payment_channel'], $row['applied_amount'] === null ? 'Not posted' : number_format((float) $row['applied_amount'], 2, '.', ''), 'Not recorded', 'Not recorded', (string) $row['payment_status'], (string) ($row['payment_date'] ?? ''), (string) ($row['created_at'] ?? ''), (string) ($row['verified_at'] ?? ''), (string) ($row['remarks'] ?? ''), number_format((float) $row['amount'], 2, '.', ''), (string) ($row['gateway_environment'] ?? ''), (string) $row['recorded_at']];
            }
        } finally {
            $cursor->closeCursor();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    })();
    // The writer consumes the cursor before returning. A mismatched count is rejected before a response can be sent.
    $started = hrtime(true);
    memory_reset_peak_usage();
    $headerRows = (static function () use ($body, $matching): Generator {
        foreach ($body as $index => $row) {
            if ($index === 1) $row[1] = $matching;
            if ($index === 2) $row[1] = $matching;
            yield $row;
        }
    })();
    $workbook = SimpleXlsxWriter::createWorkbook($headerRows, 'Payment Ledger');
    if ($exported !== $matching || !$pdo->inTransaction()) throw new RuntimeException('Cursor row count did not match the snapshot count.');
    $pdo->commit();
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    $expectedHash = hash_final($referenceHash);
    $durationMs = round((hrtime(true) - $started) / 1e6, 2);
    $peakMemoryBytes = memory_get_peak_usage(true);
    $workbookBytes = filesize($workbook);

    $zip = new ZipArchive();
    if ($zip->open($workbook) !== true) throw new RuntimeException('Generated workbook is not a valid ZIP archive.');
    foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/worksheets/sheet1.xml'] as $entry) {
        if ($zip->locateName($entry) === false) throw new RuntimeException('Missing XLSX package entry: ' . $entry);
    }
    $zip->close();
    $reader = new XMLReader();
    $zipUri = 'zip://' . str_replace('\\', '/', $workbook) . '#xl/worksheets/sheet1.xml';
    if (!$reader->open($zipUri)) throw new RuntimeException('Unable to stream-parse the XLSX worksheet.');
    $xlsxRows = 0;
    $xlsxDataRows = 0;
    $xlsxHash = hash_init('sha256');
    $noFormulaCells = true;
    $allInlineStrings = true;
    $rowNumber = 0;
    $firstCell = '';
    $inFirstCell = false;
    while ($reader->read()) {
        if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'row') {
            $rowNumber = (int) $reader->getAttribute('r');
            $firstCell = '';
            $xlsxRows++;
        } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'c') {
            if ($reader->getAttribute('t') !== 'inlineStr') $allInlineStrings = false;
            $inFirstCell = $reader->getAttribute('r') === 'A' . $rowNumber;
        } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'c') {
            $inFirstCell = false;
        } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 'f') {
            $noFormulaCells = false;
        } elseif ($inFirstCell && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::CDATA], true)) {
            $firstCell .= $reader->value;
        } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'row' && $rowNumber >= 8) {
            $xlsxDataRows++;
            hash_update($xlsxHash, $firstCell . "\n");
        }
    }
    $reader->close();
    $actualHash = hash_final($xlsxHash);
    $checks = [
        'snapshot_count_matches' => $matching === $rowsRequested,
        'cursor_count_matches' => $exported === $rowsRequested,
        'workbook_includes_metadata_header_and_all_records' => $xlsxRows === $rowsRequested + 7 && $xlsxDataRows === $rowsRequested,
        'workbook_record_order_and_identity_match_cursor' => hash_equals($expectedHash, $actualHash),
        'cells_are_non_formula_inline_strings' => $noFormulaCells && $allInlineStrings,
        'zero_row_export_is_valid' => $rowsRequested !== 0 || ($xlsxRows === 7 && $xlsxDataRows === 0),
    ];
    if (in_array(false, $checks, true)) throw new RuntimeException('Export acceptance check failed: ' . json_encode($checks));
    $result = ['rows' => $rowsRequested, 'workbook_rows' => $xlsxDataRows, 'workbook_bytes' => $workbookBytes, 'duration_ms' => $durationMs, 'peak_memory_bytes' => $peakMemoryBytes, 'checks' => $checks];
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    try { $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); } catch (Throwable $ignored) {}
    if (is_string($workbook) && file_exists($workbook)) @unlink($workbook);
    $cleanup = $pdo->prepare('DELETE FROM payments WHERE reference_number LIKE ?');
    $cleanup->execute([$search . '%']);
}
echo 'PASS: ' . json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL;
