/*
 * Fee Schedule tab (FS-T8) and Copy Schedule (FS-T9), following
 * docs/payment-rebuild/04-ui/fs-t7-t9-fee-setup-mockup.html (owner-approved 2026-11-14).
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
    var state = { loaded: false, terms: [], termId: null, schedule: null, catalogue: [], programs: [] };
    function $(id) { return document.getElementById(id); }
    var SEM = { '1st': '1st Semester', '2nd': '2nd Semester', 'Summer': 'Summer' };
    var WORD = { UPCOMING: 'Upcoming', OPEN: 'Open', CLOSED: 'Closed', ARCHIVED: 'Archived' };
    var PILL = { OPEN: ['is-success', 'ti-door-enter'], UPCOMING: ['is-info', 'ti-clock'], CLOSED: ['is-muted', 'ti-lock'], ARCHIVED: ['is-muted', 'ti-archive'],
        Draft: ['is-warning', 'ti-pencil'], Active: ['is-success', 'ti-circle-check'], Superseded: ['is-muted', 'ti-history'], Archived: ['is-muted', 'ti-archive'] };
    function pill(key, text) { var p = PILL[key] || ['is-muted', 'ti-point']; return '<span class="payment-status ' + p[0] + '"><i class="ti ' + p[1] + '" aria-hidden="true"></i>' + esc(text || WORD[key] || key) + '</span>'; }
    function term(id) { return state.terms.filter(function (t) { return t.academic_term_id === id; })[0]; }
    function termLabel(t) { return SEM[t.semester_type] + ', AY ' + t.ay_code; }
    function editable(t) { return t.status === 'UPCOMING' || t.status === 'OPEN'; }
    // Preview only: whole centavos from text, never floating point.
    function cents(s) { var m = /^(\d{1,8})(?:\.(\d{1,2}))?$/.exec(String(s).trim()); return m ? parseInt(m[1], 10) * 100 + parseInt((m[2] || '0').padEnd(2, '0'), 10) : null; }
    function centsText(c) { var s = String(c).padStart(3, '0'); return s.slice(0, -2) + '.' + s.slice(-2); }

    // ------------------------------------------------------------------ tab hook and load
    function onTab(name) {
        var a = $('schedulePageActions');
        if (a) a.hidden = !(name === 'schedule' && canManage && state.loaded);
        if (name === 'schedule' && !state.loaded) loadAll();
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
        }).catch(function (r) {
            $('scheduleLoading').hidden = true;
            $('scheduleBody').innerHTML = failedCard();
            if (r && r.body) K.serverError(r, 'The fee schedule could not be loaded');
        });
    }
    function loadSchedule() {
        renderTermBar();
        if (!state.termId) { $('scheduleLoading').hidden = true; $('scheduleBody').innerHTML = noTermsCard(); return Promise.resolve(); }
        return client.get({ action: 'schedule', academic_term_id: state.termId }).then(function (r) {
            $('scheduleLoading').hidden = true;
            if (!r.body || !r.body.ok) { $('scheduleBody').innerHTML = failedCard(); return K.serverError(r, 'The fee schedule could not be loaded'); }
            state.schedule = r.body.data;
            render();
            var active = document.querySelector('.fs-tabs .nav-link.active');
            onTab(active ? active.getAttribute('data-tab') : '');
        }, function () { $('scheduleLoading').hidden = true; $('scheduleBody').innerHTML = failedCard(); });
    }
    function failedCard() {
        return '<div class="fs-card"><div class="payment-empty-state"><i class="ti ti-cloud-off" aria-hidden="true"></i><p class="fw-semibold mb-1">The fee schedule could not be loaded</p>' +
            '<p class="mb-3">Nothing was changed. Check your connection, then try again.</p><button type="button" class="btn btn-outline-primary" data-sch-action="reload">Try again</button></div></div>';
    }
    function noTermsCard() {
        return '<div class="fs-card"><div class="payment-empty-state"><i class="ti ti-calendar-off" aria-hidden="true"></i><p class="fw-semibold mb-1">No academic terms yet</p><p class="mb-0">Add an academic year and its terms in the Academic Terms tab first.</p></div></div>';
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
    $('tbTerm').addEventListener('change', function () { state.termId = parseInt($('tbTerm').value, 10); loadSchedule(); });

    // ------------------------------------------------------------------ schedule
    var CATS = [['NON_ACADEMIC', 'Non-Academic Fees', 'General school services charged each term'], ['ACADEMIC', 'Academic Fees', 'Laboratory, tuition, and other academic fees']];
    // A set priority is a tag; an unset one is muted text (FS-UI-R1).
    function priorityChip(g) { return g.allocation_priority ? '<span class="fs-chip is-priority">Priority ' + esc(g.allocation_priority) + '</span>' : '<span class="fs-meta fs-priority-unset">Priority not set</span>'; }
    function render() {
        var t = term(state.termId), groups = state.schedule.groups;
        var any = groups.some(function (g) { return g.versions.length; });
        // Header "Copy schedule": primary only while this term has no versions (FS-UI-R1 page shell).
        var copyBtn = $('schCopyBtn');
        if (copyBtn) { copyBtn.classList.toggle('btn-primary', !any); copyBtn.classList.toggle('btn-outline-primary', any); }
        var html = '';
        if (!any) {
            html += '<div class="fs-card mb-3"><div class="payment-empty-state"><i class="ti ti-calendar-off" aria-hidden="true"></i><p class="fw-semibold mb-1">No fee schedule for ' + esc(termLabel(t)) + ' yet</p>' +
                (editable(t) && canManage ? '<p class="mb-0">Copy the schedule of an earlier term, or create a draft for each group.</p>'
                    : '<p class="mb-0">' + (editable(t) ? 'Nothing has been set up for this term.' : 'This term is view-only.') + '</p>') + '</div></div>';
        }
        html += CATS.map(function (c) {
            var gs = groups.filter(function (g) { return g.category_code === c[0]; });
            if (!gs.length) return '';
            var n = gs.filter(function (g) { return g.versions.length; }).length;
            return '<div class="fs-cat-head"><div><h2 class="fs-cat-title">' + esc(c[1]) + '</h2></div><span class="fs-cat-count">' + n + (n === 1 ? ' group' : ' groups') + ' scheduled</span></div>' +
                gs.map(function (g) { return g.versions.length ? g.versions.map(function (v) { return versionCard(g, t, v, g.versions); }).join('') : emptyCard(g, t); }).join('');
        }).join('');
        $('scheduleBody').innerHTML = html || noTermsCard();
    }
    function emptyCard(g, t) {
        var action = editable(t) && canManage && g.status === 'Active'
            ? (g.active_breakdowns ? '<button type="button" class="btn btn-sm btn-outline-primary" data-sch-action="create" data-group="' + g.fee_catalog_group_id + '">Create draft</button>'
                : '<span class="fs-lock-hint"><i class="ti ti-info-circle" aria-hidden="true"></i>Add breakdowns in the Fee Catalogue first</span>')
            : '<span class="fs-lock-hint"><i class="ti ti-eye" aria-hidden="true"></i>View-only</span>';
        return '<article class="fs-card fs-group fs-group-empty"><div class="fs-group-head"><div class="fs-group-id">' + priorityChip(g) +
            '<div><h3 class="fs-group-name">' + esc(g.group_name) + '</h3><div class="fs-group-meta">' +
            (g.excluded_from_enrollment_priority ? '<span class="fs-tag is-outline-gray me-1">Not included in enrollment payments</span>' : '') + 'No schedule yet for ' + esc(termLabel(t)) + '.</div></div></div>' +
            '<div class="fs-group-actions">' + action + '</div></div></article>';
    }
    /** Applies-to of a line, only for the part narrowed from the group, e.g. "1st year" or "BSCS only". */
    function narrowWords(l) {
        var p = l.programs ? (l.programs.length === 1 ? l.programs[0] + ' only' : K.joinWords(l.programs)) : '';
        var y = l.year_levels ? K.joinWords(l.year_levels.map(function (x) { return YEAR_LABEL[x] || x; })) : '';
        return [p, y].filter(Boolean).join(' · ');
    }
    function versionCard(g, t, v, all) {
        var draft = v.status === 'Draft', a = [], hasDraft = all.some(function (x) { return x.status === 'Draft'; });
        var vid = v.fee_group_version_id;
        // One primary per card (FS-UI-R1): Activate on a draft. Every other action is secondary, text only.
        if (editable(t) && canManage && draft) {
            a.push(btn('edit', vid, 'Edit draft', 'btn-outline-primary'));
            a.push(btn('archive', vid, 'Archive draft', 'btn-outline-primary'));
            if (canActivate) a.push(t.status === 'OPEN' ? btn('activate', vid, 'Activate', 'btn-primary', 'ti-circle-check')
                : '<button type="button" class="btn btn-sm btn-primary" disabled title="Activate when the term is open"><i class="ti ti-circle-check" aria-hidden="true"></i>Activate</button>');
        }
        if (editable(t) && canManage && !draft && !hasDraft && g.status === 'Active') a.push(btn('duplicate', vid, 'Make a new draft', 'btn-outline-primary'));
        if (!editable(t)) a.push('<span class="fs-lock-hint"><i class="ti ti-eye" aria-hidden="true"></i>View-only</span>');
        a.push('<button type="button" class="btn btn-sm fs-btn-ghost fs-icon-btn" data-sch-action="history" data-group="' + g.fee_catalog_group_id + '" aria-label="Version history of ' + esc(g.group_name) + '" title="Version history"><i class="ti ti-history" aria-hidden="true"></i></button>');
        var rows = v.lines.map(function (l) {
            var narrow = narrowWords(l);
            // Behavior: a tag only when it is not Standard. Applies to: a value only when narrower than the group.
            return '<tr><td data-label="Fee"><span class="fs-line-name">' + esc(l.breakdown_name) + '</span>' + (l.breakdown_archived ? ' <span class="fs-tag is-gray">Archived</span>' : '') + '</td>' +
                '<td data-label="Behavior">' + (l.behavior !== 'Standard' ? '<span class="fs-tag is-outline">' + esc(l.behavior) + '</span>' : '') + '</td>' +
                '<td data-label="Applies to">' + esc(narrow) + '</td>' +
                '<td data-label="Amount" class="fs-amount">' + K.peso(l.amount) + '</td></tr>';
        }).join('');
        return '<article class="fs-card fs-group"><div class="fs-group-head"><div class="fs-group-id">' + priorityChip(g) +
            '<div><h3 class="fs-group-name">' + esc(v.group_name) + ' ' + pill(v.status, v.status + ' · v' + v.version_no) + '</h3>' +
            '<div class="fs-group-meta">' + esc(K.appliesWords(v.all_programs, v.programs, v.all_year_levels, v.year_levels)) +
            (g.excluded_from_enrollment_priority ? ' <span class="fs-tag is-outline-gray ms-1">Not included in enrollment payments</span>' : '') + '</div></div></div>' +
            '<div class="fs-group-total"><span>Total</span><strong>' + K.peso(v.total) + '</strong></div>' +
            '<div class="fs-group-actions">' + a.join('') + '</div></div>' +
            (v.lines.length ? '<div class="table-responsive"><table class="table fs-lines"><thead><tr><th>Fee</th><th>Behavior</th><th>Applies to</th><th class="text-end">Amount</th></tr></thead><tbody>' + rows + '</tbody></table></div>'
                : '<div class="fs-group-note">No lines yet. Use <strong>Edit draft</strong> to add breakdowns.</div>') + '</article>';
    }
    /** Text only for a secondary button; an icon only on a primary (FS-UI-R1). */
    function btn(action, vid, label, cls, icon) {
        return '<button type="button" class="btn btn-sm ' + cls + '" data-sch-action="' + action + '" data-version="' + vid + '">' + (icon ? '<i class="ti ' + icon + '" aria-hidden="true"></i>' : '') + esc(label) + '</button>';
    }    function versionById(id) {
        var out = null;
        (state.schedule ? state.schedule.groups : []).forEach(function (g) { g.versions.forEach(function (v) { if (v.fee_group_version_id === id) out = v; }); });
        return out;
    }
    function catGroup(id) { return state.catalogue.filter(function (g) { return g.fee_catalog_group_id === id; })[0]; }

    // ------------------------------------------------------------------ Edit Draft (frame 2)
    var draftModal = bootstrap.Modal.getOrCreateInstance($('draftModal'));
    var draft = null, draftCtx = { cid: null };
    function openDraft(v, group) {
        draftCtx.cid = null;
        var g = group || catGroup(v.fee_catalog_group_id) || { group_name: v.group_name, breakdowns: [] };
        draft = { id: v ? v.fee_group_version_id : null, groupId: v ? v.fee_catalog_group_id : g.fee_catalog_group_id, row_version: v ? v.row_version : null,
            all_programs: v ? v.all_programs : null, programs: v ? v.programs.slice() : [], all_year_levels: v ? v.all_year_levels : null, year_levels: v ? v.year_levels.slice() : [],
            lines: v ? v.lines.map(function (l) { return { fee_id: l.fee_id, name: l.breakdown_name, code: l.fee_code, archived: l.breakdown_archived, amount: l.amount, behavior: l.behavior,
                programs: l.programs ? l.programs.slice() : null, year_levels: l.year_levels ? l.year_levels.slice() : null }; }) : [] };
        var dt = term(state.termId);
        $('draftKicker').textContent = (v ? 'Draft v' + v.version_no : 'New draft') + ' · ' + K.termContext(dt.semester_type, dt.ay_code);
        $('draftTitle').textContent = (v ? 'Edit draft — ' : 'New draft — ') + (v ? v.group_name : g.group_name);
        $('dReason').value = '';
        renderDraft();
        draftModal.show();
    }
    function chips(name, values, selected, labels) {
        return values.map(function (val) {
            var id = name + '-' + val;
            return '<input type="checkbox" class="btn-check" id="' + esc(id) + '" data-chip="' + esc(name) + '" value="' + esc(val) + '"' + (selected.indexOf(val) !== -1 ? ' checked' : '') + '>' +
                '<label class="btn btn-sm btn-outline-primary" for="' + esc(id) + '">' + esc(labels ? labels[val] : val) + '</label>';
        }).join('');
    }
    var YEARS = ['1', '2', '3', '4'], YEAR_LABEL = { '1': '1st year', '2': '2nd year', '3': '3rd year', '4': '4th year' };
    function renderDraft() {
        $('dProgAll').checked = draft.all_programs === true; $('dProgSome').checked = draft.all_programs === false;
        $('dYearAll').checked = draft.all_year_levels === true; $('dYearSome').checked = draft.all_year_levels === false;
        $('dProgChips').innerHTML = draft.all_programs === false ? (state.programs.length ? chips('prog', state.programs, draft.programs)
            : '<span class="fs-lock-hint m-0">No program codes yet. Add them in Fee Catalogue › Program codes.</span>') : '';
        $('dYearChips').innerHTML = draft.all_year_levels === false ? chips('year', YEARS, draft.year_levels, YEAR_LABEL) : '';
        var g = catGroup(draft.groupId) || { breakdowns: [] };
        var used = draft.lines.map(function (l) { return l.fee_id; });
        var avail = g.breakdowns.filter(function (b) { return b.status === 'Active' && used.indexOf(b.fee_id) === -1; })
            .sort(function (a, b) { return (a.catalog_sort_order || 999) - (b.catalog_sort_order || 999); });
        $('dAddSelect').innerHTML = avail.length ? avail.map(function (b) { return '<option value="' + b.fee_id + '">' + esc(b.fee_name) + '</option>'; }).join('') : '<option value="">All breakdowns added</option>';
        $('dAddBtn').disabled = !avail.length;
        var gp = draft.all_programs === false ? draft.programs : state.programs, gy = draft.all_year_levels === false ? draft.year_levels : YEARS;
        $('dLines').innerHTML = '<div class="fs-line-row is-head"><span><span class="visually-hidden">Order</span></span><span>Breakdown</span><span>Amount</span><span>Behavior</span><span>Applies to</span><span></span></div>' +
            (draft.lines.length ? draft.lines.map(function (l, i) {
                var narrow = !!(l.programs || l.year_levels);
                return '<div class="fs-line-row" data-line="' + i + '"><div class="fs-move"><button type="button" class="btn btn-sm btn-outline-secondary" data-move="-1" aria-label="Move ' + esc(l.name) + ' up"' + (i === 0 ? ' disabled' : '') + '><i class="ti ti-chevron-up" aria-hidden="true"></i></button>' +
                    '<button type="button" class="btn btn-sm btn-outline-secondary" data-move="1" aria-label="Move ' + esc(l.name) + ' down"' + (i === draft.lines.length - 1 ? ' disabled' : '') + '><i class="ti ti-chevron-down" aria-hidden="true"></i></button></div>' +
                    '<div><span class="fs-line-name">' + esc(l.name) + '</span>' + (l.archived ? ' <span class="payment-status is-danger">Archived</span>' : '') + '</div>' +
                    '<div class="fs-line-amount"><div class="input-group input-group-sm"><span class="input-group-text">₱</span><input class="form-control text-end" inputmode="decimal" data-field="amount" value="' + esc(l.amount) + '" aria-label="Amount for ' + esc(l.name) + '"></div></div>' +
                    '<div class="fs-line-behavior"><select class="form-select form-select-sm" data-field="behavior" aria-label="Behavior for ' + esc(l.name) + '"><option' + (l.behavior === 'Standard' ? ' selected' : '') + '>Standard</option><option' + (l.behavior === 'One-Time' ? ' selected' : '') + '>One-Time</option></select></div>' +
                    '<div class="fs-line-applies"><select class="form-select form-select-sm" data-field="narrow" aria-label="Applies to for ' + esc(l.name) + '"><option value="same"' + (narrow ? '' : ' selected') + '>Same as group</option><option value="narrow"' + (narrow ? ' selected' : '') + '>Narrow…</option></select></div>' +
                    '<button type="button" class="btn btn-sm btn-outline-danger" data-remove aria-label="Remove ' + esc(l.name) + ' from this draft"><i class="ti ti-x" aria-hidden="true"></i></button>' +
                    (narrow ? '<div class="fs-line-narrow"><span class="fs-lock-hint m-0">Only inside the group\'s choice:</span>' + chips('lp' + i, gp, l.programs || []) + chips('ly' + i, gy, l.year_levels || [], { '1': '1st', '2': '2nd', '3': '3rd', '4': '4th' }) + '</div>' : '') + '</div>';
            }).join('') : '<div class="fs-group-note">No lines yet. Add a breakdown above.</div>');
        updateTotal();
    }
    function updateTotal() {
        var bad = false, sum = draft.lines.reduce(function (s, l) { var c = cents(l.amount); if (c === null || c === 0) bad = true; return s + (c || 0); }, 0);
        $('dTotal').textContent = K.peso(centsText(sum)) + (bad ? ' (check amounts)' : '');
    }
    ['dProgAll', 'dProgSome'].forEach(function (id) { $(id).addEventListener('change', function () { draft.all_programs = $('dProgAll').checked; if (draft.all_programs) draft.programs = []; renderDraft(); }); });
    ['dYearAll', 'dYearSome'].forEach(function (id) { $(id).addEventListener('change', function () { draft.all_year_levels = $('dYearAll').checked; if (draft.all_year_levels) draft.year_levels = []; renderDraft(); }); });
    $('dAddBtn').addEventListener('click', function () {
        var id = parseInt($('dAddSelect').value, 10), g = catGroup(draft.groupId);
        var b = g && g.breakdowns.filter(function (x) { return x.fee_id === id; })[0];
        if (b) { draft.lines.push({ fee_id: b.fee_id, name: b.fee_name, code: b.fee_code, archived: false, amount: '', behavior: 'Standard', programs: null, year_levels: null }); renderDraft(); }
    });
    function toggle(arr, value, on) { var i = arr.indexOf(value); if (on && i === -1) arr.push(value); if (!on && i !== -1) arr.splice(i, 1); }
    $('draftModal').addEventListener('change', function (e) {
        var c = e.target.getAttribute('data-chip'), row = e.target.closest('[data-line]');
        if (c === 'prog') return toggle(draft.programs, e.target.value, e.target.checked);
        if (c === 'year') return toggle(draft.year_levels, e.target.value, e.target.checked);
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
        var row = e.target.closest('[data-line]'); if (!row) return; var i = +row.getAttribute('data-line');
        var mv = e.target.closest('[data-move]');
        if (mv) { var j = i + (+mv.getAttribute('data-move')), t = draft.lines[i]; draft.lines[i] = draft.lines[j]; draft.lines[j] = t; renderDraft(); }
        if (e.target.closest('[data-remove]')) { draft.lines.splice(i, 1); renderDraft(); }
    });
    function draftPayload() {
        // A narrowed dimension with nothing picked means "same as group" for that dimension.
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

    // ------------------------------------------------------------------ Activate
    var actModal = bootstrap.Modal.getOrCreateInstance($('activateModal'));
    var actCtx = { cid: null, version: null };
    var CHECK = { TERM_IS_OPEN: 'The term is open', HAS_LINES: 'The draft has at least one line', APPLICABILITY_CHOSEN: 'Applies-to is chosen for programs and year levels',
        NO_ARCHIVED_BREAKDOWN: 'No archived breakdown in the lines', SCOPE_VALUES_VALID: 'Every program code is still in the list' };
    function checkDetail(c) {
        var d = c.details || {};
        if (c.passed && c.check !== 'HAS_LINES') return '';
        if (c.check === 'TERM_IS_OPEN') return 'The term is ' + (WORD[d.term_status] || d.term_status) + '. Drafts can be activated only while the term is Open.';
        if (c.check === 'HAS_LINES') return d.lines + (d.lines === 1 ? ' line.' : ' lines.');
        if (c.check === 'NO_ARCHIVED_BREAKDOWN') return d.breakdowns && d.breakdowns.length ? 'Remove: ' + d.breakdowns.join(', ') + '.' : 'None.';
        if (c.check === 'SCOPE_VALUES_VALID') return d.invalid_programs && d.invalid_programs.length ? 'Not in the list: ' + d.invalid_programs.join(', ') + '.' : 'All valid.';
        return c.passed ? 'Chosen.' : 'Choose "All" or the exact values for both.';
    }
    /**
     * Checks block (FS-UI-R1): all passed -> one row "All N checks passed" with a Show control that expands the list;
     * any failure -> expanded, failures first, each with its specific reason (J5.44).
     */
    function checksHtml(checks, ok) {
        var failed = checks.filter(function (c) { return !c.passed; });
        var order = failed.concat(checks.filter(function (c) { return c.passed; }));
        var head = ok
            ? '<li class="is-pass fs-checks-summary"><i class="ti ti-circle-check fs-check-icon" aria-hidden="true"></i><div class="fs-check-title">All ' + checks.length + ' checks passed</div>' +
                '<button type="button" class="btn btn-link fs-checks-toggle" data-checks-toggle aria-expanded="false" aria-controls="actChecks">Show</button></li>'
            : '<li class="is-fail fs-checks-summary"><i class="ti ti-circle-x fs-check-icon" aria-hidden="true"></i><div class="fs-check-title">' + failed.length + ' of ' + checks.length + ' checks failed</div></li>';
        return head + order.map(function (c) {
            var detail = checkDetail(c);
            return '<li class="fs-check-item ' + (c.passed ? 'is-pass' : 'is-fail') + '"' + (ok ? ' hidden' : '') + '><i class="ti ' + (c.passed ? 'ti-circle-check' : 'ti-circle-x') + ' fs-check-icon" aria-hidden="true"></i><div><div class="fs-check-title">' + esc(CHECK[c.check] || c.check) +
                (c.passed ? '' : ' <span class="payment-status is-danger ms-1">Failed</span>') + '</div>' + (detail ? '<div class="fs-check-detail">' + esc(detail) + '</div>' : '') + '</div></li>';
        }).join('');
    }
    $('actChecks').addEventListener('click', function (e) {
        var t = e.target.closest('[data-checks-toggle]'); if (!t) return;
        var open = t.getAttribute('aria-expanded') !== 'true';
        t.setAttribute('aria-expanded', open ? 'true' : 'false'); t.textContent = open ? 'Hide' : 'Show';
        $('actChecks').querySelectorAll('.fs-check-item').forEach(function (li) { li.hidden = !open; });
    });
    function renderActivate(info, checks) {
        var v = info.version, ok = checks.every(function (c) { return c.passed; }), failed = checks.filter(function (c) { return !c.passed; }).length;
        var at = term(state.termId);
        $('actKicker').textContent = at ? K.termContext(at.semester_type, at.ay_code) : '';
        $('actTitle').textContent = ok ? 'Activate this draft?' : 'This draft cannot be activated yet';
        $('actIcon').className = 'fs-dialog-icon ' + (ok ? 'is-success' : 'is-danger');
        $('actIcon').innerHTML = '<i class="ti ' + (ok ? 'ti-circle-check' : 'ti-circle-x') + '" aria-hidden="true"></i>';
        $('actMsg').textContent = ok ? v.group_name + ' draft v' + v.version_no + ' is ready.' : v.group_name + ' draft v' + v.version_no + ' did not pass ' + failed + (failed === 1 ? ' check.' : ' checks.');
        $('actSub').textContent = ok ? 'Check the summary below.' : 'Nothing was changed. Fix the items marked below, then try again.';
        $('actSummary').innerHTML = [['Group', esc(v.group_name)], ['Term', esc(termLabel(term(v.academic_term_id)))], ['Version', 'v' + v.version_no + ' ' + pill('Draft') + ' → ' + pill('Active')],
            ['Applies to', esc(K.appliesWords(v.all_programs, v.programs, v.all_year_levels, v.year_levels))], ['Group total', '<strong>' + K.peso(v.total) + '</strong>']]
            .map(function (r) { return '<div><dt>' + r[0] + '</dt><dd>' + r[1] + '</dd></div>'; }).join('');
        $('actLines').innerHTML = v.lines.map(function (l) { return '<li><span>' + esc(l.breakdown_name) + ' <span class="payment-status ' + (l.behavior === 'One-Time' ? 'is-info' : 'is-muted') + ' ms-1">' + esc(l.behavior) + '</span></span><span class="fs-amount">' + K.peso(l.amount) + '</span></li>'; }).join('') || '<li>No lines</li>';
        $('actChecks').innerHTML = checksHtml(checks, ok);
        $('actSupersede').textContent = info.current_active_version_no ? 'The current active version (v' + info.current_active_version_no + ') becomes Superseded and stays in the history.' : 'This becomes the first active schedule of this group for the term.';
        $('actConfirm').hidden = !ok; $('actCancel').textContent = ok ? 'Cancel' : 'OK';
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
    function duplicate(vid) {
        K.submit(null, { cid: null }, client, 'duplicate', { fee_group_version_id: vid, data: { reason: 'New draft made from the active schedule' } }, 'The draft was not made', function (r) {
            if (!(r.body && r.body.ok)) return K.serverError(r, 'The draft was not made');
            loadSchedule().then(function () { openDraft(r.body.data); });
        });
    }
    var archModal = bootstrap.Modal.getOrCreateInstance($('fsArchiveModal'));
    var archCtx = { cid: null, version: null };
    function openArchive(v) {
        archCtx.cid = null; archCtx.version = v;
        $('fsArchiveTitle').textContent = 'Archive ' + v.group_name + ' draft v' + v.version_no + '?';
        $('fsArchiveReason').value = '';
        K.busy($('fsArchiveConfirm'), false);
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
            $('historyTitle').textContent = g.group_name || 'Group';
            // The group code is shown here and in Details only, never in the lists (FS-UI-R1).
            $('historyContext').textContent = g.group_code || '';
            $('historyRows').innerHTML = r.body.data.map(function (h) {
                return '<li class="fs-history-item"><div class="fs-history-top"><span class="fs-history-version">v' + esc(h.version_no) + '</span>' + pill(h.status) +
                    '<span class="fs-money ms-auto">' + K.peso(h.total) + '</span></div><div class="fs-meta">' + esc(h.term_name) + '</div>' +
                    '<div class="fs-meta">' + (h.activated_at ? 'Activated ' + esc(K.dateTime(h.activated_at)) + (h.activated_by_name ? ' by ' + esc(h.activated_by_name) : '') : 'Not activated') + '</div></li>';
            }).join('') || '<li class="fs-history-item fs-meta">No versions yet.</li>';
            historyPanel.show();
        });
    }    function afterHidden(el, fn) { el.addEventListener('hidden.bs.modal', function once() { el.removeEventListener('hidden.bs.modal', once); fn(); }); }

    // ------------------------------------------------------------------ events
    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-sch-action]'); if (!el) return;
        var a = el.getAttribute('data-sch-action'), vid = parseInt(el.getAttribute('data-version') || '0', 10), gid = parseInt(el.getAttribute('data-group') || '0', 10);
        if (a === 'reload') { $('scheduleLoading').hidden = false; loadAll(); }
        else if (a === 'create') openDraft(null, catGroup(gid));
        else if (a === 'edit') openDraft(versionById(vid));
        else if (a === 'activate') openActivate(vid);
        else if (a === 'duplicate') duplicate(vid);
        else if (a === 'archive') openArchive(versionById(vid));
        else if (a === 'history') openHistory(gid);
        else if (a === 'copy' && window.FeeSetupCopy) window.FeeSetupCopy.open(state, loadSchedule);
    });

    var current = document.querySelector('.fs-tabs .nav-link.active');
    if (current && current.getAttribute('data-tab') === 'schedule') loadAll();
});
