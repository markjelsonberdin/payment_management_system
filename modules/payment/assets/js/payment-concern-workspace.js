/**
 * Phase 3B: Payment Concern Review Workspace Frontend Controller (v4)
 * Supports:
 * - Live Staff Availability Hydration & Self-Toggle (Available / Busy)
 * - Queue Quick Filter Pills (All Queue, Assigned to Me, Unassigned Queue, SLA At-Risk) + Live Search
 * - Receipt Zoom Controls & Manual-Only OCR Separation (OCR NEVER pre-fills verified fields)
 * - Full Phase 3B Actions: detail, evaluate_bank_match, bank_search, link_bank_transaction,
 *   confirm_bank_checked_no_match, record_verified_details, billing_preview, apply_to_billing,
 *   initiate_financial_correction (with lazy-loaded billing-item picker & auto-attached receipt ref),
 *   request_information, mark_waiting_bank, reassign, escalate, resolve, reject, reopen.
 */
(function () {
    'use strict';

    const cfg = window.SMS2_CONCERN_WORKSPACE || {};
    const API_URL = cfg.apiUrl || '';
    const CSRF = cfg.csrfToken || '';
    const ACTOR_ID = Number(cfg.actorId || 0);
    const CAPS = cfg.capabilities || {};
    const zoomLevels = {};
    const detailCache = {};
    let staffRoster = [];
    let activeQueueFilter = 'all';
    let currentOwnStatus = 'Offline';

    function notify(type, title, message) {
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            window.smsPopup.notify({ type: type === 'danger' ? 'error' : type, title: title, message: message });
        }
    }

    async function askConfirm(options) {
        if (window.smsPopup && typeof window.smsPopup.confirm === 'function') {
            const rawTone = String(options.tone || 'primary').toLowerCase();
            const tone = (rawTone === 'danger' || rawTone === 'success' || rawTone === 'primary') ? rawTone : 'primary';
            const res = await window.smsPopup.confirm({
                title: options.title,
                message: options.message,
                actionLabel: options.actionLabel,
                tone: tone
            });
            return Boolean(res);
        }
        return false;
    }

    function money(val) {
        if (val === null || val === undefined || val === '') return 'Not recorded';
        if (window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.formatDecimal === 'function') {
            return '₱ ' + window.SMS2MoneyFormat.formatDecimal(String(val));
        }
        return '₱ ' + String(val);
    }

    function escapeHtml(str) {
        return String(str === null || str === undefined ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    async function withBusyButton(btn, fn) {
        if (!btn) return fn();
        const prevHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="ti ti-loader me-1" aria-hidden="true"></i>Working…';
        try {
            return await fn();
        } finally {
            btn.disabled = false;
            btn.innerHTML = prevHtml;
        }
    }

    async function apiGet(params) {
        const qs = new URLSearchParams(params).toString();
        const res = await fetch(API_URL + '?' + qs, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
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
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-Token': CSRF
            },
            body: JSON.stringify(Object.assign({ csrf_token: CSRF }, body))
        });
        const payload = await res.json();
        if (!res.ok || !payload.success) {
            throw new Error(payload.message || payload.error || 'Action failed.');
        }
        return payload.data;
    }

    function updateAvailabilityBadge(statusText) {
        const normalized = String(statusText || 'Offline');
        currentOwnStatus = normalized;
        const badge = document.getElementById('pcwStaffAvailabilityBadge');
        if (badge) {
            const tone = normalized === 'Available'
                ? 'is-success'
                : (normalized === 'Busy' ? 'is-warning' : 'is-neutral');
            badge.textContent = 'Status: ' + normalized;
            badge.className = 'mgr-status-pill ' + tone;
        }
        const btnAvailable = document.getElementById('pcwBtnAvailable');
        const btnBusy = document.getElementById('pcwBtnBusy');
        if (btnAvailable) {
            const isAvail = normalized === 'Available';
            btnAvailable.classList.toggle('is-active-status', isAvail);
            btnAvailable.setAttribute('aria-pressed', isAvail ? 'true' : 'false');
        }
        if (btnBusy) {
            const isBusy = normalized === 'Busy';
            btnBusy.classList.toggle('is-active-status', isBusy);
            btnBusy.setAttribute('aria-pressed', isBusy ? 'true' : 'false');
        }
    }

    // Hydrate #pcwStaffAvailabilityBadge and staff roster on page load
    async function hydrateStaffAvailability() {
        if (!API_URL || cfg.isManagerReadOnly) return;
        try {
            const list = await apiGet({ action: 'availability' });
            staffRoster = Array.isArray(list) ? list : [];
            const mine = staffRoster.find(function (row) {
                return Number(row.staff_user_id) === ACTOR_ID;
            });
            updateAvailabilityBadge(mine ? mine.availability_status : 'Offline');
        } catch (_) {
            updateAvailabilityBadge('Offline');
        }
    }

    // Minimal Feature #3: Queue Quick Filter Pills + Live Search
    function applyQueueFilters() {
        const searchEl = document.getElementById('offConcernSearch');
        const q = (searchEl ? searchEl.value : '').trim().toLowerCase();
        const rows = document.querySelectorAll('.js-off-concern-row');
        let visibleDesktop = 0;

        rows.forEach(function (node) {
            const assignedId = Number(node.dataset.assignedId || 0);
            const wfStatus = String(node.dataset.workflowStatus || '');
            const slaRisk = node.dataset.slaRisk === '1';
            const hay = String(node.dataset.search || node.textContent || '').toLowerCase();

            let matchPill = true;
            if (activeQueueFilter === 'mine') {
                matchPill = ACTOR_ID > 0 && assignedId === ACTOR_ID;
            } else if (activeQueueFilter === 'unassigned') {
                matchPill = assignedId === 0 && wfStatus !== 'Resolved' && wfStatus !== 'Rejected';
            } else if (activeQueueFilter === 'sla_risk') {
                matchPill = slaRisk;
            }

            const matchSearch = !q || hay.includes(q);
            const show = matchPill && matchSearch;
            node.classList.toggle('d-none', !show);
            if (show && node.tagName === 'TR') {
                visibleDesktop++;
            }
        });

        const countPill = document.getElementById('offConcernCountPill');
        if (countPill) {
            countPill.textContent = visibleDesktop + (visibleDesktop === 1 ? ' record' : ' records');
        }
    }

    function initQueueQuickFilters() {
        const bar = document.getElementById('pcwQuickFilterBar');
        if (bar) {
            bar.querySelectorAll('.pcw-quick-filter-pill').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    activeQueueFilter = btn.dataset.pcwFilter || 'all';
                    bar.querySelectorAll('.pcw-quick-filter-pill').forEach(function (other) {
                        const isActive = other === btn;
                        other.classList.toggle('btn-primary', isActive);
                        other.classList.toggle('btn-outline-secondary', !isActive);
                        other.setAttribute('aria-pressed', isActive ? 'true' : 'false');
                    });
                    applyQueueFilters();
                });
            });
        }
        const searchEl = document.getElementById('offConcernSearch');
        if (searchEl) {
            searchEl.addEventListener('input', applyQueueFilters);
        }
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

    // Staff availability toggle (Available / Busy; clicking active status unselects back to Offline)
    window.pcwSetAvailability = async function (status) {
        const targetStatus = (status === currentOwnStatus && (status === 'Available' || status === 'Busy'))
            ? 'Offline'
            : status;
        try {
            const data = await apiPost({ action: 'set_availability', status: targetStatus });
            updateAvailabilityBadge(data.availability_status);
            const extra = data.fifo_assigned_concern
                ? ' Automatically assigned Concern #' + data.fifo_assigned_concern.concern_id + ' from Unassigned Queue (FIFO).'
                : '';
            const msg = data.availability_status === 'Offline'
                ? 'Your duty status is now unselected (Offline). Existing assignments remain yours; new concerns will not auto-assign to you.'
                : 'Your status is now ' + data.availability_status + '.' + extra;
            notify('success', 'Availability Updated', msg);
            if (data.fifo_assigned_concern) {
                setTimeout(function () { window.location.reload(); }, 900);
            } else {
                hydrateStaffAvailability();
            }
        } catch (err) {
            notify('error', 'Availability Error', err.message);
        }
    };

    // Lazy-load student's eligible billings for Apply-to-Billing select
    async function loadBillingPreviewForModal(concernId) {
        const selectEl = document.getElementById('pcw_billing_select_' + concernId);
        if (!selectEl || !API_URL || (!CAPS.canVerify && !CAPS.canFinancialCorrection)) return;
        selectEl.innerHTML = '<option value="">Loading eligible student billings…</option>';
        try {
            const preview = await apiGet({ action: 'billing_preview', concern_id: String(concernId) });
            const billings = Array.isArray(preview.billings) ? preview.billings : [];
            if (billings.length === 0) {
                selectEl.innerHTML = '<option value="">No billing records found for this student</option>';
                return;
            }
            selectEl.innerHTML = '<option value="">Select the student\'s billing record</option>'
                + billings.map(function (b) {
                    const label = '#' + b.billing_id + ' · ' + b.academic_year + ' ' + b.semester
                        + ' · Balance ' + money(b.remaining_balance) + ' (' + b.billing_status + ')';
                    return '<option value="' + Number(b.billing_id) + '">' + escapeHtml(label) + '</option>';
                }).join('');
        } catch (err) {
            selectEl.innerHTML = '<option value="">Unable to load student billings</option>';
        }
    }

    function renderWorkflowActionsPanel(concernId, detail) {
        const panel = document.getElementById('pcw_actions_panel_' + concernId);
        if (!panel) return;
        const wfStatus = String(detail.workflow_status || 'Submitted');
        const isClosed = wfStatus === 'Resolved' || wfStatus === 'Rejected';
        const parts = [];

        // 1. AUB Bank Search, Manual Link & Confirm Checked (No Match)
        if (!isClosed && CAPS.canBankLink) {
            parts.push(
                '<div class="mgr-drawer-section mb-3">'
                + '<h6 class="mgr-drawer-section__title"><i class="ti ti-building-bank me-1" aria-hidden="true"></i>AUB Bank Transaction Search &amp; Link</h6>'
                + '<div class="row g-2 align-items-end mb-2">'
                + '<div class="col-md-5"><label class="form-label small text-muted mb-1" for="pcw_bank_q_' + concernId + '">Reference / Description</label>'
                + '<input type="text" id="pcw_bank_q_' + concernId + '" class="form-control form-control-sm" placeholder="Ref no. or student name/ID"></div>'
                + '<div class="col-md-4"><label class="form-label small text-muted mb-1" for="pcw_bank_amt_' + concernId + '">Exact Amount (₱)</label>'
                + '<input type="text" id="pcw_bank_amt_' + concernId + '" class="form-control form-control-sm" placeholder="0.00"></div>'
                + '<div class="col-md-3"><button type="button" class="btn btn-outline-primary btn-sm w-100" onclick="pcwSearchBank(' + concernId + ', this)"><i class="ti ti-search me-1" aria-hidden="true"></i>Search AUB</button></div>'
                + '</div>'
                + '<div id="pcw_bank_results_' + concernId + '" class="small text-muted mb-2">Search unmatched AUB statement rows to link manually.</div>'
                + '<details class="mt-2"><summary class="small fw-semibold text-muted">Confirm Checked AUB Statement Had No Match</summary>'
                + '<div class="row g-2 mt-1">'
                + '<div class="col-md-4"><input type="number" min="1" id="pcw_nomatch_stmt_' + concernId + '" class="form-control form-control-sm" placeholder="Statement ID"></div>'
                + '<div class="col-md-8"><input type="text" id="pcw_nomatch_notes_' + concernId + '" class="form-control form-control-sm" maxlength="1000" placeholder="Statement check findings (required)"></div>'
                + '<div class="col-12 d-flex justify-content-end"><button type="button" class="btn btn-outline-warning btn-sm" onclick="pcwConfirmBankNoMatch(' + concernId + ', this)"><i class="ti ti-alert-circle me-1" aria-hidden="true"></i>Confirm No Match (Needs Manual Verification)</button></div>'
                + '</div></details>'
                + '</div>'
            );
        }

        // 2. Investigation Holds, Reassignment & Escalation
        if (!isClosed && (CAPS.canRequestInfo || CAPS.canReview || CAPS.canReassign || CAPS.canEscalate)) {
            const staffOptions = staffRoster
                .filter(function (s) { return String(s.role_key || '') === 'accounting_officer'; })
                .map(function (s) {
                    const label = s.staff_name + ' (' + s.availability_status + ' · Load ' + Number(s.active_workload || 0) + ')';
                    return '<option value="' + Number(s.staff_user_id) + '">' + escapeHtml(label) + '</option>';
                }).join('');

            let controlsHtml = '<div class="mgr-drawer-section mb-3">'
                + '<h6 class="mgr-drawer-section__title"><i class="ti ti-adjustments me-1" aria-hidden="true"></i>Workflow Controls (SLA, Reassign &amp; Escalate)</h6>'
                + '<div class="row g-2">';

            if (CAPS.canRequestInfo) {
                controlsHtml += '<div class="col-md-6">'
                    + '<label class="form-label small fw-bold text-muted mb-1" for="pcw_reqinfo_msg_' + concernId + '">Request Student Information (Pauses SLA)</label>'
                    + '<div class="input-group input-group-sm">'
                    + '<input type="text" id="pcw_reqinfo_msg_' + concernId + '" class="form-control" maxlength="1000" placeholder="Message to student (required)">'
                    + '<button type="button" class="btn btn-outline-info" onclick="pcwRequestInformation(' + concernId + ', this)"><i class="ti ti-mail-forward" aria-hidden="true"></i><span>Request Info</span></button>'
                    + '</div></div>';
            }

            if (CAPS.canReview) {
                controlsHtml += '<div class="col-md-6">'
                    + '<label class="form-label small fw-bold text-muted mb-1" for="pcw_waitbank_notes_' + concernId + '">Mark Waiting for Bank Verification (Pauses SLA)</label>'
                    + '<div class="input-group input-group-sm">'
                    + '<input type="text" id="pcw_waitbank_notes_' + concernId + '" class="form-control" maxlength="1000" placeholder="Reason pending AUB CSV (required)">'
                    + '<button type="button" class="btn btn-outline-secondary" onclick="pcwMarkWaitingBank(' + concernId + ', this)"><i class="ti ti-clock-pause" aria-hidden="true"></i><span>Wait Bank</span></button>'
                    + '</div></div>';
            }

            if (CAPS.canReassign) {
                controlsHtml += '<div class="col-md-6">'
                    + '<label class="form-label small fw-bold text-muted mb-1" for="pcw_reassign_staff_' + concernId + '">Reassign Concern</label>'
                    + '<select id="pcw_reassign_staff_' + concernId + '" class="form-select form-select-sm mb-1">'
                    + '<option value="">Select Accounting Officer…</option>' + staffOptions + '</select>'
                    + '<div class="input-group input-group-sm">'
                    + '<input type="text" id="pcw_reassign_reason_' + concernId + '" class="form-control" maxlength="500" placeholder="Reassignment reason (required)">'
                    + '<button type="button" class="btn btn-outline-secondary" onclick="pcwReassignConcern(' + concernId + ', this)"><i class="ti ti-user-share" aria-hidden="true"></i><span>Reassign</span></button>'
                    + '</div></div>';
            }

            if (CAPS.canEscalate) {
                controlsHtml += '<div class="col-md-6">'
                    + '<label class="form-label small fw-bold text-muted mb-1" for="pcw_escalate_reason_' + concernId + '">Escalate Concern</label>'
                    + '<div class="input-group input-group-sm">'
                    + '<input type="text" id="pcw_escalate_reason_' + concernId + '" class="form-control" maxlength="1000" placeholder="Escalation reason (required)">'
                    + '<button type="button" class="btn btn-outline-danger" onclick="pcwEscalateConcern(' + concernId + ', this)"><i class="ti ti-urgent" aria-hidden="true"></i><span>Escalate</span></button>'
                    + '</div></div>';
            }

            controlsHtml += '</div></div>';
            parts.push(controlsHtml);
        }

        // 3. Resolution, Rejection & Controlled Reopen
        if (!isClosed && (CAPS.canResolve || CAPS.canReject)) {
            let finalHtml = '<div class="mgr-drawer-section mb-0">'
                + '<h6 class="mgr-drawer-section__title"><i class="ti ti-gavel me-1" aria-hidden="true"></i>Final Concern Disposition</h6>'
                + '<div class="row g-2">';
            if (CAPS.canResolve) {
                finalHtml += '<div class="col-md-6">'
                    + '<label class="form-label small fw-bold text-muted mb-1" for="pcw_resolve_summary_' + concernId + '">Resolution Summary <span class="text-danger">*</span></label>'
                    + '<textarea id="pcw_resolve_summary_' + concernId + '" class="form-control form-control-sm mb-2" rows="2" maxlength="1000" placeholder="Summarize completed verification &amp; outcome"></textarea>'
                    + '<button type="button" class="btn btn-success btn-sm fw-semibold w-100" onclick="pcwResolveConcern(' + concernId + ', this)"><i class="ti ti-circle-check me-1" aria-hidden="true"></i>Resolve Concern</button>'
                    + '</div>';
            }
            if (CAPS.canReject) {
                finalHtml += '<div class="col-md-6">'
                    + '<label class="form-label small fw-bold text-muted mb-1" for="pcw_reject_reason_' + concernId + '">Rejection Reason <span class="text-danger">*</span></label>'
                    + '<textarea id="pcw_reject_reason_' + concernId + '" class="form-control form-control-sm mb-2" rows="2" maxlength="1000" placeholder="Explain why this concern is rejected"></textarea>'
                    + '<button type="button" class="btn btn-outline-danger btn-sm fw-semibold w-100" onclick="pcwRejectConcern(' + concernId + ', this)"><i class="ti ti-circle-x me-1" aria-hidden="true"></i>Reject Concern</button>'
                    + '</div>';
            }
            finalHtml += '</div></div>';
            parts.push(finalHtml);
        } else if (isClosed && CAPS.canResolve) {
            parts.push(
                '<div class="mgr-drawer-section mb-0">'
                + '<h6 class="mgr-drawer-section__title"><i class="ti ti-refresh me-1" aria-hidden="true"></i>Controlled Reopen (Preserves Prior Resolution)</h6>'
                + '<div class="input-group input-group-sm">'
                + '<input type="text" id="pcw_reopen_reason_' + concernId + '" class="form-control" maxlength="1000" placeholder="Mandatory reason for reopening this closed concern">'
                + '<button type="button" class="btn btn-outline-primary" onclick="pcwReopenConcern(' + concernId + ', this)"><i class="ti ti-refresh" aria-hidden="true"></i><span>Reopen Concern</span></button>'
                + '</div></div>'
            );
        }

        panel.innerHTML = parts.join('');
    }

    // Load live workspace details (bank match candidates, timeline, SLA, OR-03 status, lazy billing preview)
    window.pcwLoadWorkspaceDetail = async function (concernId) {
        const panel = document.getElementById('pcw_detail_panel_' + concernId);
        if (!panel || !API_URL) return;
        panel.innerHTML = '<div class="small text-muted py-2">Loading Phase 3B concern workspace…</div>';

        // Lazy-load eligible student billings in parallel when Apply-to-Billing select exists
        loadBillingPreviewForModal(concernId);

        try {
            const detail = await apiGet({ action: 'detail', concern_id: String(concernId) });
            detailCache[concernId] = detail;

            const sla = detail.sla || {};
            const slaText = sla.is_paused
                ? 'Paused (' + (sla.pause_reason || 'Waiting') + ')'
                : (sla.is_overdue ? 'Overdue (Due: ' + (sla.sla_due_at || 'N/A') + ')' : 'Active · Due ' + (sla.sla_due_at || 'N/A'));
            const dupBadge = detail.is_duplicate_flagged
                ? '<span class="mgr-status-pill is-warning ms-2">Possible Duplicate HelloMoney Ref</span>'
                : '';
            const escBadge = detail.is_escalated
                ? '<span class="mgr-status-pill is-danger ms-2">Escalated</span>'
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
                  + '<span class="mgr-status-pill is-info">' + escapeHtml(corr.correction_status || 'PendingManagerReview') + '</span> '
                  + '(Requested: ' + money(corr.correction_requested_amount) + ')</div>'
                : '';

            const quickBtns = [];
            if (CAPS.canBankLink) {
                quickBtns.push('<button type="button" class="btn btn-outline-primary btn-sm" onclick="pcwRunBankMatch(' + concernId + ', this)"><i class="ti ti-arrows-join-2 me-1" aria-hidden="true"></i>Run Bank Match</button>');
            }
            if (CAPS.canFinancialCorrection) {
                quickBtns.push('<button type="button" class="btn btn-outline-secondary btn-sm" onclick="pcwOpenOr03Modal(' + concernId + ')"><i class="ti ti-scale me-1" aria-hidden="true"></i>Record Financial Correction (OR-03)</button>');
            }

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
                + (quickBtns.length ? '<div class="mt-2 d-flex flex-wrap gap-1">' + quickBtns.join('') + '</div>' : '')
                + '</div></div></div>'
                + '<details class="mt-2"><summary class="small fw-bold text-muted">Chronological Activity Timeline (' + (detail.timeline ? detail.timeline.length : 0) + ')</summary>'
                + '<div class="mgr-drawer-section mt-1 mb-0" style="max-height: 180px; overflow-y: auto;">' + timelineHtml + '</div></details>';

            renderWorkflowActionsPanel(concernId, detail);
        } catch (err) {
            panel.innerHTML = '<div class="small text-muted">Extended Phase 3B workflow record is not initialized for this legacy concern.</div>';
        }
    };

    window.pcwRunBankMatch = async function (concernId, btn) {
        await withBusyButton(btn, async function () {
            try {
                const data = await apiPost({ action: 'evaluate_bank_match', concern_id: concernId });
                notify(
                    data.outcome === 'UNIQUE_MATCH' ? 'success' : 'warning',
                    'Bank Match Result: ' + data.outcome,
                    data.message + ' (' + data.candidate_count + ' candidate(s) found).'
                );
                await window.pcwLoadWorkspaceDetail(concernId);
            } catch (err) {
                notify('error', 'Bank Match Error', err.message);
            }
        });
    };

    window.pcwSearchBank = async function (concernId, btn) {
        const q = (document.getElementById('pcw_bank_q_' + concernId)?.value || '').trim();
        const amt = (document.getElementById('pcw_bank_amt_' + concernId)?.value || '').trim();
        const container = document.getElementById('pcw_bank_results_' + concernId);
        await withBusyButton(btn, async function () {
            try {
                const rows = await apiGet({ action: 'bank_search', query: q, amount: amt });
                if (!container) return;
                if (!Array.isArray(rows) || rows.length === 0) {
                    container.innerHTML = '<span class="text-muted">No unmatched AUB transactions found matching your search.</span>';
                    return;
                }
                container.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Row #</th><th>Date</th><th>Reference</th><th>Amount</th><th class="text-end">Action</th></tr></thead><tbody>'
                    + rows.slice(0, 15).map(function (r) {
                        return '<tr>'
                            + '<td class="mgr-tabular">#' + Number(r.bank_row_id) + '</td>'
                            + '<td class="mgr-tabular">' + escapeHtml(r.transaction_date) + '</td>'
                            + '<td class="mgr-tabular">' + escapeHtml(r.reference_number) + '</td>'
                            + '<td class="mgr-tabular fw-semibold">' + money(r.amount) + '</td>'
                            + '<td class="text-end"><button type="button" class="btn btn-outline-success btn-sm" onclick="pcwLinkBankTransaction(' + concernId + ', ' + Number(r.bank_row_id) + ', this)"><i class="ti ti-link" aria-hidden="true"></i><span>Link Row</span></button></td>'
                            + '</tr>';
                    }).join('') + '</tbody></table></div>';
            } catch (err) {
                notify('error', 'AUB Search Error', err.message);
            }
        });
    };

    window.pcwLinkBankTransaction = async function (concernId, bankRowId, btn) {
        await withBusyButton(btn, async function () {
            try {
                const data = await apiPost({
                    action: 'link_bank_transaction',
                    concern_id: concernId,
                    bank_row_id: bankRowId,
                    notes: 'Manually linked via Phase 3B Officer workspace'
                });
                notify('success', 'Bank Transaction Linked', 'Linked internal AUB Bank Row #' + data.linked_bank_row_id + ' to Concern #' + concernId + '.');
                await window.pcwLoadWorkspaceDetail(concernId);
            } catch (err) {
                notify('error', 'Bank Link Failed', err.message);
            }
        });
    };

    window.pcwConfirmBankNoMatch = async function (concernId, btn) {
        const stmtId = parseInt(document.getElementById('pcw_nomatch_stmt_' + concernId)?.value || '0', 10);
        const notes = (document.getElementById('pcw_nomatch_notes_' + concernId)?.value || '').trim();
        if (!stmtId || !notes) {
            notify('warning', 'Missing Details', 'Provide both the checked AUB Statement ID and confirmation notes.');
            return;
        }
        await withBusyButton(btn, async function () {
            try {
                await apiPost({
                    action: 'confirm_bank_checked_no_match',
                    concern_id: concernId,
                    statement_id: stmtId,
                    notes: notes
                });
                notify('success', 'Moved to Manual Verification', 'Confirmed Statement #' + stmtId + ' had no match; SLA clock resumed.');
                await window.pcwLoadWorkspaceDetail(concernId);
            } catch (err) {
                notify('error', 'Confirmation Blocked', err.message);
            }
        });
    };

    window.pcwRecordVerifiedDetails = async function (concernId, btn) {
        const amount = (document.getElementById('pcw_verified_amount_' + concernId)?.value || '').trim();
        const refNo = (document.getElementById('pcw_verified_ref_' + concernId)?.value || '').trim();
        const channel = (document.getElementById('pcw_verified_channel_' + concernId)?.value || '').trim();
        const dateVal = (document.getElementById('pcw_verified_date_' + concernId)?.value || '').trim();
        const notes = (document.getElementById('pcw_verification_notes_' + concernId)?.value || '').trim();

        if (!amount || !refNo || !channel || !dateVal || !notes) {
            notify('warning', 'Incomplete Verified Details', 'Enter verified amount, AUB reference, payment channel, payment date, and verification notes.');
            return;
        }

        await withBusyButton(btn, async function () {
            try {
                await apiPost({
                    action: 'record_verified_details',
                    concern_id: concernId,
                    verified_amount: amount,
                    verified_aub_reference: refNo,
                    verified_payment_channel: channel,
                    verified_payment_date: dateVal,
                    verification_notes: notes
                });
                notify('success', 'Verified Details Saved', 'Accounting-verified payment details have been recorded for Concern #' + concernId + '.');
                await window.pcwLoadWorkspaceDetail(concernId);
            } catch (err) {
                notify('error', 'Save Blocked', err.message);
            }
        });
    };

    window.pcwApplyToBilling = async function (concernId, btn) {
        const billingId = parseInt(document.getElementById('pcw_billing_select_' + concernId)?.value || '0', 10);
        const confirmed = Boolean(document.getElementById('reviewConfirmed' + concernId)?.checked);
        const notes = (document.getElementById('pcw_apply_notes_' + concernId)?.value || '').trim();

        if (!billingId) {
            notify('warning', 'Select Billing', 'Choose the student\'s billing record before applying payment.');
            return;
        }
        if (!confirmed) {
            notify('warning', 'Review Confirmation Required', 'Check the confirmation box confirming receipt & authoritative bank review.');
            return;
        }

        const ok = await askConfirm({
            title: 'Apply Unposted Payment to Billing?',
            message: 'This will post the bank-verified payment for Concern #' + concernId + ' to Billing #' + billingId + ' via the immutable Payment Ledger.',
            actionLabel: 'Apply to Billing',
            tone: 'primary'
        });
        if (!ok) return;

        await withBusyButton(btn, async function () {
            try {
                const data = await apiPost({
                    action: 'apply_to_billing',
                    concern_id: concernId,
                    billing_id: billingId,
                    review_confirmed: true,
                    notes: notes
                });
                notify('success', 'Payment Posted', 'Posted Payment #' + data.payment_id + ' (' + money(data.amount) + ') to Billing #' + data.billing_id + '.');
                setTimeout(function () { window.location.reload(); }, 900);
            } catch (err) {
                notify('error', 'Apply to Billing Blocked', err.message);
            }
        });
    };

    window.pcwRequestInformation = async function (concernId, btn) {
        const msg = (document.getElementById('pcw_reqinfo_msg_' + concernId)?.value || '').trim();
        if (!msg) {
            notify('warning', 'Message Required', 'Enter a message telling the student what information or proof is needed.');
            return;
        }
        await withBusyButton(btn, async function () {
            try {
                await apiPost({ action: 'request_information', concern_id: concernId, message: msg });
                notify('success', 'Waiting for Student', 'Information request logged and 3-day SLA clock paused.');
                await window.pcwLoadWorkspaceDetail(concernId);
            } catch (err) {
                notify('error', 'Request Info Blocked', err.message);
            }
        });
    };

    window.pcwMarkWaitingBank = async function (concernId, btn) {
        const notes = (document.getElementById('pcw_waitbank_notes_' + concernId)?.value || '').trim();
        if (!notes) {
            notify('warning', 'Notes Required', 'Enter notes explaining why bank verification is pending.');
            return;
        }
        await withBusyButton(btn, async function () {
            try {
                await apiPost({ action: 'mark_waiting_bank', concern_id: concernId, notes: notes });
                notify('success', 'Waiting for Bank Verification', 'Concern moved to Waiting for Bank Verification and SLA clock paused.');
                await window.pcwLoadWorkspaceDetail(concernId);
            } catch (err) {
                notify('error', 'Status Change Blocked', err.message);
            }
        });
    };

    window.pcwReassignConcern = async function (concernId, btn) {
        const newStaffId = parseInt(document.getElementById('pcw_reassign_staff_' + concernId)?.value || '0', 10);
        const reason = (document.getElementById('pcw_reassign_reason_' + concernId)?.value || '').trim();
        if (!newStaffId || !reason) {
            notify('warning', 'Reassignment Incomplete', 'Select a target Accounting Officer and enter a mandatory reason.');
            return;
        }
        await withBusyButton(btn, async function () {
            try {
                const data = await apiPost({
                    action: 'reassign',
                    concern_id: concernId,
                    new_staff_user_id: newStaffId,
                    reason: reason
                });
                notify('success', 'Concern Reassigned', 'Concern #' + concernId + ' reassigned to Officer #' + data.new_handler_id + '.');
                setTimeout(function () { window.location.reload(); }, 800);
            } catch (err) {
                notify('error', 'Reassign Failed', err.message);
            }
        });
    };

    window.pcwEscalateConcern = async function (concernId, btn) {
        const reason = (document.getElementById('pcw_escalate_reason_' + concernId)?.value || '').trim();
        if (!reason) {
            notify('warning', 'Reason Required', 'Provide a mandatory escalation reason.');
            return;
        }
        await withBusyButton(btn, async function () {
            try {
                await apiPost({ action: 'escalate', concern_id: concernId, reason: reason });
                notify('success', 'Concern Escalated', 'Escalation logged to the immutable timeline.');
                await window.pcwLoadWorkspaceDetail(concernId);
            } catch (err) {
                notify('error', 'Escalation Blocked', err.message);
            }
        });
    };

    window.pcwResolveConcern = async function (concernId, btn) {
        const summary = (document.getElementById('pcw_resolve_summary_' + concernId)?.value || '').trim();
        if (!summary) {
            notify('warning', 'Summary Required', 'Enter a mandatory resolution summary before resolving.');
            return;
        }
        const ok = await askConfirm({
            title: 'Resolve Payment Concern #' + concernId + '?',
            message: 'Confirm all required bank verification and financial actions are complete before closing this concern.',
            actionLabel: 'Resolve Concern',
            tone: 'primary'
        });
        if (!ok) return;

        await withBusyButton(btn, async function () {
            try {
                await apiPost({ action: 'resolve', concern_id: concernId, resolution_summary: summary });
                notify('success', 'Concern Resolved', 'Concern #' + concernId + ' has been resolved and closed.');
                setTimeout(function () { window.location.reload(); }, 900);
            } catch (err) {
                notify('error', 'Resolution Blocked', err.message);
            }
        });
    };

    window.pcwRejectConcern = async function (concernId, btn) {
        const reason = (document.getElementById('pcw_reject_reason_' + concernId)?.value || '').trim();
        if (!reason) {
            notify('warning', 'Reason Required', 'Enter a mandatory rejection reason.');
            return;
        }
        const ok = await askConfirm({
            title: 'Reject Payment Concern #' + concernId + '?',
            message: 'This closes the concern as Rejected with your recorded reason. Existing posted payments are never reversed.',
            actionLabel: 'Reject Concern',
            tone: 'danger'
        });
        if (!ok) return;

        await withBusyButton(btn, async function () {
            try {
                await apiPost({ action: 'reject', concern_id: concernId, rejection_reason: reason });
                notify('success', 'Concern Rejected', 'Concern #' + concernId + ' has been rejected.');
                setTimeout(function () { window.location.reload(); }, 900);
            } catch (err) {
                notify('error', 'Rejection Blocked', err.message);
            }
        });
    };

    window.pcwReopenConcern = async function (concernId, btn) {
        const reason = (document.getElementById('pcw_reopen_reason_' + concernId)?.value || '').trim();
        if (!reason) {
            notify('warning', 'Reason Required', 'Enter a mandatory reason for reopening this closed concern.');
            return;
        }
        const ok = await askConfirm({
            title: 'Reopen Concern #' + concernId + '?',
            message: 'Prior resolution history will remain preserved on the audit timeline.',
            actionLabel: 'Reopen Concern',
            tone: 'primary'
        });
        if (!ok) return;

        await withBusyButton(btn, async function () {
            try {
                await apiPost({ action: 'reopen', concern_id: concernId, reopen_reason: reason });
                notify('success', 'Concern Reopened', 'Concern #' + concernId + ' returned to Under Review.');
                setTimeout(function () { window.location.reload(); }, 900);
            } catch (err) {
                notify('error', 'Reopen Blocked', err.message);
            }
        });
    };

    // Dedicated OR-03 Financial Correction Modal (Owner-Approved Option A)
    // Populates real student billing items via billing_preview & auto-attaches concern receipt ref
    window.pcwOpenOr03Modal = async function (concernId) {
        const input = document.getElementById('or03ConcernId');
        const itemSelect = document.getElementById('or03BillingItemSelect');
        const evFileInput = document.getElementById('or03EvidenceFileRef');
        const evRefInput = document.getElementById('or03EvidenceReference');

        if (input) input.value = String(concernId);

        const reviewModalEl = document.getElementById('reviewModal' + concernId);
        const detail = detailCache[concernId] || null;
        const hasReceipt = (reviewModalEl && reviewModalEl.dataset.hasReceipt === '1')
            || Boolean(detail && detail.student_submitted && detail.student_submitted.has_proof_attachment);
        if (evFileInput) {
            evFileInput.value = hasReceipt ? ('concern:' + concernId + '/receipt') : '';
        }
        if (evRefInput && detail && detail.accounting_verified && detail.accounting_verified.verified_aub_reference) {
            evRefInput.value = detail.accounting_verified.verified_aub_reference;
        } else if (evRefInput) {
            evRefInput.value = '';
        }

        if (itemSelect) {
            itemSelect.innerHTML = '<option value="">Loading student billing items…</option>';
        }

        const modalEl = document.getElementById('pcwOr03CorrectionModal');
        if (modalEl && window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }

        if (itemSelect && API_URL) {
            try {
                const preview = await apiGet({ action: 'billing_preview', concern_id: String(concernId) });
                const billings = Array.isArray(preview.billings) ? preview.billings : [];
                const options = [];
                billings.forEach(function (b) {
                    const items = Array.isArray(b.items) ? b.items : [];
                    items.forEach(function (it) {
                        const label = 'Billing #' + b.billing_id + ' (' + b.academic_year + ' ' + b.semester + ') · '
                            + it.fee_name + ' · Assessed ' + money(it.amount) + ' / Rem ' + money(it.remaining_amount);
                        options.push('<option value="' + Number(it.billing_item_id) + '">' + escapeHtml(label) + '</option>');
                    });
                });
                itemSelect.innerHTML = options.length
                    ? '<option value="">Select billing item to correct…</option>' + options.join('')
                    : '<option value="">No billing items found for this student</option>';
            } catch (err) {
                itemSelect.innerHTML = '<option value="">Unable to load student billing items</option>';
                notify('error', 'Billing Items Load Failed', err.message);
            }
        }
    };

    window.pcwSubmitOr03Correction = async function (evt) {
        evt.preventDefault();
        const form = evt.target;
        const concernId = parseInt(form.concern_id.value, 10);
        const billingItemId = parseInt(form.billing_item_id.value, 10);
        const submitBtn = document.getElementById('or03SubmitBtn');

        if (!billingItemId) {
            notify('warning', 'Select Billing Item', 'Choose a target billing item before submitting.');
            return;
        }

        const ok = await askConfirm({
            title: 'Submit OR-03 Financial Correction?',
            message: 'This creates a pending correction request for independent Accounting Manager approval. Original posted records remain untouched.',
            actionLabel: 'Submit to Manager',
            tone: 'primary'
        });
        if (!ok) return;

        await withBusyButton(submitBtn, async function () {
            try {
                const data = await apiPost({
                    action: 'initiate_financial_correction',
                    concern_id: concernId,
                    billing_item_id: billingItemId,
                    requested_amount: form.requested_amount.value.trim(),
                    evidence_reference: form.evidence_reference.value.trim(),
                    evidence_file_ref: form.evidence_file_ref.value.trim(),
                    reason: form.reason.value.trim()
                });
                notify(
                    'success',
                    'OR-03 Correction Submitted',
                    'Correction #' + data.correction_request_id + ' is now pending independent Accounting Manager approval. Managers have been notified.'
                );
                const modalEl = document.getElementById('pcwOr03CorrectionModal');
                if (modalEl && window.bootstrap && window.bootstrap.Modal) {
                    window.bootstrap.Modal.getOrCreateInstance(modalEl).hide();
                }
                form.reset();
                await window.pcwLoadWorkspaceDetail(concernId);
            } catch (err) {
                notify('error', 'OR-03 Submission Blocked', err.message);
            }
        });
    };

    document.addEventListener('DOMContentLoaded', function () {
        hydrateStaffAvailability();
        initQueueQuickFilters();
    });
})();
