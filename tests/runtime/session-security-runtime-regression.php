<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || getenv('SMS2_RUNTIME_TEST_MODE') !== '1') {
    fwrite(STDERR, "This test is restricted to the isolated CI runtime container.\n");
    exit(1);
}
if ((string) getenv('SMS2_DB_DATABASE') !== 'sms2_runtime_test'
    || (string) getenv('SMS2_DB_HOST') !== 'runtime-db') {
    fwrite(STDERR, "Refusing to run outside the disposable runtime database.\n");
    exit(1);
}

// config.php's legacy exception handler exits with status 0. Emit a failure
// marker on early exit; the workflow rejects any run missing the PASS marker.
$runtimeSuiteCompleted = false;
register_shutdown_function(static function () use (&$runtimeSuiteCompleted): void {
    if (!$runtimeSuiteCompleted) {
        fwrite(STDERR, "FAIL: runtime session security suite did not reach its completion marker.\n");
    }
});

require_once '/var/www/html/config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/module-controls.php';
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, "FAIL: runtime session security suite aborted before its completion marker.\n");
    exit(1);
});

$checks = 0;
function runtimeCheck(bool $condition, string $label): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
}

$pdo = getDatabaseConnection();
$schema = file_get_contents(__DIR__ . '/session-security-schema.sql');
if (!is_string($schema)) {
    throw new RuntimeException('Runtime schema fixture is unavailable.');
}
foreach (preg_split('/;\s*(?:\r?\n|$)/', $schema, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $statement) {
    $statement = trim(preg_replace('/^\s*--[^\r\n]*(?:\r?\n|$)/m', '', $statement) ?? $statement);
    if ($statement !== '') {
        $pdo->exec($statement);
    }
}

$pdo->exec("INSERT INTO roles (role_key, label) VALUES ('admin', 'Test Super Admin'), ('accounting_officer', 'Test Staff')");
$testPassword = static fn(): string => 'Temp!' . bin2hex(random_bytes(8)) . '9';
$oldPassword = $testPassword();
$adminPassword = $testPassword();
$adminResetPassword = $testPassword();
$tokenResetPassword = $testPassword();
$failedResetPassword = $testPassword();
$pdo->prepare('INSERT INTO users (username,email,password_hash,full_name,role_key,status) VALUES (?,?,?,?,?,?)')
    ->execute(['runtime-staff', 'runtime-staff@example.invalid', password_hash($oldPassword, PASSWORD_DEFAULT), 'Runtime Staff', 'accounting_officer', 'active']);
$staffId = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO users (username,email,password_hash,full_name,role_key,status) VALUES (?,?,?,?,?,?)')
    ->execute(['runtime-admin', 'runtime-admin@example.invalid', password_hash($adminPassword, PASSWORD_DEFAULT), 'Runtime Admin', 'admin', 'active']);
$adminId = (int) $pdo->lastInsertId();
$readPersistedEpoch = static function () use ($pdo, $staffId): int {
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
    $stmt->execute([smsUserKickEpochKey($staffId)]);
    return (int) ($stmt->fetchColumn() ?: 0);
};

$serverToken = (string) getenv('SMS2_RUNTIME_TEST_TOKEN');
if ($serverToken === '') {
    throw new RuntimeException('Runtime test token is not configured.');
}
$cookieDir = sys_get_temp_dir() . '/sms2-session-security-' . bin2hex(random_bytes(6));
if (!mkdir($cookieDir, 0700) && !is_dir($cookieDir)) {
    throw new RuntimeException('Could not create isolated HTTP cookie directory.');
}
$serverLog = $cookieDir . '/server.log';
$serverCommand = [
    PHP_BINARY,
    '-d', 'sendmail_path=/bin/false',
    '-d', 'session.save_path=/tmp',
    '-S', '127.0.0.1:18081',
    '-t', '/var/www/html',
    '/workspace/tests/runtime/session-security-router.php',
];
$descriptors = [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a']];
$server = proc_open($serverCommand, $descriptors, $pipes, '/workspace');
if (!is_resource($server)) {
    throw new RuntimeException('Could not start isolated PHP HTTP server.');
}
fclose($pipes[0]);

$request = static function (string $path, string $method = 'GET', ?array $body = null, ?string $cookie = null, bool $authorized = false) use ($serverToken): array {
    $handle = curl_init('http://127.0.0.1:18081' . $path);
    $headers = ['Accept: application/json'];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if ($authorized) {
        $headers[] = 'X-SMS2-Test-Token: ' . $serverToken;
    }
    curl_setopt_array($handle, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 8,
    ]);
    if ($body !== null) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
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

$staffCookie = $cookieDir . '/staff.cookies';
$adminCookie = $cookieDir . '/admin.cookies';
file_put_contents($staffCookie, '');
file_put_contents($adminCookie, '');

try {
    $deadline = microtime(true) + 10;
    do {
        try {
            [$readyStatus] = $request('/__runtime/protected');
            break;
        } catch (Throwable $e) {
            usleep(100_000);
        }
    } while (microtime(true) < $deadline);

    [$status] = $request('/__runtime/login', 'POST', ['username' => 'runtime-staff', 'password' => $oldPassword], $staffCookie);
    runtimeCheck($status === 200, 'Test staff account can establish a real PHP HTTP session.');
    [$status] = $request('/__runtime/protected', 'GET', null, $staffCookie);
    runtimeCheck($status === 200, 'Authenticated staff HTTP session is valid before password reset.');

    [$status] = $request('/__runtime/login', 'POST', ['username' => 'runtime-admin', 'password' => $adminPassword], $adminCookie);
    runtimeCheck($status === 200, 'Temporary test administrator can authenticate.');
    $beforeAdminResetEpoch = $readPersistedEpoch();
    [$status] = $request('/__runtime/admin-password-reset', 'POST', ['user_id' => $staffId, 'password' => $adminResetPassword], $adminCookie, true);
    runtimeCheck($status === 200, 'Production password-reset helper succeeds against disposable MariaDB.');
    runtimeCheck($readPersistedEpoch() > $beforeAdminResetEpoch, 'Successful password reset advances persisted session generation.');
    [$status] = $request('/__runtime/protected', 'GET', null, $staffCookie);
    runtimeCheck($status === 302, 'Old authenticated staff session is rejected after password reset.');
    [$status] = $request('/__runtime/login', 'POST', ['username' => 'runtime-staff', 'password' => $oldPassword], $cookieDir . '/old-password.cookies');
    runtimeCheck($status === 401, 'Old password cannot establish a new session after reset.');
    [$status] = $request('/__runtime/login', 'POST', ['username' => 'runtime-staff', 'password' => $adminResetPassword], $cookieDir . '/new-password.cookies');
    runtimeCheck($status === 200, 'Eligible account can establish a fresh session with the reset password.');

    [$status, $body] = $request('/__runtime/create-reset-token', 'POST', ['user_id' => $staffId], $adminCookie, true);
    $tokenPayload = json_decode($body, true);
    runtimeCheck($status === 200 && is_array($tokenPayload) && !empty($tokenPayload['token']), 'Password-reset token can be created in the isolated database.');
    $resetCookie = $cookieDir . '/pre-token-reset.cookies';
    [$status] = $request('/__runtime/login', 'POST', ['username' => 'runtime-staff', 'password' => $adminResetPassword], $resetCookie);
    runtimeCheck($status === 200, 'Authenticated session exists before token reset.');
    $beforeTokenResetEpoch = $readPersistedEpoch();
    [$status] = $request('/__runtime/consume-reset-token', 'POST', ['token' => $tokenPayload['token'], 'password' => $tokenResetPassword], $resetCookie, true);
    runtimeCheck($status === 200, 'Production reset-token helper succeeds against disposable MariaDB.');
    runtimeCheck($readPersistedEpoch() > $beforeTokenResetEpoch, 'Successful token reset advances persisted session generation.');
    [$status] = $request('/__runtime/protected', 'GET', null, $resetCookie);
    runtimeCheck($status === 302, 'Old authenticated session is rejected after token reset.');
    [$status] = $request('/__runtime/login', 'POST', ['username' => 'runtime-staff', 'password' => $tokenResetPassword], $cookieDir . '/token-new.cookies');
    runtimeCheck($status === 200, 'Fresh login succeeds with token-reset password.');

    $before = $pdo->query('SELECT password_hash FROM users WHERE id = ' . $staffId)->fetchColumn();
    $epochKey = smsUserKickEpochKey($staffId);
    $beforeEpoch = $readPersistedEpoch();
    $quotedKey = $pdo->quote($epochKey);
    $pdo->exec("CREATE TRIGGER sms2_test_fail_epoch BEFORE INSERT ON system_settings FOR EACH ROW BEGIN IF NEW.setting_key = {$quotedKey} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'isolated session generation write failure'; END IF; END");
    try {
        [$status] = $request('/__runtime/admin-password-reset', 'POST', ['user_id' => $staffId, 'password' => $failedResetPassword], $adminCookie, true);
        runtimeCheck($status === 409, 'Actual MariaDB trigger aborts the session-generation write.');
        $after = $pdo->query('SELECT password_hash FROM users WHERE id = ' . $staffId)->fetchColumn();
        runtimeCheck(is_string($before) && is_string($after) && hash_equals($before, $after), 'Password change is rolled back when generation write fails.');
        runtimeCheck($readPersistedEpoch() === $beforeEpoch, 'Persisted generation remains unchanged after failed transaction.');
        [$status] = $request('/__runtime/protected', 'GET', null, $cookieDir . '/token-new.cookies');
        runtimeCheck($status === 200, 'Existing session remains valid when the security transaction rolls back.');
    } finally {
        $pdo->exec('DROP TRIGGER IF EXISTS sms2_test_fail_epoch');
    }

} finally {
    proc_terminate($server);
    proc_close($server);
    foreach (glob($cookieDir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($cookieDir);
}

$runtimeSuiteCompleted = true;
echo "PASS: {$checks} MariaDB-backed HTTP session security assertions.\n";
