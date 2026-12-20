<?php
declare(strict_types=1);

/*
 * RBAC-EV layer 2 (owner decision RE-3 = A): SPEC-02 §5 at API level, run in-process (no web server, no network).
 *
 * Each request runs the REAL endpoint or page file in a php-cgi child process with a CGI request environment
 * (method, query, body, Accept, session cookie, CSRF header), exactly as the web server would hand it over. The HTTP
 * status is read from the CGI response. A child process per request is needed because the endpoints end with
 * exit()/die(). Sessions are written to a private directory before each request.
 *
 * Data: two DISPOSABLE fixture databases that this test creates and drops on the local server:
 *   rbac_ev_core_api_test     structure of the Core test database (pms_core_db_ui_test) + its roles, role_permissions
 *                             (after RBAC-EV) and system_settings + synthetic staff users (ids 991001-991007)
 *   rbac_ev_payment_api_test  structure of pms_payment_db_test + synthetic walk-in payments and school sales for two
 *                             cashiers
 * No PMS database is written: pms_core_db_ui_test and pms_payment_db_test are only read (structure and reference rows).
 *
 * Checks (SPEC-02 §11): every §5 group has at least one allowed and one denied call; every denial is checked for
 * "nothing changed" (checksums of the fixture tables). AC-02.05, AC-02.06, AC-02.07, AC-02.08, AC-02.09, AC-02.10,
 * AC-02.12, RE-1. AC-02.11 is NOT APPLICABLE (reversals and refunds are not built: SPEC-21, SPEC-30) and is never
 * counted. RB-7: for each denied state-changing call the test reports whether an audit event was written; a missing
 * one is printed as "FINDING:" (owner decision RE-4 = A) and is counted neither as PASS nor as FAIL.
 *
 * Settings: ACADEMIC_TERM_TEST_HOST/PORT/USER/PASS (the suite's local server); a php-cgi with ZipArchive (exports are
 * XLSX): RBAC_EV_PHP_CGI, or php-cgi.exe next to SUITE_PHP_ZIP; RBAC_EV_PHP_ZIP (or SUITE_PHP_ZIP) reads the XLSX.
 * Exit 0 = PASS, 77 = NOT RUN (a setting is missing; "SKIP: <reason>"), anything else = FAIL.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(2);
}

function winPath(string $p): string
{
    return preg_match('#^/([a-zA-Z])/(.*)$#', $p, $m) ? strtoupper($m[1]) . ':/' . $m[2] : $p;
}

$host = getenv('ACADEMIC_TERM_TEST_HOST') ?: '';
$port = getenv('ACADEMIC_TERM_TEST_PORT') ?: '';
$dbUser = getenv('ACADEMIC_TERM_TEST_USER');
$dbPass = (string) (getenv('ACADEMIC_TERM_TEST_PASS') ?: '');
$zipPhp = winPath((string) (getenv('RBAC_EV_PHP_ZIP') ?: (getenv('SUITE_PHP_ZIP') ?: '')));
$cgi = winPath((string) (getenv('RBAC_EV_PHP_CGI') ?: ($zipPhp !== '' ? dirname($zipPhp) . '/php-cgi.exe' : '')));
if ($host === '' || $port === '' || $dbUser === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_HOST/PORT/USER are not set. No database access was attempted.\n";
    exit(77);
}
if ($cgi === '' || !is_file($cgi) || $zipPhp === '' || !is_file($zipPhp)) {
    echo "SKIP: no php-cgi / ZipArchive PHP (set RBAC_EV_PHP_CGI and RBAC_EV_PHP_ZIP, or SUITE_PHP_ZIP). No database access was attempted.\n";
    exit(77);
}
if (!in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
    fwrite(STDERR, "REFUSED: the test server must be local.\n");
    exit(2);
}

const ROOT = __DIR__ . '/..';
// Source of the Core structure and grants (read only): the recorded Core test DB; RBAC_EV_CORE_TEST_DB may name
// pms_core_db where no pms_core_db_ui_test exists (XAMPP 10.4.32).
define('SRC_CORE', in_array(getenv('RBAC_EV_CORE_TEST_DB'), ['pms_core_db_ui_test', 'pms_core_db'], true) ? (string) getenv('RBAC_EV_CORE_TEST_DB') : 'pms_core_db_ui_test');
const SRC_PAYMENT = 'pms_payment_db_test';
const FX_CORE = 'rbac_ev_core_api_test';
const FX_NOSTORE = 'rbac_ev_core_nostore_api_test';
const FX_PAYMENT = 'rbac_ev_payment_api_test';
const U_MIS = 991001, U_ADMIN = 991002, U_OFFICER = 991003, U_CASHIER_A = 991004, U_CASHIER_B = 991005, U_SUPER = 991006, U_SMS = 991007;

$checks = 0;
$byAc = [];
$failures = [];
$findings = [];
$audited = [];
$log = [];

function apiCheck(bool $ok, string $ac, string $message): void
{
    global $checks, $byAc, $failures;
    $checks++;
    $byAc[$ac] = ($byAc[$ac] ?? 0) + 1;
    if (!$ok) $failures[] = "[$ac] $message";
}

function server(): PDO
{
    global $host, $port, $dbUser, $dbPass;
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", (string) $dbUser, $dbPass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION', time_zone = '+08:00'");
    }
    return $pdo;
}

function q(string $sql, array $params = []): array
{
    $stmt = server()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function dropFixtures(): void
{
    foreach ([FX_CORE, FX_NOSTORE, FX_PAYMENT] as $db) server()->exec("DROP DATABASE IF EXISTS `$db`");
}

function cloneStructure(string $src, string $dst, array $copyData, array $skip = []): void
{
    server()->exec("CREATE DATABASE `$dst` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    foreach (q("SELECT table_name t FROM information_schema.tables WHERE table_schema = ? AND table_type = 'BASE TABLE' ORDER BY table_name", [$src]) as $r) {
        if (in_array($r['t'], $skip, true)) continue;
        server()->exec("CREATE TABLE `$dst`.`{$r['t']}` LIKE `$src`.`{$r['t']}`");
        if (in_array($r['t'], $copyData, true)) {
            $cols = array_map(static fn(array $c): string => '`' . $c['c'] . '`', q("SELECT column_name c FROM information_schema.columns
                WHERE table_schema = ? AND table_name = ? AND extra NOT LIKE '%GENERATED%' ORDER BY ordinal_position", [$src, $r['t']]));
            $list = implode(', ', $cols);
            server()->exec("INSERT INTO `$dst`.`{$r['t']}` ($list) SELECT $list FROM `$src`.`{$r['t']}`");
        }
    }
}

/**
 * Checksums (table => checksum) of everything a denial must not change. Excluded: the audit trails (Core
 * activity_logs, Payment payment_audit_outbox, checked separately: a denial may only ADD *_DENIED audit rows there)
 * and the presence columns users.last_seen_at / updated_at.
 * @return array<string,string>
 */
