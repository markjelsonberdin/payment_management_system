/*
 * New Fee Setup page: tabs and the Academic Terms tab (FS-T5b).
 *
 * Follows the approved FS-T5a mockup (docs/payment-rebuild/04-ui/). Data comes from
 * modules/payment/api/accounting/academic-terms.php, which calls AcademicTermService.
 *
 * Rules kept here (the server enforces all of them again; the screen only avoids offering an
 * action that would be refused):
 * - No banners and no inline alerts. Every result or error is smsPopup.notify with an icon.
 * - One request per user action: the confirm button turns busy on the first click, and every
 *   write carries one correlation id, so a double-click or a retry cannot apply a change twice.
 * - No Reopen and no Restore control anywhere, not even disabled (J5.2, OR-03, J5.32).
 * - Server text goes into the page only through esc() or textContent.
 */
// Runs after DOMContentLoaded: Bootstrap and sms-popup load after this tag (includes/scripts.php).
document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    var page = document.getElementById('feeSetupPage');
    if (!page) return;

    // ------------------------------------------------------------------ tabs
    function syncTabUrl(name) {
        if (!window.history || typeof window.history.replaceState !== 'function') return;
        try {
            var url = new URL(window.location.href);
            url.searchParams.set('tab', name);
            if (name !== 'schedule') {
                url.searchParams.delete('term_id');
            }
            window.history.replaceState(null, '', url.pathname + url.search + url.hash);
        } catch (e) { /* non-fatal */ }
    }
    function showTab(name, updateUrl) {
        document.querySelectorAll('.fs-tabs [data-tab]').forEach(function (b) {
            var on = b.getAttribute('data-tab') === name;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            b.setAttribute('tabindex', on ? '0' : '-1');
        });
        ['schedule', 'catalogue', 'terms'].forEach(function (t) {
            var panel = document.getElementById('tab-' + t);
            if (panel) panel.hidden = t !== name;
        });
        var actions = document.getElementById('termsPageActions');
        if (actions) actions.hidden = !(name === 'terms' && canManage && state.loaded);
        if (updateUrl) syncTabUrl(name);
        if (readyToLoad && name === 'terms' && canManage && !state.loaded && !state.loading) load();
    }
    var tabButtons = Array.prototype.slice.call(document.querySelectorAll('.fs-tabs [role="tab"]'));
    tabButtons.forEach(function (b, idx) {
        b.addEventListener('click', function () { showTab(b.getAttribute('data-tab'), true); });
        b.addEventListener('keydown', function (e) {
            var next = -1;
            if (e.key === 'ArrowRight') next = (idx + 1) % tabButtons.length;
            else if (e.key === 'ArrowLeft') next = (idx - 1 + tabButtons.length) % tabButtons.length;
            else if (e.key === 'Home') next = 0;
            else if (e.key === 'End') next = tabButtons.length - 1;
            if (next === -1) return;
            e.preventDefault();
            tabButtons[next].focus();
            tabButtons[next].click();
        });
    });

    var canManage = page.getAttribute('data-can-manage-terms') === '1';
    var state = { loaded: false, loading: false, years: [], terms: [], currentAyId: null, csrf: '' };
    var readyToLoad = false;
    var initialTab = page.getAttribute('data-initial-tab') || (canManage ? 'terms' : 'schedule');
    var hadTabFallback = (page.getAttribute('data-tab-fallback') || '') !== '';
    showTab(initialTab, hadTabFallback);
    if (!canManage) return; // The tab shows a "no permission" empty state; nothing to load.

    var API = page.getAttribute('data-terms-api');
    var K = window.FeeSetupKit; // shared FS-UI-R1 parts: "⋯" menus, checks block, form gates, load-error pop-up

    // ------------------------------------------------------------------ helpers
    function $(id) { return document.getElementById(id); }
    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    // Dates are calendar days (OR-08); format the string directly, never through Date(), so the
    // browser's time zone cannot shift a day.
    function fmtDate(s) {
        if (!s) return '—';
        var p = String(s).slice(0, 10).split('-');
        return MONTHS[+p[1] - 1] + ' ' + (+p[2]) + ', ' + p[0];
    }
    // Stored times come from the database clock on the +08:00 Payment connection (Manila).
    function fmtStamp(s) {
        if (!s) return '—';
        var p = String(s).split(' '), t = (p[1] || '00:00').split(':'), hr = +t[0];
        return fmtDate(p[0]) + ', ' + ((hr % 12) || 12) + ':' + t[1] + ' ' + (hr >= 12 ? 'PM' : 'AM');
    }
    var SEM = { '1st': '1st Semester', '2nd': '2nd Semester', 'Summer': 'Summer' };
    var WORD = { UPCOMING: 'Upcoming', OPEN: 'Open', CLOSED: 'Closed', ARCHIVED: 'Archived', ACTIVE: 'Active', COMPLETED: 'Completed' };
    var BADGE = {
        UPCOMING: ['is-info', 'ti-clock'], OPEN: ['is-success', 'ti-door-enter'], CLOSED: ['is-muted', 'ti-lock'],
        ARCHIVED: ['is-muted', 'ti-archive'], ACTIVE: ['is-success', 'ti-player-play'], COMPLETED: ['is-muted', 'ti-flag-check']
    };
    function badge(s) {
        var b = BADGE[s] || ['is-muted', 'ti-point'];
        return '<span class="payment-status ' + b[0] + '"><i class="ti ' + b[1] + '" aria-hidden="true"></i>' + esc(WORD[s] || s) + '</span>';
    }
    function year(id) { return state.years.filter(function (y) { return y.academic_year_id === id; })[0]; }
    function term(id) { return state.terms.filter(function (t) { return t.academic_term_id === id; })[0]; }
    function termsOf(ayId) { return state.terms.filter(function (t) { return t.academic_year_id === ayId; }); }
    function summary(rows) { return rows.map(function (r) { return '<div><dt>' + esc(r[0]) + '</dt><dd>' + r[1] + '</dd></div>'; }).join(''); }
    function list(items) { return '<ul class="mb-0 ps-3">' + items.map(function (i) { return '<li>' + esc(i) + '</li>'; }).join('') + '</ul>'; }
    function joinList(items) { return items.length < 2 ? items.join('') : items.slice(0, -1).join(', ') + ' and ' + items[items.length - 1]; }

    function uuid() {
        if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
        var b = new Uint8Array(16);
        crypto.getRandomValues(b);
        b[6] = (b[6] & 0x0f) | 0x40; b[8] = (b[8] & 0x3f) | 0x80;
        var h = Array.prototype.map.call(b, function (x) { return (x + 256).toString(16).slice(1); }).join('');
        return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
    }

    // Every message is a pop-up with an icon (owner rule: no banners, no inline alerts).
    function notify(type, title, message) {
        return window.smsPopup.notify({ type: type, title: title, message: message });
    }

    // ------------------------------------------------------------------ API
    function get(params) {
        var q = new URLSearchParams(params).toString();
        return fetch(API + '?' + q, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(readJson).then(function (r) {
                if (r.body && r.body.csrf_token) state.csrf = r.body.csrf_token;
                return r;
            });
    }
    /**
     * One write. The caller passes the correlation id for this user action. The id is reused only
     * when the request never got an answer (network failure), so a retry stays the same request.
     */
    function post(action, body, cid) {
        var payload = Object.assign({ action: action }, body);
        return fetch(API, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': state.csrf, 'X-Correlation-Id': cid },
            body: JSON.stringify(payload)
        }).then(readJson);
    }
    function readJson(res) {
        return res.json().catch(function () { return { ok: false, error: 'BAD_RESPONSE', message: 'The server sent an unexpected answer. Try again.' }; })
            .then(function (body) { return { status: res.status, body: body }; });
    }
    function serverError(r, title) {
        var b = r.body || {};
        if (r.status === 401) return notify('error', 'Please sign in again', b.message || 'Your session has ended.');
        return notify('error', title, b.message || 'The request could not be completed.');
    }
    function networkError(title) {
        return notify('error', title, 'The server could not be reached. Nothing was confirmed. Check your connection, then try again.');
    }

    // ------------------------------------------------------------------ busy buttons (one request per action)
    function setBusy(btn, busy) {
        btn.disabled = busy;
        btn.setAttribute('aria-busy', busy ? 'true' : 'false');
        var icon = btn.getAttribute('data-icon');
        btn.innerHTML = busy
            ? '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>' + esc(btn.getAttribute('data-busy'))
            : '<i class="ti ' + esc(icon) + ' me-1" aria-hidden="true"></i>' + esc(btn.getAttribute('data-label'));
    }
    /**
     * Runs one write for a dialog. A second click while the first is in flight does nothing.
     * @param {HTMLButtonElement} btn
     * @param {object} ctx holds the action's correlation id between attempts
     */
    function submit(btn, ctx, action, body, title, onDone) {
        if (btn.getAttribute('aria-busy') === 'true') return;
        if (!ctx.cid) ctx.cid = uuid();
        setBusy(btn, true);
        post(action, body, ctx.cid).then(function (r) {
            ctx.cid = null; // the server answered: the next attempt is a new request
            setBusy(btn, false);
            onDone(r);
        }, function () {
            setBusy(btn, false); // keep ctx.cid: a retry repeats the same request (idempotent)
            networkError(title);
        });
    }

    // ------------------------------------------------------------------ modals
    var modals = {};
    ['ayModal', 'termModal', 'openModal', 'closeModal', 'archiveModal', 'ayArchiveModal'].forEach(function (id) {
        modals[id] = bootstrap.Modal.getOrCreateInstance($(id));
    });
    var panel = bootstrap.Offcanvas.getOrCreateInstance($('detailsPanel'));
    function setFieldErr(elId, msg, inputIds) {
        var box = $(elId);
        if (box) {
            box.textContent = msg || '';
            box.hidden = !msg;
        }
        (inputIds || []).forEach(function (id) {
            var inp = $(id);
            if (inp) inp.classList.toggle('is-invalid', !!msg);
        });
    }
    function validateAyFields() {
        var labelOk = true, datesOk = true;
        var labelVal = $('ayLabel').value.trim();
        if (!$('ayLabel').disabled) {
            if (!labelVal) {
                labelOk = false;
                setFieldErr('ayLabelErr', '', ['ayLabel']);
            } else {
                var m = /^(\d{4})-(\d{4})$/.exec(labelVal);
                if (!m || parseInt(m[2], 10) !== parseInt(m[1], 10) + 1) {
                    labelOk = false;
                    setFieldErr('ayLabelErr', 'Use consecutive years in YYYY-YYYY format (e.g. 2027-2028).', ['ayLabel']);
                } else {
                    setFieldErr('ayLabelErr', '', ['ayLabel']);
                }
            }
        } else {
            setFieldErr('ayLabelErr', '', ['ayLabel']);
        }
        var s = $('ayStart').value, e = $('ayEnd').value;
        if (s && e && s >= e) {
            datesOk = false;
            setFieldErr('ayDateErr', 'End date must be later than the start date.', ['ayStart', 'ayEnd']);
        } else {
            setFieldErr('ayDateErr', '', ['ayStart', 'ayEnd']);
            if (!s || !e) datesOk = false;
        }
        return labelOk && datesOk && (!ayCtx.editing || !!$('ayReason').value.trim());
    }
    function validateTermFields() {
        var s = $('tStart').value, e = $('tEnd').value, datesOk = true;
        if (!$('tStart').disabled && s && e) {
            if (s >= e) {
                datesOk = false;
                setFieldErr('tDateErr', 'End date must be later than the start date.', ['tStart', 'tEnd']);
            } else {
                var parentAy = year(parseInt($('tAy').value || '0', 10));
                if (parentAy && (s < parentAy.start_date || e > parentAy.end_date)) {
                    datesOk = false;
                    setFieldErr('tDateErr', 'Term dates must stay inside AY ' + parentAy.ay_code + ' (' + fmtDate(parentAy.start_date) + ' – ' + fmtDate(parentAy.end_date) + ').', ['tStart', 'tEnd']);
                } else {
                    setFieldErr('tDateErr', '', ['tStart', 'tEnd']);
                }
            }
        } else {
            setFieldErr('tDateErr', '', ['tStart', 'tEnd']);
            if (!s || !e) datesOk = false;
        }
        return !!($('tAy').value && $('tName').value.trim() && datesOk && (!termCtx.editing || $('tReason').value.trim()));
    }
    // Main buttons disabled until the required fields are valid (FS-UI-R1 "DIALOGS"). Each returns refresh().
    var gates = {
        ay: K.gate($('ayModal'), $('aySave'), validateAyFields),
        term: K.gate($('termModal'), $('termSave'), validateTermFields),
        close: K.gate($('closeModal'), $('closeConfirm'), function () { return !closeCtx.blocked && $('closeAssessed').checked && !!$('closeReason').value.trim(); }),
        archive: K.gate($('archiveModal'), $('archiveConfirm'), function () { return !!$('archiveReason').value.trim(); }),
        ayArchive: K.gate($('ayArchiveModal'), $('ayArchiveConfirm'), function () { return !!$('ayArchiveReason').value.trim(); })
    };

    // ------------------------------------------------------------------ load and render
    // Load error (FS-UI-R1 "STATES"): an error pop-up with Retry; the tab keeps one muted line and a Retry button.
    function reload() { $('ayLoadFailed').hidden = true; $('ayList').innerHTML = ''; $('ayLoading').hidden = false; return load(); }
    function load() {
        state.loading = true;
        return get({ action: 'overview' }).then(function (r) {
            state.loading = false;
            $('ayLoading').hidden = true;
            if (!r.body || !r.body.ok) {
                $('ayLoadFailed').hidden = false;
                if (r.status === 401) serverError(r, 'Academic years could not be loaded');
                else K.loadFailed('Academic years could not be loaded', r.body && r.body.message, reload);
                return;
            }
            $('ayLoadFailed').hidden = true;
            state.years = r.body.data.years;
            state.terms = r.body.data.terms;
            state.currentAyId = r.body.data.current_academic_year_id;
            state.loaded = true;
            render();
            var active = document.querySelector('.fs-tabs .nav-link.active');
            showTab(active ? active.getAttribute('data-tab') : 'terms');
        }, function () {
            state.loading = false;
            $('ayLoading').hidden = true;
            $('ayLoadFailed').hidden = false;
            K.loadFailed('Academic years could not be loaded', null, reload);
        });
    }

    function render() {
        var q = $('fAy').value.trim(), st = $('fStatus').value, sort = $('fSort').value;
        var years = state.years.slice().sort(function (a, b) {
            if (a.start_date === b.start_date) return 0;
            return sort === 'old' ? (a.start_date < b.start_date ? -1 : 1) : (a.start_date < b.start_date ? 1 : -1);
        });
        if (q) years = years.filter(function (y) { return y.ay_code.indexOf(q) !== -1; });
        $('ayEmpty').hidden = state.years.length !== 0;
        $('termsToolbar').hidden = state.years.length === 0;
        if (state.years.length && !years.length) {
            $('ayList').innerHTML = '<p class="fs-meta fs-empty-line">No academic year matches “' + esc(q) + '”. Try another year.</p>';
            return;
        }
        $('ayList').innerHTML = years.map(function (y) {
            var ts = termsOf(y.academic_year_id).sort(function (a, b) { return a.start_date < b.start_date ? -1 : 1; });
            var shown = st ? ts.filter(function (t) { return t.status === st; }) : ts;
            var editable = y.status === 'UPCOMING' || y.status === 'ACTIVE';
            var actions = '', visible = [], more = [];
            // Year header (FS-UI-R1): "Add term" visible; Edit and Archive year in the "⋯" menu. Below 768px "Add term" moves into the menu too.
            if (editable) {
                visible.push({ html: '<button type="button" class="btn btn-sm btn-outline-primary" data-action="create-term" data-ay="' + y.academic_year_id + '"><i class="ti ti-plus" aria-hidden="true"></i>Add term</button>',
                    label: 'Add term', attrs: 'data-action="create-term" data-ay="' + y.academic_year_id + '"' });
                more.push({ label: 'Edit', attrs: 'data-action="edit-ay" data-ay="' + y.academic_year_id + '"' });
            } else if (y.can_archive) {
                // J5.16 (owner 2026-11-14): Archive on a Completed year that is not the current year.
                more.push({ label: 'Archive year', attrs: 'data-action="archive-ay" data-ay="' + y.academic_year_id + '"', danger: true });
            } else if (y.status === 'COMPLETED' && y.is_current) {
                actions = '<span class="fs-meta" title="The current academic year cannot be archived.">Current year</span>';
            }
            actions += K.actionSet('AY ' + y.ay_code, visible, more);
            var head = '<div class="fs-ay-head"><div><h2 class="fs-ay-title">AY ' + esc(y.ay_code) + '</h2>' +
                '<div class="fs-ay-meta"><span><i class="ti ti-calendar" aria-hidden="true"></i> <span class="fs-dates">' + fmtDate(y.start_date) + ' – ' + fmtDate(y.end_date) + '</span></span>' +
                '<span><i class="ti ti-list-numbers" aria-hidden="true"></i> ' + ts.length + (ts.length === 1 ? ' term' : ' terms') + '</span></div></div>' +
                badge(y.status) + '<div class="fs-ay-actions">' + actions + '</div></div>';
            var body;
            if (!ts.length) body = '<div class="fs-ay-empty">No terms yet.</div>';
            else if (!shown.length) body = '<div class="fs-ay-empty">No ' + esc(WORD[st] || st) + ' terms in this year.</div>';
            else body = '<div class="table-responsive"><table class="table fs-term-table"><colgroup><col style="width:32%"><col style="width:32%"><col style="width:14%"><col style="width:22%"></colgroup>' +
                '<thead><tr><th>Term</th><th>Dates</th><th>Status</th><th class="text-end"><span class="visually-hidden">Actions</span></th></tr></thead><tbody>' +
                shown.map(termRow).join('') + '</tbody></table></div>';
            return '<article class="fs-card fs-ay">' + head + body + '</article>';
        }).join('');
    }

    function termActions(t, inPanel) {
        var a = [];
        if (!inPanel) a.push(btn('details', t, 'ti-file-description', t.status === 'CLOSED' || t.status === 'ARCHIVED' ? 'View' : 'Details', 'btn-outline-secondary'));
        if (t.status === 'UPCOMING' || t.status === 'OPEN') a.push(btn('edit-term', t, 'ti-pencil', 'Edit', 'btn-outline-secondary'));
        if (t.status === 'UPCOMING') a.push(btn('open-term', t, 'ti-door-enter', 'Open', 'btn-outline-primary'));
        // Close is danger only inside its confirmation dialog (FS-UI-R1).
        if (t.status === 'OPEN') a.push(btn('close-term', t, 'ti-lock', 'Close', 'btn-outline-primary'));
        // OR-12: an Upcoming term can be archived only if it was never opened.
        if (t.status === 'CLOSED' || (t.status === 'UPCOMING' && !t.opened_at)) a.push(btn('archive-term', t, 'ti-archive', 'Archive', 'btn-outline-secondary'));
        // No Reopen and no Restore, not even disabled (J5.2, OR-03, J5.32).
        return a.join('');
    }
    // Row actions (FS-UI-R1): one contextual action (Upcoming -> Open, Open -> Close, otherwise none) and a "⋯" menu.
    // Close and Archive still open their confirmation dialogs.
    // Below 768px the contextual action moves into the "⋯" menu too (K.actionSet).
    function rowActions(t) {
        var at = function (a) { return 'data-action="' + a + '" data-term="' + t.academic_term_id + '"'; };
        var main = t.status === 'UPCOMING' ? [{ html: btn('open-term', t, 'ti-door-enter', 'Open', 'btn-outline-primary'), label: 'Open', attrs: at('open-term') }]
            : t.status === 'OPEN' ? [{ html: btn('close-term', t, 'ti-lock', 'Close', 'btn-outline-primary'), label: 'Close', attrs: at('close-term') }] : [];
        var more = [{ label: t.status === 'CLOSED' || t.status === 'ARCHIVED' ? 'View details' : 'Details', attrs: 'data-action="details" data-term="' + t.academic_term_id + '"' }];
        if (t.status === 'UPCOMING' || t.status === 'OPEN') more.push({ label: 'Edit', attrs: 'data-action="edit-term" data-term="' + t.academic_term_id + '"' });
        // OR-12: an Upcoming term can be archived only if it was never opened.
        if (t.status === 'CLOSED' || (t.status === 'UPCOMING' && !t.opened_at)) more.push({ label: 'Archive', attrs: 'data-action="archive-term" data-term="' + t.academic_term_id + '"', danger: true });
        return K.actionSet(t.term_name, main, more);
    }
    function termRow(t) {
        var sem = SEM[t.semester_type] || t.semester_type;
        // No Semester column: the term column shows the semester; a custom term name is a second line only when it differs.
        var custom = t.term_name && t.term_name !== sem + ', AY ' + t.ay_code;
        return '<tr><td><div class="fs-term-name">' + esc(sem) + '</div>' + (custom ? '<div class="fs-term-desc">' + esc(t.term_name) + '</div>' : '') + '</td>' +
            '<td class="fs-dates">' + fmtDate(t.start_date) + ' – ' + fmtDate(t.end_date) + '</td><td>' + badge(t.status) + '</td>' +
            '<td><div class="fs-row-actions">' + rowActions(t) + '</div></td></tr>';
    }    function btn(action, t, icon, label, cls) {
        return '<button type="button" class="btn btn-sm ' + cls + '" data-action="' + action + '" data-term="' + t.academic_term_id + '">' + (icon ? '<i class="ti ' + icon + '" aria-hidden="true"></i>' : '') + esc(label) + '</button>';
    }

    ['fAy', 'fStatus', 'fSort'].forEach(function (id) { $(id).addEventListener(id === 'fAy' ? 'input' : 'change', render); });

    // After every successful write: notify other tabs, reload from the server, then confirm with a pop-up.
    function afterWrite(modalId, title, message) {
        if (modalId) modals[modalId].hide();
        window.dispatchEvent(new CustomEvent('sms:fee-setup-mutated', { detail: { source: 'terms' } }));
        return load().then(function () { return notify('success', title, message); });
    }
    // A stale or concurrent change: tell the user, then show fresh data.
    function failWrite(r, title) {
        var code = r.body && r.body.error;
        var p = serverError(r, title);
        if (code === 'STALE_ROW_VERSION' || code === 'ACADEMIC_TERM_CONCURRENCY_CONFLICT' || r.status === 404) load();
        return p;
    }

    // ------------------------------------------------------------------ Academic Year form
    var ayCtx = { cid: null, editing: null };
    function openAyForm(ayId) {
        var y = ayId ? year(ayId) : null;
        ayCtx.editing = y; ayCtx.cid = null;
        $('ayModalTitle').textContent = y ? 'Edit Academic Year' : 'Add academic year';
        $('ayLabel').value = y ? y.ay_code : '';
        $('ayStart').value = y ? y.start_date : '';
        $('ayEnd').value = y ? y.end_date : '';
        $('ayDesc').value = y && y.description ? y.description : '';
        $('ayReason').value = '';
        $('ayReasonWrap').hidden = !y;
        // OR-04 and I4: the label is editable only while Upcoming and before any billing.
        var lockText = '';
        if (y && y.status !== 'UPCOMING') lockText = 'Locked. A term in this year has been opened.';
        else if (y && y.has_financial_activity) lockText = 'Locked. Billing exists for this year.';
        $('ayLabel').disabled = !!lockText;
        $('ayLabelLock').hidden = !lockText;
        $('ayLabelLock').querySelector('span').textContent = lockText;
        $('ayDatesHint').hidden = !(y && y.status === 'ACTIVE');
        setBusy($('aySave'), false);
        gates.ay();
        modals.ayModal.show();
    }
    $('aySave').addEventListener('click', function () {
        var y = ayCtx.editing, missing = [];
        if (!$('ayLabel').value.trim()) missing.push('Academic Year');
        if (!$('ayStart').value) missing.push('Start date');
        if (!$('ayEnd').value) missing.push('End date');
        if (y && !$('ayReason').value.trim()) missing.push('Reason for change');
        if (missing.length) return notify('warning', 'Some details are missing', 'Fill in ' + joinList(missing) + ', then save again.');
        var data = { start_date: $('ayStart').value, end_date: $('ayEnd').value, description: $('ayDesc').value.trim() || null };
        if (!$('ayLabel').disabled) data.ay_code = $('ayLabel').value.trim();
        var title = y ? 'The academic year was not saved' : 'The academic year was not added';
        if (y) {
            data.row_version = y.row_version; data.reason = $('ayReason').value.trim();
            submit(this, ayCtx, 'update_year', { academic_year_id: y.academic_year_id, data: data }, title, function (r) {
                if (r.body && r.body.ok) afterWrite('ayModal', 'Academic year updated', 'Your changes were saved and recorded.');
                else failWrite(r, title);
            });
        } else {
            submit(this, ayCtx, 'create_year', { data: data }, title, function (r) {
                if (r.body && r.body.ok) afterWrite('ayModal', 'Academic year added', 'AY ' + r.body.data.ay_code + ' was added. You can now add its terms.');
                else failWrite(r, title);
            });
        }
    });

    // ------------------------------------------------------------------ Term form
    var termCtx = { cid: null, editing: null };
    function setLock(key, locked, text) {
        var el = document.querySelector('[data-lock="' + key + '"]');
        el.hidden = !locked;
        el.querySelector('span').textContent = locked ? text : '';
    }
    function openTermForm(termId, ayId) {
        var t = termId ? term(termId) : null;
        termCtx.editing = t; termCtx.cid = null;
        // OR-04: only Upcoming or Active years accept terms; an edit keeps the term's own year listed.
        var options = state.years.filter(function (y) {
            return y.status === 'UPCOMING' || y.status === 'ACTIVE' || (t && y.academic_year_id === t.academic_year_id);
        });
        if (!t && !options.length) {
            return notify('info', 'Add an academic year first', 'No Upcoming or Active academic year can take a new term. Add an academic year, then add its terms.');
        }
        $('termModalTitle').textContent = t ? 'Edit Term' : 'Add term';
        $('tAy').innerHTML = options.map(function (y) { return '<option value="' + y.academic_year_id + '">AY ' + esc(y.ay_code) + '</option>'; }).join('');
        if (t) $('tAy').value = String(t.academic_year_id);
        else if (ayId) $('tAy').value = String(ayId);
        $('tSem').value = t ? t.semester_type : '1st';
        $('tName').value = t ? t.term_name : '';
        $('tStart').value = t ? t.start_date : '';
        $('tEnd').value = t ? t.end_date : '';
        $('tDesc').value = t && t.description ? t.description : '';
        $('tReason').value = '';
        $('tReasonWrap').hidden = !t;
        // D.2, OR-05, OR-14, J5.39: AY and semester are fixed once Open; dates lock once billing exists.
        var open = !!(t && t.status === 'OPEN'), billed = !!(t && t.has_financial_activity);
        $('tAy').disabled = open || billed; setLock('ay', open || billed, open ? 'Fixed once the term is opened.' : 'Locked. Billing exists for this term.');
        $('tSem').disabled = open || billed; setLock('sem', open || billed, open ? 'Fixed once the term is opened.' : 'Locked. Billing exists for this term.');
        $('tStart').disabled = $('tEnd').disabled = billed;
        setLock('start', billed, 'Locked. Billing exists for this term.');
        setLock('end', billed, 'Locked. Billing exists for this term.');
        $('tHelp').textContent = t && t.status === 'UPCOMING' && !billed
            ? 'While a term is Upcoming, every field can be corrected. Dates are calendar days in Manila time; start and end days are included.'
            : 'Dates are calendar days in Manila time. Start and end days are included.';
        setBusy($('termSave'), false);
        gates.term();
        modals.termModal.show();
    }
    $('termSave').addEventListener('click', function () {
        var t = termCtx.editing, missing = [];
        if (!$('tAy').value) missing.push('Academic Year');
        if (!$('tName').value.trim()) missing.push('Term name');
        if (!$('tStart').value) missing.push('Start date');
        if (!$('tEnd').value) missing.push('End date');
        if (t && !$('tReason').value.trim()) missing.push('Reason for change');
        if (missing.length) return notify('warning', 'Some details are missing', 'Fill in ' + joinList(missing) + ', then save again.');
        var data = {
            term_name: $('tName').value.trim(),
            description: $('tDesc').value.trim() || null
        };
        // Locked fields are not sent, so the request asks only for changes the rules allow.
        if (!$('tAy').disabled) data.academic_year_id = parseInt($('tAy').value, 10);
        if (!$('tSem').disabled) data.semester_type = $('tSem').value;
        if (!$('tStart').disabled) { data.start_date = $('tStart').value; data.end_date = $('tEnd').value; }
        var title = t ? 'The term was not saved' : 'The term was not added';
        if (t) {
            data.row_version = t.row_version; data.reason = $('tReason').value.trim();
            submit(this, termCtx, 'update_term', { academic_term_id: t.academic_term_id, data: data }, title, function (r) {
                if (r.body && r.body.ok) afterWrite('termModal', 'Term updated', 'Your changes were saved and recorded.');
                else termFail(r, title);
            });
        } else {
            submit(this, termCtx, 'create_term', { data: data }, title, function (r) {
                if (r.body && r.body.ok) afterWrite('termModal', 'Term added', r.body.data.term_name + ' is Upcoming. Open it when it is ready.');
                else termFail(r, title);
            });
        }
    });
    // Name the conflicting terms when dates overlap (J5.38).
    function termFail(r, title) {
        var b = r.body || {}, terms = (b.details && (b.details.conflicting_terms || b.details.terms)) || [];
        if (terms.length) {
            var names = terms.map(function (x) { return x.term_name + ' (' + fmtDate(x.start_date) + ' – ' + fmtDate(x.end_date) + ', ' + (WORD[x.status] || x.status) + ')'; });
            return notify('error', title, b.message + ' Conflicts with: ' + names.join('; ') + '.');
        }
        return failWrite(r, title);
    }

    // ------------------------------------------------------------------ Open (J5.41-J5.44)
    var CHECK_TITLES = {
        REQUIRED_FIELDS_COMPLETE: 'Required details are complete',
        ACADEMIC_YEAR_ACCEPTS_TERMS: 'The academic year accepts terms',
        DATES_VALID_INSIDE_ACADEMIC_YEAR: 'Dates are inside the academic year',
        NO_DATE_OVERLAP: 'Dates do not overlap another term',
        NO_OTHER_OPEN_TERM: 'No other term is open'
    };
    var FIELD_NAMES = { academic_year_id: 'Academic Year', semester_type: 'Semester', term_name: 'Term name', start_date: 'Start date', end_date: 'End date' };
    function checkText(c, t) {
        var d = c.details || {}, ay = 'AY ' + t.ay_code;
        switch (c.check) {
            case 'REQUIRED_FIELDS_COMPLETE':
                return c.passed ? ['Academic Year, semester, term name, start date, and end date are filled in.']
                    : (d.missing || []).map(function (f) { return 'Missing: ' + (FIELD_NAMES[f] || f); });
            case 'ACADEMIC_YEAR_ACCEPTS_TERMS':
                return [ay + ' is ' + (WORD[d.academic_year_status] || d.academic_year_status) + '.' + (c.passed ? '' : ' It cannot take an open term.')];
            case 'DATES_VALID_INSIDE_ACADEMIC_YEAR':
                return c.passed ? [fmtDate(t.start_date) + ' – ' + fmtDate(t.end_date) + ' is inside ' + ay + '.']
                    : ['Start date or end date is outside ' + ay + ' (' + fmtDate(d.academic_year_start) + ' – ' + fmtDate(d.academic_year_end) + ').'];
            case 'NO_DATE_OVERLAP':
                return c.passed ? ['No other term uses these dates.'] : (d.conflicting_terms || []).map(function (o) {
                    return o.term_name + ': ' + fmtDate(o.start_date) + ' – ' + fmtDate(o.end_date) + ' (' + (WORD[o.status] || o.status) + ')';
                });
            case 'NO_OTHER_OPEN_TERM':
                return c.passed ? ['No term is open right now.'] : (d.open_terms || []).map(function (o) {
                    return o.term_name + ' is Open. Close it before opening another term.';
                });
        }
        return [];
    }
    /** Checks block: "All N checks passed" + Show when all pass; only the failing checks, expanded, otherwise (J5.44). */
    function checkItems(listId, checks, t) {
        return K.checksBlock(listId, checks.map(function (c) {
            var lines = checkText(c, t);
            return { passed: c.passed, title: CHECK_TITLES[c.check] || c.check, detail: c.passed ? esc(lines.join(' ')) : list(lines) };
        }));
    }
    var openCtx = { cid: null, term: null };
    function renderOpen(t, checks, ready) {
        $('openKicker').textContent = K.termContext(t.semester_type, t.ay_code);
        $('openModalTitle').textContent = ready ? 'Open this term?' : 'This term cannot be opened yet';
        // Summary list (no borders). Nothing is changed while a check fails; the term stays Upcoming.
        $('openSummary').innerHTML = summary([['Term name', esc(t.term_name)], ['Dates', fmtDate(t.start_date) + ' – ' + fmtDate(t.end_date)],
            ['Status', badge(t.status) + ' → ' + badge('OPEN')]]);
        $('openChecks').innerHTML = checkItems('openChecks', checks, t);
        $('openNote').textContent = ready ? 'Opening lets Accounting activate fees and start billing for this term. Only one term can be open at a time.'
            : 'Nothing was changed. The term is still Upcoming. Fix the failed checks, then try again.';
        $('openConfirm').hidden = !ready;
        $('openCancel').innerHTML = '<i class="ti ti-x" aria-hidden="true"></i>' + (ready ? 'Cancel' : 'OK');
        setBusy($('openConfirm'), false);
    }
    function startOpen(termId) {
        get({ action: 'opening_readiness', academic_term_id: termId }).then(function (r) {
            if (!r.body || !r.body.ok) return failWrite(r, 'The opening summary could not be loaded');
            var d = r.body.data;
            openCtx.term = d.term; openCtx.cid = null;
            renderOpen(d.term, d.checks, d.ready);
            modals.openModal.show();
        }, function () { networkError('The opening summary could not be loaded'); });
    }
    $('openConfirm').addEventListener('click', function () {
        var t = openCtx.term, title = 'The term was not opened';
        submit(this, openCtx, 'open_term', { academic_term_id: t.academic_term_id, data: { row_version: t.row_version, confirm: true } }, title, function (r) {
            if (r.body && r.body.ok) return afterWrite('openModal', 'Term opened', r.body.data.term_name + ' is now Open. Accounting can now activate fees and start billing for this term.');
            if (r.body && r.body.error === 'TERM_OPEN_BLOCKED' && r.body.details) {
                renderOpen(t, r.body.details.checks || [], false); // J5.44: name the failed checks
                return notify('error', 'This term cannot be opened yet', r.body.message);
            }
            if (r.body && r.body.error === 'ANOTHER_TERM_IS_OPEN') load();
            failWrite(r, title);
        });
    });

    // ------------------------------------------------------------------ Close (J5.24-J5.26, OR-07)
    var BLOCKERS = [
        ['PENDING_PAYMENT_VERIFICATION', 'Payments waiting for verification'],
        ['UNRESOLVED_PAYMENT_CONCERNS', 'Payment concerns not yet resolved'],
        ['UNPLACED_PAYMENT_CONCERNS', 'Payment concerns not linked to a payment'],
        ['UNFINISHED_RECONCILIATION', 'Bank reconciliation not finished']
    ];
    var ISSUE = {
        AWAITING_DECISION: 'waiting for a decision', REJECTED_WITHOUT_REASON: 'rejected, no review reason recorded',
        NO_PAYMENT: 'no payment linked', PAYMENT_NOT_FOUND: 'linked payment not found', PAYMENT_WITHOUT_BILLING: 'payment has no billing',
        UNMATCHED: 'unmatched', STATEMENT_PENDING: 'statement still pending',
        STATEMENT_IN_PROGRESS: 'statement still in progress', STATEMENT_REOPENED: 'statement reopened'
    };
    function blockerLine(code, i) {
        if (code === 'PENDING_PAYMENT_VERIFICATION') return 'Payment #' + i.payment_id + ' (' + i.payment_status + ')';
        if (code === 'UNFINISHED_RECONCILIATION') return 'Bank line #' + i.bank_row_id + ', ' + fmtDate(i.transaction_date) + ' (' + (ISSUE[i.issue] || i.issue) + ')';
        var bits = [i.verification_status, ISSUE[i.issue] || i.issue];
        if (i.link_problem) bits.push(ISSUE[i.link_problem] || i.link_problem);
        return 'Concern #' + i.concern_id + ' (' + bits.join(', ') + ')';
    }
    var closeCtx = { cid: null, term: null, blocked: true };
    function renderClose(t, blockers) {
        var blocked = blockers.length > 0;
        closeCtx.blocked = blocked;
        $('closeModalTitle').textContent = blocked ? 'This term cannot be closed yet' : 'Close this term?';
        $('closeKicker').textContent = K.termContext(t.semester_type, t.ay_code);
        $('closeSummary').innerHTML = summary([['Term name', esc(t.term_name)], ['Dates', fmtDate(t.start_date) + ' – ' + fmtDate(t.end_date)],
            ['Status', badge(t.status) + ' → ' + badge('CLOSED')]]);
        // Checks block: one row when every check passes; otherwise only the unfinished items, each with its details.
        $('closeBlockers').innerHTML = K.checksBlock('closeBlockers', BLOCKERS.map(function (def) {
            var b = blockers.filter(function (x) { return x.code === def[0]; })[0];
            if (!b) return { passed: true, title: def[1], detail: 'None.' };
            var lines = (b.items || []).map(function (i) { return blockerLine(def[0], i); });
            if (b.items_truncated) lines.push('… and ' + (b.count - b.items.length) + ' more');
            return { passed: false, title: def[1] + ' (' + b.count + ')', detail: esc(b.message) + list(lines) };
        }));
        $('closeInputs').hidden = blocked;
        $('closeBlockedNote').hidden = !blocked;
        setBusy($('closeConfirm'), false);
        gates.close();
    }
    function startClose(termId) {
        get({ action: 'closing_readiness', academic_term_id: termId }).then(function (r) {
            if (!r.body || !r.body.ok) return failWrite(r, 'The closing checks could not be loaded');
            closeCtx.term = r.body.data.term; closeCtx.cid = null;
            $('closeAssessed').checked = false; $('closeReason').value = '';
            renderClose(r.body.data.term, r.body.data.blockers);
            modals.closeModal.show();
        }, function () { networkError('The closing checks could not be loaded'); });
    }
    $('closeConfirm').addEventListener('click', function () {
        var t = closeCtx.term, missing = [], title = 'The term was not closed';
        if (!$('closeAssessed').checked) missing.push('the confirmation that every enrolled student has been assessed');
        if (!$('closeReason').value.trim()) missing.push('a reason for closing');
        if (missing.length) return notify('warning', title, 'Complete ' + joinList(missing) + ' first.');
        submit(this, closeCtx, 'close_term', { academic_term_id: t.academic_term_id,
            data: { row_version: t.row_version, reason: $('closeReason').value.trim(), confirm_all_enrolled_assessed: true } }, title, function (r) {
            if (r.body && r.body.ok) return afterWrite('closeModal', 'Term closed', r.body.data.term_name + ' is now Closed. Its fees and billing are locked. Payments on unpaid balances continue.');
            if (r.body && r.body.error === 'TERM_CLOSE_BLOCKED' && r.body.details) {
                renderClose(t, r.body.details.blockers || []);
                return notify('error', 'This term cannot be closed yet', r.body.message);
            }
            failWrite(r, title);
        });
    });

    // ------------------------------------------------------------------ Archive term (J5.28, OR-12)
    var archiveCtx = { cid: null, term: null };
    function startArchive(termId) {
        var t = term(termId), neverOpened = t.status === 'UPCOMING' && !t.opened_at, sem = SEM[t.semester_type] || t.semester_type;
        archiveCtx.term = t; archiveCtx.cid = null;
        $('archiveModalTitle').textContent = neverOpened ? 'Archive this unused term?' : 'Archive this term?';
        $('archiveKicker').textContent = K.termContext(t.semester_type, t.ay_code);
        $('archiveSummary').innerHTML = summary([['Term name', esc(t.term_name)], ['Dates', fmtDate(t.start_date) + ' – ' + fmtDate(t.end_date)],
            ['Status', badge(t.status) + ' → ' + badge('ARCHIVED')]]);
        $('archiveRetireNote').hidden = !neverOpened;
        $('archiveRetireTitle').textContent = sem + ' in AY ' + t.ay_code + ' will be retired forever.';
        $('archiveRetireText').textContent = 'This term was never opened. After archiving, no new ' + sem + ' term can ever be created for AY ' + t.ay_code + '.';
        $('archiveReason').value = '';
        setBusy($('archiveConfirm'), false);
        gates.archive();
        modals.archiveModal.show();
    }
    $('archiveConfirm').addEventListener('click', function () {
        var t = archiveCtx.term, title = 'The term was not archived';
        if (!$('archiveReason').value.trim()) return notify('warning', title, 'Enter a reason for archiving, then try again.');
        submit(this, archiveCtx, 'archive_term', { academic_term_id: t.academic_term_id,
            data: { row_version: t.row_version, reason: $('archiveReason').value.trim(), confirm: true } }, title, function (r) {
            if (r.body && r.body.ok) return afterWrite('archiveModal', 'Term archived', r.body.data.term_name + ' is now Archived. It stays visible as history.');
            failWrite(r, title);
        });
    });

    // ------------------------------------------------------------------ Archive academic year (J5.16)
    var ayArchiveCtx = { cid: null, year: null };
    function startAyArchive(ayId) {
        var y = year(ayId), ts = termsOf(ayId);
        ayArchiveCtx.year = y; ayArchiveCtx.cid = null;
        $('ayArchiveKicker').textContent = 'AY ' + String(y.ay_code).replace('-', '–');
        $('ayArchiveSummary').innerHTML = summary([['Dates', fmtDate(y.start_date) + ' – ' + fmtDate(y.end_date)],
            ['Terms', esc(ts.length) + (ts.length === 1 ? ' term' : ' terms')], ['Status', badge(y.status) + ' → ' + badge('ARCHIVED')]]);
        var finished = ts.filter(function (t) { return t.status === 'CLOSED' || t.status === 'ARCHIVED'; }).length;
        var checks = [
            [ts.length > 0, 'The year has at least one term', ts.length ? ts.length + (ts.length === 1 ? ' term.' : ' terms.') : 'No terms.'],
            [ts.length > 0 && finished === ts.length, 'Every term is Closed or Archived', finished + ' of ' + ts.length + ' finished.'],
            [!y.is_current, 'It is not the current academic year', y.is_current ? 'This is the current year.' : 'Another year is current.']
        ];
        $('ayArchiveChecks').innerHTML = K.checksBlock('ayArchiveChecks', checks.map(function (c) { return { passed: c[0], title: c[1], detail: esc(c[2]) }; }));
        $('ayArchiveReason').value = '';
        setBusy($('ayArchiveConfirm'), false);
        gates.ayArchive();
        modals.ayArchiveModal.show();
    }
    $('ayArchiveConfirm').addEventListener('click', function () {
        var y = ayArchiveCtx.year, title = 'The academic year was not archived';
        if (!$('ayArchiveReason').value.trim()) return notify('warning', title, 'Enter a reason for archiving, then try again.');
        submit(this, ayArchiveCtx, 'archive_year', { academic_year_id: y.academic_year_id,
            data: { row_version: y.row_version, reason: $('ayArchiveReason').value.trim(), confirm: true } }, title, function (r) {
            if (r.body && r.body.ok) return afterWrite('ayArchiveModal', 'Academic year archived', 'AY ' + r.body.data.ay_code + ' is now Archived. It stays visible as history.');
            failWrite(r, title);
        });
    });

    // ------------------------------------------------------------------ Details and history (J5.33, J5.32)
    var ACTIONS = {
        'null>UPCOMING': 'Created (Upcoming)', 'UPCOMING>OPEN': 'Opened (Upcoming → Open)', 'OPEN>CLOSED': 'Closed (Open → Closed)',
        'CLOSED>ARCHIVED': 'Archived (Closed → Archived)', 'UPCOMING>ARCHIVED': 'Archived without opening (Upcoming → Archived)'
    };
    function openDetails(termId) {
        get({ action: 'term', academic_term_id: termId }).then(function (r) {
            if (!r.body || !r.body.ok) return failWrite(r, 'The term details could not be loaded');
            var t = r.body.data.term, ro = t.status === 'CLOSED' || t.status === 'ARCHIVED';
            $('detailsTitle').textContent = t.term_name;
            $('detailsContext').textContent = K.termContext(t.semester_type, t.ay_code);
            $('detailsBadges').innerHTML = badge(t.status) + (ro ? '<span class="payment-status is-muted"><i class="ti ti-eye" aria-hidden="true"></i>View-only</span>' : '');
            $('detailsSummary').innerHTML = summary([['Academic Year', 'AY ' + esc(t.ay_code)], ['Semester', esc(SEM[t.semester_type] || t.semester_type)], ['Term name', esc(t.term_name)],
                ['Start date', fmtDate(t.start_date)], ['End date', fmtDate(t.end_date)], ['Description', t.description ? esc(t.description) : '<span class="text-muted">None</span>'],
                ['Billing', t.has_financial_activity ? 'Billing exists for this term' : '<span class="text-muted">No billing yet</span>']]);
            // Status history as a list (no table, no horizontal scroll): action, when and who, then the reason.
            $('detailsHistory').innerHTML = r.body.data.history.slice().reverse().map(function (h) {
                var action = ACTIONS[String(h.from_status) + '>' + h.to_status] || ((WORD[h.from_status] || h.from_status) + ' → ' + (WORD[h.to_status] || h.to_status));
                return '<li class="fs-history-item"><div class="fs-history-version">' + esc(action) + '</div><div class="fs-meta">' + esc(fmtStamp(h.created_at)) + ' by ' + esc(h.actor_name) + '</div>' +
                    (h.reason ? '<div class="fs-history-reason">' + esc(h.reason) + '</div>' : '') + '</li>';
            }).join('');
            // Sync the fresh term details (including latest row_version) into state.terms so actions launched from the drawer are never stale.
            var idx = state.terms.findIndex(function (x) { return x.academic_term_id === t.academic_term_id; });
            if (idx !== -1) state.terms[idx] = Object.assign({}, state.terms[idx], t);
            $('detailsActions').innerHTML = termActions(t, true) + '<button type="button" class="btn btn-sm btn-primary" data-bs-dismiss="offcanvas"><i class="ti ti-check" aria-hidden="true"></i>Done</button>';
            panel.show();
        }, function () { networkError('The term details could not be loaded'); });
    }

    // ------------------------------------------------------------------ events
    document.addEventListener('click', function (e) {
        var el = e.target.closest('[data-action]');
        if (!el || !page.contains(el) && !el.closest('#detailsPanel')) return;
        var act = el.getAttribute('data-action');
        var tid = parseInt(el.getAttribute('data-term') || '0', 10), ay = parseInt(el.getAttribute('data-ay') || '0', 10);
        if (el.closest('#detailsPanel') && act !== 'details') panel.hide();
        if (act === 'create-ay') openAyForm(null);
        else if (act === 'edit-ay') openAyForm(ay);
        else if (act === 'archive-ay') startAyArchive(ay);
        else if (act === 'create-term') openTermForm(null, ay || null);
        else if (act === 'edit-term') openTermForm(tid);
        else if (act === 'open-term') startOpen(tid);
        else if (act === 'close-term') startClose(tid);
        else if (act === 'archive-term') startArchive(tid);
        else if (act === 'details') openDetails(tid);
        else if (act === 'reload') reload();
    });

    readyToLoad = true;
    if (initialTab === 'terms') load();
});
