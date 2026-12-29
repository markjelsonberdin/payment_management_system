(function () {
    'use strict';

    const root = document.getElementById('managerStudentCreditApp');
    const listEl = document.getElementById('managerStudentCreditList');
    const modalEl = document.getElementById('modalStudentCredits');
    if (!root || !listEl) {
        return;
    }

    const apiUrl = root.dataset.creditApi || '';
    const csrf = root.dataset.csrf || '';
    const moneyFmt = window.SMS2MoneyFormat || null;
    const popup = window.smsPopup || null;
    let activeTab = 'pending';

    function esc(value) {
        return String(value ?? '').replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function fmtPeso(value) {
        if (moneyFmt && typeof moneyFmt.formatDecimal === 'function') {
            return '₱' + moneyFmt.formatDecimal(String(value ?? '0.00'));
        }
        return '₱' + String(value ?? '0.00');
    }

    function notify(type, title, message) {
        if (popup && typeof popup.notify === 'function') {
            popup.notify({ type: type, title: title, message: message });
        }
    }

    async function confirmAction(title, message, confirmLabel, tone) {
        if (popup && typeof popup.confirm === 'function') {
            return await popup.confirm({
                title: title,
                message: message,
                actionLabel: confirmLabel || 'Confirm',
                tone: tone || 'primary',
            });
        }
        return false;
    }

    function statusBadge(status) {
        const map = {
            PendingManagerReview: '<span class="mgr-status-pill is-warning">Pending Review</span>',
            Approved: '<span class="mgr-status-pill is-info">Approved · Awaiting Payout</span>',
            Executed: '<span class="mgr-status-pill is-success">Executed / Posted</span>',
            Rejected: '<span class="mgr-status-pill is-danger">Rejected</span>',
        };
        return map[status] || '<span class="mgr-status-pill">' + esc(status) + '</span>';
    }

    function typeBadge(type) {
        if (type === 'CREDIT_APPLICATION') {
            return '<span class="mgr-code-pill">Credit Application</span>';
        }
        return '<span class="mgr-status-pill is-warning">Cash Refund</span>';
    }

    function renderPending(rows, schemaReady) {
        if (!schemaReady) {
            listEl.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-database-off" aria-hidden="true"></i></span><h3>Schema Setup Pending</h3><p>Import <code>stage_c_student_credit_requests_additive.sql</code> into Payment DB to activate Student Credit request approvals.</p></div>';
            return;
        }
        if (!rows.length) {
            listEl.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span><h3>All caught up</h3><p>No pending Student Credit applications or cash refund requests awaiting Manager decision.</p></div>';
            return;
        }
        listEl.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Request &amp; Type</th><th>Student</th><th>Target / Reference</th><th class="text-end">Amount</th><th>Reason &amp; Maker</th><th style="min-width:250px;">Manager Decision</th></tr></thead><tbody>'
            + rows.map(function (r) {
                const isApp = r.request_type === 'CREDIT_APPLICATION';
                const targetDesc = isApp
                    ? '<strong>' + esc(r.target_fee_name || 'Fee Item') + '</strong><div class="small text-muted">' + esc((r.academic_year || '') + ' ' + (r.semester || '')) + ' · Ref: ' + esc(r.reference_number) + '</div>'
                    : '<strong>Counter Cash Refund</strong><div class="small text-muted">Ref: ' + esc(r.reference_number) + '</div>';
                const approveLabel = isApp ? 'Approve &amp; Post' : 'Approve Refund';
                return '<tr>'
                    + '<td><div class="fw-semibold">#' + esc(r.request_id) + '</div><div class="mt-1">' + typeBadge(r.request_type) + '</div></td>'
                    + '<td><div class="fw-semibold">' + esc(r.full_name) + '</div><div class="small text-muted mgr-tabular">' + esc(r.student_number) + '</div></td>'
                    + '<td>' + targetDesc + '</td>'
                    + '<td class="text-end fw-bold mgr-tabular">' + esc(fmtPeso(r.amount)) + '</td>'
                    + '<td><div class="small">' + esc(r.reason) + '</div><div class="small text-muted mt-1">By: ' + esc(r.requested_by_name || ('Staff #' + r.requested_by)) + '</div></td>'
                    + '<td>'
                    + '<input type="text" class="form-control form-control-sm mb-2 js-credit-remarks" data-id="' + esc(r.request_id) + '" maxlength="500" placeholder="Mandatory decision remarks…">'
                    + '<div class="d-flex gap-2">'
                    + '<button type="button" class="btn btn-primary btn-sm flex-fill js-credit-decide" data-id="' + esc(r.request_id) + '" data-decision="Approve" data-type="' + esc(r.request_type) + '" data-amount="' + esc(r.amount) + '" data-student="' + esc(r.full_name) + '"><i class="ti ti-check" aria-hidden="true"></i><span>' + approveLabel + '</span></button>'
                    + '<button type="button" class="btn btn-outline-danger btn-sm js-credit-decide" data-id="' + esc(r.request_id) + '" data-decision="Reject" data-type="' + esc(r.request_type) + '" data-amount="' + esc(r.amount) + '" data-student="' + esc(r.full_name) + '"><i class="ti ti-x" aria-hidden="true"></i><span>Reject</span></button>'
                    + '</div></td></tr>';
            }).join('')
            + '</tbody></table></div>';
    }

    function renderRecent(rows) {
        if (!rows.length) {
            listEl.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-history" aria-hidden="true"></i></span><h3>No recent decisions</h3><p>Manager-decided Student Credit applications and refund requests will appear here.</p></div>';
            return;
        }
        listEl.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Request</th><th>Student</th><th class="text-end">Amount</th><th>Status</th><th>Decision Remarks</th><th>Reviewed</th></tr></thead><tbody>'
            + rows.map(function (r) {
                const execMeta = r.execution_reference ? '<div class="small text-muted">Ref/Slip: ' + esc(r.execution_reference) + '</div>' : '';
                return '<tr>'
                    + '<td><div class="fw-semibold">#' + esc(r.request_id) + '</div><div class="mt-1">' + typeBadge(r.request_type) + '</div></td>'
                    + '<td><div class="fw-semibold">' + esc(r.full_name) + '</div><div class="small text-muted mgr-tabular">' + esc(r.student_number) + '</div></td>'
                    + '<td class="text-end fw-bold mgr-tabular">' + esc(fmtPeso(r.amount)) + '</td>'
                    + '<td>' + statusBadge(r.status) + execMeta + '</td>'
                    + '<td class="small">' + esc(r.decision_remarks || '—') + '<div class="text-muted">By: ' + esc(r.reviewed_by_name || '—') + '</div></td>'
                    + '<td class="small text-muted">' + esc(r.reviewed_at || '—') + '</td>'
                    + '</tr>';
            }).join('')
            + '</tbody></table></div>';
    }

    async function loadQueue() {
        listEl.innerHTML = '<p class="small text-muted mb-0">Loading student credit requests…</p>';
        const url = activeTab === 'recent'
            ? apiUrl + '?action=recent_decisions'
            : apiUrl + '?action=list&status=PendingManagerReview';
        try {
            const res = await fetch(url, { credentials: 'same-origin' });
            const json = await res.json();
            if (!res.ok || !json.ok) {
                throw new Error(json.error || 'Unable to load Student Credit requests.');
            }
            if (activeTab === 'pending') {
                const badge = document.getElementById('mgrBadgeCreditRequests');
                if (badge && typeof json.pending_count === 'number') {
                    badge.textContent = json.pending_count + ' Pending';
                }
                renderPending(json.requests || [], json.schema_ready !== false);
            } else {
                renderRecent(json.requests || []);
            }
        } catch (err) {
            listEl.innerHTML = '<p class="small text-danger mb-0">' + esc(err.message || 'Unable to load requests.') + '</p>';
        }
    }

    root.addEventListener('click', async function (event) {
        const tabBtn = event.target.closest('[data-credit-tab]');
        if (tabBtn) {
            activeTab = tabBtn.dataset.creditTab || 'pending';
            root.querySelectorAll('[data-credit-tab]').forEach(function (btn) {
                const isAct = btn === tabBtn;
                btn.classList.toggle('is-active', isAct);
                btn.setAttribute('aria-selected', isAct ? 'true' : 'false');
            });
            loadQueue();
            return;
        }

        const btn = event.target.closest('.js-credit-decide');
        if (!btn) {
            return;
        }
        const id = Number(btn.dataset.id || 0);
        const decision = btn.dataset.decision || '';
        const reqType = btn.dataset.type || '';
        const amount = btn.dataset.amount || '0.00';
        const student = btn.dataset.student || 'Student';
        const remarksEl = root.querySelector('.js-credit-remarks[data-id="' + id + '"]');
        const remarks = remarksEl ? remarksEl.value.trim() : '';

        if (!remarks) {
            notify('warning', 'Remarks Required', 'Please enter documented Manager decision remarks before submitting.');
            if (remarksEl) remarksEl.focus();
            return;
        }

        const actionText = decision === 'Approve'
            ? (reqType === 'CREDIT_APPLICATION'
                ? 'Approve and immediately post ' + fmtPeso(amount) + ' Student Credit toward ' + student + '\'s unpaid fee?'
                : 'Approve ' + fmtPeso(amount) + ' cash refund for ' + student + '? The Cashier will execute counter disbursement after approval.')
            : 'Reject Student Credit request #' + id + ' (' + fmtPeso(amount) + ') and release the credit reservation?';

        const ok = await confirmAction(
            decision === 'Approve' ? 'Confirm Student Credit Approval' : 'Confirm Student Credit Rejection',
            actionText,
            decision === 'Approve' ? 'Confirm Approval' : 'Confirm Rejection',
            decision === 'Approve' ? 'primary' : 'danger'
        );
        if (!ok) {
            return;
        }

        btn.disabled = true;
        try {
            const res = await fetch(apiUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({ action: 'decide', request_id: id, decision: decision, remarks: remarks }),
            });
            const json = await res.json();
            if (!res.ok || !json.ok) {
                throw new Error(json.error || 'Decision failed.');
            }
            notify('success', 'Decision Recorded', 'Student Credit request #' + id + ' updated to ' + (json.request?.status || decision) + '.');
            loadQueue();
        } catch (err) {
            notify('error', 'Decision Failed', err.message || 'Unable to save decision.');
            btn.disabled = false;
        }
    });

    if (modalEl) {
        modalEl.addEventListener('show.bs.modal', loadQueue);
    }
})();
