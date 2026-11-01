<?php
declare(strict_types=1);

/**
 * TEST-ONLY PHP HTTP router for disposable Windows CI.
 * Not a Core login implementation: synthetic factor success is injected by the
 * test harness, and requires a random runner-only token. No live DB/providers.
 * Refuse Apache/FPM and all non-loopback or non-development executions.
 */
if (PHP_SAPI !== 'cli-server'
    || getenv('PAYMENT_HTTP_FIXTURE_ENABLED') !== '1'
    || getenv('APP_ENV') !== 'development'
    || getenv('PAYMENT_SYNTHETIC_IDENTITIES_ONLY') !== '1'
    || getenv('PAYMENT_DEV_ROUTING_ENABLED') !== '1'
    || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}
$fixtureSecret = (string) getenv('PAYMENT_HTTP_FIXTURE_TOKEN');
if (strlen($fixtureSecret) < 32) {
    http_response_code(404);
    exit;
}

$sessionPath = (string) getenv('PAYMENT_HTTP_FIXTURE_SESSION_DIR');
if ($sessionPath === '' || !is_dir($sessionPath) || !is_writable($sessionPath)) {
    http_response_code(503);
    exit;
}
ini_set('session.save_path', $sessionPath);
require_once dirname(__DIR__, 2) . '/config/session.php';
require_once dirname(__DIR__, 2) . '/modules/payment/includes/PaymentStaffDevLoginHandoff.php';
function db(): ?PDO { return $GLOBALS['fixtureCore'] ?? null; }

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function fixtureReply(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($uri === '/health' && $method === 'GET') {
    fixtureReply(200, ['ok' => true, 'mode' => 'synthetic']);
}

$sentSecret = (string) ($_SERVER['HTTP_X_PAYMENT_FIXTURE_TOKEN'] ?? '');
if ($sentSecret === '' || !hash_equals($fixtureSecret, $sentSecret)) {
    fixtureReply(403, ['ok' => false, 'error' => 'FIXTURE_TOKEN_REQUIRED']);
}
// Browser UI is a disposable synthetic test fixture, never the actual SMS2 login.
// Requires the same ephemeral CI-only secret as all simulation endpoints.
if ($uri === '/browser' && $method === 'GET') {
    header('Content-Type: text/html; charset=utf-8');
    echo <<<'HTML'
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Payment staff synthetic browser fixture</title>
</head>
<body>
<main>
<h1>Payment staff synthetic browser fixture</h1>
<p>This fixture does not verify real credentials, TOTP, passkeys or SMS2 pages.</p>
<label for="role">Synthetic staff role</label>
<select id="role">
<option value="mis_admin">MIS Admin</option>
<option value="accounting_admin">Accounting Admin</option>
<option value="accounting_officer">Accounting Officer</option>
<option value="cashier">Cashier</option>
</select>
<button id="password">Simulate password stage</button>
<label for="factor">Synthetic verified factor</label>
<select id="factor">
<option value="totp">TOTP</option>
<option value="passkey">Passkey</option>
<option value="password">Password only</option>
</select>
<button id="verify">Simulate verified factor</button>
<button id="logout">Logout</button>
<a id="portal" href="/browser/portal">Open protected fixture portal</a>
<output id="state" role="status" aria-live="polite" data-stage="start"></output>
</main>
<script>
const state = document.getElementById('state');
async function send(path, body = {}) {
  const response = await fetch(path, {
    method: 'POST', credentials: 'same-origin',
    headers: {'Content-Type': 'application/json'},
    body: JSON.stringify(body)
  });
  return {status: response.status, payload: await response.json()};
}
function show(result) {
  state.dataset.stage = result.payload.needs_2fa ? 'pending' :
    (result.payload.allowed ? 'authorized' : result.payload.ok ? 'complete' : 'denied');
  state.dataset.reason = result.payload.reason || result.payload.error || '';
  state.dataset.portal = result.payload.portal_path || '';
  state.dataset.status = String(result.status);
  state.textContent = result.payload.portal_path || result.payload.reason ||
    result.payload.error || (result.payload.needs_2fa ? 'MFA required' : 'Done');
}
document.getElementById('password').addEventListener('click', async () =>
  show(await send('/simulate/password', {role: document.getElementById('role').value})));
document.getElementById('verify').addEventListener('click', async () =>
  show(await send('/simulate/verified-factor', {factor: document.getElementById('factor').value})));
document.getElementById('logout').addEventListener('click', async () =>
  show(await send('/logout')));
</script>
</body>
</html>
HTML;
    exit;
}

$raw = (string) file_get_contents('php://input');
try {
    $input = $raw === '' ? [] : json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    fixtureReply(400, ['ok' => false, 'error' => 'INVALID_JSON']);
}
if (!is_array($input)) {
    fixtureReply(400, ['ok' => false, 'error' => 'INVALID_BODY']);
}

// These are deliberately synthetic Core actors, not rows from Payment/Core DB.
$actors = [
    'mis_admin' => ['id' => 101, 'role_key' => 'mis_admin', 'status' => 'active'],
    'accounting_admin' => ['id' => 102, 'role_key' => 'accounting_admin', 'status' => 'active'],
    'accounting_officer' => ['id' => 103, 'role_key' => 'accounting_officer', 'status' => 'active'],
    'cashier' => ['id' => 104, 'role_key' => 'cashier', 'status' => 'active'],
];
$permissions = [
    'mis_admin' => 'payment.mis_overview',
    'accounting_admin' => 'report.view',
    'accounting_officer' => 'billing.individual.process',
    'cashier' => 'payment.cashier_dashboard',
];
$identity = new PaymentStaffIdentityAdapter(
    static function (int $id) use ($actors): ?array {
        foreach ($actors as $actor) {
            if ($actor['id'] === $id) {
                return $actor;
            }
        }
        return null;
    },
    static fn(int $id): int => !empty($_SESSION['fixture_core_revoked']) ? 8 : 7
);
$authorize = static fn(string $role, string $permission): bool =>
    ($permissions[$role] ?? null) === $permission && empty($_SESSION['fixture_permission_denied']);
$environment = [
    'APP_ENV' => 'development',
    'PAYMENT_DEV_ROUTING_ENABLED' => '1',
    'PAYMENT_SYNTHETIC_IDENTITIES_ONLY' => '1',
    'REMOTE_ADDR' => (string) $_SERVER['REMOTE_ADDR'],
];
$now = time();

// Exercise the actual route enforcement against a disposable Core-shaped
// SQLite reader. This is still not the real SMS2 login or Payment endpoint.
if (($uri === '/direct/page' || $uri === '/direct/api') && $method === 'GET') {
    $fixtureCore = new PDO('sqlite::memory:');
    $fixtureCore->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,role_key TEXT,status TEXT)');
    if (empty($_SESSION['fixture_core_outage'])) {
        $fixtureCore->exec('CREATE TABLE system_settings(setting_key TEXT PRIMARY KEY,setting_value TEXT)');
    }
    $currentId = $_SESSION['user_id'] ?? null;
    if (is_int($currentId) && $currentId > 0) {
        foreach ($actors as $known) {
            if ($known['id'] !== $currentId) continue;
            $role = !empty($_SESSION['fixture_actor_role_change']) ? 'cashier' : $known['role_key'];
            $status = !empty($_SESSION['fixture_actor_inactive']) ? 'inactive' : 'active';
            $stmt = $fixtureCore->prepare('INSERT INTO users VALUES(?,?,?)');
            $stmt->execute([$currentId,$role,$status]);
            break;
        }
        if (empty($_SESSION['fixture_core_outage'])) {
            $stmt=$fixtureCore->prepare('INSERT INTO system_settings VALUES(?,?)');
            $stmt->execute(['user_kick_epoch_'.$currentId,
                !empty($_SESSION['fixture_core_revoked']) ? '8' : '7']);
        }
    }
    $GLOBALS['fixtureCore'] = $fixtureCore;
    $_SERVER['SCRIPT_NAME'] = $uri === '/direct/api'
        ? '/modules/payment/api/accounting/officer-dashboard.php'
        : '/modules/payment/pages/mis_admin/overview.php';
    require_once dirname(__DIR__, 2) . '/modules/payment/includes/PaymentStaffDevRouteEnforcement.php';
    PaymentStaffDevRouteEnforcement::enforceCurrentRequest();
    fixtureReply(200, ['guard'=>'passed']);
}

