<?php
declare(strict_types=1);

/**
 * Real HTTP/PHP-SAPI smoke test for synthetic staff session lifecycle.
 * Spawns ephemeral loopback PHP built-in server; creates NO real staff accounts.
 * The fixture mimics successful Core factors; it does not verify actual TOTP
 * or WebAuthn assertions and is not a complete browser/authentication E2E test.
 */
$router = __DIR__ . '/fixtures/payment-staff-http-router.php';
$root = dirname(__DIR__);
$checks = 0;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    ++$checks;
};
$socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($socket === false) {
    throw new RuntimeException('Cannot allocate local test port: ' . $errstr);
}
$endpoint = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int) substr($endpoint, strrpos($endpoint, ':') + 1);
$base = 'http://127.0.0.1:' . $port;
$token = bin2hex(random_bytes(24));
$sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'payment-http-' . bin2hex(random_bytes(8));
if (!mkdir($sessionDir, 0700)) {
    throw new RuntimeException('Cannot make disposable session directory');
}
$logFile = $sessionDir . DIRECTORY_SEPARATOR . 'server.log';
// Do not inherit database/provider credentials from the developer's shell.
$env = [];
foreach (['SystemRoot', 'WINDIR', 'SystemDrive', 'COMSPEC', 'TEMP', 'TMP'] as $key) {
    $value = getenv($key);
    if ($value !== false) $env[$key] = $value;
}
$env['APP_ENV'] = 'development';
$env['PAYMENT_DEV_ROUTING_ENABLED'] = '1';
$env['PAYMENT_DEV_AUTH_BRIDGE_ENABLED'] = '1';
$env['PAYMENT_STAFF_MFA_ENFORCEMENT'] = '1';
$env['PAYMENT_SYNTHETIC_IDENTITIES_ONLY'] = '1';
$env['PAYMENT_HTTP_FIXTURE_ENABLED'] = '1';
$env['PAYMENT_HTTP_FIXTURE_TOKEN'] = $token;
$env['PAYMENT_HTTP_FIXTURE_SESSION_DIR'] = str_replace('\\', '/', $sessionDir);
$command = [
    PHP_BINARY, '-n', '-d', 'extension_dir=' . dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext',
    '-d', 'extension=pdo_sqlite', '-d', 'allow_url_fopen=0',
    '-d', 'open_basedir="' . $root . PATH_SEPARATOR . $sessionDir . '"',
    '-d', 'disable_functions=fsockopen,pfsockopen,stream_socket_client,stream_socket_server,curl_exec,curl_multi_exec,exec,shell_exec,system,passthru,popen,proc_open',
    '-d', 'display_errors=0', '-d', 'log_errors=1',
    '-S', '127.0.0.1:' . $port, $router
];
$proc = proc_open($command, [
    0 => ['pipe', 'r'],
    1 => ['file', $logFile, 'a'],
    2 => ['file', $logFile, 'a'],
], $pipes, $root, $env);
if (!is_resource($proc)) {
    throw new RuntimeException('Failed to launch isolated PHP HTTP fixture');
}
fclose($pipes[0]);

