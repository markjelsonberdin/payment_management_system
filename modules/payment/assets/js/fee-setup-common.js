/*
 * Shared helpers for the new Fee Setup tabs (FS-T7 onward): escaping, request ids, pop-ups, busy
 * buttons, and a small JSON API client with CSRF and correlation ids.
 *
 * The server is authoritative for every rule and amount. These helpers only send what the user chose
 * and show the server's answer. Messages are pop-ups only (CLAUDE.md section 14): no banners.
 */
(function () {
    'use strict';

    // FS-UI-R1: page-scoped styles for the shared pop-ups (fee-setup-tabs.css, "Result pop-ups").
    document.documentElement.classList.add('fs-ui');

    // FS-UI-R1: mark a sticky tab toolbar while it is stuck under the navbar; the CSS then shows its 1px line.
    // .sms-content is the scroll container (layout.css); the window is the fallback.
    function watchStickyToolbars() {
        var bars = document.querySelectorAll('.fs-toolbar-sticky');
        if (!bars.length) return;
        var scroller = document.querySelector('.sms-content'), frame = 0;
        function update() {
            frame = 0;
            var edge = scroller ? scroller.getBoundingClientRect().top : 0;
            var scrolled = scroller ? scroller.scrollTop > 0 : window.scrollY > 0;
            bars.forEach(function (bar) {
                if (bar.offsetParent === null) return;
                var offset = parseFloat(window.getComputedStyle(bar).top) || 0;
                bar.classList.toggle('is-stuck', scrolled && bar.getBoundingClientRect().top - edge <= offset + 0.5);
            });
        }
        function schedule() { if (!frame) frame = window.requestAnimationFrame(update); }
        (scroller || window).addEventListener('scroll', schedule, { passive: true });
        window.addEventListener('resize', schedule);
        document.addEventListener('click', schedule);
        update();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', watchStickyToolbars);
    else watchStickyToolbars();

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function uuid() {
        if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
        var b = new Uint8Array(16);
        crypto.getRandomValues(b);
        b[6] = (b[6] & 0x0f) | 0x40; b[8] = (b[8] & 0x3f) | 0x80;
        var h = Array.prototype.map.call(b, function (x) { return (x + 256).toString(16).slice(1); }).join('');
        return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
    }

    function notify(type, title, message) {
        return window.smsPopup.notify({ type: type, title: title, message: message });
    }

    /** Busy state: disabled, spinner, aria-busy. A busy button ignores further clicks. */
    function busy(btn, on) {
        if (on) {
            btn.dataset.idle = btn.innerHTML;
            btn.disabled = true;
            btn.setAttribute('aria-busy', 'true');
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>' + esc(btn.dataset.busy || 'Saving…');
        } else {
            btn.disabled = false;
            btn.setAttribute('aria-busy', 'false');
            if (btn.dataset.idle) btn.innerHTML = btn.dataset.idle;
        }
    }

    /**
     * JSON API client. GET responses carry a fresh CSRF token. Each write takes the correlation id of
     * one user action; the id is reused only when a request got no answer, so a retry is the same request.
     */
    function api(url) {
        var csrf = '';
        function read(res) {
            return res.json().catch(function () { return { ok: false, error: 'BAD_RESPONSE', message: 'The server sent an unexpected answer. Try again.' }; })
                .then(function (body) { return { status: res.status, body: body }; });
        }
        return {
            get: function (params) {
                return fetch(url + '?' + new URLSearchParams(params).toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                    .then(read).then(function (r) { if (r.body && r.body.csrf_token) csrf = r.body.csrf_token; return r; });
            },
            post: function (action, body, cid) {
                return fetch(url, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf, 'X-Correlation-Id': cid },
                    body: JSON.stringify(Object.assign({ action: action }, body))
                }).then(read);
            }
        };
    }

    /**
     * One write per user action. A second click while busy does nothing. On a network failure the
     * correlation id is kept, so trying again cannot apply the change twice.
     */
    function submit(btn, ctx, client, action, body, failTitle, onAnswer) {
        if (btn && btn.getAttribute('aria-busy') === 'true') return;
        if (!ctx.cid) ctx.cid = uuid();
        if (btn) busy(btn, true);
        client.post(action, body, ctx.cid).then(function (r) {
            ctx.cid = null;
            if (btn) busy(btn, false);
            onAnswer(r);
        }, function () {
            if (btn) busy(btn, false);
            notify('error', failTitle, 'The server could not be reached. Nothing was confirmed. Check your connection, then try again.');
        });
    }

    function serverError(r, title) {
        var b = r.body || {};
        if (r.status === 401) return notify('error', 'Please sign in again', b.message || 'Your session has ended.');
        return notify('error', title, b.message || 'The request could not be completed.');
    }

    /** Words for an applicability choice, e.g. "BSIT only · 1st and 2nd year". */
    var ORD = { '1': '1st', '2': '2nd', '3': '3rd', '4': '4th' };
    function joinWords(items) { return items.length < 2 ? items.join('') : items.slice(0, -1).join(', ') + ' and ' + items[items.length - 1]; }
    function appliesWords(allPrograms, programs, allYears, years) {
        var p = allPrograms === null || allPrograms === undefined ? 'Programs not chosen' : allPrograms ? 'All programs'
            : (programs.length === 1 ? programs[0] + ' only' : joinWords(programs));
        var y = allYears === null || allYears === undefined ? 'year levels not chosen' : allYears ? 'All year levels'
            : joinWords(years.map(function (v) { return ORD[v] || v; })) + ' year';
        return p + ' · ' + y;
    }

    /** Amounts arrive from the server as strings such as "1000.00"; this only formats them. */
    function peso(amount) {
        var s = String(amount == null ? '0.00' : amount), m = /^(-?)(\d+)(?:\.(\d{1,2}))?$/.exec(s);
        if (!m) return '₱' + esc(s);
        return m[1] + '₱' + m[2].replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + (m[3] || '').padEnd(2, '0');
    }

    /** Dialog context line for a term, e.g. "1st Semester · AY 2026–2027" (FS-UI-R1 dialog anatomy). */
    var SEMESTER = { '1st': '1st Semester', '2nd': '2nd Semester', 'Summer': 'Summer' };
    function termContext(semesterType, ayCode) {
        return (SEMESTER[semesterType] || semesterType || '') + ' · AY ' + String(ayCode || '').replace('-', '–');
    }

    /**
     * Card and row "⋯" menu (FS-UI-R1): an icon-only ghost button with aria-label and tooltip, and a Bootstrap
     * dropdown (Enter or Space opens it, arrow keys move, Esc closes it and returns focus to the button).
     * Destructive items go last, in the danger colour. items: [{ label, attrs, danger }]; attrs holds ids only.
     */
    function moreMenu(subject, items) {
        if (!items.length) return '';
        var normal = items.filter(function (i) { return !i.danger; }), danger = items.filter(function (i) { return i.danger; });
        function li(i) { return '<li><button type="button" class="dropdown-item' + (i.danger ? ' is-danger' : '') + '" ' + i.attrs + '>' + esc(i.label) + '</button></li>'; }
        return '<div class="dropdown fs-more-wrap"><button type="button" class="fs-more" data-bs-toggle="dropdown" data-bs-popper-config=\'{"strategy":"fixed"}\'' +
            ' aria-expanded="false" aria-label="More actions for ' + esc(subject) + '" title="More actions"><i class="ti ti-dots" aria-hidden="true"></i></button>' +
            '<ul class="dropdown-menu dropdown-menu-end fs-menu">' + normal.map(li).join('') + (normal.length && danger.length ? '<li><hr class="dropdown-divider"></li>' : '') +
            danger.map(li).join('') + '</ul></div>';
    }

    /** "2026-11-15 15:21:25" (Manila) -> "Nov 15, 2026, 3:21 PM". Formats the string; never through Date(). */
    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    function dateTime(s) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(String(s || ''));
        if (!m) return s ? String(s) : '';
        var h = +m[4];
        return MONTHS[+m[2] - 1] + ' ' + (+m[3]) + ', ' + m[1] + ', ' + (h % 12 || 12) + ':' + m[5] + ' ' + (h < 12 ? 'AM' : 'PM');
    }

    window.FeeSetupKit = { esc: esc, uuid: uuid, notify: notify, busy: busy, api: api, submit: submit, serverError: serverError,
        appliesWords: appliesWords, joinWords: joinWords, peso: peso, termContext: termContext, moreMenu: moreMenu, dateTime: dateTime };
})();
