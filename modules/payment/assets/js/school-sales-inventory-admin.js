/**
 * Phase 3A UI: Accounting Admin Flexible Categories (SS-BR-01) & Inventory Ledger (SS-BR-06).
 * Strictly JSON fetch API boundary, zero <form> mutations, SMS2MoneyFormat + smsPopup.
 */
(function () {
    'use strict';

    const root = document.getElementById('schoolSalesAdminOps');
    if (!root) return;

    const catApi = root.dataset.categoriesApi || '';
    const invApi = root.dataset.inventoryApi || '';
    let csrf = root.dataset.csrf || '';
    const canManage = root.dataset.canManage === '1';

    const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const uuid = () => (window.crypto && typeof window.crypto.randomUUID === 'function')
        ? window.crypto.randomUUID()
        : ('ss-' + Date.now() + '-' + Math.random().toString(16).slice(2));

    function notify(type, title, message) {
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            const mapped = type === 'danger' ? 'error' : type;
            window.smsPopup.notify({ type: mapped, title: title, message: message });
        }
    }

    async function apiGet(url) {
        const res = await fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
        const json = await res.json();
        if (!res.ok || !json.ok) {
            throw new Error(json.message || json.error || 'Request failed.');
        }
        return json.data;
    }

    async function apiPost(url, payload) {
        const res = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, 'Accept': 'application/json' },
            body: JSON.stringify(Object.assign({ csrf_token: csrf }, payload))
        });
        const json = await res.json();
        if (json && json.csrf_token) csrf = json.csrf_token;
        if (!res.ok || !json.ok) {
            throw new Error(json.message || json.error || 'Action failed.');
        }
        return json.data;
    }

    async function loadCategories() {
        const tbody = document.getElementById('ssAdminCategoriesBody');
        const mobileBox = document.getElementById('ssAdminCategoriesMobile');
        const kpiCat = document.getElementById('kpiSsCategories');
        const tabCat = document.getElementById('tabCountCategories');
        if (!tbody || !catApi) return;
        try {
            const rows = await apiGet(catApi);
            const activeCats = (rows || []).filter((c) => String(c.status || '').toUpperCase() === 'ACTIVE').length;
            if (kpiCat) kpiCat.textContent = activeCats + (activeCats === 1 ? ' Category' : ' Categories');
            if (tabCat) tabCat.textContent = '(' + (rows ? rows.length : 0) + ')';
            if (!rows || !rows.length) {
                tbody.innerHTML = '<tr><td colspan="5" class="text-muted text-center py-3">No categories configured yet.</td></tr>';
                if (mobileBox) mobileBox.innerHTML = '<div class="p-3 text-center text-muted small">No categories configured yet.</div>';
                return;
            }
            tbody.innerHTML = rows.map((c) => {
                const active = String(c.status || '').toUpperCase() === 'ACTIVE';
                const nextStatus = active ? 'INACTIVE' : 'ACTIVE';
                const toggleLabel = active ? 'Deactivate' : 'Activate';
                const toggleIcon = active ? 'ti-player-pause' : 'ti-player-play';
                const pill = active ? 'is-success' : 'is-neutral';
                return '<tr>'
                    + '<td class="font-monospace small">' + esc(c.category_code) + '</td>'
                    + '<td class="fw-semibold">' + esc(c.category_name) + '</td>'
                    + '<td class="text-center mgr-tabular">' + esc(c.sort_order) + '</td>'
                    + '<td><span class="mgr-status-pill ' + pill + '">' + esc(c.status) + '</span></td>'
                    + '<td class="text-end">'
                    + (canManage
                        ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-cat-toggle="' + Number(c.sale_category_id) + '" data-next-status="' + nextStatus + '"><i class="ti ' + toggleIcon + '" aria-hidden="true"></i><span>' + toggleLabel + '</span></button>'
                        : '<span class="text-muted small">View only</span>')
                    + '</td></tr>';
            }).join('');

            if (mobileBox) {
                mobileBox.innerHTML = rows.map((c) => {
                    const active = String(c.status || '').toUpperCase() === 'ACTIVE';
                    const nextStatus = active ? 'INACTIVE' : 'ACTIVE';
                    const toggleLabel = active ? 'Deactivate' : 'Activate';
                    const toggleIcon = active ? 'ti-player-pause' : 'ti-player-play';
                    const pill = active ? 'is-success' : 'is-neutral';
                    return '<div class="mgr-mobile-card">'
                        + '<div class="mgr-mobile-card__row"><strong>' + esc(c.category_name) + '</strong><span class="mgr-status-pill ' + pill + '">' + esc(c.status) + '</span></div>'
                        + '<div class="mgr-mobile-card__meta font-monospace">' + esc(c.category_code) + ' · Sort ' + esc(c.sort_order) + '</div>'
                        + (canManage ? '<div class="mt-2 text-end"><button type="button" class="btn btn-sm btn-outline-secondary" data-cat-toggle="' + Number(c.sale_category_id) + '" data-next-status="' + nextStatus + '"><i class="ti ' + toggleIcon + '" aria-hidden="true"></i><span>' + toggleLabel + '</span></button></div>' : '')
                        + '</div>';
                }).join('');
            }

            document.querySelectorAll('#tabSsCategories [data-cat-toggle]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    btn.disabled = true;
                    try {
                        await apiPost(catApi, {
                            action: 'set_status',
                            sale_category_id: Number(btn.dataset.catToggle),
                            status: btn.dataset.nextStatus
                        });
                        notify('success', 'Category Updated', 'Category status updated.');
                        await loadCategories();
                    } catch (err) {
                        notify('error', 'Category Error', err.message);
                    } finally {
                        btn.disabled = false;
                    }
                });
            });
        } catch (err) {
            tbody.textContent = '';
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 5;
            td.className = 'text-danger small';
            td.appendChild(document.createTextNode(err.message));
            tr.appendChild(td);
            tbody.appendChild(tr);
        }
    }

    async function loadInventory(lowStockOnly) {
        const tbody = document.getElementById('ssAdminInventoryBody');
        const mobileBox = document.getElementById('ssAdminInventoryMobile');
        const kpiLow = document.getElementById('kpiSsLowStock');
        const tabLow = document.getElementById('tabCountLowStock');
        if (!tbody || !invApi) return;
        try {
            const action = lowStockOnly ? 'low_stock' : 'overview';
            const rows = await apiGet(invApi + '?action=' + action);
            const lowCount = (rows || []).filter((r) => {
                const qty = Number(r.available_qty ?? r.stock_on_hand ?? 0);
                const threshold = Number(r.low_stock_threshold ?? 5);
                return Number(r.is_low_stock ?? (qty <= threshold ? 1 : 0)) === 1;
            }).length;
            if (!lowStockOnly || lowCount > 0) {
                if (kpiLow) kpiLow.textContent = lowCount + (lowCount === 1 ? ' Variant' : ' Variants');
                if (tabLow) tabLow.textContent = lowCount > 0 ? '(' + lowCount + ' low)' : '';
            }
            if (!rows || !rows.length) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-muted text-center py-3">' + (lowStockOnly ? 'No low-stock alerts.' : 'No school item variants found.') + '</td></tr>';
                if (mobileBox) mobileBox.innerHTML = '<div class="p-3 text-center text-muted small">' + (lowStockOnly ? 'No low-stock alerts.' : 'No school item variants found.') + '</div>';
                return;
            }
            tbody.innerHTML = rows.map((r) => {
                const qty = Number(r.available_qty ?? r.stock_on_hand ?? 0);
                const threshold = Number(r.low_stock_threshold ?? 5);
                const low = Number(r.is_low_stock ?? (qty <= threshold ? 1 : 0)) === 1;
                const badge = low ? '<span class="mgr-status-pill is-danger ms-1">Low Stock</span>' : '<span class="mgr-status-pill is-success ms-1">OK</span>';
                return '<tr>'
                    + '<td><div class="fw-semibold">' + esc(r.item_name || ('Item #' + r.sale_item_id)) + '</div><small class="text-muted">' + esc(r.variant_name || ('Variant #' + r.sale_variant_id)) + '</small></td>'
                    + '<td class="small text-muted">' + esc(r.category_name || '—') + '</td>'
                    + '<td class="text-end fw-bold mgr-tabular">' + qty + badge + '</td>'
                    + '<td class="text-end mgr-tabular">' + threshold + '</td>'
                    + '<td class="small text-muted">' + esc(r.updated_at || 'Not configured') + '</td>'
                    + '<td class="text-end">'
                    + '<div class="btn-group btn-group-sm">'
                    + (canManage
                        ? '<button type="button" class="btn btn-outline-primary" data-inv-select="' + Number(r.sale_variant_id) + '" data-inv-label="' + esc((r.item_name || '') + ' — ' + (r.variant_name || '')) + '"><i class="ti ti-adjustments" aria-hidden="true"></i><span>Manage Stock</span></button>'
                        : '')
                    + '<button type="button" class="btn btn-outline-secondary" data-inv-history="' + Number(r.sale_variant_id) + '"><i class="ti ti-history" aria-hidden="true"></i><span>Ledger</span></button>'
                    + '</div></td></tr>';
            }).join('');

            if (mobileBox) {
                mobileBox.innerHTML = rows.map((r) => {
                    const qty = Number(r.available_qty ?? r.stock_on_hand ?? 0);
                    const threshold = Number(r.low_stock_threshold ?? 5);
                    const low = Number(r.is_low_stock ?? (qty <= threshold ? 1 : 0)) === 1;
                    const badge = low ? '<span class="mgr-status-pill is-danger">Low Stock</span>' : '<span class="mgr-status-pill is-success">OK</span>';
                    return '<div class="mgr-mobile-card">'
                        + '<div class="mgr-mobile-card__row"><strong>' + esc(r.item_name || ('Item #' + r.sale_item_id)) + '</strong>' + badge + '</div>'
                        + '<div class="mgr-mobile-card__meta">' + esc(r.variant_name || ('Variant #' + r.sale_variant_id)) + ' · ' + esc(r.category_name || '—') + '</div>'
                        + '<div class="mgr-mobile-card__row mt-2"><span class="small mgr-tabular">On Hand: <strong>' + qty + '</strong> / Alert: ' + threshold + '</span><div class="d-flex gap-1">'
                        + (canManage ? '<button type="button" class="btn btn-sm btn-outline-primary" data-inv-select="' + Number(r.sale_variant_id) + '" data-inv-label="' + esc((r.item_name || '') + ' — ' + (r.variant_name || '')) + '"><i class="ti ti-adjustments" aria-hidden="true"></i><span>Manage</span></button>' : '')
                        + '<button type="button" class="btn btn-sm btn-outline-secondary" data-inv-history="' + Number(r.sale_variant_id) + '"><i class="ti ti-history" aria-hidden="true"></i><span>Ledger</span></button>'
                        + '</div></div></div>';
                }).join('');
            }

            document.querySelectorAll('#tabSsInventory [data-inv-select]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const idInput = document.getElementById('ssInvVariantId');
                    const labelEl = document.getElementById('ssInvSelectedLabel');
                    if (idInput) idInput.value = btn.dataset.invSelect;
                    if (labelEl) labelEl.textContent = '#' + btn.dataset.invSelect + ' · ' + (btn.dataset.invLabel || '');
                    document.getElementById('ssInvActionCard')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                });
            });

            document.querySelectorAll('#tabSsInventory [data-inv-history]').forEach((btn) => {
                btn.addEventListener('click', () => loadMovements(Number(btn.dataset.invHistory)));
            });
        } catch (err) {
            tbody.textContent = '';
            const tr = document.createElement('tr');
            const td = document.createElement('td');
            td.colSpan = 6;
            td.className = 'text-danger small';
            td.appendChild(document.createTextNode(err.message));
            tr.appendChild(td);
            tbody.appendChild(tr);
        }
    }

    async function loadMovements(variantId) {
        const box = document.getElementById('ssInvMovementsBody');
        if (!box || !invApi) return;
        box.innerHTML = '<div class="small text-muted py-2"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading movement ledger for Variant #' + variantId + '…</div>';
        try {
            const rows = await apiGet(invApi + '?action=movements&sale_variant_id=' + encodeURIComponent(String(variantId)) + '&limit=25');
            if (!rows || !rows.length) {
                box.innerHTML = '<div class="mgr-modal-empty py-3"><span class="mgr-modal-empty__icon"><i class="ti ti-history" aria-hidden="true"></i></span><h3>No movements recorded</h3><p>No inventory movements recorded yet for Variant #' + variantId + '.</p></div>';
                return;
            }
            const desktopTable = '<div class="table-responsive mgr-desktop-table"><table class="table table-sm align-middle mb-0"><thead><tr><th>When</th><th>Type</th><th class="text-end">Delta</th><th class="text-end">After</th><th>Reason</th></tr></thead><tbody>'
                + rows.map((m) => {
                    const delta = Number(m.quantity_delta);
                    const deltaClass = delta > 0 ? 'text-success' : (delta < 0 ? 'text-danger' : 'text-muted');
                    return '<tr><td class="small mgr-tabular text-nowrap">' + esc(m.created_at) + '</td><td><span class="mgr-status-pill is-neutral">' + esc(m.movement_type) + '</span></td><td class="text-end fw-semibold mgr-tabular ' + deltaClass + '">' + (delta > 0 ? '+' : '') + delta + '</td><td class="text-end mgr-tabular">' + Number(m.balance_after) + '</td><td class="small">' + esc(m.reason || '—') + '</td></tr>';
                }).join('')
                + '</tbody></table></div>';
            const mobileCards = '<div class="mgr-mobile-cards" aria-label="Inventory movements mobile list">'
                + rows.map((m) => {
                    const delta = Number(m.quantity_delta);
                    const deltaClass = delta > 0 ? 'text-success' : (delta < 0 ? 'text-danger' : 'text-muted');
                    return '<div class="mgr-mobile-card">'
                        + '<div class="mgr-mobile-card__row"><strong class="small mgr-tabular">' + esc(m.created_at) + '</strong><span class="mgr-status-pill is-neutral">' + esc(m.movement_type) + '</span></div>'
                        + '<div class="mgr-mobile-card__row mt-1"><span class="small mgr-tabular">Delta: <strong class="' + deltaClass + '">' + (delta > 0 ? '+' : '') + delta + '</strong></span><span class="small mgr-tabular">After: <strong>' + Number(m.balance_after) + '</strong></span></div>'
                        + '<div class="mgr-mobile-card__meta mt-1">' + esc(m.reason || '—') + '</div>'
                        + '</div>';
                }).join('')
                + '</div>';
            box.innerHTML = '<div class="small fw-semibold mb-2"><i class="ti ti-history me-1" aria-hidden="true"></i>Append-Only Movement Ledger — Variant #' + variantId + '</div>'
                + desktopTable + mobileCards;
        } catch (err) {
            box.innerHTML = '<div class="small text-danger py-2"><i class="ti ti-alert-circle me-1" aria-hidden="true"></i>' + esc(err.message || 'Unable to load movement ledger.') + '</div>';
            notify('error', 'Movement Ledger Error', err.message);
        }
    }

    function setInlineError(inputId, errId, msg) {
        const inp = inputId ? document.getElementById(inputId) : null;
        const box = errId ? document.getElementById(errId) : null;
        if (inp) inp.classList.toggle('is-invalid', Boolean(msg));
        if (box) { box.textContent = msg || ''; box.hidden = !msg; }
    }

    const createCatBtn = document.getElementById('ssBtnCreateCategory');
    if (createCatBtn && canManage) {
        createCatBtn.addEventListener('click', async () => {
            const code = (document.getElementById('ssCatCode')?.value || '').trim().toUpperCase();
            const name = (document.getElementById('ssCatName')?.value || '').trim();
            const sortRaw = (document.getElementById('ssCatSort')?.value || '').trim();
            let codeErr = '', nameErr = '', sortErr = '';
            if (!code) codeErr = 'Category code is required.';
            else if (!/^[A-Z0-9_-]{2,40}$/.test(code)) codeErr = 'Use uppercase letters, numbers, _ or - (no spaces).';
            if (!name) nameErr = 'Category name is required.';
            if (sortRaw !== '' && (!/^\d+$/.test(sortRaw) || parseInt(sortRaw, 10) < 1)) sortErr = 'Sort order must be 1 or greater.';
            setInlineError('ssCatCode', 'ssCatCodeErr', codeErr);
            setInlineError('ssCatName', 'ssCatNameErr', nameErr);
            setInlineError('ssCatSort', 'ssCatSortErr', sortErr);
            if (codeErr || nameErr || sortErr) {
                notify('warning', 'Check Category Details', codeErr || nameErr || sortErr);
                return;
            }
            const sort = sortRaw !== '' ? parseInt(sortRaw, 10) : 100;
            createCatBtn.disabled = true;
            try {
                await apiPost(catApi, { action: 'create', category_code: code, category_name: name, sort_order: sort });
                document.getElementById('ssCatCode').value = '';
                document.getElementById('ssCatName').value = '';
                notify('success', 'Category Created', 'Product category added successfully.');
                await loadCategories();
            } catch (err) {
                notify('error', 'Create Category Failed', err.message);
            } finally {
                createCatBtn.disabled = false;
            }
        });
    }

    const invSubmitBtn = document.getElementById('ssBtnSubmitInventory');
    if (invSubmitBtn && canManage) {
        invSubmitBtn.addEventListener('click', async () => {
            const variantId = parseInt(document.getElementById('ssInvVariantId')?.value || '0', 10);
            const action = document.getElementById('ssInvActionType')?.value || 'stock_in';
            const qtyRaw = (document.getElementById('ssInvQty')?.value || '').trim();
            const qty = /^-?\d+$/.test(qtyRaw) ? parseInt(qtyRaw, 10) : NaN;
            const thresholdRaw = (document.getElementById('ssInvThreshold')?.value || '').trim();
            const reason = (document.getElementById('ssInvReason')?.value || '').trim();
            let errMsg = '';
            if (!variantId) errMsg = 'Select a variant from the table below first.';
            else if (Number.isNaN(qty)) errMsg = 'Enter a valid whole number for Qty / Delta.';
            else if (action === 'stock_in' && qty <= 0) errMsg = 'Stock-In quantity must be greater than 0.';
            else if (action === 'configure_initial' && qty < 0) errMsg = 'Initial stock cannot be negative.';
            else if (action === 'manual_adjustment' && qty === 0) errMsg = 'Manual adjustment delta cannot be 0.';
            else if (thresholdRaw !== '' && (!/^\d+$/.test(thresholdRaw) || parseInt(thresholdRaw, 10) < 0)) errMsg = 'Low threshold must be 0 or greater.';
            else if (reason.length < 3) errMsg = 'Enter a clear reason (at least 3 characters).';
            setInlineError('ssInvQty', 'ssInvErr', errMsg);
            document.getElementById('ssInvReason')?.classList.toggle('is-invalid', reason.length < 3 && Boolean(errMsg));
            if (errMsg) {
                notify('warning', 'Check Stock Movement', errMsg);
                return;
            }
            const payload = { action: action, sale_variant_id: variantId, reason: reason, idempotency_key: uuid() };
            if (action === 'configure_initial') {
                payload.initial_qty = qty;
                payload.low_stock_threshold = thresholdRaw !== '' ? parseInt(thresholdRaw, 10) : 5;
            } else if (action === 'stock_in') {
                payload.quantity = qty;
                if (thresholdRaw !== '') payload.low_stock_threshold = parseInt(thresholdRaw, 10);
            } else {
                payload.quantity_delta = qty;
                if (thresholdRaw !== '') payload.low_stock_threshold = parseInt(thresholdRaw, 10);
            }
            invSubmitBtn.disabled = true;
            try {
                await apiPost(invApi, payload);
                document.getElementById('ssInvQty').value = '';
                document.getElementById('ssInvReason').value = '';
                setInlineError('ssInvQty', 'ssInvErr', '');
                notify('success', 'Inventory Updated', 'Stock movement recorded in the ledger.');
                await loadInventory(document.getElementById('ssInvLowOnly')?.checked === true);
                await loadMovements(variantId);
            } catch (err) {
                notify('error', 'Inventory Update Failed', err.message);
            } finally {
                invSubmitBtn.disabled = false;
            }
        });
    }

    const lowToggle = document.getElementById('ssInvLowOnly');
    if (lowToggle) {
        lowToggle.addEventListener('change', () => loadInventory(lowToggle.checked));
    }

    document.querySelectorAll('#schoolSalesConfigTabs [data-tab-key]').forEach((tabBtn) => {
        tabBtn.addEventListener('shown.bs.tab', () => {
            const key = tabBtn.getAttribute('data-tab-key') || 'categories';
            if (window.history && typeof window.history.replaceState === 'function') {
                try {
                    const url = new URL(window.location.href);
                    url.searchParams.set('tab', key);
                    window.history.replaceState(null, '', url.pathname + url.search + url.hash);
                } catch (e) { /* non-fatal */ }
            }
        });
    });

    loadCategories();
    loadInventory(false);
})();
