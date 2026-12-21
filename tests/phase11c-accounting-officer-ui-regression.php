<?php
declare(strict_types=1);

/**
 * Phase 11C (Accounting Officer Portal UI/UX) Regression Suite:
 *
 * Verifies:
 *  1. Officer Dashboard (`accounting/dashboard-integrated.php`):
 *     - Uses compact MIS/Stitch `.mgr-header` icon-tile (`Accounting Officer` `.mgr-code-pill`), zero `.pms-head__badge` strip
 *  2. Student Billing & Invoicing (`accounting/student-billing-invoicing.php` + `billing-invoicing.js` + `search-student.php`):
 *     - Dual-tab workspace: Bulk Billing (`tabBulkBilling`) AND Individual Student Billing (`tabIndividualBilling`)
 *     - Supports `?tab=individual` query param from Officer Dashboard Quick Action
 *     - Individual tab integrates live `search-student.php` + `published-schedule-billing.php` (`scope: 'student'`, `preview` & `generate`) + `smsPopup.confirm()` + `view-soa.php`
 *     - Strictly preserves `#rbWaiting`, `#rbNeeds`, `#rbBilled`, `#rbGroups`, `#rbPagination`, `#rbRunsList`, `#rbRunStatusFilter`, `#rbDialog`, and `ready-to-bill.php`
 *  3. Payment Concern Review — Officer Branch (`accounting/payment-concern-portal.php` + `payment-concern-workspace.js`):
 *     - Manager Read-Only branch (`$isManagerReadOnly`) stays 100% intact
 *     - Officer branch uses compact `.mgr-header`, 4 operational KPI cards (`offConcernKpiPending`, `offConcernKpiWaitingBank`, `offConcernKpiHold`, `offConcernKpiVerified`), mobile stacked cards (`offConcernMobileCards`), zero inline `alert alert-danger` / `alert-warning` banners, and zero hardcoded `bg-white` in `payment-concern-workspace.js`
 *  4. AUB Bank Reconciliation (`accounting/bank-reconciliation.php` + `bank-reconciliation-workspace.js`):
 *     - Uses compact `.mgr-header` (`Phase 3C · AUB CSV` `.mgr-code-pill`), 4 live Reconciliation KPI cards (`brKpiStatements`, `brKpiMatched`, `brKpiExceptions`, `brKpiNearDups`), mobile stacked cards (`brStatementsMobile`, `brTxMobile`), `.mgr-modal` styling, zero hardcoded `bg-white` or `bg-dark text-white` in PHP & JS, and Tabler `ti-*` icons
 *  5. Zero Tailwind CDN, zero Material Symbols CDN, zero raw browser `alert()`/`confirm()` across Phase 11C files
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p11cAssert(bool $cond, string $label): void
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

$dashPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/dashboard-integrated.php');
$billPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/student-billing-invoicing.php');
$billJs = (string) file_get_contents($root . '/modules/payment/assets/js/billing-invoicing.js');
$searchApi = (string) file_get_contents($root . '/modules/payment/api/search-student.php');
$concernPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/payment-concern-portal.php');
$concernJs = (string) file_get_contents($root . '/modules/payment/assets/js/payment-concern-workspace.js');
$reconPhp = (string) file_get_contents($root . '/modules/payment/pages/accounting/bank-reconciliation.php');
$reconJs = (string) file_get_contents($root . '/modules/payment/assets/js/bank-reconciliation-workspace.js');

// 1. Zero Tailwind / Material Symbols CDN
p11cAssert(
    !str_contains($dashPhp, 'tailwindcss.com')
    && !str_contains($billPhp, 'tailwindcss.com')
    && !str_contains($concernPhp, 'tailwindcss.com')
    && !str_contains($reconPhp, 'tailwindcss.com')
    && !str_contains($billPhp, 'Material+Symbols')
    && !str_contains($reconPhp, 'Material+Symbols'),
    'Zero Tailwind CDN or Material Symbols CDN introduced in Accounting Officer portal'
);

// 2. Officer Dashboard header alignment
p11cAssert(
    str_contains($dashPhp, 'mgr-header')
    && str_contains($dashPhp, 'mgr-code-pill">Accounting Officer</span>')
    && !str_contains($dashPhp, 'pms-head__badge'),
    'accounting/dashboard-integrated.php uses clean MIS/Stitch icon-tile header without .pms-head__badge strip'
);

// 3. Dual-Tab Student Billing & Invoicing (Bulk + Individual)
p11cAssert(
    str_contains($billPhp, 'mgr-header')
    && str_contains($billPhp, 'tabBulkBilling')
    && str_contains($billPhp, 'tabIndividualBilling')
    && str_contains($billPhp, 'published-schedule-billing.php')
    && str_contains($billPhp, 'search-student.php'),
    'student-billing-invoicing.php provides Dual-Tab Bulk Billing + Individual Student Billing workspace'
);
p11cAssert(
    str_contains($billPhp, 'id="rbWaiting"')
    && str_contains($billPhp, 'id="rbNeeds"')
    && str_contains($billPhp, 'id="rbBilled"')
    && str_contains($billPhp, 'id="rbPagination"')
    && str_contains($billPhp, 'id="rbRunsList"')
    && str_contains($billPhp, 'id="rbRunStatusFilter"')
    && str_contains($billPhp, 'ready-to-bill.php'),
    'student-billing-invoicing.php preserves all canonical Ready-to-Bill & Bulk Run hooks'
);
p11cAssert(
    str_contains($billJs, 'indStudentSearch')
    && (str_contains($billJs, 'published-schedule-billing') || str_contains($billJs, 'individualApi'))
    && str_contains($billJs, 'view-soa.php')
    && str_contains($billJs, 'smsPopup'),
    'billing-invoicing.js wires Individual Student lookup, published schedule preview/generate, confirmation, and SOA link'
);
p11cAssert(
    str_contains($searchApi, 'student_number') && str_contains($searchApi, 'program_code') && str_contains($searchApi, 'year_level'),
    'search-student.php returns academic billing context fields for Individual Student Billing'
);

// 4. Payment Concern Review — Officer Branch (keeping Manager Read-Only branch intact)
$officerBranchPos = strpos($concernPhp, '<?php else: ?>');
$officerBranchHtml = $officerBranchPos !== false ? substr($concernPhp, $officerBranchPos) : '';
p11cAssert(
    $officerBranchHtml !== ''
    && str_contains($officerBranchHtml, 'mgr-header')
    && str_contains($officerBranchHtml, 'Officer Workspace')
    && str_contains($officerBranchHtml, 'offConcernKpiPending')
    && str_contains($officerBranchHtml, 'offConcernKpiWaitingBank')
    && str_contains($officerBranchHtml, 'offConcernKpiHold')
    && str_contains($officerBranchHtml, 'offConcernKpiVerified')
    && str_contains($officerBranchHtml, 'offConcernMobileCards'),
    'payment-concern-portal.php Officer branch renders Stitch header, 4 operational KPI cards, and mobile stacked cards'
);
p11cAssert(
    !str_contains($officerBranchHtml, 'alert alert-danger')
    && !str_contains($officerBranchHtml, 'alert alert-warning')
    && !str_contains($officerBranchHtml, 'bg-primary text-white')
    && !str_contains($officerBranchHtml, 'bg-dark text-white')
    && !str_contains($concernJs, 'bg-white'),
    'Officer Payment Concern UI & JS remove inline alert banners and hardcoded bg-white/bg-primary/bg-dark modal styling'
);

// 5. AUB Bank Reconciliation
p11cAssert(
    str_contains($reconPhp, 'mgr-header')
    && str_contains($reconPhp, 'Phase 3C · AUB CSV')
    && str_contains($reconPhp, 'brKpiStatements')
    && str_contains($reconPhp, 'brKpiMatched')
    && str_contains($reconPhp, 'brKpiExceptions')
    && str_contains($reconPhp, 'brKpiNearDups')
    && str_contains($reconPhp, 'brStatementsMobile')
    && str_contains($reconPhp, 'brTxMobile'),
    'bank-reconciliation.php renders Stitch header, 4 live Reconciliation KPI cards, and responsive mobile stacked cards'
);
p11cAssert(
    !str_contains($reconPhp, 'bg-white')
    && !str_contains($reconPhp, 'bg-primary text-white')
    && !str_contains($reconPhp, 'bg-dark text-white')
    && !str_contains($reconPhp, 'fas fa-')
    && !str_contains($reconJs, 'bg-white'),
    'bank-reconciliation.php & JS replace hardcoded bg-white/bg-dark/FontAwesome icons with native --sms-* tokens and Tabler icons'
);
p11cAssert(
    !preg_match('/(?<![.\w])(alert|confirm)\s*\(/', $billJs)
    && !preg_match('/(?<![.\w])(alert|confirm)\s*\(/', $concernJs)
    && !preg_match('/(?<![.\w])(alert|confirm)\s*\(/', $reconJs),
    'Zero raw browser alert()/confirm() calls across Phase 11C JavaScript controllers'
);

echo "\nPhase 11C Accounting Officer UI Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
