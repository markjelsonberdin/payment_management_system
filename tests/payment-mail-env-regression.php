<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');

function sms2_env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    return $value === false || $value === '' ? $default : $value;
}
function smsSetting(string $key, string $default = ''): string
{
    return ['smtp_host' => 'db.example.test', 'smtp_password' => 'from-database'][$key] ?? $default;
}
require_once __DIR__ . '/../includes/mail.php';

$checks = [];
$checks['Without a server variable, the database value is used'] = smsMailSetting('smtp_host') === 'db.example.test';
$checks['Without either, the default is used'] = smsMailSetting('smtp_port', '587') === '587';
putenv('SMS2_SMTP_HOST=env.example.test');
putenv('SMS2_SMTP_PASSWORD=from-server');
putenv('SMS2_SMTP_PORT=465');
putenv('SMS2_MAIL_FROM_EMAIL=noreply@example.test');
$checks['The server variable wins over the database'] = smsMailSetting('smtp_host') === 'env.example.test';
$checks['The server password wins over the database'] = smsMailSetting('smtp_password') === 'from-server';
$checks['The port can be set on the server'] = smsMailSetting('smtp_port', '587') === '465';
$checks['The sender can be set on the server'] = smsMailSetting('mail_from_email') === 'noreply@example.test';
putenv('SMS2_SMTP_HOST=');
$checks['An empty server variable falls back to the database'] = smsMailSetting('smtp_host') === 'db.example.test';

$source = (string) file_get_contents(__DIR__ . '/../includes/mail.php');
$checks['Sending no longer reads SMTP values straight from settings'] = !preg_match("/[^a-zA-Z]smsSetting\('(smtp_|mail_from_)/", $source);
$checks['The not-configured message does not point to a removed page'] = !str_contains($source, 'Open System Settings');

foreach ($checks as $message => $passed) {
    if (!$passed) throw new RuntimeException($message);
}
echo 'PASS payment-mail-env-regression (' . count($checks) . " checks)\n";
