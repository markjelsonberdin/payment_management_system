<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('SMS2_RUNTIME_TEST_MODE') !== '1'
    || (string) getenv('SMS2_DB_DATABASE') !== 'sms2_runtime_test'
    || (string) getenv('SMS2_DB_HOST') !== 'runtime-db') {
    fwrite(STDERR, "Refusing to run outside the disposable runtime database.\n");
    exit(1);
}

// config.php's legacy exception handler exits with status 0. Emit a failure
// marker on early exit; the workflow rejects any run missing the PASS marker.
$runtimeSuiteCompleted = false;
register_shutdown_function(static function () use (&$runtimeSuiteCompleted): void {
    if (!$runtimeSuiteCompleted) {
        fwrite(STDERR, "FAIL: application-flow runtime suite did not reach its completion marker.\n");
    }
});

require_once '/var/www/html/config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/module-controls.php';
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, "FAIL: application-flow runtime suite aborted before its completion marker.\n");
    exit(1);
});

$pdo = getDatabaseConnection();
$checks = 0;
function applicationRuntimeCheck(bool $condition, string $label): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
}

$roles = [
    ['admin', 'Test Super Admin'],
    ['mis_admin', 'Test MIS Admin'],
    ['accounting_officer', 'Test Accounting Officer'],
    ['cashier', 'Test Cashier'],
];
$insertRole = $pdo->prepare('INSERT IGNORE INTO roles (role_key, label) VALUES (?, ?)');
foreach ($roles as $role) {
    $insertRole->execute($role);
}
$grant = $pdo->prepare('INSERT INTO role_permissions (role_key, module_key, granted) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE granted=1');
foreach (['payment_users.view', 'payment_users.role.assign', 'payment_users.deactivate'] as $permission) {
    $grant->execute(['mis_admin', $permission]);
}
$grant->execute(['accounting_officer', 'payment']);
$pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')
    ->execute(['mail_show_link_on_failure', '1']);
$pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')
    ->execute(['max_failed_logins', '1']);

$newPassword = static fn(): string => 'Rt!' . bin2hex(random_bytes(12)) . '7Z';
$createUser = static function (string $username, string $role, string $password) use ($pdo): int {
    $stmt = $pdo->prepare('INSERT INTO users (username,email,password_hash,full_name,role_key,status) VALUES (?,?,?,?,?,\'active\')');
    $stmt->execute([$username, $username . '@example.invalid', password_hash($password, PASSWORD_DEFAULT), 'Runtime ' . $username, $role]);
    return (int) $pdo->lastInsertId();
};
$staffPassword = $newPassword();
$adminPassword = $newPassword();
$misAdminPassword = $newPassword();
$targetPassword = $newPassword();
$lockPassword = $newPassword();
$staffId = $createUser('runtime-otp-staff', 'accounting_officer', $staffPassword);
$adminId = $createUser('runtime-otp-admin', 'admin', $adminPassword);
$createUser('runtime-mis-admin', 'mis_admin', $misAdminPassword);
$targetId = $createUser('runtime-personnel', 'accounting_officer', $targetPassword);
$lockUserId = $createUser('runtime-lockout', 'accounting_officer', $lockPassword);

$serverToken = (string) getenv('SMS2_RUNTIME_TEST_TOKEN');
if ($serverToken === '') {
    throw new RuntimeException('Runtime test token is not configured.');
}
$cookieDir = sys_get_temp_dir() . '/sms2-app-session-security-' . bin2hex(random_bytes(6));
if (!mkdir($cookieDir, 0700) && !is_dir($cookieDir)) {
    throw new RuntimeException('Could not create isolated HTTP cookie directory.');
}
$serverLog = $cookieDir . '/server.log';
$serverCommand = [PHP_BINARY, '-d', 'sendmail_path=/bin/false', '-d', 'session.save_path=/tmp',
    '-S', '127.0.0.1:18082', '-t', '/var/www/html', '/workspace/tests/runtime/session-security-router.php'];
