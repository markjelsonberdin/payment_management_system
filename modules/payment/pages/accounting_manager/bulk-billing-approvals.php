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
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=6'];
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Financial Oversight', 'url' => BASE_URL . '/modules/payment/pages/accounting_manager/dashboard.php'],
    ['label' => 'Bulk Billing Approvals', 'url' => null],
];
$approvalCsrf = generateCsrfToken();
$approvalEndpoint = BASE_URL . '/modules/payment/api/accounting/ready-to-bill.php';
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page pms-ui py-4 accounting-dashboard">
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-checklist" aria-hidden="true"></i></span>
            <div>
                <h1>Bulk Billing Approvals</h1>
                <p class="mgr-header__sub">Inspect frozen assessment snapshots, fee breakdowns, exclusions, and duplicate reports before approving or returning runs.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <a class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/dashboard.php', ENT_QUOTES, 'UTF-8') ?>">
                <i class="ti ti-arrow-left" aria-hidden="true"></i>
                <span>Back to Oversight</span>
            </a>
        </div>
    </header>

    <section class="accounting-panel" aria-labelledby="pendingBulkRunsTitle">
        <div class="accounting-panel__heading flex-wrap">
            <div>
                <h2 id="pendingBulkRunsTitle">Bulk Billing Approval Queue (OR-05)</h2>
                <p>Submitted and Resubmitted runs expire automatically after 7 calendar days. Maker-Checker prevents self-approval.</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <input type="search" id="bulkRunSearch" class="form-control form-control-sm" style="min-width:190px;max-width:230px" placeholder="Search run #, term, or officer…" aria-label="Search Bulk Billing runs">
                <select id="bulkRunStatusFilter" class="form-select form-select-sm" style="min-width:210px" aria-label="Filter Bulk Billing runs">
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

        <div id="bulkApprovalStatus" class="small text-muted mb-3" role="status" aria-live="polite">Loading pending runs…</div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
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
    </section>

    <section class="accounting-panel mt-4" id="bulkReviewPanel" hidden aria-labelledby="bulkReviewTitle">
        <div class="accounting-panel__heading flex-wrap">
            <div>
                <h2 id="bulkReviewTitle">Run Review</h2>
                <p id="bulkReviewMeta"></p>
            </div>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="closeBulkReview">
                <i class="ti ti-x me-1" aria-hidden="true"></i>Close Review
            </button>
        </div>
        <div id="bulkReviewBody"></div>
    </section>
