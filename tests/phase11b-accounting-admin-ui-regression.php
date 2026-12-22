<?php
declare(strict_types=1);

/**
 * Phase 11B (Accounting Admin Portal UI/UX) Regression Suite:
 *
 * Verifies:
 *  1. Accounting Admin Dashboard (`accounting_admin/dashboard.php`):
 *     - Uses active `fee-setup.php` when `paymentFeeSetupTabsEnabled()` is true (no stale link to frozen legacy page)
 *     - Uses compact MIS/Stitch icon-tile `.mgr-header` without `.pms-head__badge` strip
 *     - Preserves `report.admin_dashboard.view`, `Fee Setup &amp; Term Readiness`, zero Manager analytics duplication
 *  2. Fee Policies (`accounting_admin/payment-fee-policy.php`):
 *     - Zero top inline `alert alert-danger` banner and zero raw `style="display:block"` static modal
 *     - Uses compact `.mgr-header` + `fee.manage` `.mgr-code-pill` + 3-card Status Summary strip
 *     - Uses selectable radio-cards (`policy-radio-card`) + `smsPopup.confirm()` before saving + `smsPopup.notify()` for flash messages
 *     - Includes responsive mobile stacked cards (`mgr-mobile-cards`) and semantic soft audit status pills
 *     - Preserves no duplicate `>Accounting Admin Dashboard</a>` link
 *  3. School Item Configuration (`accounting_admin/school-sales-catalog.php` + JS):
 *     - Zero top inline `#catalogAlert` banner (`school-sales-catalog.js` routes feedback via `smsPopup.notify` and formats money via `SMS2MoneyFormat`)
 *     - Uses compact `.mgr-header` + `Non-Academic Catalog` `.mgr-code-pill` + 4 live KPI cards (`kpiSsActiveItems`, `kpiSsDraftItems`, `kpiSsCategories`, `kpiSsLowStock`)
 *     - Dedicated 3-tab workspace (`tabSsItems`, `tabSsCategories`, `tabSsInventory`) + mobile stacked cards (`ssAdminCategoriesMobile`, `ssAdminInventoryMobile`)
 *     - Zero hardcoded `bg-light-subtle` or Tailwind CDN
 *  4. Fee Setup (`accounting/fee-setup.php` + `fee-setup-tabs.css`):
 *     - Compact MIS/Stitch `.mgr-header` icon-tile (`Accounting Admin` `.mgr-code-pill`) while preserving `#termsPageActions`, `#schedulePageActions`, `#cataloguePageActions` and all 3 tabs
 *     - `3px` top primary accent on `.fs-termbar`
 *  5. Zero Tailwind CDN, zero Material Symbols CDN, zero raw browser `alert()`/`confirm()` across Phase 11B assets
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p11bAssert(bool $cond, string $label): void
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

$dashPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting_admin/dashboard.php');
$policyPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting_admin/payment-fee-policy.php');
$catalogPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting_admin/school-sales-catalog.php');
$catalogJs = (string) file_get_contents($root . '/modules/payment/assets/js/school-sales-catalog.js');
$invJs = (string) file_get_contents($root . '/modules/payment/assets/js/school-sales-inventory-admin.js');
$feeSetupPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/fee-setup.php');
$feeSetupCss = (string) file_get_contents($root . '/modules/payment/assets/css/fee-setup-tabs.css');

// 1. Zero Tailwind / Material Symbols CDN across all 4 Accounting Admin screens
p11bAssert(
    !str_contains($dashPhp, 'tailwindcss.com')
    && !str_contains($policyPhp, 'tailwindcss.com')
    && !str_contains($catalogPhp, 'tailwindcss.com')
    && !str_contains($feeSetupPhp, 'tailwindcss.com')
    && !str_contains($policyPhp, 'Material+Symbols')
    && !str_contains($catalogPhp, 'Material+Symbols'),
    'Zero Tailwind CDN or Material Symbols CDN introduced in Accounting Admin portal'
);

// 2. Accounting Admin Dashboard (`dashboard.php`)
p11bAssert(
    str_contains($dashPhp, 'paymentFeeSetupTabsEnabled()') && str_contains($dashPhp, 'fee-setup.php'),
    'accounting_admin/dashboard.php routes Go to Fee Setup to active fee-setup.php when tabs are enabled'
);
p11bAssert(
    str_contains($dashPhp, 'mgr-header') && !str_contains($dashPhp, 'pms-head__badge'),
    'accounting_admin/dashboard.php uses clean MIS/Stitch icon-tile header without .pms-head__badge strip'
);
p11bAssert(
    str_contains($dashPhp, 'Fee Setup &amp; Term Readiness') && str_contains($dashPhp, "requirePaymentPermission('report.admin_dashboard.view')") && !str_contains($dashPhp, 'AccountingReportingPageService'),
    'accounting_admin/dashboard.php preserves Term Readiness ownership without Manager financial analytics duplication'
);

// 3. Fee Policies (`payment-fee-policy.php`)
p11bAssert(
    !str_contains($policyPhp, 'alert alert-danger') && !str_contains($policyPhp, 'style="display:block;background:rgba(0,0,0,.45)"'),
    'payment-fee-policy.php removes top inline alert-danger banner and raw static modal'
);
p11bAssert(
    str_contains($policyPhp, 'mgr-header')
    && !str_contains($policyPhp, 'pms-head__badge')
    && str_contains($policyPhp, 'mgr-code-pill">fee.manage</span>')
    && str_contains($policyPhp, 'Online Payments Only'),
    'payment-fee-policy.php renders Stitch icon-tile header, fee.manage code pill, and 3-card status summary'
);
p11bAssert(
    str_contains($policyPhp, 'policy-radio-card')
    && str_contains($policyPhp, 'smsPopup.confirm')
    && str_contains($policyPhp, 'smsPopup.notify')
    && str_contains($policyPhp, 'mgr-mobile-cards')
    && !str_contains($policyPhp, '>Accounting Admin Dashboard</a>'),
    'payment-fee-policy.php uses selectable radio cards, smsPopup confirm/notify, mobile cards, and no duplicate dashboard shortcut'
);

// 4. School Item Configuration (`school-sales-catalog.php` + JS)
p11bAssert(
    !str_contains($catalogPhp, 'id="catalogAlert"')
    && !str_contains($catalogPhp, 'pms-head__badge')
    && !str_contains($catalogPhp, 'bg-light-subtle')
    && str_contains($catalogPhp, 'mgr-header')
    && str_contains($catalogPhp, 'Non-Academic Catalog'),
    'school-sales-catalog.php removes top #catalogAlert banner and uses clean MIS/Stitch header + native tokens'
);
p11bAssert(
    str_contains($catalogPhp, 'kpiSsActiveItems')
    && str_contains($catalogPhp, 'kpiSsDraftItems')
    && str_contains($catalogPhp, 'kpiSsCategories')
    && str_contains($catalogPhp, 'kpiSsLowStock'),
    'school-sales-catalog.php renders 4 live KPI summary cards'
);
p11bAssert(
    str_contains($catalogPhp, 'tabSsItems')
    && str_contains($catalogPhp, 'tabSsCategories')
    && str_contains($catalogPhp, 'tabSsInventory')
    && str_contains($catalogPhp, 'ssAdminCategoriesMobile')
    && str_contains($catalogPhp, 'ssAdminInventoryMobile'),
    'school-sales-catalog.php implements dedicated 3-tab workspace with responsive mobile stacked cards'
);
p11bAssert(
    str_contains($catalogJs, 'smsPopup')
    && str_contains($catalogJs, 'SMS2MoneyFormat')
    && !str_contains($catalogJs, "byId('catalogAlert')")
    && !preg_match('/(?<![.\w])(alert|confirm)\s*\(/', $catalogJs)
    && !preg_match('/(?<![.\w])(alert|confirm)\s*\(/', $invJs),
    'School Sales catalog/inventory JS uses smsPopup and SMS2MoneyFormat with zero top alert banner or raw alert()/confirm()'
);

// 5. Fee Setup (`fee-setup.php` + `fee-setup-tabs.css`)
p11bAssert(
    str_contains($feeSetupPhp, 'mgr-header')
    && str_contains($feeSetupPhp, 'mgr-code-pill">Accounting Admin</span>')
    && str_contains($feeSetupPhp, 'id="termsPageActions"')
    && str_contains($feeSetupPhp, 'id="schedulePageActions"')
    && str_contains($feeSetupPhp, 'id="cataloguePageActions"')
    && str_contains($feeSetupPhp, 'id="activateModal"')
    && str_contains($feeSetupPhp, 'id="fcCodesPanel"'),
    'fee-setup.php aligns header to Stitch/MIS icon-tile standard while preserving all 3 tabs, action containers, modals, and drawers'
);
p11bAssert(
    str_contains($feeSetupCss, 'border-top: 3px solid var(--sms-primary)'),
    'fee-setup-tabs.css applies institutional 3px top primary accent to the term selector bar'
);

echo "\nPhase 11B Accounting Admin UI Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
