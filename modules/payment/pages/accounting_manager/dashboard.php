<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentMoney.php';
require_once __DIR__ . '/../../includes/CashierSaleVoidService.php';
requireAuth();
requirePaymentPermission('billing.bulk.view');
requirePaymentPermission('billing.bulk.approve');
requirePaymentPermission('cashier.void.approve');
requirePaymentPermission('billing.correction.view');
requirePaymentPermission('billing.correction.approve');
$cashierVoidEnabled = CashierSaleVoidService::enabled();

// Live Executive Financial Oversight KPIs (exact integer centavos via PaymentMoney, zero PHP floats)
$mgrTblExists = static function (PDO $db, string $table): bool {
    try {
        $st = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
        $st->execute([$table]);
        return (bool) $st->fetchColumn();
    } catch (Throwable) {
        return false;
    }
};
$fmtDecimal = static function (string $decimal): string {
    $dec = PaymentMoney::fromDecimalString($decimal)->toDecimalString();
    [$whole, $frac] = explode('.', $dec, 2);
    return '₱' . preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) . '.' . $frac;
};
$fmtPeso = static function (string $decimal) use ($fmtDecimal): string {
    try {
        return $fmtDecimal($decimal);
    } catch (Throwable) {
        return '₱0.00';
    }
};

$kpi = [
    'verified_collections' => '0.00',
    'verified_count' => 0,
    'outstanding_receivables' => '0.00',
    'open_billings_count' => 0,
    'student_credit_pool' => '0.00',
    'pending_bulk_runs' => 0,
    'pending_corrections' => 0,
    'pending_voids' => 0,
    'escalated_closings' => 0,
    'school_sales_gross' => '0.00',
    'school_sales_count' => 0,
    'school_sales_refunds' => '0.00',
    'open_concerns_count' => 0,
];

try {
    if ($mgrTblExists($pdo, 'payments')) {
        $row = $pdo->query("SELECT COUNT(*) AS c, COALESCE(SUM(amount), 0) AS s FROM payments WHERE payment_status = 'Verified'")->fetch(PDO::FETCH_ASSOC);
        $kpi['verified_count'] = (int) ($row['c'] ?? 0);
        $kpi['verified_collections'] = (string) ($row['s'] ?? '0.00');
    }
    if ($mgrTblExists($pdo, 'billing')) {
        $row = $pdo->query('SELECT COUNT(*) AS c, COALESCE(SUM(remaining_balance), 0) AS s FROM billing WHERE remaining_balance > 0')->fetch(PDO::FETCH_ASSOC);
        $kpi['open_billings_count'] = (int) ($row['c'] ?? 0);
        $kpi['outstanding_receivables'] = (string) ($row['s'] ?? '0.00');
    }
    if ($mgrTblExists($pdo, 'student_credit_ledger')) {
        $val = $pdo->query("SELECT COALESCE(SUM(CASE WHEN entry_type = 'CREDIT' THEN amount ELSE -amount END), 0) FROM student_credit_ledger")->fetchColumn();
        $creditMoney = PaymentMoney::fromDecimalString((string) ($val ?: '0.00'));
        $kpi['student_credit_pool'] = $creditMoney->toCentavos() > 0 ? $creditMoney->toDecimalString() : '0.00';
    }
    if ($mgrTblExists($pdo, 'ready_billing_runs')) {
        $kpi['pending_bulk_runs'] = (int) $pdo->query("SELECT COUNT(*) FROM ready_billing_runs WHERE status IN ('SUBMITTED','RESUBMITTED')")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'billing_correction_requests')) {
        $kpi['pending_corrections'] = (int) $pdo->query("SELECT COUNT(*) FROM billing_correction_requests WHERE status = 'PENDING_MANAGER_APPROVAL'")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'cashier_sale_void_requests')) {
        $kpi['pending_voids'] = (int) $pdo->query("SELECT COUNT(*) FROM cashier_sale_void_requests WHERE status = 'PENDING'")->fetchColumn();
        $kpi['school_sales_refunds'] = (string) ($pdo->query("SELECT COALESCE(SUM(refund_amount), 0) FROM cashier_sale_void_requests WHERE status = 'EXECUTED'")->fetchColumn() ?: '0.00');
    }
    if ($mgrTblExists($pdo, 'school_sales_daily_closings')) {
        $kpi['escalated_closings'] = (int) $pdo->query("SELECT COUNT(*) FROM school_sales_daily_closings WHERE status = 'DISCREPANCY_ESCALATED'")->fetchColumn();
    }
    if ($mgrTblExists($pdo, 'cash_sales')) {
        $row = $pdo->query('SELECT COUNT(*) AS c, COALESCE(SUM(total_amount), 0) AS s FROM cash_sales')->fetch(PDO::FETCH_ASSOC);
        $kpi['school_sales_count'] = (int) ($row['c'] ?? 0);
        $kpi['school_sales_gross'] = (string) ($row['s'] ?? '0.00');
    }
    if ($mgrTblExists($pdo, 'payment_concern_workflows')) {
        $kpi['open_concerns_count'] = (int) $pdo->query("SELECT COUNT(*) FROM payment_concern_workflows WHERE workflow_status NOT IN ('Resolved','Rejected')")->fetchColumn();
    }
} catch (Throwable $e) {
    error_log('Accounting Manager overview KPI fallback: ' . $e->getMessage());
}

