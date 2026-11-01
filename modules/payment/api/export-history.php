<?php
/** Filtered Payment History & Ledger XLSX export. */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
if (!defined('PAYMENT_DB_SAFE_FAILURE')) define('PAYMENT_DB_SAFE_FAILURE', true);
require_once __DIR__ . '/../database/db_connect.php';
require_once __DIR__ . '/../includes/PaymentHistoryService.php';
require_once __DIR__ . '/../includes/PaymentExportSnapshot.php';
require_once __DIR__ . '/../includes/SimpleXlsxWriter.php';
require_once __DIR__ . '/../includes/PaymentReadOnlyEndpointRequest.php';

requireAuth();
$cashierHistoryMode = getCurrentUserRoleKey() === 'cashier';
requirePaymentPermission($cashierHistoryMode ? 'payment.walkin_history' : 'ledger.export');
if (!PaymentReadOnlyEndpointRequest::isGet((string) ($_SERVER['REQUEST_METHOD'] ?? ''))) {
    header('Allow: GET'); http_response_code(405); exit('Method not allowed.');
}

$filters = [
    'search' => trim((string) ($_GET['search'] ?? '')),
    'status' => (string) ($_GET['status'] ?? ''),
    'channel' => (string) ($_GET['channel'] ?? ''),
    'date_range' => (string) ($_GET['date_range'] ?? ''),
    'processed_by' => (string) ($_GET['processed_by'] ?? ''),
    'category_id' => (string) ($_GET['category_id'] ?? ''),
];
$sort = (string) ($_GET['sort'] ?? 'date');
$dir = strtoupper((string) ($_GET['dir'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
$allowedSort = ['date', 'amount', 'status', 'channel', 'reference', 'student', 'total'];
if (!in_array($sort, $allowedSort, true)) $sort = 'date';

$snapshotTables = ['payments', 'students', 'billing', 'payment_allocations', 'billing_items', 'fees'];
$exportedCount = 0;
try {
    if (!$pdo instanceof PDO) throw new RuntimeException('Payment database is unavailable.');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    PaymentExportSnapshot::begin($pdo, $snapshotTables);
    $snapshotStartedAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s P');
    $historyService = new PaymentHistoryService($pdo, $cashierHistoryMode ? (int) getCurrentUserId() : null);
    $matchingCount = $historyService->getTotalPaymentsCount($filters);
    if ($matchingCount + 7 > SimpleXlsxWriter::MAX_WORKSHEET_ROWS) {
        throw new RuntimeException('The matching ledger exceeds Excel\'s worksheet row limit. Narrow the filters to export it in separate ranges.');
    }
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $cursor = $historyService->getExportCursor($filters, $sort, $dir);

    $rows = (static function () use ($cursor, $pdo, $matchingCount, $snapshotStartedAt, &$exportedCount): Generator {
        try {
            yield ['Export completeness', 'COMPLETE'];
            yield ['Matching records in consistent snapshot', $matchingCount];
            yield ['Records included', $matchingCount];
            yield ['Snapshot isolation', 'MariaDB InnoDB REPEATABLE READ'];
            yield ['Snapshot started at (PHT)', $snapshotStartedAt];
            yield [];
            yield [
                'OR / Ref No.', 'Receipt No.', 'Student Number', 'Student Name', 'Course',
                'Transaction Type', 'Payment Channel', 'Applied Allocation Amount', 'Processing Fee',
                'Checkout / Cash Received', 'Status', 'Legacy Payment Date', 'Created At (Attempt)',
                'Verified At (Official)', 'Remarks', 'Payment Header Amount', 'Environment', 'Reporting Date',
            ];
            while ($pay = $cursor->fetch(PDO::FETCH_ASSOC)) {
                $exportedCount++;
                $isOnline = in_array(strtolower((string) ($pay['payment_channel'] ?? $pay['payment_method'] ?? '')), ['gcash', 'maya', 'card', 'qrph', 'paymongo', 'visa', 'mastercard'], true);
                $applied = $pay['applied_amount'] === null ? 'Not posted' : number_format((float) $pay['applied_amount'], 2, '.', '');
                $fee = $pay['processing_fee'] === null
                    ? ($isOnline ? 'Not recorded' : 'Not applicable / not recorded')
                    : number_format((float) $pay['processing_fee'], 2, '.', '');
                $checkout = 'Not recorded';
                if ($isOnline && ($pay['payment_status'] ?? '') === 'Verified' && $pay['checkout_total'] !== null) {
                    $checkout = number_format((float) $pay['checkout_total'], 2, '.', '');
                } elseif (($pay['transaction_type'] ?? '') === 'Walk-in' && ($pay['payment_status'] ?? '') === 'Verified' && $pay['cash_received'] !== null) {
                    $checkout = 'Cash received: ' . number_format((float) $pay['cash_received'], 2, '.', '');
                }
                yield [
                    $pay['reference_number'] ?? '', $pay['receipt_number'] ?? '',
                    $pay['student_number'] ?? '', $pay['full_name'] ?? '', $pay['course'] ?? '',
                    $pay['transaction_type'] ?? '', $pay['payment_channel'] ?? $pay['payment_method'] ?? '',
                    $applied, $fee, $checkout, $pay['payment_status'] ?? '',
                    $pay['payment_date'] ?? '', $pay['created_at'] ?? '', $pay['verified_at'] ?? '',
                    $pay['remarks'] ?? '', number_format((float) $pay['amount'], 2, '.', ''),
                    $pay['gateway_environment'] ?? 'Unknown', $pay['recorded_at'] ?? '',
                ];
            }
        } finally {
            $cursor->closeCursor();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    })();

    SimpleXlsxWriter::download(
        'accounting-payment-ledger-' . date('Ymd-His') . '.xlsx',
        $rows,
        $cashierHistoryMode ? 'Cashier History' : 'Payment Ledger',
        null,
        static function () use ($pdo, &$exportedCount, $matchingCount): void {
            if (!$pdo->inTransaction() || $exportedCount !== $matchingCount) {
                throw new RuntimeException('Export row count did not match the consistent snapshot.');
            }
            $pdo->commit();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    );
} catch (Throwable $e) {
    if (isset($cursor) && $cursor instanceof PDOStatement) $cursor->closeCursor();
    if ($pdo->inTransaction()) $pdo->rollBack();
    try { $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); } catch (Throwable $ignored) {}
    error_log('Payment history XLSX generation: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Unable to create the Excel export. Please try again.';
    }
}
