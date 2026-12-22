/**
 * Phase 3B: Payment Concern Review Workspace Frontend Controller
 * Supports: Staff Availability Toggle, Receipt Zoom, Manual-Only OCR, Bank Match Search & Link,
 * Strict Student-Claimed vs Accounting-Verified Separation, Apply to Billing,
 * Dedicated OR-03 Financial Correction Modal (Accounting Manager approval), and Chronological Timeline.
 */
(function () {
    'use strict';

    const cfg = window.SMS2_CONCERN_WORKSPACE || {};
    const API_URL = cfg.apiUrl || '';
    const CSRF = cfg.csrfToken || '';
    const zoomLevels = {};

    function notify(type, title, message) {
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            window.smsPopup.notify({ type: type === 'danger' ? 'error' : type, title: title, message: message });
        }
    }

    function money(val) {
        if (val === null || val === undefined || val === '') return 'Not recorded';
        if (window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.formatDecimal === 'function') {
            return '₱' + window.SMS2MoneyFormat.formatDecimal(String(val));
        }
        return '₱' + String(val);
    }

    async function apiGet(params) {
        const qs = new URLSearchParams(params).toString();
        const res = await fetch(API_URL + '?' + qs, { credentials: 'same-origin' });
        const payload = await res.json();
        if (!res.ok || !payload.success) {
            throw new Error(payload.message || payload.error || 'Request failed.');
        }
        return payload.data;
    }

    async function apiPost(body) {
        const res = await fetch(API_URL, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
            body: JSON.stringify(Object.assign({ csrf_token: CSRF }, body))
        });
        const payload = await res.json();
        if (!res.ok || !payload.success) {
            throw new Error(payload.message || payload.error || 'Action failed.');
        }
        return payload.data;
    }

    // Receipt image zoom controls (Left Panel)
    window.pcwZoomReceipt = function (concernId, delta) {
        const img = document.getElementById('receipt_img_' + concernId);
        if (!img) return;
        let current = zoomLevels[concernId] || 1;
        current = delta === 0 ? 1 : Math.min(3, Math.max(0.5, current + delta));
        zoomLevels[concernId] = current;
        img.style.transform = 'scale(' + current + ')';
        img.style.transformOrigin = 'center top';
    };

    // Staff availability toggle (Available / Busy)
    window.pcwSetAvailability = async function (status) {
        try {
            const data = await apiPost({ action: 'set_availability', status: status });
            const badge = document.getElementById('pcwStaffAvailabilityBadge');
            if (badge) {
                badge.textContent = 'Status: ' + data.availability_status;
                badge.className = 'mgr-status-pill ' + (status === 'Available' ? 'is-success' : 'is-warning');
            }
            const extra = data.fifo_assigned_concern
                ? ' Automatically assigned Concern #' + data.fifo_assigned_concern.concern_id + ' from Unassigned Queue (FIFO).'
                : '';
            notify('success', 'Availability Updated', 'Your status is now ' + data.availability_status + '.' + extra);
            if (data.fifo_assigned_concern) {
                setTimeout(function () { window.location.reload(); }, 900);
            }
        } catch (err) {
            notify('error', 'Availability Error', err.message);
        }
    };

    // Load live workspace details (bank match candidates, timeline, SLA, OR-03 status)
    window.pcwLoadWorkspaceDetail = async function (concernId) {
        const panel = document.getElementById('pcw_detail_panel_' + concernId);
        if (!panel || !API_URL) return;
        try {
            const detail = await apiGet({ action: 'detail', concern_id: String(concernId) });
            const sla = detail.sla || {};
            const slaText = sla.is_paused
                ? 'Paused (' + (sla.pause_reason || 'Waiting') + ')'
                : (sla.is_overdue ? 'Overdue (Due: ' + (sla.sla_due_at || 'N/A') + ')' : 'Active · Due ' + (sla.sla_due_at || 'N/A'));
            const dupBadge = detail.is_duplicate_flagged
                ? '<span class="badge bg-warning text-dark ms-2">Possible Duplicate HelloMoney Ref</span>'
                : '';
            const escBadge = detail.is_escalated
                ? '<span class="badge bg-danger ms-2">Escalated</span>'
                : '';

            let timelineHtml = '<p class="small text-muted mb-0">No activity recorded yet.</p>';
            if (Array.isArray(detail.timeline) && detail.timeline.length > 0) {
                timelineHtml = '<ul class="list-unstyled small mb-0">' + detail.timeline.map(function (ev) {
                    return '<li class="border-bottom py-1"><span class="fw-bold text-primary">' + escapeHtml(ev.event_type) + '</span> '
                        + '<span class="text-muted">(' + escapeHtml(ev.created_at) + ')</span><br>'
                        + escapeHtml(ev.summary) + '</li>';
                }).join('') + '</ul>';
            }

            const linked = detail.accounting_verified && detail.accounting_verified.linked_bank_transaction;
            const linkedHtml = linked
                ? '<div class="small text-success fw-bold">Linked Internal Bank Row #' + linked.bank_row_id + ' · Ref: ' + escapeHtml(linked.reference_number) + ' · ' + money(linked.amount) + ' (' + escapeHtml(linked.transaction_date) + ')</div>'
                : '<div class="small text-muted">No bank transaction linked yet.</div>';

            const corr = detail.financial_outcome || {};
            const corrHtml = corr.correction_request_id
                ? '<div class="small mt-1"><strong>OR-03 Correction #' + corr.correction_request_id + ':</strong> '
                  + '<span class="badge bg-info text-dark">' + escapeHtml(corr.correction_status || 'PendingManagerReview') + '</span> '
                  + '(Requested: ' + money(corr.correction_requested_amount) + ')</div>'
                : '';

            panel.innerHTML =
                '<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">'
                + '<div><span class="mgr-status-pill is-info">' + escapeHtml(detail.workflow_status) + '</span>' + dupBadge + escBadge + '</div>'
                + '<div class="small text-muted"><strong>3-Day SLA:</strong> ' + escapeHtml(slaText) + '</div>'
                + '</div>'
                + '<div class="row g-2 mb-2">'
                + '<div class="col-md-6"><div class="mgr-drawer-section h-100 mb-0">'
                + '<div class="mgr-drawer-section__title">Student-Submitted Claims (Immutable)</div>'
                + '<div class="small"><strong>Category:</strong> ' + escapeHtml(detail.student_submitted.concern_category) + '</div>'
                + '<div class="small"><strong>HelloMoney Ref:</strong> <span class="mgr-tabular">' + escapeHtml(detail.student_submitted.hellomoney_reference) + '</span></div>'
                + '<div class="small"><strong>Optional Bank Ref:</strong> ' + escapeHtml(detail.student_submitted.claimed_aub_reference || 'None provided') + '</div>'
                + '<div class="small"><strong>Claimed Amount:</strong> <span class="mgr-tabular">' + money(detail.student_submitted.claimed_amount) + '</span> · ' + escapeHtml(detail.student_submitted.claimed_payment_date) + '</div>'
                + '</div></div>'
                + '<div class="col-md-6"><div class="mgr-drawer-section h-100 mb-0">'
                + '<div class="mgr-drawer-section__title text-primary">Authoritative Bank Match &amp; OR-03 Link</div>'
                + linkedHtml + corrHtml
                + '<div class="mt-2 d-flex flex-wrap gap-1">'
                + '<button type="button" class="btn btn-outline-primary btn-sm" onclick="pcwRunBankMatch(' + concernId + ')">Run Bank Match</button>'
                + '<button type="button" class="btn btn-outline-secondary btn-sm" onclick="pcwOpenOr03Modal(' + concernId + ')">Record Financial Correction (OR-03)</button>'
                + '</div></div></div></div>'
                + '<details class="mt-2"><summary class="small fw-bold text-muted">Chronological Activity Timeline (' + (detail.timeline ? detail.timeline.length : 0) + ')</summary>'
                + '<div class="mgr-drawer-section mt-1 mb-0" style="max-height: 180px; overflow-y: auto;">' + timelineHtml + '</div></details>';
        } catch (err) {
            panel.innerHTML = '<div class="small text-muted">Extended workflow record will initialize when submitted through the Phase 3B workflow.</div>';
        }
    };

    window.pcwRunBankMatch = async function (concernId) {
        try {
            const data = await apiPost({ action: 'evaluate_bank_match', concern_id: concernId });
            notify(
                data.outcome === 'UNIQUE_MATCH' ? 'success' : 'warning',
                'Bank Match Result: ' + data.outcome,
                data.message + ' (' + data.candidate_count + ' candidate(s) found).'
            );
            window.pcwLoadWorkspaceDetail(concernId);
        } catch (err) {
            notify('error', 'Bank Match Error', err.message);
        }
    };

    // Dedicated OR-03 Financial Correction Modal (Owner-Approved Option A)
    window.pcwOpenOr03Modal = function (concernId) {
        const input = document.getElementById('or03ConcernId');
        if (input) input.value = String(concernId);
        const modalEl = document.getElementById('pcwOr03CorrectionModal');
        if (modalEl && window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
    };

    window.pcwSubmitOr03Correction = async function (evt) {
        evt.preventDefault();
        const form = evt.target;
        const concernId = parseInt(form.concern_id.value, 10);
        try {
            const data = await apiPost({
                action: 'initiate_financial_correction',
                concern_id: concernId,
                billing_item_id: parseInt(form.billing_item_id.value, 10),
                requested_amount: form.requested_amount.value,
                evidence_reference: form.evidence_reference.value,
                evidence_file_ref: form.evidence_file_ref.value,
                reason: form.reason.value
            });
            notify(
                'success',
                'OR-03 Correction Submitted',
                'Correction #' + data.correction_request_id + ' is now pending independent Accounting Manager approval. Original records remain untouched.'
            );
            const modalEl = document.getElementById('pcwOr03CorrectionModal');
            if (modalEl && window.bootstrap && window.bootstrap.Modal) {
                window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            }
            form.reset();
            window.pcwLoadWorkspaceDetail(concernId);
        } catch (err) {
            notify('error', 'OR-03 Submission Blocked', err.message);
        }
    };

    function escapeHtml(str) {
        return String(str === null || str === undefined ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }
})();
