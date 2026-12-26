<?php
declare(strict_types=1);

/**
 * Phase 14D — Accounting Admin Phase 4 (UI Consistency, Dark Mode & Responsive Polish) Regression Suite
 *
 * Verifies:
 *  1. Zero hardcoded light-only classes (`bg-white`, `bg-light`, `text-dark`, `btn-light`) across ALL
 *     Accounting Admin PHP pages and JS controllers (including legacy `fee-setup-configuration.php` & `fee-setup.js`)
 *  2. Zero stray FontAwesome (`fas `, `far `, `fa-`) or Bootstrap Icons (`bi-`) across ALL Accounting Admin files
 *     (strict Tabler Icons `ti ti-*` consistency)
 *  3. Dark-mode contrast tokens present in `academic-pillar-dashboards.css`, `school-sales-catalog.css`, and `fee-setup.css`
 *  4. Dashboard mobile readiness cards link directly to `$feeSetupUrl` matching desktop table rows
 *  5. School Sales catalog modals consistently use `modal-dialog-centered` and movement ledger renders
 *     loading/empty/error states + responsive `.mgr-mobile-cards` + semantic `.mgr-status-pill`
 *  6. Legacy `fee-setup-configuration.php` preserves FS-T10 read-only freeze (`read_only => true`, `fee.view`)
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p14dAssert(bool $cond, string $label): void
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

$adminFiles = [
    'modules/payment/pages/accounting_admin/dashboard.php',
    'modules/payment/pages/accounting_admin/payment-fee-policy.php',
    'modules/payment/pages/accounting_admin/school-sales-catalog.php',
    'modules/payment/pages/accounting/fee-setup.php',
    'modules/payment/pages/accounting/fee-setup-configuration.php',
    'modules/payment/assets/js/fee-setup.js',
    'modules/payment/assets/js/fee-setup-tabs.js',
    'modules/payment/assets/js/fee-setup-schedule.js',
    'modules/payment/assets/js/fee-setup-catalogue.js',
    'modules/payment/assets/js/fee-setup-copy.js',
    'modules/payment/assets/js/fee-setup-common.js',
    'modules/payment/assets/js/school-sales-catalog.js',
    'modules/payment/assets/js/school-sales-inventory-admin.js',
];

$lightClassViolations = [];
$iconViolations = [];
foreach ($adminFiles as $rel) {
    $src = (string) file_get_contents($root . '/' . $rel);
    if (preg_match('/\b(?:bg-white|bg-light(?:-subtle)?|text-dark|btn-light|table-light)\b/', $src, $m)) {
        $lightClassViolations[] = $rel . ':' . $m[0];
    }
    if (preg_match('/\b(?:fas|far|fab)\s+fa-|\bfa-[a-z0-9-]+|\bbi-[a-z0-9-]+/', $src, $m)) {
        $iconViolations[] = $rel . ':' . $m[0];
    }
}

p14dAssert(
    $lightClassViolations === [],
    'Zero hardcoded light-only classes (bg-white/bg-light/text-dark/btn-light) across all 13 Accounting Admin files (' . implode(', ', $lightClassViolations) . ')'
);
p14dAssert(
    $iconViolations === [],
    'Zero stray FontAwesome/Bootstrap-Icon classes across all 13 Accounting Admin files — 100% Tabler Icons (' . implode(', ', $iconViolations) . ')'
);

// 3. Dark-mode contrast tokens in academic-pillar-dashboards.css
$apCss = (string) file_get_contents($root . '/modules/payment/assets/css/academic-pillar-dashboards.css');
p14dAssert(
    str_contains($apCss, '[data-theme="dark"] .ap-dash')
    && str_contains($apCss, '--ap-accent:')
    && str_contains($apCss, '--ap-primary-fixed: rgba(59, 130, 246')
    && str_contains($apCss, '--ap-success-text: #86efac')
    && str_contains($apCss, '--ap-error-text: #fca5a5')
    && !str_contains($apCss, 'border-color: #cbdcf4'),
    'academic-pillar-dashboards.css defines high-contrast dark-mode tokens with zero hardcoded light #cbdcf4 border colors'
);

// 4. Dashboard mobile readiness rows link to $feeSetupUrl + cache-busted CSS
$dashPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting_admin/dashboard.php');
p14dAssert(
    str_contains($dashPhp, 'academic-pillar-dashboards.css?v=4')
    && substr_count($dashPhp, 'title="Open selected term schedule in Fee Setup"') >= 2,
    'accounting_admin/dashboard.php bumps CSS version and links both desktop and mobile readiness rows to selected-term Fee Setup'
);

// 5. School Sales catalog dark-mode CSS, centered modals, and responsive movement ledger
$ssCss = (string) file_get_contents($root . '/modules/payment/assets/css/school-sales-catalog.css');
$ssPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting_admin/school-sales-catalog.php');
$ssInvJs = (string) file_get_contents($root . '/modules/payment/assets/js/school-sales-inventory-admin.js');
p14dAssert(
    str_contains($ssCss, '[data-theme="dark"] .school-sales-catalog .catalog-list')
    && str_contains($ssCss, '[data-theme="dark"] .school-sales-catalog .catalog-meta'),
    'school-sales-catalog.css provides explicit dark-mode surface & border styling'
);
p14dAssert(
    str_contains($ssPhp, 'school-sales-catalog.css?v=2')
    && str_contains($ssPhp, 'school-sales-inventory-admin.js?v=5')
    && substr_count($ssPhp, 'modal-dialog-centered') >= 2,
    'school-sales-catalog.php uses consistent modal-dialog-centered on both modals and cache-busted Phase 4/5 assets'
);
p14dAssert(
    str_contains($ssInvJs, 'r.available_qty ?? r.stock_on_hand ?? 0')
    && !str_contains($ssInvJs, 'Number(r.stock_on_hand ?? 0)')
    && str_contains($ssInvJs, 'mgr-status-pill is-neutral')
    && str_contains($ssInvJs, 'Loading movement ledger for Variant #')
    && str_contains($ssInvJs, 'Inventory movements mobile list')
    && str_contains($ssInvJs, 'ti ti-alert-circle'),
    'school-sales-inventory-admin.js reads live available_qty (never stock_on_hand-only) and renders theme-aware movement pills + mobile cards'
);

// 6. Legacy fee-setup-configuration.php + fee-setup.css dark mode & FS-T10 read-only freeze
$legacyPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/fee-setup-configuration.php');
$legacyCss = (string) file_get_contents($root . '/modules/payment/assets/css/fee-setup.css');
p14dAssert(
    str_contains($legacyPhp, "'read_only' => true")
    && str_contains($legacyPhp, "requirePaymentPermission('fee.view')")
    && str_contains($legacyPhp, 'fee-setup.css?v=4')
    && str_contains($legacyPhp, 'fee-setup.js?v=7')
    && str_contains($legacyPhp, 'fee-modal-surface')
    && str_contains($legacyCss, '[data-theme="dark"] .fee-setup .fee-accordion-item'),
    'Legacy fee-setup-configuration.php preserves FS-T10 read-only freeze while aligning dark-mode surfaces and Tabler icons'
);

echo "\nPhase 14D Accounting Admin Phase 4 UI Polish Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
