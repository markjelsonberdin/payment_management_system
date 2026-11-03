<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('This regression requires CLI execution.');

$sessionDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.sms2-login-' . bin2hex(random_bytes(8));
if (!mkdir($sessionDirectory, 0700)) throw new RuntimeException('Unable to create isolated test session directory.');
session_save_path($sessionDirectory);

require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/totp.php';

$checks = 0;
function loginCheck(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException($message);
}

try {
    // TOTP
    loginCheck(smsTotpMatchedStep('', '123456') === null, 'An empty secret must never match');
    $emptyKeyCode = smsTotpCode('');
    loginCheck(!smsTotpVerify('', $emptyKeyCode), 'A code computed from an empty secret must be rejected');
    $secret = smsTotpGenerateSecret();
    $step = (int) floor(time() / 30);
    loginCheck(smsTotpMatchedStep($secret, smsTotpCode($secret, $step)) !== null, 'A current code must match');
    loginCheck(smsTotpMatchedStep($secret, smsTotpCode($secret, $step - 5)) === null, 'An old code must not match');
    loginCheck(smsTotpMatchedStep($secret, 'abc') === null, 'A malformed code must not match');

    // Replies must not reveal which accounts exist.
    foreach ([['remaining' => 2, 'max' => 3], ['remaining' => 1, 'max' => 3], ['max' => 0], ['locked' => true, 'lock_seconds' => 60]] as $info) {
        $unknown = smsFailMessageFromThrottle($info, true);
        $known = smsFailMessageFromThrottle($info, false);
        loginCheck($unknown['message'] === $known['message'], 'Known and unknown accounts must get the same message');
        loginCheck($unknown['show_reset'] === $known['show_reset'], 'Known and unknown accounts must get the same options');
    }

    // Password policy
    loginCheck(smsPasswordPolicy()['max'] === 64, 'Passwords may be up to 64 characters');
    $GLOBALS['__sms_settings_cache'] = ['min_password_length' => '8'];
    loginCheck(smsPasswordPolicy()['min'] === 8, 'A setting of 8 must give a minimum of 8');
    loginCheck(smsValidatePasswordStrength('Abcdef1!')['ok'], 'A strong 8-character password must pass');
    loginCheck(!smsValidatePasswordStrength('Abcde1!')['ok'], 'A 7-character password must fail');
    loginCheck(smsValidatePasswordStrength('Abcdefghi12!')['ok'], 'A strong 12-character password must pass');
    loginCheck(smsValidatePasswordStrength('Abcdefghij12!')['ok'], 'A 13-character password must pass');
    loginCheck(smsValidatePasswordStrength(str_repeat('Ab1!', 16))['ok'], 'A 64-character password must pass');
    loginCheck(!smsValidatePasswordStrength(str_repeat('Ab1!', 16) . 'x')['ok'], 'A 65-character password must fail');
    $GLOBALS['__sms_settings_cache'] = ['min_password_length' => '4'];
    loginCheck(smsPasswordPolicy()['min'] === 8, 'The minimum must never drop below 8');
    $GLOBALS['__sms_settings_cache'] = ['min_password_length' => '30'];
    loginCheck(smsPasswordPolicy()['min'] === 30, 'A setting may raise the minimum');
    unset($GLOBALS['__sms_settings_cache']);

    // Absolute URLs never carry a forged host.
    $_SERVER['HTTP_HOST'] = 'evil.example/path';
    loginCheck(!str_contains(smsAbsoluteUrl('/x'), 'evil'), 'A malformed Host header must not reach emailed links');
    putenv('SMS2_PUBLIC_URL=https://pms.example');
    $_SERVER['HTTP_HOST'] = 'evil.example';
    loginCheck(str_starts_with(smsAbsoluteUrl('/x'), 'https://pms.example'), 'A configured public URL must beat the Host header');
    putenv('SMS2_PUBLIC_URL');

    // Encryption key from the environment.
    $source = static fn(string $file): string => (string) file_get_contents(ROOT_PATH . '/' . $file);
    loginCheck(str_contains($source('includes/crypto.php'), "getenv('SMS2_APP_KEY')"), 'The encryption key must be configurable from the environment');

    // No master password.
    $auth = $source('includes/authentication.php');
    loginCheck(!str_contains($auth, 'SMS2_RECOVERY_PASSWORD'), 'No password may work for every account');
    loginCheck(!str_contains($auth, 'abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWX12'), 'The dummy hash that finished instantly must stay gone');
    loginCheck(str_contains($auth, 'session_regenerate_id(true);' . PHP_EOL . '    // Any token') || str_contains($auth, "unset(\$_SESSION['csrf_token'])"), 'The CSRF token must rotate at sign-in');

    // Session rules.
    $session = $source('config/session.php');
    loginCheck(str_contains($session, 'session_absolute_hours'), 'Sessions must have an absolute limit');
    loginCheck(str_contains($session, "defined('SMS_PASSIVE_REQUEST')"), 'Background polls must not refresh idle time');
    foreach (['api/notifications.php', 'modules/payment/api/mis_admin/overview.php', 'modules/payment/api/mis_admin/security-monitoring.php', 'modules/payment/api/paymongo/status.php', 'modules/payment/api/paymongo/channels.php', 'modules/payment/pages/accounting_admin/dashboard.php'] as $file) {
        $code = $source($file);
        loginCheck(strpos($code, 'SMS_PASSIVE_REQUEST') < strpos($code, 'config/config.php'), "$file must mark its polls passive before authentication loads");
    }
    loginCheck(str_contains($source('config/database.php'), "SET time_zone = '+08:00'"), 'The core database clock must match PHP, or lockouts expire instantly');

    // Second factor and passkeys.
    $workflow = $source('includes/security-workflow.php');
    loginCheck(str_contains($workflow, "hash('sha256', 'code|' . \$key)"), 'Wrong-code counts must survive a new session');
    loginCheck(str_contains($workflow, "getenv('APP_ENV') === 'local'"), 'One-time codes must never display outside local development');
    $passkey = $source('includes/passkey.php');
    loginCheck(substr_count($passkey, "'userVerification' => 'required'") === 2, 'Passkeys must require user verification');
    loginCheck(str_contains($passkey, '($flags & 0x04) !== 0x04'), 'The server must enforce user verification');
    loginCheck(!str_contains($passkey, "'userVerification' => 'preferred'"), 'User verification must not be optional');

    // Logout
    $logout = $source('login/logout.php');
    loginCheck(strpos($logout, 'csrfVerify()') < strpos($logout, 'logout();'), 'Logout must verify CSRF first');
    loginCheck(!str_contains($source('includes/navbar.php'), "window.location.assign('<?= BASE_URL ?>/login/logout.php')"), 'The navbar must not sign out with a GET');

    // Reset links
    loginCheck(str_contains($source('login/forgot-password.php'), 'smsAbsoluteUrl('), 'Reset links must use the safe URL builder');
    loginCheck(!str_contains($source('login/forgot-password.php'), "\$_SERVER['HTTP_HOST']"), 'Reset links must not read the Host header directly');
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    foreach (scandir($sessionDirectory) as $entry) {
        if ($entry !== '.' && $entry !== '..') unlink($sessionDirectory . DIRECTORY_SEPARATOR . $entry);
    }
    rmdir($sessionDirectory);
}
echo "PAYMENT LOGIN HARDENING REGRESSION: PASS ({$checks} checks)\n";
