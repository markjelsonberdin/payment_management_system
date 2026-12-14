<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/CashierSaleVoidService.php';

function cashierVoidRespond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function cashierVoidInput(): array
{
    $raw = (string) file_get_contents('php://input');
    if ($raw === '') return $_POST;
    $value = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($value)) throw new InvalidArgumentException('Request must be an object.');
    return $value;
}

try {
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        cashierVoidRespond(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED', 'message' => 'Use POST.'], 405);
    }
    $input = cashierVoidInput();
    $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['csrf_token'] ?? '');
    if (!verifyCsrfToken($csrf)) {
        cashierVoidRespond(['ok' => false, 'error' => 'CSRF_INVALID', 'message' => 'Your security token is invalid or expired.'], 403);
    }
    if (!CashierSaleVoidService::enabled()) {
        cashierVoidRespond(['ok' => false, 'error' => 'SCHOOL_SALE_VOID_DISABLED', 'message' => 'School Sale void requests are disabled until the C4 schema preflight and owner deployment gate are complete.'], 503);
    }

    $actor = (int) (getCurrentUserId() ?? 0);
    $action = (string) ($input['action'] ?? '');
    $service = new CashierSaleVoidService($pdo);

    $permission = match ($action) {
        'available_lines', 'my_requests', 'request' => 'cashier.void.request',
        'execute' => 'cashier.void.execute',
        'manager_queue', 'approve', 'reject' => 'cashier.void.approve',
        default => '',
    };
    if ($permission === '') cashierVoidRespond(['ok' => false, 'error' => 'UNKNOWN_ACTION', 'message' => 'Unknown School Sale void action.'], 404);
    if (!paymentEffectivePermission(getCurrentUserRoleKey(), $permission)) {
        cashierVoidRespond(['ok' => false, 'error' => 'VOID_PERMISSION_DENIED', 'message' => 'Your Payment role does not have authority for this void action.'], 403);
    }

    $data = match ($action) {
        'available_lines' => ['lines' => $service->availableLines($actor)],
        'my_requests' => ['requests' => $service->requests($actor, false, (string) ($input['status'] ?? ''))],
        'manager_queue' => ['requests' => $service->requests($actor, true, (string) ($input['status'] ?? 'Pending'))],
        'request' => $service->request((int) ($input['cash_sale_line_id'] ?? 0), $actor, (string) ($input['reason'] ?? '')),
        'approve' => $service->decide((int) ($input['request_id'] ?? 0), $actor, true, (string) ($input['decision_note'] ?? '')),
        'reject' => $service->decide((int) ($input['request_id'] ?? 0), $actor, false, (string) ($input['decision_note'] ?? '')),
        'execute' => $service->execute((int) ($input['request_id'] ?? 0), $actor),
    };

    if ($action === 'request' && empty($data['duplicate_request'])) {
        logActivity('cashier_sale_void_requested', 'Cashier submitted full-line School Sale refund request #' . (string) ($data['request_id'] ?? ''), 'payment');
    } elseif ($action === 'approve') {
        logActivity('cashier_sale_void_approved', 'Accounting Manager approved School Sale refund request #' . (string) ($input['request_id'] ?? ''), 'payment');
    } elseif ($action === 'reject') {
        logActivity('cashier_sale_void_rejected', 'Accounting Manager rejected School Sale refund request #' . (string) ($input['request_id'] ?? ''), 'payment');
    } elseif ($action === 'execute' && empty($data['duplicate_execution'])) {
        logActivity('cashier_sale_void_executed', 'Cashier executed approved School Sale refund request #' . (string) ($input['request_id'] ?? ''), 'payment');
    }

    cashierVoidRespond(['ok' => true, 'data' => $data]);
} catch (CashierSaleVoidException $e) {
    cashierVoidRespond(['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
} catch (JsonException|InvalidArgumentException $e) {
    cashierVoidRespond(['ok' => false, 'error' => 'REQUEST_INVALID', 'message' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('Cashier School Sale void API: ' . $e->getMessage());
    cashierVoidRespond(['ok' => false, 'error' => 'VOID_SERVICE_UNAVAILABLE', 'message' => 'The School Sale void service is temporarily unavailable.'], 500);
}