$totalPendingApprovals = $kpi['pending_bulk_runs'] + $kpi['pending_corrections'] + $kpi['pending_voids'] + $kpi['escalated_closings'];
$netSchoolSalesCentavos = max(0, PaymentMoney::fromDecimalString($kpi['school_sales_gross'])->toCentavos() - PaymentMoney::fromDecimalString($kpi['school_sales_refunds'])->toCentavos());
$netSchoolSalesDisplay = $fmtPeso(PaymentMoney::fromCentavos($netSchoolSalesCentavos)->toDecimalString());

$pageTitle = 'Accounting Manager — Full Financial Oversight';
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
    <header class="card border-0 shadow-sm mb-4">
        <div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <span class="pms-head__badge"><i class="ti ti-shield-check" aria-hidden="true"></i>Accounting Manager · Independent Financial Oversight</span>
                <h1 class="h3 mt-2 mb-1">Full Financial Oversight &amp; Approval Command Center</h1>
                <p class="text-muted mb-0">Monitor institutional collections, receivables, student credits, separated School Sales, and decide OR-03 / OR-04 / OR-05 / SS-BR-11 approvals.</p>
            </div>
            <nav class="d-flex flex-wrap gap-2" aria-label="Accounting Manager financial oversight">
                <a class="btn btn-primary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php', ENT_QUOTES, 'UTF-8') ?>">Bulk Billing Queue</a>
                <a class="btn btn-outline-primary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/collection-reporting-analytics.php', ENT_QUOTES, 'UTF-8') ?>">Collection &amp; Sales Reports</a>
                <a class="btn btn-outline-primary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/payment-history-ledger-system.php', ENT_QUOTES, 'UTF-8') ?>">Transaction History</a>
                <a class="btn btn-outline-secondary" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting/payment-concern-portal.php', ENT_QUOTES, 'UTF-8') ?>">Concerns (<?= $kpi['open_concerns_count'] ?>)</a>
            </nav>
        </div>
    </header>

    <!-- Executive Financial KPI Strip -->
    <section class="row g-3 mb-4" aria-label="Executive financial overview">
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm h-100 border-start border-4 border-primary">
                <div class="card-body">
                    <div class="small text-uppercase fw-semibold text-muted">Total Verified Collections</div>
                    <div class="h3 fw-bold my-2 text-primary"><?= htmlspecialchars($fmtPeso($kpi['verified_collections']), ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="small text-muted"><?= number_format($kpi['verified_count']) ?> official posted payment(s)</div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm h-100 border-start border-4 border-warning">
                <div class="card-body">
                    <div class="small text-uppercase fw-semibold text-muted">Outstanding Receivables</div>
                    <div class="h3 fw-bold my-2 text-dark"><?= htmlspecialchars($fmtPeso($kpi['outstanding_receivables']), ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="small text-muted"><?= number_format($kpi['open_billings_count']) ?> active open billing record(s)</div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm h-100 border-start border-4 border-info">
                <div class="card-body">
                    <div class="small text-uppercase fw-semibold text-muted">Student Credit Pool (G-3)</div>
                    <div class="h3 fw-bold my-2 text-info-emphasis"><?= htmlspecialchars($fmtPeso($kpi['student_credit_pool']), ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="small text-muted">Separate non-expiring overpayment ledger</div>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6 col-xl-3">
            <div class="card border-0 shadow-sm h-100 border-start border-4 <?= $totalPendingApprovals > 0 ? 'border-danger' : 'border-success' ?>">
                <div class="card-body">
                    <div class="small text-uppercase fw-semibold text-muted">Pending Manager Decisions</div>
                    <div class="h3 fw-bold my-2 <?= $totalPendingApprovals > 0 ? 'text-danger' : 'text-success' ?>"><?= number_format($totalPendingApprovals) ?></div>
                    <div class="d-flex flex-wrap gap-1 small">
                        <span class="badge bg-light text-dark border">Bulk: <?= $kpi['pending_bulk_runs'] ?></span>
                        <span class="badge bg-light text-dark border">OR-03: <?= $kpi['pending_corrections'] ?></span>
                        <span class="badge bg-light text-dark border">Voids: <?= $kpi['pending_voids'] ?></span>
                        <span class="badge bg-light text-dark border">Cash Var: <?= $kpi['escalated_closings'] ?></span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Separated School Sales Executive Strip (SS-BR-12) -->
    <section class="card border-0 shadow-sm mb-4" aria-label="Separated school sales oversight">
        <div class="card-body py-3 d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <div class="small text-uppercase fw-semibold text-muted">Separated School Sales Oversight (SS-BR-12 · Cash-Only)</div>
                <div class="small text-muted">Tracked strictly separately from Student Tuition &amp; Academic Assessment collections.</div>
            </div>
            <div class="d-flex flex-wrap gap-4">
                <div><div class="small text-muted">Gross Cash Sales</div><div class="fw-bold"><?= htmlspecialchars($fmtPeso($kpi['school_sales_gross']), ENT_QUOTES, 'UTF-8') ?> <span class="small fw-normal text-muted">(<?= number_format($kpi['school_sales_count']) ?>)</span></div></div>
                <div><div class="small text-muted">Approved Refunds</div><div class="fw-bold text-danger"><?= htmlspecialchars($fmtPeso($kpi['school_sales_refunds']), ENT_QUOTES, 'UTF-8') ?></div></div>
                <div><div class="small text-muted">Net School Sales</div><div class="fw-bold text-success"><?= htmlspecialchars($netSchoolSalesDisplay, ENT_QUOTES, 'UTF-8') ?></div></div>
                <div><div class="small text-muted">Escalated Closings</div><div class="fw-bold <?= $kpi['escalated_closings'] > 0 ? 'text-danger' : 'text-dark' ?>"><?= number_format($kpi['escalated_closings']) ?></div></div>
            </div>
        </div>
    </section>

    <section class="card border-0 shadow-sm" id="managerReadyRunsWidget"
        data-api="<?= htmlspecialchars(BASE_URL . '/modules/payment/api/accounting/ready-to-bill.php', ENT_QUOTES, 'UTF-8') ?>"
        data-queue-url="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php', ENT_QUOTES, 'UTF-8') ?>">
        <div class="card-header bg-white d-flex justify-content-between align-items-center">
            <div>
                <h2 class="h5 mb-1">Pending Bulk Billing Approvals (OR-05)</h2>
                <p class="small text-muted mb-0">Submitted and resubmitted runs awaiting independent Manager review.</p>
            </div>
            <a class="btn btn-outline-primary btn-sm" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/bulk-billing-approvals.php', ENT_QUOTES, 'UTF-8') ?>">Open Full Review Queue</a>
        </div>
        <div class="card-body" id="managerReadyRunsBody" aria-live="polite">Loading pending Bulk Billing runs…</div>
    </section>

    <section class="card border-0 shadow-sm mt-4">
        <div class="card-header bg-white"><h2 class="h5 mb-1">Cashier School Sale Void Requests (OR-04)</h2><p class="small text-muted mb-0">Approve or reject full-line School Sale cash-refund requests. The requesting Cashier executes only after approval.</p></div>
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
</main>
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
