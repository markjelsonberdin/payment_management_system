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
$approvalEndpoint = BASE_URL . '/modules/payment/api/accounting/ready-to-bill.php';
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<div class="container-fluid payment-page pms-ui py-4">
    <header class="page-header mb-4">
        <div>
            <span class="pms-head__badge"><i class="ti ti-shield-check" aria-hidden="true"></i>Accounting Manager · OR-05 Maker-Checker Control</span>
            <h1 class="h3 mb-1">Bulk Billing Approvals</h1>
            <p class="text-muted mb-0">Inspect submitted snapshots, fee breakdowns, exclusions, and duplicate reports. Approve the entire run in one action or return it with mandatory remarks.</p>
        </div>
    </header>

    <section class="card border-0 shadow-sm" aria-labelledby="pendingBulkRunsTitle">
        <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2 py-3">
            <div>
                <h2 class="h5 mb-1" id="pendingBulkRunsTitle">Bulk Billing Queue</h2>
                <p class="small text-muted mb-0">Submitted and Resubmitted runs expire automatically after 7 calendar days. You cannot approve your own submitted run.</p>
            </div>
            <div class="d-flex gap-2 align-items-center">
                <select id="bulkRunStatusFilter" class="form-select form-select-sm" aria-label="Filter Bulk Billing runs">
                    <option value="SUBMITTED,RESUBMITTED" selected>Pending approval (Submitted / Resubmitted)</option>
                    <option value="RETURNED_FOR_CORRECTION">Returned for correction</option>
                    <option value="APPROVED_PENDING_POSTING,POSTING_FAILED">Approved / Posting Failed</option>
                    <option value="POSTED">Posted</option>
                    <option value="EXPIRED,CANCELLED">Expired / Cancelled</option>
                    <option value="">All runs</option>
                </select>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="refreshBulkRuns"><i class="ti ti-refresh me-1" aria-hidden="true"></i>Refresh</button>
            </div>
        </div>
        <div class="card-body">
            <div id="bulkApprovalStatus" class="small text-muted mb-3" role="status" aria-live="polite">Loading pending runs…</div>
            <div class="table-responsive">
                <table class="table table-hover align-middle">
                    <thead>
                        <tr>
                            <th>Run</th>
                            <th>Academic Term</th>
                            <th>Status / Rev</th>
                            <th>Submitted By</th>
                            <th class="text-end">Included / Held</th>
                            <th class="text-end">Total Amount</th>
                            <th>Expires</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody id="bulkApprovalRows"><tr><td colspan="8" class="text-center text-muted py-4">Loading…</td></tr></tbody>
                </table>
            </div>
        </div>
    </section>

    <section class="card border-0 shadow-sm mt-4" id="bulkReviewPanel" hidden aria-labelledby="bulkReviewTitle">
        <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2 py-3">
            <div>
                <h2 class="h5 mb-1" id="bulkReviewTitle">Run Review</h2>
                <p class="small text-muted mb-0" id="bulkReviewMeta"></p>
            </div>
            <div class="d-flex gap-2">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="closeBulkReview">Close</button>
            </div>
        </div>
        <div class="card-body" id="bulkReviewBody"></div>
    </section>
