<?php
declare(strict_types=1);
/**
 * SS-BR-01: Flexible School Sales Product Categories API (Accounting Admin owned).
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/SchoolSalesCategoryManagementService.php';

function ssCatRespond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));
    $role = getCurrentUserRoleKey();
    $actor = (int)(getCurrentUserId() ?? 0);
    $svc = new SchoolSalesCategoryManagementService($pdo);

    if ($method === 'GET') {
        if (!paymentEffectivePermission($role, 'school_sales.catalog.view') && !paymentEffectivePermission($role, 'payment.school_sales')) {
            smsLogAccessDenied('School Sales categories read denied');
            ssCatRespond(['ok' => false, 'error' => 'FORBIDDEN', 'message' => 'School Sales catalog view permission required.'], 403);
        }
        ssCatRespond(['ok' => true, 'data' => $svc->listCategories(!empty($_GET['active_only']))]);
    }

    if ($method !== 'POST') ssCatRespond(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED'], 405);
    if (!paymentEffectivePermission($role, 'school_sales.catalog.manage')) {
        smsLogAccessDenied('School Sales category write denied');
        ssCatRespond(['ok' => false, 'error' => 'FORBIDDEN', 'message' => 'Accounting Admin catalog management authority is required.'], 403);
    }

    $raw = (string)file_get_contents('php://input');
    $input = $raw !== '' ? json_decode($raw, true, 512, JSON_THROW_ON_ERROR) : $_POST;
    if (!is_array($input)) throw new InvalidArgumentException();
    $csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['csrf_token'] ?? '');
    if (!verifyCsrfToken($csrf)) ssCatRespond(['ok' => false, 'error' => 'CSRF_INVALID'], 403);

    $action = (string)($input['action'] ?? '');
    $data = match ($action) {
        'create' => $svc->createCategory((string)($input['category_code'] ?? ''), (string)($input['category_name'] ?? ''), (int)($input['sort_order'] ?? 100), $actor),
        'rename' => $svc->renameCategory((int)($input['sale_category_id'] ?? 0), (string)($input['category_name'] ?? ''), isset($input['sort_order']) ? (int)$input['sort_order'] : null, $actor),
        'set_status' => $svc->setCategoryStatus((int)($input['sale_category_id'] ?? 0), (string)($input['status'] ?? ''), $actor),
        default => throw new SchoolSalesCategoryException('UNKNOWN_ACTION', 'Unknown category action.', 404),
    };
    logActivity('school_sales_category_' . $action, 'School Sales category ' . $action, 'payment');
    ssCatRespond(['ok' => true, 'data' => $data, 'csrf_token' => generateCsrfToken()]);
} catch (SchoolSalesCategoryException $e) {
    ssCatRespond(['ok' => false, 'error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
} catch (InvalidArgumentException | JsonException) {
    ssCatRespond(['ok' => false, 'error' => 'VALIDATION_FAILED', 'message' => 'Invalid request payload.'], 422);
} catch (Throwable $e) {
    error_log('School Sales categories API failure: ' . $e->getMessage());
    ssCatRespond(['ok' => false, 'error' => 'CATEGORY_API_UNAVAILABLE', 'message' => 'Category management is temporarily unavailable.'], 500);
}
