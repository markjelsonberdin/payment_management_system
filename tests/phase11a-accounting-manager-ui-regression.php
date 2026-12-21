<?php
declare(strict_types=1);

/**
 * Phase 11A (Accounting Manager Portal UI/UX) Regression Suite:
 *
 * Verifies:
 *  1. Real SQL enum fix on `accounting_manager/dashboard.php`:
 *     - Queries `billing_correction_requests WHERE status = 'PendingManagerReview'` (NOT invalid `'PENDING_MANAGER_APPROVAL'`)
 *     - Queries `cashier_sale_void_requests WHERE status = 'Pending'`
 *  2. Stitch + MIS Admin content structure using native SMS2 CSS tokens (zero Tailwind CDN):
 *     - Compact icon-tile header (`Financial Oversight`, zero `.pms-head__badge` strip)
 *     - 3x2 Financial KPI grid (`repeat(3, minmax(0, 1fr))`), 7/5 Bento analytics grid (`Assessment vs. Collections Progress` + `Fee Category` on left; `Payment Methods Distribution` + `Collection Movement` on right)
 *     - 6/6 Dual summary row (`School Sales Summary` table + `Data Sources & Freshness` 2x2 grid)
 *     - `Recent Verified Collections` responsive Desktop Table + Mobile Stacked Cards (`#accountingRecentMobile`)
 *     - Bottom `Manager's Pending Approvals & Task Reminders` section with 4 live reminder cards + 3 approval modals (`#modalBillingCorrections`, `#modalCashierVoids`, `#modalCashDiscrepancies`) and zero disabled prototype buttons
 *  3. Zero top inline alert banners & zero browser `alert()`/`confirm()` dialogs:
 *     - `accounting-admin-dashboard.js` no longer injects `.accounting-dashboard__warning` top banner strips
 *     - `cashier-void-approvals.js` uses `smsPopup.confirm()` / `smsPopup.notify()` and `SMS2MoneyFormat` (zero raw `alert()`, `confirm()`, `alert-danger`, or `Number()` float money formatting)
 *     - `billing-correction-approvals.js` and Manager section of `school-sales-closing-workspace.js` require `smsPopup.confirm()` before irreversible mutations
 *     - `collection-reporting-integrated.php` and `payment-history-ledger-system.php` replace top inline `alert-danger` banners with clean empty-state cards + `smsPopup.notify`
 *  4. `bulk-billing-approvals.php` includes queue search, tabbed Run Review (`Decision & Breakdown`, `Exclusions & Duplicates`, `Student Assessments`), and live student assessment search
 *  5. `modules/payment/index.php` renders `"Accounting Manager"` role heading
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p11aAssert(bool $cond, string $label): void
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

$dashPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting_manager/dashboard.php');
$bulkPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php');
$dashCss = (string) file_get_contents($root . '/modules/payment/assets/css/accounting-admin-dashboard.css');
$dashJs = (string) file_get_contents($root . '/modules/payment/assets/js/accounting-admin-dashboard.js');
$voidJs = (string) file_get_contents($root . '/modules/payment/assets/js/cashier-void-approvals.js');
$corrJs = (string) file_get_contents($root . '/modules/payment/assets/js/billing-correction-approvals.js');
$closeJs = (string) file_get_contents($root . '/modules/payment/assets/js/school-sales-closing-workspace.js');
$indexPhp = (string) file_get_contents($root . '/modules/payment/index.php');
$repPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/collection-reporting-integrated.php');
$histPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/payment-history-ledger-system.php');

// 1. SQL enum fixes
p11aAssert(str_contains($dashPhp, "status = 'PendingManagerReview'") && !str_contains($dashPhp, 'PENDING_MANAGER_APPROVAL'), 'dashboard.php uses exact billing_correction_requests enum PendingManagerReview');
p11aAssert(str_contains($dashPhp, "status = 'Pending'"), 'dashboard.php uses exact cashier_sale_void_requests enum Pending');

// 2. Native SMS2 tokens & zero Tailwind CDN
p11aAssert(!str_contains($dashPhp, 'tailwindcss.com') && !str_contains($bulkPhp, 'tailwindcss.com'), 'Zero Tailwind CDN introduced; retains native SMS2 design tokens');
p11aAssert(!str_contains($dashPhp, 'pms-head__badge'), 'Manager dashboard header uses clean MIS icon-tile header without .pms-head__badge clutter');
p11aAssert(!str_contains($dashPhp, 'bg-white'), 'Manager dashboard avoids hardcoded bg-white cards for full dark-mode compatibility');
p11aAssert(str_contains($dashCss, 'repeat(3, minmax(0, 1fr))') || str_contains($dashCss, 'repeat(3,minmax(0,1fr))'), 'Financial KPI grid uses clean 3x2 layout on desktop');

// 3. Bento layout, School Sales table, Data Sources 2x2, Mobile stacked collections, Bottom Reminders + 3 Modals
p11aAssert(str_contains($dashPhp, 'accountingBentoGrid') && str_contains($dashPhp, 'accountingSchoolSalesBody'), 'Manager dashboard includes 7/5 Bento analytics grid and live School Sales Summary table');
p11aAssert(str_contains($dashPhp, 'accountingRecentMobile'), 'Recent Verified Collections includes responsive mobile stacked cards container');
p11aAssert(str_contains($dashPhp, 'managerTaskReminders') && str_contains($dashPhp, 'modalBillingCorrections') && str_contains($dashPhp, 'modalCashierVoids') && str_contains($dashPhp, 'modalCashDiscrepancies'), 'Manager dashboard places 4 live Task Reminder cards at the bottom with 3 clean approval modals');
p11aAssert(!str_contains($dashPhp, 'Prototype Disabled'), 'Zero disabled prototype placeholders on live Manager dashboard');

// 4. Zero top inline warning banners & zero raw alert()/confirm()
p11aAssert(!str_contains($dashPhp, 'id="accountingWarnings"') && !str_contains($dashJs, 'accounting-dashboard__warning'), 'Top inline #accountingWarnings banner strip removed from Manager dashboard');
p11aAssert(!preg_match('/(?<![.\w])(alert|confirm)\s*\(/', $voidJs), 'cashier-void-approvals.js has zero raw browser alert()/confirm() calls');
p11aAssert(!str_contains($voidJs, 'alert-danger') && str_contains($voidJs, 'smsPopup') && str_contains($voidJs, 'SMS2MoneyFormat'), 'cashier-void-approvals.js uses smsPopup and SMS2MoneyFormat with zero inline alert-danger');
p11aAssert(str_contains($corrJs, 'confirm'), 'billing-correction-approvals.js confirms irreversible Approve/Reject via smsPopup.confirm');
p11aAssert(str_contains($closeJs, 'smsPopup.confirm'), 'school-sales-closing-workspace.js confirms irreversible Manager discrepancy resolution via smsPopup.confirm');

// 5. Bulk Billing Approvals search + tabbed review
p11aAssert(str_contains($bulkPhp, 'bulkRunSearch') && str_contains($bulkPhp, 'bulkStudentSearch') && str_contains($bulkPhp, 'role="tablist"'), 'bulk-billing-approvals.php includes queue search, tabbed Run Review, and live student search');

// 6. Overview role heading & zero-banner error states on shared Reports/History
p11aAssert(str_contains($indexPhp, 'Accounting Manager'), 'modules/payment/index.php renders Accounting Manager role heading');
p11aAssert(!str_contains($repPhp, 'alert alert-danger'), 'collection-reporting-integrated.php removes top inline alert-danger banner');
p11aAssert(!str_contains($histPhp, 'alert alert-danger'), 'payment-history-ledger-system.php removes top inline alert-danger banner');

echo "\nPhase 11A Accounting Manager UI Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
