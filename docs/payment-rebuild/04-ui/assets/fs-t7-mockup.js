/*
 * FS-T7..FS-T9 static mockup. No backend, no API, no database. All names, codes, and amounts are synthetic.
 * Layout: the owner's preferred design (2026-11-14). Rules: FS-01..FS-09, J1..J5, FS-T1 Rev 4.
 * Messages use the real shared pop-up kit (smsPopup.notify / smsPopup.confirm). No banners.
 */
(function () {
    'use strict';

    var params = new URLSearchParams(location.search);
    var SHOT = params.get('shot') === '1';
    if (SHOT) document.documentElement.classList.add('mock-shot');
    if (SHOT) document.querySelectorAll('.modal.fade, .offcanvas').forEach(function (m) { m.classList.remove('fade'); });
    if (params.get('theme') === 'dark') setTheme('dark');

    // ------------------------------------------------------------------ helpers
    function $(id) { return document.getElementById(id); }
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    // Money as strings and whole centavos; never floating point (FS-T1 review fix #3).
    function cents(str) { var m = /^(\d{1,8})(?:\.(\d{1,2}))?$/.exec(String(str).trim()); if (!m) return null; return parseInt(m[1], 10) * 100 + parseInt((m[2] || '0').padEnd(2, '0'), 10); }
    function peso(c) { var s = String(Math.abs(c)), w = s.length > 2 ? s.slice(0, -2) : '0', f = s.slice(-2).padStart(2, '0'); return '₱' + w.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + f; }
    var ORD = { '1': '1st', '2': '2nd', '3': '3rd', '4': '4th' };
    var SEM = { '1st': '1st Semester', '2nd': '2nd Semester', 'Summer': 'Summer' };
    var STATUS = { Open: ['is-success', 'ti-door-enter'], Upcoming: ['is-info', 'ti-clock'], Closed: ['is-muted', 'ti-lock'], Archived: ['is-muted', 'ti-archive'],
        Draft: ['is-warning', 'ti-pencil'], Active: ['is-success', 'ti-circle-check'], Superseded: ['is-muted', 'ti-history'] };
    function pill(word, extra) { var s = STATUS[word] || ['is-muted', 'ti-point']; return '<span class="payment-status ' + s[0] + '"><i class="ti ' + s[1] + '" aria-hidden="true"></i>' + esc(extra || word) + '</span>'; }
    function list(items) { return items.join(items.length > 2 ? ', ' : ' and ').replace(/, ([^,]*)$/, ', and $1'); }
    function yearsWords(ys) { return list(ys.map(function (y) { return ORD[y]; })) + ' year'; }
    function appliesWords(o) {
        var p = o.progAll === null ? 'Programs not chosen' : o.progAll ? 'All programs' : (o.progs.length === 1 ? o.progs[0] + ' only' : list(o.progs));
        var y = o.yearAll === null ? 'year levels not chosen' : o.yearAll ? 'All year levels' : yearsWords(o.years);
        return p + ' · ' + y;
    }
    function notify(type, title, message) { return window.smsPopup.notify({ type: type, title: title, message: message }); }
    function busy(btn, on) {
        if (on) { btn.dataset.label = btn.innerHTML; btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>' + esc(btn.dataset.busy || 'Saving…'); }
        else { btn.disabled = false; if (btn.dataset.label) btn.innerHTML = btn.dataset.label; }
    }
    function later(fn) { setTimeout(fn, SHOT ? 0 : 650); }
    function setTheme(t) { document.documentElement.setAttribute('data-theme', t); document.documentElement.setAttribute('data-bs-theme', t); var c = $('themeToggle'); if (c) c.checked = t === 'dark'; }

    // ------------------------------------------------------------------ sample data
    var PROGRAMS = [
        { code: 'BSIT', name: 'BS Information Technology', status: 'Active' }, { code: 'BSHM', name: 'BS Hospitality Management', status: 'Active' },
        { code: 'BSED', name: 'Bachelor of Secondary Education', status: 'Active' }, { code: 'BSBA', name: 'BS Business Administration', status: 'Active' },
        { code: 'BSCRIM', name: 'BS Criminology', status: 'Archived' }
    ];
    function base() {
        var d = {
            terms: [
                { id: 't2627s', ay: '2026-2027', sem: 'Summer', status: 'Upcoming' },
                { id: 't2627b', ay: '2026-2027', sem: '2nd', status: 'Upcoming' },
                { id: 't2627a', ay: '2026-2027', sem: '1st', status: 'Open' },
                { id: 't2526b', ay: '2025-2026', sem: '2nd', status: 'Closed' },
                { id: 't2526a', ay: '2025-2026', sem: '1st', status: 'Closed' },
                { id: 't2425b', ay: '2024-2025', sem: '2nd', status: 'Archived' }
            ],
            groups: [
                { id: 'g1', cat: 'NON_ACADEMIC', code: 'GRP-4F21A9', name: 'Miscellaneous', desc: 'General school services', priority: 1, excluded: false, status: 'Active',
                  bds: [{ id: 'b1', code: 'BRK-91C0D2', name: 'Registration', order: 1, status: 'Active' }, { id: 'b2', code: 'BRK-91C0D3', name: 'Library', order: 2, status: 'Active' },
                        { id: 'b3', code: 'BRK-91C0D4', name: 'Energy Fee', order: 3, status: 'Active' }, { id: 'b4', code: 'BRK-91C0D5', name: 'Guidance and Counseling', order: 4, status: 'Active' },
                        { id: 'b5', code: 'BRK-0OLD01', name: 'Old ID Fee', order: 5, status: 'Archived' }] },
                { id: 'g2', cat: 'NON_ACADEMIC', code: 'GRP-7C33E0', name: 'Supplementary', desc: 'Student services and IDs', priority: 2, excluded: false, status: 'Active',
                  bds: [{ id: 'b6', code: 'BRK-5A10F1', name: 'RFID Validation', order: 1, status: 'Active' }, { id: 'b7', code: 'BRK-5A10F2', name: 'SSC Fee', order: 2, status: 'Active' }] },
                { id: 'g3', cat: 'ACADEMIC', code: 'GRP-2B88D4', name: 'Laboratory', desc: 'Laboratory use', priority: 3, excluded: false, status: 'Active',
                  bds: [{ id: 'b8', code: 'BRK-3E77A1', name: 'Computer Laboratory', order: 1, status: 'Active' }, { id: 'b9', code: 'BRK-3E77A2', name: 'Science Laboratory', order: 2, status: 'Archived' }] },
                { id: 'g4', cat: 'ACADEMIC', code: 'GRP-99AB10', name: 'Tuition', desc: 'Per-unit tuition (set up later, with Registrar units)', priority: null, excluded: true, status: 'Active', bds: [] },
                { id: 'g5', cat: 'NON_ACADEMIC', code: 'GRP-0D11C7', name: 'Departmental', desc: 'Older grouping', priority: null, excluded: false, status: 'Archived', bds: [] }
            ],
            versions: [
                // Open term 1st Sem 2026-2027
                { id: 'v1', g: 'g1', term: 't2627a', no: 3, status: 'Active', progAll: true, progs: [], yearAll: true, years: [], at: 'Aug 1, 2326', by: 'Sample Admin A',
                  lines: [L('b1', '400.00'), L('b2', '650.00'), L('b3', '1000.00'), L('b4', '400.00')] },
                { id: 'v2', g: 'g2', term: 't2627a', no: 2, status: 'Draft', progAll: true, progs: [], yearAll: false, years: ['1', '2'],
                  lines: [L('b6', '150.00', 'One-Time'), L('b7', '100.00')] },
                { id: 'v3', g: 'g3', term: 't2627a', no: 2, status: 'Active', progAll: false, progs: ['BSIT'], yearAll: false, years: ['2'], at: 'Aug 1, 2326', by: 'Sample Admin A',
                  lines: [L('b8', '500.00')] },
                // Upcoming term: a Draft prepared early (OR-15)
                { id: 'v4', g: 'g1', term: 't2627b', no: 4, status: 'Draft', progAll: true, progs: [], yearAll: true, years: [],
                  lines: [L('b1', '400.00'), L('b2', '650.00'), L('b3', '1100.00'), L('b4', '400.00')] },
                // Closed terms
                { id: 'v5', g: 'g1', term: 't2526b', no: 2, status: 'Active', progAll: true, progs: [], yearAll: true, years: [], at: 'Jan 10, 2326', by: 'Sample Admin B',
                  lines: [L('b1', '350.00'), L('b2', '600.00'), L('b3', '950.00'), L('b5', '80.00')] },
                { id: 'v6', g: 'g2', term: 't2526b', no: 1, status: 'Active', progAll: true, progs: [], yearAll: true, years: [], at: 'Jan 10, 2326', by: 'Sample Admin B',
                  lines: [L('b6', '150.00', 'One-Time')] },
                { id: 'v7', g: 'g1', term: 't2526a', no: 1, status: 'Active', progAll: true, progs: [], yearAll: true, years: [], at: 'Aug 2, 2325', by: 'Sample Admin B',
                  lines: [L('b1', '300.00'), L('b2', '600.00')] },
                { id: 'v8', g: 'g3', term: 't2526b', no: 1, status: 'Active', progAll: false, progs: ['BSIT'], yearAll: true, years: [], at: 'Jan 10, 2326', by: 'Sample Admin B',
                  lines: [L('b8', '450.00')] }
            ]
        };
        return d;
    }
    function L(fee, amount, behavior) { return { fee: fee, amount: amount, behavior: behavior || 'Standard', narrowProg: null, narrowYear: null }; }
    var data = base();
    var ui = { tab: 'schedule', term: 't2627a', showArchived: false, scenario: 'normal' };

    function group(id) { return data.groups.filter(function (g) { return g.id === id; })[0]; }
    function term(id) { return data.terms.filter(function (t) { return t.id === id; })[0]; }
    function bd(id) { var r = null; data.groups.forEach(function (g) { g.bds.forEach(function (b) { if (b.id === id) r = b; }); }); return r; }
    function termLabel(t) { return SEM[t.sem] + ', AY ' + t.ay; }
    function versionsIn(termId, gid) { return data.versions.filter(function (v) { return v.term === termId && v.g === gid; }); }
    function totalOf(v) { return v.lines.reduce(function (s, l) { return s + (cents(l.amount) || 0); }, 0); }
    function editable(t) { return t.status === 'Upcoming' || t.status === 'Open'; }

    // ------------------------------------------------------------------ tabs and page actions
    function showTab(name) {
        ui.tab = name;
        document.querySelectorAll('.fs-tabs [data-tab]').forEach(function (b) { var on = b.getAttribute('data-tab') === name; b.classList.toggle('active', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
        ['schedule', 'catalogue', 'terms'].forEach(function (t) { $('tab-' + t).hidden = t !== name; });
        var a = '';
        if (name === 'schedule') a = '<button type="button" class="btn btn-primary" data-action="copy"><i class="ti ti-copy me-1" aria-hidden="true"></i>Copy Schedule</button>';
        if (name === 'catalogue') a = '<button type="button" class="btn btn-outline-secondary" data-action="codes"><i class="ti ti-list me-1" aria-hidden="true"></i>Program codes</button>' +
            '<button type="button" class="btn btn-outline-secondary" data-action="priority"><i class="ti ti-sort-ascending-numbers me-1" aria-hidden="true"></i>Set payment priority</button>' +
            '<button type="button" class="btn btn-primary" data-action="add-group"><i class="ti ti-plus me-1" aria-hidden="true"></i>Add group</button>';
        $('pageActions').innerHTML = a;
        render();
    }
    document.querySelectorAll('.fs-tabs [data-tab]').forEach(function (b) { b.addEventListener('click', function () { showTab(b.getAttribute('data-tab')); }); });

    // ------------------------------------------------------------------ term bar
    function renderTermBar() {
        var t = term(ui.term), ays = [];
        data.terms.forEach(function (x) { if (ays.indexOf(x.ay) === -1) ays.push(x.ay); });
        $('tbAy').innerHTML = ays.map(function (a) { return '<option' + (a === t.ay ? ' selected' : '') + '>' + esc(a) + '</option>'; }).join('');
        $('tbSem').innerHTML = data.terms.filter(function (x) { return x.ay === t.ay; }).reverse()
            .map(function (x) { return '<option value="' + x.id + '"' + (x.id === t.id ? ' selected' : '') + '>' + esc(SEM[x.sem]) + '</option>'; }).join('');
        $('tbStatus').innerHTML = pill(t.status);
        $('tbHint').textContent = t.status === 'Open' ? 'Drafts can be activated in this term.'
            : t.status === 'Upcoming' ? 'You can prepare drafts now. They can be activated when the term opens.'
            : 'This term is ' + t.status.toLowerCase() + '. Its schedule is view-only.';
    }
    $('tbAy').addEventListener('change', function () { var t = data.terms.filter(function (x) { return x.ay === $('tbAy').value; }); ui.term = (t.filter(function (x) { return x.status === 'Open'; })[0] || t[t.length - 1]).id; render(); });
    $('tbSem').addEventListener('change', function () { ui.term = $('tbSem').value; render(); });

    // ------------------------------------------------------------------ Fee Schedule (frame 1)
    var CATS = [['NON_ACADEMIC', 'Non-Academic Fees', 'General school services charged each term'], ['ACADEMIC', 'Academic Fees', 'Laboratory, tuition, and other academic fees']];
    function renderSchedule() {
        renderTermBar();
        var body = $('scheduleBody');
        if (ui.scenario === 'loading') { body.innerHTML = '<div class="fs-skeleton"></div><div class="fs-skeleton is-tall"></div><div class="fs-skeleton is-tall"></div>'; return; }
        if (ui.scenario === 'error') {
            body.innerHTML = '<div class="fs-card"><div class="payment-empty-state"><i class="ti ti-cloud-off" aria-hidden="true"></i><p class="fw-semibold mb-1">The fee schedule could not be loaded</p>' +
                '<p class="mb-3">Nothing was changed. Check your connection, then try again.</p><button type="button" class="btn btn-outline-primary" data-action="retry"><i class="ti ti-refresh me-1" aria-hidden="true"></i>Try again</button></div></div>';
            return;
        }
        var t = term(ui.term), canEdit = editable(t);
        var any = data.versions.some(function (v) { return v.term === t.id; });
        if (!any) {
            body.innerHTML = '<div class="fs-card"><div class="payment-empty-state"><i class="ti ti-calendar-off" aria-hidden="true"></i><p class="fw-semibold mb-1">No fee schedule for ' + esc(termLabel(t)) + ' yet</p>' +
                (canEdit ? '<p class="mb-3">Copy the schedule of an earlier term, or create a draft for each group.</p><button type="button" class="btn btn-primary" data-action="copy"><i class="ti ti-copy me-1" aria-hidden="true"></i>Copy Schedule</button>'
                         : '<p class="mb-0">This term is view-only.</p>') + '</div></div>' + (canEdit ? renderUnscheduled(t) : '');
            return;
        }
        body.innerHTML = CATS.map(function (c) {
            var gs = data.groups.filter(function (g) { return g.cat === c[0] && (g.status === 'Active' || versionsIn(t.id, g.id).length); })
                .sort(function (a, b) { return (a.priority || 99) - (b.priority || 99); });
            var scheduled = gs.filter(function (g) { return versionsIn(t.id, g.id).length; }).length;
            return '<div class="fs-cat-head"><div><h2 class="fs-cat-title">' + esc(c[1]) + '</h2><p class="fs-cat-sub">' + esc(c[2]) + '</p></div><span class="fs-cat-count">' + scheduled + (scheduled === 1 ? ' group' : ' groups') + ' scheduled</span></div>' +
                gs.map(function (g) { return groupSchedule(g, t); }).join('');
        }).join('');
    }
    function renderUnscheduled(t) {
        return '<div class="mt-3">' + data.groups.filter(function (g) { return g.status === 'Active'; }).map(function (g) { return emptyGroupCard(g, t); }).join('') + '</div>';
    }
    function emptyGroupCard(g, t) {
        return '<article class="fs-card fs-group fs-group-empty"><div class="fs-group-head"><div class="fs-group-id">' + priorityChip(g) +
            '<div><h3 class="fs-group-name">' + esc(g.name) + ' <span class="fs-code">' + esc(g.code) + '</span></h3><div class="fs-group-meta">' +
            (g.excluded ? '<span class="fs-chip me-1">Not included in enrollment payments</span>' : '') + 'No schedule yet for ' + esc(termLabel(t)) + '.</div></div></div>' +
            '<div class="fs-group-actions">' + (editable(t) && g.bds.some(function (b) { return b.status === 'Active'; })
                ? '<button type="button" class="btn btn-sm btn-primary" data-action="create-draft" data-group="' + g.id + '"><i class="ti ti-plus me-1" aria-hidden="true"></i>Create draft</button>'
                : '<span class="fs-lock-hint"><i class="ti ti-info-circle" aria-hidden="true"></i>' + (g.bds.length ? 'View-only term' : 'Add breakdowns in the Fee Catalogue first') + '</span>') + '</div></div></article>';
    }
    function priorityChip(g) { return g.priority ? '<span class="fs-chip is-priority">Priority ' + g.priority + '</span>' : '<span class="fs-chip is-unset">Priority not set</span>'; }
    function groupSchedule(g, t) {
        var vs = versionsIn(t.id, g.id).filter(function (v) { return v.status === 'Active' || v.status === 'Draft'; });
        if (!vs.length) return emptyGroupCard(g, t);
        vs.sort(function (a, b) { return a.status === 'Active' ? -1 : 1; });
        var hasDraft = vs.some(function (v) { return v.status === 'Draft'; });
        return vs.map(function (v) { return versionCard(g, t, v, hasDraft); }).join('');
    }
    function versionCard(g, t, v, hasDraft) {
        var draft = v.status === 'Draft', canEdit = editable(t), a = [];
        if (canEdit && draft) {
            a.push('<button type="button" class="btn btn-sm btn-primary" data-action="edit-draft" data-version="' + v.id + '"><i class="ti ti-pencil me-1" aria-hidden="true"></i>Edit draft</button>');
            a.push(t.status === 'Open' ? '<button type="button" class="btn btn-sm btn-success" data-action="activate" data-version="' + v.id + '"><i class="ti ti-circle-check me-1" aria-hidden="true"></i>Activate</button>'
                : '<button type="button" class="btn btn-sm btn-success" disabled title="Activate when the term is open"><i class="ti ti-circle-check me-1" aria-hidden="true"></i>Activate</button>');
            a.push('<button type="button" class="btn btn-sm btn-outline-secondary" data-action="archive-draft" data-version="' + v.id + '"><i class="ti ti-archive me-1" aria-hidden="true"></i>Archive draft</button>');
        }
        if (canEdit && !draft && !hasDraft) a.push('<button type="button" class="btn btn-sm btn-outline-secondary" data-action="new-draft" data-version="' + v.id + '"><i class="ti ti-copy me-1" aria-hidden="true"></i>Make a new draft</button>');
        if (!canEdit) a.push('<span class="fs-lock-hint"><i class="ti ti-eye" aria-hidden="true"></i>View-only</span>');
        a.push('<button type="button" class="btn btn-sm btn-outline-secondary" data-action="history" data-group="' + g.id + '" aria-label="Version history of ' + esc(g.name) + '"><i class="ti ti-history" aria-hidden="true"></i></button>');
        var rows = v.lines.map(function (l, i) {
            var b = bd(l.fee), narrow = l.narrowProg || l.narrowYear;
            return '<tr><td data-label="Breakdown"><span class="fs-line-name">' + esc(b.name) + '</span>' + (b.status === 'Archived' ? ' <span class="payment-status is-muted">Archived</span>' : '') +
                '<div class="fs-code">' + esc(b.code) + '</div></td><td data-label="Amount" class="fs-amount">' + peso(cents(l.amount)) + '</td>' +
                '<td data-label="Behavior"><span class="payment-status ' + (l.behavior === 'One-Time' ? 'is-info' : 'is-muted') + '">' + esc(l.behavior) + '</span></td>' +
                '<td data-label="Applies to">' + (narrow ? '<span class="fs-narrow">' + esc(appliesWords({ progAll: !l.narrowProg, progs: l.narrowProg || [], yearAll: !l.narrowYear, years: l.narrowYear || [] })) + '</span>' : 'Same as group') + '</td></tr>';
        }).join('');
        return '<article class="fs-card fs-group' + (draft ? ' is-draft' : '') + '"><div class="fs-group-head"><div class="fs-group-id">' + priorityChip(g) +
            '<div><h3 class="fs-group-name">' + esc(g.name) + ' <span class="fs-code">' + esc(g.code) + '</span> ' + pill(v.status, v.status + ' v' + v.no) + '</h3>' +
            '<div class="fs-group-meta">Applies to: <strong>' + esc(appliesWords(v)) + '</strong>' + (g.excluded ? ' · <span class="fs-chip">Not included in enrollment payments</span>' : '') + '</div></div></div>' +
            '<div class="fs-group-total"><span>' + (draft ? 'Draft total' : 'Group total') + '</span><strong>' + peso(totalOf(v)) + '</strong></div>' +
            '<div class="fs-group-actions">' + a.join('') + '</div></div>' +
            (v.lines.length ? '<div class="table-responsive"><table class="table fs-lines"><thead><tr><th>Fee breakdown</th><th class="text-end">Amount</th><th>Behavior</th><th>Applies to</th></tr></thead><tbody>' + rows + '</tbody></table></div>'
                : '<div class="fs-group-note">No lines yet. Use <strong>Edit draft</strong> to add breakdowns.</div>') + '</article>';
    }

    // ------------------------------------------------------------------ Edit Draft (frame 2)
    var draft = null, draftTarget = null;
    function openDraft(v, g) {
        draftTarget = v;
        draft = JSON.parse(JSON.stringify(v || { id: null, g: g.id, term: ui.term, no: nextNo(g.id), status: 'Draft', progAll: null, progs: [], yearAll: null, years: [], lines: [] }));
        var grp = group(draft.g), t = term(draft.term);
        $('draftKicker').textContent = 'Draft v' + draft.no + ' · ' + termLabel(t);
        $('draftTitle').textContent = (v ? 'Edit draft — ' : 'New draft — ') + grp.name;
        $('dReason').value = '';
        renderDraft();
        modal('draftModal').show();
    }
    function nextNo(gid) { return data.versions.filter(function (v) { return v.g === gid; }).reduce(function (m, v) { return Math.max(m, v.no); }, 0) + 1; }
    function chips(name, values, selected, labels, disabled) {
        return values.map(function (val) {
            var id = name + '-' + val;
            return '<input type="checkbox" class="btn-check" id="' + id + '" data-chip="' + name + '" value="' + esc(val) + '"' + (selected.indexOf(val) !== -1 ? ' checked' : '') + (disabled ? ' disabled' : '') + '>' +
                '<label class="btn btn-sm btn-outline-primary" for="' + id + '">' + esc(labels ? labels[val] : val) + '</label>';
        }).join('');
    }
    var activeCodes = function () { return PROGRAMS.filter(function (p) { return p.status === 'Active'; }).map(function (p) { return p.code; }); };
    function renderDraft() {
        var grp = group(draft.g);
        $('dProgAll').checked = draft.progAll === true; $('dProgSome').checked = draft.progAll === false;
        $('dYearAll').checked = draft.yearAll === true; $('dYearSome').checked = draft.yearAll === false;
        $('dProgChips').innerHTML = draft.progAll === false ? chips('prog', activeCodes(), draft.progs) : '';
        $('dYearChips').innerHTML = draft.yearAll === false ? chips('year', ['1', '2', '3', '4'], draft.years, { '1': '1st year', '2': '2nd year', '3': '3rd year', '4': '4th year' }) : '';
        var used = draft.lines.map(function (l) { return l.fee; });
        var avail = grp.bds.filter(function (b) { return b.status === 'Active' && used.indexOf(b.id) === -1; }).sort(function (a, b) { return a.order - b.order; });
        $('dAddSelect').innerHTML = avail.length ? avail.map(function (b) { return '<option value="' + b.id + '">' + esc(b.name) + '</option>'; }).join('') : '<option value="">All breakdowns added</option>';
        $('dAddBtn').disabled = !avail.length;
        var groupProgs = draft.progAll === false ? draft.progs : activeCodes(), groupYears = draft.yearAll === false ? draft.years : ['1', '2', '3', '4'];
        $('dLines').innerHTML = '<div class="fs-line-row is-head"><span>Order</span><span>Breakdown</span><span>Amount</span><span>Behavior</span><span>Applies to</span><span></span></div>' +
            (draft.lines.length ? draft.lines.map(function (l, i) {
                var b = bd(l.fee), narrow = !!(l.narrowProg || l.narrowYear);
                return '<div class="fs-line-row" data-line="' + i + '"><div class="fs-move"><button type="button" class="btn btn-sm btn-outline-secondary" data-move="-1" aria-label="Move up"' + (i === 0 ? ' disabled' : '') + '><i class="ti ti-chevron-up" aria-hidden="true"></i></button>' +
                    '<button type="button" class="btn btn-sm btn-outline-secondary" data-move="1" aria-label="Move down"' + (i === draft.lines.length - 1 ? ' disabled' : '') + '><i class="ti ti-chevron-down" aria-hidden="true"></i></button></div>' +
                    '<div><span class="fs-line-name">' + esc(b.name) + '</span>' + (b.status === 'Archived' ? ' <span class="payment-status is-danger">Archived</span>' : '') + '<div class="fs-code">' + esc(b.code) + '</div></div>' +
                    '<div class="fs-line-amount"><div class="input-group input-group-sm"><span class="input-group-text">₱</span><input class="form-control text-end" inputmode="decimal" data-field="amount" value="' + esc(l.amount) + '" aria-label="Amount for ' + esc(b.name) + '"></div></div>' +
                    '<div class="fs-line-behavior"><select class="form-select form-select-sm" data-field="behavior" aria-label="Behavior for ' + esc(b.name) + '"><option' + (l.behavior === 'Standard' ? ' selected' : '') + '>Standard</option><option' + (l.behavior === 'One-Time' ? ' selected' : '') + '>One-Time</option></select></div>' +
                    '<div class="fs-line-applies"><select class="form-select form-select-sm" data-field="narrow" aria-label="Applies to for ' + esc(b.name) + '"><option value="same"' + (narrow ? '' : ' selected') + '>Same as group</option><option value="narrow"' + (narrow ? ' selected' : '') + '>Narrow…</option></select></div>' +
                    '<button type="button" class="btn btn-sm btn-outline-danger" data-remove aria-label="Remove ' + esc(b.name) + ' from this draft"><i class="ti ti-x" aria-hidden="true"></i></button>' +
                    (narrow ? '<div class="fs-line-narrow"><span class="fs-lock-hint m-0">Only inside the group\'s choice:</span>' + chips('lp' + i, groupProgs, l.narrowProg || []) + chips('ly' + i, groupYears, l.narrowYear || [], { '1': '1st', '2': '2nd', '3': '3rd', '4': '4th' }) + '</div>' : '') + '</div>';
            }).join('') : '<div class="fs-group-note">No lines yet. Add a breakdown above.</div>');
        updateTotal();
    }
    function updateTotal() {
        var bad = false, sum = draft.lines.reduce(function (s, l) { var c = cents(l.amount); if (c === null || c === 0) bad = true; return s + (c || 0); }, 0);
        $('dTotal').textContent = peso(sum) + (bad ? ' (check amounts)' : '');
    }
    ['dProgAll', 'dProgSome'].forEach(function (id) { $(id).addEventListener('change', function () { draft.progAll = $('dProgAll').checked; if (draft.progAll) draft.progs = []; renderDraft(); }); });
    ['dYearAll', 'dYearSome'].forEach(function (id) { $(id).addEventListener('change', function () { draft.yearAll = $('dYearAll').checked; if (draft.yearAll) draft.years = []; renderDraft(); }); });
    $('dAddBtn').addEventListener('click', function () { var id = $('dAddSelect').value; if (id) { draft.lines.push(L(id, '')); renderDraft(); } });
    $('draftModal').addEventListener('change', function (e) {
        var c = e.target.getAttribute('data-chip'), row = e.target.closest('[data-line]');
        if (c === 'prog' || c === 'year') { var arr = c === 'prog' ? draft.progs : draft.years; var i = arr.indexOf(e.target.value); if (e.target.checked && i === -1) arr.push(e.target.value); if (!e.target.checked && i !== -1) arr.splice(i, 1); return; }
        if (!row) return;
        var l = draft.lines[+row.getAttribute('data-line')], f = e.target.getAttribute('data-field');
        if (f === 'behavior') l.behavior = e.target.value;
        if (f === 'narrow') { if (e.target.value === 'narrow') { l.narrowProg = []; l.narrowYear = []; } else { l.narrowProg = null; l.narrowYear = null; } renderDraft(); }
        if (c && c.charAt(0) === 'l') { var key = c.charAt(1) === 'p' ? 'narrowProg' : 'narrowYear', a = l[key], j = a.indexOf(e.target.value); if (e.target.checked && j === -1) a.push(e.target.value); if (!e.target.checked && j !== -1) a.splice(j, 1); }
    });
    $('draftModal').addEventListener('input', function (e) { if (e.target.getAttribute('data-field') === 'amount') { draft.lines[+e.target.closest('[data-line]').getAttribute('data-line')].amount = e.target.value.trim(); updateTotal(); } });
    $('draftModal').addEventListener('click', function (e) {
        var row = e.target.closest('[data-line]'); if (!row) return; var i = +row.getAttribute('data-line');
        var mv = e.target.closest('[data-move]'); if (mv) { var j = i + (+mv.getAttribute('data-move')); var t = draft.lines[i]; draft.lines[i] = draft.lines[j]; draft.lines[j] = t; renderDraft(); }
        if (e.target.closest('[data-remove]')) { draft.lines.splice(i, 1); renderDraft(); }
    });
    function draftProblems() {
        var p = [];
        if (draft.progAll === null) p.push('choose the programs (All, or the exact programs)');
        else if (draft.progAll === false && !draft.progs.length) p.push('pick at least one program');
        if (draft.yearAll === null) p.push('choose the year levels (All, or the exact year levels)');
        else if (draft.yearAll === false && !draft.years.length) p.push('pick at least one year level');
        draft.lines.forEach(function (l) {
            var n = bd(l.fee).name, c = cents(l.amount);
            if (c === null) p.push('enter the amount of ' + n + ' with up to 2 decimals');
            else if (c === 0) p.push('the amount of ' + n + ' cannot be zero');
            if (l.narrowProg && !l.narrowProg.length && l.narrowYear && !l.narrowYear.length) p.push('pick the narrower programs or year levels for ' + n);
        });
        if (!$('dReason').value.trim()) p.push('enter a reason for the change');
        return p;
    }
    $('dSave').addEventListener('click', function () {
        var p = draftProblems(), btn = this;
        if (p.length) return notify('warning', 'The draft was not saved', 'Please ' + list(p) + '.');
        busy(btn, true);
        later(function () {
            busy(btn, false);
            if (draftTarget) Object.assign(draftTarget, draft); else { draft.id = 'v' + Date.now(); data.versions.push(draft); }
            modal('draftModal').hide(); render();
            notify('success', 'Draft saved', group(draft.g).name + ' draft v' + draft.no + ' was saved. It is not active yet.');
        });
    });

    // ------------------------------------------------------------------ Activate
    var actTarget = null;
    function openActivate(v) {
        actTarget = v;
        var g = group(v.g), t = term(v.term), cur = versionsIn(t.id, g.id).filter(function (x) { return x.status === 'Active'; })[0];
        var archived = v.lines.filter(function (l) { return bd(l.fee).status === 'Archived'; });
        var checks = [
            [t.status === 'Open', 'The term is open', termLabel(t) + ' is ' + t.status + '.'],
            [v.lines.length > 0, 'The draft has at least one line', v.lines.length + (v.lines.length === 1 ? ' line.' : ' lines.')],
            [v.progAll !== null && v.yearAll !== null, 'Applies-to is chosen for programs and year levels', appliesWords(v) + '.'],
            [!archived.length, 'No archived breakdown in the lines', archived.length ? 'Remove: ' + archived.map(function (l) { return bd(l.fee).name; }).join(', ') + '.' : 'None.']
        ];
        var ok = checks.every(function (c) { return c[0]; });
        $('actKicker').textContent = ok ? 'Confirm' : 'Not ready';
        $('actTitle').textContent = ok ? 'Activate this draft?' : 'This draft cannot be activated yet';
        $('actIcon').className = 'fs-dialog-icon ' + (ok ? 'is-success' : 'is-danger');
        $('actIcon').innerHTML = '<i class="ti ' + (ok ? 'ti-circle-check' : 'ti-circle-x') + '" aria-hidden="true"></i>';
        $('actMsg').textContent = ok ? g.name + ' draft v' + v.no + ' is ready.' : g.name + ' draft v' + v.no + ' did not pass ' + checks.filter(function (c) { return !c[0]; }).length + ' check(s).';
        $('actSub').textContent = ok ? 'Check the summary below.' : 'Nothing was changed. Fix the items marked below, then try again.';
        $('actSummary').innerHTML = [['Group', esc(g.name)], ['Term', esc(termLabel(t))], ['Version', 'v' + v.no + ' ' + pill('Draft') + ' → ' + pill('Active')], ['Applies to', esc(appliesWords(v))], ['Group total', '<strong>' + peso(totalOf(v)) + '</strong>']]
            .map(function (r) { return '<div><dt>' + r[0] + '</dt><dd>' + r[1] + '</dd></div>'; }).join('');
        $('actLines').innerHTML = v.lines.map(function (l) { return '<li><span>' + esc(bd(l.fee).name) + ' <span class="payment-status ' + (l.behavior === 'One-Time' ? 'is-info' : 'is-muted') + ' ms-1">' + esc(l.behavior) + '</span></span><span class="fs-amount">' + peso(cents(l.amount)) + '</span></li>'; }).join('') || '<li>No lines</li>';
        $('actChecks').innerHTML = checks.map(function (c) { return '<li class="' + (c[0] ? 'is-pass' : 'is-fail') + '"><i class="ti ' + (c[0] ? 'ti-circle-check' : 'ti-circle-x') + ' fs-check-icon" aria-hidden="true"></i><div><div class="fs-check-title">' + esc(c[1]) + (c[0] ? '' : ' <span class="payment-status is-danger ms-1">Failed</span>') + '</div><div class="fs-check-detail">' + esc(c[2]) + '</div></div></li>'; }).join('');
        $('actSupersede').textContent = cur ? 'The current active version (v' + cur.no + ') becomes Superseded and stays in the history.' : 'This becomes the first active schedule of this group for the term.';
        $('actConfirm').hidden = !ok; $('actCancel').textContent = ok ? 'Cancel' : 'OK';
        modal('activateModal').show();
    }
    $('actConfirm').addEventListener('click', function () {
        var btn = this; if (btn.disabled) return; busy(btn, true); // one request even on a double-click
        later(function () {
            busy(btn, false);
            versionsIn(actTarget.term, actTarget.g).forEach(function (x) { if (x.status === 'Active') x.status = 'Superseded'; });
            actTarget.status = 'Active'; actTarget.at = 'Nov 14, 2326'; actTarget.by = 'Sample Admin A';
            modal('activateModal').hide(); render();
            notify('success', 'Schedule activated', group(actTarget.g).name + ' v' + actTarget.no + ' is now active. No one was billed.');
        });
    });

    // ------------------------------------------------------------------ version history
    function openHistory(gid) {
        var g = group(gid);
        $('historyTitle').textContent = g.name;
        $('historyRows').innerHTML = data.versions.filter(function (v) { return v.g === gid; }).sort(function (a, b) { return b.no - a.no; }).map(function (v) {
            return '<tr><td class="text-nowrap">' + esc(termLabel(term(v.term))) + '</td><td>v' + v.no + '</td><td>' + pill(v.status) + '</td><td class="text-nowrap">' + esc(v.at || '—') + '</td><td class="text-nowrap">' + esc(v.by || '—') + '</td><td class="text-end fs-amount">' + peso(totalOf(v)) + '</td></tr>';
        }).join('');
        offcanvas('historyPanel').show();
    }

    // ------------------------------------------------------------------ Copy Schedule (frame 6)
    var copyPlan = null;
    function openCopy() {
        var target = term(ui.term);
        var targets = data.terms.filter(editable), sources = data.terms.filter(function (t) { return t.status === 'Closed' || t.status === 'Archived'; });
        if (!editable(target)) target = targets[targets.length - 1];
        $('cTarget').innerHTML = targets.map(function (t) { return '<option value="' + t.id + '"' + (t.id === target.id ? ' selected' : '') + '>' + esc(termLabel(t)) + ' · ' + t.status + '</option>'; }).join('');
        setSources(sources);
        $('cReason').value = '';
        copyStep(1);
        modal('copyModal').show();
    }
    function setSources(sources) {
        var tgt = term($('cTarget').value), prevAy = (+tgt.ay.slice(0, 4) - 1) + '-' + (+tgt.ay.slice(0, 4));
        var def = sources.filter(function (s) { return s.ay === prevAy && s.sem === tgt.sem; })[0] || sources[0];
        $('cSource').innerHTML = sources.map(function (s) { return '<option value="' + s.id + '"' + (s.id === def.id ? ' selected' : '') + '>' + esc(termLabel(s)) + ' · ' + s.status + (s === def ? ' (suggested)' : '') + '</option>'; }).join('');
    }
    $('cTarget').addEventListener('change', function () { setSources(data.terms.filter(function (t) { return t.status === 'Closed' || t.status === 'Archived'; })); });
    function copyStep(n) {
        $('copyStep1').hidden = n !== 1; $('copyStep2').hidden = n !== 2;
        $('copyStep1Label').classList.toggle('is-current', n === 1); $('copyStep2Label').classList.toggle('is-current', n === 2);
        $('cNext').hidden = n !== 1; $('cBack').hidden = n !== 2; $('cCopy').hidden = n !== 2;
    }
    $('cNext').addEventListener('click', function () {
        if (!$('cReason').value.trim()) return notify('warning', 'Add a reason', 'Please enter why this schedule is being copied.');
        var src = term($('cSource').value), tgt = term($('cTarget').value);
        var will = [], skipG = [], skipL = [];
        data.versions.filter(function (v) { return v.term === src.id && v.status === 'Active'; }).forEach(function (v) {
            var g = group(v.g);
            if (versionsIn(tgt.id, v.g).length) { skipG.push(g.name); return; }
            var lines = v.lines.filter(function (l) { if (bd(l.fee).status === 'Archived') { skipL.push(bd(l.fee).name + ' (' + g.name + ')'); return false; } return true; });
            will.push({ v: v, g: g, lines: lines });
        });
        copyPlan = { src: src, tgt: tgt, will: will };
        $('cSummary').innerHTML = '<div><dt>Copy from</dt><dd>' + esc(termLabel(src)) + ' ' + pill(src.status) + '</dd></div><div><dt>Copy into</dt><dd>' + esc(termLabel(tgt)) + ' ' + pill(tgt.status) + '</dd></div>';
        $('cWill').innerHTML = will.length ? will.map(function (w) { var tot = w.lines.reduce(function (s, l) { return s + cents(l.amount); }, 0); return '<li><span>' + esc(w.g.name) + ' · ' + w.lines.length + (w.lines.length === 1 ? ' line' : ' lines') + '</span><span class="fs-amount">' + peso(tot) + '</span></li>'; }).join('') : '<li>Nothing to copy.</li>';
        $('cSkipGroups').innerHTML = skipG.length ? skipG.map(function (n) { return '<li><span>' + esc(n) + '</span><span class="text-muted">already has a schedule</span></li>'; }).join('') : '<li class="text-muted">None.</li>';
        $('cSkipLines').innerHTML = skipL.length ? skipL.map(function (n) { return '<li><span><i class="ti ti-alert-triangle text-warning me-1" aria-hidden="true"></i>' + esc(n) + '</span><span class="text-muted">not copied</span></li>'; }).join('') : '<li class="text-muted">None.</li>';
        $('cCopy').disabled = !will.length;
        copyStep(2);
    });
    $('cBack').addEventListener('click', function () { copyStep(1); });
    $('cCopy').addEventListener('click', function () {
        var btn = this; busy(btn, true);
        later(function () {
            busy(btn, false);
            copyPlan.will.forEach(function (w) {
                data.versions.push({ id: 'v' + Date.now() + w.g.id, g: w.g.id, term: copyPlan.tgt.id, no: nextNo(w.g.id), status: 'Draft', progAll: w.v.progAll, progs: w.v.progs.slice(), yearAll: w.v.yearAll, years: w.v.years.slice(),
                    lines: w.lines.map(function (l) { return JSON.parse(JSON.stringify(l)); }) });
            });
            ui.term = copyPlan.tgt.id; modal('copyModal').hide(); render();
            notify('success', 'Schedule copied', copyPlan.will.length + ' draft(s) were created in ' + termLabel(copyPlan.tgt) + '. Nothing was activated.');
        });
    });

    // ------------------------------------------------------------------ Fee Catalogue (frame 5)
    function renderCatalogue() {
        $('catalogueBody').innerHTML = CATS.map(function (c) {
            var gs = data.groups.filter(function (g) { return g.cat === c[0] && (ui.showArchived || g.status === 'Active'); }).sort(function (a, b) { return (a.priority || 99) - (b.priority || 99); });
            return '<div class="fs-cat-head"><div><h2 class="fs-cat-title">' + esc(c[0] === 'ACADEMIC' ? 'Academic' : 'Non-Academic') + ' groups</h2></div><span class="fs-cat-count">' + gs.length + (gs.length === 1 ? ' group' : ' groups') + '</span></div>' +
                (gs.length ? gs.map(catalogueGroup).join('') : '<div class="fs-card"><div class="fs-group-note">No groups yet.</div></div>');
        }).join('');
    }
    function catalogueGroup(g) {
        var arch = g.status === 'Archived', a = [];
        if (!arch) {
            a.push('<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-group" data-group="' + g.id + '"><i class="ti ti-pencil me-1" aria-hidden="true"></i>Edit</button>');
            a.push('<button type="button" class="btn btn-sm btn-outline-primary" data-action="add-bd" data-group="' + g.id + '"><i class="ti ti-plus me-1" aria-hidden="true"></i>Add breakdown</button>');
            if (g.bds.filter(function (b) { return b.status === 'Active'; }).length > 1) a.push('<button type="button" class="btn btn-sm btn-outline-secondary" data-action="reorder" data-group="' + g.id + '"><i class="ti ti-arrows-sort me-1" aria-hidden="true"></i>Reorder</button>');
            a.push('<button type="button" class="btn btn-sm btn-outline-secondary" data-action="archive-group" data-group="' + g.id + '"><i class="ti ti-archive me-1" aria-hidden="true"></i>Archive</button>');
        } else a.push('<button type="button" class="btn btn-sm btn-outline-primary" data-action="restore-group" data-group="' + g.id + '"><i class="ti ti-arrow-back-up me-1" aria-hidden="true"></i>Restore</button>');
        var bds = g.bds.filter(function (b) { return ui.showArchived || b.status === 'Active'; }).sort(function (x, y) { return (x.status === 'Archived') - (y.status === 'Archived') || x.order - y.order; });
        return '<article class="fs-card fs-group' + (arch ? ' opacity-75' : '') + '"><div class="fs-group-head"><div class="fs-group-id">' + priorityChip(g) +
            '<div><h3 class="fs-group-name">' + esc(g.name) + ' <span class="fs-code">' + esc(g.code) + '</span> ' + pill(arch ? 'Archived' : 'Active') + '</h3>' +
            '<div class="fs-group-meta">' + esc(g.desc || '') + (g.excluded ? ' <span class="fs-chip ms-1">Not included in enrollment payments</span>' : '') + '</div></div></div>' +
            '<div class="fs-group-actions">' + a.join('') + '</div></div>' +
            (g.id === 'g4' ? '<div class="fs-group-note"><i class="ti ti-info-circle me-1" aria-hidden="true"></i>Tuition is per unit. Its rate is set up later, when the Registrar units connection is ready. Until then, tuition is not billed.</div>'
                : bds.length ? '<div class="fs-bd-list">' + bds.map(function (b) {
                    var ba = b.status === 'Archived';
                    return '<div class="fs-bd' + (ba ? ' is-archived' : '') + '"><div class="fs-bd-left"><span class="fs-order">' + (ba ? '–' : b.order) + '</span><div><span class="fs-line-name">' + esc(b.name) + '</span> <span class="fs-code ms-1">' + esc(b.code) + '</span></div></div>' +
                        '<div class="fs-bd-actions">' + pill(ba ? 'Archived' : 'Active') + (arch ? '' : ba ? '<button type="button" class="btn btn-sm btn-outline-primary" data-action="restore-bd" data-bd="' + b.id + '">Restore</button>'
                            : '<button type="button" class="btn btn-sm btn-outline-secondary" data-action="rename-bd" data-bd="' + b.id + '">Rename</button><button type="button" class="btn btn-sm btn-outline-secondary" data-action="archive-bd" data-bd="' + b.id + '">Archive</button>') + '</div></div>';
                }).join('') + '</div>' : '<div class="fs-group-note">No breakdowns yet.</div>') + '</article>';
    }
    $('showArchived').addEventListener('change', function () { ui.showArchived = this.checked; render(); });

    // generic form dialog
    var formHandler = null;
    function openForm(o) {
        $('formKicker').textContent = o.kicker || ''; $('formTitle').textContent = o.title;
        $('formBody').innerHTML = o.html;
        var b = $('formSubmit'); b.className = 'btn ' + (o.danger ? 'btn-danger' : 'btn-primary'); b.innerHTML = o.submit; b.dataset.label = o.submit; b.dataset.busy = o.busy || 'Saving…';
        formHandler = o.onSubmit;
        modal('formModal').show();
    }
    $('formSubmit').addEventListener('click', function () {
        var btn = this, err = formHandler && formHandler.check ? formHandler.check() : null;
        if (err) return notify(err[0], err[1], err[2]);
        busy(btn, true);
        later(function () { busy(btn, false); var r = formHandler.done(); modal('formModal').hide(); render(); if (r) notify(r[0], r[1], r[2]); });
    });
    function field(id, label, value, extra) { return '<div class="mb-3"><label class="form-label" for="' + id + '">' + label + ' <span class="fs-required">*</span></label><input class="form-control" id="' + id + '" value="' + esc(value || '') + '"' + (extra || '') + '></div>'; }
    function reasonField(placeholder) { return '<label class="form-label" for="fReason">Reason <span class="fs-required">*</span></label><textarea class="form-control" id="fReason" rows="2" placeholder="' + esc(placeholder) + '"></textarea>'; }
    function note(kind, html) { return '<div class="fs-dialog-note ' + kind + ' mt-3"><i class="ti ' + (kind === 'is-info' ? 'ti-info-circle' : 'ti-alert-triangle') + '" aria-hidden="true"></i><div>' + html + '</div></div>'; }
    function needReason() { return $('fReason').value.trim() ? null : ['warning', 'Add a reason', 'Please enter a reason for this change.']; }
    function nameTaken(name, except, pool) { return pool.some(function (x) { return x !== except && x.status === 'Active' && x.name.toLowerCase() === name.toLowerCase(); }); }

    function addGroup() {
        openForm({ kicker: 'Fee Catalogue', title: 'Add a fee group', submit: '<i class="ti ti-plus me-1" aria-hidden="true"></i>Add group',
            html: '<div class="mb-3"><span class="form-label d-block">Category <span class="fs-required">*</span></span>' +
                '<div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="fCat" id="fCatA" value="ACADEMIC"><label class="form-check-label" for="fCatA">Academic</label></div>' +
                '<div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="fCat" id="fCatN" value="NON_ACADEMIC"><label class="form-check-label" for="fCatN">Non-Academic</label></div>' +
                '<div class="fs-lock-hint"><i class="ti ti-lock" aria-hidden="true"></i><span>The category cannot change later.</span></div></div>' +
                field('fName', 'Group name', '', ' maxlength="100" placeholder="e.g. Departmental"') +
                '<div class="mb-3"><label class="form-label" for="fDesc">Description</label><input class="form-control" id="fDesc" maxlength="500"></div>' +
                '<div class="mb-3"><span class="form-label d-block">Include this group in enrollment payments? <span class="fs-required">*</span></span>' +
                '<div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="fEnr" id="fEnrY" value="yes"><label class="form-check-label" for="fEnrY">Yes</label></div>' +
                '<div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="fEnr" id="fEnrN" value="no"><label class="form-check-label" for="fEnrN">No (like Tuition)</label></div></div>' +
                reasonField('Why is this group being added?'),
            onSubmit: { check: function () {
                var miss = [];
                if (!document.querySelector('[name=fCat]:checked')) miss.push('the category');
                if (!$('fName').value.trim()) miss.push('the group name');
                if (!document.querySelector('[name=fEnr]:checked')) miss.push('whether it is included in enrollment payments');
                if (!$('fReason').value.trim()) miss.push('a reason');
                if (miss.length) return ['warning', 'Some details are missing', 'Please choose or enter ' + list(miss) + '.'];
                if (nameTaken($('fName').value.trim(), null, data.groups)) return ['error', 'Name already used', 'Another active group already uses this name.'];
            }, done: function () {
                var n = $('fName').value.trim();
                data.groups.push({ id: 'g' + Date.now(), cat: document.querySelector('[name=fCat]:checked').value, code: 'GRP-' + Math.random().toString(16).slice(2, 8).toUpperCase(), name: n, desc: $('fDesc').value.trim(),
                    priority: null, excluded: document.querySelector('[name=fEnr]:checked').value === 'no', status: 'Active', bds: [] });
                return ['success', 'Group added', n + ' was added. Add its breakdowns next.'];
            } } });
    }
    function editGroup(g) {
        openForm({ kicker: 'Fee Catalogue', title: 'Edit ' + g.name, submit: '<i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save',
            html: field('fName', 'Group name', g.name, ' maxlength="100"') + '<div class="mb-3"><label class="form-label" for="fDesc">Description</label><input class="form-control" id="fDesc" value="' + esc(g.desc) + '"></div>' +
                '<div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" id="fExcl"' + (g.excluded ? ' checked' : '') + '><label class="form-check-label" for="fExcl">Not included in enrollment payments</label></div>' +
                reasonField('Why is this changing?') + note('is-info', 'The new name is used in drafts only. Active schedules and bills keep the old name.'),
            onSubmit: { check: function () { if (!$('fName').value.trim()) return ['warning', 'Add a name', 'Please enter the group name.']; if (nameTaken($('fName').value.trim(), g, data.groups)) return ['error', 'Name already used', 'Another active group already uses this name.']; return needReason(); },
                done: function () { g.name = $('fName').value.trim(); g.desc = $('fDesc').value.trim(); g.excluded = $('fExcl').checked; return ['success', 'Group saved', 'Your changes were saved and recorded.']; } } });
    }
    function addBreakdown(g) {
        openForm({ kicker: g.name, title: 'Add a breakdown', submit: '<i class="ti ti-plus me-1" aria-hidden="true"></i>Add breakdown',
            html: field('fName', 'Breakdown name', '', ' maxlength="100" placeholder="e.g. Medical and Dental"') + reasonField('Why is this breakdown being added?') +
                note('is-info', 'Amounts are set in each term\'s schedule, not here. The new breakdown goes last in the order.'),
            onSubmit: { check: function () { if (!$('fName').value.trim()) return ['warning', 'Add a name', 'Please enter the breakdown name.']; if (nameTaken($('fName').value.trim(), null, g.bds)) return ['error', 'Name already used', 'Another active breakdown in this group already uses this name.']; return needReason(); },
                done: function () { var n = $('fName').value.trim(); g.bds.push({ id: 'b' + Date.now(), code: 'BRK-' + Math.random().toString(16).slice(2, 8).toUpperCase(), name: n, order: g.bds.filter(function (b) { return b.status === 'Active'; }).length + 1, status: 'Active' }); return ['success', 'Breakdown added', n + ' was added to ' + g.name + '.']; } } });
    }
    function renameBreakdown(b) {
        var g = data.groups.filter(function (x) { return x.bds.indexOf(b) !== -1; })[0];
        openForm({ kicker: g.name, title: 'Rename ' + b.name, submit: '<i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save',
            html: field('fName', 'Breakdown name', b.name, ' maxlength="100"') + reasonField('Why is this changing?') + note('is-info', 'The new name is used in drafts only. Active schedules and bills keep the old name. A breakdown cannot move to another group.'),
            onSubmit: { check: function () { if (nameTaken($('fName').value.trim(), b, g.bds)) return ['error', 'Name already used', 'Another active breakdown in this group already uses this name.']; return needReason(); },
                done: function () { b.name = $('fName').value.trim(); return ['success', 'Breakdown renamed', 'Your change was saved and recorded.']; } } });
    }
    function archiveItem(kind, item, owner) {
        openForm({ kicker: 'Confirm', title: 'Archive ' + item.name + '?', danger: true, submit: '<i class="ti ti-archive me-1" aria-hidden="true"></i>Yes, archive', busy: 'Archiving…',
            html: '<div class="fs-dialog-hero mb-3"><span class="fs-dialog-icon is-warning"><i class="ti ti-archive" aria-hidden="true"></i></span><div><p class="fs-dialog-msg">' +
                (kind === 'group' ? 'The group is no longer offered in new drafts.' : 'The breakdown is no longer offered in new drafts.') + '</p><p class="fs-dialog-sub">Active schedules and bills that use it are not changed. You can restore it later.</p></div></div>' +
                reasonField('Why is this being archived?'),
            onSubmit: { check: needReason, done: function () { item.status = 'Archived'; return ['success', 'Archived', item.name + ' was archived. It can be restored later.']; } } });
    }
    function restoreItem(kind, item, pool) {
        if (nameTaken(item.name, item, pool)) return notify('error', 'Cannot restore', 'Another active ' + kind + ' already uses the name "' + item.name + '". Rename one of them first.');
        openForm({ kicker: 'Confirm', title: 'Restore ' + item.name + '?', submit: '<i class="ti ti-arrow-back-up me-1" aria-hidden="true"></i>Yes, restore',
            html: '<p class="fs-dialog-sub mt-0">It becomes available again for new drafts only. It is not added back to any schedule.</p>' + reasonField('Why is this being restored?'),
            onSubmit: { check: needReason, done: function () { item.status = 'Active'; return ['success', 'Restored', item.name + ' can be used in new drafts again.']; } } });
    }
    function archiveDraft(v) {
        var g = group(v.g);
        openForm({ kicker: 'Confirm', title: 'Archive ' + g.name + ' draft v' + v.no + '?', danger: true, submit: '<i class="ti ti-archive me-1" aria-hidden="true"></i>Yes, archive draft', busy: 'Archiving…',
            html: '<div class="fs-dialog-hero mb-3"><span class="fs-dialog-icon is-warning"><i class="ti ti-archive" aria-hidden="true"></i></span><div><p class="fs-dialog-msg">The draft stays in the history but can no longer be edited or activated.</p></div></div>' +
                reasonField('Why is this draft being archived?') + '<div class="fs-dialog-note mt-3"><i class="ti ti-alert-octagon" aria-hidden="true"></i><div><strong>This is permanent.</strong> An archived draft cannot be restored. Make a new draft if needed.</div></div>',
            onSubmit: { check: needReason, done: function () { v.status = 'Archived'; return ['success', 'Draft archived', g.name + ' draft v' + v.no + ' was archived.']; } } });
    }
    function setPriority() {
        var gs = data.groups.filter(function (g) { return g.status === 'Active'; });
        openForm({ kicker: 'Fee Catalogue', title: 'Set payment priority', submit: '<i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save priority',
            html: '<p class="fs-dialog-sub mt-0">When a student pays part of a balance, groups with a lower number are paid first. Leave blank if not decided yet.</p>' +
                gs.map(function (g) { return '<div class="d-flex align-items-center justify-content-between gap-3 mb-2"><label class="form-label m-0" for="pr-' + g.id + '">' + esc(g.name) + (g.excluded ? ' <span class="fs-chip ms-1">Not in enrollment payments</span>' : '') + '</label>' +
                    '<input class="form-control form-control-sm text-end" style="width:5.5rem" inputmode="numeric" id="pr-' + g.id + '" value="' + (g.priority || '') + '"></div>'; }).join('') + reasonField('Why is the order changing?'),
            onSubmit: { check: function () {
                var seen = {}, bad = null;
                gs.forEach(function (g) { var v = $('pr-' + g.id).value.trim(); if (v === '') return; if (!/^[1-9]\d{0,2}$/.test(v)) bad = 'Priority numbers are whole numbers from 1.'; else if (seen[v]) bad = 'Two groups cannot have the same priority (' + v + ').'; seen[v] = 1; });
                return bad ? ['error', 'Check the numbers', bad] : needReason();
            }, done: function () { gs.forEach(function (g) { var v = $('pr-' + g.id).value.trim(); g.priority = v ? +v : null; }); return ['success', 'Priority saved', 'Payment priority was saved and recorded.']; } } });
    }
    function reorder(g) {
        var order = g.bds.filter(function (b) { return b.status === 'Active'; }).sort(function (a, b) { return a.order - b.order; });
        function rows() { return order.map(function (b, i) { return '<div class="fs-bd mb-2" data-i="' + i + '"><div class="fs-bd-left"><span class="fs-order">' + (i + 1) + '</span><span class="fs-line-name">' + esc(b.name) + '</span></div>' +
            '<div class="fs-move flex-row"><button type="button" class="btn btn-sm btn-outline-secondary" data-up' + (i ? '' : ' disabled') + ' aria-label="Move up"><i class="ti ti-chevron-up" aria-hidden="true"></i></button>' +
            '<button type="button" class="btn btn-sm btn-outline-secondary" data-down' + (i < order.length - 1 ? '' : ' disabled') + ' aria-label="Move down"><i class="ti ti-chevron-down" aria-hidden="true"></i></button></div></div>'; }).join(''); }
        openForm({ kicker: g.name, title: 'Reorder breakdowns', submit: '<i class="ti ti-device-floppy me-1" aria-hidden="true"></i>Save order',
            html: '<p class="fs-dialog-sub mt-0">Payments inside this group go to the breakdowns in this order. New drafts use this order.</p><div id="fOrder">' + rows() + '</div>' + reasonField('Why is the order changing?'),
            onSubmit: { check: needReason, done: function () { order.forEach(function (b, i) { b.order = i + 1; }); return ['success', 'Order saved', 'The breakdown order of ' + g.name + ' was saved.']; } } });
        $('fOrder').addEventListener('click', function (e) {
            var row = e.target.closest('[data-i]'); if (!row) return; var i = +row.getAttribute('data-i'), j = e.target.closest('[data-up]') ? i - 1 : e.target.closest('[data-down]') ? i + 1 : i;
            if (j !== i) { var t = order[i]; order[i] = order[j]; order[j] = t; $('fOrder').innerHTML = rows(); }
        });
    }

    // program codes
    function renderCodes() {
        $('codesList').innerHTML = PROGRAMS.map(function (p) {
            var arch = p.status === 'Archived';
            return '<div class="fs-code-row' + (arch ? ' is-archived' : '') + '"><div><strong>' + esc(p.code) + '</strong><div class="fs-dialog-sub m-0">' + esc(p.name) + '</div></div><div class="d-flex gap-2 align-items-center">' + pill(arch ? 'Archived' : 'Active') +
                (arch ? '' : '<button type="button" class="btn btn-sm btn-outline-secondary" data-archive-code="' + esc(p.code) + '">Archive</button>') + '</div></div>';
        }).join('');
    }
    $('codesList').addEventListener('click', function (e) {
        var b = e.target.closest('[data-archive-code]'); if (!b) return;
        var p = PROGRAMS.filter(function (x) { return x.code === b.getAttribute('data-archive-code'); })[0];
        window.smsPopup.confirm({ tone: 'danger', icon: 'ti-archive', title: 'Archive ' + p.code + '?', message: 'It can no longer be chosen in new drafts. Schedules that already use it are not changed.',
            reasons: { closed: 'Program closed', wrong: 'Added by mistake', renamed: 'Code changed by the Registrar' }, reasonLabel: 'Reason', actionLabel: 'Yes, archive', actionIcon: 'ti-archive' })
            .then(function (r) { if (r) { p.status = 'Archived'; renderCodes(); notify('success', 'Program code archived', p.code + ' was archived.'); } });
    });
    $('pcAdd').addEventListener('click', function () {
        var code = $('pcCode').value, btn = this;
        if (!code || code !== code.trim().toUpperCase() || /\s/.test(code)) return notify('error', 'Check the code', 'Enter the program code in capital letters with no spaces, for example BSIT.');
        if (PROGRAMS.some(function (p) { return p.code === code; })) return notify('error', 'Already in the list', code + ' is already in the list.');
        if (!$('pcName').value.trim() || !$('pcReason').value.trim()) return notify('warning', 'Some details are missing', 'Please enter the program name and a reason.');
        busy(btn, true);
        later(function () { busy(btn, false); PROGRAMS.push({ code: code, name: $('pcName').value.trim(), status: 'Active' }); ['pcCode', 'pcName', 'pcReason'].forEach(function (id) { $(id).value = ''; }); renderCodes(); notify('success', 'Program code added', code + ' can now be chosen in drafts.'); });
    });

    // ------------------------------------------------------------------ render and events
    function render() { if (ui.tab === 'schedule') renderSchedule(); if (ui.tab === 'catalogue') renderCatalogue(); }
    var modals = {};
    function modal(id) { return modals[id] || (modals[id] = bootstrap.Modal.getOrCreateInstance($(id))); }
    function offcanvas(id) { return bootstrap.Offcanvas.getOrCreateInstance($(id)); }

    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-action]'); if (!el) return;
        var a = el.getAttribute('data-action'), g = group(el.getAttribute('data-group')), b = bd(el.getAttribute('data-bd'));
        var v = data.versions.filter(function (x) { return x.id === el.getAttribute('data-version'); })[0];
        if (a === 'copy') openCopy();
        else if (a === 'retry') { ui.scenario = 'normal'; render(); }
        else if (a === 'edit-draft') openDraft(v);
        else if (a === 'create-draft') openDraft(null, g);
        else if (a === 'new-draft') { var copy = JSON.parse(JSON.stringify(v)); copy.id = null; copy.no = nextNo(v.g); copy.status = 'Draft'; delete copy.at; delete copy.by; openDraft(null, group(v.g)); draft = copy; draft.term = v.term; $('draftKicker').textContent = 'Draft v' + copy.no + ' (copy of v' + v.no + ') · ' + termLabel(term(v.term)); renderDraft(); }
        else if (a === 'activate') openActivate(v);
        else if (a === 'archive-draft') archiveDraft(v);
        else if (a === 'history') openHistory(g.id);
        else if (a === 'add-group') addGroup();
        else if (a === 'edit-group') editGroup(g);
        else if (a === 'add-bd') addBreakdown(g);
        else if (a === 'reorder') reorder(g);
        else if (a === 'archive-group') archiveItem('group', g);
        else if (a === 'restore-group') restoreItem('group', g, data.groups);
        else if (a === 'rename-bd') renameBreakdown(b);
        else if (a === 'archive-bd') archiveItem('breakdown', b);
        else if (a === 'restore-bd') restoreItem('breakdown', b, data.groups.filter(function (x) { return x.bds.indexOf(b) !== -1; })[0].bds);
        else if (a === 'priority') setPriority();
        else if (a === 'codes') { renderCodes(); offcanvas('codesPanel').show(); }
    });

    // ------------------------------------------------------------------ review states (mockup only)
    function hideAll() {
        document.querySelectorAll('.modal.show').forEach(function (m) { bootstrap.Modal.getInstance(m).hide(); });
        document.querySelectorAll('.offcanvas.show').forEach(function (o) { bootstrap.Offcanvas.getInstance(o).hide(); });
        document.querySelectorAll('.modal-backdrop, .offcanvas-backdrop, .modal.sms-popup').forEach(function (x) { x.remove(); });
        document.body.classList.remove('modal-open'); document.body.style.removeProperty('overflow'); document.body.style.removeProperty('padding-right');
    }
    function reset() { data = base(); ui.term = 't2627a'; ui.scenario = 'normal'; ui.showArchived = false; $('showArchived').checked = false; }
    var V = function (id) { return data.versions.filter(function (x) { return x.id === id; })[0]; };
    var STATES = [
        ['schedule', 'Fee Schedule · open term', function () { showTab('schedule'); }],
        ['schedule-upcoming', 'Fee Schedule · upcoming term (draft prepared early)', function () { ui.term = 't2627b'; showTab('schedule'); }],
        ['schedule-closed', 'Fee Schedule · closed term (view-only)', function () { ui.term = 't2526b'; showTab('schedule'); }],
        ['schedule-empty', 'Fee Schedule · term with no schedule', function () { ui.term = 't2627s'; showTab('schedule'); }],
        ['schedule-loading', 'Fee Schedule · loading', function () { ui.scenario = 'loading'; showTab('schedule'); }],
        ['schedule-error', 'Fee Schedule · could not load', function () { ui.scenario = 'error'; showTab('schedule'); }],
        ['edit-draft', 'Edit draft (Supplementary)', function () { showTab('schedule'); openDraft(V('v2')); }],
        ['new-draft-unchosen', 'New draft · applies-to not chosen yet', function () { showTab('schedule'); openDraft(null, group('g2')); draft.lines = [L('b6', '150.00', 'One-Time'), L('b7', '')]; renderDraft(); }],
        ['edit-draft-errors', 'Edit draft · problems shown in a pop-up', function () { showTab('schedule'); openDraft(null, group('g2')); draft.lines = [L('b6', '0'), L('b7', '12.345')]; renderDraft(); $('dSave').click(); }],
        ['activate', 'Activate · ready', function () { showTab('schedule'); openActivate(V('v2')); }],
        ['activate-blocked', 'Activate · not ready (archived breakdown)', function () { var d = { id: 'vx', g: 'g1', term: 't2627a', no: 4, status: 'Draft', progAll: true, progs: [], yearAll: null, years: [], lines: [L('b1', '420.00'), L('b5', '80.00')] }; data.versions.push(d); showTab('schedule'); openActivate(d); }],
        ['history', 'Version history drawer', function () { showTab('schedule'); openHistory('g1'); }],
        ['copy-1', 'Copy Schedule · step 1', function () { ui.term = 't2627b'; showTab('schedule'); openCopy(); $('cReason').value = 'Prepare 2nd Semester fees'; }],
        ['copy-2', 'Copy Schedule · step 2 (skips shown)', function () { ui.term = 't2627b'; showTab('schedule'); openCopy(); $('cReason').value = 'Prepare 2nd Semester fees'; $('cNext').click(); }],
        ['catalogue', 'Fee Catalogue', function () { showTab('catalogue'); }],
        ['catalogue-archived', 'Fee Catalogue · archived shown', function () { ui.showArchived = true; $('showArchived').checked = true; showTab('catalogue'); }],
        ['add-group', 'Add group', function () { showTab('catalogue'); addGroup(); }],
        ['edit-group', 'Edit group', function () { showTab('catalogue'); editGroup(group('g1')); }],
        ['archive-breakdown', 'Archive breakdown', function () { showTab('catalogue'); archiveItem('breakdown', bd('b2')); }],
        ['restore-blocked', 'Restore blocked by a duplicate name (pop-up)', function () { ui.showArchived = true; $('showArchived').checked = true; showTab('catalogue'); bd('b9').name = 'Computer Laboratory'; restoreItem('breakdown', bd('b9'), group('g3').bds); }],
        ['priority', 'Set payment priority', function () { showTab('catalogue'); setPriority(); }],
        ['reorder', 'Reorder breakdowns', function () { showTab('catalogue'); reorder(group('g1')); }],
        ['codes', 'Program codes drawer', function () { showTab('catalogue'); renderCodes(); offcanvas('codesPanel').show(); }],
        ['popup-success', 'Pop-up: success', function () { showTab('schedule'); notify('success', 'Schedule activated', 'Supplementary v2 is now active. No one was billed.'); }],
        ['popup-error', 'Pop-up: error', function () { showTab('catalogue'); notify('error', 'Cannot restore', 'Another active group already uses the name "Miscellaneous". Rename one of them first.'); }],
        ['popup-warning', 'Pop-up: warning', function () { showTab('schedule'); notify('warning', 'The draft was not saved', 'Please choose the year levels (All, or the exact year levels) and enter a reason for the change.'); }],
        ['popup-confirm', 'Pop-up: confirmation', function () { showTab('catalogue'); renderCodes(); window.smsPopup.confirm({ tone: 'danger', icon: 'ti-archive', title: 'Archive BSBA?', message: 'It can no longer be chosen in new drafts. Schedules that already use it are not changed.', reasons: { closed: 'Program closed', wrong: 'Added by mistake' }, actionLabel: 'Yes, archive', actionIcon: 'ti-archive' }); }]
    ];
    $('reviewList').innerHTML = STATES.map(function (s) { return '<a href="#' + s[0] + '" class="list-group-item list-group-item-action">' + esc(s[1]) + ' <code>#' + s[0] + '</code></a>'; }).join('');
    function go(hash) {
        var s = STATES.filter(function (x) { return x[0] === hash; })[0] || STATES[0];
        hideAll(); reset();
        setTimeout(function () { s[2](); }, 0);
    }
    window.addEventListener('hashchange', function () { go(location.hash.slice(1)); });
    $('themeToggle').addEventListener('change', function () { setTheme(this.checked ? 'dark' : 'light'); });
    document.querySelectorAll('[data-noop]').forEach(function (a) { a.addEventListener('click', function (e) { e.preventDefault(); }); });
    go(location.hash.slice(1));
})();