</main>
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
    const runSearch = document.getElementById('bulkRunSearch');
    const refreshButton = document.getElementById('refreshBulkRuns');
    const reviewPanel = document.getElementById('bulkReviewPanel');
    const reviewTitle = document.getElementById('bulkReviewTitle');
    const reviewMeta = document.getElementById('bulkReviewMeta');
    const reviewBody = document.getElementById('bulkReviewBody');
    let loadedRuns = [];

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const fmt = (v) => (v === null || v === undefined ? '—' : '₱' + (money ? money.formatDecimal(v) : String(v)));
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

    function renderRunRows() {
        const q = (runSearch?.value || '').trim().toLowerCase();
        const filtered = q === '' ? loadedRuns : loadedRuns.filter((run) => {
            const hay = `#${run.run_id} ${run.ay_code || ''} ${run.semester_type || ''} ${run.status || ''} ${run.submitted_by_name_snapshot || ''}`.toLowerCase();
            return hay.includes(q);
        });
        rows.replaceChildren();
        if (!filtered.length) {
            rows.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">No Bulk Billing runs match this filter.</td></tr>';
            status.textContent = '0 run(s) shown.';
            return;
        }
        for (const run of filtered) {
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
        rows.querySelectorAll('[data-inspect]').forEach((btn) => btn.addEventListener('click', () => openReview(Number(btn.dataset.inspect))));
        status.textContent = `${filtered.length} run(s) displayed.`;
    }

    async function loadRuns() {
        refreshButton.disabled = true;
        status.textContent = 'Loading Bulk Billing runs…';
        try {
            const params = { page: 1, page_size: 50 };
            if (statusFilter.value) params.status = statusFilter.value;
            const data = await apiGet('runs', params);
            loadedRuns = Array.isArray(data.runs) ? data.runs : [];
            renderRunRows();
        } catch (err) {
            loadedRuns = [];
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
        reviewBody.innerHTML = '<p class="text-muted small mb-0">Loading frozen snapshot, fee breakdown, exclusions, and duplicate report…</p>';
        reviewPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        try {
            const d = await apiGet('run-detail', { run_id: runId });
            const s = d.summary || {};
            const actionable = ['SUBMITTED', 'RESUBMITTED'].includes(d.status);
            reviewTitle.textContent = `Bulk Billing Run #${d.run_id} — ${d.status} (v${d.revision_no})`;
            reviewMeta.textContent = `Submitted by ${d.submitted_by_name_snapshot || ('User #' + (d.submitted_by || d.actor_id))} · Expires ${d.expires_at || '—'} · Snapshot ${String(d.manifest_hash || '').slice(0, 16)}…`;

            const breakdownRows = (s.fee_breakdown || []).map((b) => `<tr><td>${esc(b.group_name)}</td><td>${esc(b.breakdown_name)}</td><td>${esc(b.behavior)}</td><td class="text-end">${b.student_count}</td><td class="text-end fw-semibold">${fmt(b.amount)}</td></tr>`).join('') || '<tr><td colspan="5" class="text-muted text-center py-3">No fee breakdown lines.</td></tr>';
            const exclusionRows = (s.exclusion_report || []).map((x) => `<tr><td>${esc(x.full_name)}</td><td>${esc(x.student_number)}</td><td>${esc(x.reason)}</td></tr>`).join('') || '<tr><td colspan="3" class="text-muted text-center py-3">No excluded or held students.</td></tr>';
            const duplicateRows = (d.duplicate_report || []).map((x) => `<tr><td>${esc(x.full_name)}</td><td>${esc(x.student_number)}</td><td>${esc(x.fee_reference || 'Cohort record')}</td><td>${esc(x.duplicate_reason)}</td></tr>`).join('') || '<tr><td colspan="4" class="text-muted text-center py-3">No duplicates detected.</td></tr>';
            const assignments = Array.isArray(d.assignments) ? d.assignments : [];

            reviewBody.innerHTML = `
                <div class="row g-3 mb-4">
                    <div class="col-6 col-lg-3"><div class="mgr-source-tile"><div class="mgr-sublabel mb-1">Total Assessed</div><div class="h5 fw-bold mb-0">${fmt(s.total_amount)}</div></div></div>
                    <div class="col-6 col-lg-3"><div class="mgr-source-tile"><div class="mgr-sublabel mb-1">Included / Total</div><div class="h5 fw-bold mb-0">${s.included_count ?? 0} / ${s.total_students ?? 0}</div></div></div>
                    <div class="col-6 col-lg-3"><div class="mgr-source-tile"><div class="mgr-sublabel mb-1">Held / Duplicates</div><div class="h5 fw-bold mb-0">${d.counts?.Held ?? 0} / ${(d.duplicate_report || []).length}</div></div></div>
                    <div class="col-6 col-lg-3"><div class="mgr-source-tile"><div class="mgr-sublabel mb-1">Returned / Attention</div><div class="h5 fw-bold mb-0">${d.counts?.Returned ?? 0} / ${d.counts?.NeedsAttention ?? 0}</div></div></div>
                </div>
                ${actionable ? `
                <div class="mgr-source-tile mb-4">
                    <h3 class="h6 fw-bold mb-2">Manager Decision (OR-05)</h3>
                    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                        <button type="button" class="btn btn-primary btn-sm" id="btnApproveAndPostRun"><i class="ti ti-check me-1" aria-hidden="true"></i>Approve &amp; Post Entire Run</button>
                    </div>
                    <div class="row g-2 align-items-end">
                        <div class="col-12 col-md-9">
                            <label for="managerReturnRemarks" class="form-label small fw-semibold mb-1">Return remarks (mandatory to return entire run or individual assessment)</label>
                            <input type="text" id="managerReturnRemarks" class="form-control form-control-sm" maxlength="1000" placeholder="Specify correction required by Accounting Officer">
                        </div>
                        <div class="col-12 col-md-3">
                            <button type="button" class="btn btn-outline-danger btn-sm w-100" id="btnReturnEntireRun">Return Entire Run</button>
                        </div>
                    </div>
                </div>` : ''}

                <ul class="nav nav-tabs mb-3" id="bulkReviewTabs" role="tablist">
                    <li class="nav-item" role="presentation"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabBulkBreakdown" type="button" role="tab">Fee Breakdown (${(s.fee_breakdown || []).length})</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabBulkExclusions" type="button" role="tab">Exclusions &amp; Duplicates (${(s.exclusion_report || []).length + (d.duplicate_report || []).length})</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabBulkStudents" type="button" role="tab">Student Assessments (${assignments.length})</button></li>
                </ul>

                <div class="tab-content">
                    <div class="tab-pane fade show active" id="tabBulkBreakdown" role="tabpanel">
                        <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Group</th><th>Fee</th><th>Behavior</th><th class="text-end">Students</th><th class="text-end">Subtotal</th></tr></thead><tbody>${breakdownRows}</tbody></table></div>
                    </div>
                    <div class="tab-pane fade" id="tabBulkExclusions" role="tabpanel">
                        <h3 class="h6 fw-bold mb-2">Exclusions &amp; Holds</h3>
                        <div class="table-responsive mb-4"><table class="table table-sm align-middle mb-0"><thead><tr><th>Student</th><th>Number</th><th>Reason</th></tr></thead><tbody>${exclusionRows}</tbody></table></div>
                        <h3 class="h6 fw-bold mb-2">Duplicate Report</h3>
                        <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Student</th><th>Number</th><th>Reference</th><th>Reason</th></tr></thead><tbody>${duplicateRows}</tbody></table></div>
                    </div>
                    <div class="tab-pane fade" id="tabBulkStudents" role="tabpanel">
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <input type="search" id="bulkStudentSearch" class="form-control form-control-sm" style="max-width:280px" placeholder="Search student name or number…" aria-label="Search students in this run">
                            <select id="bulkStudentStatusFilter" class="form-select form-select-sm" style="max-width:190px" aria-label="Filter student assessment status">
                                <option value="">All statuses</option>
                                <option value="Pending">Pending</option>
                                <option value="Held">Held</option>
                                <option value="Returned">Returned</option>
                                <option value="Posted">Posted</option>
                            </select>
                        </div>
                        <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Student</th><th>Program / Year</th><th>Status</th><th class="text-end">Amount</th><th class="text-end">Action</th></tr></thead><tbody id="bulkStudentRowsBody"></tbody></table></div>
                    </div>
                </div>
            `;

            const renderStudents = () => {
                const sq = (document.getElementById('bulkStudentSearch')?.value || '').trim().toLowerCase();
                const st = (document.getElementById('bulkStudentStatusFilter')?.value || '').trim();
                const list = assignments.filter((a) => {
                    if (st && a.status !== st) return false;
                    if (!sq) return true;
                    return `${a.student?.full_name || ''} ${a.student?.student_number || ''} ${a.student?.program_code || ''}`.toLowerCase().includes(sq);
                });
                const tbody = document.getElementById('bulkStudentRowsBody');
                if (!tbody) return;
                tbody.innerHTML = list.length ? list.map((a) => `<tr>
                    <td><strong>${esc(a.student.full_name)}</strong><small class="d-block text-muted">${esc(a.student.student_number)}</small></td>
                    <td>${esc((a.student.program_code || '—') + ' / Yr ' + (a.student.year_level || '—'))}</td>
                    <td><span class="badge text-bg-secondary">${esc(a.status)}</span>${a.hold_reason ? `<small class="d-block text-muted">${esc(a.hold_reason)}</small>` : ''}${a.return_remarks ? `<small class="d-block text-danger">${esc(a.return_remarks)}</small>` : ''}</td>
                    <td class="text-end fw-semibold">${a.preview ? fmt(a.preview.amount) : '—'}</td>
                    <td class="text-end">${actionable && a.status === 'Pending' ? `<button type="button" class="btn btn-outline-danger btn-sm" data-return-assessment="${a.assignment_id}">Return</button>` : '—'}</td>
                </tr>`).join('') : '<tr><td colspan="5" class="text-center text-muted py-3">No student assessments match your filter.</td></tr>';

                tbody.querySelectorAll('[data-return-assessment]').forEach((btn) => btn.addEventListener('click', async () => {
                    const remarks = (document.getElementById('managerReturnRemarks')?.value || '').trim();
                    if (!remarks) { notify('warning', 'Enter remarks in the Return Remarks field above before returning an individual assessment.'); return; }
                    const ok = await confirmAction('Return Individual Assessment', 'Return this student assessment for Officer correction? The entire run will stay on hold.');
                    if (!ok) return;
                    try {
                        await apiPost({ action: 'return-assessment', run_id: d.run_id, assignment_id: Number(btn.dataset.returnAssessment), remarks });
                        notify('success', 'Individual assessment returned. Entire run is now on hold pending Officer correction.');
                        await loadRuns();
                        await openReview(d.run_id);
                    } catch (err) { notify('error', err.message); status.textContent = err.message; }
                }));
            };
            document.getElementById('bulkStudentSearch')?.addEventListener('input', renderStudents);
            document.getElementById('bulkStudentStatusFilter')?.addEventListener('change', renderStudents);
            renderStudents();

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
                if (!remarks) { notify('warning', 'Mandatory remarks are required to return a run.'); return; }
                const ok = await confirmAction('Return Bulk Billing Run', `Return entire Bulk Billing run #${d.run_id} to Accounting Officer for correction?`);
                if (!ok) return;
                try {
                    await apiPost({ action: 'return-run', run_id: d.run_id, remarks });
                    notify('success', `Run #${d.run_id} returned for correction.`);
                    await loadRuns();
                    await openReview(d.run_id);
                } catch (err) { notify('error', err.message); status.textContent = err.message; }
            });
        } catch (err) {
            reviewBody.innerHTML = `<p class="text-danger small mb-0">${esc(err.message)}</p>`;
        }
    }

    document.getElementById('closeBulkReview').addEventListener('click', () => { reviewPanel.hidden = true; });
    refreshButton.addEventListener('click', loadRuns);
    statusFilter.addEventListener('change', loadRuns);
    runSearch.addEventListener('input', renderRunRows);
    loadRuns();
})();
</script>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
