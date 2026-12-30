<?php
declare(strict_types=1);

/**
 * Phase 18D: Cross-Portal Staff UI/UX Polish Regression Suite (Batches 1–4).
 *
 * Verifies:
 *  1. Shared button hover elevation, back-button (.pms-btn-back), required/optional badges,
 *     and dark-mode parity in payment-components.css & payment-theme-compat.css.
 *  2. Accounting Admin process-first tab ordering (Academic Terms -> Fee Catalogue -> Fee Schedule;
 *     Product Categories -> Items & Pricing -> Inventory & Stock), Academic/Non-Academic cards,
 *     inline form validation, and plain-English dashboard labels.
 *  3. Accounting Manager plain-English KPI cards, balanced Pending Reminders grid, side-by-side
 *     School Sales date range toolbar, and Manager Read-Only Payment Concerns single-row toolbar & drawer.
 *  4. Accounting Officer clean Dashboard (AY/Sem term bar, no bottom state clutter, unified 2-column grid),
 *     Ready-to-Bill icons & hover parity, Payment Concern duty-status unselect (Offline) in backend & UI,
 *     and Bank Recon / History / SOA icon & back-button parity.
 *  5. Cashier Portal Tabler icons across all pages/JS, inline SVG icons on standalone print-receipt.php,
 *     Quick Actions panel framing, balanced Change/Closing/Damage layouts, and strict guardrails.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

$assert = static function (bool $cond, string $label) use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
};

$read = static function (string $rel) use ($root): string {
    $path = $root . '/' . $rel;
    if (!is_file($path)) {
        throw new RuntimeException("Missing file: {$rel}");
    }
    return (string) file_get_contents($path);
};

// -------------------------------------------------------------------------
// 1. Shared Button System, Hover Elevation, Back Buttons & Validation CSS
// -------------------------------------------------------------------------
$compCss = $read('modules/payment/assets/css/payment-components.css');
$themeCss = $read('modules/payment/assets/css/payment-theme-compat.css');
$adminCss = $read('modules/payment/assets/css/accounting-admin-dashboard.css');
$feeTabsCss = $read('modules/payment/assets/css/fee-setup-tabs.css');

$assert(
    str_contains($compCss, '.sms-app .sms-main .btn')
    && str_contains($compCss, 'display: inline-flex;')
    && str_contains($compCss, '.sms-app .sms-main .pms-btn-back')
    && str_contains($compCss, '.btn-outline-success.is-active-status')
    && str_contains($compCss, '.btn-outline-warning.is-active-status')
    && str_contains($compCss, '.pms-req-badge')
    && str_contains($compCss, '.pms-opt-badge'),
    'payment-components.css defines unified icon-button alignment, hover elevation, .pms-btn-back, active status toggles, and required/optional badges'
);

$assert(
    str_contains($themeCss, '.pms-btn-back')
    && str_contains($themeCss, '.pms-req-badge')
    && str_contains($themeCss, '.btn-outline-primary'),
    'payment-theme-compat.css provides dark-mode parity for buttons, back buttons, and validation badges'
);

$assert(
    str_contains($compCss, '.pms-date-range-toolbar')
    && str_contains($compCss, '.pms-filter-bar')
    && str_contains($adminCss, '.mgr-kv-grid')
    && str_contains($adminCss, 'grid-template-columns: repeat(auto-fit'),
    'Shared CSS includes side-by-side date range toolbar, single-row filter bar, drawer kv-grid, and balanced auto-fit reminders grid'
);

$assert(
    str_contains($feeTabsCss, '.fs-cat-section-card')
    && str_contains($feeTabsCss, '.fs-step-num'),
    'fee-setup-tabs.css styles Academic/Non-Academic catalogue section cards and numbered process steps'
);

// -------------------------------------------------------------------------
// 2. Batch 1 — Accounting Admin Process-First Ordering, Cards & Validation
// -------------------------------------------------------------------------
$feeSetupPhp = $read('modules/payment/pages/accounting/fee-setup.php');
$posTerms = strpos($feeSetupPhp, 'id="tabbtn-terms"');
$posCat = strpos($feeSetupPhp, 'id="tabbtn-catalogue"');
$posSch = strpos($feeSetupPhp, 'id="tabbtn-schedule"');
$assert(
    $posTerms !== false && $posCat !== false && $posSch !== false && $posTerms < $posCat && $posCat < $posSch,
    'Fee Setup renders process-first tab order: 1. Academic Terms -> 2. Fee Catalogue -> 3. Fee Schedule'
);

$feeCatJs = $read('modules/payment/assets/js/fee-setup-catalogue.js');
$assert(
    str_contains($feeCatJs, 'fs-cat-section-card') && str_contains($feeCatJs, 'pms-req-badge'),
    'Fee Setup Catalogue renders Academic & Non-Academic section cards and required/optional validation badges'
);

$ssCatalogPhp = $read('modules/payment/pages/accounting_admin/school-sales-catalog.php');
$posSsCat = strpos($ssCatalogPhp, 'id="btnTabSsCategories"');
$posSsItems = strpos($ssCatalogPhp, 'id="btnTabSsItems"');
$posSsInv = strpos($ssCatalogPhp, 'id="btnTabSsInventory"');
$assert(
    $posSsCat !== false && $posSsItems !== false && $posSsInv !== false && $posSsCat < $posSsItems && $posSsItems < $posSsInv,
    'School Item Configuration renders process-first tab order: 1. Product Categories -> 2. Items & Pricing -> 3. Inventory & Stock'
);

$assert(
    str_contains($ssCatalogPhp, 'pms-step-flow') && str_contains($ssCatalogPhp, 'pms-req-badge'),
    'School Item Configuration displays process-first flow bar and required/optional field badges'
);

$adminDashPhp = $read('modules/payment/pages/accounting_admin/dashboard.php');
$assert(
    !str_contains($adminDashPhp, 'MISSING ACTIVE SCHEDULE')
    && str_contains($adminDashPhp, 'Check if your academic terms, tuition &amp; fee rates, and school items are ready for student billing.'),
    'Accounting Admin Dashboard uses clear plain-English subtitle and KPI labels'
);

// -------------------------------------------------------------------------
// 3. Batch 2 — Accounting Manager KPIs, Cash Sales Date Picker & Read-Only Concerns
// -------------------------------------------------------------------------
$mgrDashPhp = $read('modules/payment/pages/accounting_manager/dashboard.php');
$mgrDashJs = $read('modules/payment/assets/js/accounting-admin-dashboard.js');
$assert(
    str_contains($mgrDashJs, 'Walk-In Cash Payments')
    && str_contains($mgrDashJs, 'Online QR Ph Payments')
    && str_contains($mgrDashJs, 'Total Tuition & Fee Collections')
    && str_contains($mgrDashJs, 'Bank Transfer Payments (AUB)')
    && str_contains($mgrDashJs, 'Unpaid Student Balances')
    && str_contains($mgrDashJs, 'Collection Rate')
    && str_contains($mgrDashPhp, 'ti-history'),
    'Accounting Manager Dashboard uses plain-English KPI card titles and iconified Full History button'
);

$bulkAppPhp = $read('modules/payment/pages/accounting_manager/bulk-billing-approvals.php');
$assert(
    str_contains($bulkAppPhp, 'pms-btn-back') && str_contains($bulkAppPhp, 'ti-arrow-left'),
    'Accounting Manager Bulk Billing Approvals uses standardized .pms-btn-back button'
);

$reportPhp = $read('modules/payment/pages/accounting/collection-reporting-integrated.php');
$assert(
    str_contains($reportPhp, 'pms-date-range-toolbar')
    && str_contains($reportPhp, 'id="ssRepStart"')
    && str_contains($reportPhp, 'id="ssRepEnd"')
    && str_contains($reportPhp, 'w-auto')
    && str_contains($reportPhp, 'ti-refresh'),
    'Collection Reporting School Sales card renders compact side-by-side From/To date pickers and Refresh icon'
);

$concernPhp = $read('modules/payment/pages/accounting/payment-concern-portal.php');
$branchMarker = "<?php else: ?>\n<link rel=\"stylesheet\" href=\"<?= BASE_URL ?>/modules/payment/assets/css/payment-operational-tables.css\">";
$branchMarkerCrlf = str_replace("\n", "\r\n", $branchMarker);
$mgrSplit = str_contains($concernPhp, $branchMarkerCrlf)
    ? explode($branchMarkerCrlf, $concernPhp, 2)
    : explode($branchMarker, $concernPhp, 2);
$mgrBranch = $mgrSplit[0] ?? '';
$offBranch = $mgrSplit[1] ?? '';

$assert(
    str_contains($mgrBranch, 'pms-filter-bar')
    && str_contains($mgrBranch, 'mgr-kv-grid')
    && str_contains($mgrBranch, 'id="mgrConcernSearch"')
    && str_contains($mgrBranch, 'id="mgrConcernStatusFilter"'),
    'Manager Read-Only Payment Concerns uses single-row .pms-filter-bar and upgraded .mgr-kv-grid drawer layout'
);

// -------------------------------------------------------------------------
// 4. Batch 3 — Accounting Officer Dashboard, Ready-to-Bill, Duty Unselect & Subpages
// -------------------------------------------------------------------------
$offDashPhp = $read('modules/payment/pages/accounting/dashboard-integrated.php');
$offDashJs = $read('modules/payment/assets/js/accounting-officer-dashboard.js');
$assert(
    !str_contains($offDashPhp, 'id="officerDashboardState"')
    && !str_contains($offDashPhp, 'id="officerDashboardUpdated"')
    && str_contains($offDashPhp, 'ap-term-bar')
    && str_contains($offDashPhp, 'id="officerRefreshBtn"')
    && str_contains($offDashJs, 'if (stateEl)')
    && str_contains($offDashJs, 'if (updatedEl)'),
    'Officer Dashboard removes bottom status strip, frames AY/Semester in .ap-term-bar, and null-guards JS refs'
);

$readyCss = $read('modules/payment/assets/css/ready-to-bill.css');
$readyPhp = $read('modules/payment/pages/accounting/student-billing-invoicing.php');
$assert(
    !str_contains($readyCss, '.ready-billing .btn-outline-primary')
    && str_contains($readyPhp, 'ti-alert-triangle')
    && str_contains($readyPhp, 'ti-filter')
    && str_contains($readyPhp, 'ti-refresh'),
    'Ready-to-Bill removes flat outline override and includes Tabler icons on queue filter and action buttons'
);

$availSvc = $read('modules/payment/includes/PaymentConcernAvailabilityService.php');
$pcwJs = $read('modules/payment/assets/js/payment-concern-workspace.js');
$assert(
    str_contains($availSvc, 'self::ALL_STATUSES')
    && str_contains($pcwJs, "status === currentOwnStatus && (status === 'Available' || status === 'Busy')")
    && str_contains($pcwJs, 'is-active-status')
    && str_contains($offBranch, 'id="pcwBtnAvailable"')
    && str_contains($offBranch, 'id="pcwBtnBusy"')
    && str_contains($offBranch, 'pms-filter-bar')
    && str_contains($offBranch, 'ti-zoom-in'),
    'Officer Payment Concerns supports duty-status unselect (Offline) in backend & UI, active toggle state, and aligned search+filter toolbar'
);

$bankPhp = $read('modules/payment/pages/accounting/bank-reconciliation.php');
$soaPhp = $read('modules/payment/pages/accounting/view-soa.php');
$histPhp = $read('modules/payment/pages/accounting/payment-history-ledger-system.php');
$assert(
    str_contains($bankPhp, 'pms-btn-back')
    && str_contains($soaPhp, 'pms-btn-back')
    && str_contains($histPhp, 'ti-filter')
    && str_contains($histPhp, 'ti-rotate-2'),
    'Bank Reconciliation, View SOA, and Payment History apply .pms-btn-back and Tabler action icons'
);

// -------------------------------------------------------------------------
// 5. Batch 4 — Cashier Portal Icons, Card Placement & Receipt SVG Polish
// -------------------------------------------------------------------------
$cashDashPhp = $read('modules/payment/pages/cashier/dashboard.php');
$cashCollectPhp = $read('modules/payment/pages/cashier/payment-collection-portal.php');
$cashItemsPhp = $read('modules/payment/pages/cashier/school-items-panel.php');
$cashVoidPhp = $read('modules/payment/pages/cashier/school-sale-void-requests.php');
$cashHistPhp = $read('modules/payment/pages/cashier/walk-in-transaction-history.php');
$cashPrintPhp = $read('modules/payment/pages/cashier/print-receipt.php');
$closingJs = $read('modules/payment/assets/js/school-sales-closing-workspace.js');
$voidJs = $read('modules/payment/assets/js/cashier-sale-void-requests.js');
$creditJs = $read('modules/payment/assets/js/cashier-credit-refunds.js');

$assert(
    str_contains($cashDashPhp, 'Cashier quick actions panel')
    && str_contains($cashDashPhp, 'ti-arrow-right')
    && str_contains($cashDashPhp, 'accounting-admin-dashboard.css?v=9'),
    'Cashier Dashboard frames Quick Actions in .accounting-panel and iconifies View All'
);

$assert(
    str_contains($cashCollectPhp, 'id="btnSearchStudent"><i class="ti ti-search"')
    && str_contains($cashCollectPhp, 'ti-checks')
    && str_contains($cashCollectPhp, 'ti-eraser')
    && str_contains($cashCollectPhp, 'pms-btn-back'),
    'Cashier Payment Collection iconifies Find, Quick Amount/Tender, and uses .pms-btn-back in confirmation modal'
);

$assert(
    str_contains($cashItemsPhp, 'id="findSaleStudent" class="btn btn-primary fw-semibold"><i class="ti ti-search"')
    && str_contains($cashItemsPhp, 'id="ssBtnOpenShift"') && str_contains($cashItemsPhp, 'ti-lock-open')
    && str_contains($cashItemsPhp, 'id="ssBtnSubmitClosing"') && str_contains($cashItemsPhp, 'ti-send')
    && str_contains($cashItemsPhp, 'id="ssBtnReportDamage"') && str_contains($cashItemsPhp, 'ti-alert-triangle')
    && str_contains($cashItemsPhp, 'id="ssBtnInspectReturn"') && str_contains($cashItemsPhp, 'ti-clipboard-check'),
    'Cashier School Items POS & Daily Cash Closing iconifies all controls and balances closing/damage forms'
);

$assert(
    str_contains($cashVoidPhp, 'id="btnCashCreditSearch"><i class="ti ti-search"')
    && str_contains($cashHistPhp, 'ti-rotate-2')
    && str_contains($closingJs, 'ti-arrow-right-circle')
    && str_contains($closingJs, 'ti-circle-check')
    && str_contains($voidJs, 'ti-receipt-refund')
    && str_contains($voidJs, 'ti-cash-banknote')
    && str_contains($creditJs, 'ti-cash-banknote'),
    'Cashier Void Requests, Transaction History, and JS workspaces include Tabler icons on all action buttons'
);

$assert(
    str_contains($cashPrintPhp, '<svg ')
    && str_contains($cashPrintPhp, 'Return to Counter')
    && str_contains($cashPrintPhp, 'Print Student Copy')
    && (bool) preg_match('/display:\s*inline-flex/', $cashPrintPhp)
    && str_contains($cashPrintPhp, 'BESTLINK COLLEGE OF THE PHILIPPINES, INC.')
    && str_contains($cashPrintPhp, 'INVOICE')
    && str_contains($cashPrintPhp, '(EXEMPT)')
    && str_contains($cashPrintPhp, 'SOLD TO:')
    && str_contains($cashPrintPhp, 'TOTAL AMOUNT DUE')
    && str_contains($cashPrintPhp, "STUDENT'S COPY"),
    'Standalone Cashier Print Receipt page uses inline SVG icons, flex toolbar buttons, and official BCP Invoice (Exempt) layout'
);

// -------------------------------------------------------------------------
// 6. Global Guardrails — Zero Forbidden Libraries, Dialogs, or Float Math
// -------------------------------------------------------------------------
$checkedFiles = [
    'modules/payment/pages/accounting/fee-setup.php',
    'modules/payment/pages/accounting_admin/dashboard.php',
    'modules/payment/pages/accounting_admin/school-sales-catalog.php',
    'modules/payment/pages/accounting_manager/dashboard.php',
    'modules/payment/pages/accounting_manager/bulk-billing-approvals.php',
    'modules/payment/pages/accounting/collection-reporting-integrated.php',
    'modules/payment/pages/accounting/dashboard-integrated.php',
    'modules/payment/pages/accounting/student-billing-invoicing.php',
    'modules/payment/pages/accounting/payment-concern-portal.php',
    'modules/payment/pages/accounting/bank-reconciliation.php',
    'modules/payment/pages/accounting/payment-history-ledger-system.php',
    'modules/payment/pages/accounting/view-soa.php',
    'modules/payment/pages/cashier/dashboard.php',
    'modules/payment/pages/cashier/payment-collection-portal.php',
    'modules/payment/pages/cashier/school-items-panel.php',
    'modules/payment/pages/cashier/school-sale-void-requests.php',
    'modules/payment/pages/cashier/walk-in-transaction-history.php',
    'modules/payment/pages/cashier/print-receipt.php',
];

$guardrailViolations = [];
foreach ($checkedFiles as $rel) {
    $src = $read($rel);
    if (preg_match('/cdn\.tailwindcss\.com|fonts\.googleapis\.com\/css2\?family=Material|class="[^"]*\bfas\s+fa-/i', $src)) {
        $guardrailViolations[] = "{$rel}: forbidden CDN or FontAwesome class";
    }
    if (preg_match('/\bwindow\.(alert|confirm|prompt)\s*\(/', $src)) {
        $guardrailViolations[] = "{$rel}: raw browser dialog call";
    }
}
$assert($guardrailViolations === [], 'Zero forbidden CDN, FontAwesome, or raw browser dialog regressions across all 18 polished portal pages (' . implode('; ', $guardrailViolations) . ')');

echo "\nPhase 18D Cross-Portal UI Polish Summary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
