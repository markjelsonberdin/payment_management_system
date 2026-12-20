<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
requirePaymentPermission('billing.bulk.view');
requirePaymentPermission('billing.bulk.approve');

$pageTitle = 'Bulk Billing Approvals';
$activeModule = 'payment';
$activePage = 'accounting_manager/bulk-billing-approvals';
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Bulk Billing Approvals', 'url' => null],
];
$approvalCsrf = generateCsrfToken();
$approvalEndpoint = BASE_URL . '/modules/payment/api/accounting/managed-billing-runs.php';
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page pms-ui py-4">
    <header class="page-header mb-4">
        <div>
            <span class="pms-head__badge"><i class="ti ti-shield-check" aria-hidden="true"></i>Accounting Manager · Maker-checker control</span>
            <h1 class="h3 mb-1">Bulk Billing Approvals</h1>
            <p class="text-muted mb-0">Review pending runs prepared by Accounting Officers. You cannot approve a run that you created.</p>
        </div>
    </header>

    <section class="card border-0 shadow-sm" aria-labelledby="pendingBulkRunsTitle">
        <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2 py-3">
            <div>
                <h2 class="h5 mb-1" id="pendingBulkRunsTitle">Pending approval</h2>
                <p class="small text-muted mb-0">Only Draft runs appear here. Approval is recorded before processing can begin.</p>
            </div>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="refreshBulkRuns"><i class="ti ti-refresh me-1" aria-hidden="true"></i>Refresh</button>
        </div>
        <div class="card-body">
            <div id="bulkApprovalStatus" class="small text-muted mb-3" role="status" aria-live="polite">Loading pending runs…</div>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead><tr><th>Run</th><th>Academic term</th><th>Prepared by</th><th class="text-end">Students</th><th class="text-end">Projected amount</th><th>Created</th><th class="text-end">Action</th></tr></thead>
                    <tbody id="bulkApprovalRows"><tr><td colspan="7" class="text-center text-muted py-4">Loading…</td></tr></tbody>
                </table>
            </div>
        </div>
    </section>
</main>
<script>
(() => {
    'use strict';
    const endpoint = <?= json_encode($approvalEndpoint, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let csrfToken = <?= json_encode($approvalCsrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const rows = document.getElementById('bulkApprovalRows');
    const status = document.getElementById('bulkApprovalStatus');
    const refreshButton = document.getElementById('refreshBulkRuns');

    const cell = (value, className = '') => {
        const td = document.createElement('td');
        td.textContent = value == null || value === '' ? '—' : String(value);
        if (className) td.className = className;
        return td;
    };
    const money = value => Number.isFinite(Number(value))
        ? new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value))
        : 'Unavailable';

    async function request(payload) {
        const response = await fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify({ ...payload, csrf_token: csrfToken })
        });
        const result = await response.json();
        if (result.csrf_token) csrfToken = result.csrf_token;
        if (!response.ok || result.ok !== true) {
            throw new Error(result.message || 'The request could not be completed.');
        }
        return result.data;
    }

    async function loadRuns() {
        refreshButton.disabled = true;
        status.textContent = 'Loading pending runs…';
        rows.replaceChildren();
        try {
            const data = await request({ action: 'list_runs', status: 'Draft', page: 1, page_size: 50 });
            const runs = Array.isArray(data.runs) ? data.runs : [];
            if (!runs.length) {
                const emptyRow = document.createElement('tr');
                const emptyCell = cell('No pending Bulk Billing runs.', 'text-center text-muted py-4');
                emptyCell.colSpan = 7;
                emptyRow.append(emptyCell);
                rows.append(emptyRow);
                status.textContent = 'No runs are waiting for approval.';
                return;
            }
            for (const run of runs) {
                const tr = document.createElement('tr');
                tr.append(cell('#' + run.run_id));
                tr.append(cell(String(run.academic_year || '') + ' · ' + String(run.semester || '') + ' semester'));
                tr.append(cell(run.initiated_by_name_snapshot || ('User #' + run.initiated_by)));
                tr.append(cell(run.projected_student_count, 'text-end'));
                tr.append(cell(money(run.projected_amount), 'text-end'));
                tr.append(cell(run.created_at));
                const action = document.createElement('td');
                action.className = 'text-end';
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-primary btn-sm';
                button.textContent = 'Approve';
                button.addEventListener('click', async () => {
                    if (!window.confirm('Approve Bulk Billing run #' + run.run_id + '? Processing will be enabled after approval.')) return;
                    button.disabled = true;
                    status.textContent = 'Recording approval for run #' + run.run_id + '…';
                    try {
                        await request({ action: 'approve', run_id: Number(run.run_id) });
                        status.textContent = 'Run #' + run.run_id + ' approved. Refreshing the queue…';
                        await loadRuns();
                    } catch (error) {
                        button.disabled = false;
                        status.textContent = error.message;
                    }
                });
                action.append(button);
                tr.append(action);
                rows.append(tr);
            }
            status.textContent = runs.length + ' pending run(s).';
        } catch (error) {
            const tr = document.createElement('tr');
            const td = cell(error.message, 'text-center text-danger py-4');
            td.colSpan = 7;
            tr.append(td);
            rows.append(tr);
            status.textContent = 'Pending runs could not be loaded.';
        } finally {
            refreshButton.disabled = false;
        }
    }

    refreshButton.addEventListener('click', loadRuns);
    loadRuns();
})();
</script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
