/*
 * Copy Schedule dialog (FS-T9, frame 6), following the approved mockup. Two steps: choose the terms, then
 * check the server's preview (what is copied, which groups are skipped, which archived breakdowns are left
 * out) and copy as Drafts. The server applies every rule (FS-02 Copy Schedule rules 1-7).
 * Exposes window.FeeSetupCopy.open(state, reload) for the Fee Schedule tab.
 */
(function () {
    'use strict';
    var SEM = { '1st': '1st Semester', '2nd': '2nd Semester', 'Summer': 'Summer' };
    var WORD = { UPCOMING: 'Upcoming', OPEN: 'Open', CLOSED: 'Closed', ARCHIVED: 'Archived' };

    window.FeeSetupCopy = {
        open: function (state, reload) {
            var K = window.FeeSetupKit, esc = K.esc;
            var page = document.getElementById('feeSetupPage');
            var client = K.api(page.getAttribute('data-schedule-api'));
            function $(id) { return document.getElementById(id); }
            var modalEl = $('copyModal'), modal = bootstrap.Modal.getOrCreateInstance(modalEl);
            var ctx = { cid: null };
            function label(t) { return SEM[t.semester_type] + ', AY ' + t.ay_code + ' · ' + WORD[t.status]; }
            var targets = state.terms.filter(function (t) { return t.status === 'UPCOMING' || t.status === 'OPEN'; });
            var sources = state.terms.filter(function (t) { return t.status === 'CLOSED' || t.status === 'ARCHIVED'; });
            if (!targets.length) return K.notify('info', 'No term to copy into', 'Copy Schedule needs an upcoming or open term. Add one in the Academic Terms tab.');
            if (!sources.length) return K.notify('info', 'No term to copy from', 'Copy Schedule needs a closed or archived term with a schedule.');
            var current = state.terms.filter(function (t) { return t.academic_term_id === state.termId; })[0];
            var target = current && (current.status === 'UPCOMING' || current.status === 'OPEN') ? current : targets[0];

            $('cTarget').innerHTML = targets.map(function (t) { return '<option value="' + t.academic_term_id + '"' + (t === target ? ' selected' : '') + '>' + esc(label(t)) + '</option>'; }).join('');
            function fillSources() {
                var tgt = targets.filter(function (t) { return String(t.academic_term_id) === $('cTarget').value; })[0];
                var y = parseInt(tgt.ay_code.slice(0, 4), 10), prev = (y - 1) + '-' + y;
                // FS-02 Copy rule 1: suggest the same semester of the previous academic year.
                var def = sources.filter(function (s) { return s.ay_code === prev && s.semester_type === tgt.semester_type; })[0] || sources[0];
                $('cSource').innerHTML = sources.map(function (s) {
                    return '<option value="' + s.academic_term_id + '"' + (s === def ? ' selected' : '') + '>' + esc(label(s)) + (s === def ? ' (suggested)' : '') + '</option>';
                }).join('');
            }
            fillSources();
            $('cTarget').onchange = fillSources;
            $('cReason').value = '';
            step(1);

            function step(n) {
                $('copyStep1').hidden = n !== 1; $('copyStep2').hidden = n !== 2;
                $('copyStep1Label').classList.toggle('is-current', n === 1); $('copyStep2Label').classList.toggle('is-current', n === 2);
                $('cNext').hidden = n !== 1; $('cBack').hidden = n !== 2; $('cCopy').hidden = n !== 2;
            }
            $('cBack').onclick = function () { step(1); };
            $('cNext').onclick = function () {
                if (!$('cReason').value.trim()) return K.notify('warning', 'Add a reason', 'Please enter why this schedule is being copied.');
                var btn = this; K.busy(btn, true);
                client.get({ action: 'copy_preview', source_term_id: $('cSource').value, target_term_id: $('cTarget').value }).then(function (r) {
                    K.busy(btn, false);
                    if (!r.body || !r.body.ok) return K.serverError(r, 'The preview could not be loaded');
                    var p = r.body.data;
                    $('cSummary').innerHTML = '<div><dt>Copy from</dt><dd>' + esc(p.source.term_name) + '</dd></div><div><dt>Copy into</dt><dd>' + esc(p.target.term_name) + '</dd></div>';
                    $('cWill').innerHTML = p.will_copy.length ? p.will_copy.map(function (w) {
                        return '<li><span>' + esc(w.group_name) + ' · ' + w.lines + (w.lines === 1 ? ' line' : ' lines') + '</span><span class="fs-amount">' + K.peso(w.total) + '</span></li>';
                    }).join('') : '<li class="text-muted">Nothing to copy.</li>';
                    $('cSkipGroups').innerHTML = p.skipped_groups.length ? p.skipped_groups.map(function (g) {
                        return '<li><span>' + esc(g.group_name) + '</span><span class="text-muted">' + (g.why === 'GROUP_ARCHIVED' ? 'group is archived' : 'already has a schedule') + '</span></li>';
                    }).join('') : '<li class="text-muted">None.</li>';
                    $('cSkipLines').innerHTML = p.skipped_breakdowns.length ? p.skipped_breakdowns.map(function (b) {
                        return '<li><span><i class="ti ti-alert-triangle text-warning me-1" aria-hidden="true"></i>' + esc(b.breakdown_name) + ' (' + esc(b.group_name) + ')</span><span class="text-muted">not copied</span></li>';
                    }).join('') : '<li class="text-muted">None.</li>';
                    $('cCopy').disabled = !p.will_copy.length;
                    ctx.cid = null;
                    step(2);
                }, function () { K.busy(btn, false); K.notify('error', 'The preview could not be loaded', 'The server could not be reached. Check your connection, then try again.'); });
            };
            $('cCopy').onclick = function () {
                var targetId = parseInt($('cTarget').value, 10);
                K.submit(this, ctx, client, 'copy_schedule', { data: { source_term_id: parseInt($('cSource').value, 10), target_term_id: targetId, reason: $('cReason').value.trim() } },
                    'The schedule was not copied', function (r) {
                        if (!(r.body && r.body.ok)) return K.serverError(r, 'The schedule was not copied');
                        var made = r.body.data.created_version_ids.length;
                        modalEl.addEventListener('hidden.bs.modal', function once() {
                            modalEl.removeEventListener('hidden.bs.modal', once);
                            state.termId = targetId;
                            reload().then(function () { K.notify('success', 'Schedule copied', made + (made === 1 ? ' draft was' : ' drafts were') + ' created in ' + r.body.data.target.term_name + '. Nothing was activated.'); });
                        });
                        modal.hide();
                    });
            };
            modal.show();
        }
    };
})();
