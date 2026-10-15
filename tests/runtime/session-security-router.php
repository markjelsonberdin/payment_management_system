<?php
declare(strict_types=1);

// Test-only HTTP router. This file is mounted only by the isolated CI job.
if (getenv('SMS2_RUNTIME_TEST_MODE') !== '1'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') {
    http_response_code(404);
    exit;
}

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (!is_string($path) || !str_starts_with($path, '/__runtime/')) {
    return false;
}

require_once '/var/www/html/config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function runtimeJson(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR);
    exit;
}

function runtimeAuthorized(): bool
{
    $expected = (string) getenv('SMS2_RUNTIME_TEST_TOKEN');
    $provided = (string) ($_SERVER['HTTP_X_SMS2_TEST_TOKEN'] ?? '');
    return $expected !== '' && hash_equals($expected, $provided);
}

if ($path === '/__runtime/login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($data)) {
        runtimeJson(400, ['ok' => false]);
    }
    $result = smsLoginAttempt((string) ($data['username'] ?? ''), (string) ($data['password'] ?? ''));
    runtimeJson(!empty($result['ok']) ? 200 : 401, ['ok' => !empty($result['ok'])]);
}

if ($path === '/__runtime/protected' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    requireAuth();
    runtimeJson(200, ['ok' => true, 'user_id' => getCurrentUserId()]);
}

if ($path === '/__runtime/csrf' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!runtimeAuthorized()) {
        runtimeJson(404, ['ok' => false]);
    }
    requireAuth();
    require_once ROOT_PATH . '/includes/security.php';
    runtimeJson(200, ['ok' => true, 'csrf_token' => generateCsrfToken()]);
}

if (!runtimeAuthorized() || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    runtimeJson(404, ['ok' => false]);
}

$data = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($data)) {
    runtimeJson(400, ['ok' => false]);
}

if ($path === '/__runtime/admin-password-reset') {
    requireAuth();
    if (getCurrentUserRoleKey() !== 'admin') {
        runtimeJson(403, ['ok' => false]);
    }
    $ok = smsSetUserPassword((int) ($data['user_id'] ?? 0), (string) ($data['password'] ?? ''), true);
    runtimeJson($ok ? 200 : 409, ['ok' => $ok]);
}

if ($path === '/__runtime/create-reset-token') {
    requireAuth();
    if (getCurrentUserRoleKey() !== 'admin') {
        runtimeJson(403, ['ok' => false]);
    }
    $token = smsCreatePasswordResetToken((int) ($data['user_id'] ?? 0));
    runtimeJson($token !== null ? 200 : 409, ['ok' => $token !== null, 'token' => $token]);
}

if ($path === '/__runtime/consume-reset-token') {
    $ok = smsResetPasswordWithToken((string) ($data['token'] ?? ''), (string) ($data['password'] ?? ''));
    runtimeJson($ok ? 200 : 409, ['ok' => $ok]);
}

if ($path === '/__runtime/revoke-self') {
    requireAuth();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        smsBumpUserKickEpoch($pdo, (int) getCurrentUserId());
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        runtimeJson(409, ['ok' => false]);
    }
    runtimeJson(200, ['ok' => true]);
}

runtimeJson(404, ['ok' => false]);
