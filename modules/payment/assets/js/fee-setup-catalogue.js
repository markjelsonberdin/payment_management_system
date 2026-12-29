/*
 * Fee Catalogue tab (FS-T7), following docs/payment-rebuild/04-ui/fs-t7-t9-fee-setup-mockup.html.
 * Data and every rule come from modules/payment/api/accounting/fee-catalog.php (FeeCatalogService).
 * The screen only offers actions the server would accept and shows the server's messages.
 */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    var page = document.getElementById('feeSetupPage');
    var root = document.getElementById('tab-catalogue');
    if (!page || !root || !document.getElementById('catalogueBody')) return;

    var K = window.FeeSetupKit, esc = K.esc;
    var client = K.api(page.getAttribute('data-catalogue-api'));
    var canManage = page.getAttribute('data-can-manage-fees') === '1';
    var state = { loaded: false, groups: [], codes: [], showArchived: false };
    function $(id) { return document.getElementById(id); }
    function emitMutated() { window.dispatchEvent(new CustomEvent('sms:fee-setup-mutated', { detail: { source: 'catalogue' } })); }
    var CATS = [
        ['ACADEMIC', 'Academic groups', 'ti-school', 'Tuition, laboratory, and other course-related fees billed per semester.'],
        ['NON_ACADEMIC', 'Non-Academic groups', 'ti-building-store', 'Miscellaneous, student services, ID, and other school-wide fees.']
    ];

    // ------------------------------------------------------------------ tab hook
    function onTab(name) {
        var actions = $('cataloguePageActions');
        if (actions) actions.hidden = !(name === 'catalogue' && canManage && state.loaded);
        if (name === 'catalogue' && !state.loaded) load();
    }
    document.querySelectorAll('.fs-tabs [data-tab]').forEach(function (b) {
        b.addEventListener('click', function () { onTab(b.getAttribute('data-tab')); });
    });

    function load() {
        return client.get({ action: 'catalogue' }).then(function (r) {
            $('catalogueLoading').hidden = true;
            if (!r.body || !r.body.ok) { $('catalogueFailed').hidden = false; return r.status === 401 ? K.serverError(r, 'The fee catalogue could not be loaded') : K.loadFailed('The fee catalogue could not be loaded', r.body && r.body.message, reload); }
            $('catalogueFailed').hidden = true;
            state.groups = r.body.data.groups; state.codes = r.body.data.program_codes; state.loaded = true;
            render();
            var active = document.querySelector('.fs-tabs .nav-link.active');
            onTab(active ? active.getAttribute('data-tab') : '');
        }, function () {
            $('catalogueLoading').hidden = true; $('catalogueFailed').hidden = false;
            K.loadFailed('The fee catalogue could not be loaded', null, reload);
        });
    }
    // Load error (FS-UI-R1 "STATES"): an error pop-up with Retry; the tab keeps one muted line and a Retry button.
    function reload() { $('catalogueFailed').hidden = true; $('catalogueLoading').hidden = false; return load(); }

    // ------------------------------------------------------------------ render
    // Only an archived item is tagged; an active one needs no tag (FS-UI-R1).
    function pill(status) { return status === 'Archived' ? '<span class="fs-tag is-gray">Archived</span>' : ''; }
    // A set priority is a tag; an unset one is muted text.
    function priorityChip(g) {
        return g.allocation_priority ? '<span class="fs-chip is-priority">Priority ' + esc(g.allocation_priority) + '</span>' : '<span class="fs-meta fs-priority-unset">Priority not set</span>';
    }    function render() {
        var html = CATS.map(function (c) {
            var gs = state.groups.filter(function (g) { return g.category_code === c[0] && (state.showArchived || g.status === 'Active'); });
            var countLabel = gs.length + (gs.length === 1 ? ' group' : ' groups');
            var emptyHtml = '<div class="fs-cat-empty-card"><p>No ' + esc(c[1].toLowerCase()) + ' yet.' + (canManage ? ' Add a group to define its fee breakdowns.' : '') + '</p>' +
                (canManage ? '<button type="button" class="btn btn-sm btn-outline-primary" data-cat-action="add-group" data-default-cat="' + esc(c[0]) + '"><i class="ti ti-plus" aria-hidden="true"></i>Add group</button>' : '') + '</div>';
            return '<section class="fs-cat-section-card" aria-label="' + esc(c[1]) + '">' +
                '<div class="fs-cat-section-head"><div class="fs-cat-section-id"><span class="fs-cat-section-icon" aria-hidden="true"><i class="ti ' + esc(c[2]) + '"></i></span>' +
                '<div><h2 class="fs-cat-section-title">' + esc(c[1]) + '</h2><p class="fs-cat-section-sub">' + esc(c[3]) + '</p></div></div>' +
                '<span class="fs-chip">' + esc(countLabel) + '</span></div>' +
                '<div class="fs-cat-section-body">' + (gs.length ? gs.map(groupCard).join('') : emptyHtml) + '</div></section>';
        }).join('');
        $('catalogueBody').innerHTML = html;
    }
    function groupCard(g) {
        var arch = g.status === 'Archived', a = [], more = [], gid = g.fee_catalog_group_id;
        var active = g.breakdowns.filter(function (b) { return b.status === 'Active'; });
        // Group header (FS-UI-R1): Edit and Add breakdown visible; Reorder and Archive in the "⋯" menu.
        if (canManage && !arch) {
            // Below 768px the visible buttons move into the "⋯" menu (K.actionSet).
            a.push({ html: btn('edit-group', 'data-group="' + gid + '"', 'Edit'), label: 'Edit', attrs: 'data-cat-action="edit-group" data-group="' + gid + '"' });
            a.push({ html: btn('add-bd', 'data-group="' + gid + '"', 'Add breakdown'), label: 'Add breakdown', attrs: 'data-cat-action="add-bd" data-group="' + gid + '"' });
            if (active.length > 1) more.push({ label: 'Reorder', attrs: 'data-cat-action="reorder" data-group="' + gid + '"' });
            more.push({ label: 'Archive', attrs: 'data-cat-action="archive-group" data-group="' + gid + '"', danger: true });
        }
        if (canManage && arch) a.push({ html: btn('restore-group', 'data-group="' + gid + '"', 'Restore'), label: 'Restore', attrs: 'data-cat-action="restore-group" data-group="' + gid + '"' });
        var bds = g.breakdowns.filter(function (b) { return state.showArchived || b.status === 'Active'; })
            .sort(function (x, y) { return (x.status === 'Archived') - (y.status === 'Archived') || (x.catalog_sort_order || 999) - (y.catalog_sort_order || 999); });
        return '<article class="fs-card fs-group' + (arch ? ' is-archived' : '') + '"><div class="fs-group-head"><div class="fs-group-id">' + priorityChip(g) +
            '<div><h3 class="fs-group-name">' + esc(g.group_name) + ' ' + pill(g.status) + '</h3>' +
            '<div class="fs-group-meta">' + esc(g.description || '') + (g.billing_basis === 'PER_UNIT' ? ' <span class="fs-tag is-outline-gray ms-1">Per unit</span>' : '') + (g.excluded_from_enrollment_priority ? ' <span class="fs-tag is-outline-gray ms-1">Not included in enrollment payments</span>' : '') + '</div></div></div>' +
            '<div class="fs-group-actions">' + K.actionSet(g.group_name, a, more) + '</div></div>' +
            // The number shown is the position among active breakdowns (1..n). Stored numbers may have gaps
            // after an archive; only their order matters. Active rows are sorted first.
            (bds.length ? '<div class="fs-bd-list">' + bds.map(function (b, i) {
                var ba = b.status === 'Archived', items = [];
                // Row actions in a "⋯" menu: Rename and Archive, or Restore for an archived row.
                if (canManage && !arch) items = ba ? [{ label: 'Restore', attrs: 'data-cat-action="restore-bd" data-bd="' + b.fee_id + '"' }]
                    : [{ label: 'Rename', attrs: 'data-cat-action="rename-bd" data-bd="' + b.fee_id + '"' }, { label: 'Archive', attrs: 'data-cat-action="archive-bd" data-bd="' + b.fee_id + '"', danger: true }];
                return '<div class="fs-bd' + (ba ? ' is-archived' : '') + '"><div class="fs-bd-left"><span class="fs-order">' + (ba ? '–' : (i + 1)) + '</span>' +
                    '<span class="fs-line-name">' + esc(b.fee_name) + '</span>' + pill(b.status) + '</div>' +
                    '<div class="fs-bd-actions">' + K.moreMenu(b.fee_name, items) + '</div></div>';
            }).join('') + '</div>' : '<div class="fs-group-note">No breakdowns yet.</div>') + '</article>';
    }
    var CAT_BTN_ICONS = { 'edit-group': 'ti-pencil', 'add-bd': 'ti-plus', 'restore-group': 'ti-arrow-back-up' };
    function btn(action, attr, label) {
        var icon = CAT_BTN_ICONS[action] || '';
        return '<button type="button" class="btn btn-sm btn-outline-primary" data-cat-action="' + action + '" ' + attr + '>' + (icon ? '<i class="ti ' + icon + '" aria-hidden="true"></i>' : '') + esc(label) + '</button>';
    }    $('showArchived').addEventListener('change', function () { state.showArchived = this.checked; render(); });

    function group(id) { return state.groups.filter(function (g) { return String(g.fee_catalog_group_id) === String(id); })[0]; }
    function breakdown(id) { var r = null; state.groups.forEach(function (g) { g.breakdowns.forEach(function (b) { if (String(b.fee_id) === String(id)) r = b; }); }); return r; }

    // ------------------------------------------------------------------ generic form dialog
    var formModal = bootstrap.Modal.getOrCreateInstance($('fcFormModal'));
    var form = null, formCtx = { cid: null };
    function openForm(o) {
        form = o; formCtx.cid = null;
        $('fcFormKicker').textContent = o.context || ''; $('fcFormTitle').textContent = o.title;
        $('fcFormBody').innerHTML = o.html;
        var b = $('fcFormSubmit');
        b.className = 'btn ' + (o.danger ? 'btn-danger' : 'btn-primary');
        b.innerHTML = o.submit; b.dataset.busy = o.busy || 'Saving…'; b.setAttribute('aria-busy', 'false'); b.disabled = false;
        formModal.show();
        if (o.after) o.after();
        formGate();
    }
    // Main button disabled until the required fields are valid (FS-UI-R1 "DIALOGS").
    var formGate = K.gate($('fcFormModal'), $('fcFormSubmit'), function () { return !!form && !(form.check && form.check()); });
    $('fcFormSubmit').addEventListener('click', function () {
        var problem = form.check ? form.check() : null;
        if (problem) return K.notify('warning', problem[0], problem[1]);
        var req = form.request();
        K.submit(this, formCtx, client, req.action, req.body, form.failTitle, function (r) {
            if (r.body && r.body.ok) {
                emitMutated();
                // Show the result only after the form has fully closed: a pop-up opened during the closing
                // animation can leave the form unable to open again (Bootstrap ignores show() mid-transition).
                var done = form;
                afterHidden(function () { load().then(function () { K.notify('success', done.doneTitle, done.doneMessage(r.body.data)); }); });
                formModal.hide();
            } else {
                if (r.status === 404 || (r.body && r.body.error === 'CATALOG_CONCURRENCY_CONFLICT')) load();
                K.serverError(r, form.failTitle);
            }
        });
    });
    function afterHidden(fn) {
        var el = $('fcFormModal');
        el.addEventListener('hidden.bs.modal', function once() { el.removeEventListener('hidden.bs.modal', once); fn(); });
    }
    function input(id, label, value, extra) {
        return '<div class="mb-3"><label class="form-label" for="' + id + '">' + label + ' <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label><input class="form-control" id="' + id + '" value="' + esc(value || '') + '"' + (extra || '') + '></div>';
    }
    function reasonField(placeholder) {
        return '<label class="form-label" for="fcReason">Reason <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></label><textarea class="form-control" id="fcReason" rows="3" maxlength="500" placeholder="' + esc(placeholder) + '"></textarea>';
    }
    /** One muted 13px line inside a dialog (no coloured box). */
    function noteInfo(html) { return '<p class="fs-dialog-note mt-3 mb-0">' + html + '</p>'; }
    function optional(id, label, value) {
        return '<div class="mb-3"><label class="form-label" for="' + id + '">' + label + ' <span class="fs-optional">(optional)</span> <span class="pms-opt-badge">Optional</span></label><input class="form-control" id="' + id + '" maxlength="500" value="' + esc(value || '') + '"></div>';
    }
    function reason() { return $('fcReason').value.trim(); }
    function needReason() { return reason() ? null : ['Add a reason', 'Please enter a reason for this change.']; }

    function addGroup(defaultCat) {
        openForm({ title: 'Add group', submit: '<i class="ti ti-plus me-1" aria-hidden="true"></i>Add group', failTitle: 'The group was not added',
            html: '<div class="mb-3" role="radiogroup" aria-labelledby="fcCatLabel"><span class="form-label d-block" id="fcCatLabel">Category <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></span>' +
                '<div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="fcCat" id="fcCatA" value="ACADEMIC"' + (defaultCat === 'ACADEMIC' ? ' checked' : '') + '><label class="form-check-label" for="fcCatA">Academic</label></div>' +
                '<div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="fcCat" id="fcCatN" value="NON_ACADEMIC"' + (defaultCat === 'NON_ACADEMIC' ? ' checked' : '') + '><label class="form-check-label" for="fcCatN">Non-academic</label></div>' +
                '<div class="fs-lock-hint">Can\'t be changed later.</div></div>' +
                input('fcName', 'Name', '', ' maxlength="100" autocomplete="off"') +
                optional('fcDesc', 'Description', '') +
                '<div class="mb-3" role="radiogroup" aria-labelledby="fcEnrLabel"><span class="form-label d-block" id="fcEnrLabel">Include in enrollment payments? <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></span>' +
                '<div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="fcEnr" id="fcEnrY" value="yes"><label class="form-check-label" for="fcEnrY">Yes</label></div>' +
                '<div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="fcEnr" id="fcEnrN" value="no"><label class="form-check-label" for="fcEnrN">No</label></div></div>' +
                '<div class="mb-3" role="radiogroup" aria-labelledby="fcBasisLabel"><span class="form-label d-block" id="fcBasisLabel">Billing basis <span class="fs-required">*</span> <span class="pms-req-badge">Required</span></span>' +
                '<div class="form-check"><input class="form-check-input" type="radio" name="fcBasis" id="fcBasisF" value="FIXED" checked><label class="form-check-label" for="fcBasisF">Fixed amount per term</label></div>' +
                '<div class="form-check"><input class="form-check-input" type="radio" name="fcBasis" id="fcBasisU" value="PER_UNIT"><label class="form-check-label" for="fcBasisU">Per unit (requires Registrar unit load)</label></div></div>' +
                reasonField('Why is this group being added?'),
            check: function () {
                var miss = [];
                if (!document.querySelector('[name=fcCat]:checked')) miss.push('the category');
                if (!$('fcName').value.trim()) miss.push('the group name');
                if (!document.querySelector('[name=fcEnr]:checked')) miss.push('whether it is included in enrollment payments');
                if (!reason()) miss.push('a reason');
                return miss.length ? ['Some details are missing', 'Please choose or enter ' + K.joinWords(miss) + '.'] : null;
            },
            request: function () {
                var basisEl = document.querySelector('[name=fcBasis]:checked');
                return { action: 'create_group', body: { data: { category_code: document.querySelector('[name=fcCat]:checked').value, group_name: $('fcName').value,
                    description: $('fcDesc').value.trim() || null, excluded_from_enrollment_priority: document.querySelector('[name=fcEnr]:checked').value === 'no',
                    billing_basis: basisEl ? basisEl.value : 'FIXED', reason: reason() } } };
            },
            doneTitle: 'Group added', doneMessage: function (d) { return d.group_name + ' was added. Add its breakdowns next.'; } });
    }
    function editGroup(g) {
        var basis = g.billing_basis === 'PER_UNIT' ? 'PER_UNIT' : 'FIXED';
        openForm({ title: 'Edit group', context: g.group_name, submit: '<i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save', failTitle: 'The group was not saved',
            html: input('fcName', 'Name', g.group_name, ' maxlength="100"') +
                optional('fcDesc', 'Description', g.description) +
                '<div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" id="fcExcl"' + (g.excluded_from_enrollment_priority ? ' checked' : '') + '><label class="form-check-label" for="fcExcl">Not included in enrollment payments</label></div>' +
                '<div class="mb-3" role="radiogroup" aria-labelledby="fcBasisLabel"><span class="form-label d-block" id="fcBasisLabel">Billing basis <span class="fs-required">*</span></span>' +
                '<div class="form-check"><input class="form-check-input" type="radio" name="fcBasis" id="fcBasisF" value="FIXED"' + (basis === 'FIXED' ? ' checked' : '') + '><label class="form-check-label" for="fcBasisF">Fixed amount per term</label></div>' +
                '<div class="form-check"><input class="form-check-input" type="radio" name="fcBasis" id="fcBasisU" value="PER_UNIT"' + (basis === 'PER_UNIT' ? ' checked' : '') + '><label class="form-check-label" for="fcBasisU">Per unit (requires Registrar unit load)</label></div></div>' +
                reasonField('Why is this changing?') + noteInfo('The new name is used in drafts only. Active schedules and bills keep the old name.'),
            check: function () { return $('fcName').value.trim() ? needReason() : ['Add a name', 'Please enter the group name.']; },
            request: function () {
                var basisEl = document.querySelector('[name=fcBasis]:checked');
                return { action: 'update_group', body: { fee_catalog_group_id: g.fee_catalog_group_id, data: { group_name: $('fcName').value, description: $('fcDesc').value.trim() || null,
                    excluded_from_enrollment_priority: $('fcExcl').checked, billing_basis: basisEl ? basisEl.value : 'FIXED', reason: reason() } } };
            },
            doneTitle: 'Group saved', doneMessage: function () { return 'Your changes were saved and recorded.'; } });
    }
    function addBreakdown(g) {
        openForm({ context: g.group_name, title: 'Add a breakdown', submit: '<i class="ti ti-plus me-1" aria-hidden="true"></i>Add breakdown', failTitle: 'The breakdown was not added',
            html: input('fcName', 'Breakdown name', '', ' maxlength="100" autocomplete="off"') + reasonField('Why is this breakdown being added?') +
                noteInfo('Amounts are set in each term\'s schedule, not here. The new breakdown goes last in the order.'),
            check: function () { return $('fcName').value.trim() ? needReason() : ['Add a name', 'Please enter the breakdown name.']; },
            request: function () { return { action: 'create_breakdown', body: { data: { fee_catalog_group_id: g.fee_catalog_group_id, fee_name: $('fcName').value, reason: reason() } } }; },
            doneTitle: 'Breakdown added', doneMessage: function (d) { return d.fee_name + ' was added to ' + g.group_name + '.'; } });
    }
    function renameBreakdown(b) {
        openForm({ title: 'Rename ' + b.fee_name, submit: '<i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save', failTitle: 'The breakdown was not renamed',
            html: input('fcName', 'Breakdown name', b.fee_name, ' maxlength="100"') + reasonField('Why is this changing?') +
                noteInfo('The new name is used in drafts only. Active schedules and bills keep the old name. A breakdown cannot move to another group.'),
            check: function () { return $('fcName').value.trim() ? needReason() : ['Add a name', 'Please enter the breakdown name.']; },
            request: function () { return { action: 'update_breakdown', body: { fee_id: b.fee_id, data: { fee_name: $('fcName').value, reason: reason() } } }; },
            doneTitle: 'Breakdown renamed', doneMessage: function () { return 'Your change was saved and recorded.'; } });
    }
    function archive(kind, item) {
        var name = kind === 'group' ? item.group_name : item.fee_name;
        var owner = kind === 'group' ? null : state.groups.filter(function (x) { return x.breakdowns.indexOf(item) !== -1; })[0];
        openForm({ title: 'Archive ' + name + '?', context: owner ? owner.group_name : 'Fee group', danger: true,
            submit: '<i class="ti ti-archive me-1" aria-hidden="true"></i>Archive', busy: 'Archiving…', failTitle: 'It was not archived',
            html: reasonField('Why is this being archived?') + noteInfo((kind === 'group' ? 'The group is no longer offered in new drafts.' : 'The breakdown is no longer offered in new drafts.') +
                ' Active schedules and bills that use it are not changed. You can restore it later.'),
            check: needReason,
            request: function () {
                return kind === 'group' ? { action: 'archive_group', body: { fee_catalog_group_id: item.fee_catalog_group_id, data: { reason: reason(), confirm: true } } }
                    : { action: 'archive_breakdown', body: { fee_id: item.fee_id, data: { reason: reason(), confirm: true } } };
            },
            doneTitle: 'Archived', doneMessage: function () { return name + ' was archived. It can be restored later.'; } });
    }
    function restore(kind, item) {
        var name = kind === 'group' ? item.group_name : item.fee_name;
        openForm({ title: 'Restore ' + name + '?', submit: '<i class="ti ti-arrow-back-up me-1" aria-hidden="true"></i>Restore', failTitle: 'It was not restored',
            html: reasonField('Why is this being restored?') + noteInfo('It becomes available again for new drafts only. It is not added back to any schedule.'),
            check: needReason,
            request: function () {
                return kind === 'group' ? { action: 'restore_group', body: { fee_catalog_group_id: item.fee_catalog_group_id, data: { reason: reason() } } }
                    : { action: 'restore_breakdown', body: { fee_id: item.fee_id, data: { reason: reason() } } };
            },
            doneTitle: 'Restored', doneMessage: function () { return name + ' can be used in new drafts again.'; } });
    }
    function setPriority() {
        var gs = state.groups.filter(function (g) { return g.status === 'Active'; });
        if (!gs.length) return K.notify('info', 'No groups yet', 'Add a group first.');
        openForm({ title: 'Set payment priority', submit: '<i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save priority', failTitle: 'The priority was not saved',
            html: '<p class="fs-meta mt-0">When a student pays part of a balance, groups with a lower number are paid first. Leave blank if not decided yet.</p>' +
                gs.map(function (g) {
                    return '<div class="d-flex align-items-center justify-content-between gap-3 mb-2"><label class="form-label m-0" for="fcPr' + g.fee_catalog_group_id + '">' + esc(g.group_name) +
                        (g.excluded_from_enrollment_priority ? ' <span class="fs-chip ms-1">Not in enrollment payments</span>' : '') + '</label>' +
                        '<input class="form-control form-control-sm text-end" style="width:5.5rem" inputmode="numeric" id="fcPr' + g.fee_catalog_group_id + '" value="' + esc(g.allocation_priority || '') + '"></div>';
                }).join('') + reasonField('Why is the order changing?'),
            check: function () {
                var bad = gs.some(function (g) { var v = $('fcPr' + g.fee_catalog_group_id).value.trim(); return v !== '' && !/^[1-9]\d{0,3}$/.test(v); });
                return bad ? ['Check the numbers', 'Priority numbers are whole numbers from 1.'] : needReason();
            },
            request: function () {
                return { action: 'set_group_priorities', body: { data: { reason: reason(), priorities: gs.map(function (g) {
                    var v = $('fcPr' + g.fee_catalog_group_id).value.trim();
                    return { fee_catalog_group_id: g.fee_catalog_group_id, allocation_priority: v === '' ? null : parseInt(v, 10) };
                }) } } };
            },
            doneTitle: 'Priority saved', doneMessage: function () { return 'Payment priority was saved and recorded.'; } });
    }
    function reorder(g) {
        var order = g.breakdowns.filter(function (b) { return b.status === 'Active'; }).sort(function (a, b) { return (a.catalog_sort_order || 999) - (b.catalog_sort_order || 999); });
        function rows() {
            // Numbered rows: a drag handle (mouse, or Up/Down arrow keys on the handle) and up/down ghost icon buttons.
            return order.map(function (b, i) {
                return '<div class="fs-sort-row" data-i="' + i + '" data-sort="' + i + '">' +
                    '<button type="button" class="fs-drag" draggable="true" aria-label="Reorder ' + esc(b.fee_name) + '. Use the Up and Down arrow keys." title="Drag to reorder"><i class="ti ti-grip-vertical" aria-hidden="true"></i></button>' +
                    '<span class="fs-order">' + (i + 1) + '</span><span class="fs-line-name">' + esc(b.fee_name) + '</span>' +
                    '<span class="fs-sort-moves"><button type="button" class="btn btn-sm fs-btn-ghost fs-icon-btn" data-up aria-label="Move ' + esc(b.fee_name) + ' up" title="Move up"' + (i ? '' : ' disabled') + '><i class="ti ti-chevron-up" aria-hidden="true"></i></button>' +
                    '<button type="button" class="btn btn-sm fs-btn-ghost fs-icon-btn" data-down aria-label="Move ' + esc(b.fee_name) + ' down" title="Move down"' + (i < order.length - 1 ? '' : ' disabled') + '><i class="ti ti-chevron-down" aria-hidden="true"></i></button></span></div>';
            }).join('');
        }
        openForm({ context: g.group_name, title: 'Reorder fees', submit: '<i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save order', failTitle: 'The order was not saved',
            html: '<div id="fcOrder" class="fs-sort-list mb-3">' + rows() + '</div>' + reasonField('Why is the order changing?'),
            check: needReason,
            request: function () { return { action: 'set_breakdown_order', body: { fee_catalog_group_id: g.fee_catalog_group_id, data: { reason: reason(), fee_ids: order.map(function (b) { return b.fee_id; }) } } }; },
            doneTitle: 'Order saved', doneMessage: function () { return 'The breakdown order of ' + g.group_name + ' was saved.'; },
            after: function () {
                $('fcOrder').addEventListener('click', function (e) {
                    var row = e.target.closest('[data-i]'); if (!row) return;
                    var i = +row.getAttribute('data-i'), j = e.target.closest('[data-up]') ? i - 1 : e.target.closest('[data-down]') ? i + 1 : i;
                    if (j !== i && j >= 0 && j < order.length) {
                        var up = !!e.target.closest('[data-up]'), t = order[i]; order[i] = order[j]; order[j] = t; $('fcOrder').innerHTML = rows();
                        // Keep focus on the same control of the moved row; at the end of the list, on its handle.
                        var same = $('fcOrder').querySelector('[data-i="' + j + '"] ' + (up ? '[data-up]' : '[data-down]'));
                        (same && !same.disabled ? same : $('fcOrder').querySelector('[data-i="' + j + '"] .fs-drag')).focus();
                    }
                });
                K.sortable($('fcOrder'), function (from, to) { K.move(order, from, to); $('fcOrder').innerHTML = rows(); });
            } });
    }

    // ------------------------------------------------------------------ program codes drawer
    var codesPanel = bootstrap.Offcanvas.getOrCreateInstance($('fcCodesPanel'));
    var codeCtx = { cid: null };
    function renderCodes() {
        $('fcCodesList').innerHTML = state.codes.length ? state.codes.map(function (p) {
            var arch = p.status === 'Archived';
            return '<div class="fs-code-row' + (arch ? ' is-archived' : '') + '"><div><strong>' + esc(p.program_code) + '</strong><div class="fs-dialog-sub m-0">' + esc(p.program_name) + '</div></div>' +
                '<div class="d-flex gap-2 align-items-center">' + pill(p.status) + (canManage && !arch ? '<button type="button" class="btn btn-sm btn-outline-secondary" data-archive-code="' + esc(p.program_code) + '" data-busy="Archiving…"><i class="ti ti-archive" aria-hidden="true"></i>Archive</button>' : '') + '</div></div>';
        }).join('') : '<div class="fs-group-note px-0">No program codes yet.</div>';
    }
    $('fcCodesList').addEventListener('click', function (e) {
        var b = e.target.closest('[data-archive-code]'); if (!b || b.getAttribute('aria-busy') === 'true') return;
        var code = b.getAttribute('data-archive-code'), reasons = { 'Program closed': 'Program closed', 'Added by mistake': 'Added by mistake', 'Code changed by the Registrar': 'Code changed by the Registrar' };
        var ctx = b._archiveCtx || (b._archiveCtx = { cid: null });
        window.smsPopup.confirm({ tone: 'danger', icon: 'ti-archive', title: 'Archive ' + code + '?', message: 'It can no longer be chosen in new drafts. Schedules that already use it are not changed.',
            reasons: reasons, reasonLabel: 'Reason', actionLabel: 'Yes, archive', actionIcon: 'ti-archive' }).then(function (r) {
            if (!r) return;
            K.submit(b, ctx, client, 'archive_program_code', { data: { program_code: code, reason: r.reason, confirm: true } }, 'The program code was not archived', function (res) {
                if (res.body && res.body.ok) {
                    emitMutated();
                    load().then(function () { renderCodes(); K.notify('success', 'Program code archived', code + ' was archived.'); });
                } else K.serverError(res, 'The program code was not archived');
            });
        });
    });
    var codeAddBtn = $('fcCodeAdd');
    if (canManage && codeAddBtn) {
        var codeGate = K.gate($('fcCodesPanel'), codeAddBtn, function () {
            var rawCode = $('fcCode').value.trim();
            var errEl = $('fcCodeErr');
            var codeBad = rawCode !== '' && !/^[A-Z0-9_-]{2,60}$/.test(rawCode);
            if (errEl) {
                errEl.textContent = codeBad ? 'Code must use uppercase letters, numbers, _ or - (no spaces, e.g. BSIT).' : '';
                errEl.hidden = !codeBad;
            }
            $('fcCode').classList.toggle('is-invalid', codeBad);
            return !!(rawCode && !codeBad && $('fcCodeName').value.trim() && $('fcCodeReason').value.trim());
        });
        codeGate();
        codeAddBtn.addEventListener('click', function () {
            var code = $('fcCode').value.trim(), name = $('fcCodeName').value.trim(), why = $('fcCodeReason').value.trim();
            if (!code || !name || !why) return K.notify('warning', 'Some details are missing', 'Please enter the code, the program name, and a reason.');
            if (!/^[A-Z0-9_-]{2,60}$/.test(code)) return K.notify('warning', 'Invalid program code', 'Use uppercase letters, numbers, underscore, or hyphen with no spaces (e.g. BSIT).');
            K.submit(this, codeCtx, client, 'add_program_code', { data: { program_code: code, program_name: name, reason: why } }, 'The program code was not added', function (r) {
                if (r.body && r.body.ok) {
                    emitMutated();
                    ['fcCode', 'fcCodeName', 'fcCodeReason'].forEach(function (id) { $(id).value = ''; });
                    load().then(function () { renderCodes(); K.notify('success', 'Program code added', r.body.data.program_code + ' can now be chosen in drafts.'); });
                } else K.serverError(r, 'The program code was not added');
            });
        });
    }

    // ------------------------------------------------------------------ events
    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-cat-action]'); if (!el) return;
        var a = el.getAttribute('data-cat-action'), g = group(el.getAttribute('data-group')), b = breakdown(el.getAttribute('data-bd'));
        if (a === 'add-group') addGroup(el.getAttribute('data-default-cat') || '');
        else if (a === 'priority') setPriority();
        else if (a === 'codes') { renderCodes(); codesPanel.show(); }
        else if (a === 'edit-group') editGroup(g);
        else if (a === 'add-bd') addBreakdown(g);
        else if (a === 'reorder') reorder(g);
        else if (a === 'archive-group') archive('group', g);
        else if (a === 'restore-group') restore('group', g);
        else if (a === 'rename-bd') renameBreakdown(b);
        else if (a === 'archive-bd') archive('breakdown', b);
        else if (a === 'restore-bd') restore('breakdown', b);
        else if (a === 'reload') reload();
    });

    var current = document.querySelector('.fs-tabs .nav-link.active');
    if (current && current.getAttribute('data-tab') === 'catalogue') load();
});
