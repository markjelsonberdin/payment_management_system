/*
 * Fee Schedule tab (FS-T8) and Copy Schedule (FS-T9), following
 * docs/payment-rebuild/04-ui/fs-t7-t9-fee-setup-mockup.html (owner-approved 2026-11-14) and FS-UI-R1.
 *
 * Data and every rule come from modules/payment/api/accounting/fee-schedule.php (FeeScheduleVersionService).
 * Amounts are text from the server; the live total in the editor is computed in whole centavos (never
 * floating point) only as a preview. The server checks and computes everything again.
 */
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    var page = document.getElementById('feeSetupPage');
    if (!page || !document.getElementById('scheduleBody')) return;
    var K = window.FeeSetupKit, esc = K.esc;
    var client = K.api(page.getAttribute('data-schedule-api'));
    var catalogueClient = K.api(page.getAttribute('data-catalogue-api'));
    var canManage = page.getAttribute('data-can-manage-fees') === '1';
    var canActivate = page.getAttribute('data-can-activate-fees') === '1';
    var canManageTerms = page.getAttribute('data-can-manage-terms') === '1';
    var initialTermAttr = parseInt(page.getAttribute('data-initial-term-id') || '0', 10);
    var state = { loaded: false, dirty: false, terms: [], termId: initialTermAttr > 0 ? initialTermAttr : null, schedule: null, catalogue: [], programs: [] };
    function syncTermUrl(termId) {
        if (!termId || !window.history || typeof window.history.replaceState !== 'function') return;
        try {
            var url = new URL(window.location.href);
            url.searchParams.set('tab', 'schedule');
            url.searchParams.set('term_id', String(termId));
            window.history.replaceState(null, '', url.pathname + url.search + url.hash);
        } catch (e) { /* non-fatal */ }
    }
    function $(id) { return document.getElementById(id); }
    var SEM = { '1st': '1st Semester', '2nd': '2nd Semester', 'Summer': 'Summer' };
    var WORD = { UPCOMING: 'Upcoming', OPEN: 'Open', CLOSED: 'Closed', ARCHIVED: 'Archived' };
    var PILL = { OPEN: ['is-success', 'ti-door-enter'], UPCOMING: ['is-info', 'ti-clock'], CLOSED: ['is-muted', 'ti-lock'], ARCHIVED: ['is-muted', 'ti-archive'],
        Draft: ['is-warning', 'ti-pencil'], Active: ['is-success', 'ti-circle-check'], Superseded: ['is-muted', 'ti-history'], Archived: ['is-muted', 'ti-archive'] };
    function pill(key, text) { var p = PILL[key] || ['is-muted', 'ti-point']; return '<span class="payment-status ' + p[0] + '"><i class="ti ' + p[1] + '" aria-hidden="true"></i>' + esc(text || WORD[key] || key) + '</span>'; }
    function term(id) { return state.terms.filter(function (t) { return t.academic_term_id === id; })[0]; }
    function termText(t) { return t ? K.termContext(t.semester_type, t.ay_code) : ''; }
    function editable(t) { return t.status === 'UPCOMING' || t.status === 'OPEN'; }
    // Preview only: whole centavos from text, never floating point (matches server AMOUNT_PATTERN).
    function cents(s) { var m = /^(0|[1-9]\d{0,7})(?:\.(\d{1,2}))?$/.exec(String(s).trim()); return m ? parseInt(m[1], 10) * 100 + parseInt((m[2] || '0').padEnd(2, '0'), 10) : null; }
    function centsText(c) { var s = String(c).padStart(3, '0'); return s.slice(0, -2) + '.' + s.slice(-2); }

    // ------------------------------------------------------------------ tab hook and load
    window.addEventListener('sms:fee-setup-mutated', function () {
        state.dirty = true;
    });
    function onTab(name) {
        var a = $('schedulePageActions');
        if (a) a.hidden = !(name === 'schedule' && canManage && state.loaded && state.terms.length > 0);
        if (name === 'schedule' && !state.loaded) { state.dirty = false; loadAll(); }
        else if (name === 'schedule' && state.loaded && state.dirty) { state.dirty = false; loadAll(); }
        else if (name === 'schedule' && state.loaded && state.termId) syncTermUrl(state.termId);
    }
    document.querySelectorAll('.fs-tabs [data-tab]').forEach(function (b) { b.addEventListener('click', function () { onTab(b.getAttribute('data-tab')); }); });

    function loadAll() {
        return Promise.all([client.get({ action: 'terms' }), catalogueClient.get({ action: 'catalogue' })]).then(function (rs) {
            if (!rs[0].body || !rs[0].body.ok) throw rs[0];
            state.terms = rs[0].body.data;
            if (rs[1].body && rs[1].body.ok) {
                state.catalogue = rs[1].body.data.groups;
                state.programs = rs[1].body.data.program_codes.filter(function (p) { return p.status === 'Active'; }).map(function (p) { return p.program_code; });
            }
            if (!state.termId || !term(state.termId)) {
                var open = state.terms.filter(function (t) { return t.status === 'OPEN'; })[0];
                var upcoming = state.terms.filter(function (t) { return t.status === 'UPCOMING'; });
                state.termId = (open || upcoming[upcoming.length - 1] || state.terms[0] || {}).academic_term_id || null;
            }
            state.loaded = true;
            return loadSchedule();
        }).catch(function (r) { failed(r); });
    }
    /** Load error (FS-UI-R1 "STATES"): an error pop-up with Retry; the tab keeps one muted line and a Retry button. */
    function failed(r) {
        $('scheduleLoading').hidden = true;
        $('scheduleBody').innerHTML = '<div class="fs-empty"><p class="fs-meta">The fee schedule could not be loaded.</p><button type="button" class="btn btn-sm btn-outline-primary" data-sch-action="reload"><i class="ti ti-refresh" aria-hidden="true"></i>Retry</button></div>';
        if (r && r.status === 401) return K.serverError(r, 'The fee schedule could not be loaded');
        K.loadFailed('The fee schedule could not be loaded', r && r.body && r.body.message ? r.body.message : null, reload);
    }
    function reload() { $('scheduleBody').innerHTML = ''; $('scheduleLoading').hidden = false; return state.loaded ? loadSchedule() : loadAll(); }
    function loadSchedule() {
        renderTermBar();
        if (!state.termId) {
            $('scheduleLoading').hidden = true;
            $('scheduleBody').innerHTML = noTermsLine();
            var a = $('schedulePageActions');
            if (a) a.hidden = true;
            return Promise.resolve();
        }
        return client.get({ action: 'schedule', academic_term_id: state.termId }).then(function (r) {
            $('scheduleLoading').hidden = true;
            if (!r.body || !r.body.ok) return failed(r);
            state.schedule = r.body.data;
            render();
            var active = document.querySelector('.fs-tabs .nav-link.active');
            onTab(active ? active.getAttribute('data-tab') : '');
        }, function () { failed(null); });
    }
    function noTermsLine() {
        return '<div class="fs-empty"><p class="fs-meta">No academic terms yet. Add an academic year and its terms first.</p>' +
            (canManageTerms ? '<button type="button" class="btn btn-sm btn-outline-primary" data-sch-action="goto-terms"><i class="ti ti-calendar-plus" aria-hidden="true"></i>Go to Academic Terms</button>' : '') + '</div>';
    }

    // ------------------------------------------------------------------ term bar
    function renderTermBar() {
        var t = term(state.termId);
        // One select for every term, grouped by academic year, newest first (FS-UI-R1).
        var ays = []; state.terms.forEach(function (x) { if (ays.indexOf(x.ay_code) === -1) ays.push(x.ay_code); });
        ays.sort().reverse();
        var rank = { 'Summer': 3, '2nd': 2, '1st': 1 };
        $('tbTerm').innerHTML = ays.map(function (a) {
            var ts = state.terms.filter(function (x) { return x.ay_code === a; }).sort(function (x, y) { return (rank[y.semester_type] || 0) - (rank[x.semester_type] || 0); });
            return '<optgroup label="AY ' + esc(a.replace('-', '–')) + '">' + ts.map(function (x) {
                return '<option value="' + x.academic_term_id + '"' + (x.academic_term_id === state.termId ? ' selected' : '') + '>' + esc(K.termContext(x.semester_type, x.ay_code)) + '</option>';
            }).join('') + '</optgroup>';
        }).join('');
        $('tbStatus').innerHTML = t ? pill(t.status) : '';
        $('tbHint').textContent = !t || t.status === 'OPEN' ? ''
            : t.status === 'UPCOMING' ? 'You can prepare drafts now. They can be activated when the term opens.' : 'This term is ' + WORD[t.status].toLowerCase() + '. Its schedule is view-only.';
    }
    $('tbTerm').addEventListener('change', function () {
        state.termId = parseInt($('tbTerm').value, 10);
        syncTermUrl(state.termId);
        $('scheduleBody').innerHTML = ''; $('scheduleLoading').hidden = false;
        loadSchedule();
    });

    // ------------------------------------------------------------------ schedule
    var CATS = [['ACADEMIC', 'Academic Fees'], ['NON_ACADEMIC', 'Non-Academic Fees']];
    // A set priority is a tag; an unset one is muted text (FS-UI-R1).
    function priorityChip(g) { return g.allocation_priority ? '<span class="fs-chip is-priority">Priority ' + esc(g.allocation_priority) + '</span>' : '<span class="fs-meta fs-priority-unset">Priority not set</span>'; }
    function render() {
        var t = term(state.termId), groups = state.schedule.groups;
        var any = groups.some(function (g) { return g.versions.length; });
        // Header "Copy schedule": primary only while this term has no versions (FS-UI-R1 page shell).
        var copyBtn = $('schCopyBtn');
        if (copyBtn) { copyBtn.classList.toggle('btn-primary', !any); copyBtn.classList.toggle('btn-outline-primary', any); }
        var html = '';
        // Empty term: one muted sentence; the header's "Copy schedule" and each group's "Create draft" are the actions.
        if (!any) html += '<p class="fs-meta fs-empty-line">' + (editable(t) && canManage ? 'No schedule for this term yet. Copy one from an earlier term, or create a draft for each group.'
            : editable(t) ? 'No schedule for this term yet.' : 'No schedule was set up for this term.') + '</p>';
        html += CATS.map(function (c) {
            var gs = groups.filter(function (g) { return g.category_code === c[0]; });
            if (!gs.length) return '';
            var n = gs.filter(function (g) { return g.versions.length; }).length;
            return '<div class="fs-cat-head"><div><h2 class="fs-cat-title">' + esc(c[1]) + '</h2></div><span class="fs-cat-count">' + n + (n === 1 ? ' group' : ' groups') + ' scheduled</span></div>' +
                gs.map(function (g) { return g.versions.length ? g.versions.map(function (v) { return versionCard(g, t, v, g.versions); }).join('') : emptyCard(g, t); }).join('');
        }).join('');
        $('scheduleBody').innerHTML = html || noTermsLine();
    }
    function emptyCard(g, t) {
        var action = '';
        if (editable(t) && canManage && g.status === 'Active') {
            action = g.active_breakdowns ? '<button type="button" class="btn btn-sm btn-outline-primary" data-sch-action="create" data-group="' + g.fee_catalog_group_id + '"><i class="ti ti-file-plus" aria-hidden="true"></i>Create draft</button>'
                : '<span class="fs-meta">Add fees in the Fee Catalogue first.</span>';
        }
        return '<article class="fs-card fs-group fs-group-empty"><div class="fs-group-head"><div class="fs-group-id">' + priorityChip(g) +
            '<div><h3 class="fs-group-name">' + esc(g.group_name) + '</h3><div class="fs-group-meta">' +
            (g.excluded_from_enrollment_priority ? '<span class="fs-tag is-outline-gray me-1">Not included in enrollment payments</span>' : '') + 'No schedule for this term.</div></div></div>' +
            (action ? '<div class="fs-group-actions">' + action + '</div>' : '') + '</div></article>';
    }
    /** Applies-to of a line, only for the part narrowed from the group, e.g. "1st year" or "BSCS only". */
    function narrowWords(l) {
        var p = l.programs ? (l.programs.length === 1 ? l.programs[0] + ' only' : K.joinWords(l.programs)) : '';
        var y = l.year_levels ? K.joinWords(l.year_levels.map(function (x) { return YEAR_LABEL[x] || x; })) : '';
        return [p, y].filter(Boolean).join(' · ');
    }
    function versionCard(g, t, v, all) {
        var draft = v.status === 'Draft', a = [], hasDraft = all.some(function (x) { return x.status === 'Draft'; });
        var vid = v.fee_group_version_id, at = function (action) { return 'data-sch-action="' + action + '" data-version="' + vid + '"'; };
        // One primary per card (FS-UI-R1): Activate on a draft. Every other action is secondary, text only.
        // Below 768px the same actions move into the card's "⋯" menu (K.actionSet).
        if (editable(t) && canManage && draft) {
            a.push({ html: btn('edit', vid, 'Edit draft', 'btn-outline-primary'), label: 'Edit draft', attrs: at('edit') });
            a.push({ html: btn('archive', vid, 'Archive draft', 'btn-outline-primary'), label: 'Archive draft', attrs: at('archive'), danger: true });
            if (canActivate) a.push(t.status === 'OPEN' ? { html: btn('activate', vid, 'Activate', 'btn-primary', 'ti-circle-check'), label: 'Activate', attrs: at('activate') }
                : { html: '<button type="button" class="btn btn-sm btn-primary" disabled title="Activate when the term is open"><i class="ti ti-circle-check" aria-hidden="true"></i>Activate</button>',
                    label: 'Activate', attrs: at('activate'), disabled: true, title: 'Activate when the term is open' });
        }
        if (editable(t) && canManage && !draft && !hasDraft && g.status === 'Active') a.push({ html: btn('duplicate', vid, 'Make a new draft', 'btn-outline-primary'), label: 'Make a new draft', attrs: at('duplicate') });
        a.push({ html: '<button type="button" class="btn btn-sm fs-btn-ghost fs-icon-btn" data-sch-action="history" data-group="' + g.fee_catalog_group_id + '" aria-label="Version history of ' + esc(g.group_name) + '" title="Version history"><i class="ti ti-history" aria-hidden="true"></i></button>',
            label: 'Version history', attrs: 'data-sch-action="history" data-group="' + g.fee_catalog_group_id + '"' });
        var rows = v.lines.map(function (l) {
            var narrow = narrowWords(l);
            // Behavior: a tag only when it is not Standard. Applies to: a value only when narrower than the group.
            // From 768px to 1199px (and on phones) the applies-to value shows under the fee name instead of in its column.
            return '<tr><td data-label="Fee"><span class="fs-line-name">' + esc(l.breakdown_name) + '</span>' + (l.breakdown_archived ? ' <span class="fs-tag is-gray">Archived</span>' : '') +
                (narrow ? '<div class="fs-meta fs-applies-sub">' + esc(narrow) + '</div>' : '') + '</td>' +
                '<td data-label="Behavior">' + (l.behavior !== 'Standard' ? '<span class="fs-tag is-outline">' + esc(l.behavior) + '</span>' : '') + '</td>' +
                '<td data-label="Applies to">' + esc(narrow) + '</td>' +
                '<td data-label="Amount" class="fs-amount">' + K.peso(l.amount) + '</td></tr>';
        }).join('');
        return '<article class="fs-card fs-group"><div class="fs-group-head"><div class="fs-group-id">' + priorityChip(g) +
            '<div><h3 class="fs-group-name">' + esc(v.group_name) + ' ' + pill(v.status, v.status + ' · v' + v.version_no) + '</h3>' +
            '<div class="fs-group-meta">' + esc(K.appliesWords(v.all_programs, v.programs, v.all_year_levels, v.year_levels)) +
            (g.excluded_from_enrollment_priority ? ' <span class="fs-tag is-outline-gray ms-1">Not included in enrollment payments</span>' : '') + '</div></div></div>' +
            '<div class="fs-group-total"><span>Total</span><strong>' + K.peso(v.total) + '</strong></div>' +
            '<div class="fs-group-actions">' + K.actionSet(v.group_name, a, []) + '</div></div>' +
            (v.lines.length ? '<div class="table-responsive"><table class="table fs-lines"><thead><tr><th>Fee</th><th>Behavior</th><th>Applies to</th><th class="text-end">Amount</th></tr></thead><tbody>' + rows + '</tbody></table></div>'
                : '<div class="fs-group-note">No fees yet.</div>') + '</article>';
    }
    var SCH_BTN_ICONS = { edit: 'ti-pencil', archive: 'ti-archive', activate: 'ti-circle-check', duplicate: 'ti-copy' };
    function btn(action, vid, label, cls, icon) {
        var resolvedIcon = icon || SCH_BTN_ICONS[action] || '';
        return '<button type="button" class="btn btn-sm ' + cls + '" data-sch-action="' + action + '" data-version="' + vid + '">' + (resolvedIcon ? '<i class="ti ' + resolvedIcon + '" aria-hidden="true"></i>' : '') + esc(label) + '</button>';
    }
    function versionById(id) {
        var out = null;
        (state.schedule ? state.schedule.groups : []).forEach(function (g) { g.versions.forEach(function (v) { if (v.fee_group_version_id === id) out = v; }); });
        return out;
    }
    function catGroup(id) { return state.catalogue.filter(function (g) { return g.fee_catalog_group_id === id; })[0]; }

    // ------------------------------------------------------------------ Edit Draft (FS-UI-R1 "Edit draft", 880px)
    var draftModal = bootstrap.Modal.getOrCreateInstance($('draftModal'));
    var draft = null, draftCtx = { cid: null };
    function validateDraftState() {
        var err = $('dValidationErr');
        if (!draft) return false;
        var msg = '';
        if (draft.all_programs === null) msg = 'Choose whether this draft applies to All programs or specific programs.';
        else if (draft.all_programs === false && !draft.programs.length) msg = 'Select at least one program code.';
        else if (draft.all_year_levels === null) msg = 'Choose whether this draft applies to All year levels or specific year levels.';
        else if (draft.all_year_levels === false && !draft.year_levels.length) msg = 'Select at least one year level.';
        else if (!draft.lines.length) msg = 'Add at least one fee breakdown line.';
        else if (draft.lines.some(function (l) { var c = cents(l.amount); return c === null || c <= 0; })) msg = 'Enter a valid positive amount (> 0.00) for every fee line.';
        if (err) {
            err.textContent = msg;
            err.hidden = !msg;
        }
        return !msg && !!$('dReason').value.trim();
    }
    // Main button disabled until applicability, fee lines, amounts, and reason are valid.
    var draftGate = K.gate($('draftModal'), $('dSave'), validateDraftState);
    function openDraft(v, group) {
        draftCtx.cid = null;
        var g = group || catGroup(v.fee_catalog_group_id) || { group_name: v.group_name, breakdowns: [] };
        // FS-07: a new draft starts with nothing chosen (all_programs and all_year_levels are null).
        draft = { id: v ? v.fee_group_version_id : null, groupId: v ? v.fee_catalog_group_id : g.fee_catalog_group_id, row_version: v ? v.row_version : null,
            all_programs: v ? v.all_programs : null, programs: v ? v.programs.slice() : [], all_year_levels: v ? v.all_year_levels : null, year_levels: v ? v.year_levels.slice() : [],
            lines: v ? v.lines.map(function (l) { return { fee_id: l.fee_id, name: l.breakdown_name, archived: l.breakdown_archived, amount: l.amount, behavior: l.behavior,
                programs: l.programs ? l.programs.slice() : null, year_levels: l.year_levels ? l.year_levels.slice() : null }; }) : [] };
        $('draftKicker').textContent = termText(term(state.termId));
        $('draftTitle').textContent = v ? 'Edit ' + v.group_name + ' draft v' + v.version_no : 'New ' + g.group_name + ' draft';
        $('dReason').value = '';
        renderDraft();
        draftGate();
        draftModal.show();
    }
    function chips(name, values, selected, labels, label) {
        return '<div class="fs-chip-set" role="group" aria-label="' + esc(label) + '">' + values.map(function (val) {
            var id = name + '-' + val;
            return '<input type="checkbox" class="btn-check" id="' + esc(id) + '" data-chip="' + esc(name) + '" value="' + esc(val) + '"' + (selected.indexOf(val) !== -1 ? ' checked' : '') + '>' +
                '<label class="btn btn-sm btn-outline-primary" for="' + esc(id) + '">' + esc(labels ? labels[val] : val) + '</label>';
        }).join('') + '</div>';
    }
    var YEARS = ['1', '2', '3', '4'], YEAR_LABEL = { '1': '1st year', '2': '2nd year', '3': '3rd year', '4': '4th year' }, YEAR_SHORT = { '1': '1st', '2': '2nd', '3': '3rd', '4': '4th' };
    function renderDraft() {
        $('dProgAll').checked = draft.all_programs === true; $('dProgSome').checked = draft.all_programs === false;
        $('dYearAll').checked = draft.all_year_levels === true; $('dYearSome').checked = draft.all_year_levels === false;
        $('dProgChips').innerHTML = draft.all_programs === false ? (state.programs.length ? chips('prog', state.programs, draft.programs, null, 'Programs')
            : '<span class="fs-meta">No program codes yet. Add them in Fee Catalogue › Program codes.</span>') : '';
        $('dYearChips').innerHTML = draft.all_year_levels === false ? chips('year', YEARS, draft.year_levels, YEAR_SHORT, 'Year levels') : '';
        var g = catGroup(draft.groupId) || { breakdowns: [] };
        var used = draft.lines.map(function (l) { return l.fee_id; });
        var avail = g.breakdowns.filter(function (b) { return b.status === 'Active' && used.indexOf(b.fee_id) === -1; })
            .sort(function (a, b) { return (a.catalog_sort_order || 999) - (b.catalog_sort_order || 999); });
        // "+ Add fee" under the table: a menu of the fees not yet added; disabled with a tooltip when all are added.
        $('dAddWrap').innerHTML = avail.length
            ? '<div class="dropdown"><button type="button" class="btn btn-sm fs-btn-ghost" data-bs-toggle="dropdown" data-bs-popper-config=\'{"strategy":"fixed"}\' aria-expanded="false" id="dAddBtn"><span aria-hidden="true">+</span> Add fee</button>' +
                '<ul class="dropdown-menu fs-menu" aria-labelledby="dAddBtn">' + avail.map(function (b) { return '<li><button type="button" class="dropdown-item" data-add-fee="' + b.fee_id + '">' + esc(b.fee_name) + '</button></li>'; }).join('') + '</ul></div>'
            : '<span class="d-inline-block" tabindex="0" title="Every fee in this group is already added"><button type="button" class="btn btn-sm fs-btn-ghost" id="dAddBtn" disabled><span aria-hidden="true">+</span> Add fee</button></span>';
        var gp = draft.all_programs === false ? draft.programs : state.programs, gy = draft.all_year_levels === false ? draft.year_levels : YEARS;
        $('dLines').innerHTML = '<div class="fs-line-row is-head" aria-hidden="true"><span></span><span>Fee</span><span>Amount</span><span>Behavior</span><span>Applies to</span><span></span></div>' +
            (draft.lines.length ? draft.lines.map(function (l, i) {
                var narrow = !!(l.programs || l.year_levels);
                return '<div class="fs-line-row" data-line="' + i + '" data-sort="' + i + '">' +
                    '<button type="button" class="fs-drag" draggable="true" aria-label="Reorder ' + esc(l.name) + '. Use the Up and Down arrow keys." title="Drag to reorder"><i class="ti ti-grip-vertical" aria-hidden="true"></i></button>' +
                    '<div><span class="fs-line-name">' + esc(l.name) + '</span>' + (l.archived ? ' <span class="fs-tag is-gray">Archived</span>' : '') + '</div>' +
                    '<div class="fs-line-amount"><div class="input-group input-group-sm"><span class="input-group-text">₱</span><input class="form-control text-end" inputmode="decimal" data-field="amount" value="' + esc(l.amount) + '" aria-label="Amount for ' + esc(l.name) + '"></div></div>' +
                    '<div class="fs-line-behavior"><select class="form-select form-select-sm" data-field="behavior" aria-label="Behavior for ' + esc(l.name) + '"><option' + (l.behavior === 'Standard' ? ' selected' : '') + '>Standard</option><option' + (l.behavior === 'One-Time' ? ' selected' : '') + '>One-Time</option></select></div>' +
                    '<div class="fs-line-applies"><select class="form-select form-select-sm" data-field="narrow" aria-label="Applies to for ' + esc(l.name) + '"><option value="same"' + (narrow ? '' : ' selected') + '>Whole group</option><option value="narrow"' + (narrow ? ' selected' : '') + '>Only some…</option></select></div>' +
                    '<button type="button" class="fs-remove" data-remove aria-label="Remove ' + esc(l.name) + ' from this draft" title="Remove"><i class="ti ti-x" aria-hidden="true"></i></button>' +
                    (narrow ? '<div class="fs-line-narrow"><span class="fs-meta">Only inside the group\'s choice:</span>' + chips('lp' + i, gp, l.programs || [], null, 'Programs for ' + l.name) +
                        chips('ly' + i, gy, l.year_levels || [], YEAR_SHORT, 'Year levels for ' + l.name) + '</div>' : '') + '</div>';
            }).join('') : '<div class="fs-group-note">No fees yet. Use Add fee below.</div>');
        updateTotal();
    }
    function updateTotal() {
        var bad = false, sum = draft.lines.reduce(function (s, l) { var c = cents(l.amount); if (c === null || c === 0) bad = true; return s + (c || 0); }, 0);
        $('dTotal').innerHTML = K.peso(centsText(sum)) + (bad ? ' <span class="fs-meta">(check amounts)</span>' : '');
        draftGate();
    }
    function pruneNarrowedScopes(dim) {
        draft.lines.forEach(function (l) {
            if (dim === 'prog' && draft.all_programs === false && Array.isArray(l.programs)) {
                l.programs = l.programs.filter(function (v) { return draft.programs.indexOf(v) !== -1; });
            }
            if (dim === 'year' && draft.all_year_levels === false && Array.isArray(l.year_levels)) {
                l.year_levels = l.year_levels.filter(function (v) { return draft.year_levels.indexOf(v) !== -1; });
            }
        });
    }
    ['dProgAll', 'dProgSome'].forEach(function (id) { $(id).addEventListener('change', function () { draft.all_programs = $('dProgAll').checked; if (draft.all_programs) draft.programs = []; else pruneNarrowedScopes('prog'); renderDraft(); }); });
    ['dYearAll', 'dYearSome'].forEach(function (id) { $(id).addEventListener('change', function () { draft.all_year_levels = $('dYearAll').checked; if (draft.all_year_levels) draft.year_levels = []; else pruneNarrowedScopes('year'); renderDraft(); }); });
    function toggle(arr, value, on) { var i = arr.indexOf(value); if (on && i === -1) arr.push(value); if (!on && i !== -1) arr.splice(i, 1); }
    $('draftModal').addEventListener('change', function (e) {
        var c = e.target.getAttribute('data-chip'), row = e.target.closest('[data-line]');
        if (c === 'prog') {
            toggle(draft.programs, e.target.value, e.target.checked);
            pruneNarrowedScopes('prog');
            var pId = e.target.id;
            renderDraft();
            if (pId && $(pId)) $(pId).focus();
            return;
        }
        if (c === 'year') {
            toggle(draft.year_levels, e.target.value, e.target.checked);
            pruneNarrowedScopes('year');
            var yId = e.target.id;
            renderDraft();
            if (yId && $(yId)) $(yId).focus();
            return;
        }
        if (!row) return;
        var l = draft.lines[+row.getAttribute('data-line')], f = e.target.getAttribute('data-field');
        if (f === 'behavior') l.behavior = e.target.value;
        if (f === 'narrow') { if (e.target.value === 'narrow') { l.programs = []; l.year_levels = []; } else { l.programs = null; l.year_levels = null; } renderDraft(); }
        if (c && c.charAt(0) === 'l') toggle(c.charAt(1) === 'p' ? l.programs : l.year_levels, e.target.value, e.target.checked);
    });
    $('draftModal').addEventListener('input', function (e) {
        if (e.target.getAttribute('data-field') === 'amount') { draft.lines[+e.target.closest('[data-line]').getAttribute('data-line')].amount = e.target.value.trim(); updateTotal(); }
    });
    $('draftModal').addEventListener('click', function (e) {
        var add = e.target.closest('[data-add-fee]');
        if (add) {
            var id = parseInt(add.getAttribute('data-add-fee'), 10), g = catGroup(draft.groupId);
            var b = g && g.breakdowns.filter(function (x) { return x.fee_id === id; })[0];
            if (b) { draft.lines.push({ fee_id: b.fee_id, name: b.fee_name, archived: false, amount: '', behavior: 'Standard', programs: null, year_levels: null }); renderDraft(); }
            var amount = $('dLines').querySelector('[data-line="' + (draft.lines.length - 1) + '"] [data-field="amount"]');
            if (amount) amount.focus();
            return;
        }
        var row = e.target.closest('[data-line]'); if (!row) return; var i = +row.getAttribute('data-line');
        if (e.target.closest('[data-remove]')) {
            draft.lines.splice(i, 1); renderDraft();
            var next = $('dLines').querySelector('[data-line="' + Math.min(i, draft.lines.length - 1) + '"] .fs-remove') || $('dAddBtn');
            if (next) next.focus();
        }
    });
    // Drag handle: drag with the mouse, or focus it and use the Up and Down arrow keys.
    K.sortable($('dLines'), function (from, to) { K.move(draft.lines, from, to); renderDraft(); });
    function draftPayload() {
        // A narrowed dimension with nothing picked means "the whole group" for that dimension.
        return { all_programs: draft.all_programs, programs: draft.all_programs === false ? draft.programs : [],
            all_year_levels: draft.all_year_levels, year_levels: draft.all_year_levels === false ? draft.year_levels : [],
            lines: draft.lines.map(function (l) { return { fee_id: l.fee_id, amount: l.amount, behavior: l.behavior,
                programs: l.programs && l.programs.length ? l.programs : null, year_levels: l.year_levels && l.year_levels.length ? l.year_levels : null }; }),
            reason: $('dReason').value.trim() };
    }
    $('dSave').addEventListener('click', function () {
        if (!$('dReason').value.trim()) return K.notify('warning', 'Add a reason', 'Please enter a reason for the change.');
        var data = draftPayload(), action = draft.id ? 'update_draft' : 'create_draft', body;
        if (draft.id) { data.row_version = draft.row_version; body = { fee_group_version_id: draft.id, data: data }; }
        else { data.academic_term_id = state.termId; data.fee_catalog_group_id = draft.groupId; body = { data: data }; }
        K.submit(this, draftCtx, client, action, body, 'The draft was not saved', function (r) {
            if (r.body && r.body.ok) {
                var v = r.body.data;
                afterHidden($('draftModal'), function () { loadSchedule().then(function () { K.notify('success', 'Draft saved', v.group_name + ' draft v' + v.version_no + ' was saved. It is not active yet.'); }); });
                draftModal.hide();
            } else {
                var d = r.body && r.body.details, where = d && d.line ? ' (line ' + d.line + ')' : '';
                if (r.status === 409) loadSchedule();
                K.notify('error', 'The draft was not saved', ((r.body && r.body.message) || 'The request could not be completed.') + where);
            }
        });
    });

    // ------------------------------------------------------------------ Activate (FS-UI-R1 "Activate", 640px)
    var actModal = bootstrap.Modal.getOrCreateInstance($('activateModal'));
    var actCtx = { cid: null, version: null };
    var CHECK = { TERM_IS_OPEN: 'The term is open', GROUP_IS_ACTIVE: 'Fee group is active (not archived)', HAS_LINES: 'The draft has at least one fee', APPLICABILITY_CHOSEN: 'Applies-to is chosen for programs and year levels',
        NO_ARCHIVED_BREAKDOWN: 'No archived fee in the draft', SCOPE_VALUES_VALID: 'Every program code is still in the list' };
    function checkDetail(c) {
        var d = c.details || {};
        if (c.passed && c.check !== 'HAS_LINES') return '';
        if (c.check === 'TERM_IS_OPEN') return 'The term is ' + (WORD[d.term_status] || d.term_status) + '. Drafts can be activated only while the term is Open.';
        if (c.check === 'GROUP_IS_ACTIVE') return 'This fee group is archived. Restore it in the Fee Catalogue before activating.';
        if (c.check === 'HAS_LINES') return d.lines + (d.lines === 1 ? ' fee.' : ' fees.');
        if (c.check === 'NO_ARCHIVED_BREAKDOWN') return d.breakdowns && d.breakdowns.length ? 'Remove: ' + d.breakdowns.join(', ') + '.' : 'None.';
        if (c.check === 'SCOPE_VALUES_VALID') return d.invalid_programs && d.invalid_programs.length ? 'Not in the list: ' + d.invalid_programs.join(', ') + '.' : 'All valid.';
        return c.passed ? 'Chosen.' : 'Choose "All" or the exact values for both.';
    }
    /** Checks block: collapsed to one row when all pass; failing checks first and expanded otherwise (J5.44). */
    function checksHtml(checks) {
        return K.checksBlock('actChecks', checks.map(function (c) { var d = checkDetail(c); return { passed: c.passed, title: CHECK[c.check] || c.check, detail: d ? esc(d) : '' }; }));
    }
    function renderActivate(info, checks) {
        var v = info.version, ok = checks.every(function (c) { return c.passed; });
        $('actKicker').textContent = termText(term(v.academic_term_id) || term(state.termId));
        $('actTitle').textContent = ok ? 'Activate ' + v.group_name + ' v' + v.version_no + '?' : v.group_name + ' v' + v.version_no + ' cannot be activated yet';
        // Summary list without table borders: Applies to, Total, Fees (name, a One-Time tag only, amount).
        var fees = v.lines.length ? '<ul class="fs-fee-list">' + v.lines.map(function (l) {
            // Same tags as the schedule card: "Archived" when the fee is archived in the catalogue; One-Time only when not Standard.
            return '<li><span>' + esc(l.breakdown_name) + (l.breakdown_archived ? ' <span class="fs-tag is-gray ms-1">Archived</span>' : '') +
                (l.behavior !== 'Standard' ? ' <span class="fs-tag is-outline ms-1">' + esc(l.behavior) + '</span>' : '') + '</span><span class="fs-money">' + K.peso(l.amount) + '</span></li>';
        }).join('') + '</ul>' : '<span class="fs-meta">No fees</span>';
        $('actSummary').innerHTML = [['Applies to', esc(K.appliesWords(v.all_programs, v.programs, v.all_year_levels, v.year_levels))], ['Total', '<span class="fs-money">' + K.peso(v.total) + '</span>'], ['Fees', fees]]
            .map(function (r) { return '<div><dt>' + r[0] + '</dt><dd>' + r[1] + '</dd></div>'; }).join('');
        $('actChecks').innerHTML = checksHtml(checks);
        $('actSupersede').textContent = info.current_active_version_no ? 'The current active version (v' + info.current_active_version_no + ') becomes Superseded and stays in the history.' : 'This becomes the first active schedule of this group for the term.';
        // A failing check: the dialog cannot activate (current behaviour). The main button is not offered and Cancel reads OK.
        $('actConfirm').hidden = !ok; $('actCancel').innerHTML = '<i class="ti ti-x" aria-hidden="true"></i>' + (ok ? 'Cancel' : 'OK');
        K.busy($('actConfirm'), false);
    }
    function openActivate(vid) {
        client.get({ action: 'activation_readiness', fee_group_version_id: vid }).then(function (r) {
            if (!r.body || !r.body.ok) return K.serverError(r, 'The activation checks could not be loaded');
            actCtx.cid = null; actCtx.version = r.body.data.version; actCtx.info = r.body.data;
            renderActivate(r.body.data, r.body.data.checks);
            actModal.show();
        });
    }
    $('actConfirm').addEventListener('click', function () {
        var v = actCtx.version;
        K.submit(this, actCtx, client, 'activate', { fee_group_version_id: v.fee_group_version_id, data: { row_version: v.row_version, confirm: true } }, 'The draft was not activated', function (r) {
            if (r.body && r.body.ok) {
                afterHidden($('activateModal'), function () { loadSchedule().then(function () { K.notify('success', 'Schedule activated', r.body.data.group_name + ' v' + r.body.data.version_no + ' is now active. No one was billed.'); }); });
                actModal.hide();
            } else if (r.body && r.body.error === 'ACTIVATION_BLOCKED' && r.body.details) {
                renderActivate(actCtx.info, r.body.details.checks);
                K.notify('error', 'This draft cannot be activated yet', r.body.message);
            } else {
                if (r.status === 409) loadSchedule();
                K.serverError(r, 'The draft was not activated');
            }
        });
    });

    // ------------------------------------------------------------------ duplicate, archive, history
    function duplicate(vid, triggerBtn) {
        var ctx = triggerBtn ? (triggerBtn._dupCtx || (triggerBtn._dupCtx = { cid: null })) : { cid: null };
        if (triggerBtn && !triggerBtn.dataset.busy) triggerBtn.dataset.busy = 'Creating draft…';
        K.submit(triggerBtn || null, ctx, client, 'duplicate', { fee_group_version_id: vid, data: { reason: 'New draft made from the active schedule' } }, 'The draft was not made', function (r) {
            if (!(r.body && r.body.ok)) return K.serverError(r, 'The draft was not made');
            loadSchedule().then(function () { openDraft(r.body.data); });
        });
    }
    var archModal = bootstrap.Modal.getOrCreateInstance($('fsArchiveModal'));
    var archCtx = { cid: null, version: null };
    var archGate = K.gate($('fsArchiveModal'), $('fsArchiveConfirm'), function () { return !!$('fsArchiveReason').value.trim(); });
    function openArchive(v) {
        archCtx.cid = null; archCtx.version = v;
        $('fsArchiveTitle').textContent = 'Archive ' + v.group_name + ' draft v' + v.version_no + '?';
        $('fsArchiveKicker').textContent = termText(term(v.academic_term_id) || term(state.termId));
        $('fsArchiveReason').value = '';
        K.busy($('fsArchiveConfirm'), false);
        archGate();
        archModal.show();
    }
    $('fsArchiveConfirm').addEventListener('click', function () {
        var v = archCtx.version, why = $('fsArchiveReason').value.trim();
        if (!why) return K.notify('warning', 'Add a reason', 'Please enter why this draft is being archived.');
        K.submit(this, archCtx, client, 'archive_draft', { fee_group_version_id: v.fee_group_version_id, data: { row_version: v.row_version, reason: why, confirm: true } }, 'The draft was not archived', function (r) {
            if (r.body && r.body.ok) {
                afterHidden($('fsArchiveModal'), function () { loadSchedule().then(function () { K.notify('success', 'Draft archived', v.group_name + ' draft v' + v.version_no + ' was archived.'); }); });
                archModal.hide();
            } else { if (r.status === 409) loadSchedule(); K.serverError(r, 'The draft was not archived'); }
        });
    });
    var historyPanel = bootstrap.Offcanvas.getOrCreateInstance($('historyPanel'));
    function openHistory(gid) {
        client.get({ action: 'history', fee_catalog_group_id: gid }).then(function (r) {
            if (!r.body || !r.body.ok) return K.serverError(r, 'The history could not be loaded');
            var g = (state.schedule.groups.filter(function (x) { return x.fee_catalog_group_id === gid; })[0] || {});
            // Header: "Version history" and the group name. No system codes anywhere visible (FS-UI-R1 acceptance 2).
            $('historyContext').textContent = g.group_name || '';
            $('historyRows').innerHTML = r.body.data.map(function (h) {
                return '<li class="fs-history-item"><div class="fs-history-top"><span class="fs-history-version">v' + esc(h.version_no) + '</span>' + pill(h.status) +
                    '<span class="fs-money ms-auto">' + K.peso(h.total) + '</span></div><div class="fs-meta">' + esc(K.termContext(h.semester_type, h.ay_code)) + '</div>' +
                    '<div class="fs-meta">' + (h.activated_at ? 'Activated ' + esc(K.dateTime(h.activated_at)) + (h.activated_by_name ? ' by ' + esc(h.activated_by_name) : '') : 'Not activated') + '</div></li>';
            }).join('') || '<li class="fs-history-item fs-meta">No versions yet.</li>';
            historyPanel.show();
        });
    }
    function afterHidden(el, fn) { el.addEventListener('hidden.bs.modal', function once() { el.removeEventListener('hidden.bs.modal', once); fn(); }); }

    // ------------------------------------------------------------------ events
    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-sch-action]'); if (!el || el.disabled) return;
        var a = el.getAttribute('data-sch-action'), vid = parseInt(el.getAttribute('data-version') || '0', 10), gid = parseInt(el.getAttribute('data-group') || '0', 10);
        if (a === 'reload') reload();
        else if (a === 'goto-terms') { var tb = document.querySelector('.fs-tabs [data-tab="terms"]'); if (tb) { tb.click(); tb.focus(); } }
        else if (a === 'create') openDraft(null, catGroup(gid));
        else if (a === 'edit') openDraft(versionById(vid));
        else if (a === 'activate') openActivate(vid);
        else if (a === 'duplicate') duplicate(vid, el);
        else if (a === 'archive') openArchive(versionById(vid));
        else if (a === 'history') openHistory(gid);
        else if (a === 'copy' && window.FeeSetupCopy) window.FeeSetupCopy.open(state, loadSchedule);
    });

    var current = document.querySelector('.fs-tabs .nav-link.active');
    if (current && current.getAttribute('data-tab') === 'schedule') loadAll();
});
