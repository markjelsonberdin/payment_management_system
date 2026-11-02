<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');

require_once __DIR__ . '/../modules/payment/includes/PaymentSecurityMonitoringService.php';

$checks = 0;
function behaviorCheck(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) throw new RuntimeException($message);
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
$add = $pdo->prepare('INSERT INTO activity_logs (user_id,user_name,role_key,action,module_key,entity_id,detail,ip_address,created_at) VALUES (?,?,?,?,?,?,?,?,?)');
$log = static function (?int $id, ?string $name, ?string $role, string $action, string $at, string $ip = '203.0.113.5', string $detail = 'x', ?int $entity = null) use ($add): void {
    $add->execute([$id, $name, $role, $action, 'payment', $entity, $detail, $ip, $at]);
};

// Cashier: probing, failing, and exporting during office hours.
for ($i = 0; $i < 5; $i++) $log(2, 'Cash One', 'cashier', 'access_denied', "2026-11-03 10:0$i:00");
for ($i = 0; $i < 5; $i++) $log(2, 'Cash One', 'cashier', 'login_failed', "2026-11-03 09:0$i:00");
for ($i = 0; $i < 10; $i++) $log(2, 'Cash One', 'cashier', 'data_export', "2026-11-03 08:1$i:00");
// A financial action whose record id must not be mistaken for a user id.
$log(2, 'Cash One', 'cashier', 'process_cash_school_sale', '2026-11-03 11:00:00', '203.0.113.5', 'Sold items', 3);
$log(2, 'Cash One', 'cashier', 'student_record_viewed', '2026-11-03 11:10:00', '203.0.113.5', 'Fees and remaining balance: S230115569');
// Office hour edges: 8:00 AM and 5:59 PM are inside; 7:59 AM and 6:00 PM are outside.
$log(4, 'Admin Idle', 'accounting_admin', 'student_record_viewed', '2026-11-03 08:00:00');
$log(4, 'Admin Idle', 'accounting_admin', 'student_record_viewed', '2026-11-02 17:59:00');
$log(3, 'Officer One', 'accounting_officer', 'verify_payment_concern', '2026-11-03 07:59:00');
$log(1, 'Mis One', 'mis_admin', 'view', '2026-11-02 18:00:00');
// MIS: a change that targets a staff account, plus a logged secret and a logged address.
$log(1, 'Mis One', 'mis_admin', 'PAYMENT_USER_ROLE_CHANGED', '2026-11-03 10:30:00', '203.0.113.9', 'x', 3);
$log(1, 'Mis One', 'mis_admin', 'PAYMONGO_CONNECTION_TESTED', '2026-11-03 10:40:00', '203.0.113.9', 'key sk_live_ABCDEFGHIJ from 203.0.113.9');
// Students are never reported, whatever they do.
for ($i = 0; $i < 6; $i++) $log(5, 'Student One', 'student', 'access_denied', '2026-11-03 01:0' . $i . ':00');
// Failures from one address across accounts.
$log(null, 'Unknown', null, 'login_failed', '2026-11-03 07:00:00', '198.51.100.7');
$log(3, 'Officer One', 'accounting_officer', 'login_failed', '2026-11-03 07:01:00', '198.51.100.7');
$log(2, 'Cash One', 'cashier', 'login_failed', '2026-11-03 07:02:00', '198.51.100.7');
// New address: seen elsewhere 20 days ago, on this one only today.
$log(3, 'Officer One', 'accounting_officer', 'login', '2026-10-14 08:00:00', '203.0.113.20');
$log(3, 'Officer One', 'accounting_officer', 'login', '2026-11-03 08:30:00', '203.0.113.21');
// Too old to raise alerts.
for ($i = 0; $i < 8; $i++) $log(4, 'Admin Idle', 'accounting_admin', 'access_denied', '2026-10-01 10:00:00');

$service = new PaymentSecurityMonitoringService($pdo, $now);
$data = $service->load([]);
$alerts = $data['behavior_alerts'];
$alertFor = static fn(array $list, string $key, string $name): array => array_values(array_filter($list, static fn(array $a): bool => $a['key'] === $key && str_contains($a['detail'], $name)));

