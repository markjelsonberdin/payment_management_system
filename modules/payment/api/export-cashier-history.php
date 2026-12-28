<?php
require_once __DIR__ . '/../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/CashierHistoryExportService.php';
require_once __DIR__ . '/../includes/PaymentExportSnapshot.php';
require_once __DIR__ . '/../includes/SimpleXlsxWriter.php';

requireAuth();
requirePaymentPermission('payment.walkin_history');
logActivity('data_export', 'Exported cashier transaction history', 'payment');
$cashierId = (int) getCurrentUserId();
$filters = [
    'date_range' => (string) ($_GET['date_range'] ?? ''),
    'search' => trim((string) ($_GET['search'] ?? '')),
    'status' => (string) ($_GET['status'] ?? ''),
    'channel' => (string) ($_GET['channel'] ?? ''),
    'period_month' => $_GET['period_month'] ?? null,
    'period_year' => $_GET['period_year'] ?? null,
];

$exportedCount = 0;
try {
    if (!$pdo instanceof PDO) throw new RuntimeException('Payment database is unavailable.');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $snapshotTables = ['payments', 'students', 'billing', 'payment_allocations', 'billing_items', 'fees', 'fee_categories', 'cash_sales', 'cash_sale_items'];
    $voidTblStmt = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('cashier_sale_voids', 'cash_sale_line_reversals')");
    foreach ($voidTblStmt->fetchAll(PDO::FETCH_COLUMN) as $voidTbl) {
        $snapshotTables[] = (string) $voidTbl;
    }
    PaymentExportSnapshot::begin($pdo, $snapshotTables);
    $snapshotStartedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s P');
    $service = new CashierHistoryExportService($pdo, $cashierId);
    $matchingCount = $service->count($filters);
    if ($matchingCount + 7 > SimpleXlsxWriter::MAX_WORKSHEET_ROWS) {
        throw new RuntimeException('Cashier history exceeds Excel\'s worksheet row limit. Narrow the filters to export it in separate ranges.');
    }
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $stmt = $service->cursor($filters);
    $rows = (static function () use ($stmt, $pdo, $matchingCount, $snapshotStartedAt, &$exportedCount): Generator {
        try {
            yield ['Export completeness', 'COMPLETE'];
            yield ['Matching records in consistent snapshot', $matchingCount];
            yield ['Records included', $matchingCount];
            yield ['Snapshot isolation', 'MariaDB InnoDB REPEATABLE READ'];
            yield ['Snapshot started at (PHT)', $snapshotStartedAt];
            yield [];
            yield ['Transaction Date', 'Reference No.', 'OR No.', 'Student Number', 'Student Name', 'Transaction Type', 'Fee Category / Item', 'Amount', 'Header Amount', 'Allocated Academic Amount', 'Header - Allocation Difference', 'Allocation Integrity', 'Payment Method', 'Status', 'Processed By', 'Remarks'];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $exportedCount++;
                $isAcademic = $row['transaction_type'] === 'Academic Payment';
                $mismatch = $isAcademic && (int) $row['allocation_mismatch'] === 1;
                yield [$row['recorded_at'], $row['reference'], $row['receipt'], $row['student_number'], $row['full_name'], $row['transaction_type'], $row['details'], $row['total'], $row['header_amount'], $isAcademic ? $row['total'] : '', $isAcademic ? $row['amount_difference'] : '', $isAcademic ? ($mismatch ? 'MISMATCH' : 'MATCH') : 'N/A — School Sale', $row['payment_method'], $row['status'], getCurrentUserName(), $row['remarks']];
            }
        } finally {
            $stmt->closeCursor();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    })();
    SimpleXlsxWriter::download('cashier-transactions-' . date('Ymd-His') . '.xlsx', $rows, 'Cashier Transactions', null, static function () use ($pdo, &$exportedCount, $matchingCount): void {
        if (!$pdo->inTransaction() || $exportedCount !== $matchingCount) throw new RuntimeException('Cashier export row count did not match the consistent snapshot.');
        $pdo->commit();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    });
} catch (Throwable $e) {
    if (isset($stmt) && $stmt instanceof PDOStatement) $stmt->closeCursor();
    if ($pdo->inTransaction()) $pdo->rollBack();
    try { $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); } catch (Throwable $ignored) {}
    error_log('Cashier history export failed: ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Unable to export cashier history.';
}
