<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../includes/CashierSaleVoidService.php';
requireAuth();
requirePaymentPermission('billing.bulk.view');
requirePaymentPermission('billing.bulk.approve');
requirePaymentPermission('cashier.void.approve');
requirePaymentPermission('billing.correction.view');
requirePaymentPermission('billing.correction.approve');
$cashierVoidEnabled = CashierSaleVoidService::enabled();

$pageTitle = 'Accounting Manager — Financial Oversight';
$activeModule = 'payment';
$activePage = 'accounting_manager/dashboard';
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Accounting Manager', 'url' => null],
];
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page pms-ui py-4">
    <header class="mb-4">
        <span class="badge text-bg-primary">Accounting Manager</span>
        <h1 class="h3 mt-2 mb-1">Financial Oversight and Approval Queue</h1>
        <p class="text-muted mb-0">Review collection and receivables reports, inspect transaction history, and decide designated financial approvals.</p>
    </header>
    <nav class="d-flex flex-wrap gap-2 mb-4" aria-label="Accounting Manager financial oversight">
        <a class="btn btn-outline-primary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/collection-reporting-analytics.php', ENT_QUOTES, 'UTF-8') ?>">Collection Reports</a>
        <a class="btn btn-outline-primary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/payment-history-ledger-system.php', ENT_QUOTES, 'UTF-8') ?>">Transaction History</a>
    </nav>
    <section class="card border-0 shadow-sm" id="managedBulkApp"
        data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/managed-billing-runs.php', ENT_QUOTES, 'UTF-8') ?>"
        data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>"
        data-enabled="1" data-approver="1" data-operator="0">
        <div class="card-body">
            <form id="managedBulkLoadForm" class="row g-2 align-items-end mb-3">
                <div class="col-md-3">
                    <label class="form-label small" for="managedBulkRunId">Run ID</label>
                    <input class="form-control" id="managedBulkRunId" name="run_id" type="number" min="1" required>
                </div>
                <div class="col-md-auto"><button class="btn btn-outline-primary">Load Run</button></div>
            </form>
            <form id="managedBulkForm" hidden></form>
            <div id="managedBulkResult" class="mt-3"></div>
        </div>
    </section>
    <section class="card border-0 shadow-sm mt-4">
        <div class="card-header bg-white"><h2 class="h5 mb-2">Managed Bulk Runs</h2>
            <form id="managedBulkRunsFilter" class="row g-2">
                <div class="col-md-2"><input class="form-control" name="run_id" type="number" min="1" placeholder="Run ID"></div>
                <div class="col-md-3"><input class="form-control" name="academic_year" placeholder="AY 2026-2027"></div>
                <div class="col-md-2"><select class="form-select" name="semester"><option value="">All semesters</option><option>1st</option><option>2nd</option><option>Summer</option></select></div>
                <div class="col-md-2"><select class="form-select" name="status"><option value="">All statuses</option><option>Draft</option><option>Approved</option><option>Running</option><option>Completed</option><option>CompletedWithExceptions</option><option>Failed</option></select></div>
                <div class="col-md-2"><select class="form-select" name="page_size"><option>10</option><option>25</option><option>50</option><option>100</option></select></div>
                <div class="col-md-1"><button class="btn btn-outline-primary w-100">Filter</button></div>
            </form>
        </div>
        <div class="card-body" id="managedBulkRunsList" aria-live="polite">Loading managed runs…</div>
    </section>
    <section class="card border-0 shadow-sm mt-4">
        <div class="card-header bg-white"><h2 class="h5 mb-1">Cashier School Sale Void Requests</h2><p class="small text-muted mb-0">Approve or reject full-line School Sale cash-refund requests. The requesting Cashier executes only after approval.</p></div>
        <div class="card-body">
            <?php if ($cashierVoidEnabled): ?>
                <div id="cashierVoidApprovalApp" data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/cashier/school-sale-voids.php', ENT_QUOTES, 'UTF-8') ?>" data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                    <div id="cashierVoidApprovalNotice" class="small mb-2" aria-live="polite"></div>
                    <div id="cashierVoidApprovalList" aria-live="polite">Loading Cashier void requests…</div>
                </div>
            <?php else: ?>
                <div class="alert alert-secondary mb-0">Cashier item voids are disabled until the C4 schema preflight passes and the owner enables <code>PAYMENT_SCHOOL_SALES_VOID_ENABLED=true</code>.</div>
            <?php endif; ?>
        </div>
    </section>
    <section class="card border-0 shadow-sm mt-4" id="billingCorrectionApprovalApp"
        data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/billing-corrections.php', ENT_QUOTES, 'UTF-8') ?>"
        data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
        <div class="card-header bg-white">
            <h2 class="h5 mb-1">Billing Correction Requests</h2>
            <p class="small text-muted mb-0">Review Officer-submitted amount corrections. Approval records an adjustment intent; it does not change balances until ledger posting is implemented.</p>
        </div>
        <div class="card-body">
            <div id="billingCorrectionApprovalNotice" class="small mb-2" aria-live="polite"></div>
            <div id="billingCorrectionApprovalList" aria-live="polite">Loading correction requests…</div>
        </div>
    </section>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/billing-invoicing.js?v=3"></script>
<?php if ($cashierVoidEnabled): ?><script src="<?= BASE_URL ?>/modules/payment/assets/js/cashier-void-approvals.js?v=1"></script><?php endif; ?>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/billing-correction-approvals.js?v=1"></script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
