<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');

require_once __DIR__ . '/../modules/payment/includes/PaymentStaffActivityService.php';
require_once __DIR__ . '/../modules/payment/includes/PaymentSecurityMonitoringService.php';

$checks = 0;
function staffCheck(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) throw new RuntimeException($message);
}
function staffThrows(callable $call): bool
{
    try { $call(); return false; } catch (InvalidArgumentException) { return true; }
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, full_name TEXT, username TEXT, email TEXT, role_key TEXT, status TEXT,
    failed_login_attempts INTEGER, locked_until TEXT)');
$pdo->exec('CREATE TABLE activity_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, user_name TEXT, role_key TEXT, action TEXT,
    module_key TEXT, entity_type TEXT, entity_id INTEGER, detail TEXT, before_state TEXT, after_state TEXT,
    correlation_id TEXT, ip_address TEXT, user_agent TEXT, created_at TEXT)');
$addUser = $pdo->prepare('INSERT INTO users VALUES (?, ?, ?, ?, ?, ?, 0, NULL)');
foreach ([
    [1, 'Mis One', 'mis1', 'm@example.test', 'mis_admin', 'active'],
    [2, 'Cash One', 'cash1', 'c@example.test', 'cashier', 'active'],
    [3, 'Officer One', 'off1', 'o@example.test', 'accounting_officer', 'active'],
    [4, 'Admin Idle', 'adm1', 'a@example.test', 'accounting_admin', 'inactive'],
    [5, 'Student One', 's1', 's@example.test', 'student', 'active'],
] as $user) $addUser->execute($user);

$now = new DateTimeImmutable('2026-11-03 12:00:00', new DateTimeZone('Asia/Manila'));
$add = $pdo->prepare('INSERT INTO activity_logs (user_id,user_name,role_key,action,module_key,entity_type,entity_id,detail,before_state,after_state,correlation_id,ip_address,user_agent,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$log = static function (?int $id, ?string $name, ?string $role, string $action, string $at, string $ip = '203.0.113.5', string $detail = 'x', ?string $before = null, ?string $after = null) use ($add): void {
    $add->execute([$id, $name, $role, $action, 'payment', null, null, $detail, $before, $after, null, $ip, 'agent', $at]);
};

// Cashier: probing, failing, and exporting within 24 hours.
for ($i = 0; $i < 5; $i++) $log(2, 'Cash One', 'cashier', 'access_denied', "2026-11-03 10:0$i:00");
for ($i = 0; $i < 5; $i++) $log(2, 'Cash One', 'cashier', 'login_failed', "2026-11-03 09:0$i:00");
for ($i = 0; $i < 10; $i++) $log(2, 'Cash One', 'cashier', 'data_export', "2026-11-03 08:1$i:00");
$log(2, 'Cash One', 'cashier', 'process_walk_in_payment', '2026-11-03 11:00:00', '203.0.113.5', 'Paid =cmd|calc');
// Officer: off-hours action, below every other threshold.
for ($i = 0; $i < 4; $i++) $log(3, 'Officer One', 'accounting_officer', 'login_failed', "2026-11-03 09:2$i:00");
$log(3, 'Officer One', 'accounting_officer', 'verify_payment_concern', '2026-11-03 02:30:00');
// MIS: a privileged change whose stored state holds secrets.
$log(1, 'Mis One', 'mis_admin', 'PAYMENT_USER_ROLE_CHANGED', '2026-11-03 10:30:00', '203.0.113.9', 'key sk_live_ABCDEFGHIJ used',
    '{"role_key":"cashier","password_hash":"$2y$10$abcdefghijklmnopqrstuv"}', '{"role_key":"accounting_officer","nested":{"api_key":"SECRET","note":"whsec_ABCDEFGHIJ"},"sessions_revoked":true}');
