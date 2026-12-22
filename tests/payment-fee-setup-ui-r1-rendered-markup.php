<?php
declare(strict_types=1);
/*
 * FS-UI-R1 acceptance 2 (static test over rendered markup): no GRP-/BRK- codes, no "Same as group", no "Standard" tags,
 * no red totals, no uppercase eyebrows and no banners on any tab, dialog, drawer or pop-up.
 *
 * Input: a folder of HTML snapshots taken in a browser, one per screen state (the open page, dialog, drawer, menu or
 * pop-up). The capture marks every element whose computed text-transform is uppercase outside a table header with
 * data-fs-uppercase, and appends the computed colours of the visible totals as "<!-- fs-audit totals: [...] -->".
 *
 * Usage: php tests/payment-fee-setup-ui-r1-rendered-markup.php --dir=PATH
 * Exit: 0 PASS, 1 FAIL, 77 NOT RUN (no snapshots; prints "SKIP: <reason>"). A run without snapshots is never reported as PASS.
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
$opts = getopt('', ['dir:']);
$dir = $opts['dir'] ?? '';
$files = $dir !== '' && is_dir($dir) ? glob(rtrim($dir, '/\\') . '/*.html') : [];
if (!$files) { echo "SKIP: no rendered snapshots in '" . $dir . "'. Capture them in a browser first (see the FS-UI-R1 part 3 report).\n"; exit(77); }

$rules = [
    'GRP-/BRK- system code' => '/\b(?:GRP|BRK)-[A-Z0-9]/',
    '"Same as group"' => '/Same as group/i',
    '"Standard" tag' => '#class="[^"]*\b(?:fs-tag|payment-status|fs-chip)\b[^"]*"[^>]*>(?:<i[^>]*></i>)?\s*Standard\s*<#',
    'uppercase text outside a table header' => '/data-fs-uppercase/',
    'banner or inline alert' => '#class="(?:[^"]*\s)?alert(?:-(?:primary|secondary|success|danger|warning|info|light|dark|dismissible))?(?:\s[^"]*)?"|role="alert"#',
];
$failures = []; $checks = 0;
foreach ($files as $file) {
    $html = (string) file_get_contents($file);
    $name = basename($file);
    foreach ($rules as $what => $re) {
        $checks++;
        if (preg_match($re, $html, $m)) $failures[] = "$name: $what (" . substr($m[0], 0, 80) . ')';
    }
    // Totals in the normal text colour: never red.
    $checks++;
    if (preg_match('/<!-- fs-audit totals: (\[.*?\]) -->/', $html, $m)) {
        foreach ((array) json_decode($m[1], true) as $color) {
            if (preg_match('/rgba?\((\d+),\s*(\d+),\s*(\d+)/', (string) $color, $c) && (int) $c[1] > 150 && (int) $c[2] < 110 && (int) $c[3] < 110) $failures[] = "$name: red total ($color)";
        }
    } else {
        $failures[] = "$name: snapshot has no totals audit line (capture is incomplete)";
    }
}
if ($failures) { echo 'FAIL: ' . count($failures) . " problems\n" . implode("\n", array_slice($failures, 0, 40)) . "\n"; exit(1); }
echo 'PASS: ' . $checks . ' rendered-markup checks over ' . count($files) . " snapshots (no codes, no \"Same as group\", no Standard tags, no red totals, no uppercase eyebrows, no banners).\n";
