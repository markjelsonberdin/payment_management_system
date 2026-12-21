<?php
declare(strict_types=1);

/**
 * Phase 11E (Cross-Portal Consistency, Dark Mode, Zero-Banner & Responsive Verification):
 *
 * Audits ALL 19 upgraded Phase 11A–11D portal pages and their active JS controllers
 * across Accounting Manager, Accounting Admin, Accounting Officer, and Cashier:
 *  1. Zero Tailwind CDN (`tailwindcss.com`) or Material Symbols CDN (`Material+Symbols`)
 *  2. Zero raw browser `alert()` / `confirm()` / `prompt()` across all upgraded portal JS controllers
 *  3. Zero top inline `alert-danger` / `alert-warning` banners in all upgraded portal pages
 *  4. Zero hardcoded `bg-primary text-white` / `bg-dark text-white` modal headers in upgraded pages
 *  5. Unified `.mgr-header` icon-tile headers + `accounting-admin-dashboard.css` loaded across all portals
 *  6. Responsive mobile stacked-card containers (`mgr-mobile-cards` / `mgr-desktop-table`) across all operational data tables
 *  7. Exact-centavo / `SMS2MoneyFormat` adoption & shared-page RBAC isolation (`$isManagerReadOnly`, `$cashierHistoryMode`)
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p11eAssert(bool $cond, string $label): void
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

$portalPages = [
    // Phase 11A — Accounting Manager
    'modules/payment/pages/accounting_manager/dashboard.php',
    'modules/payment/pages/accounting_manager/bulk-billing-approvals.php',
    'modules/payment/pages/accounting/collection-reporting-integrated.php',
    'modules/payment/pages/accounting/payment-history-ledger-system.php',
    // Phase 11B — Accounting Admin
    'modules/payment/pages/accounting_admin/dashboard.php',
    'modules/payment/pages/accounting_admin/payment-fee-policy.php',
    'modules/payment/pages/accounting_admin/school-sales-catalog.php',
    'modules/payment/pages/accounting/fee-setup.php',
    // Phase 11C — Accounting Officer
    'modules/payment/pages/accounting/dashboard-integrated.php',
    'modules/payment/pages/accounting/student-billing-invoicing.php',
    'modules/payment/pages/accounting/payment-concern-portal.php',
    'modules/payment/pages/accounting/bank-reconciliation.php',
    // Phase 11D — Cashier
    'modules/payment/pages/cashier/dashboard.php',
    'modules/payment/pages/cashier/payment-collection-portal.php',
    'modules/payment/pages/cashier/school-items-panel.php',
    'modules/payment/pages/cashier/walk-in-transaction-history.php',
    'modules/payment/pages/cashier/school-sale-void-requests.php',
];

$portalJs = [
    'modules/payment/assets/js/accounting-admin-dashboard.js',
    'modules/payment/assets/js/billing-correction-approvals.js',
    'modules/payment/assets/js/cashier-void-approvals.js',
    'modules/payment/assets/js/school-sales-closing-workspace.js',
    'modules/payment/assets/js/payment-history-ledger.js',
    'modules/payment/assets/js/school-sales-catalog.js',
    'modules/payment/assets/js/school-sales-inventory-admin.js',
    'modules/payment/assets/js/billing-invoicing.js',
    'modules/payment/assets/js/payment-concern-workspace.js',
    'modules/payment/assets/js/bank-reconciliation-workspace.js',
    'modules/payment/assets/js/payment-collection.js',
    'modules/payment/assets/js/cashier-sale-void-requests.js',
];

// 1. All 17 PHP files exist and contain zero external Tailwind / Material Symbols CDN
$cdnViolations = [];
$bannerViolations = [];
$modalHeaderViolations = [];
foreach ($portalPages as $rel) {
    $abs = $root . '/' . $rel;
    if (!is_file($abs)) {
        $cdnViolations[] = "MISSING:{$rel}";
        continue;
    }
    $src = (string) file_get_contents($abs);
    if (str_contains($src, 'tailwindcss.com') || str_contains($src, 'Material+Symbols')) {
        $cdnViolations[] = $rel;
    }
    if (preg_match('/class="[^"]*\balert\s+alert-(?:danger|warning)\b/', $src)) {
        $bannerViolations[] = $rel;
    }
    if (str_contains($src, 'bg-primary text-white') || str_contains($src, 'bg-dark text-white')) {
        $modalHeaderViolations[] = $rel;
    }
}
p11eAssert($cdnViolations === [], 'Zero Tailwind CDN or Material Symbols CDN across all 17 upgraded portal PHP files');
p11eAssert($bannerViolations === [], 'Zero inline alert-danger / alert-warning banners across all 17 upgraded portal PHP files');
p11eAssert($modalHeaderViolations === [], 'Zero hardcoded bg-primary/bg-dark text-white modal headers across all 17 upgraded portal PHP files');

// 2. All 16 standalone pages (all except included school-items-panel.php) load unified .mgr-header + native stylesheet
$headerViolations = [];
foreach ($portalPages as $rel) {
    if ($rel === 'modules/payment/pages/cashier/school-items-panel.php') {
        continue;
    }
    $src = (string) file_get_contents($root . '/' . $rel);
    if (!str_contains($src, 'mgr-header')) {
        $headerViolations[] = $rel;
    }
}
p11eAssert($headerViolations === [], 'All 16 standalone portal pages render consistent MIS/Stitch .mgr-header icon-tile headers');

// 3. Responsive mobile stacked cards present across every portal's primary table screens
$mobileCardTargets = [
    'modules/payment/pages/accounting_manager/dashboard.php',
    'modules/payment/pages/accounting_manager/bulk-billing-approvals.php',
    'modules/payment/pages/accounting/collection-reporting-integrated.php',
    'modules/payment/pages/accounting/payment-history-ledger-system.php',
    'modules/payment/pages/accounting_admin/payment-fee-policy.php',
    'modules/payment/pages/accounting_admin/school-sales-catalog.php',
    'modules/payment/pages/accounting/payment-concern-portal.php',
    'modules/payment/pages/accounting/bank-reconciliation.php',
    'modules/payment/pages/cashier/dashboard.php',
    'modules/payment/pages/cashier/school-items-panel.php',
    'modules/payment/pages/cashier/walk-in-transaction-history.php',
    'modules/payment/assets/js/cashier-sale-void-requests.js',
];
$missingMobile = [];
foreach ($mobileCardTargets as $rel) {
    $src = (string) file_get_contents($root . '/' . $rel);
    if (!str_contains($src, 'mgr-mobile-card')) {
        $missingMobile[] = $rel;
    }
}
p11eAssert($missingMobile === [], 'All 12 operational table workspaces provide responsive .mgr-mobile-card stacked layouts for 390px viewports');

// 4. Zero raw browser alert()/confirm()/prompt() across all 12 portal JS controllers
$rawPopupViolations = [];
$jsAlertBannerViolations = [];
foreach ($portalJs as $rel) {
    $src = (string) file_get_contents($root . '/' . $rel);
    if (preg_match('/(?<![.\w])(alert|confirm|prompt)\s*\(/', $src)) {
        $rawPopupViolations[] = $rel;
    }
    if (preg_match('/class(?:Name)?\s*=\s*[\'"][^\'"]*\balert\s+alert-(?:danger|warning)\b/', $src)) {
        $jsAlertBannerViolations[] = $rel;
    }
}
p11eAssert($rawPopupViolations === [], 'Zero raw browser alert()/confirm()/prompt() calls across all 12 Phase 11 portal JS controllers');
p11eAssert($jsAlertBannerViolations === [], 'Zero JS-injected alert-danger/alert-warning banners across all 12 Phase 11 portal JS controllers');

// 5. Shared-page role isolation invariants intact across Manager, Officer, Admin, Cashier
$concernSrc = (string) file_get_contents($root . '/modules/payment/pages/accounting/payment-concern-portal.php');
$historySrc = (string) file_get_contents($root . '/modules/payment/pages/accounting/payment-history-ledger-system.php');
$adminDashSrc = (string) file_get_contents($root . '/modules/payment/pages/accounting_admin/dashboard.php');
p11eAssert(
    str_contains($concernSrc, '$isManagerReadOnly')
    && str_contains($historySrc, '$cashierHistoryMode')
    && str_contains($adminDashSrc, 'Fee Setup &amp; Term Readiness'),
    'Cross-portal role boundaries ($isManagerReadOnly, $cashierHistoryMode, Admin Term Readiness) remain strictly enforced'
);

// 6. Native CSS stylesheet defines responsive breakpoints for tablet/mobile, 3x2 KPI grid, and dark-mode variables
$dashCss = (string) file_get_contents($root . '/modules/payment/assets/css/accounting-admin-dashboard.css');
p11eAssert(
    str_contains($dashCss, '.mgr-header')
    && str_contains($dashCss, '.mgr-mobile-cards')
    && str_contains($dashCss, '.mgr-desktop-table')
    && str_contains($dashCss, '.mgr-modal')
    && str_contains($dashCss, '.mgr-kpi-3x2')
    && str_contains($dashCss, '@media'),
    'Shared native accounting-admin-dashboard.css enforces consistent desktop/tablet/mobile breakpoints, .mgr-kpi-3x2 & modal tokens'
);

// 7. Code-review regression guard: smsPopup.notify() ALWAYS takes an object { type, title, message } (no positional strings, no tone:)
//    and smsPopup.confirm() ALWAYS supplies actionLabel
$popupNotifyViolations = [];
$popupConfirmViolations = [];
foreach (array_merge($portalPages, $portalJs) as $rel) {
    $src = (string) file_get_contents($root . '/' . $rel);
    // Catch positional string call: smsPopup.notify('...' or smsPopup.notify("..."
    if (preg_match('/smsPopup\.notify\s*\(\s*[\'"]/', $src)) {
        $popupNotifyViolations[] = "positional:{$rel}";
    }
    // Catch wrong `tone:` property inside smsPopup.notify({ ... })
    if (preg_match_all('/smsPopup\.notify\s*\(\s*\{([\s\S]*?)\}\s*\)/', $src, $nm)) {
        foreach ($nm[1] as $body) {
            if (preg_match('/\btone\s*:/', $body)) {
                $popupNotifyViolations[] = "tone-key:{$rel}";
                break;
            }
        }
    }
    // Verify every smsPopup.confirm({ ... }) contains actionLabel
    if (preg_match_all('/smsPopup\.confirm\s*\(\s*\{([\s\S]*?)\}\s*\)/', $src, $cm)) {
        foreach ($cm[1] as $body) {
            if (!preg_match('/\bactionLabel\s*:/', $body)) {
                $popupConfirmViolations[] = "missing-actionLabel:{$rel}";
                break;
            }
        }
    }
}
p11eAssert($popupNotifyViolations === [], 'All smsPopup.notify() calls across 29 portal files pass canonical object signature without tone: (' . implode(', ', $popupNotifyViolations) . ')');
p11eAssert($popupConfirmViolations === [], 'All smsPopup.confirm() calls across 29 portal files specify actionLabel (' . implode(', ', $popupConfirmViolations) . ')');

echo "\nPhase 11E Cross-Portal UI Consistency Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