</div>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script>
(() => {
    'use strict';
    const endpoint = <?= json_encode($approvalEndpoint, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const csrfToken = <?= json_encode($approvalCsrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const money = window.SMS2MoneyFormat;
    const popup = window.smsPopup || null;
    const rows = document.getElementById('bulkApprovalRows');
    const status = document.getElementById('bulkApprovalStatus');
    const statusFilter = document.getElementById('bulkRunStatusFilter');
    const refreshButton = document.getElementById('refreshBulkRuns');
    const reviewPanel = document.getElementById('bulkReviewPanel');
    const reviewTitle = document.getElementById('bulkReviewTitle');
    const reviewMeta = document.getElementById('bulkReviewMeta');
    const reviewBody = document.getElementById('bulkReviewBody');
    const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const fmt = v => v === null || v === undefined ? '—' : '₱' + money.formatDecimal(v);
    const notify = (type, msg) => { if (popup && typeof popup.notify === 'function') popup.notify(type, msg); };

    async function apiGet(action, params = {}) {
        const res = await fetch(endpoint + '?' + new URLSearchParams({ action, ...params }), {
            method: 'GET', credentials: 'same-origin', headers: { 'Accept': 'application/json' }
        });
        const json = await res.json();
        if (!res.ok || json.ok !== true) throw new Error(json.message || 'Unable to load Bulk Billing data.');
        return json.data;
    }

    async function apiPost(payload) {
        const res = await fetch(endpoint, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrfToken },
            body: JSON.stringify(payload)
        });
        const json = await res.json();
        if (!res.ok || json.ok !== true) throw new Error(json.message || 'Action could not be completed.');
        return json.data;
    }

    async function confirmAction(title, message) {
        if (popup && typeof popup.confirm === 'function') {
            return await popup.confirm({ title, message });
        }
        return true;
    }

    async function loadRuns() {
        refreshButton.disabled = true;
        status.textContent = 'Loading Bulk Billing runs…';
        rows.replaceChildren();
        try {
            const params = { page: 1, page_size: 50 };
            if (statusFilter.value) params.status = statusFilter.value;
            const data = await apiGet('runs', params);
            const list = Array.isArray(data.runs) ? data.runs : [];
            if (!list.length) {
                rows.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">No Bulk Billing runs match this filter.</td></tr>';
                status.textContent = '0 run(s) found.';
                return;
            }
            for (const run of list) {
                const s = run.summary || {};
                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td><strong>#${run.run_id}</strong>${run.parent_run_id ? `<br><small class="text-muted">Supplemental of #${run.parent_run_id}</small>` : ''}</td>
                    <td>${esc((run.ay_code || '') + (run.semester_type ? ' · ' + run.semester_type : ''))}</td>
                    <td><span class="badge text-bg-secondary">${esc(run.status)}</span> <small class="text-muted">v${run.revision_no}</small></td>
                    <td>${esc(run.submitted_by_name_snapshot || ('User #' + (run.submitted_by || run.actor_id)))}</td>
                    <td class="text-end">${s.included_count ?? '—'} / ${s.held_count ?? 0}</td>
                    <td class="text-end fw-semibold">${fmt(s.total_amount)}</td>
                    <td><small>${esc(run.expires_at || '—')}</small></td>
                    <td class="text-end">
                        <button type="button" class="btn btn-outline-primary btn-sm" data-inspect="${run.run_id}">Review</button>
                    </td>
                `;
                rows.append(tr);
            }
            rows.querySelectorAll('[data-inspect]').forEach(btn => btn.addEventListener('click', () => openReview(Number(btn.dataset.inspect))));
            status.textContent = list.length + ' run(s) loaded.';
        } catch (err) {
            rows.innerHTML = `<tr><td colspan="8" class="text-center text-danger py-4">${esc(err.message)}</td></tr>`;
            status.textContent = err.message;
        } finally {
            refreshButton.disabled = false;
        }
    }

    async function openReview(runId) {
        reviewPanel.hidden = false;
        reviewTitle.textContent = `Reviewing Bulk Billing Run #${runId}…`;
        reviewMeta.textContent = '';
        reviewBody.innerHTML = '<p class="text-muted">Loading frozen snapshot, fee breakdown, exclusions, and duplicate report…</p>';
        try {
            const d = await apiGet('run-detail', { run_id: runId });
            const s = d.summary || {};
            const actionable = ['SUBMITTED', 'RESUBMITTED'].includes(d.status);
            reviewTitle.textContent = `Bulk Billing Run #${d.run_id} — ${d.status} (v${d.revision_no})`;
            reviewMeta.textContent = `Submitted by ${d.submitted_by_name_snapshot || ('User #' + (d.submitted_by || d.actor_id))} · Expires ${d.expires_at || '—'} · Snapshot ${d.manifest_hash.slice(0, 16)}…`;
            const breakdownRows = (s.fee_breakdown || []).map(b => `<tr><td>${esc(b.group_name)}</td><td>${esc(b.breakdown_name)}</td><td>${esc(b.behavior)}</td><td class="text-end">${b.student_count}</td><td class="text-end">${fmt(b.amount)}</td></tr>`).join('') || '<tr><td colspan="5" class="text-muted">No fee breakdown lines.</td></tr>';
            const exclusionRows = (s.exclusion_report || []).map(x => `<tr><td>${esc(x.full_name)}</td><td>${esc(x.student_number)}</td><td>${esc(x.reason)}</td></tr>`).join('') || '<tr><td colspan="3" class="text-muted">No excluded/held students.</td></tr>';
            const duplicateRows = (d.duplicate_report || []).map(x => `<tr><td>${esc(x.full_name)}</td><td>${esc(x.student_number)}</td><td>${esc(x.fee_reference || 'Cohort record')}</td><td>${esc(x.duplicate_reason)}</td></tr>`).join('') || '<tr><td colspan="4" class="text-muted">No duplicates detected.</td></tr>';
            const studentRows = (d.assignments || []).map(a => `<tr>
                <td>${esc(a.student.full_name)}<br><small class="text-muted">${esc(a.student.student_number)}</small></td>
                <td>${esc((a.student.program_code || '—') + ' / Yr ' + (a.student.year_level || '—'))}</td>
                <td><span class="badge text-bg-light text-dark">${esc(a.status)}</span>${a.hold_reason ? `<br><small class="text-muted">${esc(a.hold_reason)}</small>` : ''}${a.return_remarks ? `<br><small class="text-danger">${esc(a.return_remarks)}</small>` : ''}</td>
                <td class="text-end">${a.preview ? fmt(a.preview.amount) : '—'}</td>
                <td class="text-end">${actionable && a.status === 'Pending' ? `<button type="button" class="btn btn-outline-warning btn-sm" data-return-assessment="${a.assignment_id}">Return</button>` : '—'}</td>
            </tr>`).join('');

            reviewBody.innerHTML = `
                <div class="row g-3 mb-4">
                    <div class="col-md-3"><div class="p-3 bg-light rounded"><div class="small text-muted">Total Assessed</div><div class="h5 mb-0">${fmt(s.total_amount)}</div></div></div>
                    <div class="col-md-3"><div class="p-3 bg-light rounded"><div class="small text-muted">Included / Total</div><div class="h5 mb-0">${s.included_count ?? 0} / ${s.total_students ?? 0}</div></div></div>
                    <div class="col-md-3"><div class="p-3 bg-light rounded"><div class="small text-muted">Held / Duplicates</div><div class="h5 mb-0">${d.counts.Held} / ${(d.duplicate_report || []).length}</div></div></div>
                    <div class="col-md-3"><div class="p-3 bg-light rounded"><div class="small text-muted">Returned / Attention</div><div class="h5 mb-0">${d.counts.Returned} / ${d.counts.NeedsAttention}</div></div></div>
                </div>
                ${actionable ? `
                <div class="border rounded p-3 mb-4">
                    <h3 class="h6 mb-2">Manager Decision</h3>
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                        <button type="button" class="btn btn-primary" id="btnApproveAndPostRun">Approve &amp; Post Entire Run</button>
                    </div>
                    <div class="row g-2 align-items-end">
                        <div class="col-md-9">
                            <label for="managerReturnRemarks" class="form-label small mb-1">Return remarks (mandatory to return entire run or individual assessment)</label>
                            <input type="text" id="managerReturnRemarks" class="form-control form-control-sm" maxlength="1000" placeholder="Specify correction required by Accounting Officer">
                        </div>
                        <div class="col-md-3">
                            <button type="button" class="btn btn-outline-danger btn-sm w-100" id="btnReturnEntireRun">Return Entire Run</button>
                        </div>
                    </div>
                </div>` : ''}
                <h3 class="h6">Fee Breakdown</h3>
                <div class="table-responsive mb-3"><table class="table table-sm"><thead><tr><th>Group</th><th>Fee</th><th>Behavior</th><th class="text-end">Students</th><th class="text-end">Subtotal</th></tr></thead><tbody>${breakdownRows}</tbody></table></div>
                <h3 class="h6">Exclusions &amp; Holds</h3>
                <div class="table-responsive mb-3"><table class="table table-sm"><thead><tr><th>Student</th><th>Number</th><th>Reason</th></tr></thead><tbody>${exclusionRows}</tbody></table></div>
                <h3 class="h6">Duplicate Report</h3>
                <div class="table-responsive mb-3"><table class="table table-sm"><thead><tr><th>Student</th><th>Number</th><th>Reference</th><th>Reason</th></tr></thead><tbody>${duplicateRows}</tbody></table></div>
                <h3 class="h6">Student-Level Assessments</h3>
                <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Student</th><th>Program / Year</th><th>Status</th><th class="text-end">Amount</th><th class="text-end">Assessment Action</th></tr></thead><tbody>${studentRows}</tbody></table></div>
            `;

            document.getElementById('btnApproveAndPostRun')?.addEventListener('click', async () => {
                const ok = await confirmAction('Approve & Post Bulk Billing Run', `Approve Bulk Billing run #${d.run_id} and initiate automatic posting for ${s.included_count ?? 0} student(s)?`);
                if (!ok) return;
                try {
                    const posted = await apiPost({ action: 'approve', run_id: d.run_id, auto_post: true });
                    notify('success', `Run #${d.run_id} approved (${posted.status}).`);
                    await loadRuns();
                    await openReview(d.run_id);
                } catch (err) { notify('error', err.message); status.textContent = err.message; }
            });

            document.getElementById('btnReturnEntireRun')?.addEventListener('click', async () => {
                const remarks = (document.getElementById('managerReturnRemarks')?.value || '').trim();
                if (!remarks) { notify('error', 'Mandatory remarks are required to return a run.'); return; }
                try {
                    await apiPost({ action: 'return-run', run_id: d.run_id, remarks });
                    notify('success', `Run #${d.run_id} returned for correction.`);
                    await loadRuns();
                    await openReview(d.run_id);
                } catch (err) { notify('error', err.message); status.textContent = err.message; }
            });

            reviewBody.querySelectorAll('[data-return-assessment]').forEach(btn => btn.addEventListener('click', async () => {
                const remarks = (document.getElementById('managerReturnRemarks')?.value || '').trim();
                if (!remarks) { notify('error', 'Enter remarks in the Return Remarks field above before returning an individual assessment.'); return; }
                try {
                    await apiPost({ action: 'return-assessment', run_id: d.run_id, assignment_id: Number(btn.dataset.returnAssessment), remarks });
                    notify('success', 'Individual assessment returned. Entire run is now on hold pending Officer correction.');
                    await loadRuns();
                    await openReview(d.run_id);
                } catch (err) { notify('error', err.message); status.textContent = err.message; }
            }));
        } catch (err) {
            reviewBody.innerHTML = `<p class="text-danger mb-0">${esc(err.message)}</p>`;
        }
    }

    document.getElementById('closeBulkReview').addEventListener('click', () => { reviewPanel.hidden = true; });
    refreshButton.addEventListener('click', loadRuns);
    statusFilter.addEventListener('change', loadRuns);
    loadRuns();
})();
</script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