function stateChecksum(): array
{
    $parts = [];
    foreach (q("SELECT table_name t FROM information_schema.tables WHERE table_schema = ? AND table_name <> 'payment_audit_outbox' ORDER BY table_name", [FX_PAYMENT]) as $r) {
        $parts['payment.' . $r['t']] = (string) q('CHECKSUM TABLE `' . FX_PAYMENT . "`.`{$r['t']}` EXTENDED")[0]['Checksum'];
    }
    // The outbox may only grow by denial audit rows; anything else in it is a change.
    $parts['payment.payment_audit_outbox (non-denial rows)'] = (string) q('SELECT COUNT(*) n FROM `' . FX_PAYMENT . "`.payment_audit_outbox WHERE action NOT LIKE '%\\_DENIED'")[0]['n'];
    $parts['core.role_permissions'] = (string) q('CHECKSUM TABLE `' . FX_CORE . '`.role_permissions EXTENDED')[0]['Checksum'];
    $parts['core.users'] = (string) q('SELECT SHA2(GROUP_CONCAT(CONCAT_WS(0x1F, id, username, role_key, status, must_change_password, password_hash) ORDER BY id), 256) s FROM `' . FX_CORE . '`.users')[0]['s'];
    return $parts;
}

/** Denial audit rows for a user: Core activity_logs (smsLogAccessDenied) plus Payment outbox *_DENIED events. */
function deniedAuditRows(int $userId): int
{
    return (int) q('SELECT COUNT(*) n FROM `' . FX_CORE . "`.activity_logs WHERE user_id = ? AND action IN ('access_denied', 'permission_denied', 'authorization_denied')", [$userId])[0]['n']
        + (int) q('SELECT COUNT(*) n FROM `' . FX_PAYMENT . "`.payment_audit_outbox WHERE actor_user_id = ? AND action LIKE '%\\_DENIED'", [$userId])[0]['n'];
}

function encodeSession(array $data): string
{
    $s = '';
    foreach ($data as $k => $v) $s .= $k . '|' . serialize($v);
    return $s;
}

$sessionDir = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'rbac-ev-sessions-' . bin2hex(random_bytes(6));
$users = [];

/**
 * One request through php-cgi. $opt: user (id or null), method, path (from the repo root), query, form, json,
 * accept, coreDb, corePort, csrf (true = send the session token).
 * @return array{status:int, headers:array<string,string>, body:string, errors:string}
 */
