<?php

declare(strict_types=1);

/*
 * FS-T5b: JSON API for the Academic Terms tab of the new Fee Setup page.
 *
 * GET  ?action=overview | term | opening_readiness | closing_readiness  (academic_term_id where needed)
 * POST {action, academic_year_id|academic_term_id, data:{...}} with headers X-CSRF-Token and
 *      X-Correlation-Id (one UUID v4 per user action; a repeat returns the first result).
 *
 * This file only gathers session facts and builds the service. Every rule lives in
 * AcademicTermApiController and AcademicTermService. Behind the PAYMENT_FEE_SETUP_TABS_ENABLED
 * flag until FS-T10 passes.
 */

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/StructuredActivityAuditWriter.php';
require_once ROOT_PATH . '/modules/payment/includes/AcademicTermApiController.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingTermActivityReader.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentTermCloseBlockerReader.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeScheduleVersionService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** @return never */
function academicTermsApiRespond(array $response): void
{
    http_response_code((int) $response['status']);
    echo json_encode($response['body'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** @return array<string,mixed> */
function academicTermsApiInput(): array
{
    $raw = (string) file_get_contents('php://input');
    if ($raw === '') return [];
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded) || array_is_list($decoded)) throw new InvalidArgumentException('INVALID_JSON_OBJECT');
    return $decoded;
}

try {
    if (!isAuthenticated()) {
        academicTermsApiRespond(['status' => 401, 'body' => ['ok' => false, 'error' => 'AUTHENTICATION_REQUIRED', 'message' => 'Please sign in again.']]);
    }
    if (!paymentFeeSetupTabsEnabled()) {
        academicTermsApiRespond(['status' => 404, 'body' => ['ok' => false, 'error' => 'FEATURE_DISABLED', 'message' => 'This page is not turned on yet.']]);
    }

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $input = $method === 'POST' ? academicTermsApiInput() : [];
    $role = getCurrentUserRoleKey();
    // Effective permission = role ceiling + explicit Core grant (paymentEffectivePermission). Fee Setup
    // (fee.view) is also required, so the API never answers someone who cannot open the page.
    $permissions = [];
    if (paymentEffectivePermission($role, 'fee.view') && paymentEffectivePermission($role, AcademicTermApiController::PERMISSION)) {
        $permissions[] = AcademicTermApiController::PERMISSION;
    }
    $csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? ''));
    $correlationId = (string) ($_SERVER['HTTP_X_CORRELATION_ID'] ?? ($input['correlation_id'] ?? ''));
    $actor = [
        'user_id' => (int) (getCurrentUserId() ?? 0),
        'user_name' => getCurrentUserName(),
        'role_key' => $role,
        'ip_address' => smsClientIp(),
        'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
    ];

    $corePdo = db();
    require_once ROOT_PATH . '/modules/payment/database/db_connect.php';
    if (!($pdo instanceof PDO)) throw new RuntimeException('Payment database unavailable.');
    $coreWriter = $corePdo instanceof PDO ? new StructuredActivityAuditWriter($corePdo) : null;
    $outbox = new PaymentAuditOutboxService($pdo, $coreWriter);
    $activity = new BillingTermActivityReader($pdo);
    $service = new AcademicTermService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox), $outbox,
        $activity, new PaymentTermCloseBlockerReader($pdo),
        // OR-12 + OR-15: Drafts of an Upcoming term archived unused are archived with it.
        new FeeScheduleVersionService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox), $outbox, new AdminProgramListScopeProvider($pdo)));

    // History shows staff names from Core/Identity (read only). Missing names fall back to "User #id".
    $userNames = $corePdo instanceof PDO ? static function (array $ids) use ($corePdo): array {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $corePdo->prepare("SELECT id, COALESCE(NULLIF(TRIM(full_name), ''), username) AS name FROM users WHERE id IN ($marks)");
        $stmt->execute(array_values($ids));
        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $names[(int) $row['id']] = (string) $row['name'];
        return $names;
    } : null;

    $controller = new AcademicTermApiController($service, $activity, $userNames);
    $response = $controller->handle($method, $_GET, $input, [
        'authenticated' => true,
        'csrf_valid' => $method !== 'POST' || verifyCsrfToken($csrf),
        'correlation_id' => $correlationId,
        'permissions' => $permissions,
        'actor' => $actor,
    ]);
    if ($method === 'GET' && $response['status'] === 200) $response['body']['csrf_token'] = generateCsrfToken();
    academicTermsApiRespond($response);
} catch (JsonException|InvalidArgumentException $e) {
    academicTermsApiRespond(['status' => 422, 'body' => ['ok' => false, 'error' => 'INVALID_REQUEST', 'message' => 'The request body must be a valid JSON object.']]);
} catch (Throwable $e) {
    error_log('Academic Terms API failure: ' . get_class($e) . ': ' . $e->getMessage());
    academicTermsApiRespond(['status' => 500, 'body' => ['ok' => false, 'error' => 'ACADEMIC_TERMS_UNAVAILABLE', 'message' => 'Academic Terms is temporarily unavailable. Try again later.']]);
}
