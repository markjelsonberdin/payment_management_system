<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('This regression requires CLI execution.');

$sessionDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.sms2-hotfix-' . bin2hex(random_bytes(8));
if (!mkdir($sessionDirectory, 0700)) throw new RuntimeException('Unable to create isolated test session directory.');
session_save_path($sessionDirectory);

require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';

$checks = 0;
function hotfixCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
}

try {
    hotfixCheck(smsIpInCidrs('173.245.48.9', ['173.245.48.0/20']), 'IPv4 inside a range must match');
    hotfixCheck(!smsIpInCidrs('173.245.64.1', ['173.245.48.0/20']), 'IPv4 outside a range must not match');
    hotfixCheck(smsIpInCidrs('187.77.128.9', ['187.77.128.9']), 'A single IP must match');
    hotfixCheck(smsIpInCidrs('2400:cb00::1', ['2400:cb00::/32']), 'IPv6 inside a range must match');
    hotfixCheck(!smsIpInCidrs('2400:cb01::1', ['2400:cb00::/32']), 'IPv6 outside a range must not match');
    hotfixCheck(!smsIpInCidrs('1.2.3.4', ['2400:cb00::/32', 'bad', '1.2.3.4/99']), 'Mismatched or invalid ranges must not match');
    hotfixCheck(!smsIpInCidrs('not-an-ip', ['0.0.0.0/0']), 'An invalid IP must not match');

    $_SERVER['REMOTE_ADDR'] = '187.77.128.9';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6';
    putenv('TRUSTED_PROXY_CIDRS');
    hotfixCheck(smsClientIp() === '187.77.128.9', 'With no trusted proxies the forwarded header must be ignored');
    putenv('TRUSTED_PROXY_CIDRS=187.77.128.9,173.245.48.0/20');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 49.145.1.1, 173.245.48.9';
    hotfixCheck(smsClientIp() === '49.145.1.1', 'The first untrusted hop from the right is the client, not a forged left entry');
    $_SERVER['HTTP_X_FORWARDED_FOR'] = 'garbage, 173.245.48.9';
    hotfixCheck(smsClientIp() === '187.77.128.9', 'A malformed hop must fall back to the connecting address');
    $_SERVER['REMOTE_ADDR'] = '6.6.6.6';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.1.1.1';
    hotfixCheck(smsClientIp() === '6.6.6.6', 'A direct client must not be able to choose its address');
    putenv('TRUSTED_PROXY_CIDRS');

    unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    hotfixCheck(!smsRequestIsHttps(), 'Plain HTTP must not be treated as HTTPS');
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https, http';
    hotfixCheck(smsRequestIsHttps(), 'The proxy protocol must be honoured');
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http';
    hotfixCheck(!smsRequestIsHttps(), 'A proxied HTTP request must not be treated as HTTPS');
    unset($_SERVER['HTTP_X_FORWARDED_PROTO']);

    $source = static fn(string $file): string => (string) file_get_contents(ROOT_PATH . '/' . $file);
    $apache = $source('.htaccess');
    foreach (['vendor', 'includes', 'config', 'database', 'secure-config', 'storage'] as $folder) {
        hotfixCheck(preg_match('/RewriteRule \^\([^)]*\b' . preg_quote($folder, '/') . '\b[^)]*\)\(\/\|\$\) - \[F/', $apache) === 1, "$folder must be blocked from the web");
    }
    hotfixCheck(str_contains($apache, 'modules/payment/(includes|database|config)'), 'Payment libraries must be blocked from the web');
    hotfixCheck(str_contains($apache, 'composer\.(json|lock)|Dockerfile'), 'Build files must be blocked from the web');
    hotfixCheck(substr($source('secure-config/.htaccess'), 0, 2) !== "\xFF\xFE", 'Apache rules must not be UTF-16');

    hotfixCheck(!is_file(ROOT_PATH . '/modules/user-management/api/students.php'), 'The unauthenticated student lookup must stay removed');
    hotfixCheck(!str_contains($source('modules/payment/includes/RegistrarStudentClient.php'), 'api/students.php'), 'Student lookups must not call the removed endpoint');
    hotfixCheck(str_contains($source('config/config.php'), "ini_set('display_errors', '0')"), 'The app must keep errors out of responses');
    $docker = $source('Dockerfile');
    hotfixCheck(str_contains($docker, 'display_errors=Off') && str_contains($docker, 'expose_php=Off'), 'The image must keep errors and the PHP version out of responses');
    hotfixCheck(str_contains($docker, 'upload_max_filesize=5M'), 'The image must accept the 5 MB uploads the forms allow');
    hotfixCheck(str_contains($source('includes/security-workflow.php'), 'smsRepairLoginThrottles($pdo)'), 'Older login_throttles tables must be repaired');
    hotfixCheck(substr_count($source('includes/authentication.php'), 'Login throttle could not record') === 2, 'A throttle write failure must not break login');
    hotfixCheck(!str_contains($source('modules/payment/includes/bank_recon/BankReconciliationService.php'), "fgetcsv(\$handle, 0, ',')"), 'CSV parsing must pass its escape argument on PHP 8.4');
    hotfixCheck(!str_contains($source('modules/payment/pages/accounting/dashboard-integrated.php'), 'cdn.jsdelivr.net/npm/chart.js'), 'Chart.js must load from the origin the CSP allows');
    foreach (['login/login.php', 'login/verify-2fa.php', 'login/change-password.php', 'api/passkey.php', 'account/maintenance.php'] as $file) {
        hotfixCheck(!str_contains($source($file), 'pages/my-profile.php'), "$file must not send students to the broken profile page");
    }
    foreach (['modules/payment/api/search-student.php', 'modules/payment/api/fetch_cash_sale_student.php', 'modules/payment/pages/accounting/view-soa.php', 'modules/payment/database/db_connect.php'] as $file) {
        $code = preg_replace('/error_log\([^;]*;/', '', $source($file));
        hotfixCheck(!str_contains((string) $code, 'getMessage()'), "$file must not return internal error text");
    }
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    foreach (scandir($sessionDirectory) as $entry) {
        if ($entry !== '.' && $entry !== '..') unlink($sessionDirectory . DIRECTORY_SEPARATOR . $entry);
    }
    rmdir($sessionDirectory);
}
echo "PAYMENT PRODUCTION HOTFIX REGRESSION: PASS ({$checks} checks)\n";
