<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../includes/CashierSaleVoidService.php';

requireAuth();
requirePaymentPermission('cashier.void.request');
requirePaymentPermission('cashier.void.execute');

$cashierVoidEnabled = CashierSaleVoidService::enabled();
$startCreditRefunds = strtolower(trim((string) ($_GET['tab'] ?? ''))) === 'credit-refunds';
$pageTitle = 'School Sale Void Requests';
$activeModule = 'payment';
$activePage = 'cashier/school-sale-void-requests';
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9'];
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Cashier', 'url' => BASE_URL . '/modules/payment/pages/cashier/dashboard.php'],
    ['label' => 'School Sale Void Requests', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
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
            <?php paymentUserGuideButton('cashier', 'void_requests'); ?>
            <a href="payment-collection-portal.php?view=school-items" class="btn btn-outline-secondary btn-sm">
                <i class="ti ti-shopping-bag me-1" aria-hidden="true"></i>School Sales POS
            </a>
        </div>
    </header>

    <!-- Dual-Tab Switcher: OR-04 School Sale Voids & G-3 Student Credit Refunds -->
    <section class="accounting-panel mb-4 py-0 px-3" aria-label="Cashier refund workspaces">
        <ul class="nav mgr-tabs-underline border-bottom-0" id="cashierRefundTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link py-3 <?= $startCreditRefunds ? '' : 'active' ?>" id="btnTabSaleVoids" data-bs-toggle="tab" data-bs-target="#tabSaleVoids" type="button" role="tab" aria-controls="tabSaleVoids" aria-selected="<?= $startCreditRefunds ? 'false' : 'true' ?>">
                    <i class="ti ti-receipt-refund me-1" aria-hidden="true"></i>School Sale Voids <span class="mgr-code-pill ms-1">OR-04</span>
                </button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link py-3 <?= $startCreditRefunds ? 'active' : '' ?>" id="btnTabCreditRefunds" data-bs-toggle="tab" data-bs-target="#tabCashierCreditRefunds" type="button" role="tab" aria-controls="tabCashierCreditRefunds" aria-selected="<?= $startCreditRefunds ? 'true' : 'false' ?>">
                    <i class="ti ti-wallet me-1" aria-hidden="true"></i>Student Credit Refunds <span class="mgr-code-pill ms-1">G-3</span>
                </button>
            </li>
        </ul>
    </section>

    <div class="tab-content">
    <div class="tab-pane fade <?= $startCreditRefunds ? '' : 'show active' ?>" id="tabSaleVoids" role="tabpanel" aria-labelledby="btnTabSaleVoids">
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
    </div>

    <!-- TAB 2: G-3 STUDENT CREDIT CASH REFUNDS -->
    <div class="tab-pane fade <?= $startCreditRefunds ? 'show active' : '' ?>" id="tabCashierCreditRefunds" role="tabpanel" aria-labelledby="btnTabCreditRefunds">
        <div id="cashierCreditRefundsApp"
             data-credit-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/student-credit-requests.php', ENT_QUOTES, 'UTF-8') ?>"
             data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
            <div class="row g-4">
                <div class="col-12 col-xl-5">
                    <section class="accounting-panel">
                        <div class="accounting-panel__heading">
                            <div>
                                <h2>Request Student Credit Cash Refund</h2>
                                <p>Initiate a full or partial cash refund from a student's overpayment credit pool. Payout requires Accounting Manager approval first.</p>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label for="cashCreditSearch" class="form-label small fw-semibold">Search Student with Credit</label>
                            <div class="input-group input-group-sm">
                                <span class="input-group-text" aria-hidden="true"><i class="ti ti-search"></i></span>
                                <input type="text" class="form-control" id="cashCreditSearch" placeholder="Student ID or name…">
                                <button type="button" class="btn btn-outline-primary" id="btnCashCreditSearch"><i class="ti ti-search" aria-hidden="true"></i><span>Search</span></button>
                            </div>
                            <div id="cashCreditStudentResults" class="mt-2 small" aria-live="polite"></div>
                        </div>
                        <form id="cashCreditRefundForm" class="d-none">
                            <input type="hidden" id="cashCreditStudentId">
                            <div class="p-3 rounded border mb-3 small" id="cashCreditSelectedCard"></div>
                            <div class="row g-2 mb-3">
                                <div class="col-6">
                                    <label for="cashCreditAmount" class="form-label small fw-semibold">Refund Amount (PHP)</label>
                                    <input type="text" class="form-control form-control-sm mgr-tabular" id="cashCreditAmount" placeholder="0.00" required>
                                </div>
                                <div class="col-6">
                                    <label for="cashCreditRef" class="form-label small fw-semibold">Supporting Ref / OR #</label>
                                    <input type="text" class="form-control form-control-sm" id="cashCreditRef" maxlength="120" placeholder="e.g. OR-2026-0012" required>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label for="cashCreditReason" class="form-label small fw-semibold">Refund Reason</label>
                                <textarea class="form-control form-control-sm" id="cashCreditReason" rows="2" maxlength="500" placeholder="Student requested cash refund instead of retaining credit…" required></textarea>
                            </div>
                            <button type="submit" class="btn btn-primary btn-sm w-100" id="btnCashCreditSubmit">
                                <i class="ti ti-send me-1" aria-hidden="true"></i>Submit Refund Request to Manager
                            </button>
                        </form>
                    </section>
                </div>
                <div class="col-12 col-xl-7">
                    <section class="accounting-panel">
                        <div class="accounting-panel__heading flex-wrap">
                            <div>
                                <h2>Student Credit Refund Requests &amp; Payouts</h2>
                                <p>Execute counter cash disbursement only after Accounting Manager marks a request Approved.</p>
                            </div>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="btnCashCreditRefresh">
                                <i class="ti ti-refresh me-1" aria-hidden="true"></i>Refresh
                            </button>
                        </div>
                        <div id="cashCreditRefundList" aria-live="polite">Loading credit refund requests…</div>
                    </section>
                </div>
            </div>
        </div>
    </div>
    </div>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<?php if ($cashierVoidEnabled): ?><script src="<?= BASE_URL ?>/modules/payment/assets/js/cashier-sale-void-requests.js?v=3"></script><?php endif; ?>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/cashier-credit-refunds.js?v=3"></script>
<?php paymentUserGuideDrawer('cashier', 'void_requests'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
