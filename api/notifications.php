<?php
declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    define('SMS_PASSIVE_REQUEST', true);
}

require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/notifications.php';

header('Content-Type: application/json; charset=utf-8');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Authentication required.']);
    exit;
}

requireAuth();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $batchKey = (string) ($_POST['batch_key'] ?? '');
    smsMarkCurrentUserPaymentNotificationRead($batchKey);
} else {
    smsReleaseSessionLock();
}

$items = smsNotificationPayloadForCurrentUser();
echo json_encode([
    'ok' => true,
    'count' => count($items),
    'items' => $items,
]);
