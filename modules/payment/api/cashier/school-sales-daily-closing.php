<?php
declare(strict_types=1);
/**
 * SS-BR-11: School Sales Daily Cash Closing & Independent Reconciliation API.
 * - Cashier (payment.school_sales): open_shift, submit_closing
 * - Accounting Officer (payment.reconciliation.view): verify_closing (verify or escalate discrepancy)
 * - Accounting Manager (cashier.void.approve): resolve_discrepancy
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/SchoolSalesDailyClosingService.php';

function ssCloseRespond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));
    $role = getCurrentUserRoleKey();
    $actor = (int)(getCurrentUserId() ?? 0);
    $svc = new SchoolSalesDailyClosingService($pdo);

    if ($method === 'GET') {
        if (!paymentEffectivePermission($role, 'payment.school_sales') && !paymentEffectivePermission($role, 'payment.reconciliation.view') && !paymentEffectivePermission($role, 'cashier.void.approve') && !paymentEffectivePermission($role, 'report.view')) {
            smsLogAccessDenied('School Sales closing list denied');
            ssCloseRespond(['ok' => false, 'error' => 'FORBIDDEN'], 403);
        }
        $action = (string)($_GET['action'] ?? 'list');
        $data = match ($action) {
            'list' => $svc->listClosings(isset($_GET['status']) ? (string)$_GET['status'] : null, (int)($_GET['limit'] ?? 50)),
            'detail' => $svc->detail((int)($_GET['closing_id'] ?? 0)),
            default => throw new SchoolSalesClosingException('UNKNOWN_ACTION', 'Unknown closing read action.', 404),
        };
        ssCloseRespond(['ok' => true, 'data' => $data]);
    }

    if ($method !== 'POST') ssCloseRespond(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED'], 405);
    $raw = (string)file_get_contents('php://input');
    $input = $raw !== '' ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : $_POST;
    if (!is_array($input)) throw new InvalidArgumentException();
    $csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['csrf_token'] ?? '');
    if (!verifyCsrfToken($csrf)) ssCloseRespond(['ok' => false, 'error' => 'CSRF_INVALID'], 403);

    $action = (string)($input['action'] ?? '');
    if (in_array($action, ['open_shift', 'submit_closing'], true) && !paymentEffectivePermission($role, 'payment.school_sales')) {
        smsLogAccessDenied('School Sales Cashier closing action denied: ' . $action);
        ssCloseRespond(['ok' => false, 'error' => 'FORBIDDEN', 'message' => 'Cashier School Sales permission required.'], 403);
    }
    if ($action === 'verify_closing' && !paymentEffectivePermission($role, 'payment.reconciliation.view')) {
        smsLogAccessDenied('School Sales Officer verification denied');
        ssCloseRespond(['ok' => false, 'error' => 'FORBIDDEN', 'message' => 'Accounting Officer reconciliation verification permission required.'], 403);
    }
    if ($action === 'resolve_discrepancy' && !paymentEffectivePermission($role, 'cashier.void.approve')) {
        smsLogAccessDenied('School Sales Manager escalation resolution denied');
        ssCloseRespond(['ok' => false, 'error' => 'FORBIDDEN', 'message' => 'Accounting Manager authority is required to resolve escalated discrepancies.'], 403);
    }

    $data = match ($action) {
        'open_shift' => $svc->openShift((string)($input['business_date'] ?? ''), $actor, (string)($input['opening_cash'] ?? '0.00')),
        'submit_closing' => $svc->submitClosing((int)($input['closing_id'] ?? 0), $actor, (string)($input['actual_cash'] ?? ''), (string)($input['cashier_remarks'] ?? '')),
        'verify_closing' => $svc->verifyClosing((int)($input['closing_id'] ?? 0), $actor, (string)($input['verification_remarks'] ?? ''), !empty($input['escalate_to_manager'])),
        'resolve_discrepancy' => $svc->resolveEscalatedDiscrepancy((int)($input['closing_id'] ?? 0), $actor, (string)($input['resolution_remarks'] ?? '')),
        default => throw new SchoolSalesClosingException('UNKNOWN_ACTION', 'Unknown daily closing action.', 404),
    };
    logActivity('school_sales_closing_' . $action, 'School Sales daily closing ' . $action, 'payment');
    ssCloseRespond(['ok' => true, 'data' => $data, 'csrf_token' => generateCsrfToken()]);
} catch (SchoolSalesClosingException $e) {
    ssCloseRespond(['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
} catch (InvalidArgumentException | JsonException) {
    ssCloseRespond(['ok' => false, 'error' => 'VALIDATION_FAILED', 'message' => 'Invalid daily closing request.'], 422);
} catch (Throwable $e) {
    error_log('School Sales daily closing API failure: ' . $e->getMessage());
    ssCloseRespond(['ok' => false, 'error' => 'CLOSING_API_UNAVAILABLE', 'message' => 'Daily closing service is temporarily unavailable.'], 500);
}
