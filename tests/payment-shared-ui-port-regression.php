<?php
declare(strict_types=1);
/*
 * Shared UI kit regression for the file-level port from main 80dcc2b1.
 * The assertions below are copied verbatim from main's tests/payment-popup-regression.php
 * (lines 12-17 and 34-36). Its MIS-page assertions (a4982b53) are not ported; see
 * docs/payment-rebuild/04-ui/SHARED_UI_PORT.md.
 */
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

$css = $read('assets/css/app-redesign.css');
$check(!str_contains($css, 'Georgia'), 'App pages do not use the serif title font');
$check(str_contains($css, '.sms-app .sms-main h1'), 'Every page title shares one style');
echo "PASS payment-shared-ui-port-regression ($checks checks)\n";