$descriptors = [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']];
$server = proc_open($serverCommand, $descriptors, $pipes, '/workspace');
if (!is_resource($server)) {
    throw new RuntimeException('Could not start isolated PHP HTTP server.');
}
fclose($pipes[0]);

$request = static function (string $path, string $method = 'GET', ?array $body = null,
    ?string $cookie = null, bool $authorized = false, bool $formEncoded = false) use ($serverToken): array {
    $handle = curl_init('http://127.0.0.1:18082' . $path);
    $headers = ['Accept: text/html,application/json'];
    if ($body !== null) {
        $headers[] = $formEncoded
            ? 'Content-Type: application/x-www-form-urlencoded'
            : 'Content-Type: application/json';
    }
    if ($authorized) {
        $headers[] = 'X-SMS2-Test-Token: ' . $serverToken;
    }
    curl_setopt_array($handle, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 15]);
    if ($body !== null) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, $formEncoded ? http_build_query($body) : json_encode($body, JSON_THROW_ON_ERROR));
    }
    if ($cookie !== null) {
        curl_setopt_array($handle, [CURLOPT_COOKIEFILE => $cookie, CURLOPT_COOKIEJAR => $cookie]);
    }
    $response = curl_exec($handle);
    if (!is_string($response)) {
        $error = curl_error($handle);
        curl_close($handle);
        throw new RuntimeException('Runtime HTTP request failed: ' . $error);
    }
    $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);
    return [$status, $response];
};
$newCookie = static function (string $name) use ($cookieDir): string {
    $path = $cookieDir . '/' . $name . '.cookies';
    file_put_contents($path, '');
    return $path;
};
$login = static function (string $username, string $password, string $cookie) use ($request): int {
    [$status] = $request('/__runtime/login', 'POST', ['username' => $username, 'password' => $password], $cookie);
    return $status;
};
$csrf = static function (string $cookie) use ($request, $serverToken): string {
    [$status, $body] = $request('/__runtime/csrf', 'GET', null, $cookie, true);
    $payload = json_decode($body, true);
    if ($status !== 200 || !is_array($payload) || !is_string($payload['csrf_token'] ?? null)) {
        throw new RuntimeException('Could not obtain a session-bound test CSRF token.');
    }
    return $payload['csrf_token'];
};
$pageToken = static function (string $html): string {
    if (!preg_match('/name=["\']csrf_token["\'][^>]*value=["\']([a-f0-9]{64})["\']/i', $html, $m)) {
        throw new RuntimeException('Actual security page did not render a CSRF field.');
    }
    return $m[1];
};
$localOtp = static function (string $html): string {
    if (!preg_match('/Local OTP \(email not delivered\):\s*<\/strong>\s*<code[^>]*>(\d{6})<\/code>/i', $html, $m)) {
        throw new RuntimeException('Application did not render the configured CI-only local OTP fallback.');
    }
    return $m[1];
};
$epoch = static function (int $userId) use ($pdo): int {
    $key = smsUserKickEpochKey($userId);
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key=?');
    $stmt->execute([$key]);
    return (int) ($stmt->fetchColumn() ?: 0);
};
$passwordHash = static function (int $userId) use ($pdo): string {
    $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id=?');
    $stmt->execute([$userId]);
    return (string) $stmt->fetchColumn();
};

