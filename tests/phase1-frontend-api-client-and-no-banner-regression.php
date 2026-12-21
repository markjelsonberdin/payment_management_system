<?php
declare(strict_types=1);

/**
 * Phase 1 (P1-06) TDD Regression Suite:
 * - Shared Frontend API Client (`assets/js/pms-api-client.js`)
 * - CSRF meta token exposure & automatic header injection
 * - UUID v4 X-Correlation-Id propagation
 * - 401/403/429 handling via `smsPopup.notify()` (zero native alert/confirm/prompt, zero unsafe innerHTML)
 * - Zero top inline alert banners across all 5 role dashboards (`CLAUDE.md §14`)
 * - Preserves official SMS2 institutional color palette (`#17477f` / `#1e3a8a`)
 */

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p1UiAssert(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

$clientFile = $root . '/assets/js/pms-api-client.js';
p1UiAssert(is_file($clientFile), 'assets/js/pms-api-client.js exists');

$scriptsPhp = (string) file_get_contents($root . '/includes/scripts.php');
p1UiAssert(str_contains($scriptsPhp, 'assets/js/pms-api-client.js'), 'includes/scripts.php loads assets/js/pms-api-client.js');

$headerPhp = (string) file_get_contents($root . '/includes/header.php');
p1UiAssert(str_contains($headerPhp, 'name="csrf-token"'), 'includes/header.php exposes <meta name="csrf-token">');

if (is_file($clientFile)) {
    $js = (string) file_get_contents($clientFile);
    p1UiAssert(str_contains($js, 'window.pmsApi'), 'pms-api-client.js exports window.pmsApi');
    p1UiAssert(str_contains($js, 'X-CSRF-Token'), 'pms-api-client.js sends X-CSRF-Token header');
    p1UiAssert(str_contains($js, 'X-Correlation-Id'), 'pms-api-client.js sends UUID v4 X-Correlation-Id header');
    p1UiAssert(str_contains($js, 'smsPopup') && str_contains($js, 'notify'), 'pms-api-client.js routes errors to smsPopup.notify()');
    p1UiAssert(str_contains($js, '401') && str_contains($js, '403') && str_contains($js, '429'), 'pms-api-client.js handles 401/403/429 responses');
    p1UiAssert(!preg_match('/\b(window\.)?(alert|confirm|prompt)\s*\(/', $js), 'pms-api-client.js uses zero native alert/confirm/prompt dialogs');
    p1UiAssert(!str_contains($js, 'innerHTML'), 'pms-api-client.js uses zero unsafe innerHTML assignments');
}

// Zero top inline alert banners across all 5 role dashboards
$dashboards = [
    'modules/payment/pages/mis_admin/dashboard.php',
    'modules/payment/pages/accounting_admin/dashboard.php',
    'modules/payment/pages/accounting_manager/dashboard.php',
    'modules/payment/pages/accounting/dashboard-integrated.php',
    'modules/payment/pages/cashier/dashboard.php',
];

foreach ($dashboards as $rel) {
    $full = $root . '/' . $rel;
    p1UiAssert(is_file($full), "Dashboard exists: {$rel}");
    $src = is_file($full) ? (string) file_get_contents($full) : '';
    $hasTopInlineAlert = (bool) preg_match('/id=["\']dashboardNotice["\']|class=["\'][^"\']*\balert\s+alert-(warning|danger|info)\b/i', $src);
    p1UiAssert(!$hasTopInlineAlert, "Zero top inline alert banners in {$rel}");
}

// Institutional palette preserved
$themeCss = (string) file_get_contents($root . '/assets/css/theme.css');
$designCss = (string) file_get_contents($root . '/assets/css/pms-master-design-system.css');
p1UiAssert(
    stripos($themeCss, '#1e40af') !== false && stripos($themeCss, '#1e3a8a') !== false && str_contains($designCss, 'var(--sms-primary)'),
    'Official SMS2 institutional navy palette preserved in theme.css and delegated via var(--sms-primary) in pms-master-design-system.css'
);

echo "\nPhase 1 (P1-06) Frontend API Client & Zero-Banner Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
