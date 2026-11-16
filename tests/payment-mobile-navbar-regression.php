<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');

$root = dirname(__DIR__);
$css = (string) file_get_contents($root . '/assets/css/responsive.css');
$header = (string) file_get_contents($root . '/includes/header.php');

$checks = [
    'The top bar stays on one line below the Bootstrap expand point' => preg_match('/@media \(max-width: 991\.98px\) \{[^@]*\.sms-navbar \.navbar-inner \{ flex-wrap: nowrap; \}/', $css) === 1,
    'The search box takes the space that is left' => str_contains($css, '.navbar-center { flex: 1 1 0; max-width: none; }'),
    'Small phones give the clock space to the search box' => preg_match('/@media \(max-width: 480px\) \{\s+\.sms-navbar \.navbar-ph-clock \{ display: none !important; \}/', $css) === 1,
    'Search results stay on the screen on phones' => preg_match('/\.navbar-search-dropdown \{\s+position: fixed;/', $css) === 1,
    'Browsers fetch the updated stylesheet' => str_contains($header, 'responsive.css?v=2'),
];
foreach ($checks as $message => $passed) {
    if (!$passed) throw new RuntimeException($message);
}
echo 'PASS payment-mobile-navbar-regression (' . count($checks) . " checks)\n";