behaviorCheck($alertFor($alerts, 'repeated_access_denied', 'Cash One') !== [], 'Repeated access denied raises an alert');
behaviorCheck($alerts[0]['severity'] === 'danger', 'Highest severity sorts first');
behaviorCheck($alertFor($alerts, 'repeated_failed_sign_ins', 'Cash One') !== [], 'Repeated failed sign-ins raise an alert');
behaviorCheck($alertFor($alerts, 'bulk_export', 'Cash One') !== [], 'Many exports raise an alert');
behaviorCheck($alertFor($alerts, 'security_change', 'Mis One') !== [], 'The MIS Admin is watched too');
behaviorCheck($alertFor($alerts, 'repeated_access_denied', 'Student One') === [], 'Students are not reported');
behaviorCheck($alertFor($alerts, 'repeated_access_denied', 'Admin Idle') === [], 'Old events do not raise alerts');

behaviorCheck(PaymentSecurityMonitoringService::OFFICE_HOUR_START === 8 && PaymentSecurityMonitoringService::OFFICE_HOUR_END === 18, 'Office hours are 8 AM to 6 PM');
behaviorCheck($alertFor($alerts, 'off_hours_activity', 'Admin Idle') === [], '8:00 AM and 5:59 PM are inside office hours');
behaviorCheck($alertFor($alerts, 'off_hours_activity', 'Officer One') !== [], '7:59 AM is outside office hours');
behaviorCheck($alertFor($alerts, 'off_hours_activity', 'Mis One') !== [], '6:00 PM is outside office hours');
behaviorCheck($alertFor($alerts, 'off_hours_activity', 'Cash One') === [], 'Failed sign-ins alone are not off-hours activity');

$keys = array_column($alerts, 'key');
behaviorCheck(array_intersect($keys, ['failures_from_one_ip', 'new_sign_in_address', 'many_sign_in_ips']) === [], 'Address alerts stay off while addresses are unreliable');
behaviorCheck($data['meta']['ip_reliable'] === false, 'The page is told addresses are unreliable');
$withIp = (new PaymentSecurityMonitoringService($pdo, $now, true))->behaviorAlerts();
$byKey = array_column($withIp, null, 'key');
behaviorCheck(isset($byKey['failures_from_one_ip']), 'Failures across accounts from one address raise an alert');
behaviorCheck(str_contains($byKey['failures_from_one_ip']['detail'], '198.51.*.*'), 'The address alert names a masked address');
behaviorCheck($alertFor($withIp, 'new_sign_in_address', 'Officer One') !== [], 'A new sign-in address raises an alert');

// Masking
behaviorCheck(smsMaskIp('203.0.113.45') === '203.0.*.*', 'IPv4 is masked');
behaviorCheck(smsMaskIp('2001:db8:85a3::8a2e:370:7334') === '2001:db8:*:*', 'IPv6 is masked');
behaviorCheck(smsMaskIp('not-an-ip') === null && smsMaskIp(null) === null && smsMaskIp('') === null, 'Anything else shows nothing');
$everything = $service->events($service->validateFilters(['page_size' => 100]));
$encoded = json_encode([$data, $everything, $withIp], JSON_THROW_ON_ERROR);
foreach (['203.0.113', '198.51.100'] as $fullAddress) behaviorCheck(!str_contains($encoded, $fullAddress), "Response hides $fullAddress");
behaviorCheck(!str_contains($encoded, 'sk_live_'), 'Logged secrets are hidden');
behaviorCheck(str_contains($encoded, '203.0.*.*'), 'Masked addresses are returned');

// One repository for what staff did
$list = static fn(array $filter): array => $service->events($service->validateFilters($filter));
behaviorCheck($list(['event_type' => 'ACCESS_DENIED', 'target_user' => 2])['total'] === 5, 'Filter by person and event');
behaviorCheck($list(['event_type' => 'DATA_EXPORT'])['total'] === 10, 'Exports are listed');
$views = $list(['event_type' => 'STUDENT_RECORD_VIEWED', 'target_user' => 2]);
behaviorCheck($views['total'] === 1 && $views['items'][0]['event'] === 'Student record opened', 'Student record views are listed');
behaviorCheck(str_contains((string) $views['items'][0]['detail'], 'S230115569'), 'The view names which student');
behaviorCheck($list(['event_type' => 'ACCESS_DENIED', 'target_user' => 5])['total'] === 0, 'Students are not listed');
$sale = $list(['event_type' => 'STAFF_ACTION', 'target_user' => 2]);
behaviorCheck($sale['total'] === 1 && $sale['items'][0]['target'] === 'Cash One' && $sale['items'][0]['result'] === 'RECORDED', 'Other actions belong to who did them, not to a record id');
behaviorCheck($list(['event_type' => 'STAFF_ACTION', 'target_user' => 3])['total'] === 1, 'A record id is not read as a user id');
behaviorCheck($list(['event_type' => 'STAFF_ACTION', 'result' => 'denied'])['total'] === 0, 'An outcome filter leaves out actions with no outcome');
behaviorCheck($list(['event_type' => 'PAYMENT_USER_ROLE_CHANGED', 'target_user' => 3])['total'] === 1, 'Account changes still belong to the changed account');
behaviorCheck($list(['event_type' => 'LOGIN_FAILED', 'result' => 'denied', 'target_user' => 2])['total'] === 6, 'Existing security filters still work');

