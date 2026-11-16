<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
$root = dirname(__DIR__);
$read = static fn(string $file): string => (string) file_get_contents($root . '/' . $file);
$checks = 0;
$check = static function (bool $ok, string $what) use (&$checks): void {
    $checks++;
    if (!$ok) { echo "FAIL: $what\n"; exit(1); }
};

$popup = $read('assets/js/sms-popup.js');
$check(str_contains($read('includes/scripts.php'), 'assets/js/sms-popup.js'), 'Every page loads the pop-up script');
$check(str_contains($read('includes/header.php'), 'assets/css/sms-popup.css'), 'Every page loads the pop-up styles');
$check(!str_contains($popup, 'innerHTML'), 'Pop-up text cannot add markup');
$check(str_contains($popup, "backdrop: 'static'"), 'A click outside cannot answer a confirmation');
$check(str_contains($popup, "type === 'success'") && str_contains($popup, 'AUTO_CLOSE_MS'), 'Only success closes by itself by default');

$users = $read('modules/payment/assets/js/accounting-user-management.js');
$monitoring = $read('modules/payment/assets/js/payment-security-monitoring.js');
$check(!preg_match('/(?<![.\w])confirm\(/', $users) && !preg_match('/(?<![.\w])confirm\(/', $monitoring), 'No browser confirm dialogs remain');
$check(!str_contains($users, 'alert alert-${type}') && !str_contains($monitoring, 'alert alert-danger'), 'Result banners became pop-ups');
$check(str_contains($users, 'reason: decision.reason'), 'Deactivation sends the chosen reason');
foreach (['PIN authentication', 'cash station', 'cluster', 'terminal'] as $word) {
    $check(!str_contains($users, $word), "The pop-up does not claim $word controls this system lacks");
}

$settings = $read('account/module-security.php');
$check(substr_count($settings, 'data-sms-popup="') === 2, 'Security Settings results use pop-ups');
$check(str_contains($settings, 'data-sms-popup-message="<?= e($error) ?>"'), 'The message is escaped in the attribute');
$check(str_contains($read('modules/payment/pages/mis_admin/online-payment-integration.php'), 'data-sms-popup="error"'), 'PayMongo errors use a pop-up');
$check(!str_contains($read('modules/payment/assets/js/payment-admin-dashboard.js'), "className = 'alert alert-danger'"), 'The empty red dashboard bar is gone');

$css = $read('assets/css/app-redesign.css');
$check(!str_contains($css, 'Georgia'), 'App pages do not use the serif title font');
$check(str_contains($css, '.sms-app .sms-main h1'), 'Every page title shares one style');

$record = $read('modules/payment/pages/mis_admin/security-monitoring.php');
$recordCss = $read('modules/payment/assets/css/mis/security-monitoring.css');
$check(str_contains($record, 'security-event-dialog') && str_contains($record, 'security-record-button'), 'The security record uses the new layout');
$check(str_contains($recordCss, '[data-theme="dark"] .security-event-modal'), 'The security record has its own dark colors');
$check(str_contains($monitoring, '<em>Masked</em>') && !str_contains($record, 'Core daemon'), 'The record marks masked addresses and invents no actor label');
echo "PASS payment-popup-regression ($checks checks)\n";
