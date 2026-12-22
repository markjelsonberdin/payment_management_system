<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
define('ROOT_PATH', dirname(__DIR__));
$read = static fn(string $file): string => (string) file_get_contents(ROOT_PATH . '/' . $file);
$checks = 0;
$check = static function (bool $ok, string $what) use (&$checks): void {
    $checks++;
    if (!$ok) { echo "FAIL: $what\n"; exit(1); }
};

require_once ROOT_PATH . '/includes/crypto.php';
putenv('SMS2_APP_KEY');
$check(!smsCryptoEnvKeyValid(), 'No key means required MFA has not started');
putenv('SMS2_APP_KEY=not-a-valid-key');
$check(!smsCryptoEnvKeyValid(), 'A bad key is not accepted');
putenv('SMS2_APP_KEY=' . base64_encode(str_repeat('k', 32)));
$check(smsCryptoEnvKeyValid(), 'A 32-byte key is accepted');
putenv('SMS2_APP_KEY');
$check(!str_contains($read('includes/crypto.php'), 'storing secret in plaintext'), 'Secrets never fall back to plaintext');
$check(str_contains($read('includes/totp.php'), 'smsCryptoHasStableKey()'), 'Authenticator setup needs a lasting key');
$auth = $read('includes/authentication.php');
$check(str_contains($auth, "\$required[] = 'mis_admin'"), 'MIS Admin needs a second factor once the key is set');
$check(substr_count($auth, 'smsDenyAccountCheckUnavailable();') === 2, 'Account checks stop the request when they cannot run');
$check(str_contains($auth, 'function smsPasswordResetIpAllowed'), 'Reset requests have an address limit');
$check(str_contains($read('login/forgot-password.php'), 'smsPasswordResetIpAllowed() ?'), 'The limit keeps the same public reply');

$webhook = $read('modules/payment/api/paymongo/webhook.php');
$check(str_contains($webhook, "(string) (\$internalPayment['gateway_environment'] ?? '') !== \$payloadEnv"), 'A payment without an environment cannot be confirmed');
// S0-2a: the expiry UPDATE moved into the Ledger; the webhook passes the signed event's environment.
$check(str_contains($read('modules/payment/includes/ledger/InProcessPaymentLedger.php'), 'gateway_environment = :event_environment')
    && str_contains($webhook, 'PendingStatusChangeCommand::MARK_EXPIRED') && str_contains($webhook, '$activeMode'), 'An expiry event only touches its own environment');
$check(!str_contains($read('modules/payment/includes/paymongo/PayMongoWebhookSecurityService.php'), 'webhook_secret_'), 'Old database secrets are never read');

$captcha = $read('includes/captcha.php');
$check(str_contains($captcha, "getenv('SMS2_TURNSTILE_'"), 'Turnstile keys come from server variables');
$check(substr_count($captcha, "smsSetting('turnstile_") === 1, 'Every Turnstile key read uses one helper');

$resume = $read('modules/student-portal/api/resume-payment.php');
$check(str_contains($resume, "!== 'POST' || !csrfVerify()") && !str_contains($resume, "\$_GET['id']"), 'Resume payment needs POST and a CSRF token');
foreach (['account-balance', 'payment-history'] as $page) {
    $source = $read("modules/student-portal/pages/$page.php");
    $check(!str_contains($source, 'resume-payment.php?id='), "$page no longer links to resume with GET");
    $check(str_contains($source, 'action="<?= BASE_URL ?>/modules/student-portal/api/resume-payment.php"'), "$page posts the resume form");
}
$credential = $read('modules/payment/api/mis_admin/paymongo-credential.php');
$check(str_contains($credential, "PaymentRateLimiter::throttle('paymongo_credential:user:'"), 'PayMongo key requests have a limit');
$check(str_contains($credential, 'PASSWORD_CONFIRMATION_REQUIRED') && str_contains($credential, 'password_verify('), 'PayMongo secrets need the current password');
$check(str_contains($credential, '$credential !== \'public\''), 'Public keys do not ask for a password');
$check(str_contains($credential, 'MIS_ADMIN_CONFIRMATION_FAILED'), 'A wrong password is recorded');
$check(strpos($credential, 'PASSWORD_CONFIRMATION_REQUIRED') < strpos($credential, 'PAYMONGO_CREDENTIAL_ACCESSED'), 'The check runs before any key is read out');
$check(str_contains($read('config/config.php'), "'Users' => ['mis_admin/payment-user-management']"), 'Payment Users has its own Users group');
$csp = $read('includes/security.php');
$check(str_contains($csp, "object-src 'none'") && str_contains($csp, 'https://checkout.paymongo.com'), 'The browser policy blocks plugins and allows the checkout redirect');
echo "PASS payment-security-fixes-regression ($checks checks)\n";
