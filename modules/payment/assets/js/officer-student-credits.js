(function () {
    'use strict';

    const root = document.getElementById('officerStudentCreditsApp');
    if (!root) {
        return;
    }

    const apiUrl = root.dataset.creditApi || '';
    const csrf = root.dataset.csrf || '';
    const moneyFmt = window.SMS2MoneyFormat || null;
    const popup = window.smsPopup || null;

    const searchInput = document.getElementById('offCreditSearch');
    const searchBtn = document.getElementById('btnOffCreditSearch');
    const resultsEl = document.getElementById('offCreditStudentResults');
    const form = document.getElementById('offCreditApplyForm');
    const studentIdInput = document.getElementById('offCreditStudentId');
    const selectedCard = document.getElementById('offCreditSelectedCard');
    const itemSelect = document.getElementById('offCreditTargetItem');
    const amountInput = document.getElementById('offCreditAmount');
    const refInput = document.getElementById('offCreditRef');
    const reasonInput = document.getElementById('offCreditReason');
    const submitBtn = document.getElementById('btnOffCreditSubmit');
    const listEl = document.getElementById('offCreditRequestsList');
    const refreshBtn = document.getElementById('btnOffCreditRefresh');
    const tabBtn = document.getElementById('btnTabStudentCredits');

    let loadedOnce = false;
    let pendingIdempotencyKey = null;
    let pendingIdempotencySignature = '';

    function generateIdempotencyKey(studentId, billingItemId) {
        const rand = (window.crypto && typeof window.crypto.randomUUID === 'function')
            ? window.crypto.randomUUID()
            : (String(Math.floor(Math.random() * 1e9)) + '-' + String(Math.floor(Math.random() * 1e9)));
        return 'off-credit-' + studentId + '-' + billingItemId + '-' + rand;
    }

    function resolveIdempotencyKey(studentId, billingId, billingItemId, amount, referenceNumber, reason) {
        const signature = [studentId, billingId, billingItemId, amount, referenceNumber, reason].join('|');
        if (!pendingIdempotencyKey || pendingIdempotencySignature !== signature) {
            pendingIdempotencySignature = signature;
            pendingIdempotencyKey = generateIdempotencyKey(studentId, billingItemId);
        }
        return pendingIdempotencyKey;
    }

    function resetIdempotencyKey() {
        pendingIdempotencyKey = null;
        pendingIdempotencySignature = '';
    }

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
            Approved: '<span class="mgr-status-pill is-info">Approved</span>',
            Executed: '<span class="mgr-status-pill is-success">Approved &amp; Posted</span>',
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
                    return '<button type="button" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2 js-off-pick-student" data-student-id="' + esc(s.student_id) + '">'
                        + '<div><div class="fw-semibold">' + esc(s.full_name) + '</div><div class="small text-muted mgr-tabular">' + esc(s.student_number) + ' · ' + esc(s.course) + '</div></div>'
                        + '<div class="text-end"><div class="fw-bold text-success mgr-tabular">' + esc(fmtPeso(s.reservable_credit)) + '</div><div class="small text-muted">Available to apply</div></div>'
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
                + '<div class="text-end"><div class="text-muted">Unreserved Credit</div><strong class="text-success mgr-tabular">' + esc(fmtPeso(s.reservable_credit)) + '</strong></div>'
                + '</div>';

            const items = s.unpaid_items || [];
            if (!items.length) {
                itemSelect.innerHTML = '<option value="">No unpaid billing items found</option>';
                submitBtn.disabled = true;
            } else {
                itemSelect.innerHTML = items.map(function (it) {
                    return '<option value="' + esc(it.billing_id) + ':' + esc(it.billing_item_id) + '" data-max="' + esc(it.outstanding) + '">'
                        + esc(it.fee_name) + ' (' + esc(it.academic_year) + ' ' + esc(it.semester) + ') — Bal: ' + esc(fmtPeso(it.outstanding))
                        + '</option>';
                }).join('');
                submitBtn.disabled = false;
            }
            form.classList.remove('d-none');
            resetIdempotencyKey();
        } catch (err) {
            notify('error', 'Lookup Failed', err.message || 'Unable to load student credit summary.');
        }
    }

    async function loadRequests() {
        listEl.innerHTML = '<p class="small text-muted mb-0">Loading credit application requests…</p>';
        try {
            const res = await fetch(apiUrl + '?action=list&type=CREDIT_APPLICATION', { credentials: 'same-origin' });
            const json = await res.json();
            if (!res.ok || !json.ok) {
                throw new Error(json.error || 'Unable to load requests.');
            }
            if (json.schema_ready === false) {
                listEl.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-database-off" aria-hidden="true"></i></span><h3>Schema Setup Pending</h3><p>Import <code>stage_c_student_credit_requests_additive.sql</code> into Payment DB to enable Student Credit Applications.</p></div>';
                return;
            }
            const rows = json.requests || [];
            if (!rows.length) {
                listEl.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-wallet" aria-hidden="true"></i></span><h3>No credit applications yet</h3><p>Search a student with Student Credit on the left to submit a credit application request.</p></div>';
                return;
            }
            listEl.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>#</th><th>Student</th><th>Target Fee</th><th class="text-end">Amount</th><th>Status</th><th>Manager Remarks</th></tr></thead><tbody>'
                + rows.map(function (r) {
                    return '<tr>'
                        + '<td class="fw-semibold">#' + esc(r.request_id) + '</td>'
                        + '<td><div class="fw-semibold">' + esc(r.full_name) + '</div><div class="small text-muted mgr-tabular">' + esc(r.student_number) + '</div></td>'
                        + '<td><div class="small fw-semibold">' + esc(r.target_fee_name || 'Fee Item') + '</div><div class="small text-muted">Ref: ' + esc(r.reference_number) + '</div></td>'
                        + '<td class="text-end fw-bold mgr-tabular">' + esc(fmtPeso(r.amount)) + '</td>'
                        + '<td>' + statusBadge(r.status) + '</td>'
                        + '<td class="small text-muted">' + esc(r.decision_remarks || 'Awaiting review') + '</td>'
                        + '</tr>';
                }).join('')
                + '</tbody></table></div>';
        } catch (err) {
            listEl.innerHTML = '<p class="small text-danger mb-0">' + esc(err.message || 'Unable to load requests.') + '</p>';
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
        const btn = e.target.closest('.js-off-pick-student');
        if (btn) {
            selectStudent(btn.dataset.studentId || '');
        }
    });
    refreshBtn?.addEventListener('click', function () {
        loadRequests();
        searchStudents();
    });

    [itemSelect, amountInput, refInput, reasonInput].forEach(function (el) {
        if (!el) {
            return;
        }
        el.addEventListener('input', resetIdempotencyKey);
        el.addEventListener('change', resetIdempotencyKey);
    });

    form?.addEventListener('submit', async function (e) {
        e.preventDefault();
        const studentId = Number(studentIdInput.value || 0);
        const targetParts = String(itemSelect.value || '').split(':');
        const billingId = Number(targetParts[0] || 0);
        const billingItemId = Number(targetParts[1] || 0);
        const amount = amountInput.value.trim();
        const referenceNumber = refInput.value.trim();
        const reason = reasonInput.value.trim();

        const cents = moneyFmt && typeof moneyFmt.toCentavos === 'function' ? moneyFmt.toCentavos(amount) : null;
        if (cents === null || cents <= 0n) {
            notify('warning', 'Invalid Amount', 'Enter a valid positive peso amount (e.g. 500.00).');
            amountInput.focus();
            return;
        }
        if (!studentId || !billingId || !billingItemId) {
            notify('warning', 'Target Required', 'Select a student and an unpaid billing item.');
            return;
        }

        const ok = popup && typeof popup.confirm === 'function'
            ? await popup.confirm({
                title: 'Submit Credit Application',
                message: 'Submit request to apply ' + fmtPeso(amount) + ' Student Credit toward the selected unpaid fee? Accounting Manager approval is required before posting.',
                actionLabel: 'Submit to Manager',
                tone: 'primary',
            })
            : true;
        if (!ok) {
            return;
        }

        const idempotencyKey = resolveIdempotencyKey(studentId, billingId, billingItemId, amount, referenceNumber, reason);
        submitBtn.disabled = true;
        try {
            const res = await fetch(apiUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({
                    action: 'submit_application',
                    student_id: studentId,
                    billing_id: billingId,
                    billing_item_id: billingItemId,
                    amount: amount,
                    reference_number: referenceNumber,
                    reason: reason,
                    idempotency_key: idempotencyKey,
                }),
            });
            const json = await res.json();
            if (!res.ok || !json.ok) {
                throw new Error(json.error || 'Submission failed.');
            }
            resetIdempotencyKey();
            notify('success', 'Request Submitted', 'Credit Application #' + json.request.request_id + ' sent to Accounting Manager for approval.');
            amountInput.value = '';
            refInput.value = '';
            reasonInput.value = '';
            await selectStudent(studentId);
            await loadRequests();
        } catch (err) {
            notify('error', 'Submission Failed', err.message || 'Unable to submit credit application.');
        } finally {
            submitBtn.disabled = false;
        }
    });

    function initIfNeeded() {
        if (loadedOnce) {
            return;
        }
        loadedOnce = true;
        searchStudents();
        loadRequests();
    }

    if (tabBtn) {
        tabBtn.addEventListener('shown.bs.tab', initIfNeeded);
        if (tabBtn.classList.contains('active')) {
            initIfNeeded();
        }
    }
})();
