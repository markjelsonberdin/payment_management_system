<?php
declare(strict_types=1);
/**
 * SS-BR-06 & SS-BR-10: School Sales Inventory & Physical Return Inspection API.
 * - Accounting Admin (school_sales.catalog.manage): initial stock, stock-in, manual adjustments.
 * - Cashier (payment.school_sales): damage/discrepancy report, physical return inspection (optional resellable restock).
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/SchoolSalesInventoryService.php';

function ssInvRespond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));
    $role = getCurrentUserRoleKey();
    $actor = (int)(getCurrentUserId() ?? 0);
    $svc = new SchoolSalesInventoryService($pdo);

    if ($method === 'GET') {
        if (!paymentEffectivePermission($role, 'school_sales.catalog.view') && !paymentEffectivePermission($role, 'payment.school_sales') && !paymentEffectivePermission($role, 'report.view')) {
            smsLogAccessDenied('School Sales inventory read denied');
            ssInvRespond(['ok' => false, 'error' => 'FORBIDDEN'], 403);
        }
        $action = (string)($_GET['action'] ?? 'overview');
        $data = match ($action) {
            'overview' => $svc->stockOverview(false),
            'low_stock' => $svc->stockOverview(true),
            'movements' => $svc->movementHistory((int)($_GET['sale_variant_id'] ?? 0), (int)($_GET['limit'] ?? 100)),
            default => throw new SchoolSalesInventoryException('UNKNOWN_ACTION', 'Unknown inventory read action.', 404),
        };
        ssInvRespond(['ok' => true, 'data' => $data]);
    }

    if ($method !== 'POST') ssInvRespond(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED'], 405);
    $raw = (string)file_get_contents('php://input');
    $input = $raw !== '' ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : $_POST;
    if (!is_array($input)) throw new InvalidArgumentException();
    $csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['csrf_token'] ?? '');
    if (!verifyCsrfToken($csrf)) ssInvRespond(['ok' => false, 'error' => 'CSRF_INVALID'], 403);

    $action = (string)($input['action'] ?? '');
    if (in_array($action, ['configure_initial', 'stock_in', 'manual_adjustment'], true)) {
        if (!paymentEffectivePermission($role, 'school_sales.catalog.manage')) {
            smsLogAccessDenied('School Sales Admin inventory write denied: ' . $action);
            ssInvRespond(['ok' => false, 'error' => 'FORBIDDEN', 'message' => 'Accounting Admin inventory management authority is required.'], 403);
        }
    } elseif (in_array($action, ['report_damage', 'inspect_return'], true)) {
        if (!paymentEffectivePermission($role, 'payment.school_sales')) {
            smsLogAccessDenied('School Sales Cashier inventory action denied: ' . $action);
            ssInvRespond(['ok' => false, 'error' => 'FORBIDDEN', 'message' => 'Cashier School Sales permission is required.'], 403);
        }
    }

    $canManage = paymentEffectivePermission($role, 'payment.school_sales.manage')
        || paymentEffectivePermission($role, 'school_sales.catalog.manage')
        || paymentEffectivePermission($role, 'payment.reconciliation.process');

    $data = match ($action) {
        'configure_initial' => $svc->configureInitialStock((int)($input['sale_variant_id'] ?? 0), (int)($input['initial_qty'] ?? 0), (int)($input['low_stock_threshold'] ?? 5), $actor, (string)($input['reason'] ?? ''), (string)($input['idempotency_key'] ?? '')),
        'stock_in' => $svc->recordStockIn((int)($input['sale_variant_id'] ?? 0), (int)($input['quantity'] ?? 0), $actor, (string)($input['reason'] ?? ''), (string)($input['idempotency_key'] ?? ''), isset($input['low_stock_threshold']) ? (int)$input['low_stock_threshold'] : null),
        'manual_adjustment' => $svc->recordManualAdjustment((int)($input['sale_variant_id'] ?? 0), (int)($input['quantity_delta'] ?? 0), $actor, (string)($input['reason'] ?? ''), (string)($input['idempotency_key'] ?? ''), isset($input['low_stock_threshold']) ? (int)$input['low_stock_threshold'] : null),
        'report_damage' => $svc->reportDamageOrDiscrepancy((int)($input['sale_variant_id'] ?? 0), (int)($input['quantity'] ?? 0), $actor, (string)($input['reason'] ?? ''), (string)($input['idempotency_key'] ?? '')),
        'inspect_return' => $svc->inspectReturnAndMaybeRestock((int)($input['cashier_sale_void_id'] ?? 0), (int)($input['sale_variant_id'] ?? 0), (int)($input['returned_quantity'] ?? 0), (string)($input['inspection_result'] ?? ''), (string)($input['inspection_notes'] ?? ''), $actor, null, $canManage),
        default => throw new SchoolSalesInventoryException('UNKNOWN_ACTION', 'Unknown inventory action.', 404),
    };
    logActivity('school_sales_inventory_' . $action, 'School Sales inventory ' . $action, 'payment');
    ssInvRespond(['ok' => true, 'data' => $data, 'csrf_token' => generateCsrfToken()]);
} catch (SchoolSalesInventoryException $e) {
    ssInvRespond(['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
} catch (InvalidArgumentException | JsonException) {
    ssInvRespond(['ok' => false, 'error' => 'VALIDATION_FAILED', 'message' => 'Invalid inventory request.'], 422);
} catch (Throwable $e) {
    error_log('School Sales inventory API failure: ' . $e->getMessage());
    ssInvRespond(['ok' => false, 'error' => 'INVENTORY_API_UNAVAILABLE', 'message' => 'Inventory service is temporarily unavailable.'], 500);
}
