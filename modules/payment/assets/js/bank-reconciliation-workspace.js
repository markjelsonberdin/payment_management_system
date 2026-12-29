/**
 * Phase 3C: Bank Reconciliation Workspace Frontend Controller (Batch 4 Hardened)
 * Reuses smsPopup and SMS2MoneyFormat (zero inline alert banners, zero float arithmetic).
 */
(function () {
    'use strict';

    const cfg = window.SMS2_BANK_RECON || {};
    const API_URL = cfg.apiUrl || '';
    const IMPORT_URL = cfg.importUrl || '';
    const CSRF = cfg.csrfToken || '';
    const rawCaps = cfg.capabilities || {};
    const caps = {
        canImport: Boolean(rawCaps.canImport),
        canProcess: Boolean(rawCaps.canProcess),
        canUnlink: Boolean(rawCaps.canUnlink),
        canMarkNotApplicable: Boolean(rawCaps.canMarkNotApplicable),
        canComplete: Boolean(rawCaps.canComplete),
        canReopen: Boolean(rawCaps.canReopen)
    };

    const state = {
        statementId: null,
        rowId: null,
        rowAmount: null,
        page: 1,
        pageSize: 25,
        total: 0,
        totalPages: 1
    };

    function notify(type, title, text) {
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            window.smsPopup.notify({ type: type === 'danger' ? 'error' : type, title: title, message: text });
        }
    }

    function money(val) {
        if (val === null || val === undefined || val === '') return '₱0.00';
        if (window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.formatDecimal === 'function') {
            return '₱' + window.SMS2MoneyFormat.formatDecimal(String(val));
        }
        return '₱' + String(val);
    }

    function toCentavos(val) {
        const text = String(val === null || val === undefined ? '' : val).trim();
        if (window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.toCentavos === 'function') {
            return window.SMS2MoneyFormat.toCentavos(text);
        }
        if (!/^-?\d+(\.\d{1,2})?$/.test(text)) return null;
        const negative = text.startsWith('-');
        const parts = (negative ? text.slice(1) : text).split('.');
        const cents = BigInt(parts[0]) * 100n + BigInt((parts[1] || '').padEnd(2, '0'));
        return negative ? -cents : cents;
    }

    function formatCentavos(cents) {
        if (cents === null || cents === undefined) return '₱0.00';
        if (window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.formatCentavos === 'function') {
            return '₱' + window.SMS2MoneyFormat.formatCentavos(cents);
        }
        const negative = cents < 0n;
        const absVal = negative ? -cents : cents;
        return '₱' + (negative ? '-' : '') + (absVal / 100n).toString() + '.' + (absVal % 100n).toString().padStart(2, '0');
    }

    function statusTone(status) {
        if (status === 'Matched' || status === 'Completed') return 'is-success';
        if (status === 'Suggested' || status === 'In Progress' || status === 'Processed') return 'is-info';
        if (status === 'Exception' || status === 'Discrepancy' || status === 'Failed') return 'is-danger';
        if (status === 'Not Applicable') return 'is-neutral';
        return 'is-warning';
    }

    function statusPill(status) {
        return '<span class="mgr-status-pill ' + statusTone(status) + '">' + esc(status || 'Pending') + '</span>';
    }

    function esc(str) {
        return String(str === null || str === undefined ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function csvSafeCell(val) {
        let text = String(val === null || val === undefined ? '' : val);
        if (/^[=+\-@\t\r]/.test(text)) {
            text = "'" + text;
        }
        return '"' + text.replace(/"/g, '""') + '"';
    }

    function updatePaginationUi() {
        const infoEl = document.getElementById('brPageInfo');
        const prevBtn = document.getElementById('brPagePrev');
        const nextBtn = document.getElementById('brPageNext');
        state.totalPages = Math.max(1, Math.ceil(state.total / state.pageSize));
        if (state.page > state.totalPages) {
            state.page = state.totalPages;
        }

        if (infoEl) {
            if (state.total === 0) {
                infoEl.textContent = 'Showing 0 of 0 rows (Page 1 of 1)';
            } else {
                const startRow = (state.page - 1) * state.pageSize + 1;
                const endRow = Math.min(state.total, state.page * state.pageSize);
                infoEl.textContent = 'Showing ' + startRow + '–' + endRow + ' of ' + state.total
                    + ' rows (Page ' + state.page + ' of ' + state.totalPages + ')';
            }
        }
        if (prevBtn) {
            prevBtn.disabled = state.page <= 1;
        }
        if (nextBtn) {
            nextBtn.disabled = state.total === 0 || state.page >= state.totalPages;
        }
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

    // CSV Statement Upload
    const uploadForm = document.getElementById('uploadCsvForm');
    if (uploadForm && IMPORT_URL && caps.canImport) {
        uploadForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const btn = document.getElementById('btnUpload');
            const orig = btn.innerHTML;
            btn.innerHTML = '<i class="ti ti-loader me-2" aria-hidden="true"></i> Importing...';
            btn.disabled = true;
            try {
                const res = await fetch(IMPORT_URL, { method: 'POST', body: new FormData(uploadForm), credentials: 'same-origin' });
                const data = await res.json();
                if (!res.ok || !data.success) {
                    throw new Error(data.message || data.error || 'Import failed.');
                }
                const skipped = data.rows_skipped_exact_duplicate || 0;
                const nearDup = data.rows_flagged_near_duplicate || 0;
                notify(
                    'success',
                    'AUB Statement Imported',
                    'Imported ' + data.rows_imported + ' transaction(s); ' + skipped + ' exact duplicate(s) skipped; ' + nearDup + ' near-duplicate(s) flagged. No payment was posted automatically.'
                );
                uploadForm.reset();
                setTimeout(function () { window.location.reload(); }, 900);
            } catch (err) {
                notify('error', 'Import Rejected', err.message);
            } finally {
                btn.innerHTML = orig;
                btn.disabled = false;
            }
        });
    }

    // Select Statement & Load Overview Strip + Filtered Rows
    window.brSelectStatement = async function (statementId) {
        state.statementId = statementId || null;
        state.page = 1;
        await brLoadOverview();
        await brLoadTransactions(1);
    };

    window.brLoadOverview = async function () {
        const strip = document.getElementById('brStatementOverview');
        if (!strip) return;
        if (!state.statementId) {
            strip.classList.add('d-none');
            return;
        }
        try {
            const data = await apiGet({ action: 'statement_overview', statement_id: String(state.statementId) });
            const st = data.statement;
            const c = data.counts;
            strip.classList.remove('d-none');
            document.getElementById('brOvTitle').textContent = 'Statement #' + st.id + ' — ' + st.filename;
            const ovStatus = document.getElementById('brOvStatus');
            if (ovStatus) {
                ovStatus.textContent = st.status;
                ovStatus.className = 'mgr-status-pill ' + statusTone(st.status);
            }
            document.getElementById('brOvCounts').innerHTML =
                '<span class="mgr-status-pill is-neutral">Total: ' + c.total + '</span>'
                + '<span class="mgr-status-pill is-success">Matched: ' + c.matched + '</span>'
                + '<span class="mgr-status-pill is-info">Suggested: ' + c.suggested + '</span>'
                + '<span class="mgr-status-pill is-warning">Exceptions: ' + c.open_exceptions + '</span>'
                + '<span class="mgr-status-pill is-danger">Discrepancies: ' + c.unresolved_discrepancies + '</span>'
                + '<span class="mgr-status-pill is-neutral">Not Applicable: ' + c.not_applicable + '</span>';

            const btnComplete = document.getElementById('brBtnComplete');
            const btnReopen = document.getElementById('brBtnReopen');
            if (btnComplete) {
                btnComplete.disabled = !caps.canComplete || !data.can_complete;
                btnComplete.classList.toggle('d-none', !caps.canComplete || st.status === 'Completed');
            }
            if (btnReopen) {
                btnReopen.classList.toggle('d-none', !caps.canReopen || st.status !== 'Completed');
            }
        } catch (err) {
            notify('error', 'Overview Error', err.message);
        }
    };

    window.brLoadTransactions = async function (page) {
        if (typeof page === 'number' && page >= 1) {
            state.page = page;
        }
        const tbody = document.getElementById('brTxTableBody');
        const mobileWrap = document.getElementById('brTxMobile');
        if (!tbody || !API_URL) return;

        const params = {
            action: 'transactions',
            page: String(state.page),
            page_size: String(state.pageSize),
            status: (document.getElementById('brFilterStatus') || {}).value || '',
            q: (document.getElementById('brFilterSearch') || {}).value || '',
            near_duplicate_only: (document.getElementById('brFilterNearDup') || {}).checked ? '1' : '0'
        };
        if (state.statementId) params.statement_id = String(state.statementId);

        try {
            const data = await apiGet(params);
            state.total = Number(data.total || 0);
            state.page = Number(data.page || state.page || 1);
            state.pageSize = Number(data.page_size || state.pageSize || 25);
            updatePaginationUi();

            if (!data.items || data.items.length === 0) {
                tbody.innerHTML = '<tr><td colspan="8"><div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-filter-off" aria-hidden="true"></i></span><h3>No Matching Transactions</h3><p>No bank transactions match the selected filter.</p></div></td></tr>';
                if (mobileWrap) {
                    mobileWrap.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-filter-off" aria-hidden="true"></i></span><h3>No Matching Transactions</h3><p>No bank transactions match the selected filter.</p></div>';
                }
                return;
            }
            tbody.innerHTML = data.items.map(function (r) {
                const badges = [];
                if (Number(r.is_near_duplicate) === 1) badges.push(' <span class="mgr-status-pill is-warning">Near-Dup</span>');
                if (Number(r.has_amount_discrepancy) === 1 && !r.discrepancy_resolved_at) badges.push(' <span class="mgr-status-pill is-danger">Discrepancy</span>');
                const linked = r.matched_payment_id
                    ? '<span class="payment-table-primary mgr-tabular">Payment #' + r.matched_payment_id + '</span><small class="payment-table-secondary d-block">' + esc(r.match_target_type || '') + '</small>'
                    : (Number(r.linked_concern_count) > 0 ? '<span class="mgr-status-pill is-info">' + r.linked_concern_count + ' Concern(s)</span>' : '<span class="mgr-status-pill is-neutral">Unlinked</span>');
                const rowNum = Number(r.id);
                return '<tr>'
                    + '<td class="fw-bold mgr-tabular">#' + rowNum + '</td>'
                    + '<td>' + esc(r.filename) + '</td>'
                    + '<td><span class="payment-table-primary mgr-tabular">' + esc(r.reference_number || '') + '</span>' + badges.join('') + '<small class="payment-table-secondary d-block text-truncate" style="max-width:220px;">' + esc(r.description || '') + '</small></td>'
                    + '<td class="payment-table-money text-end mgr-tabular">' + money(r.amount) + '</td>'
                    + '<td class="mgr-tabular">' + esc(r.transaction_date) + '</td>'
                    + '<td>' + statusPill(r.status) + '</td>'
                    + '<td>' + linked + '</td>'
                    + '<td class="text-end"><button type="button" class="btn btn-sm btn-outline-primary" onclick="brOpenRowModal(' + rowNum + ')"><i class="ti ti-eye" aria-hidden="true"></i><span>Review</span></button></td>'
                    + '</tr>';
            }).join('');

            if (mobileWrap) {
                mobileWrap.innerHTML = data.items.map(function (r) {
                    const rowNum = Number(r.id);
                    const flags = [];
                    if (Number(r.is_near_duplicate) === 1) flags.push('<span class="mgr-status-pill is-warning">Near-Dup</span>');
                    if (Number(r.has_amount_discrepancy) === 1 && !r.discrepancy_resolved_at) flags.push('<span class="mgr-status-pill is-danger">Discrepancy</span>');
                    return '<div class="mgr-mobile-card">'
                        + '<div class="mgr-mobile-card__row">'
                        + '<strong class="text-primary mgr-tabular">Row #' + rowNum + ' · ' + esc(r.reference_number || '') + '</strong>'
                        + statusPill(r.status)
                        + '</div>'
                        + (flags.length ? '<div class="d-flex flex-wrap gap-1 mt-1">' + flags.join('') + '</div>' : '')
                        + '<div class="mgr-mobile-card__meta">' + esc(r.filename) + ' · ' + esc(r.transaction_date) + '</div>'
                        + '<div class="mgr-mobile-card__row mt-2">'
                        + '<strong class="mgr-tabular">' + money(r.amount) + '</strong>'
                        + '<button type="button" class="btn btn-sm btn-outline-primary" onclick="brOpenRowModal(' + rowNum + ')"><i class="ti ti-eye" aria-hidden="true"></i><span>Review</span></button>'
                        + '</div>'
                        + '</div>';
                }).join('');
            }
        } catch (err) {
            notify('error', 'Load Error', err.message);
        }
    };

    // Row Review Modal (Candidates, Re-evaluate, Confirm/Unlink, Exception Investigation, Not Applicable, Link Concern, Audit)
    window.brOpenRowModal = async function (bankRowId) {
        state.rowId = bankRowId;
        const body = document.getElementById('brRowModalBody');
        if (!body) return;
        body.innerHTML = '<div class="text-muted small py-3">Loading bank transaction details...</div>';
        const modalEl = document.getElementById('brRowReviewModal');
        if (modalEl && window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
        try {
            const detail = await apiGet({ action: 'row_detail', bank_row_id: String(bankRowId) });
            const row = detail.row;
            const evalData = detail.candidate_evaluation || {};
            const candidates = evalData.candidates || [];
            const concerns = detail.linked_concerns || [];
            const exceptionRec = detail.exception || null;
            const events = detail.audit_events || [];

            const rowIdNum = Number(row.id);
            state.rowId = rowIdNum;
            state.rowAmount = String(row.amount || '');

            const isCompleted = String(row.statement_status || '') === 'Completed';
            const canMutateRow = !isCompleted;
            const canProcessRow = caps.canProcess && canMutateRow;
            const canUnlinkRow = caps.canUnlink && canMutateRow;
            const canNaRow = caps.canMarkNotApplicable && canMutateRow;
            const isViewOnly = !caps.canProcess && !caps.canUnlink && !caps.canMarkNotApplicable;

            const hasAnyDiscrepancy = candidates.some(function (c) { return Boolean(c.has_amount_discrepancy); });
            const candHtml = candidates.length === 0
                ? '<p class="small text-muted mb-2">No automatic payment candidates found.' + (canProcessRow ? ' Use Payment Search below to investigate.' : '') + '</p>'
                : candidates.map(function (c) {
                    const payIdNum = Number(c.payment_id);
                    const discTag = c.has_amount_discrepancy
                        ? ' <span class="mgr-status-pill is-danger">Diff: ' + money(c.discrepancy_amount) + '</span>'
                        : ' <span class="mgr-status-pill is-success">Exact Amount</span>';
                    const confirmBtn = (!row.matched_payment_id && canProcessRow)
                        ? '<button type="button" class="btn btn-sm btn-primary" onclick="brConfirmMatch(' + rowIdNum + ',' + payIdNum + ',' + (c.has_amount_discrepancy ? 'true' : 'false') + ')"><i class="ti ti-check" aria-hidden="true"></i><span>Confirm Match</span></button>'
                        : '';
                    return '<div class="mgr-drawer-section mb-2 d-flex justify-content-between align-items-center flex-wrap gap-2">'
                        + '<div class="small"><strong>Payment #' + payIdNum + '</strong> (' + esc(c.target_type) + ' · ' + esc(c.payment_status) + ')' + discTag
                        + '<br>Student: ' + esc(c.student_name) + ' (<span class="mgr-tabular">' + esc(c.student_number) + '</span>) · Ref: <span class="mgr-tabular">' + esc(c.reference_number || 'N/A') + '</span> · <span class="mgr-tabular">' + money(c.amount) + '</span> · ' + esc(c.payment_date) + '</div>'
                        + confirmBtn
                        + '</div>';
                }).join('');

            const discrepancyNotesHtml = (canProcessRow && !row.matched_payment_id)
                ? '<div id="brDiscrepancyNotesWrap" class="mgr-drawer-section mb-3' + (hasAnyDiscrepancy ? '' : ' d-none') + '">'
                  + '<label class="form-label small fw-bold mb-1" for="brDiscrepancyNotes">Discrepancy Resolution Notes <span class="text-danger">*</span></label>'
                  + '<input type="text" id="brDiscrepancyNotes" class="form-control form-control-sm" maxlength="500" placeholder="Required before confirming a payment with an amount discrepancy">'
                  + '</div>'
                : '';

            const evalBtn = (canProcessRow && !row.matched_payment_id && row.status !== 'Not Applicable')
                ? '<button type="button" id="brBtnEvaluateRow" class="btn btn-sm btn-outline-primary" onclick="brEvaluateRow(' + rowIdNum + ')"><i class="ti ti-refresh me-1" aria-hidden="true"></i>Re-evaluate Candidates</button>'
                : '';
            const unlinkBtn = (row.matched_payment_id && canUnlinkRow)
                ? '<button type="button" class="btn btn-sm btn-outline-danger" onclick="brPromptUnlink(' + rowIdNum + ')"><i class="ti ti-unlink me-1" aria-hidden="true"></i>Unlink Confirmed Match</button>'
                : '';
            const naBtn = (!row.matched_payment_id && row.status !== 'Not Applicable' && canNaRow)
                ? '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="brPromptNotApplicable(' + rowIdNum + ')"><i class="ti ti-ban me-1" aria-hidden="true"></i>Mark Not Applicable</button>'
                : '';
            const actionBarHtml = (evalBtn || unlinkBtn || naBtn)
                ? '<div class="mt-2 d-flex flex-wrap gap-2">' + evalBtn + unlinkBtn + naBtn + '</div>'
                : (isViewOnly
                    ? '<div class="small text-muted mt-2"><i class="ti ti-eye me-1" aria-hidden="true"></i>Read-only inspection view — reconciliation actions require processing permissions.</div>'
                    : (isCompleted
                        ? '<div class="small text-muted mt-2"><i class="ti ti-lock me-1" aria-hidden="true"></i>Statement is Completed. Reopen the statement to modify row matches or exceptions.</div>'
                        : ''));

            const exceptionReadOnlyHtml = exceptionRec
                ? '<div class="small mb-2">'
                  + '<strong>Exception #' + Number(exceptionRec.exception_id) + '</strong> (' + esc(exceptionRec.exception_type || 'Exception') + ' · ' + statusPill(exceptionRec.status || 'Open') + ')'
                  + (exceptionRec.investigation_notes ? '<div class="text-muted mt-1"><strong>Current Notes:</strong> ' + esc(exceptionRec.investigation_notes) + '</div>' : '')
                  + (exceptionRec.resolution_notes ? '<div class="text-muted mt-1"><strong>Resolution:</strong> ' + esc(exceptionRec.resolution_notes) + '</div>' : '')
                  + '</div>'
                : '';

            const exceptionNotesFormHtml = (canProcessRow && !row.matched_payment_id && row.status !== 'Not Applicable')
                ? '<div class="mb-3">'
                  + '<label class="form-label small fw-bold mb-1" for="brExceptionNotesInput">Exception Investigation Notes</label>'
                  + '<div class="input-group input-group-sm">'
                  + '<input type="text" id="brExceptionNotesInput" class="form-control form-control-sm" maxlength="2000" value="' + esc(exceptionRec ? (exceptionRec.investigation_notes || '') : '') + '" placeholder="Record investigation findings for AUB follow-up">'
                  + '<button type="button" id="brBtnSaveInvestigation" class="btn btn-outline-primary" onclick="brInvestigateException(' + rowIdNum + ')"><i class="ti ti-notes me-1" aria-hidden="true"></i>Save Notes</button>'
                  + '</div>'
                  + '</div>'
                : '';

            const manualSearchHtml = canProcessRow
                ? '<div class="row g-2 mb-2">'
                  + '<div class="col-md-8"><input type="text" id="brSearchPayInput" class="form-control form-control-sm" placeholder="Search SMS2 payment by student number, name, or reference"></div>'
                  + '<div class="col-md-4"><button type="button" class="btn btn-sm btn-outline-primary w-100" onclick="brSearchPayments(' + rowIdNum + ')"><i class="ti ti-search me-1" aria-hidden="true"></i>Search Payments</button></div>'
                  + '</div>'
                  + '<div id="brSearchPayResults" class="mb-2"></div>'
                : '';

            const linkConcernHtml = canProcessRow
                ? '<div class="row g-2">'
                  + '<div class="col-md-8"><input type="number" min="1" id="brLinkConcernId" class="form-control form-control-sm" placeholder="Existing Payment Concern ID to link (1 bank row supports multiple concerns)"></div>'
                  + '<div class="col-md-4"><button type="button" class="btn btn-sm btn-outline-secondary w-100" onclick="brLinkConcern(' + rowIdNum + ')"><i class="ti ti-link me-1" aria-hidden="true"></i>Link Concern</button></div>'
                  + '</div>'
                : '';

            body.innerHTML =
                '<div class="mgr-drawer-section mb-3">'
                + '<div class="d-flex justify-content-between flex-wrap gap-2 mb-2">'
                + '<div><strong>Bank Row #' + rowIdNum + '</strong> · Ref: <code class="mgr-tabular">' + esc(row.reference_number) + '</code> · <strong class="mgr-tabular">' + money(row.amount) + '</strong></div>'
                + '<div>' + statusPill(row.status) + '</div>'
                + '</div>'
                + '<div class="small text-muted">Date/Time: <span class="mgr-tabular">' + esc(row.transaction_date) + ' ' + esc(row.transaction_time || '') + '</span> · Statement: ' + esc(row.filename) + '</div>'
                + '<div class="small mt-1"><strong>Description:</strong> ' + esc(row.description || 'N/A') + '</div>'
                + (Number(row.is_near_duplicate) === 1 ? '<div class="small text-warning-emphasis fw-bold mt-1">' + esc(row.near_duplicate_notes || 'Near-duplicate flagged') + '</div>' : '')
                + (row.not_applicable_reason ? '<div class="small text-secondary mt-1"><strong>Not Applicable Reason:</strong> ' + esc(row.not_applicable_reason) + '</div>' : '')
                + actionBarHtml
                + '</div>'
                + '<h6 class="fw-bold small text-uppercase text-muted mb-2">Matching Candidates (Official &amp; Pending Payments)</h6>'
                + discrepancyNotesHtml
                + candHtml
                + '<div class="mgr-drawer-section mt-3">'
                + '<h6 class="mgr-drawer-section__title">Exception Investigation &amp; Shared Concern Linking</h6>'
                + exceptionReadOnlyHtml
                + exceptionNotesFormHtml
                + manualSearchHtml
                + linkConcernHtml
                + '<div class="small text-muted mt-2">Linked Concerns (' + concerns.length + '): ' + (concerns.length ? concerns.map(function (x) { return '#' + x.concern_id; }).join(', ') : 'None') + '</div>'
                + '</div>'
                + '<details class="mt-3"><summary class="small fw-bold text-muted">Append-Only Audit Trail (' + events.length + ')</summary>'
                + '<ul class="list-unstyled small mgr-drawer-section mt-1 mb-0">'
                + events.map(function (ev) {
                    return '<li class="border-bottom py-1"><strong class="text-primary">' + esc(ev.event_type) + '</strong> (' + esc(ev.created_at) + ') — ' + esc(ev.summary) + '</li>';
                }).join('')
                + '</ul></details>';
        } catch (err) {
            body.textContent = '';
            const errEl = document.createElement('div');
            errEl.className = 'small text-danger';
            errEl.appendChild(document.createTextNode(String(err && err.message ? err.message : 'Unable to load transaction details.')));
            body.appendChild(errEl);
        }
    };

    window.brEvaluateRow = async function (bankRowId) {
        if (!caps.canProcess) return;
        try {
            const res = await apiPost({ action: 'evaluate_row', bank_row_id: bankRowId });
            notify(
                'success',
                'Candidates Re-evaluated',
                'Row #' + bankRowId + ' evaluated (' + Number(res.candidate_count || 0) + ' candidate(s); status: ' + String(res.row_status || 'Updated') + ').'
            );
            await brOpenRowModal(bankRowId);
            await brLoadOverview();
            await brLoadTransactions();
        } catch (err) {
            notify('error', 'Evaluation Failed', err.message);
        }
    };

    window.brInvestigateException = async function (bankRowId) {
        if (!caps.canProcess) return;
        const input = document.getElementById('brExceptionNotesInput');
        const notes = input ? input.value.trim() : '';
        if (!notes) {
            notify('warning', 'Investigation Notes Required', 'Enter investigation notes before saving.');
            if (input) input.focus();
            return;
        }
        try {
            await apiPost({ action: 'investigate_exception', bank_row_id: bankRowId, notes: notes });
            notify('success', 'Investigation Saved', 'Exception investigation notes recorded for Bank Row #' + bankRowId + '.');
            await brOpenRowModal(bankRowId);
            await brLoadOverview();
            await brLoadTransactions();
        } catch (err) {
            notify('error', 'Save Failed', err.message);
        }
    };

    window.brConfirmMatch = async function (bankRowId, paymentId, hasDiscrepancy) {
        if (!caps.canProcess) return;
        let notes = '';
        let discrepancyResolved = false;
        if (hasDiscrepancy) {
            const wrap = document.getElementById('brDiscrepancyNotesWrap');
            if (wrap) wrap.classList.remove('d-none');
            const notesInput = document.getElementById('brDiscrepancyNotes');
            notes = notesInput ? notesInput.value.trim() : '';
            if (!notes) {
                notify('warning', 'Discrepancy Investigation Required', 'Amount discrepancy detected. Document your verified resolution notes before confirming.');
                if (notesInput) notesInput.focus();
                return;
            }
            discrepancyResolved = true;
        }
        try {
            const res = await apiPost({
                action: 'confirm_match',
                bank_row_id: bankRowId,
                payment_id: paymentId,
                notes: notes,
                discrepancy_resolved: discrepancyResolved
            });
            notify('success', 'Match Updated', 'Bank Row #' + bankRowId + ' status: ' + res.status + '. No payment was auto-posted or allocated.');
            await brOpenRowModal(bankRowId);
            await brLoadOverview();
            await brLoadTransactions();
        } catch (err) {
            notify('error', 'Match Failed', err.message);
        }
    };

    window.brSearchPayments = async function (bankRowId) {
        if (!caps.canProcess) return;
        const q = (document.getElementById('brSearchPayInput') || {}).value || '';
        const box = document.getElementById('brSearchPayResults');
        if (!box) return;
        try {
            const hits = await apiGet({ action: 'payment_search', query: q });
            if (!hits.length) {
                box.innerHTML = '<div class="small text-muted">No matching SMS2 payments found.</div>';
                return;
            }
            const rowCentavos = toCentavos(state.rowAmount);
            let foundDiscrepancy = false;
            box.innerHTML = hits.slice(0, 8).map(function (p) {
                const pid = Number(p.payment_id);
                const rid = Number(bankRowId);
                const payCentavos = toCentavos(p.amount);
                const hasDiscrepancy = (rowCentavos !== null && payCentavos !== null)
                    ? (rowCentavos !== payCentavos)
                    : (String(state.rowAmount || '').trim() !== String(p.amount || '').trim());
                if (hasDiscrepancy) {
                    foundDiscrepancy = true;
                }
                const diffCents = (rowCentavos !== null && payCentavos !== null) ? (rowCentavos - payCentavos) : null;
                const badge = hasDiscrepancy
                    ? ' <span class="mgr-status-pill is-danger">Discrepancy' + (diffCents !== null ? ': ' + esc(formatCentavos(diffCents)) : '') + '</span>'
                    : ' <span class="mgr-status-pill is-success">Exact Amount</span>';
                const discFlag = hasDiscrepancy ? 'true' : 'false';
                return '<div class="small border rounded p-2 mb-1 d-flex justify-content-between align-items-center flex-wrap gap-2">'
                    + '<span><strong>#' + pid + '</strong> (' + esc(p.payment_status) + ')' + badge + ' · ' + esc(p.student_number) + ' · <span class="mgr-tabular">' + money(p.amount) + '</span> · ' + esc(p.reference_number || 'N/A') + '</span>'
                    + '<button type="button" class="btn btn-sm btn-outline-primary" onclick="brConfirmMatch(' + rid + ',' + pid + ',' + discFlag + ')">Confirm Match</button>'
                    + '</div>';
            }).join('');

            if (foundDiscrepancy) {
                const wrap = document.getElementById('brDiscrepancyNotesWrap');
                if (wrap) wrap.classList.remove('d-none');
            }
        } catch (err) {
            notify('error', 'Search Error', err.message);
        }
    };

    window.brLinkConcern = async function (bankRowId) {
        if (!caps.canProcess) return;
        const cid = parseInt((document.getElementById('brLinkConcernId') || {}).value || '0', 10);
        if (!cid) {
            notify('warning', 'Concern ID Required', 'Enter an existing Payment Concern ID to link.');
            return;
        }
        try {
            const res = await apiPost({ action: 'link_concern', bank_row_id: bankRowId, concern_id: cid });
            notify('success', 'Concern Linked', 'Linked Concern #' + cid + ' to shared Bank Row #' + bankRowId + ' (' + res.total_linked_concerns + ' total linked).');
            await brOpenRowModal(bankRowId);
            await brLoadTransactions();
        } catch (err) {
            notify('error', 'Link Failed', err.message);
        }
    };

    window.brPromptUnlink = function (bankRowId) {
        if (!caps.canUnlink) return;
        document.getElementById('brReasonAction').value = 'unlink_match';
        document.getElementById('brReasonTargetId').value = String(bankRowId);
        document.getElementById('brReasonModalTitle').textContent = 'Unlink Confirmed Match (Mandatory Reason)';
        document.getElementById('brReasonInput').value = '';
        window.bootstrap.Modal.getOrCreateInstance(document.getElementById('brReasonModal')).show();
    };

    window.brPromptNotApplicable = function (bankRowId) {
        if (!caps.canMarkNotApplicable) return;
        document.getElementById('brReasonAction').value = 'mark_not_applicable';
        document.getElementById('brReasonTargetId').value = String(bankRowId);
        document.getElementById('brReasonModalTitle').textContent = 'Mark Transaction Not Applicable (Mandatory Reason)';
        document.getElementById('brReasonInput').value = '';
        window.bootstrap.Modal.getOrCreateInstance(document.getElementById('brReasonModal')).show();
    };

    window.brPromptReopenStatement = function () {
        if (!caps.canReopen || !state.statementId) return;
        document.getElementById('brReasonAction').value = 'reopen_statement';
        document.getElementById('brReasonTargetId').value = String(state.statementId);
        document.getElementById('brReasonModalTitle').textContent = 'Reopen Completed Statement (Mandatory Reason)';
        document.getElementById('brReasonInput').value = '';
        window.bootstrap.Modal.getOrCreateInstance(document.getElementById('brReasonModal')).show();
    };

    window.brCompleteStatement = async function () {
        if (!caps.canComplete || !state.statementId) return;
        try {
            await apiPost({ action: 'complete_statement', statement_id: state.statementId });
            notify('success', 'Statement Completed', 'Bank Statement #' + state.statementId + ' has been marked Completed.');
            await brLoadOverview();
            setTimeout(function () { window.location.reload(); }, 800);
        } catch (err) {
            notify('error', 'Completion Blocked', err.message);
        }
    };

    window.brSubmitReasonForm = async function (evt) {
        evt.preventDefault();
        const action = document.getElementById('brReasonAction').value;
        const targetId = parseInt(document.getElementById('brReasonTargetId').value, 10);
        const reason = document.getElementById('brReasonInput').value.trim();
        if (!reason) {
            notify('warning', 'Reason Required', 'Please provide a documented reason.');
            return;
        }
        if ((action === 'unlink_match' && !caps.canUnlink)
            || (action === 'mark_not_applicable' && !caps.canMarkNotApplicable)
            || (action === 'reopen_statement' && !caps.canReopen)) {
            return;
        }
        try {
            const payload = { action: action, reason: reason };
            if (action === 'reopen_statement') {
                payload.statement_id = targetId;
            } else {
                payload.bank_row_id = targetId;
            }
            await apiPost(payload);
            window.bootstrap.Modal.getOrCreateInstance(document.getElementById('brReasonModal')).hide();
            notify('success', 'Action Recorded', 'Reconciliation update saved and logged to the audit trail.');
            if (action === 'reopen_statement') {
                await brLoadOverview();
                setTimeout(function () { window.location.reload(); }, 800);
            } else {
                await brOpenRowModal(targetId);
                await brLoadOverview();
                await brLoadTransactions();
            }
        } catch (err) {
            notify('error', 'Action Failed', err.message);
        }
    };

    // Optional Feature #4: Read-Only Client-Side CSV Export of Filtered Unmatched / Exception Rows
    async function exportExceptionsCsv() {
        const btn = document.getElementById('brExportExceptionsBtn');
        if (!API_URL) return;
        const origHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="ti ti-loader me-1" aria-hidden="true"></i>Exporting...';
        }
        try {
            const selectedStatus = (document.getElementById('brFilterStatus') || {}).value || '';
            const queryText = (document.getElementById('brFilterSearch') || {}).value || '';
            const nearDupOnly = (document.getElementById('brFilterNearDup') || {}).checked ? '1' : '0';
            const exceptionStatuses = (selectedStatus === 'Unmatched' || selectedStatus === 'Exception' || selectedStatus === 'Discrepancy')
                ? [selectedStatus]
                : ['Exception', 'Unmatched', 'Discrepancy'];

            const rowMap = new Map();
            for (const st of exceptionStatuses) {
                let pageNum = 1;
                let fetchedForStatus = 0;
                while (pageNum <= 10) {
                    const params = {
                        action: 'transactions',
                        status: st,
                        q: queryText,
                        near_duplicate_only: nearDupOnly,
                        page: String(pageNum),
                        page_size: '250'
                    };
                    if (state.statementId) {
                        params.statement_id = String(state.statementId);
                    }
                    const res = await apiGet(params);
                    const items = Array.isArray(res.items) ? res.items : [];
                    items.forEach(function (item) {
                        rowMap.set(Number(item.id), item);
                    });
                    fetchedForStatus += items.length;
                    const totalForStatus = Number(res.total || 0);
                    if (items.length === 0 || fetchedForStatus >= totalForStatus) {
                        break;
                    }
                    pageNum++;
                }
            }

            const rows = Array.from(rowMap.values()).sort(function (a, b) {
                return Number(b.id) - Number(a.id);
            });

            if (rows.length === 0) {
                notify('info', 'No Exceptions to Export', 'No Unmatched, Exception, or Discrepancy rows match the current filter.');
                return;
            }

            const headers = [
                'Row ID',
                'Statement',
                'Transaction Date',
                'Transaction Time',
                'Reference Number',
                'Description',
                'Amount (PHP)',
                'Status',
                'Near Duplicate',
                'Discrepancy Amount',
                'Exception Type',
                'Exception Status',
                'Linked Concerns'
            ];

            const lines = [headers.map(csvSafeCell).join(',')];
            rows.forEach(function (r) {
                lines.push([
                    r.id,
                    r.filename || '',
                    r.transaction_date || '',
                    r.transaction_time || '',
                    r.reference_number || '',
                    r.description || '',
                    r.amount || '',
                    r.status || '',
                    Number(r.is_near_duplicate) === 1 ? 'Yes' : 'No',
                    r.discrepancy_amount || '',
                    r.exception_type || '',
                    r.exception_status || '',
                    r.linked_concern_count || 0
                ].map(csvSafeCell).join(','));
            });

            const now = new Date();
            const dateStamp = String(now.getFullYear())
                + String(now.getMonth() + 1).padStart(2, '0')
                + String(now.getDate()).padStart(2, '0');
            const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.download = 'aub-recon-exceptions-' + dateStamp + '.csv';
            document.body.appendChild(anchor);
            anchor.click();
            document.body.removeChild(anchor);
            setTimeout(function () { URL.revokeObjectURL(url); }, 1000);

            notify('success', 'Exceptions CSV Exported', 'Downloaded ' + rows.length + ' filtered Unmatched/Exception row(s) for AUB follow-up.');
        } catch (err) {
            notify('error', 'Export Failed', err.message);
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = origHtml;
            }
        }
    }

    // Bind Pagination, Search & Read-Only CSV Export Controls
    const prevBtn = document.getElementById('brPagePrev');
    if (prevBtn) {
        prevBtn.addEventListener('click', function () {
            if (state.page > 1) {
                brLoadTransactions(state.page - 1);
            }
        });
    }
    const nextBtn = document.getElementById('brPageNext');
    if (nextBtn) {
        nextBtn.addEventListener('click', function () {
            if (state.page < state.totalPages) {
                brLoadTransactions(state.page + 1);
            }
        });
    }
    const searchInput = document.getElementById('brFilterSearch');
    if (searchInput) {
        searchInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                brLoadTransactions(1);
            }
        });
        searchInput.addEventListener('search', function () {
            brLoadTransactions(1);
        });
    }
    const exportBtn = document.getElementById('brExportExceptionsBtn');
    if (exportBtn) {
        exportBtn.addEventListener('click', exportExceptionsCsv);
    }

    // Hydrate initial paginated dataset & controls on page load
    if (API_URL && document.getElementById('brTxTableBody')) {
        brLoadTransactions(1);
    }
})();
