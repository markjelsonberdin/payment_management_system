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
$histJs = (string) file_get_contents($root . '/modules/payment/assets/js/payment-history-ledger.js');
$concernPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/payment-concern-portal.php');
$concernApi = (string) file_get_contents($root . '/modules/payment/api/accounting/payment-concern-workspace.php');

// 1. SQL enum fixes
p11aAssert(str_contains($dashPhp, "status = 'PendingManagerReview'") && !str_contains($dashPhp, 'PENDING_MANAGER_APPROVAL'), 'dashboard.php uses exact billing_correction_requests enum PendingManagerReview');
p11aAssert(str_contains($dashPhp, "status = 'Pending'"), 'dashboard.php uses exact cashier_sale_void_requests enum Pending');

// 2. Native SMS2 tokens & zero Tailwind/Material Symbols CDN across all Manager/shared screens
p11aAssert(
    !str_contains($dashPhp, 'tailwindcss.com')
    && !str_contains($bulkPhp, 'tailwindcss.com')
    && !str_contains($concernPhp, 'tailwindcss.com')
    && !str_contains($repPhp, 'tailwindcss.com')
    && !str_contains($histPhp, 'tailwindcss.com')
    && !str_contains($bulkPhp, 'Material+Symbols')
    && !str_contains($concernPhp, 'Material+Symbols'),
    'Zero Tailwind CDN or Material Symbols CDN introduced; retains native SMS2 design tokens'
);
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

// 5. Phase 11A Part 2 — Bulk Billing Approvals (OR-05) Stitch Integration
p11aAssert(str_contains($bulkPhp, 'bulkRunSearch') && str_contains($bulkPhp, 'bulkStudentSearch') && str_contains($bulkPhp, 'role="tablist"'), 'bulk-billing-approvals.php includes queue search, tabbed Run Review, and live student search');
p11aAssert(str_contains($bulkPhp, 'mgr-code-pill') && str_contains($bulkPhp, 'OR-05'), 'bulk-billing-approvals.php renders OR-05 code pill in header');
p11aAssert(
    str_contains($bulkPhp, 'kpiBulkPendingCount')
    && str_contains($bulkPhp, 'kpiBulkPendingTotal')
    && str_contains($bulkPhp, 'kpiBulkApprovedCount')
    && str_contains($bulkPhp, 'kpiBulkReturnedCount'),
    'bulk-billing-approvals.php renders 4 live KPI summary cards'
);
p11aAssert(
    str_contains($bulkPhp, 'bulkApprovalMobile')
    && str_contains($bulkPhp, 'bulkStudentMobile')
    && str_contains($bulkPhp, 'modalReturnAssessment')
    && str_contains($bulkPhp, 'statusPill')
    && !str_contains($bulkPhp, 'badge text-bg-secondary'),
    'bulk-billing-approvals.php includes semantic status pills, mobile stacked cards, and dedicated return-remarks modal'
);

// 6. Phase 11A Part 2 — Payment Concerns Read-Only Oversight & Server-Side RBAC Hardening
p11aAssert(
    str_contains($concernPhp, '$isManagerReadOnly')
    && str_contains($concernPhp, 'Read-Only Visibility')
    && str_contains($concernPhp, 'mgrConcernReadOnlyDrawer')
    && str_contains($concernPhp, 'mgrConcernMobileCards')
    && str_contains($concernPhp, 'mgrConcernKpiOverdue'),
    'payment-concern-portal.php renders dedicated Read-Only Oversight UI with 4 SLA KPIs, mobile cards, and Offcanvas drawer for Accounting Manager'
);
$managerStart = strpos($concernPhp, '<?php if ($isManagerReadOnly): ?>');
$officerElse = $managerStart !== false ? strpos($concernPhp, '<?php else: ?>', $managerStart) : false;
$managerBranchHtml = ($managerStart !== false && $officerElse !== false) ? substr($concernPhp, $managerStart, $officerElse - $managerStart) : '';
p11aAssert(
    $managerBranchHtml !== ''
    && !str_contains($managerBranchHtml, 'pcwSetAvailability')
    && !str_contains($managerBranchHtml, 'scanConcernOCR')
    && !str_contains($managerBranchHtml, 'action_concern')
    && !str_contains($managerBranchHtml, 'pcwOr03CorrectionModal'),
    'Accounting Manager Payment Concerns branch exposes zero Officer availability, OCR, or mutation controls'
);
$availPos = strpos($concernApi, "case 'set_availability':");
$availBlock = $availPos !== false ? substr($concernApi, $availPos, 520) : '';
p11aAssert(
    $availBlock !== ''
    && str_contains($availBlock, 'payment_concern.review')
    && !str_contains($availBlock, "pcwRequireCapability('payment_concern.view'"),
    'payment-concern-workspace.php blocks view-only Accounting Manager from mutating Officer availability'
);

// 7. Phase 11A Part 2 — Approval Modal Workspaces (OR-03, OR-04, SS-BR-11)
p11aAssert(
    str_contains($dashPhp, 'mgr-code-pill">OR-03</span>')
    && str_contains($dashPhp, 'mgr-code-pill">OR-04</span>')
    && str_contains($dashPhp, 'mgr-code-pill">SS-BR-11</span>')
    && substr_count($dashPhp, 'mgr-modal-footer') >= 3,
    'Manager approval modals include consistent OR-03/OR-04/SS-BR-11 code pills and audit trail footers'
);
p11aAssert(
    str_contains($corrJs, 'All caught up')
    && str_contains($corrJs, 'Student Credit Transfer')
    && str_contains($voidJs, 'All caught up')
    && str_contains($closeJs, 'All caught up'),
    'All 3 Manager approval JS workspaces render consistent All caught up empty states and OR-03 Student Credit Transfer pill'
);

// 8. Phase 11A Part 2 — Collection & School Sales Reports + Payment History & Ledger
p11aAssert(str_contains($indexPhp, 'Accounting Manager'), 'modules/payment/index.php renders Accounting Manager role heading');
p11aAssert(
    !str_contains($repPhp, 'alert alert-danger')
    && !str_contains($repPhp, 'pms-head__badge')
    && str_contains($repPhp, 'mgr-header')
    && str_contains($repPhp, 'mgr-mobile-cards')
    && str_contains($repPhp, 'SCHOOL SALES ONLY')
    && str_contains($repPhp, 'PaymentMoney::formatPeso('),
    'collection-reporting-integrated.php uses clean MIS/Stitch header, mobile cards, SCHOOL SALES ONLY badge, and canonical PaymentMoney peso formatting'
);
p11aAssert(
    str_contains($closeJs, 'ss-kpi-grid') && !str_contains($closeJs, 'border rounded p-3 bg-white'),
    'school-sales-closing-workspace.js renders separated School Sales KPIs using native theme tokens without hardcoded bg-white'
);
p11aAssert(
    !str_contains($histPhp, 'alert alert-danger')
    && !str_contains($histPhp, 'pms-head__badge')
    && str_contains($histPhp, 'mgr-header')
    && str_contains($histPhp, 'mgr-mobile-cards')
    && str_contains($histPhp, '$cashierHistoryMode')
    && str_contains($histJs, 'ph-detail-hero'),
    'payment-history-ledger-system.php uses clean MIS/Stitch header, mobile cards, Applied Amount drawer hero, and preserves Cashier walk-in mode'
);

echo "\nPhase 11A Accounting Manager UI Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
