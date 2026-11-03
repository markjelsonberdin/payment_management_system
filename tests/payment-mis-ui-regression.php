<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');

$root = dirname(__DIR__);
$js = (string) file_get_contents($root . '/modules/payment/assets/js/accounting-user-management.js');
$css = (string) file_get_contents($root . '/assets/css/app-redesign.css');
$header = (string) file_get_contents($root . '/includes/header.php');
$page = (string) file_get_contents($root . '/modules/payment/pages/mis_admin/payment-user-management.php');

$checks = [
    'Payment Users shows no success banners' => !preg_match("/show\(['`](Payment user updated|User |Account security lock cleared|Temporary password saved)/", $js),
    'Banners have no success default' => !str_contains($js, "type = 'success'"),
    'A success clears any earlier message' => substr_count($js, 'clearMessage();') === 5,
    'Failures still show a banner' => str_contains($js, "show(error.message, 'danger')"),
    'The no-change message stays' => str_contains($js, "show('No changes to save.', 'info')"),
    'Browsers fetch the updated script' => str_contains($page, 'accounting-user-management.js?v=12'),
    'Form text is readable in dark mode' => preg_match('/\[data-theme="dark"\] \.sms-app \.form-select \{\s+border-color: var\(--sms-input-border\);\s+color: var\(--sms-text-strong\);/', $css) === 1,
    'Browsers fetch the updated styles' => str_contains($header, 'app-redesign.css?v=5'),
];
foreach ($checks as $message => $passed) {
    if (!$passed) throw new RuntimeException($message);
}
echo 'PASS payment-mis-ui-regression (' . count($checks) . " checks)\n";
