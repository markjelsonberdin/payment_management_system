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
            window.smsPopup.notify(type, title, message);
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
        if (!tbody || !catApi) return;
        try {
            const rows = await apiGet(catApi);
            if (!rows || !rows.length) {
                tbody.innerHTML = '<tr><td colspan="5" class="text-muted text-center py-3">No categories configured yet.</td></tr>';
                return;
            }
            tbody.innerHTML = rows.map((c) => {
                const active = String(c.status || '').toUpperCase() === 'ACTIVE';
                const nextStatus = active ? 'INACTIVE' : 'ACTIVE';
                const toggleLabel = active ? 'Deactivate' : 'Activate';
                const badge = active ? 'bg-success-subtle text-success-emphasis' : 'bg-secondary-subtle text-secondary-emphasis';
                return '<tr>'
                    + '<td class="font-monospace small">' + esc(c.category_code) + '</td>'
                    + '<td class="fw-semibold">' + esc(c.category_name) + '</td>'
                    + '<td>' + esc(c.sort_order) + '</td>'
                    + '<td><span class="badge ' + badge + '">' + esc(c.status) + '</span></td>'
                    + '<td class="text-end">'
                    + (canManage
                        ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-cat-toggle="' + Number(c.sale_category_id) + '" data-next-status="' + nextStatus + '">' + toggleLabel + '</button>'
                        : '<span class="text-muted small">View only</span>')
                    + '</td></tr>';
            }).join('');

            tbody.querySelectorAll('[data-cat-toggle]').forEach((btn) => {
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
        if (!tbody || !invApi) return;
        try {
            const action = lowStockOnly ? 'low_stock' : 'overview';
            const rows = await apiGet(invApi + '?action=' + action);
            if (!rows || !rows.length) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-muted text-center py-3">' + (lowStockOnly ? 'No low-stock alerts.' : 'No school item variants found.') + '</td></tr>';
                return;
            }
            tbody.innerHTML = rows.map((r) => {
                const qty = Number(r.stock_on_hand ?? 0);
                const threshold = Number(r.low_stock_threshold ?? 5);
                const low = Number(r.is_low_stock ?? (qty <= threshold ? 1 : 0)) === 1;
                const badge = low ? '<span class="badge bg-danger ms-1">Low Stock</span>' : '<span class="badge bg-success-subtle text-success-emphasis ms-1">OK</span>';
                return '<tr>'
                    + '<td><div class="fw-semibold">' + esc(r.item_name || ('Item #' + r.sale_item_id)) + '</div><small class="text-muted">' + esc(r.variant_name || ('Variant #' + r.sale_variant_id)) + '</small></td>'
                    + '<td class="small text-muted">' + esc(r.category_name || '—') + '</td>'
                    + '<td class="text-end fw-bold">' + qty + badge + '</td>'
                    + '<td class="text-end">' + threshold + '</td>'
                    + '<td class="small text-muted">' + esc(r.updated_at || 'Not configured') + '</td>'
                    + '<td class="text-end">'
                    + '<div class="btn-group btn-group-sm">'
                    + (canManage
                        ? '<button type="button" class="btn btn-outline-primary" data-inv-select="' + Number(r.sale_variant_id) + '" data-inv-label="' + esc((r.item_name || '') + ' — ' + (r.variant_name || '')) + '">Manage Stock</button>'
                        : '')
                    + '<button type="button" class="btn btn-outline-secondary" data-inv-history="' + Number(r.sale_variant_id) + '">Ledger</button>'
                    + '</div></td></tr>';
            }).join('');

            tbody.querySelectorAll('[data-inv-select]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    const idInput = document.getElementById('ssInvVariantId');
                    const labelEl = document.getElementById('ssInvSelectedLabel');
                    if (idInput) idInput.value = btn.dataset.invSelect;
                    if (labelEl) labelEl.textContent = '#' + btn.dataset.invSelect + ' · ' + (btn.dataset.invLabel || '');
                    document.getElementById('ssInvActionCard')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                });
            });

            tbody.querySelectorAll('[data-inv-history]').forEach((btn) => {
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
        try {
            const rows = await apiGet(invApi + '?action=movements&sale_variant_id=' + encodeURIComponent(String(variantId)) + '&limit=25');
            if (!rows || !rows.length) {
                box.innerHTML = '<p class="small text-muted mb-0">No inventory movements recorded yet for Variant #' + variantId + '.</p>';
                return;
            }
            box.innerHTML = '<div class="small fw-semibold mb-2">Append-Only Movement Ledger — Variant #' + variantId + '</div>'
                + '<div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>When</th><th>Type</th><th class="text-end">Delta</th><th class="text-end">After</th><th>Reason</th></tr></thead><tbody>'
                + rows.map((m) => '<tr><td class="small">' + esc(m.created_at) + '</td><td><span class="badge bg-light text-dark border">' + esc(m.movement_type) + '</span></td><td class="text-end fw-semibold">' + (Number(m.quantity_delta) > 0 ? '+' : '') + Number(m.quantity_delta) + '</td><td class="text-end">' + Number(m.balance_after) + '</td><td class="small">' + esc(m.reason || '—') + '</td></tr>').join('')
                + '</tbody></table></div>';
        } catch (err) {
            notify('error', 'Movement Ledger Error', err.message);
        }
    }

    const createCatBtn = document.getElementById('ssBtnCreateCategory');
    if (createCatBtn && canManage) {
        createCatBtn.addEventListener('click', async () => {
            const code = (document.getElementById('ssCatCode')?.value || '').trim();
            const name = (document.getElementById('ssCatName')?.value || '').trim();
            const sort = parseInt(document.getElementById('ssCatSort')?.value || '100', 10) || 100;
            if (!code || !name) {
                notify('warning', 'Category Details Required', 'Enter both Category Code and Category Name.');
                return;
            }
            createCatBtn.disabled = true;
            try {
                await apiPost(catApi, { action: 'create', category_code: code, category_name: name, sort_order: sort });
                document.getElementById('ssCatCode').value = '';
                document.getElementById('ssCatName').value = '';
                notify('success', 'Category Created', 'Flexible School Sales category added.');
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
            const qty = parseInt(document.getElementById('ssInvQty')?.value || '0', 10);
            const thresholdRaw = (document.getElementById('ssInvThreshold')?.value || '').trim();
            const reason = (document.getElementById('ssInvReason')?.value || '').trim();
            if (!variantId || !reason) {
                notify('warning', 'Required Fields Missing', 'Select a variant and provide a documented reason.');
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
                document.getElementById('ssInvReason').value = '';
                notify('success', 'Inventory Updated', 'Stock movement recorded in append-only ledger.');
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

    loadCategories();
    loadInventory(false);
})();
