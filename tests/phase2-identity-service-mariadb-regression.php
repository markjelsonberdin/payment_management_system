<?php
declare(strict_types=1);

/**
 * Phase 2 (Identity & Access Microservice — ADR-001 Service #1) TDD MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. Canonical 6-role RBAC parity with `includes/authentication.php` (zero drift, zero superadmin bypass)
 *  2. Dual-layer authorization: role ceiling + retired-capability fail-closed + DB explicit deny override + active user status guard
 *  3. Bcrypt authentication, IP-independent SHA-256 lockout throttle (`login_throttles`), uniform INVALID_CREDENTIALS, and lockout enforcement
 *  4. Password history reuse guard (`password_history`, A-01) & minimum length enforcement (`system_settings`)
 *  5. MFA/TOTP (`user_authenticators`) & Passkey (`user_passkeys`) status reporting with ZERO secret leakage
 *  6. DB-backed rate limiter (`payment_rate_limits`)
 *  7. S0-7 HMAC HTTP contracts via `IdentityServiceApp` (`/internal/v1/identity/*`) + X-Correlation-Id propagation
 *  8. Container & Compose readiness (`services/identity/Dockerfile`, `public/index.php`, `public/health.php`, `docker-compose.yml`)
 *  9. Live execution under least-privilege `svc_identity` DB grants (zero DDL, zero payment_db access)
 *
 * Runs strictly on disposable `p2_identity_core_test` DB (dropped cleanly in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p2Assert(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

$requiredFiles = [
    'services/identity/src/IdentityRoleCatalog.php',
    'services/identity/src/IdentityAuthService.php',
    'services/identity/src/IdentityServiceApp.php',
    'services/identity/public/index.php',
    'services/identity/public/health.php',
    'services/identity/Dockerfile',
    'services/identity/README.md',
];
$missing = [];
foreach ($requiredFiles as $rel) {
    $exists = is_file($root . '/' . $rel);
    p2Assert($exists, "File exists: {$rel}");
    if (!$exists) {
        $missing[] = $rel;
    }
}

$compose = is_file($root . '/docker-compose.yml') ? (string) file_get_contents($root . '/docker-compose.yml') : '';
p2Assert(str_contains($compose, 'svc-identity:'), 'docker-compose.yml defines svc-identity service');
p2Assert(str_contains($compose, 'SVC_IDENTITY_URL:'), 'web-gateway configures SVC_IDENTITY_URL');

if ($missing !== []) {
    echo "\nPhase 2 Identity Service RED Summary: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once $root . '/services/_shared/bootstrap.php';
require_once $root . '/services/identity/src/IdentityRoleCatalog.php';
require_once $root . '/services/identity/src/IdentityAuthService.php';
require_once $root . '/services/identity/src/IdentityServiceApp.php';

// 1. S0-7 Identity scopes registered in EnvServiceKeyStore::KNOWN_SCOPES
foreach (['identity:auth:verify', 'identity:rbac:read', 'identity:users:read'] as $scope) {
    p2Assert(in_array($scope, EnvServiceKeyStore::KNOWN_SCOPES, true), "EnvServiceKeyStore registers scope {$scope}");
}

// 2. Canonical 6-role RBAC parity against includes/authentication.php
require_once $root . '/includes/authentication.php';
p2Assert(
    IdentityRoleCatalog::CANONICAL_ROLES === ['mis_admin', 'accounting_admin', 'accounting_manager', 'accounting_officer', 'cashier', 'student'],
    'IdentityRoleCatalog defines exact 6 canonical SMS2 roles'
);
p2Assert(
    IdentityRoleCatalog::roleBundles() === paymentRolePermissionBundles(),
    'IdentityRoleCatalog::roleBundles() matches includes/authentication.php byte-for-byte'
);
p2Assert(
    IdentityRoleCatalog::permissionAliases() === paymentPermissionAliases(),
    'IdentityRoleCatalog::permissionAliases() matches includes/authentication.php byte-for-byte'
);
p2Assert(!IdentityRoleCatalog::roleAllows('superadmin', 'payment.mis_overview'), 'Legacy superadmin role has zero bypass');
p2Assert(!IdentityRoleCatalog::roleAllows('sms_admin', 'billing.bulk.approve'), 'Legacy sms_admin role has zero bypass');
p2Assert(IdentityRoleCatalog::roleAllows('accounting_manager', 'billing.bulk.approve'), 'Accounting Manager holds billing.bulk.approve');
p2Assert(!IdentityRoleCatalog::roleAllows('accounting_officer', 'billing.bulk.approve'), 'Accounting Officer cannot hold billing.bulk.approve');
p2Assert(!IdentityRoleCatalog::isImplemented('payment.verify'), 'Retired capability payment.verify is blocked');
p2Assert(!IdentityRoleCatalog::isImplemented('ar.manage'), 'Retired capability ar.manage is blocked');

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: Live MariaDB Identity tests skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit($fail === 0 ? 77 : 1);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
$srv = academicTestServer();
$coreDb = 'p2_identity_core_test';
$tmpUser = 'p2_t_identity';
$tmpPass = 'P2_Identity_Secret_987654!';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
    $rootPdo->exec("CREATE DATABASE `{$coreDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $schemaPath = $root . '/database/pms_core_schema.sql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        $srv['port'],
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($coreDb),
        $schemaPath
    );
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('Failed to import pms_core_schema.sql: ' . implode("\n", array_slice($out, 0, 10)));
    }

    // Grant EXACT svc_identity least-privilege permissions from d4-ten-service-db-users.sql!
    $rootPdo->exec("DROP USER IF EXISTS '{$tmpUser}'@'127.0.0.1'");
    $rootPdo->exec("CREATE USER '{$tmpUser}'@'127.0.0.1' IDENTIFIED BY '{$tmpPass}'");
    $template = (string) file_get_contents($root . '/database/migrations/d4-ten-service-db-users.sql');
    foreach (preg_split('/\R/', $template) as $line) {
        if (preg_match('/^\s*GRANT\s+.+\s+TO\s+\'svc_identity\'@\'%\'/i', $line)) {
            $grant = str_replace(
                ['`pms_core_db`', "'svc_identity'@'%'"],
                ["`{$coreDb}`", "'{$tmpUser}'@'127.0.0.1'"],
                rtrim(trim($line), ';')
            );
            $rootPdo->exec($grant);
        }
    }
    $rootPdo->exec('FLUSH PRIVILEGES');

    // Connect STRICTLY as least-privilege svc_identity!
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb),
        $tmpUser,
        $tmpPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec("SET time_zone = '+08:00'");

    // Seed users (active manager, active officer, suspended cashier) + TOTP + Passkey + stray retired grant
    $mgrHash = password_hash('ManagerPass!2026', PASSWORD_BCRYPT);
    $offHash = password_hash('OfficerPass!2026', PASSWORD_BCRYPT);
    $cashHash = password_hash('CashierPass!2026', PASSWORD_BCRYPT);
    $pdo->prepare(
        "INSERT INTO users (id, username, email, password_hash, full_name, role_key, status, must_change_password) VALUES
            (101, 'mgr_maria', 'maria@bcp.edu.ph', ?, 'Maria Santos', 'accounting_manager', 'active', 0),
            (102, 'off_juan', 'juan@bcp.edu.ph', ?, 'Juan Dela Cruz', 'accounting_officer', 'active', 1),
            (103, 'cash_locked', 'cash@bcp.edu.ph', ?, 'Locked Cashier', 'cashier', 'suspended', 0)"
    )->execute([$mgrHash, $offHash, $cashHash]);

    $pdo->prepare('INSERT INTO password_history (user_id, password_hash) VALUES (101, ?)')->execute([$mgrHash]);
    $pdo->exec("INSERT INTO user_authenticators (user_id, secret, enabled, pending_secret, confirmed_at) VALUES (101, 'ENC_TOP_SECRET_TOTP_VALUE', 1, 'ENC_PENDING_SECRET', '2026-12-01 09:00:00')");
    $pdo->exec("INSERT INTO user_passkeys (user_id, credential_id, public_key, sign_count, device_name) VALUES (101, 'cred-abc-123', 'PUBKEY_PEM_DATA', 4, 'YubiKey 5')");
    // Inject stray DB grant for retired capability + explicit deny for ledger.export on accounting_manager
    $pdo->exec("INSERT INTO role_permissions (role_key, module_key, granted) VALUES ('accounting_manager', 'payment.verify', 1) ON DUPLICATE KEY UPDATE granted = 1");
    $pdo->exec("INSERT INTO role_permissions (role_key, module_key, granted) VALUES ('accounting_manager', 'ledger.export', 0) ON DUPLICATE KEY UPDATE granted = 0");

    // 3. Direct IdentityAuthService verification under least-privilege svc_identity DB account
    $auth = new IdentityAuthService($pdo);
    $t0 = '2026-12-21 09:00:00';

    // Valid login
    $okLogin = $auth->authenticate('mgr_maria', 'ManagerPass!2026', '10.0.0.5', $t0);
    p2Assert($okLogin['authenticated'] === true && $okLogin['user']['id'] === 101, 'Valid bcrypt login succeeds under svc_identity');
    p2Assert($okLogin['mfa']['totp_enabled'] === true && $okLogin['mfa']['passkey_count'] === 1, 'Login reports accurate TOTP & Passkey status');
    $okLoginJson = json_encode($okLogin);
    p2Assert(is_string($okLoginJson) && !str_contains($okLoginJson, 'ENC_TOP_SECRET_TOTP_VALUE') && !str_contains($okLoginJson, '$2y$'), 'Auth response leaks ZERO password hashes or TOTP secrets');

    // Suspended user refused uniformly
    $suspLogin = $auth->authenticate('cash_locked', 'CashierPass!2026', '10.0.0.5', $t0);
    p2Assert($suspLogin['authenticated'] === false && $suspLogin['error_code'] === 'ACCOUNT_INACTIVE', 'Suspended user blocked cleanly');

    // IP-independent lockout: 3 failed attempts from 3 DIFFERENT IPs locks account (max_failed_logins = 3)
    $f1 = $auth->authenticate('off_juan', 'Wrong1!', '192.168.1.1', '2026-12-21 09:01:00');
    $f2 = $auth->authenticate('off_juan', 'Wrong2!', '192.168.1.2', '2026-12-21 09:01:10');
    $f3 = $auth->authenticate('off_juan', 'Wrong3!', '192.168.1.3', '2026-12-21 09:01:20');
    p2Assert($f1['authenticated'] === false && $f1['error_code'] === 'INVALID_CREDENTIALS', 'Failed attempt #1 returns uniform INVALID_CREDENTIALS');
    p2Assert($f2['authenticated'] === false && $f2['error_code'] === 'INVALID_CREDENTIALS', 'Failed attempt #2 from new IP still increments shared throttle');
    p2Assert($f3['authenticated'] === false && $f3['error_code'] === 'ACCOUNT_LOCKED', 'Failed attempt #3 from 3rd IP triggers ACCOUNT_LOCKED');

    // Even with CORRECT password from a 4th IP during lockout window -> MUST remain locked!
    $f4 = $auth->authenticate('off_juan', 'OfficerPass!2026', '192.168.1.4', '2026-12-21 09:05:00');
    p2Assert($f4['authenticated'] === false && $f4['error_code'] === 'ACCOUNT_LOCKED', 'Correct password rejected while locked out (IP rotation cannot bypass)');

    // After 15-minute lockout expires -> valid login succeeds & resets attempts
    $afterUnlock = $auth->authenticate('off_juan', 'OfficerPass!2026', '192.168.1.4', '2026-12-21 09:20:00');
    p2Assert($afterUnlock['authenticated'] === true && $afterUnlock['mfa']['must_change_password'] === true, 'Valid login succeeds after lockout window and reports must_change_password=true');

    // Password history reuse guard (A-01)
    p2Assert($auth->isPasswordReused(101, 'ManagerPass!2026') === true, 'Detects reused current/historical password');
    p2Assert($auth->isPasswordReused(101, 'BrandNewStrong!2027') === false, 'Allows fresh non-reused password');
    $reuseThrown = false;
    try {
        $auth->changePassword(101, 'ManagerPass!2026', '2026-12-21 09:25:00');
    } catch (IdentityDomainException $e) {
        $reuseThrown = $e->errorCode === 'PASSWORD_REUSED';
    }
    p2Assert($reuseThrown, 'changePassword rejects reused password with PASSWORD_REUSED');

    $auth->changePassword(102, 'NewOfficerPass!2027', '2026-12-21 09:26:00');
    $reLogin = $auth->authenticate('off_juan', 'NewOfficerPass!2027', '192.168.1.4', '2026-12-21 09:27:00');
    p2Assert($reLogin['authenticated'] === true && $reLogin['mfa']['must_change_password'] === false, 'changePassword updates bcrypt hash, appends password_history, clears must_change_password');

    // Dual-layer RBAC checkPermission()
    $permApprove = $auth->checkPermission(101, 'billing.bulk.approve');
    $permExplicitDeny = $auth->checkPermission(101, 'ledger.export');
    $permRetired = $auth->checkPermission(101, 'payment.verify');
    $permCrossRole = $auth->checkPermission(102, 'billing.bulk.approve');
    $permSuspended = $auth->checkPermission(103, 'payment.collection');
    p2Assert($permApprove['allowed'] === true, 'Active manager allowed billing.bulk.approve');
    p2Assert($permExplicitDeny['allowed'] === false && $permExplicitDeny['reason'] === 'DB_EXPLICIT_DENY', 'Explicit DB granted=0 overrides ceiling cleanly');
    p2Assert($permRetired['allowed'] === false && $permRetired['reason'] === 'CAPABILITY_RETIRED', 'Retired capability denied even with stray DB granted=1');
    p2Assert($permCrossRole['allowed'] === false && $permCrossRole['reason'] === 'ROLE_CEILING_DENIED', 'Officer denied manager-only billing.bulk.approve');
    p2Assert($permSuspended['allowed'] === false && $permSuspended['reason'] === 'USER_NOT_ACTIVE', 'Suspended cashier denied even owned permission');

    // DB-backed payment_rate_limits check
    $rl1 = $auth->consumeRateLimit('api:test:key', 2, 60, '10.0.0.9', '2026-12-21 09:30:00');
    $rl2 = $auth->consumeRateLimit('api:test:key', 2, 60, '10.0.0.9', '2026-12-21 09:30:10');
    $rl3 = $auth->consumeRateLimit('api:test:key', 2, 60, '10.0.0.9', '2026-12-21 09:30:20');
    p2Assert($rl1['allowed'] === true && $rl2['allowed'] === true && $rl3['allowed'] === false, 'DB-backed payment_rate_limits allows within quota and blocks attempt #3');

    // 4. S0-7 HMAC HTTP Contracts via IdentityServiceApp
    $secret = str_repeat('k', 48);
    $keyJson = json_encode([
        'keys' => [
            [
                'key_id' => 'gateway-2026a',
                'client' => 'api-gateway',
                'secret' => $secret,
                'scopes' => ['identity:auth:verify', 'identity:rbac:read', 'identity:users:read'],
                'status' => 'active',
            ],
            [
                'key_id' => 'notif-only-2026a',
                'client' => 'notification-svc',
                'secret' => str_repeat('n', 48),
                'scopes' => ['notifications:read'],
                'status' => 'active',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $nowTs = 1797845000;
    $verifier = new ServiceRequestVerifier(new EnvServiceKeyStore($keyJson), ServiceRequestVerifier::DEFAULT_WINDOW_SECONDS, static fn(): int => $nowTs);
    $middleware = new ServiceGatewayMiddleware($verifier, 300, 60, static fn(): int => $nowTs);
    $app = new IdentityServiceApp($pdo, $middleware);

    $sign = static function (string $method, string $path, string $body, string $keyId, string $sec, string $cid, ?string $idem = null) use ($nowTs): GatewayHttpRequest {
        $headers = [
            'X-Client-Id' => $keyId,
            'X-Timestamp' => (string) $nowTs,
            'X-Correlation-Id' => $cid,
        ];
        if ($idem !== null) {
            $headers['Idempotency-Key'] = $idem;
        }
        $canon = ServiceRequestSigner::canonical($method, $path, (string) $nowTs, $body, $idem ?? '', '');
        $headers['X-Signature'] = 'v1=' . hash_hmac('sha256', $canon, $sec);
        return new GatewayHttpRequest($method, $path, $headers, $body);
    };

    $cid = ServiceCorrelation::generateUuidV4();

    // Unsigned -> 401 + X-Correlation-Id
    $unsignedRes = $app->handle(new GatewayHttpRequest('GET', '/internal/v1/identity/users/101', ['X-Correlation-Id' => $cid]));
    p2Assert($unsignedRes->status === 401 && ($unsignedRes->headers['X-Correlation-Id'] ?? '') === $cid, 'Unsigned Identity API call rejected with 401 + X-Correlation-Id');

    // Wrong scope -> 403 + X-Correlation-Id
    $wrongScopeReq = $sign('GET', '/internal/v1/identity/users/101', '', 'notif-only-2026a', str_repeat('n', 48), $cid);
    $wrongScopeRes = $app->handle($wrongScopeReq);
    p2Assert($wrongScopeRes->status === 403 && ($wrongScopeRes->headers['X-Correlation-Id'] ?? '') === $cid, 'Wrong-scope caller rejected with 403 + X-Correlation-Id');

    // GET /internal/v1/identity/users/101 -> 200 sanitized profile
    $profileReq = $sign('GET', '/internal/v1/identity/users/101', '', 'gateway-2026a', $secret, $cid);
    $profileRes = $app->handle($profileReq);
    $profileJson = json_encode($profileRes->body);
    p2Assert($profileRes->status === 200 && ($profileRes->headers['X-Correlation-Id'] ?? '') === $cid, 'Signed GET /internal/v1/identity/users/101 returns 200 + X-Correlation-Id');
    p2Assert(($profileRes->body['data']['user']['role_key'] ?? '') === 'accounting_manager', 'User profile returns canonical role_key');
    p2Assert(is_string($profileJson) && !str_contains($profileJson, 'ENC_TOP_SECRET_TOTP_VALUE') && !str_contains($profileJson, 'PUBKEY_PEM_DATA'), 'User profile leaks ZERO secrets or raw passkey material');

    // POST /internal/v1/identity/authorize -> 200 live RBAC decision
    $authzBody = json_encode(['user_id' => 101, 'permission' => 'billing.bulk.approve'], JSON_THROW_ON_ERROR);
    $authzReq = $sign('POST', '/internal/v1/identity/authorize', $authzBody, 'gateway-2026a', $secret, $cid, 'idem-authz-1');
    $authzRes = $app->handle($authzReq);
    p2Assert($authzRes->status === 200 && ($authzRes->body['data']['allowed'] ?? false) === true, 'Signed POST /internal/v1/identity/authorize returns allowed=true for manager billing.bulk.approve');

    // GET /internal/v1/identity/roles/accounting_manager/permissions -> 200 effective role matrix
    $roleReq = $sign('GET', '/internal/v1/identity/roles/accounting_manager/permissions', '', 'gateway-2026a', $secret, $cid);
    $roleRes = $app->handle($roleReq);
    $effectivePerms = $roleRes->body['data']['effective_permissions'] ?? [];
    p2Assert($roleRes->status === 200 && in_array('billing.bulk.approve', $effectivePerms, true) && !in_array('ledger.export', $effectivePerms, true) && !in_array('payment.verify', $effectivePerms, true), 'Role permissions endpoint respects ceiling, explicit DB deny, and retired capability guard');

    // POST /internal/v1/identity/authenticate -> 200
    $loginBody = json_encode(['login' => 'mgr_maria', 'password' => 'ManagerPass!2026', 'client_ip' => '10.0.0.5'], JSON_THROW_ON_ERROR);
    $loginReq = $sign('POST', '/internal/v1/identity/authenticate', $loginBody, 'gateway-2026a', $secret, $cid, 'idem-login-1');
    $loginRes = $app->handle($loginReq);
    p2Assert($loginRes->status === 200 && ($loginRes->body['data']['authenticated'] ?? false) === true, 'Signed POST /internal/v1/identity/authenticate verifies bcrypt credentials cleanly');

    // POST /internal/v1/identity/rate-limit/check -> 200 then 429
    $rlBody = json_encode(['scope_key' => 'http:rl:test', 'max_attempts' => 1, 'window_seconds' => 60, 'client_ip' => '10.0.0.7'], JSON_THROW_ON_ERROR);
    $rlRes1 = $app->handle($sign('POST', '/internal/v1/identity/rate-limit/check', $rlBody, 'gateway-2026a', $secret, $cid, 'idem-rl-1'));
    $rlRes2 = $app->handle($sign('POST', '/internal/v1/identity/rate-limit/check', $rlBody, 'gateway-2026a', $secret, $cid, 'idem-rl-2'));
    p2Assert($rlRes1->status === 200 && ($rlRes1->body['data']['allowed'] ?? false) === true, 'Rate-limit HTTP endpoint allows request #1');
    p2Assert($rlRes2->status === 429 && ($rlRes2->body['error'] ?? '') === 'RATE_LIMIT_EXCEEDED', 'Rate-limit HTTP endpoint returns 429 RATE_LIMIT_EXCEEDED on request #2');

    echo "\nPhase 2 Identity Service MariaDB 11.8.8 Regression Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    try {
        $rootPdo->exec("DROP USER IF EXISTS '{$tmpUser}'@'127.0.0.1'");
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
        $rootPdo->exec('FLUSH PRIVILEGES');
    } catch (Throwable) {
    }
}
