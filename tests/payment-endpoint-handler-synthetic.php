<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !isset($argv[1])) throw new RuntimeException('CLI scenario required.');

$scenario = $argv[1];
$handlers = [
    'viewer' => 'modules/payment/api/accounting/view-receipt.php',
    'history' => 'modules/payment/api/export-history.php',
    'cashier_export' => 'modules/payment/api/export-cashier-history.php',
    'accounting_export' => 'modules/payment/api/export-accounting-collections.php',
    'bank' => 'modules/payment/api/accounting/import-bank-statement.php',
];
$allowed = [
    'viewer_allowed', 'viewer_post', 'viewer_bad_id', 'viewer_unauth', 'viewer_denied', 'viewer_missing', 'viewer_storage_down',
    'history_post', 'history_unauth', 'history_denied',
    'cashier_export_post', 'cashier_export_unauth', 'cashier_export_denied',
    'accounting_export_post', 'accounting_export_unauth', 'accounting_export_denied',
    'bank_method', 'bank_no_csrf', 'bank_no_file', 'bank_unauth', 'bank_denied',
];
if (!in_array($scenario, $allowed, true)) throw new RuntimeException('Unknown synthetic scenario.');
$kind = explode('_', $scenario, 2)[0];
if (str_starts_with($scenario, 'cashier_export_')) $kind = 'cashier_export';
if (str_starts_with($scenario, 'accounting_export_')) $kind = 'accounting_export';
$sourceRoot = dirname(__DIR__);
$root = sys_get_temp_dir() . '/payment-endpoint-handler-' . bin2hex(random_bytes(8));
$paths = [
    'config/config.php', 'includes/authentication.php', 'includes/security.php', 'includes/audit.php',
    'modules/payment/database/db_connect.php',
    'modules/payment/includes/PaymentReadOnlyEndpointRequest.php',
    'modules/payment/includes/PaymentBankImportError.php',
    'modules/payment/includes/PaymentSecurityService.php',
    'modules/payment/includes/ocr/PrivateReceiptStorageService.php',
    'modules/payment/includes/bank_recon/BankReconciliationService.php',
    'modules/payment/includes/PaymentHistoryService.php',
    'modules/payment/includes/PaymentExportSnapshot.php',
    'modules/payment/includes/SimpleXlsxWriter.php',
    'modules/payment/includes/CashierHistoryExportService.php',
    'modules/payment/includes/AccountingReportingPageService.php',
    'modules/payment/api/accounting/view-receipt.php',
    'modules/payment/api/accounting/import-bank-statement.php',
    'modules/payment/api/export-history.php',
    'modules/payment/api/export-cashier-history.php',
    'modules/payment/api/export-accounting-collections.php',
    'private/synthetic.bin',
];
register_shutdown_function(static function () use ($root, $paths): void {
    foreach ($paths as $path) @unlink($root . '/' . $path);
    foreach (['modules/payment/api/accounting','modules/payment/api','modules/payment/includes/bank_recon','modules/payment/includes/ocr','modules/payment/includes','modules/payment/database','modules/payment','modules','private','includes','config'] as $directory) @rmdir($root . '/' . $directory);
    $GLOBALS['synthetic_cleanup_result'] = @rmdir($root);
});
foreach ($paths as $path) {
    $directory = dirname($root . '/' . $path);
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('Could not create synthetic overlay.');
}
foreach (array_values($handlers) as $path) {
    if (!copy($sourceRoot . '/' . $path, $root . '/' . $path) || hash_file('sha256', $sourceRoot . '/' . $path) !== hash_file('sha256', $root . '/' . $path)) {
        throw new RuntimeException('Handler source copy failed verification.');
    }
}
$helper = 'modules/payment/includes/PaymentReadOnlyEndpointRequest.php';
if (!copy($sourceRoot . '/' . $helper, $root . '/' . $helper)) throw new RuntimeException('Request helper copy failed.');
file_put_contents($root . '/private/synthetic.bin', 'SAFE_SYNTHETIC_RECEIPT');
file_put_contents($root . '/config/config.php', <<<'PHP'
<?php
define('ROOT_PATH', dirname(__DIR__));
define('BASE_URL', 'http://127.0.0.1/synthetic-only');
PHP);
file_put_contents($root . '/includes/authentication.php', <<<'PHP'
<?php
function requireAuth(): void { if (!PAYMENT_TEST_AUTH) { http_response_code(401); exit('Authentication required.'); } }
function requirePaymentPermission(string $permission): void { if (!PAYMENT_TEST_ALLOW) { http_response_code(403); exit('Access denied.'); } }
function getCurrentUserRoleKey(): string { return 'accounting_admin'; }
function getCurrentUserId(): int { return 300; }
PHP);
file_put_contents($root . '/includes/security.php', <<<'PHP'
<?php
function verifyCsrfToken($token): bool { return PAYMENT_TEST_CSRF && $token === 'synthetic-csrf'; }
PHP);
file_put_contents($root . '/includes/audit.php', <<<'PHP'
<?php
function logActivity(...$args): void { $GLOBALS['synthetic_audit_count']++; }
PHP);
file_put_contents($root . '/modules/payment/includes/PaymentSecurityService.php', <<<'PHP'
<?php
class PaymentSecurityService {
    public function __construct($pdo) {}
    public function ensurePaymentAccess(...$args): bool { if (!PAYMENT_TEST_ALLOW) { http_response_code(403); exit('Access denied.'); } return true; }
}
PHP);
file_put_contents($root . '/modules/payment/includes/ocr/PrivateReceiptStorageService.php', <<<'PHP'
<?php
class ReceiptStorageException extends Exception {}
class PrivateReceiptStorageService {
    public function resolve(string $path): array {
        if ($path === 'unavailable') throw new ReceiptStorageException('RECEIPT_UNAVAILABLE');
        return ['path' => ROOT_PATH . '/private/synthetic.bin', 'mime' => 'application/octet-stream', 'extension' => 'bin'];
    }
}
PHP);
file_put_contents($root . '/modules/payment/database/db_connect.php', <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE payment_concerns (concern_id INTEGER PRIMARY KEY, receipt_path TEXT)');
$path = PAYMENT_TEST_SCENARIO === 'viewer_missing' ? '' : (PAYMENT_TEST_SCENARIO === 'viewer_storage_down' ? 'unavailable' : 'synthetic');
$stmt = $pdo->prepare('INSERT INTO payment_concerns VALUES (1, ?)');
$stmt->execute([$path]);
$pdo->exec('CREATE TABLE cashier_receipt_print_events (receipt_print_event_id INTEGER PRIMARY KEY, record_type TEXT)');
PHP);
foreach (['PaymentBankImportError.php','bank_recon/BankReconciliationService.php','PaymentHistoryService.php','PaymentExportSnapshot.php','SimpleXlsxWriter.php','CashierHistoryExportService.php','AccountingReportingPageService.php'] as $path) {
    file_put_contents($root . '/modules/payment/includes/' . $path, "<?php\n");
}

define('PAYMENT_TEST_SCENARIO', $scenario);
define('PAYMENT_TEST_AUTH', !str_ends_with($scenario, '_unauth'));
define('PAYMENT_TEST_ALLOW', !str_ends_with($scenario, '_denied'));
define('PAYMENT_TEST_CSRF', $scenario !== 'bank_no_csrf');
$GLOBALS['synthetic_audit_count'] = 0;
$_SERVER['REQUEST_METHOD'] = str_ends_with($scenario, '_post') || ($kind === 'bank' && $scenario !== 'bank_method') ? 'POST' : 'GET';
$_GET = ['concern_id' => $scenario === 'viewer_bad_id' ? ['1'] : '1'];
$_POST = ['csrf_token' => 'synthetic-csrf'];
$_FILES = [];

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
        'receipt_payload' => str_contains($body, 'SAFE_SYNTHETIC_RECEIPT'),
        'safe_response' => !str_contains($body, 'SQLSTATE') && !str_contains($body, $root),
    ];
    $result['cleanup'] = $GLOBALS['synthetic_cleanup_result'] ?? false;
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
});
require $root . '/' . $handlers[$kind];