// Student events must not trip the staff off-hours rule.
$log(5, 'Student One', 'student', 'login', '2026-11-03 01:00:00');
// Many accounts failing from one address.
$log(null, 'Unknown', null, 'login_failed', '2026-11-03 07:00:00', '198.51.100.7');
$log(3, 'Officer One', 'accounting_officer', 'login_failed', '2026-11-03 07:01:00', '198.51.100.7');
$log(2, 'Cash One', 'cashier', 'login_failed', '2026-11-03 07:02:00', '198.51.100.7');
// New address: seen on another address 20 days ago, on this one only today.
$log(3, 'Officer One', 'accounting_officer', 'login', '2026-10-14 08:00:00', '203.0.113.20');
$log(3, 'Officer One', 'accounting_officer', 'login', '2026-11-03 08:00:00', '203.0.113.21');
// Outside the alert window and the default dates.
for ($i = 0; $i < 8; $i++) $log(4, 'Admin Idle', 'accounting_admin', 'access_denied', '2026-10-01 10:00:00');

$service = new PaymentStaffActivityService($pdo, false, null, $now);
$data = $service->load([]);
$keys = array_column($data['alerts'], 'key');
$alertFor = static fn(array $alerts, string $key, string $name): array => array_values(array_filter($alerts, static fn(array $a): bool => $a['key'] === $key && str_contains($a['detail'], $name)));

staffCheck($data['filters']['date_from'] === '2026-10-28' && $data['filters']['date_to'] === '2026-11-03', 'Default range is the last 7 days');
staffCheck($alertFor($data['alerts'], 'repeated_access_denied', 'Cash One') !== [], 'Repeated access denied raises an alert');
staffCheck($data['alerts'][0]['severity'] === 'danger', 'Highest severity sorts first');
staffCheck($alertFor($data['alerts'], 'repeated_failed_sign_ins', 'Cash One') !== [], 'Repeated failed sign-ins raise an alert');
staffCheck($alertFor($data['alerts'], 'repeated_failed_sign_ins', 'Officer One') !== [], 'Failed sign-in threshold counts all five');
staffCheck($alertFor($data['alerts'], 'bulk_export', 'Cash One') !== [], 'Bulk exports raise an alert');
staffCheck($alertFor($data['alerts'], 'privileged_change', 'Mis One') !== [], 'The MIS Admin is watched too');
staffCheck($alertFor($data['alerts'], 'off_hours_activity', 'Officer One') !== [], 'Off-hours staff activity raises an alert');
staffCheck($alertFor($data['alerts'], 'off_hours_activity', 'Student One') === [], 'Students are outside the off-hours rule');
staffCheck($alertFor($data['alerts'], 'repeated_access_denied', 'Admin Idle') === [], 'Old events do not raise alerts');
staffCheck(!in_array('failures_from_one_ip', $keys, true) && !in_array('new_sign_in_address', $keys, true) && !in_array('many_sign_in_ips', $keys, true), 'Address alerts stay off while addresses are unreliable');
staffCheck($data['meta']['ip_reliable'] === false, 'The page is told addresses are unreliable');

$withIp = (new PaymentStaffActivityService($pdo, true, null, $now))->alerts();
$byKey = array_column($withIp, null, 'key');
staffCheck(isset($byKey['failures_from_one_ip']) && str_contains($byKey['failures_from_one_ip']['detail'], '198.51.100.7'), 'Failures across accounts from one address raise an alert');
$newAddress = $alertFor($withIp, 'new_sign_in_address', 'Officer One');
staffCheck($newAddress !== [] && str_contains($newAddress[0]['detail'], '203.0.113.21'), 'A new sign-in address raises an alert');
staffCheck($alertFor($withIp, 'new_sign_in_address', 'Student One') === [], 'A first-ever sign-in is not called a new address');

