<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('This regression requires CLI execution.');

$sessionDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.sms2-hardening-' . bin2hex(random_bytes(8));
if (!mkdir($sessionDirectory, 0700)) throw new RuntimeException('Unable to create isolated test session directory.');
session_save_path($sessionDirectory);

require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';

$checks = 0;
function hardeningCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
}

try {
    foreach (['mis_admin', 'accounting_admin', 'accounting_officer', 'cashier', 'MIS Admin', 'Accounting Officer'] as $role) {
        hardeningCheck(smsIsPaymentStaffRole($role), "$role must be Payment staff");
    }
    foreach (['superadmin', 'admin', 'sms_admin', 'student', 'registrar', 'finance', ''] as $role) {
        hardeningCheck(!smsIsPaymentStaffRole($role), "$role must not be Payment staff");
        hardeningCheck(smsAllowedModuleKeysForRole($role) === [], "$role must have no modules");
    }

    $_SESSION = ['user_id' => 7, 'user_role_key' => 'student'];
    hardeningCheck(!isAuthenticated(), 'A student session must not count as signed in');
    $_SESSION = ['user_id' => 7, 'user_role_key' => 'superadmin'];
    hardeningCheck(!isAuthenticated(), 'A Super Admin session must not count as signed in');
    $_SESSION = ['user_id' => 7, 'user_role_key' => 'cashier'];
    hardeningCheck(isAuthenticated(), 'A cashier session must count as signed in');
    $_SESSION = [];
    hardeningCheck(!isAuthenticated(), 'An empty session must not count as signed in');

    $denied = smsPaymentAccessDenied(['id' => 0, 'full_name' => 'Test', 'role_key' => 'student']);
    hardeningCheck(($denied['ok'] ?? true) === false && ($denied['code'] ?? '') === 'no_access', 'A student login must be refused');
    hardeningCheck(smsPaymentAccessDenied(['id' => 0, 'role_key' => 'cashier']) === null, 'A cashier login must be allowed');
    hardeningCheck((smsCompleteLoginSession(['id' => 0, 'full_name' => 'Test', 'role_key' => 'student'])['ok'] ?? true) === false, 'Passkey and 2FA completion must refuse a student');
    hardeningCheck(empty($_SESSION['user_id']), 'A refused login must not create a session');

    hardeningCheck(smsIpInCidrs('173.245.48.9', ['173.245.48.0/20']), 'IPv4 inside a range must match');
    hardeningCheck(!smsIpInCidrs('173.245.64.1', ['173.245.48.0/20']), 'IPv4 outside a range must not match');
    hardeningCheck(smsIpInCidrs('187.77.128.9', ['187.77.128.9']), 'A single IP must match');
    hardeningCheck(smsIpInCidrs('2400:cb00::1', ['2400:cb00::/32']), 'IPv6 inside a range must match');
    hardeningCheck(!smsIpInCidrs('2400:cb01::1', ['2400:cb00::/32']), 'IPv6 outside a range must not match');
    hardeningCheck(!smsIpInCidrs('1.2.3.4', ['2400:cb00::/32', 'bad', '1.2.3.4/99']), 'Mismatched or invalid ranges must not match');
    hardeningCheck(!smsIpInCidrs('not-an-ip', ['0.0.0.0/0']), 'An invalid IP must not match');
    hardeningCheck(smsIpInCidrs('9.9.9.9', ['0.0.0.0/0']), 'A /0 range must match any address');

    $_SERVER['REMOTE_ADDR'] = '187.77.128.9';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6';
    putenv('TRUSTED_PROXY_CIDRS');
    hardeningCheck(smsClientIp() === '187.77.128.9', 'With no trusted proxies the forwarded header must be ignored');

    putenv('TRUSTED_PROXY_CIDRS=187.77.128.9,173.245.48.0/20');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 49.145.1.1, 173.245.48.9';
    hardeningCheck(smsClientIp() === '49.145.1.1', 'The first untrusted hop from the right is the client, not a forged left entry');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '173.245.48.9';
    hardeningCheck(smsClientIp() === '187.77.128.9', 'A chain of only proxies must fall back to the connecting address');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = 'garbage, 173.245.48.9';
    hardeningCheck(smsClientIp() === '187.77.128.9', 'A malformed hop must fall back to the connecting address');
    $_SERVER['REMOTE_ADDR'] = '6.6.6.6';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.1.1.1';
    hardeningCheck(smsClientIp() === '6.6.6.6', 'A direct client must not be able to choose its address');
    putenv('TRUSTED_PROXY_CIDRS');

    unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    hardeningCheck(!smsRequestIsHttps(), 'Plain HTTP must not be treated as HTTPS');
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https, http';
    hardeningCheck(smsRequestIsHttps(), 'The proxy protocol must be honoured');
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
    hardeningCheck(!smsRequestIsHttps(), 'A proxied HTTP request must not be treated as HTTPS');
    $_SERVER['HTTPS'] = 'on';
    hardeningCheck(smsRequestIsHttps(), 'Direct TLS must be honoured');
    unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);

    $source = static fn(string $file): string => (string) file_get_contents(ROOT_PATH . '/' . $file);
    $apache = $source('.htaccess');
    foreach (['vendor', 'includes', 'config', 'database', 'secure-config', 'storage'] as $folder) {
        hardeningCheck(preg_match('/RewriteRule \^\([^)]*\b' . preg_quote($folder, '/') . '\b[^)]*\)\(\/\|\$\) - \[F/', $apache) === 1, "$folder must be blocked from the web");
    }
    hardeningCheck(str_contains($apache, 'modules/payment/(includes|database|config)'), 'Payment libraries must be blocked from the web');
    hardeningCheck(str_contains($apache, 'composer\.(json|lock)|Dockerfile'), 'Build files must be blocked from the web');
    hardeningCheck(substr($source('secure-config/.htaccess'), 0, 2) !== "\xFF\xFE", 'Apache rules must not be UTF-16');
    hardeningCheck(!is_dir(ROOT_PATH . '/setup'), 'The web setup page must stay out of the Payment system');
    foreach (['modules/student-portal', 'modules/user-management'] as $folder) {
        hardeningCheck(!is_dir(ROOT_PATH . '/' . $folder), "$folder must stay out of the Payment system");
    }
    hardeningCheck(str_contains($source('includes/security-workflow.php'), 'smsRepairLoginThrottles($pdo)'), 'Older login_throttles tables must be repaired');
    hardeningCheck(substr_count($source('includes/authentication.php'), 'Login throttle could not record') === 2, 'A throttle write failure must not break login');
    hardeningCheck(!str_contains($source('modules/payment/pages/accounting/dashboard-integrated.php'), 'cdn.jsdelivr.net/npm/chart.js'), 'Chart.js must load from the origin the CSP allows');
    hardeningCheck(smsCanBypassSystemControls('mis_admin'), 'MIS Admin must stay able to turn maintenance off');
    foreach (['cashier', 'accounting_admin', 'accounting_officer', 'superadmin', 'sms_admin', 'student'] as $role) {
        hardeningCheck(!smsCanBypassSystemControls($role), "$role must not bypass maintenance");
    }
    hardeningCheck(paymentRoleAllowsPermission('mis_admin', 'payment.settings.manage'), 'MIS Admin must manage system settings');
    foreach (['cashier', 'accounting_admin', 'accounting_officer', 'superadmin'] as $role) {
        hardeningCheck(!paymentRoleAllowsPermission($role, 'payment.settings.manage'), "$role must not manage system settings");
    }
    foreach (['system-settings.php' => 'payment.settings.manage', 'password-requests.php' => 'payment_users.password.reset'] as $page => $permission) {
        $code = $source('modules/payment/pages/mis_admin/' . $page);
        hardeningCheck(strpos($code, "requirePaymentPermission('$permission')") < strpos($code, "_SERVER['REQUEST_METHOD']"), "$page must check its permission before handling a POST");
        hardeningCheck(str_contains($code, 'csrfVerify()'), "$page must verify CSRF");
    }
    $workflow = $source('includes/security-workflow.php');
    hardeningCheck(str_contains($workflow, '(int) $req[\'user_id\'] === $adminId'), 'Nobody may approve their own password request');
    hardeningCheck(str_contains($workflow, 'smsBumpUserKickEpoch($pdo, (int) $req[\'user_id\'])'), 'Approving a password must end old sessions');
    hardeningCheck(strpos($source('includes/scripts.php'), 'sms-confirm.js') < strpos($source('includes/scripts.php'), 'sms-security-ui.js'), 'The confirm modal must load before the forms that use it');
    hardeningCheck(is_file(ROOT_PATH . '/assets/js/sms-confirm.js'), 'The confirm modal must exist');
    $schema = $source('database/pms_core_schema.sql');
    hardeningCheck(!str_contains($schema, '$2y$') && !str_contains($schema, '@gmail') && !str_contains($schema, 'smtp_password'), 'The public schema must hold no accounts or secrets');
    hardeningCheck(str_contains($schema, 'uq_login_throttle_key') && !str_contains($schema, "'student'") && !str_contains($schema, "'superadmin'"), 'The schema must hold only Payment roles and a working throttle table');
    hardeningCheck(!str_contains($schema, 'DROP '), 'The schema import must never drop anything');
    hardeningCheck(str_contains($source('config/config.php'), "ini_set('display_errors', '0')"), 'The app must keep errors out of responses');
    $docker = $source('Dockerfile');
    hardeningCheck(str_contains($docker, 'display_errors=Off') && str_contains($docker, 'expose_php=Off'), 'The image must keep errors and the PHP version out of responses');
    hardeningCheck(str_contains($docker, 'upload_max_filesize=5M'), 'The image must accept the 5 MB uploads the forms allow');
    hardeningCheck(!str_contains($source('modules/payment/includes/bank_recon/BankReconciliationService.php'), "fgetcsv($handle, 0, ',')"), 'CSV parsing must pass its escape argument on PHP 8.4');
    foreach (['modules/payment/api/search-student.php', 'modules/payment/api/fetch_cash_sale_student.php', 'modules/payment/pages/accounting/view-soa.php', 'modules/payment/database/db_connect.php'] as $file) {
        $code = preg_replace('/error_log\([^;]*;/', '', $source($file));
        hardeningCheck(!str_contains((string) $code, 'getMessage()'), "$file must not return internal error text");
    }
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    foreach (scandir($sessionDirectory) as $entry) {
        if ($entry !== '.' && $entry !== '..') unlink($sessionDirectory . DIRECTORY_SEPARATOR . $entry);
    }
    rmdir($sessionDirectory);
}
echo "PAYMENT SECURITY HARDENING REGRESSION: PASS ({$checks} checks)\n";
