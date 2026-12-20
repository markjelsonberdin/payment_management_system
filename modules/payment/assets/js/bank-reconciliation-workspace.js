/**
 * Phase 3C: Bank Reconciliation Workspace Frontend Controller
 * Reuses smsPopup and SMS2MoneyFormat (zero inline alert banners, zero float formatting).
 */
(function () {
    'use strict';

    const cfg = window.SMS2_BANK_RECON || {};
    const API_URL = cfg.apiUrl || '';
    const IMPORT_URL = cfg.importUrl || '';
    const CSRF = cfg.csrfToken || '';

    let activeStatementId = null;
    let activeRowId = null;
    let currentPage = 1;

    function notify(type, title, message) {
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            window.smsPopup.notify(type, title, message);
        }
    }

    function money(val) {
        if (val === null || val === undefined || val === '') return '₱0.00';
        if (window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.format === 'function') {
            return window.SMS2MoneyFormat.format(val);
        }
        return '₱' + String(val);
    }

    function esc(str) {
        return String(str === null || str === undefined ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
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
    if (uploadForm && IMPORT_URL) {
        uploadForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const btn = document.getElementById('btnUpload');
            const orig = btn.innerHTML;
            btn.innerHTML = '<i class="ti ti-loader me-2"></i> Importing...';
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
        activeStatementId = statementId || null;
        currentPage = 1;
        await brLoadOverview();
        await brLoadTransactions();
    };

    window.brLoadOverview = async function () {
        const strip = document.getElementById('brStatementOverview');
        if (!strip) return;
        if (!activeStatementId) {
            strip.classList.add('d-none');
            return;
        }
        try {
            const data = await apiGet({ action: 'statement_overview', statement_id: String(activeStatementId) });
            const st = data.statement;
            const c = data.counts;
            strip.classList.remove('d-none');
            document.getElementById('brOvTitle').textContent = 'Statement #' + st.id + ' — ' + st.filename;
            document.getElementById('brOvStatus').textContent = st.status;
            document.getElementById('brOvCounts').innerHTML =
                '<span class="badge bg-secondary me-1">Total: ' + c.total + '</span>'
                + '<span class="badge bg-success me-1">Matched: ' + c.matched + '</span>'
                + '<span class="badge bg-info text-dark me-1">Suggested: ' + c.suggested + '</span>'
                + '<span class="badge bg-warning text-dark me-1">Exceptions: ' + c.open_exceptions + '</span>'
                + '<span class="badge bg-danger me-1">Discrepancies: ' + c.unresolved_discrepancies + '</span>'
                + '<span class="badge bg-light text-dark border me-1">Not Applicable: ' + c.not_applicable + '</span>';

            const btnComplete = document.getElementById('brBtnComplete');
            const btnReopen = document.getElementById('brBtnReopen');
            if (btnComplete) {
                btnComplete.disabled = !data.can_complete;
                btnComplete.classList.toggle('d-none', st.status === 'Completed');
            }
            if (btnReopen) {
                btnReopen.classList.toggle('d-none', st.status !== 'Completed');
            }
        } catch (err) {
            notify('error', 'Overview Error', err.message);
        }
    };

    window.brLoadTransactions = async function (page) {
        if (page) currentPage = page;
        const tbody = document.getElementById('brTxTableBody');
        if (!tbody) return;
        const params = {
            action: 'transactions',
            page: String(currentPage),
            page_size: '25',
            status: (document.getElementById('brFilterStatus') || {}).value || '',
            q: (document.getElementById('brFilterSearch') || {}).value || '',
            near_duplicate_only: (document.getElementById('brFilterNearDup') || {}).checked ? '1' : '0'
        };
        if (activeStatementId) params.statement_id = String(activeStatementId);

        try {
            const data = await apiGet(params);
            if (!data.items || data.items.length === 0) {
                tbody.innerHTML = '<tr><td colspan="8" class="payment-table-empty">No bank transactions match the selected filter.</td></tr>';
                return;
            }
            tbody.innerHTML = data.items.map(function (r) {
                const badges = [];
                if (Number(r.is_near_duplicate) === 1) badges.push('<span class="badge bg-warning text-dark ms-1">Near-Dup</span>');
                if (Number(r.has_amount_discrepancy) === 1 && !r.discrepancy_resolved_at) badges.push('<span class="badge bg-danger ms-1">Discrepancy</span>');
                const linked = r.matched_payment_id
                    ? '<span class="payment-table-primary">Payment #' + r.matched_payment_id + '</span><small class="payment-table-secondary">' + esc(r.match_target_type || '') + '</small>'
                    : (Number(r.linked_concern_count) > 0 ? '<span class="badge bg-info-subtle text-info-emphasis">' + r.linked_concern_count + ' Concern(s)</span>' : '<span class="text-muted small">Unlinked</span>');
                return '<tr>'
                    + '<td class="ps-4 fw-bold">#' + r.id + '</td>'
                    + '<td>' + esc(r.filename) + '</td>'
                    + '<td><span class="payment-table-primary">' + esc(r.reference_number || '') + '</span>' + badges.join('') + '<small class="payment-table-secondary d-block text-truncate" style="max-width:220px;">' + esc(r.description || '') + '</small></td>'
                    + '<td class="payment-table-money">' + money(r.amount) + '</td>'
                    + '<td>' + esc(r.transaction_date) + '</td>'
                    + '<td><span class="badge bg-light text-dark border">' + esc(r.status) + '</span></td>'
                    + '<td>' + linked + '</td>'
                    + '<td class="text-end pe-4"><button type="button" class="btn btn-sm btn-outline-primary" onclick="brOpenRowModal(' + r.id + ')">Review</button></td>'
                    + '</tr>';
            }).join('');
        } catch (err) {
            notify('error', 'Load Error', err.message);
        }
    };

    // Row Review Modal (Candidates, Confirm/Unlink, Exception Investigation, Not Applicable, Link Concern, Audit)
    window.brOpenRowModal = async function (bankRowId) {
        activeRowId = bankRowId;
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
            const events = detail.audit_events || [];

            const candHtml = candidates.length === 0
                ? '<p class="small text-muted mb-2">No automatic payment candidates found. Use Payment Search below to investigate.</p>'
                : candidates.map(function (c) {
                    const discTag = c.has_amount_discrepancy
                        ? ' <span class="badge bg-danger">Diff: ' + money(c.discrepancy_amount) + '</span>'
                        : ' <span class="badge bg-success">Exact Amount</span>';
                    return '<div class="border rounded p-2 mb-2 bg-white d-flex justify-content-between align-items-center flex-wrap gap-2">'
                        + '<div class="small"><strong>Payment #' + c.payment_id + '</strong> (' + esc(c.target_type) + ' · ' + esc(c.payment_status) + ')' + discTag
                        + '<br>Student: ' + esc(c.student_name) + ' (' + esc(c.student_number) + ') · Ref: ' + esc(c.reference_number || 'N/A') + ' · ' + money(c.amount) + ' · ' + esc(c.payment_date) + '</div>'
                        + (row.matched_payment_id ? '' : '<button type="button" class="btn btn-sm btn-primary" onclick="brConfirmMatch(' + row.id + ',' + c.payment_id + ',' + (c.has_amount_discrepancy ? 'true' : 'false') + ')">Confirm Match</button>')
                        + '</div>';
                }).join('');

            const unlinkBtn = row.matched_payment_id
                ? '<button type="button" class="btn btn-sm btn-outline-danger" onclick="brPromptUnlink(' + row.id + ')">Unlink Confirmed Match</button>'
                : '';
            const naBtn = (!row.matched_payment_id && row.status !== 'Not Applicable')
                ? '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="brPromptNotApplicable(' + row.id + ')">Mark Not Applicable</button>'
                : '';

            body.innerHTML =
                '<div class="border rounded p-3 bg-white mb-3">'
                + '<div class="d-flex justify-content-between flex-wrap gap-2 mb-2">'
                + '<div><strong>Bank Row #' + row.id + '</strong> · Ref: <code>' + esc(row.reference_number) + '</code> · <strong>' + money(row.amount) + '</strong></div>'
                + '<div><span class="badge bg-primary">' + esc(row.status) + '</span></div>'
                + '</div>'
                + '<div class="small text-muted">Date/Time: ' + esc(row.transaction_date) + ' ' + esc(row.transaction_time || '') + ' · Statement: ' + esc(row.filename) + '</div>'
                + '<div class="small mt-1"><strong>Description:</strong> ' + esc(row.description || 'N/A') + '</div>'
                + (Number(row.is_near_duplicate) === 1 ? '<div class="small text-warning-emphasis fw-bold mt-1">' + esc(row.near_duplicate_notes || 'Near-duplicate flagged') + '</div>' : '')
                + (row.not_applicable_reason ? '<div class="small text-secondary mt-1"><strong>Not Applicable Reason:</strong> ' + esc(row.not_applicable_reason) + '</div>' : '')
                + '<div class="mt-2 d-flex flex-wrap gap-2">' + unlinkBtn + naBtn + '</div>'
                + '</div>'
                + '<h6 class="fw-bold small text-uppercase text-muted">Matching Candidates (Official &amp; Pending Payments)</h6>'
                + candHtml
                + '<div class="border rounded p-3 bg-white mt-3">'
                + '<h6 class="fw-bold small text-uppercase text-muted">Exception Investigation &amp; Shared Concern Linking</h6>'
                + '<div class="row g-2 mb-2">'
                + '<div class="col-md-8"><input type="text" id="brSearchPayInput" class="form-control form-control-sm" placeholder="Search SMS2 payment by student number, name, or reference"></div>'
                + '<div class="col-md-4"><button type="button" class="btn btn-sm btn-outline-primary w-100" onclick="brSearchPayments(' + row.id + ')">Search Payments</button></div>'
                + '</div>'
                + '<div id="brSearchPayResults" class="mb-2"></div>'
                + '<div class="row g-2">'
                + '<div class="col-md-8"><input type="number" min="1" id="brLinkConcernId" class="form-control form-control-sm" placeholder="Existing Payment Concern ID to link (1 bank row supports multiple concerns)"></div>'
                + '<div class="col-md-4"><button type="button" class="btn btn-sm btn-outline-dark w-100" onclick="brLinkConcern(' + row.id + ')">Link Concern</button></div>'
                + '</div>'
                + '<div class="small text-muted mt-2">Linked Concerns (' + concerns.length + '): ' + (concerns.length ? concerns.map(function (x) { return '#' + x.concern_id; }).join(', ') : 'None') + '</div>'
                + '</div>'
                + '<details class="mt-3"><summary class="small fw-bold text-muted">Append-Only Audit Trail (' + events.length + ')</summary>'
                + '<ul class="list-unstyled small bg-white border rounded p-2 mt-1 mb-0">'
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

    window.brConfirmMatch = async function (bankRowId, paymentId, hasDiscrepancy) {
        let notes = '';
        let discrepancyResolved = false;
        if (hasDiscrepancy) {
            const notesInput = document.getElementById('brDiscrepancyNotes');
            notes = notesInput ? notesInput.value.trim() : '';
            if (!notes) {
                notify('warning', 'Discrepancy Investigation Required', 'Amount discrepancy detected. Document your verified resolution notes before confirming.');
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
        const q = (document.getElementById('brSearchPayInput') || {}).value || '';
        const box = document.getElementById('brSearchPayResults');
        if (!box) return;
        try {
            const hits = await apiGet({ action: 'payment_search', query: q });
            if (!hits.length) {
                box.innerHTML = '<div class="small text-muted">No matching SMS2 payments found.</div>';
                return;
            }
            box.innerHTML = hits.slice(0, 8).map(function (p) {
                return '<div class="small border rounded p-2 mb-1 d-flex justify-content-between align-items-center">'
                    + '<span><strong>#' + p.payment_id + '</strong> (' + esc(p.payment_status) + ') · ' + esc(p.student_number) + ' · ' + money(p.amount) + ' · ' + esc(p.reference_number || 'N/A') + '</span>'
                    + '<button type="button" class="btn btn-xs btn-sm btn-outline-primary" onclick="brConfirmMatch(' + bankRowId + ',' + p.payment_id + ',false)">Confirm Match</button>'
                    + '</div>';
            }).join('');
        } catch (err) {
            notify('error', 'Search Error', err.message);
        }
    };

    window.brLinkConcern = async function (bankRowId) {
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
        document.getElementById('brReasonAction').value = 'unlink_match';
        document.getElementById('brReasonTargetId').value = String(bankRowId);
        document.getElementById('brReasonModalTitle').textContent = 'Unlink Confirmed Match (Mandatory Reason)';
        document.getElementById('brReasonInput').value = '';
        window.bootstrap.Modal.getOrCreateInstance(document.getElementById('brReasonModal')).show();
    };

    window.brPromptNotApplicable = function (bankRowId) {
        document.getElementById('brReasonAction').value = 'mark_not_applicable';
        document.getElementById('brReasonTargetId').value = String(bankRowId);
        document.getElementById('brReasonModalTitle').textContent = 'Mark Transaction Not Applicable (Mandatory Reason)';
        document.getElementById('brReasonInput').value = '';
        window.bootstrap.Modal.getOrCreateInstance(document.getElementById('brReasonModal')).show();
    };

    window.brPromptReopenStatement = function () {
        if (!activeStatementId) return;
        document.getElementById('brReasonAction').value = 'reopen_statement';
        document.getElementById('brReasonTargetId').value = String(activeStatementId);
        document.getElementById('brReasonModalTitle').textContent = 'Reopen Completed Statement (Mandatory Reason)';
        document.getElementById('brReasonInput').value = '';
        window.bootstrap.Modal.getOrCreateInstance(document.getElementById('brReasonModal')).show();
    };

    window.brCompleteStatement = async function () {
        if (!activeStatementId) return;
        try {
            await apiPost({ action: 'complete_statement', statement_id: activeStatementId });
            notify('success', 'Statement Completed', 'Bank Statement #' + activeStatementId + ' has been marked Completed.');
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
})();