$staff = array_column($data['staff'], null, 'username');
staffCheck(count($data['staff']) === 4 && !isset($staff['s1']), 'Staff overview lists all four staff roles and no students');
staffCheck(isset($staff['adm1']) && $staff['adm1']['total'] === 0 && $staff['adm1']['last_at'] === null, 'Idle staff still appear, with old events outside the dates');
staffCheck($staff['cash1']['denied'] === 5 && $staff['cash1']['exports'] === 10 && $staff['cash1']['failed'] === 6 && $staff['cash1']['financial'] === 1, 'Staff counts are split by behavior');
staffCheck($staff['mis1']['total'] === 1, 'MIS Admin activity is counted');
staffCheck($data['summary']['denied'] === 5 && $data['summary']['staff'] === 4 && $data['summary']['active_staff'] === 3, 'Summary matches the overview');

$list = fn(array $filter): array => $service->events($service->validateFilters($filter));
staffCheck($list(['actor' => 2, 'category' => 'access'])['total'] === 5, 'Filter by person and category');
staffCheck($list(['role' => 'student'])['total'] === 1, 'Filter by role includes students');
staffCheck($list(['action' => 'data_export'])['total'] === 10, 'Filter by action');
staffCheck($list(['ip' => '198.51.100.7'])['total'] === 3, 'Filter by address');
staffCheck($list(['search' => 'cmd|calc'])['total'] === 1, 'Search reads the detail');
staffCheck($list(['search' => '100%'])['total'] === 0, 'Search treats % as text');
staffCheck($list(['date_from' => '2026-10-01', 'date_to' => '2026-10-01'])['total'] === 8, 'Filter by date');
staffCheck($list(['category' => 'integration'])['total'] === 0, 'An empty category returns nothing, not everything');
$paged = $list(['page_size' => 25, 'page' => 2]);
staffCheck($paged['page'] === 2 && count($paged['items']) === $paged['total'] - 25, 'Pages continue where the last ended');
$unknown = array_values(array_filter($list(['ip' => '198.51.100.7'])['items'], static fn(array $e): bool => $e['user_id'] === null));
staffCheck($unknown[0]['actor'] === 'Unknown' && $unknown[0]['outcome'] === 'Denied', 'Unknown sign-in attempts stay visible as denied');

foreach ([['bogus' => 1], ['role' => 'superadmin'], ['category' => 'x'], ['action' => "x' OR 1"], ['ip' => 'not-an-ip'], ['date_from' => '2026-13-01'],
    ['date_from' => '2026-11-03', 'date_to' => '2026-11-01'], ['date_from' => '2026-01-01', 'date_to' => '2026-11-03'], ['page_size' => 5000], ['page' => 0], ['actor' => -1]] as $bad) {
    staffCheck(staffThrows(static fn() => $service->validateFilters($bad)), 'Rejected filter: ' . json_encode($bad));
}

$mis = $list(['actor' => 1])['items'][0];
$json = json_encode($mis);
foreach (['$2y$10', 'SECRET', 'sk_live_', 'whsec_'] as $secret) staffCheck(!str_contains($json, $secret), "Record hides $secret");
staffCheck($mis['before']['password_hash'] === '[hidden]' && $mis['after']['nested']['api_key'] === '[hidden]', 'Sensitive fields are hidden at any depth');
staffCheck($mis['before']['role_key'] === 'cashier' && $mis['after']['sessions_revoked'] === true, 'Ordinary fields stay readable');

$rows = $service->exportRows($service->validateFilters(['search' => 'cmd|calc']));
staffCheck(count($rows) === 2 && $rows[0][0] === 'Date and time (UTC+8)', 'Export has a header and the filtered rows');
staffCheck(PaymentStaffActivityService::csvCell('=cmd') === "'=cmd" && PaymentStaffActivityService::csvCell('+1') === "'+1" && PaymentStaffActivityService::csvCell('-1') === "'-1" && PaymentStaffActivityService::csvCell('@x') === "'@x", 'Export cannot run formulas');
staffCheck(PaymentStaffActivityService::csvCell('Paid') === 'Paid', 'Ordinary text is untouched');