try {
    $deadline = microtime(true) + 10;
    do {
        try {
            $request('/__runtime/protected');
            break;
        } catch (Throwable) {
            usleep(100_000);
        }
    } while (microtime(true) < $deadline);

    // Staff's real OTP password-change page and POST handlers.
    $staffCurrent = $newCookie('staff-otp-current');
    $staffSecondary = $newCookie('staff-otp-secondary');
    applicationRuntimeCheck($login('runtime-otp-staff', $staffPassword, $staffCurrent) === 200, 'Staff can establish the OTP-change HTTP session.');
    applicationRuntimeCheck($login('runtime-otp-staff', $staffPassword, $staffSecondary) === 200, 'A second staff session exists before OTP change.');
    [$status] = $request('/__runtime/protected', 'GET', null, $staffCurrent);
    applicationRuntimeCheck($status === 200, 'Staff session is valid before OTP password change.');
    $staffCsrf = $csrf($staffCurrent);
    $staffChangedPassword = $newPassword();
    [$status] = $request('/account/module-security.php?module=payment&tab=account', 'POST', [
        'csrf_token' => $staffCsrf, 'action' => 'send_otp', 'current_password' => $staffPassword,
        'password' => $staffChangedPassword, 'password_confirm' => $staffChangedPassword,
    ], $staffCurrent, false, true);
    applicationRuntimeCheck($status === 302, 'Actual staff OTP-send handler accepts a valid password-change request.');
    [$status, $otpPage] = $request('/account/module-security.php?module=payment&tab=account&step=otp', 'GET', null, $staffCurrent);
    applicationRuntimeCheck($status === 200, 'Actual staff OTP page renders in the authenticated session.');
    $staffOtp = $localOtp($otpPage);
    $staffConfirmCsrf = $pageToken($otpPage);
    $beforeStaffHash = $passwordHash($staffId);
    $beforeStaffEpoch = $epoch($staffId);
    [$status] = $request('/account/module-security.php?module=payment&tab=account&step=otp', 'POST', [
        'csrf_token' => $staffConfirmCsrf, 'action' => 'confirm_otp',
        'otp_code' => $staffOtp === '000000' ? '000001' : '000000',
    ], $staffCurrent, false, true);
    applicationRuntimeCheck($status === 302 && $passwordHash($staffId) === $beforeStaffHash, 'Invalid staff OTP does not change the password.');
    [$status] = $request('/account/module-security.php?module=payment&tab=account&step=otp', 'POST', [
        'csrf_token' => $staffConfirmCsrf, 'action' => 'confirm_otp', 'otp_code' => $staffOtp,
    ], $staffCurrent, false, true);
    applicationRuntimeCheck($status === 302 && password_verify($staffChangedPassword, $passwordHash($staffId)), 'Actual staff OTP confirmation changes the password.');
    applicationRuntimeCheck($epoch($staffId) > $beforeStaffEpoch, 'Staff OTP change advances persisted session generation.');
    [$status] = $request('/__runtime/protected', 'GET', null, $staffCurrent);
    applicationRuntimeCheck($status === 302, 'Staff OTP workflow logs out its current session.');
    [$status] = $request('/__runtime/protected', 'GET', null, $staffSecondary);
    applicationRuntimeCheck($status === 302, 'Staff OTP workflow revokes a separate pre-existing session.');
    applicationRuntimeCheck($login('runtime-otp-staff', $staffChangedPassword, $newCookie('staff-otp-new')) === 200, 'Staff can freshly authenticate with the OTP-changed password.');

    // Super Admin's distinct profile/security OTP page.
    $adminCurrent = $newCookie('admin-otp-current');
    $adminSecondary = $newCookie('admin-otp-secondary');
    applicationRuntimeCheck($login('runtime-otp-admin', $adminPassword, $adminCurrent) === 200, 'Super Admin can establish the profile security session.');
    applicationRuntimeCheck($login('runtime-otp-admin', $adminPassword, $adminSecondary) === 200, 'A second Super Admin session exists before OTP change.');
    [$status] = $request('/account/profile.php?tab=security', 'GET', null, $adminCurrent);
    applicationRuntimeCheck($status === 200, 'Actual Super Admin profile security page renders.');
    $adminChangedPassword = $newPassword();
    [$status] = $request('/account/profile.php?tab=security', 'POST', [
        'csrf_token' => $csrf($adminCurrent),
        'action' => 'send_otp', 'current_password' => $adminPassword,
        'password' => $adminChangedPassword, 'password_confirm' => $adminChangedPassword,
    ], $adminCurrent, false, true);
    applicationRuntimeCheck($status === 302, 'Actual Super Admin OTP-send handler accepts a valid request.');
    [$status, $adminOtpPage] = $request('/account/profile.php?tab=security&step=otp', 'GET', null, $adminCurrent);
    applicationRuntimeCheck($status === 200, 'Actual Super Admin OTP confirmation page renders.');
    $adminOtp = $localOtp($adminOtpPage);
    $adminConfirmCsrf = $pageToken($adminOtpPage);
    $beforeAdminHash = $passwordHash($adminId);
    $beforeAdminEpoch = $epoch($adminId);
    [$status] = $request('/account/profile.php?tab=security&step=otp', 'POST', [
        'csrf_token' => $adminConfirmCsrf, 'action' => 'confirm_otp',
        'otp_code' => $adminOtp === '000000' ? '000001' : '000000',
    ], $adminCurrent, false, true);
    applicationRuntimeCheck($status === 302 && $passwordHash($adminId) === $beforeAdminHash, 'Invalid Super Admin OTP does not change the password.');
    [$status] = $request('/account/profile.php?tab=security&step=otp', 'POST', [
        'csrf_token' => $adminConfirmCsrf, 'action' => 'confirm_otp', 'otp_code' => $adminOtp,
    ], $adminCurrent, false, true);
    applicationRuntimeCheck($status === 302 && password_verify($adminChangedPassword, $passwordHash($adminId)), 'Actual Super Admin OTP confirmation changes the password.');
    applicationRuntimeCheck($epoch($adminId) > $beforeAdminEpoch, 'Super Admin OTP change advances persisted session generation.');
    [$status] = $request('/__runtime/protected', 'GET', null, $adminCurrent);
    applicationRuntimeCheck($status === 302, 'Super Admin OTP workflow logs out its current session.');
    [$status] = $request('/__runtime/protected', 'GET', null, $adminSecondary);
    applicationRuntimeCheck($status === 302, 'Super Admin OTP workflow revokes a separate pre-existing session.');
    applicationRuntimeCheck($login('runtime-otp-admin', $adminChangedPassword, $newCookie('admin-otp-new')) === 200, 'Super Admin can freshly authenticate with the OTP-changed password.');

    // Real staff request and Super Admin approval pages, not the helper endpoint.
    $staffRequestSession = $newCookie('staff-approved-reset');
    $staffRequestOldSession = $newCookie('staff-approved-reset-secondary');
    applicationRuntimeCheck($login('runtime-otp-staff', $staffChangedPassword, $staffRequestSession) === 200, 'Staff session is established before approved reset.');
    applicationRuntimeCheck($login('runtime-otp-staff', $staffChangedPassword, $staffRequestOldSession) === 200, 'Separate staff session is established before approved reset.');
    $requestedPassword = $newPassword();
    [$status] = $request('/account/module-security.php?module=payment&tab=account', 'POST', [
        'csrf_token' => $csrf($staffRequestSession), 'action' => 'request_admin_reset',
        'reason' => 'Disposable runtime regression request', 'requested_password' => $requestedPassword,
        'requested_password_confirm' => $requestedPassword,
    ], $staffRequestSession, false, true);
    applicationRuntimeCheck($status === 302, 'Actual staff password-reset request handler accepts the test request.');
    $pending = $pdo->prepare("SELECT id FROM password_reset_requests WHERE user_id=? AND status='pending' ORDER BY id DESC LIMIT 1");
    $pending->execute([$staffId]);
    $requestId = (int) $pending->fetchColumn();
    applicationRuntimeCheck($requestId > 0, 'Password-reset request is persisted.');
    $storedRequestHash = $pdo->prepare('SELECT requested_password_hash FROM password_reset_requests WHERE id=?');
    $storedRequestHash->execute([$requestId]);
    $requestHash = (string) $storedRequestHash->fetchColumn();
    applicationRuntimeCheck($requestHash !== $requestedPassword && password_verify($requestedPassword, $requestHash), 'Pending reset stores a password hash, not plaintext.');
    [$status] = $request('/modules/user-management/pages/module-security.php?focus=payment', 'POST', [
        'csrf_token' => $csrf($staffRequestSession), 'module_key' => 'payment',
        'action' => 'approve_request', 'confirm_approve' => '1', 'request_id' => (string) $requestId,
    ], $staffRequestSession, false, true);
    applicationRuntimeCheck($status === 302 && ($pdo->query('SELECT status FROM password_reset_requests WHERE id=' . $requestId)->fetchColumn() === 'pending'), 'Non-admin cannot approve a password-reset request.');
    $adminApprovalSession = $newCookie('admin-approved-reset');
    applicationRuntimeCheck($login('runtime-otp-admin', $adminChangedPassword, $adminApprovalSession) === 200, 'Super Admin session is established before approving the reset.');
    $beforeApprovalEpoch = $epoch($staffId);
    [$status] = $request('/modules/user-management/pages/module-security.php?focus=payment', 'POST', [
        'csrf_token' => $csrf($adminApprovalSession), 'module_key' => 'payment',
        'action' => 'approve_request', 'confirm_approve' => '1', 'request_id' => (string) $requestId,
    ], $adminApprovalSession, false, true);
    applicationRuntimeCheck($status === 303, 'Actual admin-approved password-reset endpoint completes the approval.');
    applicationRuntimeCheck($epoch($staffId) > $beforeApprovalEpoch, 'Approved reset advances persisted session generation.');
    $requestState = $pdo->prepare('SELECT status, requested_password_hash FROM password_reset_requests WHERE id=?');
    $requestState->execute([$requestId]);
    $requestRow = $requestState->fetch(PDO::FETCH_ASSOC);
    applicationRuntimeCheck(($requestRow['status'] ?? '') === 'approved' && ($requestRow['requested_password_hash'] ?? null) === null, 'Approval resolves the request and clears its stored password hash.');
    [$status] = $request('/__runtime/protected', 'GET', null, $staffRequestSession);
    applicationRuntimeCheck($status === 302, 'Approved reset rejects the request session.');
    [$status] = $request('/__runtime/protected', 'GET', null, $staffRequestOldSession);
    applicationRuntimeCheck($status === 302, 'Approved reset rejects a separate pre-existing staff session.');
    applicationRuntimeCheck($login('runtime-otp-staff', $requestedPassword, $newCookie('staff-approved-reset-new')) === 200, 'Staff can freshly authenticate with the approved password.');

    // Canonical Payment MIS Admin role/deactivation APIs.
    $misAdminCookie = $newCookie('mis-admin');
    applicationRuntimeCheck($login('runtime-mis-admin', $misAdminPassword, $misAdminCookie) === 200, 'Temporary MIS Admin can authenticate.');
    $misCsrf = $csrf($misAdminCookie);
    $targetSession = $newCookie('personnel-role-session');
    $targetSecondSession = $newCookie('personnel-role-session-secondary');
    applicationRuntimeCheck($login('runtime-personnel', $targetPassword, $targetSession) === 200, 'Managed Payment user establishes a session before role change.');
    applicationRuntimeCheck($login('runtime-personnel', $targetPassword, $targetSecondSession) === 200, 'Managed Payment user establishes a second session before role change.');
    [$status, $roleResponse] = $request('/modules/payment/api/mis_admin/payment-users.php', 'POST', [
        'action' => 'assign_role', 'csrf_token' => $misCsrf, 'user_id' => $targetId, 'role_key' => 'cashier',
    ], $misAdminCookie);
    $rolePayload = json_decode($roleResponse, true);
    applicationRuntimeCheck($status === 200 && is_array($rolePayload) && !empty($rolePayload['ok']), 'Actual Payment MIS Admin role-assignment API changes the target role.');
    applicationRuntimeCheck((string) $pdo->query('SELECT role_key FROM users WHERE id=' . $targetId)->fetchColumn() === 'cashier', 'Role change is persisted.');
    [$status] = $request('/__runtime/protected', 'GET', null, $targetSession);
    applicationRuntimeCheck($status === 302, 'Role change rejects the pre-existing session.');
    [$status] = $request('/__runtime/protected', 'GET', null, $targetSecondSession);
    applicationRuntimeCheck($status === 302, 'Role change rejects the second pre-existing session.');

    $deactivateSession = $newCookie('personnel-deactivate-session');
    applicationRuntimeCheck($login('runtime-personnel', $targetPassword, $deactivateSession) === 200, 'Updated-role account can authenticate before deactivation.');
    [$status, $deactivateResponse] = $request('/modules/payment/api/mis_admin/payment-users.php', 'POST', [
        'action' => 'deactivate', 'csrf_token' => $misCsrf, 'user_id' => $targetId,
    ], $misAdminCookie);
    $deactivatePayload = json_decode($deactivateResponse, true);
    applicationRuntimeCheck($status === 200 && is_array($deactivatePayload) && !empty($deactivatePayload['ok']), 'Actual Payment MIS Admin API deactivates the account.');
    applicationRuntimeCheck((string) $pdo->query('SELECT status FROM users WHERE id=' . $targetId)->fetchColumn() === 'inactive', 'Deactivation is persisted.');
    [$status] = $request('/__runtime/protected', 'GET', null, $deactivateSession);
    applicationRuntimeCheck($status === 302, 'Deactivation rejects the pre-existing account session.');
    applicationRuntimeCheck($login('runtime-personnel', $targetPassword, $newCookie('personnel-inactive-login')) === 401, 'Inactive account cannot establish a new session.');

    // Admin archive then hard-delete. Archive already invalidates sessions by contract.
    $deletePassword = $newPassword();
    $deleteTargetId = $createUser('runtime-delete-target-two', 'accounting_officer', $deletePassword);
    $archiveSession = $newCookie('delete-target-session-two');
    applicationRuntimeCheck($login('runtime-delete-target-two', $deletePassword, $archiveSession) === 200, 'Delete target session is valid before archival.');
    $adminPageCsrf = $csrf($adminApprovalSession);
    [$status, $archiveResponse] = $request('/modules/user-management/includes/save-user.php', 'POST', [
        'action' => 'set_status', 'user_id' => $deleteTargetId, 'status' => 'inactive', 'csrf_token' => $adminPageCsrf,
    ], $adminApprovalSession);
    $archivePayload = json_decode($archiveResponse, true);
    $archiveError = is_array($archivePayload) && is_string($archivePayload['error'] ?? null)
        ? $archivePayload['error']
        : '';
    $archiveApplicationCode = match ($archiveError) {
        'Forbidden' => 'AUTHORIZATION_DENIED',
        'Invalid CSRF token' => 'CSRF_REJECTED',
        'Database unavailable' => 'DATABASE_UNAVAILABLE',
        'Invalid user or status' => 'INVALID_USER_OR_STATUS',
        'You cannot archive your own account' => 'SELF_ARCHIVE_REJECTED',
        'User not found' => 'USER_NOT_FOUND',
        default => 'APPLICATION_ERROR',
    };
    $archiveResponseCode = 'UNCLASSIFIED_RESPONSE';
    if ($status === 403) {
        $archiveResponseCode = $archiveApplicationCode === 'CSRF_REJECTED'
            ? 'CSRF_REJECTED'
            : 'AUTHORIZATION_DENIED';
    } elseif ($status === 400) {
        $archiveResponseCode = $archiveApplicationCode;
    } elseif ($status >= 500) {
        $archiveResponseCode = 'SERVER_ERROR';
    } elseif (!is_array($archivePayload)) {
        $archiveResponseCode = 'NON_JSON_RESPONSE';
    } elseif (($archivePayload['ok'] ?? false) === true) {
        $archiveResponseCode = 'OK';
    }
    applicationRuntimeCheck($status === 200 && is_array($archivePayload) && !empty($archivePayload['ok']),
        "Actual User Management status endpoint archives the delete target (HTTP {$status}; code {$archiveResponseCode}).");
    [$status] = $request('/__runtime/protected', 'GET', null, $archiveSession);
    applicationRuntimeCheck($status === 302, 'Archive revokes the delete target session before deletion.');
    [$status, $deleteResponse] = $request('/modules/user-management/includes/save-user.php', 'POST', [
        'action' => 'delete', 'user_id' => $deleteTargetId, 'csrf_token' => $adminPageCsrf,
    ], $adminApprovalSession);
    $deletePayload = json_decode($deleteResponse, true);
    applicationRuntimeCheck($status === 200 && is_array($deletePayload) && !empty($deletePayload['ok']), 'Actual User Management endpoint deletes only the archived account.');
    applicationRuntimeCheck((int) $pdo->query('SELECT COUNT(*) FROM users WHERE id=' . $deleteTargetId)->fetchColumn() === 0, 'Deleted account is absent from persisted fixture state.');
    [$status] = $request('/__runtime/protected', 'GET', null, $archiveSession);
    applicationRuntimeCheck($status === 302, 'Archived/deleted target session remains rejected after deletion.');

    // One failed login locks the disposable account and revokes both existing sessions.
    $lockCurrent = $newCookie('lock-current');
    $lockSecondary = $newCookie('lock-secondary');
    applicationRuntimeCheck($login('runtime-lockout', $lockPassword, $lockCurrent) === 200, 'Lockout target session is valid before failed login.');
    applicationRuntimeCheck($login('runtime-lockout', $lockPassword, $lockSecondary) === 200, 'Second lockout target session is valid before failed login.');
    $beforeLockEpoch = $epoch($lockUserId);
    [$status] = $request('/__runtime/login', 'POST', [
        'username' => 'runtime-lockout', 'password' => 'DefinitelyWrong!' . bin2hex(random_bytes(8)),
    ], $newCookie('lock-failed-attempt'));
    applicationRuntimeCheck($status === 401, 'Incorrect credential is rejected by the real login helper.');
    applicationRuntimeCheck((string) $pdo->query('SELECT status FROM users WHERE id=' . $lockUserId)->fetchColumn() === 'locked', 'Failed-login threshold locks the disposable account.');
    applicationRuntimeCheck($epoch($lockUserId) > $beforeLockEpoch, 'Lockout advances persisted session generation.');
    [$status] = $request('/__runtime/protected', 'GET', null, $lockCurrent);
    applicationRuntimeCheck($status === 302, 'Lockout rejects the first pre-existing session.');
    [$status] = $request('/__runtime/protected', 'GET', null, $lockSecondary);
    applicationRuntimeCheck($status === 302, 'Lockout rejects the second pre-existing session.');

} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (glob($cookieDir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($cookieDir);
}

$runtimeSuiteCompleted = true;
echo "PASS: {$checks} actual application HTTP/password/session assertions against disposable MariaDB.\n";