function cgiRequest(array $opt): array
{
    global $cgi, $host, $port, $dbUser, $dbPass, $sessionDir, $users;
    $method = $opt['method'] ?? 'GET';
    $path = '/' . ltrim($opt['path'], '/');
    $query = http_build_query($opt['query'] ?? []);
    $body = '';
    $contentType = '';
    if (isset($opt['json'])) {
        $body = json_encode($opt['json']);
        $contentType = 'application/json';
    } elseif (isset($opt['form'])) {
        $body = http_build_query($opt['form']);
        $contentType = 'application/x-www-form-urlencoded';
    }
    $sid = bin2hex(random_bytes(16));
    $csrf = bin2hex(random_bytes(32));
    $cookie = '';
    if (($opt['user'] ?? null) !== null) {
        $u = $users[$opt['user']];
        $now = time();
        file_put_contents($sessionDir . DIRECTORY_SEPARATOR . 'sess_' . $sid, encodeSession([
            'user_id' => $u['id'], 'user_name' => $u['full_name'], 'user_role' => $u['role_key'], 'user_role_key' => $u['role_key'],
            'login_at' => $now, 'last_activity' => $now, 'csrf_token' => $csrf,
        ]));
        $cookie = 'SMS2SESSID=' . $sid;
    }
    $env = [];
    foreach (['SystemRoot', 'SYSTEMROOT', 'WINDIR', 'PATH', 'Path', 'TEMP', 'TMP', 'COMSPEC'] as $k) {
        if (getenv($k) !== false) $env[$k] = getenv($k);
    }
    $env += [
        'GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'SERVER_SOFTWARE' => 'rbac-ev-cgi',
        'REQUEST_METHOD' => $method, 'SCRIPT_FILENAME' => realpath(ROOT . $path), 'SCRIPT_NAME' => $path, 'PHP_SELF' => $path,
        'REQUEST_URI' => $path . ($query !== '' ? '?' . $query : ''), 'QUERY_STRING' => $query, 'DOCUMENT_ROOT' => realpath(ROOT),
        'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'REMOTE_PORT' => '50000',
        'HTTP_ACCEPT' => $opt['accept'] ?? 'text/html', 'HTTP_USER_AGENT' => 'RBAC-EV API regression', 'REDIRECT_STATUS' => '200',
        'CONTENT_TYPE' => $contentType, 'CONTENT_LENGTH' => (string) strlen($body),
        'SMS2_DB_HOST' => $host, 'SMS2_DB_PORT' => (string) ($opt['corePort'] ?? $port), 'SMS2_DB_DATABASE' => $opt['coreDb'] ?? FX_CORE,
        'SMS2_DB_USER' => (string) $dbUser, 'SMS2_DB_PASS' => $dbPass,
        'PAYMENT_DB_HOST' => $host, 'PAYMENT_DB_PORT' => (string) $port, 'PAYMENT_DB_DATABASE' => FX_PAYMENT,
        'PAYMENT_DB_USER' => (string) $dbUser, 'PAYMENT_DB_PASS' => $dbPass,
        'PAYMENT_FEE_SETUP_TABS_ENABLED' => 'true', 'SMS2_APP_KEY' => '',
    ];
    if ($cookie !== '') $env['HTTP_COOKIE'] = $cookie;
    if (($opt['csrf'] ?? false) === true) $env['HTTP_X_CSRF_TOKEN'] = $csrf;
    // One UUID v4 request id per user action, as the Fee Setup pages send it.
    $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $env['HTTP_X_CORRELATION_ID'] = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    $in = tempnam(sys_get_temp_dir(), 'rbacin');
    $out = tempnam(sys_get_temp_dir(), 'rbacout');
    $err = tempnam(sys_get_temp_dir(), 'rbacerr');
    file_put_contents($in, $body);
    $cmd = [$cgi, '-d', 'session.save_path=' . $sessionDir, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $err,
        '-d', 'auto_prepend_file=', '-d', 'max_execution_time=120'];
    $proc = proc_open($cmd, [0 => ['file', $in, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'a']], $pipes, realpath(dirname(ROOT . $path)), $env);
    if (!is_resource($proc)) throw new RuntimeException('cannot start php-cgi');
    proc_close($proc);
    $raw = (string) file_get_contents($out);
    $errors = (string) file_get_contents($err);
    foreach ([$in, $out, $err] as $f) @unlink($f);
    @unlink($sessionDir . DIRECTORY_SEPARATOR . 'sess_' . $sid);
    $split = strpos($raw, "\r\n\r\n");
    $headText = $split === false ? $raw : substr($raw, 0, $split);
    $respBody = $split === false ? '' : substr($raw, $split + 4);
    $headers = [];
    foreach (preg_split('/\r\n/', $headText) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $headers[strtolower(trim($k))] = trim($v);
        }
    }
    $status = 200;
    if (isset($headers['status'])) $status = (int) $headers['status'];
    elseif (isset($headers['location'])) $status = 302;
    return ['status' => $status, 'headers' => $headers, 'body' => $respBody, 'errors' => $errors];
}