$byName = array_column($data['personnel']['items'], null, 'username');
behaviorCheck(str_starts_with((string) $byName['off1']['last_security_activity'], '2026-11-03 10:30'), 'Last activity includes changes to the account');
behaviorCheck(str_starts_with((string) $byName['cash1']['last_security_activity'], '2026-11-03 11:10'), 'Last activity includes what staff did');
behaviorCheck(!isset($byName['mis1']), 'The accounts table still lists managed personnel only');
behaviorCheck(count($data['meta']['personnel_options']) === 4, 'The personnel filter offers all staff and no students');

$root = dirname(__DIR__);
$read = static fn(string $file): string => (string) file_get_contents($root . '/' . $file);
foreach (['modules/payment/pages/mis_admin/staff-activity.php', 'modules/payment/api/mis_admin/staff-activity.php', 'modules/payment/includes/PaymentStaffActivityService.php'] as $gone) {
    behaviorCheck(!is_file($root . '/' . $gone), "$gone stays removed");
}
foreach (['config/config.php', 'includes/nav-icons.php', 'modules/payment/pages/mis_admin/overview.php', 'modules/payment/pages/mis_admin/security-monitoring.php'] as $file) {
    behaviorCheck(!str_contains($read($file), 'staff-activity'), "$file has no Staff Activity link");
}
behaviorCheck(str_contains($read('account/module-security.php'), 'smsMaskIp('), 'Security Settings masks addresses');
behaviorCheck(!str_contains($read('modules/payment/assets/js/accounting-user-management.js'), 'last_login_ip'), 'Payment Users shows no address');
foreach ([
    'modules/payment/api/fetch_collection_billing.php', 'modules/payment/api/fetch_unpaid_billing.php',
    'modules/payment/api/accounting/managed-assessment.php', 'modules/payment/pages/accounting/student-billing-invoicing.php',
    'modules/payment/pages/accounting/payment-history-ledger-system.php', 'modules/payment/pages/cashier/walk-in-transaction-history.php',
] as $file) {
    behaviorCheck(str_contains($read($file), 'smsLogStudentRecordView('), "$file records student views");
}
foreach (['modules/payment/api/export-history.php', 'modules/payment/api/export-cashier-history.php', 'modules/payment/api/export-accounting-collections.php'] as $export) {
    behaviorCheck(str_contains($read($export), "'data_export'"), "$export is recorded");
}
behaviorCheck(str_contains($read('includes/authentication.php'), "smsLogAccessDenied('Permission '"), 'Permission refusals are recorded');
behaviorCheck(str_contains($read('includes/authentication.php'), "smsLogAccessDenied('Module '"), 'Module refusals are recorded');
behaviorCheck(str_contains($read('modules/payment/pages/cashier/print-receipt.php'), "smsLogAccessDenied('Another student receipt')"), 'Attempts on another person receipt are recorded');
behaviorCheck(str_contains($read('includes/authenticator-ui.php'), "'authenticator_disabled'"), 'Turning off the Authenticator has its own event');
behaviorCheck(preg_match('/if \(empty\(\$userFail\[\'locked\'\]\)\) \{\s+logActivity\(\'account_locked\'/', $read('includes/authentication.php')) === 1, 'One lockout is not logged twice');
$schema = $read('database/pms_core_schema.sql');
behaviorCheck(str_contains($schema, 'trg_activity_logs_no_update') && str_contains($schema, 'trg_activity_logs_no_delete'), 'The schema makes the log append-only');
behaviorCheck(!preg_match('/\b(UPDATE|DELETE) +(FROM +)?activity_logs/i', $read('modules/payment/includes/PaymentSecurityMonitoringService.php')), 'The service never changes the log');

echo "PASS payment-mis-behavior-monitoring-regression ($checks checks)\n";
