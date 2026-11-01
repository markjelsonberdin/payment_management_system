<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !isset($argv[1])) throw new RuntimeException('CLI scenario required.');

$scenario = $argv[1];
$allowed = ['normal', 'refresh', 'prefetch', 'prefetch_existing', 'unauth', 'method_post', 'bad_id', 'cashier_other', 'student_own', 'student_other', 'staff_denied'];
if (!in_array($scenario, $allowed, true)) throw new RuntimeException('Unknown synthetic scenario.');
$sourceRoot = dirname(__DIR__);
$root = sys_get_temp_dir() . '/payment-receipt-handler-' . bin2hex(random_bytes(8));
$paths = [
    'config/config.php', 'includes/authentication.php', 'includes/audit.php',
    'modules/payment/includes/PaymentReadOnlyEndpointRequest.php',
    'modules/payment/includes/PaymentReceiptRequestIntent.php',
    'modules/payment/database/db_connect.php',
    'modules/payment/pages/cashier/print-receipt.php',
];
register_shutdown_function(static function () use ($root, $paths): void {
    foreach ($paths as $path) @unlink($root . '/' . $path);
    foreach (['modules/payment/pages/cashier','modules/payment/pages','modules/payment/includes','modules/payment/database','modules/payment','modules','includes','config'] as $directory) @rmdir($root . '/' . $directory);
    $GLOBALS['synthetic_cleanup_result'] = @rmdir($root);
});
foreach ($paths as $path) {
    $directory = dirname($root . '/' . $path);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('Could not create synthetic overlay.');
}
$copy = static function (string $path) use ($root, $sourceRoot): void {
    if (!copy($sourceRoot . '/' . $path, $root . '/' . $path) || hash_file('sha256', $sourceRoot . '/' . $path) !== hash_file('sha256', $root . '/' . $path)) {
        throw new RuntimeException('Handler source copy failed verification.');
    }
};
$copy('modules/payment/pages/cashier/print-receipt.php');
$copy('modules/payment/includes/PaymentReadOnlyEndpointRequest.php');
$copy('modules/payment/includes/PaymentReceiptRequestIntent.php');

file_put_contents($root . '/config/config.php', <<<'PHP'
<?php
define('ROOT_PATH', dirname(__DIR__));
define('BASE_URL', 'http://127.0.0.1/synthetic-only');
PHP);
file_put_contents($root . '/includes/authentication.php', <<<'PHP'
<?php
function requireAuth(): void { if (PAYMENT_TEST_AUTH === false) { http_response_code(401); exit('Authentication required.'); } }
function getCurrentUserRoleKey(): string { return PAYMENT_TEST_ROLE; }
function getCurrentUserId(): int { return PAYMENT_TEST_USER; }
function paymentEffectivePermission(string $role, string $permission): bool { return PAYMENT_TEST_ALLOW && $permission === 'ledger.view'; }
function db(): false { return false; }
PHP);
file_put_contents($root . '/includes/audit.php', <<<'PHP'
<?php
function logActivity(...$args): void { $GLOBALS['synthetic_audit_count']++; }
PHP);
file_put_contents($root . '/modules/payment/database/db_connect.php', <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE payments (payment_id INTEGER PRIMARY KEY, student_id INTEGER, verified_by INTEGER, receipt_number TEXT, reference_number TEXT, amount REAL, cash_received REAL, change_amount REAL, payment_date TEXT, verified_at TEXT, remarks TEXT, payment_status TEXT, transaction_type TEXT, payment_channel TEXT, billing_id INTEGER)');
$pdo->exec('CREATE TABLE students (student_id INTEGER PRIMARY KEY, user_id INTEGER, student_number TEXT, full_name TEXT, course TEXT, year_level TEXT)');
$pdo->exec('CREATE TABLE billing (billing_id INTEGER PRIMARY KEY, academic_year TEXT, semester TEXT)');
$pdo->exec('CREATE TABLE payment_allocations (allocation_id INTEGER PRIMARY KEY, payment_id INTEGER, billing_item_id INTEGER, allocated_amount REAL, allocated_at TEXT)');
$pdo->exec('CREATE TABLE billing_items (billing_item_id INTEGER PRIMARY KEY, fee_name TEXT)');
$pdo->exec('CREATE TABLE cashier_receipt_print_events (receipt_print_event_id INTEGER PRIMARY KEY AUTOINCREMENT, record_type TEXT, record_id INTEGER, rendered_by INTEGER, rendered_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$pdo->exec("INSERT INTO students VALUES (1,200,'SYN-001','Synthetic Student','Test Course','1')");
$pdo->exec("INSERT INTO payments VALUES (1,1,100,'SYN-OR-001','SYN-REF-001',25,25,0,'2026-11-01','2026-11-01 12:00:00','','Verified','Walk-in','Cash',NULL)");
if (PAYMENT_TEST_PRIOR_EVENT) $pdo->exec("INSERT INTO cashier_receipt_print_events(record_type,record_id,rendered_by) VALUES ('payment',1,100)");
PHP);

$roles = [
    'student_own' => ['student', 200, false], 'student_other' => ['student', 201, false],
    'cashier_other' => ['cashier', 101, false], 'staff_denied' => ['accounting_officer', 300, false],
];
[$role, $user, $permission] = $roles[$scenario] ?? ['cashier', 100, false];
define('PAYMENT_TEST_ROLE', $role);
define('PAYMENT_TEST_USER', $user);
define('PAYMENT_TEST_ALLOW', $permission);
define('PAYMENT_TEST_AUTH', $scenario !== 'unauth');
define('PAYMENT_TEST_PRIOR_EVENT', in_array($scenario, ['refresh', 'prefetch_existing'], true));
$GLOBALS['synthetic_audit_count'] = 0;
$_SERVER['REQUEST_METHOD'] = $scenario === 'method_post' ? 'POST' : 'GET';
$_GET = ['payment_id' => $scenario === 'bad_id' ? ['1'] : '1'];
if (in_array($scenario, ['prefetch', 'prefetch_existing'], true)) $_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';

http_response_code(200);
ob_start();
register_shutdown_function(static function () use ($root, $paths, $scenario): void {
    $body = (string) ob_get_contents();
    ob_end_clean();
    $pdo = $GLOBALS['pdo'] ?? null;
    $events = $pdo instanceof PDO ? (int) $pdo->query('SELECT COUNT(*) FROM cashier_receipt_print_events')->fetchColumn() : 0;
    $result = [
        'scenario' => $scenario,
        'status' => http_response_code(),
        'events' => $events,
        'audits' => $GLOBALS['synthetic_audit_count'],
        'receipt_html' => str_contains($body, '<h2>PAYMENT RECEIPT</h2>'),
        'reprint' => str_contains($body, 'REPRINT'),
    ];
    $result['cleanup'] = $GLOBALS['synthetic_cleanup_result'] ?? false;
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
});
require $root . '/modules/payment/pages/cashier/print-receipt.php';
