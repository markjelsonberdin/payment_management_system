<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../includes/CashierSaleVoidService.php';

requireAuth();
requirePaymentPermission('cashier.void.request');
requirePaymentPermission('cashier.void.execute');

$cashierVoidEnabled = CashierSaleVoidService::enabled();
$pageTitle = 'School Sale Void Requests';
$activeModule = 'payment';
$activePage = 'cashier/school-sale-void-requests';
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=7'];
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Cashier', 'url' => BASE_URL . '/modules/payment/pages/cashier/dashboard.php'],
    ['label' => 'School Sale Void Requests', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page pms-ui accounting-dashboard py-4">
    <!-- Compact MIS/Stitch Header -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-receipt-refund" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>School Sale Void Requests</h1>
                    <span class="mgr-code-pill">OR-04 · Cash Refund</span>
                </div>
                <p class="mgr-header__sub">Request a full-line cash refund for an eligible completed School Sale. An Accounting Manager must approve or reject before you execute payout.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <a href="payment-collection-portal.php?view=school-items" class="btn btn-outline-secondary btn-sm">
                <i class="ti ti-shopping-bag me-1" aria-hidden="true"></i>School Sales POS
            </a>
        </div>
    </header>

    <?php if ($cashierVoidEnabled): ?>
        <!-- 3 Live Void Workflow KPI Cards -->
        <div class="row g-3 mb-4" aria-label="Void request summary">
            <div class="col-md-4">
                <article class="accounting-kpi h-100">
                    <div class="accounting-kpi__top"><span class="accounting-kpi__label">Eligible Sale Lines</span><span class="accounting-kpi__icon"><i class="ti ti-list-check" aria-hidden="true"></i></span></div>
                    <p class="accounting-kpi__value mgr-tabular" id="voidKpiEligible">—</p>
                    <div class="accounting-kpi__foot"><span>Completed cash sales under your account</span></div>
                </article>
            </div>
            <div class="col-md-4">
                <article class="accounting-kpi h-100">
                    <div class="accounting-kpi__top"><span class="accounting-kpi__label">Pending Manager Approval</span><span class="accounting-kpi__icon"><i class="ti ti-clock-hour-4" aria-hidden="true"></i></span></div>
                    <p class="accounting-kpi__value mgr-tabular" id="voidKpiPending">—</p>
                    <div class="accounting-kpi__foot"><span>Awaiting Accounting Manager decision</span></div>
                </article>
            </div>
            <div class="col-md-4">
                <article class="accounting-kpi h-100">
                    <div class="accounting-kpi__top"><span class="accounting-kpi__label">Approved · Ready to Execute</span><span class="accounting-kpi__icon"><i class="ti ti-cash-banknote" aria-hidden="true"></i></span></div>
                    <p class="accounting-kpi__value mgr-tabular" id="voidKpiApproved">—</p>
                    <div class="accounting-kpi__foot"><span>Ready for physical cash refund &amp; slip</span></div>
                </article>
            </div>
        </div>

        <div id="cashierVoidRequestsApp"
            data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/cashier/school-sale-voids.php', ENT_QUOTES, 'UTF-8') ?>"
            data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">

            <section class="accounting-panel mb-4" aria-labelledby="voidEligibleTitle">
                <div class="accounting-panel__heading flex-wrap">
                    <div>
                        <h2 id="voidEligibleTitle" class="mb-0">Eligible School Sale Lines</h2>
                        <p class="mb-0">Only completed School-Sales-only transactions created by your cashier account are shown. Partial quantities, academic fee payments, and mixed transactions are excluded.</p>
                    </div>
                </div>
                <div id="cashierVoidNotice" class="small mb-2" aria-live="polite"></div>
                <div id="cashierVoidAvailableLines" aria-live="polite">Loading eligible sale lines…</div>
            </section>

            <section class="accounting-panel" aria-labelledby="voidRequestsTitle">
                <div class="accounting-panel__heading flex-wrap">
                    <div>
                        <h2 id="voidRequestsTitle" class="mb-0">My Void Requests</h2>
                        <p class="mb-0">Track Accounting Manager decisions and execute approved physical cash refunds.</p>
                    </div>
                </div>
                <div id="cashierVoidMyRequests" aria-live="polite">Loading your requests…</div>
            </section>
        </div>
    <?php else: ?>
        <section class="accounting-panel" role="status">
            <div class="mgr-modal-empty">
                <span class="mgr-modal-empty__icon"><i class="ti ti-lock" aria-hidden="true"></i></span>
                <h3>School Sale Void Workflow Not Enabled</h3>
                <p>This workflow requires the C4 Cashier transaction schema and its preflight checks before the feature flag can be enabled.</p>
            </div>
        </section>
    <?php endif; ?>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<?php if ($cashierVoidEnabled): ?><script src="<?= BASE_URL ?>/modules/payment/assets/js/cashier-sale-void-requests.js?v=2"></script><?php endif; ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
