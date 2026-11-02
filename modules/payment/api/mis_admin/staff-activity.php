<?php
declare(strict_types=1);

$staffActivityExport = ($_GET['export'] ?? '') === 'csv';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !$staffActivityExport) {
    define('SMS_PASSIVE_REQUEST', true);
}

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentStaffActivityService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function paymentStaffActivityRespond(array $body, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (!isAuthenticated()) {
    paymentStaffActivityRespond(['ok' => false, 'error' => 'AUTHENTICATION_REQUIRED',
        'message' => 'Authentication is required.'], 401);
}
if (!paymentRoleAllowsPermission(getCurrentUserRoleKey(), 'payment.security.view')
    || !userCanAccessModule('payment.security.view')) {
    smsLogAccessDenied('Staff activity log');
    paymentStaffActivityRespond(['ok' => false, 'error' => 'NOT_AUTHORIZED',
        'message' => 'You are not authorized to view staff activity.'], 403);
}
requireAuth();
requirePaymentPermission('payment.security.view');

try {
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'GET') {
        header('Allow: GET');
        paymentStaffActivityRespond(['ok' => false, 'error' => 'METHOD_NOT_ALLOWED', 'message' => 'Use GET.'], 405);
    }
    $pdo = db();
    if (!$pdo) throw new RuntimeException('Core database unavailable.');
    $actor = $pdo->prepare('SELECT role_key, status FROM users WHERE id = ? LIMIT 1');
    $actor->execute([getCurrentUserId()]);
    $actorRow = $actor->fetch(PDO::FETCH_ASSOC);
    if (!$actorRow || $actorRow['status'] !== 'active' || $actorRow['role_key'] !== 'mis_admin'
        || $actorRow['role_key'] !== getCurrentUserRoleKey()) {
        paymentStaffActivityRespond(['ok' => false, 'error' => 'ACTOR_SESSION_STALE',
            'message' => 'Your account authority changed. Sign in again.'], 403);
    }

    // Without a trusted proxy list every visitor shares the proxy's address, so address-based alerts would mislead.
    $ipReliable = trim((string) getenv('TRUSTED_PROXY_CIDRS')) !== '' || getenv('APP_ENV') === 'local';

    $paymentPdo = null;
    try {
        require_once __DIR__ . '/../../config/env_loader.php';
        payment_load_env(__DIR__ . '/../../.env');
        $host = getenv('PAYMENT_DB_HOST') ?: (getenv('DB_HOST') ?: '127.0.0.1');
        $port = getenv('PAYMENT_DB_PORT') ?: (getenv('DB_PORT') ?: '3307');
        $database = getenv('PAYMENT_DB_DATABASE') ?: (getenv('DB_DATABASE') ?: 'payment_db');
        $charset = getenv('PAYMENT_DB_CHARSET') ?: 'utf8mb4';
        $paymentPdo = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=$charset",
            getenv('PAYMENT_DB_USER') ?: (getenv('DB_USERNAME') ?: 'root'),
            getenv('PAYMENT_DB_PASS') ?: (getenv('DB_PASSWORD') ?: ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
    } catch (Throwable $e) {
        error_log('Staff activity: Payment database unavailable for audit delivery count');
    }

    $service = new PaymentStaffActivityService($pdo, $ipReliable, $paymentPdo);
    $input = $_GET;
    unset($input['export']);

    if ($staffActivityExport) {
        $filters = $service->validateFilters($input);
        $rows = $service->exportRows($filters);
        logActivity('data_export', 'Exported staff activity log, ' . (count($rows) - 1) . ' row(s), ' . $filters['date_from'] . ' to ' . $filters['date_to'], 'payment');
        smsReleaseSessionLock();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="staff-activity-' . date('Ymd-His') . '.csv"');
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb');
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $row) fputcsv($out, $row, ',', '"', '');
        fclose($out);
        exit;
    }

    smsReleaseSessionLock();
    paymentStaffActivityRespond(['ok' => true, 'data' => $service->load($input)]);
} catch (InvalidArgumentException $e) {
    paymentStaffActivityRespond(['ok' => false, 'error' => 'INVALID_FILTER', 'message' => $e->getMessage()], 422);
} catch (Throwable $e) {
    error_log('Staff activity failed: ' . get_class($e));
    paymentStaffActivityRespond(['ok' => false, 'error' => 'STAFF_ACTIVITY_UNAVAILABLE',
        'message' => 'Staff activity is temporarily unavailable.'], 500);
}