/** @return array{status:int,body:array,headers:list<string>} */
$request = static function (
    string $method, string $path, array $body, string &$cookie, bool $withToken = true
) use ($base, $token): array {
    $headers = "Content-Type: application/json\r\nConnection: close\r\n";
    if ($withToken) {
        $headers .= 'X-Payment-Fixture-Token: ' . $token . "\r\n";
    }
    if ($cookie !== '') {
        $headers .= 'Cookie: SMS2SESSID=' . $cookie . "\r\n";
    }
    $options = ['method' => $method, 'header' => $headers,
        'ignore_errors' => true, 'timeout' => 3, 'follow_location' => 0];
    if ($method === 'POST') {
        $options['content'] = json_encode($body, JSON_THROW_ON_ERROR);
    }
    $context = stream_context_create(['http' => $options]);
    $raw = @file_get_contents($base . $path, false, $context);
    if ($raw === false) {
        throw new RuntimeException('HTTP request failed: ' . $method . ' ' . $path);
    }
    $responseHeaders = $http_response_header ?? [];
    if (!preg_match('/HTTP\/\S+\s+(\d{3})/', (string) ($responseHeaders[0] ?? ''), $match)) {
        throw new RuntimeException('Missing HTTP status on ' . $path);
    }
    foreach ($responseHeaders as $line) {
        if (preg_match('/^Set-Cookie:\s*SMS2SESSID=([^;\s]*)/i', $line, $cookieMatch)) {
            $cookie = $cookieMatch[1];
        }
    }
    // The real guard intentionally responds with plain-text 403. Keep only
    // status and parsed synthetic JSON; never retain protected response text.
    $payload = json_decode($raw, true, 8);
    return ['status' => (int) $match[1],
        'body' => is_array($payload) ? $payload : [], 'headers' => $responseHeaders];
};

