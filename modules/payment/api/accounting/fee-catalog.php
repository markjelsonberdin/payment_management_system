<?php

declare(strict_types=1);

/*
 * FS-T7: JSON API for the Fee Catalogue (groups, breakdowns, priority and order, admin program codes).
 *
 * GET  ?action=catalogue
 * POST {action, fee_catalog_group_id|fee_id, data:{...}} with X-CSRF-Token and X-Correlation-Id.
 *
 * Only gathers session facts; every rule lives in FeeCatalogApiController and FeeCatalogService.
 * Behind PAYMENT_FEE_SETUP_TABS_ENABLED until FS-T10 passes.
 */

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/StructuredActivityAuditWriter.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeCatalogApiController.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** @return never */
function feeCatalogApiRespond(array $response): void
{
    http_response_code((int) $response['status']);
    echo json_encode($response['body'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    if (!isAuthenticated()) {
        feeCatalogApiRespond(['status' => 401, 'body' => ['ok' => false, 'error' => 'AUTHENTICATION_REQUIRED', 'message' => 'Please sign in again.']]);
    }
    if (!paymentFeeSetupTabsEnabled()) {
        feeCatalogApiRespond(['status' => 404, 'body' => ['ok' => false, 'error' => 'FEATURE_DISABLED', 'message' => 'This page is not turned on yet.']]);
    }
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $input = [];
    if ($method === 'POST') {
        $raw = (string) file_get_contents('php://input');
        $input = $raw === '' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($input) || ($input !== [] && array_is_list($input))) throw new InvalidArgumentException('INVALID_JSON_OBJECT');
    }
    $role = getCurrentUserRoleKey();
    $permissions = [];
    foreach ([FeeCatalogApiController::PERMISSION_VIEW, FeeCatalogApiController::PERMISSION_MANAGE] as $permission) {
        if (paymentEffectivePermission($role, $permission)) $permissions[] = $permission;
    }
    $actor = [
        'user_id' => (int) (getCurrentUserId() ?? 0), 'user_name' => getCurrentUserName(), 'role_key' => $role,
        'ip_address' => smsClientIp(), 'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
    ];
    $corePdo = db();
    require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
    if (!($pdo instanceof PDO)) throw new RuntimeException('Payment database unavailable.');
    $outbox = new PaymentAuditOutboxService($pdo, $corePdo instanceof PDO ? new StructuredActivityAuditWriter($corePdo) : null);
    $controller = new FeeCatalogApiController(new FeeCatalogService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox), $outbox));
    $response = $controller->handle($method, $_GET, $input, [
        'authenticated' => true,
        'csrf_valid' => $method !== 'POST' || verifyCsrfToken((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? ''))),
        'correlation_id' => (string) ($_SERVER['HTTP_X_CORRELATION_ID'] ?? ($input['correlation_id'] ?? '')),
        'permissions' => $permissions,
        'actor' => $actor,
    ]);
    if ($method === 'GET' && $response['status'] === 200) $response['body']['csrf_token'] = generateCsrfToken();
    feeCatalogApiRespond($response);
} catch (JsonException|InvalidArgumentException $e) {
    feeCatalogApiRespond(['status' => 422, 'body' => ['ok' => false, 'error' => 'INVALID_REQUEST', 'message' => 'The request body must be a valid JSON object.']]);
} catch (Throwable $e) {
    error_log('Fee Catalogue API failure: ' . get_class($e) . ': ' . $e->getMessage());
    feeCatalogApiRespond(['status' => 500, 'body' => ['ok' => false, 'error' => 'FEE_CATALOGUE_UNAVAILABLE', 'message' => 'The fee catalogue is temporarily unavailable. Try again later.']]);
}