if ($uri === '/simulate/password' && $method === 'POST') {
    $role = $input['role'] ?? null;
    if (!is_string($role) || !isset($actors[$role])) {
        fixtureReply(422, ['ok' => false, 'error' => 'UNSUPPORTED_ROLE']);
    }
    // Mimic Core's pending second factor: no authenticated staff session yet.
    $_SESSION = ['pending_2fa' => ['user_id' => $actors[$role]['id'], 'role' => $role, 'at' => $now]];
    fixtureReply(202, ['ok' => false, 'needs_2fa' => true]);
}
if ($uri === '/simulate/verified-factor' && $method === 'POST') {
    $pending = $_SESSION['pending_2fa'] ?? null;
    if (!is_array($pending) || ($pending['at'] ?? 0) + 300 < $now) {
        fixtureReply(409, ['ok' => false, 'error' => 'NO_ACTIVE_CHALLENGE', 'session_pending' => is_array($pending), 'cookie_present' => isset($_SERVER['HTTP_COOKIE']), 'session_save_path_writable' => is_writable(session_save_path())]);
    }
    $role = (string) ($pending['role'] ?? '');
    $actor = $actors[$role] ?? null;
    if ($actor === null || ($pending['user_id'] ?? null) !== $actor['id']) {
        fixtureReply(409, ['ok' => false, 'error' => 'INVALID_CHALLENGE']);
    }
    $factor = $input['factor'] ?? null;
    if (!is_string($factor)) {
        fixtureReply(400, ['ok' => false, 'error' => 'INVALID_FACTOR']);
    }
    // Synthetic trusted success event supplied by token-protected CI ONLY.
    // This does NOT validate a real OTP or WebAuthn assertion.
    unset($_SESSION['pending_2fa']);
    session_regenerate_id(true);
    $_SESSION['user_id'] = $actor['id'];
    $_SESSION['user_role_key'] = $role;
    $_SESSION['login_at'] = $now;
    $_SESSION['last_activity'] = $now;
    $_SESSION['user_kick_epoch'] = 7;
    $_SESSION['must_change_password'] = 0;
    $decision = PaymentStaffDevLoginHandoff::fromVerifiedCoreFactor(
        $_SESSION, $factor, $identity, $environment, $authorize, $now
    );
    fixtureReply($decision['allowed'] ? 200 : 403, $decision);
}
if ($uri === '/browser/portal' && $method === 'GET') {
    $decision = PaymentStaffDevRoutingGate::evaluate(
        $identity, $_SESSION, $environment, $authorize, $now
    );
    if (!$decision['allowed']) {
        fixtureReply(403, $decision);
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><title>Synthetic protected portal</title></head>'
        . '<body><main data-authorized="true" data-portal="'
        . htmlspecialchars($decision['portal_path'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '"><h1>Protected synthetic Payment portal</h1>'
        . '<p>Not the real staff dashboard.</p></main></body></html>';
    exit;
}

if ($uri === '/portal' && $method === 'GET') {
    $decision = PaymentStaffDevRoutingGate::evaluate(
        $identity, $_SESSION, $environment, $authorize, $now
    );
    fixtureReply($decision['allowed'] ? 200 : 403, $decision);
}
if ($uri === '/simulate/revoke' && $method === 'POST') {
    // Simulate a changed authoritative generation, not a tampered proof.
    $_SESSION['fixture_core_revoked'] = true;
    fixtureReply(200, ['ok' => true]);
}
if ($method === 'POST' && in_array($uri,
    ['/simulate/role-change','/simulate/inactive','/simulate/core-outage'],true)) {
    $_SESSION['fixture_'.match($uri){
        '/simulate/role-change'=>'actor_role_change',
        '/simulate/inactive'=>'actor_inactive',
        default=>'core_outage',
    }] = true;
    fixtureReply(200,['ok'=>true]);
}
if ($uri === '/simulate/deny-permission' && $method === 'POST') {
    $_SESSION['fixture_permission_denied'] = true;
    fixtureReply(200, ['ok' => true]);
}
if ($uri === '/simulate/expire' && $method === 'POST') {
    // Time-travel all related synthetic fields consistently, preserving
    // proof binding so we are testing *idle expiry*, not a malformed session.
    $_SESSION['login_at'] = $now - 2000;
    $_SESSION['last_activity'] = $now - 1801;
    $_SESSION[PaymentStaffAuthAssurance::SESSION_KEY]['login_at'] = $now - 2000;
    $_SESSION[PaymentStaffAuthAssurance::SESSION_KEY]['verified_at'] = $now - 1999;
    fixtureReply(200, ['ok' => true]);
}
if ($uri === '/simulate/pending-mfa' && $method === 'POST') {
    $_SESSION['pending_2fa'] = ['user_id' => $_SESSION['user_id'] ?? 0, 'at' => $now];
    fixtureReply(200, ['ok' => true]);
}
if ($uri === '/logout' && $method === 'POST') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'],
            $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
    fixtureReply(200, ['ok' => true]);
}
fixtureReply(404, ['ok' => false, 'error' => 'NOT_FOUND']);
