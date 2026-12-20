<?php
declare(strict_types=1);
/**
 * SS-BR-12: Separated School Sales, Inventory & Cash Reconciliation Report API (report.view).
 * Strictly separated from Student Tuition / Assessment collections.
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
requirePaymentPermission('report.view');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/SchoolSalesDailyClosingService.php';

try {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED']);
        exit;
    }
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $start = (string)($_GET['start_date'] ?? $today);
    $end = (string)($_GET['end_date'] ?? $today);
    $svc = new SchoolSalesDailyClosingService($pdo);
    echo json_encode(['ok' => true, 'data' => $svc->salesAndReconciliationReport($start, $end)], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (SchoolSalesClosingException $e) {
    http_response_code($e->httpStatus);
    echo json_encode(['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()]);
} catch (Throwable $e) {
    error_log('School Sales report API failure: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'SCHOOL_SALES_REPORT_UNAVAILABLE', 'message' => 'School Sales report is temporarily unavailable.']);
}
