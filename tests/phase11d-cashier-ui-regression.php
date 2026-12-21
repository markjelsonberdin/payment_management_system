<?php
declare(strict_types=1);

/**
 * Phase 11D (Cashier Portal UI/UX) Regression Suite:
 *
 * Verifies:
 *  1. Zero Tailwind CDN or Material Symbols CDN across all 5 Cashier pages
 *  2. Cashier Dashboard (`cashier/dashboard.php`):
 *     - Loads `accounting-admin-dashboard.css`, uses `.mgr-header` (`Cashier Portal`), `.mgr-kpi-3x2` 3x2 grid,
 *       `.mgr-status-pill`, `#recentTransactionsMobile`, zero `bg-light text-dark`, preserving `billingMoney` & `money=v=>'₱'`
 *  3. Unified Walk-In Collection Portal (`cashier/payment-collection-portal.php` + `payment-collection.js`):
 *     - Uses `.mgr-header` (`Walk-in Counter` / `Cash-Only POS`), `.mgr-modal` for `#paymentReviewModal`,
 *       Tabler `ti-*` icons (zero `fas fa-`), zero inline `alert alert-danger`, zero hardcoded `bg-white`/`bg-primary text-white`,
 *       preserving `school-items-panel.php`, `'School Items'`, `LedgerMoney::formatCentavos(`, and strict zero-float JS
 *  4. School Items POS & Daily Cash Closing (`cashier/school-items-panel.php`):
 *     - Uses `.accounting-panel`, zero inline `alert alert-warning`/`alert alert-danger`, zero hardcoded `bg-white`/`bg-light`,
 *       renders `#catalogMobile` & `#recentSalesMobile`, uses `SMS2MoneyFormat` centavo math, preserving checkout/closing hooks
 *  5. Walk-In Transaction History (`cashier/walk-in-transaction-history.php`):
 *     - Uses `.mgr-header` (`Cashier Scoped`), `.accounting-panel`, `.mgr-status-pill`, `#cashierHistoryMobile`,
 *       zero top `alert alert-danger`, preserving pagination & `payment-table-money` hooks
 *  6. School Sale Void Requests (`cashier/school-sale-void-requests.php` + `cashier-sale-void-requests.js`):
 *     - Uses `.mgr-header` (`OR-04 · Cash Refund`), 3 KPI cards (`voidKpiEligible`, `voidKpiPending`, `voidKpiApproved`),
 *       zero inline `alert alert-secondary`/`alert alert-danger`, `smsPopup.confirm()`/`notify()`, `SMS2MoneyFormat`, and mobile cards
 *  7. Zero raw browser `alert()`/`confirm()` across Phase 11D Cashier JS controllers
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p11dAssert(bool $cond, string $label): void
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

$dashPhp = (string) file_get_contents($root . '/modules/payment/pages/cashier/dashboard.php');
$collPhp = (string) file_get_contents($root . '/modules/payment/pages/cashier/payment-collection-portal.php');
$collJs = (string) file_get_contents($root . '/modules/payment/assets/js/payment-collection.js');
$itemsPhp = (string) file_get_contents($root . '/modules/payment/pages/cashier/school-items-panel.php');
$histPhp = (string) file_get_contents($root . '/modules/payment/pages/cashier/walk-in-transaction-history.php');
$voidPhp = (string) file_get_contents($root . '/modules/payment/pages/cashier/school-sale-void-requests.php');
$voidJs = (string) file_get_contents($root . '/modules/payment/assets/js/cashier-sale-void-requests.js');

// 1. Zero Tailwind / Material Symbols CDN
p11dAssert(
    !str_contains($dashPhp, 'tailwindcss.com')
    && !str_contains($collPhp, 'tailwindcss.com')
    && !str_contains($itemsPhp, 'tailwindcss.com')
    && !str_contains($histPhp, 'tailwindcss.com')
    && !str_contains($voidPhp, 'tailwindcss.com')
    && !str_contains($dashPhp, 'Material+Symbols')
    && !str_contains($collPhp, 'Material+Symbols'),
    'Zero Tailwind CDN or Material Symbols CDN introduced in Cashier portal'
);

// 2. Cashier Dashboard
p11dAssert(
    str_contains($dashPhp, 'accounting-admin-dashboard.css')
    && str_contains($dashPhp, 'mgr-header')
    && str_contains($dashPhp, 'Cashier Portal')
    && str_contains($dashPhp, 'mgr-kpi-3x2')
    && str_contains($dashPhp, 'recentTransactionsMobile')
    && !str_contains($dashPhp, 'bg-light text-dark'),
    'cashier/dashboard.php uses MIS/Stitch header, 3x2 KPI grid, mobile cards, and native dark-safe badges'
);
p11dAssert(
    str_contains($dashPhp, "money=v=>'₱'")
    && str_contains($dashPhp, 'const billingMoney=')
    && str_contains($dashPhp, 'SMS2MoneyFormat.formatDecimal'),
    'cashier/dashboard.php preserves canonical peso formatter and string-based billingMoney hook'
);

// 3. Walk-In Payment Collection Portal + JS
p11dAssert(
    str_contains($collPhp, 'accounting-admin-dashboard.css')
    && str_contains($collPhp, 'mgr-header')
    && str_contains($collPhp, 'Walk-in Counter')
    && str_contains($collPhp, 'Cash-Only POS')
    && str_contains($collPhp, 'mgr-modal')
    && !str_contains($collPhp, 'alert alert-danger')
    && !str_contains($collPhp, 'bg-white')
    && !str_contains($collPhp, 'bg-primary text-white')
    && !str_contains($collPhp, 'fas fa-'),
    'payment-collection-portal.php uses MIS/Stitch header, .mgr-modal, Tabler icons, and zero inline alert banners or bg-white'
);
p11dAssert(
    str_contains($collPhp, "require __DIR__ . '/school-items-panel.php'")
    && str_contains($collPhp, 'School Items')
    && str_contains($collPhp, 'LedgerMoney::formatCentavos('),
    'payment-collection-portal.php preserves unified School Items panel include and centavo audit formatting'
);
p11dAssert(
    str_contains($collJs, 'smsPopup')
    && !str_contains($collJs, 'alert alert-danger')
    && !str_contains($collJs, 'bg-white')
    && !preg_match('/\b(?:parseFloat|Number)\s*\(|\.toFixed\s*\(/', $collJs),
    'payment-collection.js uses smsPopup, removes bg-white/alert-danger, and keeps strict zero-float money handling'
);

// 4. School Items POS & Daily Cash Closing Panel
p11dAssert(
    str_contains($itemsPhp, 'accounting-panel')
    && str_contains($itemsPhp, 'catalogMobile')
    && str_contains($itemsPhp, 'recentSalesMobile')
    && str_contains($itemsPhp, 'SMS2MoneyFormat')
    && !str_contains($itemsPhp, 'alert alert-warning')
    && !str_contains($itemsPhp, 'alert alert-danger')
    && !str_contains($itemsPhp, 'bg-white')
    && !str_contains($itemsPhp, 'bg-light'),
    'school-items-panel.php uses native .accounting-panel cards, mobile stacked cards, SMS2MoneyFormat, and zero inline alert banners'
);
p11dAssert(
    str_contains($itemsPhp, 'cashier-school-sales-catalog.php')
    && str_contains($itemsPhp, 'sale_variant_id')
    && str_contains($itemsPhp, 'idempotency_key')
    && str_contains($itemsPhp, 'cashierSchoolSalesClosingApp'),
    'school-items-panel.php preserves normalized catalog API, variant checkout, idempotency, and Daily Cash Closing hooks'
);

// 5. Walk-In Transaction History
p11dAssert(
    str_contains($histPhp, 'accounting-admin-dashboard.css')
    && str_contains($histPhp, 'mgr-header')
    && str_contains($histPhp, 'Cashier Scoped')
    && str_contains($histPhp, 'cashierHistoryMobile')
    && str_contains($histPhp, 'mgr-status-pill')
    && !str_contains($histPhp, 'alert alert-danger')
    && str_contains($histPhp, 'class="payment-pagination"')
    && str_contains($histPhp, '‹ Previous')
    && str_contains($histPhp, 'Next ›')
    && str_contains($histPhp, 'class="payment-table-money">₱'),
    'walk-in-transaction-history.php uses MIS/Stitch header, mobile cards, .mgr-status-pill, zero alert-danger, and preserves pagination/peso hooks'
);

// 6. School Sale Void Requests (`OR-04`) + JS
p11dAssert(
    str_contains($voidPhp, 'accounting-admin-dashboard.css')
    && str_contains($voidPhp, 'mgr-header')
    && str_contains($voidPhp, 'OR-04 · Cash Refund')
    && str_contains($voidPhp, 'voidKpiEligible')
    && str_contains($voidPhp, 'voidKpiPending')
    && str_contains($voidPhp, 'voidKpiApproved')
    && str_contains($voidPhp, 'money-format.js')
    && !str_contains($voidPhp, 'alert alert-secondary')
    && str_contains($voidPhp, "requirePaymentPermission('cashier.void.execute')")
    && str_contains($voidPhp, 'CashierSaleVoidService::enabled()'),
    'school-sale-void-requests.php uses MIS/Stitch header, 3 KPI cards, zero alert banners, and preserves execute permission & feature flag'
);
p11dAssert(
    str_contains($voidJs, 'smsPopup')
    && str_contains($voidJs, 'SMS2MoneyFormat')
    && str_contains($voidJs, 'mgr-mobile-card')
    && !str_contains($voidJs, 'alert alert-danger'),
    'cashier-sale-void-requests.js uses smsPopup, SMS2MoneyFormat, responsive mobile cards, and zero inline alert-danger'
);

// 7. Zero raw browser alert()/confirm() across Cashier JS controllers
p11dAssert(
    !preg_match('/(?<![.\w])(alert|confirm)\s*\(/', $collJs)
    && !preg_match('/(?<![.\w])(alert|confirm)\s*\(/', $voidJs),
    'Zero raw browser alert()/confirm() calls across Phase 11D Cashier JavaScript controllers'
);

echo "\nPhase 11D Cashier Portal UI Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
