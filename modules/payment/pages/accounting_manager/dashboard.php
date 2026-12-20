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
<div class="container-fluid payment-page pms-ui py-4">
    <header class="mb-4">
        <span class="badge text-bg-primary">Accounting Manager</span>
        <h1 class="h3 mt-2 mb-1">Financial Oversight and Approval Queue</h1>
        <p class="text-muted mb-0">Review collection and receivables reports, inspect transaction history, and decide designated financial approvals.</p>
    </header>
    <nav class="d-flex flex-wrap gap-2 mb-4" aria-label="Accounting Manager financial oversight">
        <a class="btn btn-primary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php', ENT_QUOTES, 'UTF-8') ?>">Bulk Billing Approvals</a>
        <a class="btn btn-outline-primary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/collection-reporting-analytics.php', ENT_QUOTES, 'UTF-8') ?>">Collection &amp; School Sales Reports</a>
        <a class="btn btn-outline-primary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/payment-history-ledger-system.php', ENT_QUOTES, 'UTF-8') ?>">Transaction History</a>
        <a class="btn btn-outline-secondary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/payment-concern-portal.php', ENT_QUOTES, 'UTF-8') ?>">Payment Concerns (Read-Only)</a>
    </nav>
    <section class="card border-0 shadow-sm" id="managerReadyRunsWidget"
        data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/ready-to-bill.php', ENT_QUOTES, 'UTF-8') ?>"
        data-queue-url="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php', ENT_QUOTES, 'UTF-8') ?>">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <div>
                <h2 class="h5 mb-1">Pending Bulk Billing Approvals</h2>
                <p class="small text-muted mb-0">Submitted and resubmitted runs awaiting independent Manager review.</p>
            </div>
            <a class="btn btn-outline-primary btn-sm" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php', ENT_QUOTES, 'UTF-8') ?>">Open Full Review Queue</a>
        </div>
        <div class="card-body" id="managerReadyRunsBody" aria-live="polite">Loading pending Bulk Billing runs…</div>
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
                <p class="small text-muted mb-0">Cashier item voids are disabled until the C4 schema preflight passes and <code>PAYMENT_SCHOOL_SALES_VOID_ENABLED=true</code> is enabled.</p>
            <?php endif; ?>
        </div>
    </section>
    <section class="card border-0 shadow-sm mt-4" id="billingCorrectionApprovalApp"
        data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/billing-corrections.php', ENT_QUOTES, 'UTF-8') ?>"
        data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
        <div class="card-header bg-white">
            <h2 class="h5 mb-1">Billing Correction Requests (OR-03)</h2>
            <p class="small text-muted mb-0">Review Officer-submitted posted financial correction requests.</p>
        </div>
        <div class="card-body">
            <div id="billingCorrectionApprovalNotice" class="small mb-2" aria-live="polite"></div>
            <div id="billingCorrectionApprovalList" aria-live="polite">Loading correction requests…</div>
        </div>
    </section>
    <section class="card border-0 shadow-sm mt-4" id="managerCashClosingEscalationApp"
        data-closing-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/cashier/school-sales-daily-closing.php', ENT_QUOTES, 'UTF-8') ?>"
        data-csrf="<?= htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') ?>">
        <div class="card-header bg-white">
            <h2 class="h5 mb-1">Escalated School Sales Cash Discrepancies (SS-BR-11)</h2>
            <p class="small text-muted mb-0">Resolve Officer-escalated daily cash closing variances with mandatory documented remarks.</p>
        </div>
        <div class="card-body">
            <div id="managerCashClosingEscalationList" aria-live="polite">Loading escalated discrepancies…</div>
        </div>
    </section>
</div>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script>
(() => {
    'use strict';
    const root = document.getElementById('managerReadyRunsWidget');
    const body = document.getElementById('managerReadyRunsBody');
    if (!root || !body) return;
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    fetch(root.dataset.api + '?action=runs&status=SUBMITTED,RESUBMITTED&page=1&page_size=10', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(r => r.json())
        .then(json => {
            if (!json.ok) throw new Error(json.message || 'Unable to load pending runs.');
            const runs = json.data?.runs || [];
            if (!runs.length) { body.innerHTML = '<p class="text-muted mb-0">No Bulk Billing runs are waiting for Manager approval.</p>'; return; }
            body.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Run</th><th>Status</th><th>Submitted By</th><th class="text-end">Total</th><th>Expires</th><th class="text-end">Action</th></tr></thead><tbody>'
                + runs.map(r => `<tr><td><strong>#${r.run_id}</strong> (v${r.revision_no})</td><td><span class="badge text-bg-secondary">${esc(r.status)}</span></td><td>${esc(r.submitted_by_name_snapshot || ('User #' + (r.submitted_by || r.actor_id)))}</td><td class="text-end">₱${esc(window.SMS2MoneyFormat.formatDecimal(r.summary?.total_amount ?? '0.00'))}</td><td><small>${esc(r.expires_at || '—')}</small></td><td class="text-end"><a class="btn btn-primary btn-sm" href="${esc(root.dataset.queueUrl)}">Review</a></td></tr>`).join('')
                + '</tbody></table></div>';
        })
        .catch(err => { body.innerHTML = `<p class="text-danger mb-0">${esc(err.message)}</p>`; });
})();
</script>
<?php if ($cashierVoidEnabled): ?><script src="<?= BASE_URL ?>/modules/payment/assets/js/cashier-void-approvals.js?v=1"></script><?php endif; ?>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/billing-correction-approvals.js?v=1"></script>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/school-sales-closing-workspace.js?v=1"></script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
