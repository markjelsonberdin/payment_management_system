<?php
declare(strict_types=1);
/**
 * Phase 2D: Exact-Centavo Historical As-Of Financial Position & Student Credit Aging API (Asia/Manila).
 * Protected by server-side report.view permission. Read-only.
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
requirePaymentPermission('report.view');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/StudentBalanceReadModelService.php';
require_once __DIR__ . '/../../includes/StudentCreditLedgerService.php';

function asOfRespond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET') {
        asOfRespond(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED', 'message' => 'Use GET.'], 405);
    }

    $action = (string)($_GET['action'] ?? 'as_of_report');
    $balanceModel = new StudentBalanceReadModelService($pdo);
    $creditService = new StudentCreditLedgerService($pdo);

    $data = match ($action) {
        'as_of_report' => $balanceModel->historicalAsOfReport(
            (string)($_GET['as_of'] ?? ''),
            isset($_GET['academic_year']) ? (string)$_GET['academic_year'] : null,
            isset($_GET['semester']) ? (string)$_GET['semester'] : null
        ),
        'student_credit_aging' => $creditService->agingAndUnclaimedReport(
            isset($_GET['as_of']) && trim((string)$_GET['as_of']) !== '' ? (string)$_GET['as_of'] : null,
            max(1, min(3650, (int)($_GET['unclaimed_days'] ?? 90)))
        ),
        'student_account' => $balanceModel->studentAccountSummary(
            (int)($_GET['student_id'] ?? 0),
            isset($_GET['as_of']) && trim((string)$_GET['as_of']) !== '' ? (string)$_GET['as_of'] : null
        ),
        default => throw new StudentCreditException('UNKNOWN_ACTION', 'Unknown reporting action.', 404),
    };

    asOfRespond(['ok' => true, 'data' => $data]);
} catch (StudentCreditException $e) {
    asOfRespond(['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
} catch (Throwable $e) {
    error_log('Historical As-Of / Credit report failure: ' . $e->getMessage());
    asOfRespond(['ok' => false, 'error' => 'REPORT_UNAVAILABLE', 'message' => 'Financial position report is temporarily unavailable.'], 500);
}