function xlsxText(string $bytes): string
{
    global $zipPhp;
    $file = tempnam(sys_get_temp_dir(), 'rbacxlsx');
    file_put_contents($file, $bytes);
    $code = '$z=new ZipArchive; if($z->open($argv[1])!==true){fwrite(STDERR,"not a zip");exit(3);} for($i=0;$i<$z->numFiles;$i++){$n=$z->getNameIndex($i); if(str_starts_with($n,"xl/")) echo $z->getFromIndex($i);}';
    $proc = proc_open([$zipPhp, '-r', $code, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $text = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    @unlink($file);
    if ($rc !== 0) throw new RuntimeException('the export is not a readable XLSX');
    return (string) $text;
}

/** A denied call: status, nothing changed, and (for a state-changing call) whether it was audited (RB-7). */
function expectDenied(string $ac, string $label, array $opt, array $statuses = [403], bool $stateChanging = false): array
{
    global $findings, $audited, $log;
    $before = stateChecksum();
    $auditBefore = ($opt['user'] ?? null) !== null ? deniedAuditRows((int) $opt['user']) : 0;
    $r = cgiRequest($opt);
    $ok = in_array($r['status'], $statuses, true);
    apiCheck($ok, $ac, "$label: expected HTTP " . implode('/', $statuses) . ", got {$r['status']}" . ($ok ? '' : ' ' . substr(trim($r['body'] . ' ' . $r['errors']), 0, 300)));
    $changed = array_keys(array_diff_assoc(stateChecksum(), $before));
    apiCheck($changed === [], $ac, "$label: nothing may change on a denial; changed: " . implode(', ', $changed));
    $log[] = sprintf('DENY  %-9s %-58s -> %d', $ac, $label, $r['status']);
    if ($stateChanging && ($opt['user'] ?? null) !== null) {
        $wrote = deniedAuditRows((int) $opt['user']) > $auditBefore;
        if ($wrote) $audited[] = "$label ($ac)";
        else $findings[] = "RB-7: denied state-changing call not audited: $label ({$opt['method']} {$opt['path']}, HTTP {$r['status']})";
    }
    return $r;
}

function expectAllowed(string $ac, string $label, array $opt, int $status = 200): array
{
    global $log;
    $r = cgiRequest($opt);
    apiCheck($r['status'] === $status, $ac, "$label: expected HTTP $status, got {$r['status']} " . ($r['status'] === $status ? '' : substr(trim($r['body'] . ' ' . $r['errors']), 0, 400)));
    $log[] = sprintf('ALLOW %-9s %-58s -> %d', $ac, $label, $r['status']);
    return $r;
}

$identity = null;
try {
    $identity = q('SELECT VERSION() v')[0]['v'];
    if (!mkdir($sessionDir, 0700)) throw new RuntimeException('cannot create the session directory');
    foreach ([SRC_CORE, SRC_PAYMENT] as $src) {
        if ((int) q('SELECT COUNT(*) n FROM information_schema.schemata WHERE schema_name = ?', [$src])[0]['n'] !== 1) {
            echo "SKIP: source database $src is missing. No fixture was created.\n";
            exit(77);
        }
    }

    // ------------------------------------------------------------ fixtures (disposable)
    dropFixtures();
    cloneStructure(SRC_CORE, FX_CORE, ['roles', 'role_permissions', 'system_settings']);
    cloneStructure(SRC_CORE, FX_NOSTORE, ['roles', 'system_settings'], ['role_permissions']);
    cloneStructure(SRC_PAYMENT, FX_PAYMENT, ['fees', 'fee_groups', 'fee_types', 'fee_categories']);
    $retiredLeft = (int) q('SELECT COUNT(*) n FROM `' . FX_CORE . "`.role_permissions WHERE module_key IN ('billing.bulk.approve','payment.verify','ar.manage','payment.reconciliation.exception.approve','payment.managed_bulk_approve')")[0]['n'];
    apiCheck($retiredLeft === 0, 'RE-2', 'the Core grants copied into the fixture hold no retired-permission row (RBAC-EV migration applied on ' . SRC_CORE . ')');

    $staff = [
        U_MIS => ['mis_admin', 'RBAC-EV MIS Admin'], U_ADMIN => ['accounting_admin', 'RBAC-EV Accounting Admin'],
        U_OFFICER => ['accounting_officer', 'RBAC-EV Accounting Officer'], U_CASHIER_A => ['cashier', 'RBAC-EV Cashier A'],
        U_CASHIER_B => ['cashier', 'RBAC-EV Cashier B'], U_SUPER => ['superadmin', 'RBAC-EV Core Super Admin'], U_SMS => ['sms_admin', 'RBAC-EV Core SMS Admin'],
    ];
    foreach ([FX_CORE, FX_NOSTORE] as $db) {
        $ins = server()->prepare("INSERT INTO `$db`.users (id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at)
            VALUES (?, ?, ?, ?, ?, ?, 'active', 0, NOW())");
        foreach ($staff as $id => [$role, $name]) {
            $ins->execute([$id, "rbacev$id", "rbacev$id@example.invalid", '$2y$10$' . str_repeat('x', 53), $name, $role]);
        }
    }
    foreach ($staff as $id => [$role, $name]) $users[$id] = ['id' => $id, 'role_key' => $role, 'full_name' => $name];

    // Two cashiers' walk-in payments and school sales (AC-02.07).
    $p = FX_PAYMENT;
    server()->exec("INSERT INTO `$p`.students (student_id, user_id, student_number, full_name, course, year_level) VALUES
        (881001, 881001, 'RBACEV-S-0001', 'RBAC-EV Student One', 'BSIT', '1'), (881002, 881002, 'RBACEV-S-0002', 'RBAC-EV Student Two', 'BSIT', '2')");
    $now = date('Y-m-d H:i:s');
    $today = date('Y-m-d');
    $pay = server()->prepare("INSERT INTO `$p`.payments (payment_id, student_id, billing_id, transaction_type, payment_method, amount, payment_channel,
        payment_status, payment_date, reference_number, receipt_number, verified_by, verified_at) VALUES (?, ?, 1, 'Walk-in', 'Walk-in', ?, 'Cash', 'Verified', ?, ?, ?, ?, ?)");
    $pay->execute([771001, 881001, '1000.00', $today, 'RBACEV-A-PAY-0001', 'RBACEV-A-OR-0001', U_CASHIER_A, $now]);
    $pay->execute([771002, 881002, '7777.00', $today, 'RBACEV-B-PAY-0001', 'RBACEV-B-OR-0001', U_CASHIER_B, $now]);
    $sale = server()->prepare("INSERT INTO `$p`.cash_sales (cash_sale_id, student_id, cashier_id, receipt_number, total_amount, cash_received, sold_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $sale->execute([661001, 881001, U_CASHIER_A, 'RBACEV-A-SALE-0001', '150.00', '150.00', $now]);
    $sale->execute([661002, 881002, U_CASHIER_B, 'RBACEV-B-SALE-0001', '450.00', '450.00', $now]);
    server()->exec("INSERT INTO `$p`.cash_sale_items (cash_sale_id, category_name_snapshot, item_name_snapshot, unit_price_snapshot, quantity, line_total) VALUES
        (661001, 'Uniform', 'RBACEV-A-ITEM', '150.00', 1, '150.00'), (661002, 'Book', 'RBACEV-B-ITEM', '450.00', 1, '450.00')");

    // ------------------------------------------------------------ 5.1 Configuration
    expectAllowed('5.1', 'Accounting Admin opens Payment Fee Policy (fee.manage)', ['user' => U_ADMIN, 'path' => 'modules/payment/pages/accounting_admin/payment-fee-policy.php']);
    expectAllowed('5.1', 'Accounting Admin opens Fee Setup (fee.view)', ['user' => U_ADMIN, 'path' => 'modules/payment/pages/accounting/fee-setup-configuration.php']);
    expectDenied('AC-02.10', 'Officer opens Fee Setup page', ['user' => U_OFFICER, 'path' => 'modules/payment/pages/accounting/fee-setup-configuration.php']);
    expectDenied('AC-02.10', 'Officer opens Payment Fee Policy page', ['user' => U_OFFICER, 'path' => 'modules/payment/pages/accounting_admin/payment-fee-policy.php']);
    expectDenied('AC-02.10', 'Officer reads Fee Catalogue API', ['user' => U_OFFICER, 'path' => 'modules/payment/api/accounting/fee-catalog.php', 'accept' => 'application/json'], [403]);
    expectDenied('AC-02.10', 'Officer POSTs Academic Terms API (create year)', ['user' => U_OFFICER, 'method' => 'POST', 'csrf' => true, 'accept' => 'application/json',
        'path' => 'modules/payment/api/accounting/academic-terms.php', 'json' => ['action' => 'create_year', 'label' => '2099-2100']], [403], true);
    expectDenied('AC-02.10', 'Officer POSTs Fee Catalogue API (create group)', ['user' => U_OFFICER, 'method' => 'POST', 'csrf' => true, 'accept' => 'application/json',
        'path' => 'modules/payment/api/accounting/fee-catalog.php', 'json' => ['action' => 'create_group', 'name' => 'RBAC-EV Group']], [403], true);
    expectDenied('AC-02.09', 'MIS Admin POSTs Fee Catalogue API (create group)', ['user' => U_MIS, 'method' => 'POST', 'csrf' => true, 'accept' => 'application/json',
        'path' => 'modules/payment/api/accounting/fee-catalog.php', 'json' => ['action' => 'create_group', 'name' => 'RBAC-EV Group']], [403], true);
    expectDenied('AC-02.09', 'MIS Admin opens Fee Setup page', ['user' => U_MIS, 'path' => 'modules/payment/pages/accounting/fee-setup-configuration.php']);

    // ------------------------------------------------------------ 5.2 Billing and receivables
    expectAllowed('5.2', 'Officer opens Student Billing (billing.individual.process)', ['user' => U_OFFICER, 'path' => 'modules/payment/pages/accounting/student-billing-invoicing.php']);
    expectDenied('AC-02.09', 'MIS Admin opens Student Billing page', ['user' => U_MIS, 'path' => 'modules/payment/pages/accounting/student-billing-invoicing.php']);
    expectDenied('AC-02.09', 'MIS Admin POSTs managed bulk billing (create_draft)', ['user' => U_MIS, 'method' => 'POST', 'csrf' => true, 'accept' => 'application/json',
        'path' => 'modules/payment/api/accounting/managed-billing-runs.php', 'json' => ['action' => 'create_draft']], [403], true);
    expectDenied('AC-02.08', 'Accounting Admin POSTs managed bulk billing (process_chunk)', ['user' => U_ADMIN, 'method' => 'POST', 'csrf' => true, 'accept' => 'application/json',
        'path' => 'modules/payment/api/accounting/managed-billing-runs.php', 'json' => ['action' => 'process_chunk', 'run_id' => 1]], [403], true);

    // ------------------------------------------------------------ 5.3 Collection and posting
    $dash = expectAllowed('5.3', 'Cashier A reads own cashier dashboard data', ['user' => U_CASHIER_A, 'path' => 'modules/payment/api/cashier-dashboard-data.php', 'accept' => 'application/json']);
    $walkin = ['process_payment' => '1', 'student_id' => '881001', 'amount_paid' => '500.00', 'cash_received' => '500.00'];
    expectDenied('AC-02.08', 'Accounting Admin POSTs a Cashier walk-in collection', ['user' => U_ADMIN, 'method' => 'POST', 'path' => 'modules/payment/pages/cashier/payment-collection-portal.php', 'form' => $walkin], [403], true);
    expectDenied('AC-02.09', 'MIS Admin POSTs a Cashier walk-in collection', ['user' => U_MIS, 'method' => 'POST', 'path' => 'modules/payment/pages/cashier/payment-collection-portal.php', 'form' => $walkin], [403], true);
    expectDenied('5.3', 'Officer POSTs a Cashier walk-in collection (R-5: Cashier only)', ['user' => U_OFFICER, 'method' => 'POST', 'path' => 'modules/payment/pages/cashier/payment-collection-portal.php', 'form' => $walkin], [403], true);
    $verify = ['action_concern' => '1', 'concern_id' => '1', 'action' => 'Verify'];
    expectDenied('AC-02.08', 'Accounting Admin POSTs concern Verify', ['user' => U_ADMIN, 'method' => 'POST', 'path' => 'modules/payment/pages/accounting/payment-concern-portal.php', 'form' => $verify], [403], true);
    expectDenied('AC-02.09', 'MIS Admin POSTs concern Verify', ['user' => U_MIS, 'method' => 'POST', 'path' => 'modules/payment/pages/accounting/payment-concern-portal.php', 'form' => $verify], [403], true);

    // ------------------------------------------------------------ 5.4 Concerns and reconciliation
    expectAllowed('5.4', 'Officer opens Payment Concern Review (payment.concern.view)', ['user' => U_OFFICER, 'path' => 'modules/payment/pages/accounting/payment-concern-portal.php']);
    expectDenied('5.4', 'Cashier opens Payment Concern Review', ['user' => U_CASHIER_A, 'path' => 'modules/payment/pages/accounting/payment-concern-portal.php']);
    expectDenied('5.4', 'Accounting Admin opens AUB Bank Reconciliation', ['user' => U_ADMIN, 'path' => 'modules/payment/pages/accounting/bank-reconciliation.php']);

    // ------------------------------------------------------------ 5.5 Reports, RE-1
    $adminDash = ['path' => 'modules/payment/pages/accounting_admin/dashboard.php', 'query' => ['format' => 'json'], 'accept' => 'application/json'];
    // Allowed checks use the page: the fixture has no billing term, so the JSON refresh answers 422 "filter invalid"
    // after authorization. Denials use the JSON refresh path (its own gate is the same page gate).
    $adminPage = ['path' => 'modules/payment/pages/accounting_admin/dashboard.php'];
    $r = expectAllowed('RE-1', 'Accounting Admin opens the Admin dashboard page (report.admin_dashboard.view)', ['user' => U_ADMIN] + $adminPage);
    apiCheck(str_contains($r['body'], 'Fee Setup &amp; Term Readiness'), 'RE-1', 'the Admin dashboard page rendered');
    $r = cgiRequest(['user' => U_ADMIN] + $adminDash);
    apiCheck($r['status'] !== 403 && !str_contains($r['body'], 'Forbidden'), 'RE-1', "the Admin dashboard JSON refresh passes the gate (HTTP {$r['status']})");
    expectDenied('AC-02.10', 'Officer (has report.view) opens the Admin dashboard (RE-1)', ['user' => U_OFFICER] + $adminDash);
    expectDenied('AC-02.10', 'Officer opens the Admin dashboard page (RE-1)', ['user' => U_OFFICER, 'path' => 'modules/payment/pages/accounting_admin/dashboard.php']);
    expectDenied('AC-02.09', 'MIS Admin exports the accounting collection report', ['user' => U_MIS, 'path' => 'modules/payment/api/export-accounting-collections.php']);
    expectDenied('5.5', 'Cashier opens the Admin dashboard', ['user' => U_CASHIER_A] + $adminDash);

    // AC-02.08: the old dashboard gate path. A stray billing.bulk.approve grant no longer opens anything.
    $c = FX_CORE;
    server()->exec("INSERT INTO `$c`.role_permissions (role_key, module_key, granted) VALUES ('accounting_admin', 'report.admin_dashboard.view', 0),
        ('accounting_admin', 'billing.bulk.approve', 1), ('accounting_admin', 'payment.managed_bulk_approve', 1),
        ('accounting_officer', 'billing.bulk.approve', 1), ('accounting_officer', 'report.admin_dashboard.view', 1)");
    expectDenied('AC-02.08', 'Admin with report.admin_dashboard.view revoked + stray billing.bulk.approve row', ['user' => U_ADMIN] + $adminDash);
    expectDenied('AC-02.10', 'Officer with stray billing.bulk.approve and report.admin_dashboard.view rows', ['user' => U_OFFICER] + $adminDash);
    server()->exec("DELETE FROM `$c`.role_permissions WHERE module_key IN ('billing.bulk.approve', 'payment.managed_bulk_approve')
        OR (module_key = 'report.admin_dashboard.view' AND role_key IN ('accounting_admin', 'accounting_officer'))");
    expectAllowed('AC-02.04', 'Accounting Admin opens the Admin dashboard again after the revocation row is gone', ['user' => U_ADMIN] + $adminPage);

    // ------------------------------------------------------------ 5.6 Technical administration, AC-02.12
    expectAllowed('5.6', 'MIS Admin reads the MIS overview API', ['user' => U_MIS, 'path' => 'modules/payment/api/mis_admin/overview.php', 'accept' => 'application/json']);
    expectDenied('5.6', 'Accounting Admin reads the MIS overview API', ['user' => U_ADMIN, 'path' => 'modules/payment/api/mis_admin/overview.php', 'accept' => 'application/json']);
    expectDenied('5.6', 'Accounting Admin POSTs a Payment user role change', ['user' => U_ADMIN, 'method' => 'POST', 'csrf' => true, 'accept' => 'application/json',
        'path' => 'modules/payment/api/mis_admin/payment-users.php', 'json' => ['action' => 'assign_role', 'user_id' => U_CASHIER_A, 'role_key' => 'accounting_admin']], [403], true);
    foreach (['accounting_admin', 'accounting_officer', 'cashier'] as $financialRole) {
        $r = expectDenied('AC-02.12', "MIS Admin assigns itself $financialRole (assign_role)", ['user' => U_MIS, 'method' => 'POST', 'csrf' => true, 'accept' => 'application/json',
            'path' => 'modules/payment/api/mis_admin/payment-users.php', 'json' => ['action' => 'assign_role', 'user_id' => U_MIS, 'role_key' => $financialRole]], [403, 422], true);
        apiCheck(q('SELECT role_key FROM `' . FX_CORE . '`.users WHERE id = ?', [U_MIS])[0]['role_key'] === 'mis_admin', 'AC-02.12', "MIS Admin still holds mis_admin after trying $financialRole");
    }
    expectDenied('AC-02.12', 'MIS Admin changes its own role through update_personnel', ['user' => U_MIS, 'method' => 'POST', 'csrf' => true, 'accept' => 'application/json',
        'path' => 'modules/payment/api/mis_admin/payment-users.php', 'json' => ['action' => 'update_personnel', 'user_id' => U_MIS, 'role_key' => 'cashier']], [403, 422], true);

    // ------------------------------------------------------------ AC-02.05: permission store unreachable
    expectDenied('AC-02.05', 'Admin dashboard when role_permissions cannot be read', ['user' => U_ADMIN, 'coreDb' => FX_NOSTORE] + $adminDash);
    expectDenied('AC-02.05', 'Cashier dashboard data when role_permissions cannot be read', ['user' => U_CASHIER_A, 'coreDb' => FX_NOSTORE, 'path' => 'modules/payment/api/cashier-dashboard-data.php', 'accept' => 'application/json']);
    expectDenied('AC-02.05', 'Admin dashboard when the Core server is unreachable', ['user' => U_ADMIN, 'corePort' => 1] + $adminDash, [403, 503]);

    // ------------------------------------------------------------ AC-02.06: Core superadmin / sms_admin
    foreach ([U_SUPER => 'superadmin', U_SMS => 'sms_admin'] as $id => $role) {
        expectDenied('AC-02.06', "$role opens the Admin dashboard", ['user' => $id] + $adminDash, [302, 401, 403]);
        expectDenied('AC-02.06', "$role reads cashier dashboard data", ['user' => $id, 'path' => 'modules/payment/api/cashier-dashboard-data.php', 'accept' => 'application/json'], [302, 401, 403]);
        expectDenied('AC-02.06', "$role reads the MIS overview API", ['user' => $id, 'path' => 'modules/payment/api/mis_admin/overview.php', 'accept' => 'application/json'], [302, 401, 403]);
        expectDenied('AC-02.06', "$role POSTs a walk-in collection", ['user' => $id, 'method' => 'POST', 'path' => 'modules/payment/pages/cashier/payment-collection-portal.php', 'form' => $walkin], [302, 401, 403]);
        expectDenied('AC-02.06', "$role POSTs a Payment user role change", ['user' => $id, 'method' => 'POST', 'csrf' => true, 'accept' => 'application/json',
            'path' => 'modules/payment/api/mis_admin/payment-users.php', 'json' => ['action' => 'assign_role', 'user_id' => U_CASHIER_A, 'role_key' => 'accounting_admin']], [302, 401, 403]);
    }

    // ------------------------------------------------------------ AC-02.07: cashier A never receives cashier B's rows
    $json = json_decode($dash['body'], true);
    apiCheck(is_array($json) && !str_contains($dash['body'], '7777') && !str_contains($dash['body'], '450'), 'AC-02.07', 'cashier A dashboard data holds no cashier B amount');
    $page = expectAllowed('AC-02.07', 'Cashier A opens own transaction history page', ['user' => U_CASHIER_A, 'path' => 'modules/payment/pages/cashier/walk-in-transaction-history.php']);
    apiCheck(str_contains($page['body'], 'RBACEV-A-'), 'AC-02.07', 'cashier A history shows cashier A rows');
    apiCheck(!str_contains($page['body'], 'RBACEV-B-'), 'AC-02.07', 'cashier A history shows no cashier B row');
    foreach (['modules/payment/api/export-cashier-history.php' => 'cashier history export', 'modules/payment/api/export-history.php' => 'payment history export (cashier mode)'] as $path => $what) {
        $r = expectAllowed('AC-02.07', "Cashier A downloads the $what", ['user' => U_CASHIER_A, 'path' => $path]);
        $text = xlsxText($r['body']);
        apiCheck(str_contains($text, 'RBACEV-A-'), 'AC-02.07', "$what holds cashier A rows");
        apiCheck(!str_contains($text, 'RBACEV-B-'), 'AC-02.07', "$what holds no cashier B row");
        $r = expectAllowed('AC-02.07', "Cashier B downloads the $what", ['user' => U_CASHIER_B, 'path' => $path]);
        $text = xlsxText($r['body']);
        apiCheck(str_contains($text, 'RBACEV-B-') && !str_contains($text, 'RBACEV-A-'), 'AC-02.07', "$what for cashier B holds only cashier B rows");
    }
    $page = expectAllowed('AC-02.07', 'Cashier B opens own transaction history page', ['user' => U_CASHIER_B, 'path' => 'modules/payment/pages/cashier/walk-in-transaction-history.php']);
    apiCheck(str_contains($page['body'], 'RBACEV-B-') && !str_contains($page['body'], 'RBACEV-A-'), 'AC-02.07', 'cashier B history shows only cashier B rows');
} catch (Throwable $e) {
    $failures[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine();
} finally {
    try {
        dropFixtures();
    } catch (Throwable $e) {
        $failures[] = 'fixture clean-up failed: ' . $e->getMessage();
    }
    if (is_dir($sessionDir)) {
        foreach (glob($sessionDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
        @rmdir($sessionDir);
    }
}

foreach ($log as $line) echo "  $line\n";
echo "NOT APPLICABLE: AC-02.11 (a second Accounting Officer confirms reversals and refunds): reversals and refunds are not built (SPEC-21, SPEC-30). Not counted.\n";
foreach ($audited as $a) echo "RB-7 audited: $a\n";
foreach ($findings as $f) echo "FINDING: $f\n";
if ($failures !== []) {
    foreach ($failures as $f) echo "FAIL: $f\n";
    echo 'FAIL: ' . count($failures) . " of $checks SPEC-02 API checks failed.\n";
    exit(1);
}
ksort($byAc);
foreach ($byAc as $ac => $n) echo "  $ac: $n checks\n";
printf("PASS: %d SPEC-02 API checks on %s (php-cgi, fixture DBs dropped); RB-7: %d audited, %d FINDING(S); AC-02.11 NOT APPLICABLE.\n",
    $checks, (string) $identity, count($audited), count($findings));
exit(0);