foreach (['login' => 'sign_in', 'authenticator_disabled' => 'sign_in', 'access_denied' => 'access', 'data_export' => 'export', 'PAYMENT_USER_ROLE_CHANGED' => 'personnel',
    'PAYMENT_ROLE_PERMISSIONS_UPDATED' => 'personnel', 'PAYMONGO_CREDENTIAL_ACCESSED' => 'integration', 'OCR_CONFIGURATION_UPDATED' => 'integration',
    'process_walk_in_payment' => 'financial', 'verify_payment_concern' => 'financial', 'managed_bulk_retry' => 'financial', 'fee_version_activated' => 'financial',
    'apply_scholarship' => 'financial', 'replace_active_price' => 'financial', 'PAYMONGO_LIVE_PAYMENT_SETTLED' => 'financial', 'receipt_viewed' => 'financial', 'view' => 'other'] as $action => $category) {
    staffCheck(PaymentStaffActivityService::category($action) === $category, "$action belongs to $category");
}

// Security Monitoring now shows events that were being written but not displayed.
$log(2, 'Cash One', 'cashier', 'account_locked', '2026-11-03 11:10:00');
$log(2, 'Cash One', 'cashier', 'session_revoked', '2026-11-03 11:20:00');
$monitor = new PaymentSecurityMonitoringService($pdo, $now);
$monitorFilters = $monitor->validateFilters([]);
$types = array_column($monitor->events($monitorFilters)['items'], 'event_type');
staffCheck(in_array('ACCOUNT_LOCKED', $types, true) && in_array('SESSION_REVOKED', $types, true), 'Monitoring lists blocked sign-ins and ended sessions');
$summary = $monitor->summary();
staffCheck($summary['recent_lockouts_24h'] === 1 && $summary['recent_session_revocations'] === 1, 'Monitoring counts them');

$root = dirname(__DIR__);
$read = static fn(string $file): string => (string) file_get_contents($root . '/' . $file);
$api = $read('modules/payment/api/mis_admin/staff-activity.php');
staffCheck(str_contains($api, "requirePaymentPermission('payment.security.view')") && str_contains($api, "!== 'mis_admin'"), 'API is limited to MIS Admin');
staffCheck(str_contains($api, "logActivity('data_export'"), 'Exporting the log is itself recorded');
staffCheck(!preg_match('/\b(UPDATE|DELETE)\b/', $read('modules/payment/includes/PaymentStaffActivityService.php')), 'The service never changes the log');
$page = $read('modules/payment/pages/mis_admin/staff-activity.php');
staffCheck(str_contains($page, "requirePaymentPermission('payment.security.view')"), 'Page is permission-gated');
staffCheck(str_contains($read('config/config.php'), "'slug' => 'mis_admin/staff-activity'"), 'Page is in the MIS menu');
foreach (['modules/payment/api/export-history.php', 'modules/payment/api/export-cashier-history.php', 'modules/payment/api/export-accounting-collections.php'] as $export) {
    staffCheck(str_contains($read($export), "'data_export'"), "$export is recorded");
}
staffCheck(str_contains($read('includes/authentication.php'), "smsLogAccessDenied('Permission '"), 'Permission refusals are recorded');
staffCheck(str_contains($read('includes/authentication.php'), "smsLogAccessDenied('Module '"), 'Module refusals are recorded');
staffCheck(str_contains($read('modules/payment/pages/cashier/print-receipt.php'), "smsLogAccessDenied('Another student receipt')"), 'Attempts on another person receipt are recorded');
staffCheck(str_contains($read('includes/authenticator-ui.php'), "'authenticator_disabled'"), 'Turning off the Authenticator has its own event');
staffCheck(preg_match('/if \(empty\(\$userFail\[\'locked\'\]\)\) \{\s+logActivity\(\'account_locked\'/', $read('includes/authentication.php')) === 1, 'One lockout is not logged twice');
$schema = $read('database/pms_core_schema.sql');
staffCheck(str_contains($schema, 'trg_activity_logs_no_update') && str_contains($schema, 'trg_activity_logs_no_delete'), 'The schema makes the log append-only');

echo "PASS payment-mis-staff-activity-regression ($checks checks)\n";
