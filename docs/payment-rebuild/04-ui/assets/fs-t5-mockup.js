/*
 * FS-T5a static mockup. No backend, no API, no database.
 * All names, IDs, and dates are synthetic sample data.
 * Rules follow J5 Master Register Rev 5 and AcademicTermService (FS-T4).
 */
(function () {
    'use strict';

    var params = new URLSearchParams(location.search);
    var SHOT = params.get('shot') === '1';
    if (params.get('theme') === 'dark') setTheme('dark');
    if (SHOT) document.documentElement.classList.add('mock-shot');
    if (SHOT) document.querySelectorAll('.modal.fade, .offcanvas').forEach(function (m) { m.classList.remove('fade'); });

    // ------------------------------------------------------------------ data
    var ADMIN = 'Sample Admin A';
    var ADMIN_B = 'Sample Admin B';

    function h(at, action, by, reason) { return { at: at, action: action, by: by, reason: reason || '' }; }

    function baseData(variant) {
        var d = {
            years: [
                { id: 'ay27', label: '2027-2028', start: '2027-07-01', end: '2028-06-30', desc: 'Sample academic year', archived: false, finance: false },
                { id: 'ay26', label: '2026-2027', start: '2026-06-01', end: '2027-06-30', desc: 'Sample academic year', archived: false, finance: true },
                { id: 'ay25', label: '2025-2026', start: '2025-06-01', end: '2026-05-31', desc: 'Sample academic year', archived: false, finance: true },
                { id: 'ay24', label: '2024-2025', start: '2024-06-01', end: '2025-05-31', desc: 'Sample academic year', archived: true, finance: true }
            ],
            terms: [
                { id: 't27a', ay: 'ay27', sem: '1st Semester', name: '1st Semester, AY 2027-2028', desc: '', start: '2027-08-02', end: '2027-12-18', status: 'Upcoming', opened: false, billing: false,
                  history: [h('2026-11-10 14:05', 'Created (Upcoming)', ADMIN)] },
                { id: 't26a', ay: 'ay26', sem: '1st Semester', name: '1st Semester, AY 2026-2027', desc: 'Regular term', start: '2026-08-03', end: '2026-12-19', status: 'Open', opened: true, billing: true,
                  history: [
                      h('2026-05-20 09:14', 'Created (Upcoming)', ADMIN),
                      h('2026-07-28 10:02', 'Details changed: end date Dec 12, 2026 → Dec 19, 2026', ADMIN, 'Finals week moved by one week (sample).'),
                      h('2026-08-01 08:30', 'Opened (Upcoming → Open)', ADMIN, 'Confirmed on the opening summary.')
                  ] },
                { id: 't26b', ay: 'ay26', sem: '2nd Semester', name: '2nd Semester, AY 2026-2027', desc: '', start: '2027-01-11', end: '2027-05-15', status: 'Upcoming', opened: false, billing: false,
                  history: [h('2026-10-02 11:20', 'Created (Upcoming)', ADMIN)] },
                { id: 't26s', ay: 'ay26', sem: 'Summer', name: 'Summer, AY 2026-2027', desc: 'May not be offered (sample)', start: '2027-05-24', end: '2027-06-26', status: 'Upcoming', opened: false, billing: false,
                  history: [h('2026-10-02 11:24', 'Created (Upcoming)', ADMIN)] },
                { id: 't25a', ay: 'ay25', sem: '1st Semester', name: '1st Semester, AY 2025-2026', desc: '', start: '2025-08-04', end: '2025-12-20', status: 'Closed', opened: true, billing: true,
                  history: [
                      h('2025-05-19 09:00', 'Created (Upcoming)', ADMIN),
                      h('2025-08-01 08:15', 'Opened (Upcoming → Open)', ADMIN, 'Confirmed on the opening summary.'),
                      h('2026-01-09 16:40', 'Closed (Open → Closed)', ADMIN_B, 'All term work finished (sample). Confirmed every enrolled student was assessed.')
                  ] },
                { id: 't25b', ay: 'ay25', sem: '2nd Semester', name: '2nd Semester, AY 2025-2026', desc: '', start: '2026-01-12', end: '2026-05-16', status: 'Closed', opened: true, billing: true,
                  history: [
                      h('2025-10-06 10:00', 'Created (Upcoming)', ADMIN),
                      h('2026-01-10 08:05', 'Opened (Upcoming → Open)', ADMIN, 'Confirmed on the opening summary.'),
                      h('2026-06-05 15:30', 'Closed (Open → Closed)', ADMIN, 'All term work finished (sample). Confirmed every enrolled student was assessed.')
                  ] },
                { id: 't25s', ay: 'ay25', sem: 'Summer', name: 'Summer, AY 2025-2026', desc: 'Not offered (sample)', start: '2026-05-18', end: '2026-05-30', status: 'Archived', opened: false, billing: false,
                  history: [
                      h('2025-10-06 10:03', 'Created (Upcoming)', ADMIN),
                      h('2026-04-20 13:12', 'Archived without opening (Upcoming → Archived)', ADMIN, 'Summer term not offered this year (sample).')
                  ] },
                { id: 't24a', ay: 'ay24', sem: '1st Semester', name: '1st Semester, AY 2024-2025', desc: '', start: '2024-08-05', end: '2024-12-21', status: 'Archived', opened: true, billing: true,
                  history: [
                      h('2024-05-15 09:00', 'Created (Upcoming)', ADMIN),
                      h('2024-08-01 08:00', 'Opened (Upcoming → Open)', ADMIN, 'Confirmed on the opening summary.'),
                      h('2025-01-10 17:00', 'Closed (Open → Closed)', ADMIN, 'All term work finished (sample). Confirmed every enrolled student was assessed.'),
                      h('2025-07-02 10:30', 'Archived (Closed → Archived)', ADMIN_B, 'No pending work left (sample).')
                  ] },
                { id: 't24b', ay: 'ay24', sem: '2nd Semester', name: '2nd Semester, AY 2024-2025', desc: '', start: '2025-01-13', end: '2025-05-17', status: 'Archived', opened: true, billing: true,
                  history: [
                      h('2024-10-01 09:00', 'Created (Upcoming)', ADMIN),
                      h('2025-01-11 08:00', 'Opened (Upcoming → Open)', ADMIN, 'Confirmed on the opening summary.'),
                      h('2025-06-06 16:00', 'Closed (Open → Closed)', ADMIN, 'All term work finished (sample). Confirmed every enrolled student was assessed.'),
                      h('2025-07-02 10:35', 'Archived (Closed → Archived)', ADMIN_B, 'No pending work left (sample).')
                  ] }
            ],
            // Close blockers by term (shape mirrors PaymentTermCloseBlockerReader; IDs are synthetic).
            blockers: {
                t26a: [
                    { code: 'PENDING_PAYMENT_VERIFICATION', title: 'Payments waiting for verification', items: ['Payment SAMPLE-P-0012 (Pending)', 'Payment SAMPLE-P-0015 (Pending)', 'Payment SAMPLE-P-0019 (Pending)'] },
                    { code: 'UNRESOLVED_PAYMENT_CONCERNS', title: 'Payment concerns not yet resolved', items: ['Concern SAMPLE-C-0031 (Under review)', 'Concern SAMPLE-C-0034 (Rejected, no review reason recorded)'] },
                    { code: 'UNPLACED_PAYMENT_CONCERNS', title: 'Payment concerns not linked to a payment', note: 'These block closing every term until they are linked or resolved.', items: ['Concern SAMPLE-C-0027 (no payment linked)'] },
                    { code: 'UNFINISHED_RECONCILIATION', title: 'Bank reconciliation not finished', items: ['Bank line SAMPLE-B-0108, Oct 14, 2026 (Unmatched)'] }
                ]
            }
        };
        if (variant === 'empty') { d.years = []; d.terms = []; }
        if (variant === 'firstClosed') { // 1st Semester 2026-2027 already closed, so 2nd Semester can open.
            var t = d.terms.filter(function (x) { return x.id === 't26a'; })[0];
            t.status = 'Closed';
            t.history.push(h('2026-12-21 16:10', 'Closed (Open → Closed)', ADMIN, 'All term work finished (sample). Confirmed every enrolled student was assessed.'));
        }
        if (variant === 'closeReady') d.blockers = {};
        return d;
    }

    var data = baseData();

    // ------------------------------------------------------------------ helpers
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    function fmtDate(s) { if (!s) return '—'; var p = s.split('-'); return MONTHS[+p[1] - 1] + ' ' + (+p[2]) + ', ' + p[0]; }
    function fmtStamp(s) {
        var p = s.split(' '), t = p[1].split(':'), hr = +t[0], ap = hr >= 12 ? 'PM' : 'AM';
        return fmtDate(p[0]) + ', ' + ((hr % 12) || 12) + ':' + t[1] + ' ' + ap;
    }
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function $(id) { return document.getElementById(id); }
    function year(id) { return data.years.filter(function (y) { return y.id === id; })[0]; }
    function term(id) { return data.terms.filter(function (t) { return t.id === id; })[0]; }
    function termsOf(ayId) { return data.terms.filter(function (t) { return t.ay === ayId; }); }
    function overlaps(a1, a2, b1, b2) { return a1 <= b2 && b1 <= a2; } // inclusive calendar days (OR-08)

    // J5.18, OR-04, OR-13: AY status is derived, except Archived.
    function ayStatus(y) {
        if (y.archived) return 'Archived';
        var ts = termsOf(y.id);
        if (ts.length && ts.every(function (t) { return t.status === 'Closed' || t.status === 'Archived'; })) return 'Completed';
        if (!ts.some(function (t) { return t.opened; })) return 'Upcoming';
        return 'Active';
    }
    function ayAcceptsTerms(y) { var s = ayStatus(y); return s === 'Upcoming' || s === 'Active'; }

    var BADGE = {
        Upcoming: ['is-info', 'ti-clock'], Open: ['is-success', 'ti-door-enter'], Closed: ['is-muted', 'ti-lock'], Archived: ['is-muted', 'ti-archive'],
        Active: ['is-success', 'ti-player-play'], Completed: ['is-muted', 'ti-flag-check']
    };
    function badge(s) { var b = BADGE[s]; return '<span class="payment-status ' + b[0] + '"><i class="ti ' + b[1] + '" aria-hidden="true"></i>' + esc(s) + '</span>'; }

    // ------------------------------------------------------------------ modals
    var modals = {};
    ['ayModal', 'termModal', 'openModal', 'openFailModal', 'closeModal', 'archiveModal', 'msgModal'].forEach(function (id) { modals[id] = bootstrap.Modal.getOrCreateInstance($(id)); });
    var panel = bootstrap.Offcanvas.getOrCreateInstance($('detailsPanel'));
    var review = bootstrap.Offcanvas.getOrCreateInstance($('reviewPanel'));

    function hideAll() {
        Object.keys(modals).forEach(function (k) { modals[k].hide(); });
        panel.hide(); review.hide();
        document.querySelectorAll('.modal-backdrop, .offcanvas-backdrop').forEach(function (b) { b.remove(); });
        document.body.classList.remove('modal-open'); document.body.style.removeProperty('overflow'); document.body.style.removeProperty('padding-right');
    }
    function show(id) { modals[id].show(); }

    var MSG = {
        success: ['is-success', 'ti-circle-check', 'Done'],
        error: ['is-danger', 'ti-circle-x', 'Not saved'],
        warning: ['is-warning', 'ti-alert-triangle', 'Check this'],
        info: ['is-info', 'ti-info-circle', 'Information']
    };
    // Every user-facing message is a dialog with an icon (CLAUDE.md §14). No banners.
    function message(type, title, text, sub) {
        var m = MSG[type];
        $('msgIcon').className = 'fs-dialog-icon ' + m[0];
        $('msgIcon').innerHTML = '<i class="ti ' + m[1] + '" aria-hidden="true"></i>';
        $('msgKicker').textContent = m[2];
        $('msgTitle').textContent = title;
        $('msgText').textContent = text;
        $('msgSub').innerHTML = sub || '';
        var stacked = document.querySelector('.modal.show:not(#msgModal)');
        $('msgModal').classList.toggle('fs-stacked', !!stacked);
        show('msgModal');
        if (stacked) setTimeout(function () { var bs = document.querySelectorAll('.modal-backdrop'); if (bs.length) bs[bs.length - 1].classList.add('fs-stacked-backdrop'); }, 0);
    }
    function list(items) { return '<ul class="mb-0 ps-3">' + items.map(function (i) { return '<li>' + esc(i) + '</li>'; }).join('') + '</ul>'; }

    // ------------------------------------------------------------------ render
    function render() {
        var q = $('fAy').value.trim(), st = $('fStatus').value, sort = $('fSort').value;
        var years = data.years.slice().sort(function (a, b) { return sort === 'old' ? (a.start < b.start ? -1 : 1) : (a.start < b.start ? 1 : -1); });
        if (q) years = years.filter(function (y) { return y.label.indexOf(q) !== -1; });
        $('ayEmpty').hidden = data.years.length !== 0;
        document.querySelector('#tab-terms .fs-toolbar').hidden = data.years.length === 0;
        $('ayList').innerHTML = years.map(function (y) {
            var s = ayStatus(y), ts = termsOf(y.id).sort(function (a, b) { return a.start < b.start ? -1 : 1; });
            var shown = st ? ts.filter(function (t) { return t.status === st; }) : ts;
            var editable = s === 'Upcoming' || s === 'Active';
            var head = '<div class="fs-ay-head"><div><h2 class="fs-ay-title">AY ' + esc(y.label) + '</h2>' +
                '<div class="fs-ay-meta"><span><i class="ti ti-calendar" aria-hidden="true"></i> <span class="fs-dates">' + fmtDate(y.start) + ' – ' + fmtDate(y.end) + '</span></span>' +
                '<span><i class="ti ti-list-numbers" aria-hidden="true"></i> ' + ts.length + (ts.length === 1 ? ' term' : ' terms') + '</span></div></div>' +
                badge(s) + '<div class="fs-ay-actions">' +
                (editable ? '<button class="btn btn-sm btn-outline-primary" data-action="create-term" data-ay="' + y.id + '"><i class="ti ti-calendar-plus me-1" aria-hidden="true"></i>Add Term</button>' +
                            '<button class="btn btn-sm btn-outline-secondary" data-action="edit-ay" data-ay="' + y.id + '"><i class="ti ti-pencil me-1" aria-hidden="true"></i>Edit</button>'
                          : '<span class="fs-lock-hint m-0"><i class="ti ti-eye" aria-hidden="true"></i>View-only</span>') +
                '</div></div>';
            var body;
            if (!ts.length) body = '<div class="fs-ay-empty">No terms yet. Use <strong>Add Term</strong> to create the first term of this year.</div>';
            else if (!shown.length) body = '<div class="fs-ay-empty">No ' + esc(st) + ' terms in this year.</div>';
            else body = '<div class="table-responsive"><table class="table fs-term-table"><colgroup><col style="width:26%"><col style="width:12%"><col style="width:20%"><col style="width:11%"><col style="width:31%"></colgroup><thead><tr><th>Term name</th><th>Semester</th><th>Dates</th><th>Status</th><th class="text-end">Actions</th></tr></thead><tbody>' +
                shown.map(termRow).join('') + '</tbody></table></div>';
            return '<article class="fs-card fs-ay">' + head + body + '</article>';
        }).join('');
    }

    function termRow(t) {
        var a = [];
        a.push(btn('details', t.id, 'ti-file-description', t.status === 'Closed' || t.status === 'Archived' ? 'View' : 'Details', 'btn-outline-secondary'));
        if (t.status === 'Upcoming' || t.status === 'Open') a.push(btn('edit-term', t.id, 'ti-pencil', 'Edit', 'btn-outline-secondary'));
        if (t.status === 'Upcoming') a.push(btn('open-term', t.id, 'ti-door-enter', 'Open', 'btn-outline-primary'));
        if (t.status === 'Open') a.push(btn('close-term', t.id, 'ti-lock', 'Close', 'btn-outline-danger'));
        if (t.status === 'Closed' || (t.status === 'Upcoming' && !t.opened)) a.push(btn('archive-term', t.id, 'ti-archive', 'Archive', 'btn-outline-secondary'));
        // No Reopen and no Restore, not even disabled (UI-05, J5.2, J5.32).
        return '<tr><td><div class="fs-term-name">' + esc(t.name) + '</div>' + (t.desc ? '<div class="fs-term-desc">' + esc(t.desc) + '</div>' : '') + '</td>' +
            '<td>' + esc(t.sem) + '</td><td class="fs-dates">' + fmtDate(t.start) + ' – ' + fmtDate(t.end) + '</td><td>' + badge(t.status) + '</td>' +
            '<td><div class="fs-row-actions">' + a.join('') + '</div></td></tr>';
    }
    function btn(action, id, icon, label, cls) {
        return '<button class="btn btn-sm ' + cls + '" data-action="' + action + '" data-term="' + id + '"><i class="ti ' + icon + ' me-1" aria-hidden="true"></i>' + label + '</button>';
    }

    // ------------------------------------------------------------------ AY form
    var ayEditing = null;
    function openAyForm(ayId) {
        ayEditing = ayId ? year(ayId) : null;
        var y = ayEditing, s = y ? ayStatus(y) : 'new';
        $('ayModalTitle').textContent = y ? 'Edit Academic Year' : 'Add Academic Year';
        $('ayLabel').value = y ? y.label : '';
        $('ayStart').value = y ? y.start : '';
        $('ayEnd').value = y ? y.end : '';
        $('ayDesc').value = y ? y.desc : '';
        $('ayReason').value = '';
        $('ayReasonWrap').hidden = !y;
        // OR-04 and I4: label editable only while Upcoming and before any billing.
        var labelLocked = y && (s !== 'Upcoming' || y.finance);
        $('ayLabel').disabled = !!labelLocked;
        $('ayLabelLock').hidden = !labelLocked;
        $('ayLabelLock').querySelector('span').textContent = labelLocked
            ? (s !== 'Upcoming' ? 'Locked. A term in this year has been opened.' : 'Locked. Billing exists for this year.') : '';
        $('ayDatesHint').hidden = !(y && s === 'Active');
        $('ayDatesHint').querySelector('span').textContent = 'Dates can change only if every term stays inside the new range.';
        show('ayModal');
    }
    $('aySave').addEventListener('click', function () {
        var missing = [];
        if (!$('ayLabel').value.trim()) missing.push('Academic Year');
        if (!$('ayStart').value) missing.push('Start date');
        if (!$('ayEnd').value) missing.push('End date');
        if (ayEditing && !$('ayReason').value.trim()) missing.push('Reason for change');
        if (missing.length) return message('error', 'Some details are missing', 'Fill in these fields, then save again.', list(missing));
        if ($('ayEnd').value <= $('ayStart').value) return message('error', 'Check the dates', 'The end date must be after the start date.');
        var clash = data.years.filter(function (o) { return o !== ayEditing && overlaps($('ayStart').value, $('ayEnd').value, o.start, o.end); });
        if (clash.length) return message('error', 'Dates overlap another year', 'Academic years cannot overlap. This range overlaps:', list(clash.map(function (o) { return 'AY ' + o.label + ' (' + fmtDate(o.start) + ' – ' + fmtDate(o.end) + ')'; })));
        if (ayEditing) {
            ayEditing.label = $('ayLabel').value.trim(); ayEditing.start = $('ayStart').value; ayEditing.end = $('ayEnd').value; ayEditing.desc = $('ayDesc').value;
        } else {
            data.years.push({ id: 'ay' + Date.now(), label: $('ayLabel').value.trim(), start: $('ayStart').value, end: $('ayEnd').value, desc: $('ayDesc').value, archived: false, finance: false });
        }
        modals.ayModal.hide(); render();
        message('success', ayEditing ? 'Academic year updated' : 'Academic year added', ayEditing ? 'Your changes were saved and recorded.' : 'You can now add its terms.');
    });

    // ------------------------------------------------------------------ Term form
    var termEditing = null;
    function setLock(key, locked, text) {
        var el = document.querySelector('[data-lock="' + key + '"]');
        el.hidden = !locked; el.querySelector('span').textContent = text || '';
    }
    function openTermForm(termId, ayId) {
        termEditing = termId ? term(termId) : null;
        var t = termEditing;
        $('termModalTitle').textContent = t ? 'Edit Term' : 'Add Term';
        $('tAy').innerHTML = data.years.filter(function (y) { return ayAcceptsTerms(y) || (t && y.id === t.ay); })
            .map(function (y) { return '<option value="' + y.id + '">AY ' + esc(y.label) + '</option>'; }).join('');
        $('tAy').value = t ? t.ay : (ayId || $('tAy').value);
        $('tSem').value = t ? t.sem : '1st Semester';
        $('tName').value = t ? t.name : '';
        $('tStart').value = t ? t.start : '';
        $('tEnd').value = t ? t.end : '';
        $('tDesc').value = t ? t.desc : '';
        $('tReason').value = '';
        $('tReasonWrap').hidden = !t;
        // D.2 and I4: which fields are locked by status.
        var open = t && t.status === 'Open', billed = t && t.billing;
        $('tAy').disabled = !!open; setLock('ay', open, 'Fixed once the term is opened.');
        $('tSem').disabled = !!open; setLock('sem', open, 'Fixed once the term is opened.');
        $('tStart').disabled = $('tEnd').disabled = !!billed;
        setLock('start', billed, 'Locked. Billing exists for this term.');
        setLock('end', billed, 'Locked. Billing exists for this term.');
        $('tHelp').textContent = t && t.status === 'Upcoming'
            ? 'While a term is Upcoming, every field can be corrected. Dates are calendar days in Manila time; start and end days are included.'
            : 'Dates are calendar days in Manila time. Start and end days are included.';
        show('termModal');
    }
    $('termSave').addEventListener('click', function () {
        var missing = [];
        if (!$('tAy').value) missing.push('Academic Year');
        if (!$('tName').value.trim()) missing.push('Term name');
        if (!$('tStart').value) missing.push('Start date');
        if (!$('tEnd').value) missing.push('End date');
        if (termEditing && !$('tReason').value.trim()) missing.push('Reason for change');
        if (missing.length) return message('error', 'Some details are missing', 'Fill in these fields, then save again.', list(missing));
        var ay = year($('tAy').value), sem = $('tSem').value, s = $('tStart').value, e = $('tEnd').value;
        var problems = [];
        if (e <= s) problems.push('End date must be after the start date.');
        if (s < ay.start || e > ay.end) problems.push('Dates must be inside AY ' + ay.label + ' (' + fmtDate(ay.start) + ' – ' + fmtDate(ay.end) + ').');
        var dup = data.terms.filter(function (o) { return o !== termEditing && o.ay === ay.id && o.sem === sem; });
        if (dup.length) problems.push(sem + ' already exists in AY ' + ay.label + ' (' + dup[0].status + '). Each year can have only one ' + sem + ', even if archived.');
        data.terms.filter(function (o) { return o !== termEditing && overlaps(s, e, o.start, o.end); })
            .forEach(function (o) { problems.push('Dates overlap ' + o.name + ' (' + fmtDate(o.start) + ' – ' + fmtDate(o.end) + ', ' + o.status + ').'); });
        if (problems.length) return message('error', 'The term was not saved', 'Fix these items, then save again.', list(problems));
        if (termEditing) {
            Object.assign(termEditing, { ay: ay.id, sem: sem, name: $('tName').value.trim(), start: s, end: e, desc: $('tDesc').value });
            termEditing.history.push(h(nowStamp(), 'Details changed', ADMIN, $('tReason').value.trim()));
        } else {
            data.terms.push({ id: 't' + Date.now(), ay: ay.id, sem: sem, name: $('tName').value.trim(), desc: $('tDesc').value, start: s, end: e, status: 'Upcoming', opened: false, billing: false,
                history: [h(nowStamp(), 'Created (Upcoming)', ADMIN)] });
        }
        modals.termModal.hide(); render();
        message('success', termEditing ? 'Term updated' : 'Term added', termEditing ? 'Your changes were saved and recorded in the term history.' : 'The new term is Upcoming. Open it when it is ready.');
    });
    function nowStamp() { return '2026-11-14 10:00'; } // fixed sample clock

    // ------------------------------------------------------------------ Open (J5.41-J5.44)
    var CHECK_TITLES = {
        REQUIRED_FIELDS_COMPLETE: 'Required details are complete',
        ACADEMIC_YEAR_ACCEPTS_TERMS: 'The academic year accepts terms',
        DATES_VALID_INSIDE_ACADEMIC_YEAR: 'Dates are inside the academic year',
        NO_DATE_OVERLAP: 'Dates do not overlap another term',
        NO_OTHER_OPEN_TERM: 'No other term is open'
    };
    function openingChecks(t) {
        var ay = year(t.ay), c = [];
        var missing = [['Academic Year', t.ay], ['Semester', t.sem], ['Term name', t.name], ['Start date', t.start], ['End date', t.end]]
            .filter(function (f) { return !f[1]; }).map(function (f) { return f[0]; });
        c.push({ code: 'REQUIRED_FIELDS_COMPLETE', pass: !missing.length, ok: 'Academic Year, semester, term name, start date, and end date are filled in.', bad: missing.map(function (m) { return 'Missing: ' + m; }) });
        c.push({ code: 'ACADEMIC_YEAR_ACCEPTS_TERMS', pass: ayAcceptsTerms(ay), ok: 'AY ' + ay.label + ' is ' + ayStatus(ay) + '.', bad: ['AY ' + ay.label + ' is ' + ayStatus(ay) + '. It cannot take an open term.'] });
        var inside = t.start >= ay.start && t.end <= ay.end;
        c.push({ code: 'DATES_VALID_INSIDE_ACADEMIC_YEAR', pass: inside, ok: fmtDate(t.start) + ' – ' + fmtDate(t.end) + ' is inside AY ' + ay.label + '.', bad: ['Start date or end date is outside AY ' + ay.label + ' (' + fmtDate(ay.start) + ' – ' + fmtDate(ay.end) + ').'] });
        var ov = data.terms.filter(function (o) { return o !== t && overlaps(t.start, t.end, o.start, o.end); });
        c.push({ code: 'NO_DATE_OVERLAP', pass: !ov.length, ok: 'No other term uses these dates.', bad: ov.map(function (o) { return o.name + ': ' + fmtDate(o.start) + ' – ' + fmtDate(o.end) + ' (' + o.status + ')'; }) });
        var op = data.terms.filter(function (o) { return o !== t && o.status === 'Open'; });
        c.push({ code: 'NO_OTHER_OPEN_TERM', pass: !op.length, ok: 'No term is open right now.', bad: op.map(function (o) { return o.name + ' is Open. Close it before opening another term.'; }) });
        return c;
    }
    function checkItems(checks) {
        return checks.map(function (c) {
            return '<li class="' + (c.pass ? 'is-pass' : 'is-fail') + '"><i class="ti ' + (c.pass ? 'ti-circle-check' : 'ti-circle-x') + ' fs-check-icon" aria-hidden="true"></i><div>' +
                '<div class="fs-check-title">' + esc(CHECK_TITLES[c.code]) + (c.pass ? '' : ' <span class="payment-status is-danger ms-1">Failed</span>') + '</div>' +
                '<div class="fs-check-detail">' + (c.pass ? esc(c.ok) : list(c.bad)) + '</div></div></li>';
        }).join('');
    }
    function summary(rows) { return rows.map(function (r) { return '<div><dt>' + esc(r[0]) + '</dt><dd>' + r[1] + '</dd></div>'; }).join(''); }
    var openTarget = null;
    function startOpen(termId) {
        var t = term(termId), checks = openingChecks(t);
        openTarget = t;
        if (checks.every(function (c) { return c.pass; })) {
            $('openSummary').innerHTML = summary([['Academic Year', 'AY ' + esc(year(t.ay).label)], ['Term name', esc(t.name)], ['Semester', esc(t.sem)],
                ['Dates', fmtDate(t.start) + ' – ' + fmtDate(t.end)], ['Current status', badge(t.status)], ['After opening', badge('Open')]]);
            $('openChecks').innerHTML = checkItems(checks);
            var b = $('openConfirm'); b.disabled = false; b.innerHTML = '<i class="ti ti-door-enter me-1" aria-hidden="true"></i>Yes, open term';
            show('openModal');
        } else {
            showOpenFailure(t, checks);
        }
    }
    function showOpenFailure(t, checks) {
        var failed = checks.filter(function (c) { return !c.pass; }).length;
        $('openFailMsg').textContent = t.name + ' did not pass ' + failed + (failed === 1 ? ' check.' : ' checks.');
        $('openFailChecks').innerHTML = checkItems(checks);
        show('openFailModal');
    }
    $('openConfirm').addEventListener('click', function () {
        var b = this; if (b.disabled) return; // one request even on double-click
        b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Opening…';
        setTimeout(function () {
            openTarget.status = 'Open'; openTarget.opened = true;
            openTarget.history.push(h(nowStamp(), 'Opened (Upcoming → Open)', ADMIN, 'Confirmed on the opening summary.'));
            modals.openModal.hide(); render();
            message('success', 'Term opened', openTarget.name + ' is now Open.', 'Accounting can now activate fees and start billing for this term.');
        }, 700);
    });

    // ------------------------------------------------------------------ Close (J5.24-J5.26, OR-07)
    var closeTarget = null;
    var BLOCKER_ORDER = ['PENDING_PAYMENT_VERIFICATION', 'UNRESOLVED_PAYMENT_CONCERNS', 'UNPLACED_PAYMENT_CONCERNS', 'UNFINISHED_RECONCILIATION'];
    var BLOCKER_OK = {
        PENDING_PAYMENT_VERIFICATION: ['Payments waiting for verification', 'None.'],
        UNRESOLVED_PAYMENT_CONCERNS: ['Payment concerns not yet resolved', 'None.'],
        UNPLACED_PAYMENT_CONCERNS: ['Payment concerns not linked to a payment', 'None.'],
        UNFINISHED_RECONCILIATION: ['Bank reconciliation not finished', 'None.']
    };
    function startClose(termId) {
        var t = term(termId), blockers = data.blockers[t.id] || [];
        closeTarget = t;
        var blocked = blockers.length > 0;
        $('closeIcon').className = 'fs-dialog-icon ' + (blocked ? 'is-danger' : 'is-warning');
        $('closeIcon').innerHTML = '<i class="ti ' + (blocked ? 'ti-lock-x' : 'ti-lock') + '" aria-hidden="true"></i>';
        $('closeModalTitle').textContent = blocked ? 'This term cannot be closed yet' : 'Close this term?';
        $('closeKicker').textContent = blocked ? 'Not ready' : 'Confirm';
        $('closeChecksTitle').textContent = blocked ? 'Items that must be finished first' : 'Checks before closing';
        $('closeMsg').textContent = blocked
            ? t.name + ' has ' + blockers.length + ' unfinished ' + (blockers.length === 1 ? 'item' : 'items') + '.'
            : t.name + ' is ready to close.';
        $('closeSub').textContent = blocked
            ? 'Finish the items below first. Unpaid student balances do not block closing.'
            : 'All checks passed. Confirm below and give a reason. Unpaid student balances do not block closing.';
        $('closeSummary').innerHTML = summary([['Academic Year', 'AY ' + esc(year(t.ay).label)], ['Dates', fmtDate(t.start) + ' – ' + fmtDate(t.end)], ['Status', badge(t.status) + ' → ' + badge('Closed')]]);
        $('closeBlockers').innerHTML = BLOCKER_ORDER.map(function (code) {
            var b = blockers.filter(function (x) { return x.code === code; })[0];
            if (!b) return '<li class="is-pass"><i class="ti ti-circle-check fs-check-icon" aria-hidden="true"></i><div><div class="fs-check-title">' + BLOCKER_OK[code][0] + '</div><div class="fs-check-detail">' + BLOCKER_OK[code][1] + '</div></div></li>';
            return '<li class="is-fail"><i class="ti ti-circle-x fs-check-icon" aria-hidden="true"></i><div><div class="fs-check-title">' + esc(b.title) +
                ' <span class="payment-status is-danger ms-1">' + b.items.length + '</span></div><div class="fs-check-detail">' + (b.note ? esc(b.note) : '') + list(b.items) + '</div></div></li>';
        }).join('') + '<li class="is-note"><i class="ti ti-user-check fs-check-icon" aria-hidden="true"></i><div><div class="fs-check-title">Every enrolled student has been assessed</div>' +
            '<div class="fs-check-detail">Confirmed by you below, until Registrar enrollment data is connected.</div></div></li>';
        $('closeInputs').hidden = blocked;
        $('closeBlockedNote').hidden = !blocked;
        $('closeAssessed').checked = false; $('closeReason').value = '';
        var c = $('closeConfirm'); c.disabled = blocked; c.innerHTML = '<i class="ti ti-lock me-1" aria-hidden="true"></i>Yes, close term';
        show('closeModal');
    }
    $('closeConfirm').addEventListener('click', function () {
        var missing = [];
        if (!$('closeAssessed').checked) missing.push('Confirm that every enrolled student has been assessed');
        if (!$('closeReason').value.trim()) missing.push('Reason for closing');
        if (missing.length) return message('error', 'The term was not closed', 'Complete these items first.', list(missing));
        var b = this; if (b.disabled) return;
        b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Closing…';
        setTimeout(function () {
            closeTarget.status = 'Closed';
            closeTarget.history.push(h(nowStamp(), 'Closed (Open → Closed)', ADMIN, $('closeReason').value.trim() + ' Confirmed every enrolled student was assessed.'));
            modals.closeModal.hide(); render();
            message('success', 'Term closed', closeTarget.name + ' is now Closed.', 'Its fees and billing are locked. Payments on unpaid balances continue.');
        }, 700);
    });

    // ------------------------------------------------------------------ Archive (J5.28, OR-12)
    var archiveTarget = null;
    function startArchive(termId) {
        var t = term(termId), ay = year(t.ay);
        archiveTarget = t;
        var neverOpened = t.status === 'Upcoming' && !t.opened;
        $('archiveModalTitle').textContent = neverOpened ? 'Archive this unused term?' : 'Archive this term?';
        $('archiveMsg').textContent = 'Archive ' + t.name + '?';
        $('archiveRetireNote').hidden = !neverOpened;
        $('archiveRetireText').innerHTML = '<strong>' + esc(t.sem) + ' in AY ' + esc(ay.label) + ' will be retired forever.</strong> ' +
            'This term was never opened. After archiving, no new ' + esc(t.sem) + ' term can ever be created for AY ' + esc(ay.label) + '. Any draft fees prepared for this term are archived with it.';
        $('archiveReason').value = '';
        var c = $('archiveConfirm'); c.disabled = false; c.innerHTML = '<i class="ti ti-archive me-1" aria-hidden="true"></i>Yes, archive term';
        show('archiveModal');
    }
    $('archiveConfirm').addEventListener('click', function () {
        if (!$('archiveReason').value.trim()) return message('error', 'The term was not archived', 'Enter a reason for archiving, then try again.');
        var b = this; if (b.disabled) return;
        b.disabled = true; b.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Archiving…';
        setTimeout(function () {
            var from = archiveTarget.status;
            archiveTarget.status = 'Archived';
            archiveTarget.history.push(h(nowStamp(), from === 'Upcoming' ? 'Archived without opening (Upcoming → Archived)' : 'Archived (Closed → Archived)', ADMIN, $('archiveReason').value.trim()));
            modals.archiveModal.hide(); render();
            message('success', 'Term archived', archiveTarget.name + ' is now Archived.', 'It stays visible as history.');
        }, 700);
    });

    // ------------------------------------------------------------------ Details (J5.33) and read-only view (J5.32)
    function openDetails(termId) {
        var t = term(termId), ro = t.status === 'Closed' || t.status === 'Archived';
        $('detailsTitle').textContent = t.name;
        $('detailsBadges').innerHTML = badge(t.status) + (ro ? '<span class="payment-status is-muted"><i class="ti ti-eye" aria-hidden="true"></i>View-only</span>' : '');
        $('detailsSummary').innerHTML = summary([['Academic Year', 'AY ' + esc(year(t.ay).label)], ['Semester', esc(t.sem)], ['Term name', esc(t.name)],
            ['Start date', fmtDate(t.start)], ['End date', fmtDate(t.end)], ['Description', t.desc ? esc(t.desc) : '<span class="text-muted">None</span>'],
            ['Billing', t.billing ? 'Billing exists for this term' : '<span class="text-muted">No billing yet</span>']]);
        $('detailsHistory').innerHTML = t.history.slice().reverse().map(function (r) {
            return '<tr><td class="text-nowrap">' + fmtStamp(r.at) + '</td><td>' + esc(r.action) + '</td><td class="text-nowrap">' + esc(r.by) + '</td><td>' + (r.reason ? esc(r.reason) : '<span class="text-muted">—</span>') + '</td></tr>';
        }).join('');
        var a = [];
        if (t.status === 'Upcoming' || t.status === 'Open') a.push(btn('edit-term', t.id, 'ti-pencil', 'Edit', 'btn-outline-secondary'));
        if (t.status === 'Upcoming') a.push(btn('open-term', t.id, 'ti-door-enter', 'Open', 'btn-outline-primary'));
        if (t.status === 'Open') a.push(btn('close-term', t.id, 'ti-lock', 'Close', 'btn-outline-danger'));
        if (t.status === 'Closed' || (t.status === 'Upcoming' && !t.opened)) a.push(btn('archive-term', t.id, 'ti-archive', 'Archive', 'btn-outline-secondary'));
        a.push('<button class="btn btn-sm btn-primary" data-bs-dismiss="offcanvas">Done</button>');
        $('detailsActions').innerHTML = a.join('');
        panel.show();
    }

    // ------------------------------------------------------------------ events
    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-action]');
        if (el) {
            var act = el.getAttribute('data-action'), tid = el.getAttribute('data-term');
            if (el.closest('#detailsPanel') && act !== 'details') panel.hide();
            if (act === 'create-ay') openAyForm(null);
            else if (act === 'edit-ay') openAyForm(el.getAttribute('data-ay'));
            else if (act === 'create-term') {
                if (!data.years.some(ayAcceptsTerms)) message('info', 'Add an academic year first', 'Terms belong to an academic year. Add one, then add its terms.');
                else openTermForm(null, el.getAttribute('data-ay'));
            }
            else if (act === 'edit-term') openTermForm(tid);
            else if (act === 'open-term') startOpen(tid);
            else if (act === 'close-term') startClose(tid);
            else if (act === 'archive-term') startArchive(tid);
            else if (act === 'details') openDetails(tid);
            return;
        }
        if (e.target.closest('[data-noop]')) { e.preventDefault(); message('info', 'Not in this mockup', 'Only the Fee Setup page is part of this mockup.'); }
        var tab = e.target.closest('[data-tab]');
        if (tab) selectTab(tab.getAttribute('data-tab'));
    });
    ['fAy', 'fStatus', 'fSort'].forEach(function (id) { $(id).addEventListener('input', render); });
    function selectTab(name) {
        document.querySelectorAll('[data-tab]').forEach(function (b) { var on = b.getAttribute('data-tab') === name; b.classList.toggle('active', on); b.setAttribute('aria-selected', on); });
        $('tab-terms').hidden = name !== 'terms'; $('tab-schedule').hidden = name !== 'schedule'; $('tab-catalogue').hidden = name !== 'catalogue';
        $('pageActions').hidden = name !== 'terms';
    }
    function setTheme(t) { document.documentElement.setAttribute('data-theme', t); document.documentElement.setAttribute('data-bs-theme', t); }
    $('themeToggle').checked = document.documentElement.getAttribute('data-theme') === 'dark';
    $('themeToggle').addEventListener('change', function () { setTheme(this.checked ? 'dark' : 'light'); });

    // ------------------------------------------------------------------ review states
    var STATES = [
        ['overview', '1. Tabs and Academic Terms list', function () {}],
        ['tab-schedule', '1. Placeholder tab (Fee Schedule)', function () { selectTab('schedule'); }],
        ['empty', '10. Empty state (no academic year)', function () {}, 'empty'],
        ['ay-create', '2. Add Academic Year', function () { openAyForm(null); }],
        ['ay-edit-upcoming', '2. Edit Academic Year (Upcoming)', function () { openAyForm('ay27'); }],
        ['ay-edit-active', '2. Edit Academic Year (Active, label locked)', function () { openAyForm('ay26'); }],
        ['term-create', '4. Add Term', function () { openTermForm(null, 'ay27'); }],
        ['term-edit-upcoming', '4. Edit Term (Upcoming, all fields open)', function () { openTermForm('t26b'); }],
        ['term-edit-open', '4. Edit Term (Open with billing, locks shown)', function () { openTermForm('t26a'); }],
        ['open-confirm', '5. Open term: confirmation summary', function () { startOpen('t26b'); }, 'firstClosed'],
        ['open-failed', '5. Open term: failure (another term is Open)', function () { startOpen('t26b'); }],
        ['close-blocked', '6. Close term: blocked', function () { startClose('t26a'); }],
        ['close-ready', '6. Close term: ready', function () { startClose('t26a'); }, 'closeReady'],
        ['archive-closed', '7. Archive a Closed term', function () { startArchive('t25b'); }],
        ['archive-upcoming', '7. Archive a never-opened term (retired forever)', function () { startArchive('t26s'); }],
        ['details-open', '8. Term details and status history (Open)', function () { openDetails('t26a'); }],
        ['view-closed', '9. Read-only view (Closed)', function () { openDetails('t25a'); }],
        ['view-archived', '9. Read-only view (Archived)', function () { openDetails('t24a'); }],
        ['success', '10. Success dialog', function () { message('success', 'Term updated', 'Your changes were saved and recorded in the term history.'); }],
        ['error', '10. Error dialog', function () { message('error', 'Someone else changed this term', 'Your changes were not saved. Another user updated this term after you opened it.', 'Reload the page to see the latest details, then try again.'); }],
        ['error-fields', '10. Error dialog (missing fields)', function () { openTermForm(null, 'ay27'); setTimeout(function () { $('termSave').click(); }, SHOT ? 0 : 350); }]
    ];
    $('reviewList').innerHTML = STATES.map(function (s) { return '<a class="list-group-item list-group-item-action" href="#' + s[0] + '">' + esc(s[1]) + ' <code class="ms-1">#' + s[0] + '</code></a>'; }).join('');

    function applyState() {
        var key = location.hash.replace('#', '') || 'overview';
        var st = STATES.filter(function (s) { return s[0] === key; })[0] || STATES[0];
        hideAll();
        data = baseData(st[3]);
        $('fAy').value = ''; $('fStatus').value = ''; $('fSort').value = 'new';
        selectTab('terms');
        render();
        setTimeout(st[2], SHOT ? 0 : 400);
    }
    window.addEventListener('hashchange', applyState);
    applyState();
})();