try {
    $ready = false;
    for ($try = 0; $try < 40; ++$try) {
        try {
            $healthCookie = '';
            $health = $request('GET', '/health', [], $healthCookie);
            if ($health['status'] === 200) {
                $ready = true;
                break;
            }
        } catch (Throwable) {
            usleep(100000);
        }
    }
    $check($ready, 'PHP HTTP fixture started on loopback');
    $unknown = '';
    $r = $request('GET', '/portal', [], $unknown, false);
    $check($r['status'] === 403 && $r['body']['error'] === 'FIXTURE_TOKEN_REQUIRED',
        'Test-only endpoint denies callers without runner secret');
    $r = $request('GET', '/portal', [], $unknown);
    $check($r['status'] === 403 && !$r['body']['allowed'],
        'Anonymous session cannot enter Payment');
    $paths = [
        'mis_admin' => '/modules/payment/pages/mis_admin/overview.php',
        'accounting_admin' => '/modules/payment/pages/accounting_admin/dashboard.php',
        'accounting_officer' => '/modules/payment/pages/accounting/dashboard.php',
        'cashier' => '/modules/payment/pages/cashier/dashboard.php',
    ];
    foreach ($paths as $role => $path) {
        foreach (['totp', 'passkey'] as $factor) {
            $cookie = '';
            $a = $request('POST', '/simulate/password', ['role' => $role], $cookie);
            $check($a['status'] === 202 && !empty($a['body']['needs_2fa']),
                "{$role}/{$factor}: pending Core challenge");
            $firstCookie = $cookie;
            $portalCookie = $cookie;
            $b = $request('GET', '/portal', [], $portalCookie);
            $check($b['status'] === 403 && !$b['body']['allowed'],
                "{$role}/{$factor}: password-only session denied");
            $directBefore = $request('GET', '/direct/page', [], $portalCookie);
            $check($directBefore['status'] === 403, "{$role}/{$factor}: direct staff page denied before MFA");
            $beforeFactorCookie = $cookie;
            $c = $request('POST', '/simulate/verified-factor', ['factor' => $factor], $cookie);
            $check($c['status'] === 200 && $c['body']['portal_path'] === $path,
                "{$role}/{$factor}: handoff response " . json_encode([
                    'status' => $c['status'], 'body' => $c['body'],
                    'password_status' => $a['status'], 'portal_status' => $b['status'],
                    'password_cookie_issued' => $firstCookie !== '',
                    'cookie_survived_portal' => $firstCookie === $portalCookie,
                    'portal_reason' => $b['body']['reason'] ?? null,
                ]));
            $check($cookie !== '' && $firstCookie !== $cookie,
                "{$role}/{$factor}: PHP session ID rotated");
            $oldCookie = $firstCookie;
            $old = $request('GET', '/portal', [], $oldCookie);
            $check($old['status'] === 403, "{$role}/{$factor}: previous session ID invalidated");
            $d = $request('GET', '/portal', [], $cookie);
            $check($d['status'] === 200 && $d['body']['portal_path'] === $path,
                "{$role}/{$factor}: authenticated PHP cookie grants only intended portal");
            $directPage = $request('GET', '/direct/page', [], $cookie);
            $check($directPage['status'] === 200 && ($directPage['body']['guard'] ?? '') === 'passed',
                "{$role}/{$factor}: real development route guard accepts staff page");
            $directApi = $request('GET', '/direct/api', [], $cookie);
            $check($directApi['status'] === 200 && ($directApi['body']['guard'] ?? '') === 'passed',
                "{$role}/{$factor}: real development route guard accepts API entry");
            $e = $request('POST', '/logout', [], $cookie);
            $check($e['status'] === 200, "{$role}/{$factor}: logout accepted");
            $f = $request('GET', '/portal', [], $cookie);
            $check($f['status'] === 403, "{$role}/{$factor}: logout invalidates cookie");
            $check($request('GET','/direct/api',[],$cookie)['status'] === 403,
                "{$role}/{$factor}: direct API denied after logout");
        }
    }
    $cookie = '';
    $r = $request('POST', '/simulate/password', ['role' => 'student'], $cookie);
    $check($r['status'] === 422, 'Student role cannot create a Payment staff challenge');

    foreach ([
        ['/simulate/revoke', 'SESSION_REVOKED_OR_UNVERIFIED'],
        ['/simulate/deny-permission', 'PERMISSION_DENIED'],
        ['/simulate/pending-mfa', 'MFA_ASSURANCE_REQUIRED'],
        ['/simulate/expire', 'SESSION_IDLE_EXPIRED'],
    ] as [$mutation, $expected]) {
        $cookie = '';
        $request('POST', '/simulate/password', ['role' => 'cashier'], $cookie);
        $request('POST', '/simulate/verified-factor', ['factor' => 'totp'], $cookie);
        $request('POST', $mutation, [], $cookie);
        $r = $request('GET', '/portal', [], $cookie);
        $check($r['status'] === 403 && $r['body']['reason'] === $expected,
            'Live PHP session mutation denied: ' . $expected);
        if ($mutation !== '/simulate/deny-permission') {
            $check($request('GET','/direct/api',[],$cookie)['status']===403,
                'Real route guard denies mutated Core/session state');
        }
    }

    foreach (['/simulate/role-change','/simulate/inactive','/simulate/core-outage'] as $mutation) {
        $cookie='';
        $request('POST','/simulate/password',['role'=>'mis_admin'],$cookie);
        $request('POST','/simulate/verified-factor',['factor'=>'totp'],$cookie);
        $request('POST',$mutation,[],$cookie);
        $check($request('GET','/direct/page',[],$cookie)['status']===403,
            'Real route guard rejects stale or unavailable Core actor');
    }

    $cookie = '';
    $request('POST', '/simulate/password', ['role' => 'mis_admin'], $cookie);
    $r = $request('POST', '/simulate/verified-factor', ['factor' => 'password'], $cookie);
    $check($r['status'] === 403 && $r['body']['reason'] === 'MFA_ASSURANCE_REQUIRED',
        'Password cannot claim MFA assurance');
} finally {
    proc_terminate($proc);
    proc_close($proc);
    foreach (glob($sessionDir . DIRECTORY_SEPARATOR . '*') ?: [] as $entry) {
        if (is_file($entry)) {
            @unlink($entry);
        }
    }
    @rmdir($sessionDir);
}
$probe = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 0.2);
if (is_resource($probe)) fclose($probe);
$check($probe === false, 'Test-owned HTTP listener closed');
$check(!is_dir($sessionDir), 'Test-owned sessions and logs removed');
echo "Payment staff PHP HTTP session regression: {$checks} assertions passed.\n";
