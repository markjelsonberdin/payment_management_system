(function () {
    'use strict';

    const root = document.getElementById('cashierCreditRefundsApp');
    if (!root) {
        return;
    }

    const apiUrl = root.dataset.creditApi || '';
    const csrf = root.dataset.csrf || '';
    const moneyFmt = window.SMS2MoneyFormat || null;
    const popup = window.smsPopup || null;

    const searchInput = document.getElementById('cashCreditSearch');
    const searchBtn = document.getElementById('btnCashCreditSearch');
    const resultsEl = document.getElementById('cashCreditStudentResults');
    const form = document.getElementById('cashCreditRefundForm');
    const studentIdInput = document.getElementById('cashCreditStudentId');
    const selectedCard = document.getElementById('cashCreditSelectedCard');
    const amountInput = document.getElementById('cashCreditAmount');
    const refInput = document.getElementById('cashCreditRef');
    const reasonInput = document.getElementById('cashCreditReason');
    const submitBtn = document.getElementById('btnCashCreditSubmit');
    const listEl = document.getElementById('cashCreditRefundList');
    const refreshBtn = document.getElementById('btnCashCreditRefresh');
    const tabBtn = document.getElementById('btnTabCreditRefunds');

    let loadedOnce = false;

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

    function statusBadge(status) {
        const map = {
            PendingManagerReview: '<span class="mgr-status-pill is-warning">Pending Manager</span>',
            Approved: '<span class="mgr-status-pill is-info">Approved · Ready to Payout</span>',
            Executed: '<span class="mgr-status-pill is-success">Refund Executed</span>',
            Rejected: '<span class="mgr-status-pill is-danger">Rejected</span>',
        };
        return map[status] || '<span class="mgr-status-pill">' + esc(status) + '</span>';
    }

    async function searchStudents() {
        const q = searchInput ? searchInput.value.trim() : '';
        resultsEl.innerHTML = '<span class="text-muted">Searching students with Student Credit…</span>';
        try {
            const res = await fetch(apiUrl + '?action=search_students&q=' + encodeURIComponent(q), { credentials: 'same-origin' });
            const json = await res.json();
            if (!res.ok || !json.ok) {
                throw new Error(json.error || 'Search failed.');
            }
            const students = json.students || [];
            if (!students.length) {
                resultsEl.innerHTML = '<div class="text-muted">No students with available Student Credit matched your search.</div>';
                return;
            }
            resultsEl.innerHTML = '<div class="list-group list-group-flush border rounded">'
                + students.map(function (s) {
                    return '<button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2 js-cash-pick-student" data-student-id="' + esc(s.student_id) + '">'
                        + '<div><div class="fw-semibold">' + esc(s.full_name) + '</div><div class="small text-muted mgr-tabular">' + esc(s.student_number) + ' · ' + esc(s.course) + '</div></div>'
                        + '<div class="text-end"><div class="fw-bold text-success mgr-tabular">' + esc(fmtPeso(s.reservable_credit)) + '</div><div class="small text-muted">Available for refund</div></div>'
                        + '</button>';
                }).join('')
                + '</div>';
        } catch (err) {
            resultsEl.innerHTML = '<div class="text-danger">' + esc(err.message || 'Search failed.') + '</div>';
        }
    }

    async function selectStudent(studentId) {
        try {
            const res = await fetch(apiUrl + '?action=student_summary&student_id=' + encodeURIComponent(studentId), { credentials: 'same-origin' });
            const json = await res.json();
            if (!res.ok || !json.ok || !json.summary) {
                throw new Error(json.error || 'Unable to load student credit details.');
            }
            const s = json.summary;
            studentIdInput.value = String(s.student_id);
            selectedCard.innerHTML = '<div class="d-flex justify-content-between align-items-start gap-2">'
                + '<div><strong>' + esc(s.full_name) + '</strong><div class="text-muted mgr-tabular">' + esc(s.student_number) + ' · ' + esc(s.course) + '</div></div>'
                + '<div class="text-end"><div class="text-muted">Refundable Credit</div><strong class="text-success mgr-tabular">' + esc(fmtPeso(s.reservable_credit)) + '</strong></div>'
                + '</div>';
            form.classList.remove('d-none');
        } catch (err) {
            notify('error', 'Lookup Failed', err.message || 'Unable to load student credit summary.');
        }
    }

    async function loadRefunds() {
        listEl.innerHTML = '<p class="small text-muted mb-0">Loading credit refund requests…</p>';
        try {
            const res = await fetch(apiUrl + '?action=list&type=CREDIT_REFUND', { credentials: 'same-origin' });
            const json = await res.json();
            if (!res.ok || !json.ok) {
                throw new Error(json.error || 'Unable to load refund requests.');
            }
            if (json.schema_ready === false) {
                listEl.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-database-off" aria-hidden="true"></i></span><h3>Schema Setup Pending</h3><p>Import <code>stage_c_student_credit_requests_additive.sql</code> into Payment DB to enable Student Credit Refunds.</p></div>';
                return;
            }
            const rows = json.requests || [];
            if (!rows.length) {
                listEl.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-cash-banknote" aria-hidden="true"></i></span><h3>No credit refund requests yet</h3><p>Search a student with Student Credit on the left to request a cash refund.</p></div>';
                return;
            }
            listEl.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>#</th><th>Student</th><th class="text-end">Amount</th><th>Status</th><th>Action / Payout Reference</th></tr></thead><tbody>'
                + rows.map(function (r) {
                    let actionHtml = '<span class="small text-muted">' + esc(r.decision_remarks || 'Awaiting Manager decision') + '</span>';
                    if (r.status === 'Approved') {
                        actionHtml = '<div class="d-flex flex-column gap-1">'
                            + '<input type="text" class="form-control form-control-sm js-cash-exec-ref" data-id="' + esc(r.request_id) + '" maxlength="120" placeholder="Cash voucher / slip #…">'
                            + '<button type="button" class="btn btn-success btn-sm js-cash-exec-refund" data-id="' + esc(r.request_id) + '" data-amount="' + esc(r.amount) + '" data-student="' + esc(r.full_name) + '"><i class="ti ti-cash-banknote" aria-hidden="true"></i><span>Execute Cash Refund</span></button>'
                            + '</div>';
                    } else if (r.status === 'Executed') {
                        actionHtml = '<span class="small text-success fw-semibold">Disbursed · Slip: ' + esc(r.execution_reference || 'Recorded') + '</span>';
                    }
                    return '<tr>'
                        + '<td class="fw-semibold">#' + esc(r.request_id) + '</td>'
                        + '<td><div class="fw-semibold">' + esc(r.full_name) + '</div><div class="small text-muted mgr-tabular">' + esc(r.student_number) + ' · Ref: ' + esc(r.reference_number) + '</div></td>'
                        + '<td class="text-end fw-bold mgr-tabular">' + esc(fmtPeso(r.amount)) + '</td>'
                        + '<td>' + statusBadge(r.status) + '</td>'
                        + '<td style="min-width:210px;">' + actionHtml + '</td>'
                        + '</tr>';
                }).join('')
                + '</tbody></table></div>';
        } catch (err) {
            listEl.innerHTML = '<p class="small text-danger mb-0">' + esc(err.message || 'Unable to load refund requests.') + '</p>';
        }
    }

    searchBtn?.addEventListener('click', searchStudents);
    searchInput?.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            searchStudents();
        }
    });
    resultsEl?.addEventListener('click', function (e) {
        const btn = e.target.closest('.js-cash-pick-student');
        if (btn) {
            selectStudent(btn.dataset.studentId || '');
        }
    });
    refreshBtn?.addEventListener('click', function () {
        loadRefunds();
        searchStudents();
    });

    form?.addEventListener('submit', async function (e) {
        e.preventDefault();
        const studentId = Number(studentIdInput.value || 0);
        const amount = amountInput.value.trim();
        const referenceNumber = refInput.value.trim();
        const reason = reasonInput.value.trim();

        const cents = moneyFmt && typeof moneyFmt.toCentavos === 'function' ? moneyFmt.toCentavos(amount) : null;
        if (cents === null || cents <= 0n) {
            notify('warning', 'Invalid Amount', 'Enter a valid positive peso amount (e.g. 400.00).');
            amountInput.focus();
            return;
        }
        if (!studentId) {
            notify('warning', 'Student Required', 'Select a student with available credit.');
            return;
        }

        const ok = popup && typeof popup.confirm === 'function'
            ? await popup.confirm({
                title: 'Submit Cash Refund Request',
                message: 'Submit request to refund ' + fmtPeso(amount) + ' in cash? Accounting Manager approval is required before disbursing funds.',
                actionLabel: 'Submit to Manager',
                tone: 'primary',
            })
            : true;
        if (!ok) {
            return;
        }

        submitBtn.disabled = true;
        try {
            const res = await fetch(apiUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({
                    action: 'submit_refund',
                    student_id: studentId,
                    amount: amount,
                    reference_number: referenceNumber,
                    reason: reason,
                    idempotency_key: 'cash-credit-ref-' + studentId + '-' + Date.now(),
                }),
            });
            const json = await res.json();
            if (!res.ok || !json.ok) {
                throw new Error(json.error || 'Submission failed.');
            }
            notify('success', 'Refund Requested', 'Credit Refund #' + json.request.request_id + ' sent to Accounting Manager for approval.');
            amountInput.value = '';
            refInput.value = '';
            reasonInput.value = '';
            await selectStudent(studentId);
            await loadRefunds();
        } catch (err) {
            notify('error', 'Submission Failed', err.message || 'Unable to submit refund request.');
        } finally {
            submitBtn.disabled = false;
        }
    });

    listEl?.addEventListener('click', async function (e) {
        const btn = e.target.closest('.js-cash-exec-refund');
        if (!btn) {
            return;
        }
        const id = Number(btn.dataset.id || 0);
        const amount = btn.dataset.amount || '0.00';
        const student = btn.dataset.student || 'Student';
        const refEl = listEl.querySelector('.js-cash-exec-ref[data-id="' + id + '"]');
        const execRef = refEl ? refEl.value.trim() : '';

        if (!execRef) {
            notify('warning', 'Disbursement Slip Required', 'Enter the cash voucher or refund slip reference before executing payout.');
            if (refEl) refEl.focus();
            return;
        }

        const ok = popup && typeof popup.confirm === 'function'
            ? await popup.confirm({
                title: 'Confirm Cash Refund Payout',
                message: 'Record physical disbursement of ' + fmtPeso(amount) + ' to ' + student + ' (Slip: ' + execRef + ')? This posts an immutable CREDIT_REFUND entry.',
                actionLabel: 'Confirm Payout',
                tone: 'primary',
            })
            : true;
        if (!ok) {
            return;
        }

        btn.disabled = true;
        try {
            const res = await fetch(apiUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({
                    action: 'execute_refund',
                    request_id: id,
                    execution_reference: execRef,
                }),
            });
            const json = await res.json();
            if (!res.ok || !json.ok) {
                throw new Error(json.error || 'Execution failed.');
            }
            notify('success', 'Cash Refund Recorded', 'Credit Refund #' + id + ' executed and posted to Student Credit Ledger.');
            loadRefunds();
            searchStudents();
        } catch (err) {
            notify('error', 'Execution Failed', err.message || 'Unable to execute refund.');
            btn.disabled = false;
        }
    });

    function initIfNeeded() {
        if (loadedOnce) {
            return;
        }
        loadedOnce = true;
        searchStudents();
        loadRefunds();
    }

    if (tabBtn) {
        tabBtn.addEventListener('shown.bs.tab', initIfNeeded);
        if (tabBtn.classList.contains('active')) {
            initIfNeeded();
        }
    }
})();
