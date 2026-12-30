/**
 * Phase 3A UI: Role-aware School Sales Daily Cash Closing (SS-BR-11),
 * Cashier Damage/Return Inspection (SS-BR-10), Separated School Sales Report (SS-BR-12),
 * and Accounting Manager Escalated Discrepancy Resolution.
 * Uses SMS2MoneyFormat + smsPopup (zero float formatting, zero window.prompt/confirm).
 */
(function () {
    'use strict';

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const uuid = () => (window.crypto && typeof window.crypto.randomUUID === 'function')
        ? window.crypto.randomUUID()
        : ('ssc-' + Date.now() + '-' + Math.random().toString(16).slice(2));

    function peso(val) {
        if (val === null || val === undefined || val === '') return '₱0.00';
        if (window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.formatDecimal === 'function') {
            return '₱' + window.SMS2MoneyFormat.formatDecimal(String(val));
        }
        return '₱' + String(val);
    }

    function toCentavosSafe(val) {
        const s = String(val ?? '').trim();
        if (s === '') return null;
        if (window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.toCentavos === 'function') {
            return window.SMS2MoneyFormat.toCentavos(s);
        }
        return null;
    }

    function centsToPlainDecimal(cents) {
        const negative = cents < 0n;
        const abs = negative ? -cents : cents;
        return (negative ? '-' : '') + (abs / 100n).toString() + '.' + (abs % 100n).toString().padStart(2, '0');
    }

    function pesoFromCentavos(cents) {
        if (window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.formatCentavos === 'function') {
            const negative = cents < 0n;
            const abs = negative ? -cents : cents;
            return (negative ? '-₱' : '₱') + window.SMS2MoneyFormat.formatCentavos(abs);
        }
        return '₱' + centsToPlainDecimal(cents);
    }

    function notify(type, title, message) {
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            const mapped = type === 'danger' ? 'error' : type;
            window.smsPopup.notify({ type: mapped, title: title, message: message });
        }
    }

    function statusBadge(status) {
        const s = String(status || '');
        const map = {
            OPEN: 'bg-info-subtle text-info-emphasis',
            SUBMITTED: 'bg-warning-subtle text-warning-emphasis',
            VERIFIED: 'bg-success-subtle text-success-emphasis',
            DISCREPANCY_ESCALATED: 'bg-danger',
            DISCREPANCY_RESOLVED: 'bg-primary-subtle text-primary-emphasis',
            RESOLVED: 'bg-primary-subtle text-primary-emphasis'
        };
        return '<span class="badge ' + (map[s] || 'bg-secondary') + '">' + esc(s) + '</span>';
    }

    async function apiGet(url) {
        const res = await fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || json.error || 'Request failed.');
        return json.data;
    }

    async function apiPost(url, csrfRef, payload) {
        const res = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfRef.token, 'Accept': 'application/json' },
            body: JSON.stringify(Object.assign({ csrf_token: csrfRef.token }, payload))
        });
        const json = await res.json();
        if (json && json.csrf_token) csrfRef.token = json.csrf_token;
        if (!res.ok || !json.ok) throw new Error(json.message || json.error || 'Action failed.');
        return json.data;
    }

    // ------------------------------------------------------------------ 1. CASHIER CLOSING & INVENTORY OPS
    const cashierApp = document.getElementById('cashierSchoolSalesClosingApp');
    if (cashierApp) {
        const closingApi = cashierApp.dataset.closingApi || '';
        const invApi = cashierApp.dataset.inventoryApi || '';
        const voidsApi = cashierApp.dataset.voidsApi || '';
        const csrfRef = { token: cashierApp.dataset.csrf || '' };
        const cashierClosingsById = new Map();
        let firstOpenClosing = null;

        const updateLiveClosingPreview = () => {
            const previewEl = document.getElementById('ssLiveClosingPreview');
            if (!previewEl) return;
            const cid = parseInt(document.getElementById('ssCloseShiftId')?.value || '0', 10);
            const picked = cid > 0 ? cashierClosingsById.get(cid) : null;
            const row = (picked && String(picked.status) === 'OPEN') ? picked : firstOpenClosing;
            const prevOpening = document.getElementById('ssPrevOpening');
            const prevSales = document.getElementById('ssPrevSales');
            const prevRefunds = document.getElementById('ssPrevRefunds');
            const prevExpected = document.getElementById('ssPrevExpected');
            const prevActual = document.getElementById('ssPrevActual');
            const prevVariance = document.getElementById('ssPrevVariance');
            const remarksInput = document.getElementById('ssCloseRemarks');
            const remarksHint = document.getElementById('ssCloseRemarksHint');

            const setVarianceWarning = (hasVariance) => {
                if (remarksInput) remarksInput.classList.toggle('border-warning', hasVariance);
                if (remarksHint) remarksHint.classList.toggle('d-none', !hasVariance);
            };

            if (!row) {
                if (prevOpening) prevOpening.textContent = '₱0.00';
                if (prevSales) prevSales.textContent = '₱0.00';
                if (prevRefunds) prevRefunds.textContent = '₱0.00';
                if (prevExpected) prevExpected.textContent = '₱0.00';
                if (prevActual) prevActual.textContent = '—';
                if (prevVariance) prevVariance.innerHTML = '<span class="mgr-status-pill is-neutral">No open shift</span>';
                setVarianceWarning(false);
                return;
            }

            const openingStr = String(row.opening_cash ?? '0.00');
            const salesStr = String(row.live_cash_sales_total ?? row.cash_sales_total ?? '0.00');
            const refundsStr = String(row.live_approved_refunds_total ?? row.approved_refunds_total ?? '0.00');
            const expectedStr = String(row.live_expected_cash ?? row.expected_cash ?? '0.00');

            if (prevOpening) prevOpening.textContent = peso(openingStr);
            if (prevSales) prevSales.textContent = peso(salesStr);
            if (prevRefunds) prevRefunds.textContent = peso(refundsStr);
            if (prevExpected) prevExpected.textContent = peso(expectedStr);

            const actualRaw = (document.getElementById('ssCloseActualCash')?.value || '').trim();
            const actualCents = toCentavosSafe(actualRaw);
            const expectedCents = toCentavosSafe(expectedStr) ?? 0n;

            if (actualCents === null) {
                if (prevActual) prevActual.textContent = '—';
                if (prevVariance) prevVariance.innerHTML = '<span class="mgr-status-pill is-neutral">Enter count</span>';
                setVarianceWarning(false);
                return;
            }

            if (prevActual) prevActual.textContent = pesoFromCentavos(actualCents);
            const varianceCents = actualCents - expectedCents;
            if (varianceCents === 0n) {
                if (prevVariance) prevVariance.innerHTML = '<span class="mgr-status-pill is-success">Balanced (₱0.00)</span>';
                setVarianceWarning(false);
            } else if (varianceCents < 0n) {
                if (prevVariance) prevVariance.innerHTML = '<span class="mgr-status-pill is-danger">Short (' + esc(pesoFromCentavos(varianceCents)) + ')</span>';
                setVarianceWarning(true);
            } else {
                if (prevVariance) prevVariance.innerHTML = '<span class="mgr-status-pill is-warning">Over (+' + esc(pesoFromCentavos(varianceCents)) + ')</span>';
                setVarianceWarning(true);
            }
        };

        const recalcDenominations = () => {
            const wrap = document.getElementById('ssDenomCounterWrap');
            if (!wrap) return;
            let totalCents = 0n;
            let anyEntered = false;
            wrap.querySelectorAll('.ss-denom-input').forEach((input) => {
                const denomStr = String(input.dataset.denomCents || '0');
                const rawQty = (input.value || '').trim();
                if (rawQty !== '') anyEntered = true;
                const qty = Math.max(0, parseInt(rawQty || '0', 10) || 0);
                if (qty > 0 && /^\d+$/.test(denomStr)) {
                    totalCents += BigInt(qty) * BigInt(denomStr);
                }
            });
            const totalEl = document.getElementById('ssDenomTotal');
            if (totalEl) totalEl.textContent = pesoFromCentavos(totalCents);
            const actualInput = document.getElementById('ssCloseActualCash');
            if (actualInput) {
                actualInput.value = anyEntered ? centsToPlainDecimal(totalCents) : '';
            }
            updateLiveClosingPreview();
        };

        document.querySelectorAll('#ssDenomCounterWrap .ss-denom-input').forEach((input) => {
            input.addEventListener('input', recalcDenominations);
        });

        document.getElementById('ssBtnResetDenoms')?.addEventListener('click', () => {
            document.querySelectorAll('#ssDenomCounterWrap .ss-denom-input').forEach((input) => {
                input.value = '';
            });
            const totalEl = document.getElementById('ssDenomTotal');
            if (totalEl) totalEl.textContent = '₱0.00';
            const actualInput = document.getElementById('ssCloseActualCash');
            if (actualInput) actualInput.value = '';
            updateLiveClosingPreview();
        });

        document.getElementById('ssCloseActualCash')?.addEventListener('input', updateLiveClosingPreview);
        document.getElementById('ssCloseShiftId')?.addEventListener('input', updateLiveClosingPreview);
        document.getElementById('ssCloseShiftId')?.addEventListener('change', updateLiveClosingPreview);

        const loadUninspectedReturns = async () => {
            const picker = document.getElementById('ssRetVoidPicker');
            if (!picker || !voidsApi) return;
            try {
                const res = await fetch(voidsApi + '?action=uninspected_returns', {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' }
                });
                const json = await res.json();
                if (!res.ok || !json.ok) throw new Error(json.message || json.error || 'Could not load uninspected returns.');
                const items = Array.isArray(json.items) ? json.items : (Array.isArray(json.data?.items) ? json.data.items : []);
                if (!items.length) {
                    picker.innerHTML = '<option value="">No uninspected executed voids pending</option>';
                    return;
                }
                picker.innerHTML = '<option value="">Select executed void to auto-fill…</option>'
                    + items.map((it) => {
                        const vid = parseInt(it.void_id, 10) || 0;
                        const varId = parseInt(it.sale_variant_id, 10) || 0;
                        const qty = parseInt(it.quantity_refunded, 10) || 1;
                        const label = 'Void #' + vid + ' · ' + esc(it.receipt_number || ('Sale #' + it.sale_id))
                            + ' · ' + esc(it.item_name || 'Item')
                            + (it.variant_name ? ' (' + esc(it.variant_name) + ')' : '')
                            + ' ×' + qty;
                        return '<option value="' + vid + '" data-void-id="' + vid + '" data-variant-id="' + varId + '" data-qty="' + qty + '">' + label + '</option>';
                    }).join('');
            } catch (err) {
                picker.innerHTML = '<option value="">Unable to load uninspected voids</option>';
            }
        };

        document.getElementById('ssRetVoidPicker')?.addEventListener('change', (ev) => {
            const sel = ev.currentTarget;
            const opt = sel.options[sel.selectedIndex];
            if (!opt || !opt.value) return;
            const vEl = document.getElementById('ssRetVoidId');
            const varEl = document.getElementById('ssRetVariantId');
            const qEl = document.getElementById('ssRetQty');
            if (vEl) vEl.value = opt.dataset.voidId || '';
            if (varEl) varEl.value = opt.dataset.variantId || '';
            if (qEl) qEl.value = opt.dataset.qty || '';
        });

        const loadCashierClosings = async () => {
            const tbody = document.getElementById('ssCashierClosingsBody');
            if (!tbody) return;
            try {
                const rows = await apiGet(closingApi + '?action=list&limit=15');
                cashierClosingsById.clear();
                firstOpenClosing = null;
                if (Array.isArray(rows)) {
                    rows.forEach((r) => {
                        const id = parseInt(r.closing_id, 10) || 0;
                        if (id > 0) cashierClosingsById.set(id, r);
                        if (!firstOpenClosing && String(r.status) === 'OPEN') {
                            firstOpenClosing = r;
                        }
                    });
                }
                const cidInput = document.getElementById('ssCloseShiftId');
                if (cidInput) {
                    const currentId = parseInt(cidInput.value || '0', 10);
                    const currentRow = cashierClosingsById.get(currentId);
                    if (!currentRow || String(currentRow.status) !== 'OPEN') {
                        cidInput.value = firstOpenClosing ? String(firstOpenClosing.closing_id) : '';
                    }
                }
                updateLiveClosingPreview();
                if (!rows || !rows.length) {
                    tbody.innerHTML = '<tr><td colspan="7" class="text-muted text-center py-3">No daily cash closings opened yet.</td></tr>';
                    return;
                }
                tbody.innerHTML = rows.map((r) => {
                    const canSubmit = String(r.status) === 'OPEN';
                    return '<tr>'
                        + '<td class="fw-semibold">#' + Number(r.closing_id) + ' · ' + esc(r.business_date) + '</td>'
                        + '<td class="text-end">' + peso(r.opening_cash) + '</td>'
                        + '<td class="text-end">' + peso(r.live_expected_cash ?? r.expected_cash) + '</td>'
                        + '<td class="text-end">' + (r.actual_cash !== null && r.actual_cash !== '' ? peso(r.actual_cash) : '—') + '</td>'
                        + '<td class="text-end">' + (r.variance_amount !== null && r.variance_amount !== '' ? peso(r.variance_amount) : '—') + '</td>'
                        + '<td>' + statusBadge(r.status) + '</td>'
                        + '<td class="text-end">'
                        + (canSubmit
                            ? '<button type="button" class="btn btn-sm btn-primary" data-pick-closing="' + Number(r.closing_id) + '"><i class="ti ti-arrow-right-circle" aria-hidden="true"></i><span>Select to Close</span></button>'
                            : '<span class="small text-muted">Submitted</span>')
                        + '</td></tr>';
                }).join('');

                tbody.querySelectorAll('[data-pick-closing]').forEach((btn) => {
                    btn.addEventListener('click', () => {
                        const cid = document.getElementById('ssCloseShiftId');
                        if (cid) cid.value = btn.dataset.pickClosing;
                        updateLiveClosingPreview();
                        document.getElementById('ssCloseActualCash')?.focus();
                    });
                });
            } catch (err) {
                tbody.textContent = '';
                const tr = document.createElement('tr');
                const td = document.createElement('td');
                td.colSpan = 7;
                td.className = 'text-danger small';
                td.appendChild(document.createTextNode(err.message));
                tr.appendChild(td);
                tbody.appendChild(tr);
            }
        };

        document.getElementById('ssBtnOpenShift')?.addEventListener('click', async (ev) => {
            const btn = ev.currentTarget;
            const date = (document.getElementById('ssOpenDate')?.value || '').trim();
            const openingCash = (document.getElementById('ssOpenCash')?.value || '0.00').trim();
            if (!date) { notify('warning', 'Business Date Required', 'Select the shift business date.'); return; }
            btn.disabled = true;
            try {
                const res = await apiPost(closingApi, csrfRef, { action: 'open_shift', business_date: date, opening_cash: openingCash });
                notify('success', 'Shift Opened', 'Daily Closing #' + res.closing_id + ' opened for ' + date + '.');
                const cid = document.getElementById('ssCloseShiftId');
                if (cid) cid.value = String(res.closing_id);
                await loadCashierClosings();
            } catch (err) {
                notify('error', 'Open Shift Failed', err.message);
            } finally {
                btn.disabled = false;
            }
        });

        document.getElementById('ssBtnSubmitClosing')?.addEventListener('click', async (ev) => {
            const btn = ev.currentTarget;
            const closingId = parseInt(document.getElementById('ssCloseShiftId')?.value || '0', 10);
            const actualCash = (document.getElementById('ssCloseActualCash')?.value || '').trim();
            const remarks = (document.getElementById('ssCloseRemarks')?.value || '').trim();
            if (!closingId || actualCash === '') {
                notify('warning', 'Closing Details Required', 'Select an OPEN shift and enter actual counted cash.');
                return;
            }
            btn.disabled = true;
            try {
                const res = await apiPost(closingApi, csrfRef, {
                    action: 'submit_closing',
                    closing_id: closingId,
                    actual_cash: actualCash,
                    cashier_remarks: remarks
                });
                notify('success', 'Daily Closing Submitted', 'Expected: ' + peso(res.expected_cash) + ' | Actual: ' + peso(res.actual_cash) + ' | Variance: ' + peso(res.variance_amount) + '. Awaiting Officer verification.');
                const cidInput = document.getElementById('ssCloseShiftId');
                if (cidInput) cidInput.value = '';
                document.getElementById('ssCloseRemarks').value = '';
                const actualInput = document.getElementById('ssCloseActualCash');
                if (actualInput) actualInput.value = '';
                document.querySelectorAll('#ssDenomCounterWrap .ss-denom-input').forEach((input) => { input.value = ''; });
                const denomTotalEl = document.getElementById('ssDenomTotal');
                if (denomTotalEl) denomTotalEl.textContent = '₱0.00';
                await loadCashierClosings();
            } catch (err) {
                notify('error', 'Submit Closing Failed', err.message);
            } finally {
                btn.disabled = false;
            }
        });

        document.getElementById('ssBtnReportDamage')?.addEventListener('click', async (ev) => {
            const btn = ev.currentTarget;
            const variantId = parseInt(document.getElementById('ssDmgVariantId')?.value || '0', 10);
            const qty = parseInt(document.getElementById('ssDmgQty')?.value || '0', 10);
            const reason = (document.getElementById('ssDmgReason')?.value || '').trim();
            if (!variantId || qty <= 0 || !reason) {
                notify('warning', 'Damage Report Incomplete', 'Provide Variant ID, positive quantity, and reason.');
                return;
            }
            btn.disabled = true;
            try {
                await apiPost(invApi, csrfRef, {
                    action: 'report_damage',
                    sale_variant_id: variantId,
                    quantity: qty,
                    reason: reason,
                    idempotency_key: uuid()
                });
                notify('success', 'Damage Recorded', 'Stock deduction logged to append-only inventory movement ledger.');
                document.getElementById('ssDmgReason').value = '';
            } catch (err) {
                notify('error', 'Damage Report Failed', err.message);
            } finally {
                btn.disabled = false;
            }
        });

        document.getElementById('ssBtnInspectReturn')?.addEventListener('click', async (ev) => {
            const btn = ev.currentTarget;
            const voidId = parseInt(document.getElementById('ssRetVoidId')?.value || '0', 10);
            const variantId = parseInt(document.getElementById('ssRetVariantId')?.value || '0', 10);
            const qty = parseInt(document.getElementById('ssRetQty')?.value || '0', 10);
            const result = document.getElementById('ssRetResult')?.value || 'DAMAGED_NON_RESELLABLE';
            const notes = (document.getElementById('ssRetNotes')?.value || '').trim();
            if (!voidId || !variantId || qty <= 0 || !notes) {
                notify('warning', 'Inspection Details Required', 'Provide Approved Void ID, Variant ID, quantity, result, and inspection notes.');
                return;
            }
            btn.disabled = true;
            try {
                await apiPost(invApi, csrfRef, {
                    action: 'inspect_return',
                    cashier_sale_void_id: voidId,
                    sale_variant_id: variantId,
                    returned_quantity: qty,
                    inspection_result: result,
                    inspection_notes: notes
                });
                notify('success', 'Return Inspected', result === 'RESELLABLE' ? 'Resellable stock restored to inventory ledger.' : 'Damaged / non-resellable return documented without restock.');
                const vEl = document.getElementById('ssRetVoidId');
                const varEl = document.getElementById('ssRetVariantId');
                const qEl = document.getElementById('ssRetQty');
                const nEl = document.getElementById('ssRetNotes');
                const pEl = document.getElementById('ssRetVoidPicker');
                if (vEl) vEl.value = '';
                if (varEl) varEl.value = '';
                if (qEl) qEl.value = '';
                if (nEl) nEl.value = '';
                if (pEl) pEl.value = '';
                await loadUninspectedReturns();
            } catch (err) {
                notify('error', 'Return Inspection Failed', err.message);
            } finally {
                btn.disabled = false;
            }
        });

        loadCashierClosings();
        loadUninspectedReturns();
    }

    // ------------------------------------------------------------------ 2. OFFICER VERIFICATION + SEPARATED REPORT
    const reportApp = document.getElementById('schoolSalesReportAndVerificationApp');
    if (reportApp) {
        const closingApi = reportApp.dataset.closingApi || '';
        const reportApi = reportApp.dataset.reportApi || '';
        const exportApi = reportApp.dataset.exportApi || '';
        const canVerify = reportApp.dataset.canVerify === '1';
        const csrfRef = { token: reportApp.dataset.csrf || '' };

        const syncExportLinks = () => {
            if (!exportApi) return;
            const start = document.getElementById('ssRepStart')?.value || '';
            const end = document.getElementById('ssRepEnd')?.value || '';
            const pdfBtn = document.getElementById('ssBtnExportPdf');
            const xlsxBtn = document.getElementById('ssBtnExportXlsx');
            const qsPdf = new URLSearchParams({ format: 'pdf' });
            const qsXlsx = new URLSearchParams({ format: 'xlsx' });
            if (start) { qsPdf.set('start_date', start); qsXlsx.set('start_date', start); }
            if (end) { qsPdf.set('end_date', end); qsXlsx.set('end_date', end); }
            if (pdfBtn) pdfBtn.href = exportApi + '?' + qsPdf.toString();
            if (xlsxBtn) xlsxBtn.href = exportApi + '?' + qsXlsx.toString();
        };

        const loadSeparatedReport = async () => {
            const box = document.getElementById('ssSeparatedReportBox');
            if (!box || !reportApi) return;
            const start = document.getElementById('ssRepStart')?.value || '';
            const end = document.getElementById('ssRepEnd')?.value || '';
            try {
                const qs = new URLSearchParams();
                if (start) qs.set('start_date', start);
                if (end) qs.set('end_date', end);
                const d = await apiGet(reportApi + (qs.toString() ? '?' + qs.toString() : ''));
                const s = d.summary || d.sales_summary || {};
                const r = d.reconciliation_summary || {};
                const closings = Array.isArray(d.daily_closings) ? d.daily_closings : [];
                const discrepancies = Array.isArray(d.cash_discrepancies) ? d.cash_discrepancies : [];
                const saleCount = s.completed_sales_count ?? s.sale_count ?? 0;
                const netSchoolSales = s.net_school_sales_cash ?? s.net_school_sales ?? '0.00';
                const totalClosings = r.total_closings ?? closings.length;
                const escalatedCount = r.escalated_count ?? closings.filter((c) => String(c.status || '') === 'DISCREPANCY_ESCALATED').length;
                let totalVarianceStr = r.total_variance;
                if (totalVarianceStr === undefined || totalVarianceStr === null) {
                    let varianceSumCents = 0n;
                    discrepancies.forEach((c) => {
                        const vc = toCentavosSafe(c.variance_amount);
                        if (vc !== null) varianceSumCents += vc;
                    });
                    totalVarianceStr = centsToPlainDecimal(varianceSumCents);
                }
                box.innerHTML = '<div class="ss-kpi-grid">'
                    + '<div class="ss-kpi-card"><div class="ss-kpi-card__label">Gross Cash Sales</div><div class="ss-kpi-card__val">' + peso(s.gross_cash_sales || '0.00') + '</div><div class="ss-kpi-card__sub">' + Number(saleCount) + ' verified cash sale(s)</div></div>'
                    + '<div class="ss-kpi-card is-refund"><div class="ss-kpi-card__label">Approved Cash Refunds</div><div class="ss-kpi-card__val">' + peso(s.approved_cash_refunds || '0.00') + '</div><div class="ss-kpi-card__sub">Manager-approved returns</div></div>'
                    + '<div class="ss-kpi-card is-net"><div class="ss-kpi-card__label">Net School Sales Cash</div><div class="ss-kpi-card__val">' + peso(netSchoolSales) + '</div><div class="ss-kpi-card__sub">' + Number(totalClosings) + ' closing(s) · ' + Number(escalatedCount) + ' escalated · Variance ' + peso(totalVarianceStr) + '</div></div>'
                    + '</div>';
            } catch (err) {
                box.textContent = err.message;
            }
        };

        const loadOfficerClosings = async () => {
            const tbody = document.getElementById('ssOfficerClosingsBody');
            if (!tbody || !closingApi) return;
            try {
                const rows = await apiGet(closingApi + '?action=list&limit=25');
                if (!rows || !rows.length) {
                    tbody.innerHTML = '<tr><td colspan="7" class="text-muted text-center py-3">No School Sales daily closings recorded.</td></tr>';
                    return;
                }
                tbody.innerHTML = rows.map((r) => {
                    const submitted = String(r.status) === 'SUBMITTED';
                    return '<tr>'
                        + '<td class="fw-semibold">#' + Number(r.closing_id) + ' · ' + esc(r.business_date) + '</td>'
                        + '<td class="text-end">' + peso(r.opening_cash) + '</td>'
                        + '<td class="text-end">' + peso(r.expected_cash) + '</td>'
                        + '<td class="text-end">' + (r.actual_cash !== null && r.actual_cash !== '' ? peso(r.actual_cash) : '—') + '</td>'
                        + '<td class="text-end fw-semibold">' + (r.variance_amount !== null && r.variance_amount !== '' ? peso(r.variance_amount) : '—') + '</td>'
                        + '<td>' + statusBadge(r.status) + '</td>'
                        + '<td class="text-end">'
                        + (canVerify && submitted
                            ? '<div class="d-flex justify-content-end gap-1 flex-wrap">'
                              + '<input type="text" class="form-control form-control-sm" style="max-width:170px" data-ver-remarks="' + Number(r.closing_id) + '" placeholder="Verification remarks">'
                              + '<button type="button" class="btn btn-sm btn-success" data-ver-btn="' + Number(r.closing_id) + '" data-escalate="0"><i class="ti ti-circle-check" aria-hidden="true"></i><span>Verify</span></button>'
                              + '<button type="button" class="btn btn-sm btn-danger" data-ver-btn="' + Number(r.closing_id) + '" data-escalate="1"><i class="ti ti-alert-triangle" aria-hidden="true"></i><span>Escalate</span></button>'
                              + '</div>'
                            : '<span class="small text-muted">' + esc(r.verification_remarks || r.resolution_remarks || '—') + '</span>')
                        + '</td></tr>';
                }).join('');

                tbody.querySelectorAll('[data-ver-btn]').forEach((btn) => {
                    btn.addEventListener('click', async () => {
                        const cid = Number(btn.dataset.verBtn);
                        const escalate = btn.dataset.escalate === '1';
                        const remarks = (tbody.querySelector('[data-ver-remarks="' + cid + '"]')?.value || '').trim();
                        if (escalate && !remarks) {
                            notify('warning', 'Escalation Remarks Required', 'Document the discrepancy reason before escalating to Accounting Manager.');
                            return;
                        }
                        btn.disabled = true;
                        try {
                            await apiPost(closingApi, csrfRef, {
                                action: 'verify_closing',
                                closing_id: cid,
                                verification_remarks: remarks || 'Verified against daily cash sales and approved refunds.',
                                escalate_to_manager: escalate
                            });
                            notify('success', escalate ? 'Escalated to Accounting Manager' : 'Daily Closing Verified', 'Closing #' + cid + ' status updated.');
                            await loadOfficerClosings();
                            await loadSeparatedReport();
                        } catch (err) {
                            notify('error', 'Verification Failed', err.message);
                        } finally {
                            btn.disabled = false;
                        }
                    });
                });
            } catch (err) {
                tbody.textContent = '';
                const tr = document.createElement('tr');
                const td = document.createElement('td');
                td.colSpan = 7;
                td.className = 'text-danger small';
                td.appendChild(document.createTextNode(err.message));
                tr.appendChild(td);
                tbody.appendChild(tr);
            }
        };

        document.getElementById('ssRepStart')?.addEventListener('change', syncExportLinks);
        document.getElementById('ssRepEnd')?.addEventListener('change', syncExportLinks);
        document.getElementById('ssBtnRefreshReport')?.addEventListener('click', () => {
            syncExportLinks();
            loadSeparatedReport();
            loadOfficerClosings();
        });
        syncExportLinks();
        loadSeparatedReport();
        loadOfficerClosings();
    }

    // ------------------------------------------------------------------ 3. ACCOUNTING MANAGER ESCALATIONS QUEUE
    const managerApp = document.getElementById('managerCashClosingEscalationApp');
    if (managerApp) {
        const closingApi = managerApp.dataset.closingApi || '';
        const csrfRef = { token: managerApp.dataset.csrf || '' };
        const discBadge = document.getElementById('mgrBadgeDiscrepancies');
        const tabButtons = Array.from(managerApp.querySelectorAll('[data-closing-tab]'));
        let activeTab = 'escalated';
        let recentCache = null;

        const renderRecentDecisions = (rows) => {
            const box = document.getElementById('managerCashClosingEscalationList');
            if (!box) return;
            if (!rows.length) {
                box.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-history" aria-hidden="true"></i></span><h3>No recent decisions</h3><p>No recently resolved escalated School Sales cash discrepancies yet.</p></div>';
                return;
            }
            box.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Closing # &amp; Business Date</th><th class="text-end">Expected Cash</th><th class="text-end">Actual Cash</th><th class="text-end">Variance</th><th>Status</th><th>Manager Resolution Remarks</th></tr></thead><tbody>'
                + rows.map((r) => '<tr>'
                    + '<td class="fw-semibold mgr-tabular">#CL-' + esc(r.closing_id) + '<small class="d-block text-muted fw-normal">' + esc(r.business_date) + '</small></td>'
                    + '<td class="text-end mgr-tabular">' + peso(r.expected_cash) + '</td>'
                    + '<td class="text-end mgr-tabular">' + (r.actual_cash != null && r.actual_cash !== '' ? peso(r.actual_cash) : '—') + '</td>'
                    + '<td class="text-end mgr-tabular">' + (r.variance_amount != null && r.variance_amount !== '' ? peso(r.variance_amount) : '—') + '</td>'
                    + '<td>' + statusBadge(r.status) + '</td>'
                    + '<td class="small"><div>' + esc(r.resolution_remarks || '—') + '</div><small class="d-block text-muted mgr-tabular">' + esc(r.resolved_at || r.updated_at || '—') + '</small></td>'
                    + '</tr>').join('')
                + '</tbody></table></div>';
        };

        const loadRecentDecisions = async (forceRefresh = false) => {
            const box = document.getElementById('managerCashClosingEscalationList');
            if (!box || !closingApi) return;
            if (!forceRefresh && Array.isArray(recentCache)) {
                renderRecentDecisions(recentCache);
                return;
            }
            box.innerHTML = '<p class="text-muted small mb-0">Loading recent discrepancy resolutions…</p>';
            try {
                const data = await apiGet(closingApi + '?action=recent_decisions&limit=20');
                recentCache = Array.isArray(data?.decisions) ? data.decisions : [];
                if (activeTab === 'recent') renderRecentDecisions(recentCache);
            } catch (err) {
                if (activeTab === 'recent') {
                    box.textContent = '';
                    const p = document.createElement('p');
                    p.className = 'text-danger small mb-0';
                    p.appendChild(document.createTextNode(err.message));
                    box.appendChild(p);
                }
            }
        };

        const loadEscalations = async () => {
            const box = document.getElementById('managerCashClosingEscalationList');
            if (!box || !closingApi) return;
            try {
                const rows = await apiGet(closingApi + '?action=list&status=DISCREPANCY_ESCALATED&limit=25');
                if (discBadge) discBadge.textContent = (rows ? rows.length : 0) + ' Escalated';
                if (activeTab !== 'escalated') return;
                if (!rows || !rows.length) {
                    box.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span><h3>All caught up</h3><p>All caught up — no escalated School Sales cash discrepancies awaiting Manager decision.</p></div>';
                    return;
                }
                box.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Closing # &amp; Business Date</th><th class="text-end">Expected Cash</th><th class="text-end">Actual Counted Cash</th><th class="text-end">Variance</th><th>Accounting Officer Escalation Notes</th><th class="text-end">Manager Resolution</th></tr></thead><tbody>'
                    + rows.map((r) => '<tr>'
                        + '<td class="fw-semibold mgr-tabular">#CL-' + Number(r.closing_id) + '<small class="d-block text-muted fw-normal">' + esc(r.business_date) + '</small></td>'
                        + '<td class="text-end mgr-tabular">' + peso(r.expected_cash) + '</td>'
                        + '<td class="text-end mgr-tabular">' + peso(r.actual_cash) + '</td>'
                        + '<td class="text-end mgr-tabular"><span class="mgr-status-pill is-danger">' + peso(r.variance_amount) + '</span></td>'
                        + '<td class="small">' + esc(r.verification_remarks || '—') + '</td>'
                        + '<td class="text-end" style="min-width:230px">'
                        + '<input type="text" class="form-control form-control-sm mb-2" data-mgr-res-notes="' + Number(r.closing_id) + '" placeholder="Mandatory resolution remarks…">'
                        + '<button type="button" class="btn btn-sm btn-primary w-100" data-mgr-res-btn="' + Number(r.closing_id) + '"><i class="ti ti-check" aria-hidden="true"></i><span>Resolve &amp; Log</span></button>'
                        + '</td></tr>').join('')
                    + '</tbody></table></div>';

                box.querySelectorAll('[data-mgr-res-btn]').forEach((btn) => {
                    btn.addEventListener('click', async () => {
                        const cid = Number(btn.dataset.mgrResBtn);
                        const notes = (box.querySelector('[data-mgr-res-notes="' + cid + '"]')?.value || '').trim();
                        if (!notes) {
                            notify('warning', 'Resolution Remarks Required', 'Provide documented Manager resolution remarks.');
                            return;
                        }
                        if (window.smsPopup && typeof window.smsPopup.confirm === 'function') {
                            const ok = await window.smsPopup.confirm({
                                title: 'Resolve Escalated Cash Discrepancy',
                                message: 'Record official Manager resolution for Daily Cash Closing #' + cid + '? This action is appended permanently to the audit log.',
                                actionLabel: 'Resolve & Log',
                                tone: 'primary'
                            });
                            if (!ok) return;
                        }
                        btn.disabled = true;
                        try {
                            await apiPost(closingApi, csrfRef, {
                                action: 'resolve_discrepancy',
                                closing_id: cid,
                                resolution_remarks: notes
                            });
                            recentCache = null;
                            notify('success', 'Discrepancy Resolved', 'Escalated Closing #' + cid + ' resolved and logged to append-only audit trail.');
                            await loadEscalations();
                        } catch (err) {
                            notify('error', 'Resolution Failed', err.message);
                        } finally {
                            btn.disabled = false;
                        }
                    });
                });
            } catch (err) {
                if (activeTab === 'escalated') {
                    box.textContent = '';
                    const p = document.createElement('p');
                    p.className = 'text-danger small mb-0';
                    p.appendChild(document.createTextNode(err.message));
                    box.appendChild(p);
                }
            }
        };

        const switchTab = (tab, forceRefresh = false) => {
            activeTab = tab === 'recent' ? 'recent' : 'escalated';
            tabButtons.forEach((btn) => {
                const isActive = btn.dataset.closingTab === activeTab;
                btn.classList.toggle('is-active', isActive);
                btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
            });
            if (activeTab === 'recent') loadRecentDecisions(forceRefresh);
            else loadEscalations();
        };

        tabButtons.forEach((btn) => btn.addEventListener('click', () => switchTab(btn.dataset.closingTab, false)));

        const modal = document.getElementById('modalCashDiscrepancies');
        if (modal) {
            modal.addEventListener('shown.bs.modal', () => {
                recentCache = null;
                switchTab(activeTab, true);
            });
        }
        loadEscalations();
    }
})();
