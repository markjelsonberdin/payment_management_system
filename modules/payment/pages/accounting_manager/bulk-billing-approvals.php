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
$extraHeadCss = [BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9'];
$breadcrumbs = [
    ['label' => 'Payment Management', 'url' => BASE_URL . '/modules/payment/index.php'],
    ['label' => 'Financial Oversight', 'url' => BASE_URL . '/modules/payment/pages/accounting_manager/dashboard.php'],
    ['label' => 'Bulk Billing Approvals', 'url' => null],
];
$approvalCsrf = generateCsrfToken();
$approvalEndpoint = BASE_URL . '/modules/payment/api/accounting/ready-to-bill.php';
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/layout-start.php';
renderBreadcrumbs($breadcrumbs);
?>
<main class="container-fluid payment-page pms-ui py-4 accounting-dashboard">
    <!-- 1. Compact Header (MIS Admin + Stitch OR-05 standard) -->
    <header class="mgr-header">
        <div class="mgr-header__title-group">
            <span class="mgr-header__icon"><i class="ti ti-checklist" aria-hidden="true"></i></span>
            <div>
                <div class="mgr-header__title-row">
                    <h1>Bulk Billing Approvals</h1>
                    <span class="mgr-code-pill">OR-05</span>
                </div>
                <p class="mgr-header__sub">Inspect frozen assessment snapshots, fee breakdowns, exclusions, and duplicates before approving or returning runs.</p>
            </div>
        </div>
        <div class="mgr-header__actions">
            <?php paymentUserGuideButton('accounting_manager', 'bulk_billing_approvals'); ?>
            <a class="btn btn-outline-secondary btn-sm pms-btn-back d-inline-flex align-items-center gap-1" href="<?= htmlspecialchars(BASE_URL . '/modules/payment/pages/accounting_manager/dashboard.php', ENT_QUOTES, 'UTF-8') ?>">
                <i class="ti ti-arrow-left" aria-hidden="true"></i>
                <span>Back to Oversight</span>
            </a>
            <button type="button" class="accounting-dashboard__refresh-button" id="refreshBulkRuns">
                <i class="ti ti-refresh" aria-hidden="true"></i>
                <span>Refresh Queue</span>
            </button>
        </div>
    </header>

    <!-- 2. 4 Compact Live KPI Summary Cards (3px top accent) -->
    <section class="mgr-kpi-4grid" aria-label="Bulk Billing approval summary">
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Pending Review</span>
                <span class="accounting-kpi__icon"><i class="ti ti-clock-hour-4" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="kpiBulkPendingCount">—</p>
            <div class="accounting-kpi__foot"><span>Submitted / Resubmitted</span></div>
        </article>
        <article class="accounting-kpi">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Pending Assessment Total</span>
                <span class="accounting-kpi__icon"><i class="ti ti-wallet" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="kpiBulkPendingTotal">₱0.00</p>
            <div class="accounting-kpi__foot"><span>Frozen snapshot total</span></div>
        </article>
        <article class="accounting-kpi is-success">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Approved / Posting Queue</span>
                <span class="accounting-kpi__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="kpiBulkApprovedCount">—</p>
            <div class="accounting-kpi__foot"><span>Pending Posting or Retry</span></div>
        </article>
        <article class="accounting-kpi is-danger">
            <div class="accounting-kpi__top">
                <span class="accounting-kpi__label">Returned for Correction</span>
                <span class="accounting-kpi__icon"><i class="ti ti-arrow-back-up" aria-hidden="true"></i></span>
            </div>
            <p class="accounting-kpi__value mgr-tabular" id="kpiBulkReturnedCount">—</p>
            <div class="accounting-kpi__foot"><span>Held awaiting Officer revision</span></div>
        </article>
    </section>

    <!-- 3. Bulk Billing Approval Queue Card -->
    <section class="accounting-panel" aria-labelledby="pendingBulkRunsTitle">
        <div class="accounting-panel__heading flex-wrap">
            <div>
                <h2 id="pendingBulkRunsTitle">Bulk Billing Approval Queue</h2>
                <p>Submitted runs expire automatically after 7 calendar days · Maker-Checker enforced</p>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <div class="input-group input-group-sm" style="min-width:210px;max-width:250px">
                    <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
                    <input type="search" id="bulkRunSearch" class="form-control" placeholder="Search run #, term, or officer…" aria-label="Search Bulk Billing runs">
                </div>
                <select id="bulkRunStatusFilter" class="form-select form-select-sm w-auto" style="min-width:210px" aria-label="Filter Bulk Billing runs">
                    <option value="SUBMITTED,RESUBMITTED" selected>Pending approval (Submitted / Resubmitted)</option>
                    <option value="RETURNED_FOR_CORRECTION">Returned for correction</option>
                    <option value="APPROVED_PENDING_POSTING,POSTING_FAILED">Approved / Posting Failed</option>
                    <option value="POSTED">Posted</option>
                    <option value="EXPIRED,CANCELLED">Expired / Cancelled</option>
                    <option value="">All runs</option>
                </select>
            </div>
        </div>

        <div id="bulkApprovalStatus" class="small text-muted mb-3" role="status" aria-live="polite">Loading pending runs…</div>
        <div class="table-responsive mgr-desktop-table">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Run ID &amp; Type</th>
                        <th>Academic Term</th>
                        <th>Status &amp; Revision</th>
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
        <div id="bulkApprovalMobile" class="mgr-mobile-cards" aria-label="Bulk Billing queue mobile list"></div>
    </section>

    <!-- 4. Active Run Review Workspace Card -->
    <section class="accounting-panel mt-4" id="bulkReviewPanel" hidden aria-labelledby="bulkReviewTitle">
        <div class="accounting-panel__heading flex-wrap">
            <div>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <h2 id="bulkReviewTitle" class="mb-0">Run Review</h2>
                    <span id="bulkReviewStatusBadge"></span>
                </div>
                <p id="bulkReviewMeta" class="mt-1 mb-0"></p>
            </div>
            <button type="button" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1" id="closeBulkReview">
                <i class="ti ti-x" aria-hidden="true"></i>
                <span>Close Review</span>
            </button>
        </div>
        <div id="bulkReviewBody"></div>
    </section>

    <!-- Dedicated Individual Student Return Remarks Modal -->
    <div class="modal fade mgr-modal" id="modalReturnAssessment" tabindex="-1" aria-labelledby="modalReturnAssessmentLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5 mb-0" id="modalReturnAssessmentLabel">Return Individual Assessment</h2>
                        <p class="small text-muted mb-0" id="returnAssessmentSubtitle">Returning an individual assessment places the entire run on hold until corrected.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form id="returnAssessmentForm">
                    <div class="modal-body">
                        <input type="hidden" id="returnAssessmentRunId" value="">
                        <input type="hidden" id="returnAssessmentId" value="">
                        <label for="returnAssessmentRemarksInput" class="form-label small fw-semibold">Mandatory Correction Remarks <span class="text-danger">*</span></label>
                        <textarea id="returnAssessmentRemarksInput" class="form-control form-control-sm" rows="3" maxlength="1000" required placeholder="Describe what the Accounting Officer needs to fix for this student assessment…"></textarea>
                    </div>
                    <div class="mgr-modal-footer">
                        <p class="mgr-modal-footer__note">Entire Bulk Billing run remains held until resubmitted.</p>
                        <div class="d-flex gap-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal"><i class="ti ti-x" aria-hidden="true"></i><span>Cancel</span></button>
                            <button type="submit" class="btn btn-danger btn-sm" id="btnConfirmReturnAssessment"><i class="ti ti-arrow-back-up" aria-hidden="true"></i><span>Confirm Return</span></button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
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
    const mobileRows = document.getElementById('bulkApprovalMobile');
    const status = document.getElementById('bulkApprovalStatus');
    const statusFilter = document.getElementById('bulkRunStatusFilter');
    const runSearch = document.getElementById('bulkRunSearch');
    const refreshButton = document.getElementById('refreshBulkRuns');
    const reviewPanel = document.getElementById('bulkReviewPanel');
    const reviewTitle = document.getElementById('bulkReviewTitle');
    const reviewStatusBadge = document.getElementById('bulkReviewStatusBadge');
    const reviewMeta = document.getElementById('bulkReviewMeta');
    const reviewBody = document.getElementById('bulkReviewBody');
    const kpiPendingCount = document.getElementById('kpiBulkPendingCount');
    const kpiPendingTotal = document.getElementById('kpiBulkPendingTotal');
    const kpiApprovedCount = document.getElementById('kpiBulkApprovedCount');
    const kpiReturnedCount = document.getElementById('kpiBulkReturnedCount');
    const returnModalEl = document.getElementById('modalReturnAssessment');
    const returnForm = document.getElementById('returnAssessmentForm');
    let loadedRuns = [];
    let activeRunId = null;

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const fmt = (v) => (v === null || v === undefined ? '—' : '₱' + (money ? money.formatDecimal(String(v)) : String(v)));
    const notify = (type, msg) => {
        if (popup && typeof popup.notify === 'function') {
            popup.notify({ type: type === 'danger' ? 'error' : type, message: msg });
        }
    };

    // Exact BigInt centavo parser/formatter to avoid float drift in KPI totals.
    function toCentavosBigInt(val) {
        if (money && typeof money.toCentavos === 'function') {
            return money.toCentavos(String(val ?? '0.00')) ?? 0n;
        }
        return 0n;
    }
    function fromCentavosBigInt(centavos) {
        if (money && typeof money.formatCentavos === 'function') {
            return '₱' + money.formatCentavos(typeof centavos === 'bigint' ? centavos : 0n);
        }
        return fmt('0.00');
    }

    function statusPill(rawStatus, extraLabel = '') {
        const key = String(rawStatus || '').toUpperCase();
        const map = {
            SUBMITTED: ['Submitted', 'is-info'],
            RESUBMITTED: ['Resubmitted', 'is-info'],
            RETURNED_FOR_CORRECTION: ['Returned', 'is-danger'],
            APPROVED_PENDING_POSTING: ['Approved Pending Posting', 'is-success'],
            POSTING_FAILED: ['Posting Failed', 'is-warning'],
            POSTED: ['Posted', 'is-success'],
            EXPIRED: ['Expired', 'is-neutral'],
            CANCELLED: ['Cancelled', 'is-neutral'],
            PENDING: ['Pending', 'is-info'],
            HELD: ['Held', 'is-warning'],
            RETURNED: ['Returned', 'is-danger'],
            STANDARD: ['Standard', 'is-info'],
            'ONE-TIME': ['One-Time', 'is-primary'],
            ONE_TIME: ['One-Time', 'is-primary']
        };
        const [label, cls] = map[key] || [String(rawStatus || 'Unknown'), 'is-neutral'];
        return `<span class="mgr-status-pill ${cls}">${esc(label)}${extraLabel ? ' · ' + esc(extraLabel) : ''}</span>`;
    }

    function formatExpiryCountdown(expiresAt) {
        if (!expiresAt) return null;
        const raw = String(expiresAt).trim();
        if (!raw) return null;
        const normalized = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$/.test(raw)
            ? raw.replace(' ', 'T') + '+08:00'
            : raw;
        const targetMs = Date.parse(normalized);
        if (!Number.isFinite(targetMs)) return null;
        const diffMs = targetMs - Date.now();
        if (diffMs <= 0) {
            return { label: 'Expired', soon: true, expired: true };
        }
        const totalMinutes = Math.floor(diffMs / 60000);
        const totalHours = Math.floor(totalMinutes / 60);
        if (totalHours < 24) {
            const mins = totalMinutes % 60;
            const label = totalHours < 1 ? '< 1h left' : `${totalHours}h ${mins}m left`;
            return { label, soon: true, expired: false };
        }
        const days = Math.floor(totalHours / 24);
        const remHours = totalHours % 24;
        return {
            label: `${days}d ${remHours}h left`,
            soon: totalHours <= 48,
            expired: false
        };
    }

    function renderExpiryBadge(runStatus, expiresAt) {
        const st = String(runStatus || '').toUpperCase();
        if (st === 'POSTED') {
            return '<small class="text-muted">Completed</small>';
        }
        if ((st === 'SUBMITTED' || st === 'RESUBMITTED') && expiresAt) {
            const cd = formatExpiryCountdown(expiresAt);
            if (cd) {
                const titleAttr = ` title="${esc(expiresAt)}"`;
                if (cd.soon) {
                    const text = cd.expired ? 'Expired' : `expires in ${cd.label.replace(/ left$/, '')}`;
                    return `<span class="mgr-expiry-soon"${titleAttr}><i class="ti ti-clock-exclamation" aria-hidden="true"></i>${esc(text)}</span>`;
                }
                return `<small class="text-muted"${titleAttr}>${esc(cd.label)}</small>`;
            }
        }
        return `<small class="text-muted">${esc(expiresAt || '—')}</small>`;
    }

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
            return await popup.confirm({ title, message, actionLabel: 'Confirm', tone: 'primary' });
        }
        return true;
    }

    function renderKpiSummary(kpiSummary, fallbackRuns) {
        let pending = 0;
        let pendingTotalText = fmt('0.00');
        let approvedQueue = 0;
        let returned = 0;
        if (kpiSummary && typeof kpiSummary === 'object') {
            pending = Number(kpiSummary.pending_review_count ?? 0);
            pendingTotalText = fmt(kpiSummary.pending_assessment_total ?? '0.00');
            approvedQueue = Number(kpiSummary.approved_queue_count ?? 0);
            returned = Number(kpiSummary.returned_count ?? 0);
        } else {
            const allRuns = Array.isArray(fallbackRuns) ? fallbackRuns : [];
            let pendingCentavos = 0n;
            for (const run of allRuns) {
                const st = String(run.status || '').toUpperCase();
                if (st === 'SUBMITTED' || st === 'RESUBMITTED') {
                    pending++;
                    pendingCentavos += toCentavosBigInt(run.summary?.total_amount ?? '0.00');
                } else if (st === 'APPROVED_PENDING_POSTING' || st === 'POSTING_FAILED') {
                    approvedQueue++;
                } else if (st === 'RETURNED_FOR_CORRECTION') {
                    returned++;
                }
            }
            pendingTotalText = fromCentavosBigInt(pendingCentavos);
        }
        if (kpiPendingCount) kpiPendingCount.textContent = `${pending} ${pending === 1 ? 'Run' : 'Runs'}`;
        if (kpiPendingTotal) kpiPendingTotal.textContent = pendingTotalText;
        if (kpiApprovedCount) kpiApprovedCount.textContent = `${approvedQueue} ${approvedQueue === 1 ? 'Run' : 'Runs'}`;
        if (kpiReturnedCount) kpiReturnedCount.textContent = `${returned} ${returned === 1 ? 'Run' : 'Runs'}`;
    }

    function renderRunRows() {
        const q = (runSearch?.value || '').trim().toLowerCase();
        const filtered = q === '' ? loadedRuns : loadedRuns.filter((run) => {
            const hay = `#${run.run_id} ${run.ay_code || ''} ${run.semester_type || ''} ${run.status || ''} ${run.submitted_by_name_snapshot || ''}`.toLowerCase();
            return hay.includes(q);
        });
        rows.replaceChildren();
        if (mobileRows) mobileRows.replaceChildren();

        if (!filtered.length) {
            rows.innerHTML = '<tr><td colspan="8"><div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span><h3>All caught up</h3><p>No Bulk Billing runs match this filter.</p></div></td></tr>';
            if (mobileRows) mobileRows.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span><h3>All caught up</h3><p>No Bulk Billing runs match this filter.</p></div>';
            status.textContent = '0 run(s) shown.';
            return;
        }

        for (const run of filtered) {
            const s = run.summary || {};
            const isSelected = Number(run.run_id) === Number(activeRunId);
            const isActionable = ['SUBMITTED', 'RESUBMITTED'].includes(String(run.status || '').toUpperCase());
            const btnLabel = isSelected ? 'Reviewing' : (isActionable ? 'Review' : 'View');
            const btnClass = isSelected ? 'btn-primary' : (isActionable ? 'btn-outline-primary' : 'btn-outline-secondary');
            const termLabel = (run.ay_code || '') + (run.semester_type ? ' · ' + run.semester_type : '');
            const submitter = run.submitted_by_name_snapshot || ('User #' + (run.submitted_by || run.actor_id));
            const expiryBadgeHtml = renderExpiryBadge(run.status, run.expires_at);

            const tr = document.createElement('tr');
            if (isSelected) tr.className = 'mgr-table-row-active';
            tr.innerHTML = `
                <td>
                    <div class="d-flex flex-wrap align-items-center gap-1">
                        <strong class="${isSelected ? 'text-primary' : ''}">#${Number(run.run_id)}</strong>
                        ${run.parent_run_id ? `<span class="mgr-delta-pill">Supplemental of #${Number(run.parent_run_id)}</span>` : ''}
                    </div>
                </td>
                <td>${esc(termLabel)}</td>
                <td><div class="d-flex align-items-center gap-1">${statusPill(run.status)} <small class="text-muted fw-semibold">v${Number(run.revision_no)}</small></div></td>
                <td>${esc(submitter)}</td>
                <td class="text-end mgr-tabular">${s.included_count ?? '—'} / ${s.held_count ?? 0}</td>
                <td class="text-end fw-semibold mgr-tabular">${fmt(s.total_amount)}</td>
                <td>${expiryBadgeHtml}</td>
                <td class="text-end">
                    <button type="button" class="btn ${btnClass} btn-sm" data-inspect="${Number(run.run_id)}">${btnLabel}</button>
                </td>
            `;
            rows.append(tr);

            if (mobileRows) {
                const card = document.createElement('div');
                card.className = 'mgr-mobile-card' + (isSelected ? ' mgr-table-row-active' : '');
                card.innerHTML = `
                    <div class="mgr-mobile-card__row">
                        <div class="d-flex flex-wrap align-items-center gap-1">
                            <strong>#${Number(run.run_id)}</strong>
                            ${run.parent_run_id ? `<span class="mgr-delta-pill">Supplemental #${Number(run.parent_run_id)}</span>` : ''}
                        </div>
                        ${statusPill(run.status, 'v' + Number(run.revision_no))}
                    </div>
                    <div class="mgr-mobile-card__meta">${esc(termLabel)} · By ${esc(submitter)}</div>
                    <div class="mgr-mobile-card__row mt-2">
                        <div>
                            <div class="fw-bold mgr-tabular">${fmt(s.total_amount)}</div>
                            <div class="mgr-mobile-card__meta mt-0">${s.included_count ?? '—'} / ${s.held_count ?? 0} · ${expiryBadgeHtml}</div>
                        </div>
                        <button type="button" class="btn ${btnClass} btn-sm" data-inspect="${Number(run.run_id)}">${btnLabel}</button>
                    </div>
                `;
                mobileRows.append(card);
            }
        }

        document.querySelectorAll('[data-inspect]').forEach((btn) => btn.addEventListener('click', () => openReview(Number(btn.dataset.inspect))));
        status.textContent = `${filtered.length} run(s) displayed.`;
    }

    async function loadRuns() {
        refreshButton.disabled = true;
        refreshButton.classList.add('is-spinning');
        status.textContent = 'Loading Bulk Billing runs…';
        try {
            const params = { page: 1, page_size: 50 };
            if (statusFilter.value) params.status = statusFilter.value;
            const data = await apiGet('runs', params);
            loadedRuns = Array.isArray(data.runs) ? data.runs : [];
            renderKpiSummary(data.kpi_summary, loadedRuns);
            renderRunRows();
        } catch (err) {
            loadedRuns = [];
            rows.innerHTML = `<tr><td colspan="8" class="text-center text-danger py-4">${esc(err.message)}</td></tr>`;
            if (mobileRows) mobileRows.innerHTML = `<div class="p-3 text-danger small">${esc(err.message)}</div>`;
            status.textContent = err.message;
        } finally {
            refreshButton.disabled = false;
            refreshButton.classList.remove('is-spinning');
        }
    }

    async function openReview(runId) {
        activeRunId = runId;
        renderRunRows();
        reviewPanel.hidden = false;
        reviewTitle.textContent = `Bulk Billing Run #${runId}`;
        if (reviewStatusBadge) reviewStatusBadge.innerHTML = '';
        reviewMeta.textContent = 'Loading frozen snapshot…';
        reviewBody.innerHTML = '<p class="text-muted small mb-0">Loading frozen snapshot, fee breakdown, exclusions, and duplicate report…</p>';
        reviewPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        try {
            const d = await apiGet('run-detail', { run_id: runId });
            const s = d.summary || {};
            const actionable = ['SUBMITTED', 'RESUBMITTED'].includes(String(d.status || '').toUpperCase());
            reviewTitle.textContent = `Bulk Billing Run #${d.run_id}`;
            if (reviewStatusBadge) reviewStatusBadge.innerHTML = statusPill(d.status, 'v' + Number(d.revision_no));
            const reviewExpiryHtml = actionable
                ? renderExpiryBadge(d.status, d.expires_at)
                : `Expires ${esc(d.expires_at || '—')}`;
            reviewMeta.innerHTML = `Submitted by <strong>${esc(d.submitted_by_name_snapshot || ('User #' + (d.submitted_by || d.actor_id)))}</strong> · ${reviewExpiryHtml} · Snapshot SHA-256: <code class="small">${esc(String(d.manifest_hash || '').slice(0, 16))}…</code>`;

            const breakdownRows = (s.fee_breakdown || []).map((b) => `<tr><td>${esc(b.group_name)}</td><td class="fw-medium">${esc(b.breakdown_name)}</td><td>${statusPill(b.behavior)}</td><td class="text-end mgr-tabular">${Number(b.student_count)}</td><td class="text-end fw-semibold mgr-tabular">${fmt(b.amount)}</td></tr>`).join('') || '<tr><td colspan="5" class="text-muted text-center py-3">No fee breakdown lines.</td></tr>';
            const exclusionRows = (s.exclusion_report || []).map((x) => `<tr><td>${esc(x.full_name)}</td><td class="mgr-tabular text-muted">${esc(x.student_number)}</td><td class="text-danger small">${esc(x.reason)}</td></tr>`).join('') || '<tr><td colspan="3" class="text-muted text-center py-3">No excluded or held students.</td></tr>';
            const duplicateRows = (d.duplicate_report || []).map((x) => `<tr><td>${esc(x.full_name)}</td><td class="mgr-tabular text-muted">${esc(x.student_number)}</td><td class="small">${esc(x.fee_reference || 'Cohort record')}</td><td class="small text-muted">${esc(x.duplicate_reason)}</td></tr>`).join('') || '<tr><td colspan="4" class="text-muted text-center py-3">No duplicates detected.</td></tr>';
            const assignments = Array.isArray(d.assignments) ? d.assignments : [];

            const decisionBarHtml = actionable
                ? `<div class="mgr-decision-bar mb-4">
                        <button type="button" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1" id="btnApproveAndPostRun">
                            <i class="ti ti-circle-check" aria-hidden="true"></i>
                            <span>Approve &amp; Post Entire Run</span>
                        </button>
                        <div class="mgr-decision-bar__return">
                            <input type="text" id="managerReturnRemarks" class="form-control form-control-sm" maxlength="1000" placeholder="Specify required correction for Accounting Officer…" aria-label="Return remarks">
                            <button type="button" class="btn btn-outline-danger btn-sm d-inline-flex align-items-center gap-1" id="btnReturnEntireRun">
                                <i class="ti ti-arrow-back-up" aria-hidden="true"></i>
                                <span>Return Entire Run</span>
                            </button>
                        </div>
                   </div>`
                : `<div class="mgr-decision-bar mb-4">
                        <div class="small text-muted"><i class="ti ti-info-circle me-1" aria-hidden="true"></i>This run is currently <strong>${esc(d.status)}</strong> (read-only audit view). Maker-Checker decisions apply only to Submitted or Resubmitted runs.</div>
                   </div>`;

            reviewBody.innerHTML = `
                <div class="row g-3 mb-4">
                    <div class="col-6 col-lg-3"><div class="mgr-source-tile"><div class="mgr-sublabel mb-1">Total Assessed</div><div class="h5 fw-bold mb-0 mgr-tabular">${fmt(s.total_amount)}</div></div></div>
                    <div class="col-6 col-lg-3"><div class="mgr-source-tile"><div class="mgr-sublabel mb-1">Included / Total Students</div><div class="h5 fw-bold mb-0 mgr-tabular">${s.included_count ?? 0} / ${s.total_students ?? 0}</div></div></div>
                    <div class="col-6 col-lg-3"><div class="mgr-source-tile"><div class="mgr-sublabel mb-1">Held / Duplicates</div><div class="h5 fw-bold mb-0 mgr-tabular">${d.counts?.Held ?? 0} / ${(d.duplicate_report || []).length}</div></div></div>
                    <div class="col-6 col-lg-3"><div class="mgr-source-tile"><div class="mgr-sublabel mb-1">Returned / Attention</div><div class="h5 fw-bold mb-0 mgr-tabular">${d.counts?.Returned ?? 0} / ${d.counts?.NeedsAttention ?? 0}</div></div></div>
                </div>
                ${decisionBarHtml}

                <ul class="nav mgr-tabs-underline mb-3" id="bulkReviewTabs" role="tablist">
                    <li class="nav-item" role="presentation"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabBulkBreakdown" type="button" role="tab">Fee Breakdown (${(s.fee_breakdown || []).length})</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabBulkExclusions" type="button" role="tab">Exclusions &amp; Duplicates (${(s.exclusion_report || []).length + (d.duplicate_report || []).length})</button></li>
                    <li class="nav-item" role="presentation"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabBulkStudents" type="button" role="tab">Student Assessments (${assignments.length})</button></li>
                </ul>

                <div class="tab-content">
                    <div class="tab-pane fade show active" id="tabBulkBreakdown" role="tabpanel">
                        <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Group</th><th>Fee Name</th><th>Behavior</th><th class="text-end">Students</th><th class="text-end">Subtotal ₱</th></tr></thead><tbody>${breakdownRows}</tbody></table></div>
                    </div>
                    <div class="tab-pane fade" id="tabBulkExclusions" role="tabpanel">
                        <div class="row g-3">
                            <div class="col-12 col-lg-6">
                                <div class="mgr-subcard h-100">
                                    <div class="mgr-subcard__head">Exclusions &amp; Holds (${(s.exclusion_report || []).length})</div>
                                    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Student</th><th>ID</th><th>Reason</th></tr></thead><tbody>${exclusionRows}</tbody></table></div>
                                </div>
                            </div>
                            <div class="col-12 col-lg-6">
                                <div class="mgr-subcard h-100">
                                    <div class="mgr-subcard__head">Duplicate Report (${(d.duplicate_report || []).length})</div>
                                    <div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Student</th><th>ID</th><th>Fee Reference</th><th>Duplicate Reason</th></tr></thead><tbody>${duplicateRows}</tbody></table></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="tab-pane fade" id="tabBulkStudents" role="tabpanel">
                        <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
                            <div class="input-group input-group-sm" style="max-width:280px">
                                <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
                                <input type="search" id="bulkStudentSearch" class="form-control" placeholder="Search student name or ID…" aria-label="Search students in this run">
                            </div>
                            <select id="bulkStudentStatusFilter" class="form-select form-select-sm" style="max-width:190px" aria-label="Filter student assessment status">
                                <option value="">All Statuses</option>
                                <option value="Pending">Pending</option>
                                <option value="Held">Held</option>
                                <option value="Returned">Returned</option>
                                <option value="Posted">Posted</option>
                            </select>
                        </div>
                        <div class="table-responsive mgr-desktop-table"><table class="table table-sm align-middle mb-0"><thead><tr><th>Student Name &amp; ID</th><th>Program / Year</th><th>Status</th><th class="text-end">Assessed Amount ₱</th><th class="text-end">Action</th></tr></thead><tbody id="bulkStudentRowsBody"></tbody></table></div>
                        <div id="bulkStudentMobile" class="mgr-mobile-cards" aria-label="Student assessments mobile list"></div>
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
                const mbox = document.getElementById('bulkStudentMobile');
                if (!tbody) return;
                if (!list.length) {
                    tbody.innerHTML = '<tr><td colspan="5" class="text-center text-muted py-3">No student assessments match your filter.</td></tr>';
                    if (mbox) mbox.innerHTML = '<div class="p-3 text-center text-muted small">No student assessments match your filter.</div>';
                    return;
                }
                tbody.innerHTML = list.map((a) => `<tr>
                    <td><strong>${esc(a.student.full_name)}</strong><small class="d-block text-muted mgr-tabular">${esc(a.student.student_number)}</small></td>
                    <td>${esc((a.student.program_code || '—') + ' · Yr ' + (a.student.year_level || '—'))}</td>
                    <td>${statusPill(a.status)}${a.hold_reason ? `<small class="d-block text-muted mt-1">${esc(a.hold_reason)}</small>` : ''}${a.return_remarks ? `<small class="d-block text-danger mt-1">${esc(a.return_remarks)}</small>` : ''}</td>
                    <td class="text-end fw-semibold mgr-tabular">${a.preview ? fmt(a.preview.amount) : '—'}</td>
                    <td class="text-end">${actionable && a.status === 'Pending' ? `<button type="button" class="btn btn-outline-danger btn-sm" data-return-assessment="${Number(a.assignment_id)}" data-return-student="${esc(a.student.full_name)} (${esc(a.student.student_number)})">Return</button>` : '—'}</td>
                </tr>`).join('');

                if (mbox) {
                    mbox.innerHTML = list.map((a) => `<div class="mgr-mobile-card">
                        <div class="mgr-mobile-card__row">
                            <div><strong>${esc(a.student.full_name)}</strong><div class="mgr-mobile-card__meta mt-0">${esc(a.student.student_number)} · ${esc((a.student.program_code || '—') + ' Yr ' + (a.student.year_level || '—'))}</div></div>
                            ${statusPill(a.status)}
                        </div>
                        <div class="mgr-mobile-card__row mt-2">
                            <strong class="mgr-tabular">${a.preview ? fmt(a.preview.amount) : '—'}</strong>
                            ${actionable && a.status === 'Pending' ? `<button type="button" class="btn btn-outline-danger btn-sm" data-return-assessment="${Number(a.assignment_id)}" data-return-student="${esc(a.student.full_name)} (${esc(a.student.student_number)})">Return</button>` : ''}
                        </div>
                    </div>`).join('');
                }

                reviewBody.querySelectorAll('[data-return-assessment]').forEach((btn) => btn.addEventListener('click', () => {
                    const prefill = (document.getElementById('managerReturnRemarks')?.value || '').trim();
                    document.getElementById('returnAssessmentRunId').value = String(d.run_id);
                    document.getElementById('returnAssessmentId').value = String(btn.dataset.returnAssessment);
                    document.getElementById('returnAssessmentSubtitle').textContent = `Student: ${btn.dataset.returnStudent || 'Selected assessment'} — returning places the entire run on hold until Officer correction.`;
                    const txt = document.getElementById('returnAssessmentRemarksInput');
                    txt.value = prefill;
                    if (returnModalEl && window.bootstrap && window.bootstrap.Modal) {
                        window.bootstrap.Modal.getOrCreateInstance(returnModalEl).show();
                        setTimeout(() => txt.focus(), 180);
                    }
                }));
            };
            document.getElementById('bulkStudentSearch')?.addEventListener('input', renderStudents);
            document.getElementById('bulkStudentStatusFilter')?.addEventListener('change', renderStudents);
            renderStudents();

            document.getElementById('btnApproveAndPostRun')?.addEventListener('click', async () => {
                const ok = await confirmAction(
                    `Approve & Post Bulk Billing Run #${d.run_id}`,
                    `${s.included_count ?? 0} student(s) · ${fmt(s.total_amount)}. Confirming will lock the frozen snapshot and enqueue student assessments for ledger posting. This action is recorded in the institutional audit log.`
                );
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
                if (!remarks) {
                    notify('warning', 'Mandatory remarks are required to return a run.');
                    document.getElementById('managerReturnRemarks')?.focus();
                    return;
                }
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

    returnForm?.addEventListener('submit', async (ev) => {
        ev.preventDefault();
        const runId = Number(document.getElementById('returnAssessmentRunId').value);
        const assignmentId = Number(document.getElementById('returnAssessmentId').value);
        const remarks = (document.getElementById('returnAssessmentRemarksInput').value || '').trim();
        if (!remarks) { notify('warning', 'Mandatory remarks are required to return an assessment.'); return; }
        const btn = document.getElementById('btnConfirmReturnAssessment');
        btn.disabled = true;
        try {
            await apiPost({ action: 'return-assessment', run_id: runId, assignment_id: assignmentId, remarks });
            if (returnModalEl && window.bootstrap && window.bootstrap.Modal) {
                window.bootstrap.Modal.getOrCreateInstance(returnModalEl).hide();
            }
            notify('success', 'Individual assessment returned. Entire run is now on hold pending Officer correction.');
            await loadRuns();
            await openReview(runId);
        } catch (err) {
            notify('error', err.message);
        } finally {
            btn.disabled = false;
        }
    });

    document.getElementById('closeBulkReview').addEventListener('click', () => {
        activeRunId = null;
        reviewPanel.hidden = true;
        renderRunRows();
    });
    refreshButton.addEventListener('click', loadRuns);
    statusFilter.addEventListener('change', loadRuns);
    runSearch.addEventListener('input', renderRunRows);
    loadRuns();
})();
</script>
<?php paymentUserGuideDrawer('accounting_manager', 'bulk_billing_approvals'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
