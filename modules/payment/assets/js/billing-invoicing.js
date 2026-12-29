/* Phase 2C: Canonical Ready-to-Bill workspace with OR-05 Maker-Checker approval lifecycle. */
(function () {
    'use strict';
    const app = document.getElementById('readyBilling');
    if (!app) return;
    const money = window.SMS2MoneyFormat;
    const popup = window.smsPopup || null;
    const E = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const $ = id => document.getElementById(id);
    const canWrite = app.dataset.process === '1' && app.dataset.preview === '1';
    const canRetry = app.dataset.retry === '1';
    const state = {
        term: null, tab: 'All', page: 1, operation: 'Generate',
        groups: new Map(), selected: new Map(), ready: false, request: 0,
        preview: null, opener: null, processing: false, resubmitRunId: null, parentRunId: null,
        pendingDeepLinkRunId: null
    };
    const dialog = $('rbDialog');
    const notify = (type, message) => {
        if (popup && typeof popup.notify === 'function') {
            popup.notify({ type: type === 'danger' ? 'error' : type, message });
        }
    };
    const label = op => op === 'AddMissing' ? 'Supplemental / Add new fees' : op === 'Reprocess' ? 'Reprocess students' : 'Bulk Billing run';
    const amount = value => value === null || value === undefined ? 'Source correction needed' : '₱' + money.formatDecimal(value);
    const formatSemester = (sem) => {
        if (sem === '1st') return '1st semester';
        if (sem === '2nd') return '2nd semester';
        if (sem === 'Summer') return 'Summer term';
        return String(sem || '');
    };
    const termLabel = t => E(t.ay_code) + ' · ' + E(formatSemester(t.semester_type));
    const scope = () => ({tab: state.tab, operation: state.operation, joined_since: $('rbSince').value, search: $('rbSearch').value.trim()});

    function normalizeDeepLinkStatus(rawStatus) {
        const cleaned = String(rawStatus || '').trim();
        if (!cleaned) return '';
        const aliasMap = {
            APPROVED: 'APPROVED_PENDING_POSTING',
            PENDING_APPROVAL: 'SUBMITTED,RESUBMITTED',
            FAILED: 'POSTING_FAILED',
            COMPLETEDWITHEXCEPTIONS: 'POSTING_FAILED',
            RETURNED: 'RETURNED_FOR_CORRECTION',
        };
        const tokens = cleaned.split(',').map(part => {
            const up = part.trim().toUpperCase();
            return aliasMap[up] || up;
        }).filter(Boolean);
        return [...new Set(tokens.join(',').split(',').filter(Boolean))].join(',');
    }

    function applyInitialDeepLinkParams() {
        const urlParams = new URLSearchParams(window.location.search);
        const tabParam = (urlParams.get('tab') || '').trim().toLowerCase();
        const tabBtnId = tabParam === 'individual'
            ? 'btnTabIndividualBilling'
            : (tabParam === 'credits' ? 'btnTabStudentCredits' : (tabParam === 'bulk' ? 'btnTabBulkBilling' : ''));
        if (tabBtnId) {
            const tabBtn = $(tabBtnId);
            if (tabBtn) {
                if (window.bootstrap && window.bootstrap.Tab) {
                    window.bootstrap.Tab.getOrCreateInstance(tabBtn).show();
                } else {
                    tabBtn.click();
                }
            }
        }

        const rawBulkStatus = urlParams.get('bulk_status');
        const statusFilterEl = $('rbRunStatusFilter');
        if (rawBulkStatus && statusFilterEl) {
            const normalized = normalizeDeepLinkStatus(rawBulkStatus);
            if (normalized) {
                const existing = [...statusFilterEl.options].find(opt => opt.value === normalized);
                if (!existing) {
                    const opt = document.createElement('option');
                    opt.value = normalized;
                    opt.textContent = normalized.split(',').map(s => s.replace(/_/g, ' ')).join(' / ');
                    statusFilterEl.append(opt);
                }
                statusFilterEl.value = normalized;
            }
        }

        const runIdRaw = (urlParams.get('run_id') || '').trim();
        if (/^[1-9]\d{0,8}$/.test(runIdRaw)) {
            state.pendingDeepLinkRunId = parseInt(runIdRaw, 10);
        }
    }

    function formatExpiryCountdown(expiresAt) {
        if (!expiresAt) return null;
        const raw = String(expiresAt).trim();
        if (!raw) return null;
        const normalized = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(?::\d{2})?$/.test(raw)
            ? raw.replace(' ', 'T') + '+08:00'
            : raw;
        const targetMs = Date.parse(normalized);
        if (!Number.isFinite(targetMs)) return null;
        const diffMs = targetMs - Date.now();
        if (diffMs <= 0) {
            return { label: 'Expired', soon: true, expired: true };
        }
        const totalMinutes = Math.floor(diffMs / 60000);
        const totalHours = Math.floor(totalMinutes / 60);
        if (totalHours < 24) {
            const mins = totalMinutes % 60;
            const label = totalHours < 1 ? '< 1h left' : `${totalHours}h ${mins}m left`;
            return { label, soon: true, expired: false };
        }
        const days = Math.floor(totalHours / 24);
        const remHours = totalHours % 24;
        return {
            label: `${days}d ${remHours}h left`,
            soon: totalHours <= 48,
            expired: false
        };
    }

    function renderRunExpiryHtml(runStatus, expiresAt) {
        const st = String(runStatus || '').toUpperCase();
        const isAwaitingManager = st === 'SUBMITTED' || st === 'RESUBMITTED';
        if (isAwaitingManager && expiresAt) {
            const cd = formatExpiryCountdown(expiresAt);
            if (cd) {
                const text = cd.expired
                    ? 'Awaiting Manager · Expired'
                    : `Awaiting Manager · expires in ${cd.label.replace(/ left$/, '')}`;
                return cd.soon
                    ? `<br><span class="mgr-expiry-soon" title="${E(expiresAt)}">${E(text)}</span>`
                    : `<br><small class="text-muted" title="${E(expiresAt)}">${E(text)}</small>`;
            }
        }
        return expiresAt ? `<br><small class="text-muted">Exp: ${E(expiresAt)}</small>` : '';
    }

    async function api(action, input = {}, method = 'POST') {
        const options = {method, credentials: 'same-origin', headers: {'Accept': 'application/json'}};
        let url = app.dataset.api;
        if (method === 'GET') url += '?' + new URLSearchParams({action, ...input});
        else {
            options.headers['Content-Type'] = 'application/json';
            options.headers['X-CSRF-Token'] = app.dataset.csrf;
            options.body = JSON.stringify({action, ...input});
        }
        const response = await fetch(url, options);
        let body;
        try { body = await response.json(); } catch (_) { throw new Error('Billing service is temporarily unavailable. Refresh and try again.'); }
        if (!response.ok || !body.ok) throw new Error(body.message || 'The request could not be completed.');
        return body.data;
    }

    function actionIconFor(action) {
        if (action.icon) return action.icon;
        const lbl = String(action.label || '').toLowerCase();
        if (lbl === 'back') return 'ti-arrow-left';
        if (lbl === 'close' || lbl === 'cancel') return 'ti-x';
        if (lbl === 'retry') return 'ti-refresh';
        if (lbl === 'done') return 'ti-check';
        if (lbl.includes('draft')) return 'ti-device-floppy';
        if (lbl.includes('cancel')) return 'ti-trash';
        if (lbl.includes('submit')) return 'ti-send';
        if (lbl.includes('preview')) return 'ti-eye';
        return action.primary ? 'ti-check' : '';
    }

    function open(title, body, actions = []) {
        if (!dialog.open) state.opener = document.activeElement;
        $('rbDialogTitle').textContent = title;
        $('rbDialogBody').innerHTML = body;
        $('rbDialogActions').replaceChildren();
        for (const action of actions) {
            const button = document.createElement('button');
            button.type = 'button';
            const isBack = String(action.label || '').toLowerCase() === 'back';
            button.className = 'btn ' + (action.primary ? 'btn-primary' : (action.danger ? 'btn-outline-danger' : (isBack ? 'btn-outline-secondary pms-btn-back' : 'btn-outline-primary')));
            const icon = actionIconFor(action);
            button.innerHTML = (icon ? `<i class="ti ${icon}" aria-hidden="true"></i>` : '') + `<span>${E(action.label)}</span>`;
            button.addEventListener('click', async () => {
                button.disabled = true;
                try { await action.run(); } catch (error) { showError(error.message, action.retry); } finally { if (button.isConnected) button.disabled = false; }
            });
            $('rbDialogActions').append(button);
        }
        if (!dialog.open) dialog.showModal();
        $('rbDialogTitle').focus();
    }

    function close() { if (!state.processing) dialog.close(); }
    dialog.querySelector('.rb-close').addEventListener('click', close);
    dialog.addEventListener('cancel', e => { if (state.processing) e.preventDefault(); });
    dialog.addEventListener('close', () => { if (state.opener?.isConnected) state.opener.focus(); });
    function showError(message, retry) {
        notify('error', message);
        open('Request could not be completed', '<p class="rb-error">' + E(message) + '</p>', [{label: 'Close', run: close}, ...(retry ? [{label: 'Retry', primary: true, run: retry}] : [])]);
    }

    function selectSummary() {
        const count = [...state.selected.values()].reduce((n, g) => n + g.count, 0);
        if ($('rbSelected')) $('rbSelected').textContent = state.selected.size ? `${state.selected.size} group(s) selected · ${count} student(s)` : 'No groups selected';
        if ($('rbSelectedPreview')) $('rbSelectedPreview').disabled = !state.ready || state.selected.size === 0;
    }
    function buttons(ready) {
        state.ready = ready;
        if ($('rbAll')) $('rbAll').disabled = !ready || state.groups.size === 0;
        selectSummary();
    }

    function renderGroups(data) {
        state.groups = new Map(data.groups.map(g => [g.key, g]));
        const write = canWrite;
        let html = `<div class="rb-grid-head">${write ? '<span></span>' : ''}<span>COURSE / YEAR</span><span>WAITING</span><span>FEE GROUPS</span><span>BASE / STUDENT</span></div>`;
        for (const g of data.groups) {
            html += `<article class="rb-group">${write ? `<input type="checkbox" class="rb-check" data-group="${E(g.key)}" aria-label="Select ${E(g.program)} Year ${E(g.year ?? 'unavailable')}" ${state.selected.has(g.key) ? 'checked' : ''}>` : ''}<div><button type="button" class="rb-course" data-detail="${E(g.key)}">${E(g.program)}</button><small>Year ${E(g.year ?? 'unavailable')}</small>${g.held ? `<small>${g.held} on hold</small>` : ''}</div><div><strong>${g.count}</strong>${scope().joined_since ? `<small>${g.joined_count} recent</small>` : ''}</div><div>${E(g.fees.join(' · ') || 'Fees available in preview')}<small>Tuition: awaiting Registrar units</small></div><div><div class="rb-group-amount">${g.amount_from === g.amount_to ? amount(g.amount_from) : 'From ' + amount(g.amount_from)}${g.amount_from === null ? '' : ' / student'}</div>${write ? `<button type="button" class="btn btn-outline-primary btn-sm" data-preview="${E(g.key)}"><i class="ti ti-eye" aria-hidden="true"></i><span>Preview group</span></button>` : ''}</div></article>`;
        }
        if (!data.groups.length) html = '<p class="rb-group-empty">No students match the selected tab or filter.</p>';
        $('rbGroups').innerHTML = html;
        $('rbGroups').setAttribute('aria-busy', 'false');
        $('rbGroups').querySelectorAll('[data-group]').forEach(box => box.addEventListener('change', () => {
            if (box.checked) state.selected.set(box.dataset.group, state.groups.get(box.dataset.group));
            else state.selected.delete(box.dataset.group);
            selectSummary();
        }));
        $('rbGroups').querySelectorAll('[data-preview]').forEach(button => button.addEventListener('click', () => startPreview({groups: [button.dataset.preview]})));
        $('rbGroups').querySelectorAll('[data-detail]').forEach(button => button.addEventListener('click', () => details(button.dataset.detail)));
        const totalPages = Math.max(1, Math.ceil(data.group_count / 20));
        pager($('rbPagination'), data.page, totalPages, page => { state.page = page; load(); });
        buttons(true);
    }

    function pager(container, page, pages, onPage) {
        container.replaceChildren();
        if (pages <= 1) return;
        for (const [html, target, disabled] of [
            ['<i class="ti ti-chevron-left" aria-hidden="true"></i><span>Previous</span>', page - 1, page <= 1],
            [`<span>${page} / ${pages}</span>`, page, true],
            ['<span>Next</span><i class="ti ti-chevron-right" aria-hidden="true"></i>', page + 1, page >= pages]
        ]) {
            const b = document.createElement('button');
            b.type = 'button'; b.className = 'btn btn-outline-secondary btn-sm'; b.innerHTML = html; b.disabled = disabled;
            b.addEventListener('click', () => onPage(target));
            container.append(b);
        }
    }

    async function load() {
        const request = ++state.request;
        buttons(false);
        $('rbGroups').setAttribute('aria-busy', 'true');
        $('rbGroups').innerHTML = '<p class="rb-group-empty" role="status">Loading students and published fee schedule…</p>';
        try {
            const data = await api('list', {...scope(), page: state.page}, 'GET');
            if (request !== state.request) return;
            state.term = data.term;
            const freshBadge = data.source_metadata && data.source_metadata.is_fresh === false
                ? ' <span class="rb-tag">Registrar data stale</span>'
                : ' <span class="rb-tag">Open</span>';
            $('rbTerm').innerHTML = termLabel(data.term) + freshBadge;
            $('rbWaiting').textContent = data.counts.Waiting;
            $('rbNeeds').textContent = data.counts.NeedsAttention;
            $('rbBilled').textContent = data.counts.Billed;
            document.querySelectorAll('[data-count]').forEach(el => el.textContent = data.types[el.dataset.count]);
            $('rbSectionTitle').textContent = state.operation === 'Generate' ? 'Waiting to be billed' : state.operation === 'AddMissing' ? 'Supplemental / Add new fees' : 'Needs attention';
            $('rbWaitingView').hidden = state.operation === 'Generate';
            $('rbMissing').hidden = state.operation === 'AddMissing';
            renderGroups(data);
            $('rbConfirmedRequests').replaceChildren();
            for (const run of data.confirmed_requests || []) {
                const b = document.createElement('button');
                b.type = 'button'; b.className = 'btn btn-outline-primary btn-sm mt-3';
                b.innerHTML = `<i class="ti ti-player-play" aria-hidden="true"></i><span>Resume posting for approved run #${Number(run.run_id)}</span>`;
                b.addEventListener('click', () => processRun(run));
                $('rbConfirmedRequests').append(b);
            }
        } catch (error) {
            if (request !== state.request) return;
            $('rbGroups').setAttribute('aria-busy', 'false');
            $('rbGroups').innerHTML = '<p class="rb-group-empty">' + E(error.message) + '</p>';
            buttons(false);
            $('rbPagination').replaceChildren();
        }
        loadRuns();
    }

    async function loadRuns() {
        const target = $('rbRunsList');
        if (!target) return;
        try {
            const statusFilter = $('rbRunStatusFilter') ? $('rbRunStatusFilter').value : '';
            const params = {page: 1, page_size: 25};
            if (statusFilter) params.status = statusFilter;
            const data = await api('runs', params, 'GET');
            const runs = Array.isArray(data.runs) ? data.runs : [];
            if (!runs.length) {
                target.innerHTML = '<p class="rb-muted mb-0">No Bulk Billing runs found for this filter.</p>';
                return;
            }
            let html = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Run</th><th>Status</th><th>Rev</th><th>Operation</th><th class="text-end">Students</th><th class="text-end">Total</th><th>Submitted / Expires</th><th class="text-end">Action</th></tr></thead><tbody>';
            for (const r of runs) {
                const s = r.summary || {};
                const canCancel = canWrite && ['DRAFT', 'SUBMITTED', 'RETURNED_FOR_CORRECTION', 'RESUBMITTED'].includes(r.status);
                const canPost = canWrite && ['APPROVED_PENDING_POSTING', 'POSTING_FAILED'].includes(r.status);
                const canResubmit = canWrite && ['RETURNED_FOR_CORRECTION', 'EXPIRED', 'DRAFT'].includes(r.status);
                const expiryHtml = renderRunExpiryHtml(r.status, r.expires_at);
                html += `<tr>
                    <td><strong>#${r.run_id}</strong>${r.parent_run_id ? `<br><small class="text-muted">Supplemental of #${r.parent_run_id}</small>` : ''}</td>
                    <td><span class="rb-tag">${E(r.status)}</span>${r.return_remarks ? `<br><small class="text-danger">${E(r.return_remarks)}</small>` : ''}</td>
                    <td>v${r.revision_no}</td>
                    <td>${E(r.operation)}</td>
                    <td class="text-end">${s.included_count ?? '—'} / ${s.total_students ?? '—'}</td>
                    <td class="text-end">${s.total_amount !== undefined ? amount(s.total_amount) : '—'}</td>
                    <td><small>${E(r.submitted_at || r.created_at || '—')}</small>${expiryHtml}</td>
                    <td class="text-end">
                        <button type="button" class="btn btn-outline-primary btn-sm" data-run-view="${r.run_id}"><i class="ti ti-eye" aria-hidden="true"></i><span>Inspect</span></button>
                        ${canPost ? `<button type="button" class="btn btn-primary btn-sm ms-1" data-run-post="${r.run_id}"><i class="ti ti-send" aria-hidden="true"></i><span>Post</span></button>` : ''}
                        ${canResubmit ? `<button type="button" class="btn btn-outline-secondary btn-sm ms-1" data-run-resubmit="${r.run_id}"><i class="ti ti-refresh" aria-hidden="true"></i><span>Resubmit</span></button>` : ''}
                        ${canCancel ? `<button type="button" class="btn btn-outline-danger btn-sm ms-1" data-run-cancel="${r.run_id}"><i class="ti ti-x" aria-hidden="true"></i><span>Cancel</span></button>` : ''}
                    </td>
                </tr>`;
            }
            html += '</tbody></table></div>';
            target.innerHTML = html;
            target.querySelectorAll('[data-run-view]').forEach(btn => btn.addEventListener('click', () => inspectRun(Number(btn.dataset.runView))));
            target.querySelectorAll('[data-run-post]').forEach(btn => btn.addEventListener('click', () => processRun({run_id: Number(btn.dataset.runPost), intent: null})));
            target.querySelectorAll('[data-run-resubmit]').forEach(btn => btn.addEventListener('click', () => {
                state.resubmitRunId = Number(btn.dataset.runResubmit);
                notify('info', `Select the corrected scope and click Preview to resubmit run #${state.resubmitRunId}.`);
                window.scrollTo({top: 0, behavior: 'smooth'});
            }));
            target.querySelectorAll('[data-run-cancel]').forEach(btn => btn.addEventListener('click', () => promptCancelRun(Number(btn.dataset.runCancel))));

            if (state.pendingDeepLinkRunId) {
                const deepRunId = state.pendingDeepLinkRunId;
                state.pendingDeepLinkRunId = null;
                const rowBtn = target.querySelector(`[data-run-view="${deepRunId}"]`);
                if (rowBtn) {
                    const tr = rowBtn.closest('tr');
                    if (tr) tr.classList.add('table-active');
                    rowBtn.scrollIntoView({ behavior: 'smooth', block: 'center' });
                } else {
                    $('rbRunsHeading')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
                inspectRun(deepRunId);
            }
        } catch (error) {
            target.innerHTML = '<p class="rb-error mb-0">' + E(error.message) + '</p>';
        }
    }

    async function inspectRun(runId) {
        try {
            const d = await api('run-detail', {run_id: runId}, 'GET');
            const s = d.summary || {};
            const breakdown = (s.fee_breakdown || []).map(b => `<li>${E(b.group_name)} — ${E(b.breakdown_name)} (${b.student_count} students): <strong>${amount(b.amount)}</strong></li>`).join('') || '<li>No fee lines</li>';
            const dups = (d.duplicate_report || []).map(x => `<li>${E(x.full_name)} (${E(x.student_number)}): ${E(x.duplicate_reason)}</li>`).join('') || '<li>No duplicates detected.</li>';
            const returned = (d.assignments || []).filter(a => a.status === 'Returned').map(a => `<li class="text-danger">${E(a.student.full_name)} (${E(a.student.student_number)}): ${E(a.return_remarks)}</li>`).join('');
            const inspectExpiryHtml = renderRunExpiryHtml(d.status, d.expires_at).replace(/^<br>/, '');
            open(`Bulk Billing Run #${d.run_id} (${d.status})`, `
                <p><strong>Revision:</strong> v${d.revision_no} · <strong>Total:</strong> ${s.total_amount !== undefined ? amount(s.total_amount) : '—'} · <strong>Included:</strong> ${s.included_count ?? 0} · <strong>Held:</strong> ${d.counts.Held} · <strong>Billed:</strong> ${d.counts.Billed}</p>
                ${inspectExpiryHtml ? `<p class="mb-2">${inspectExpiryHtml}</p>` : ''}
                ${d.return_remarks ? `<p class="rb-error"><strong>Manager Return Remarks:</strong> ${E(d.return_remarks)}</p>` : ''}
                ${returned ? `<h3 class="h6 mt-3">Returned Individual Assessments</h3><ul>${returned}</ul>` : ''}
                <h3 class="h6 mt-3">Fee Breakdown</h3><ul>${breakdown}</ul>
                <h3 class="h6 mt-3">Duplicate Report</h3><ul>${dups}</ul>
                <p class="small text-muted mb-0">Snapshot hash: <code>${E(d.manifest_hash)}</code></p>
            `, [
                {label: 'Close', run: close},
                ...(canWrite && d.status === 'DRAFT' ? [{label: 'Submit for Manager Approval', primary: true, run: async () => { await api('submit', {run_id: runId}); notify('success', `Run #${runId} submitted for Accounting Manager approval.`); close(); loadRuns(); }}] : [])
            ]);
        } catch (error) { showError(error.message); }
    }

    function promptCancelRun(runId) {
        open(`Cancel Run #${runId}`, `
            <p>Provide a mandatory cancellation reason. The submitted snapshot and cancellation history will remain preserved in the audit log.</p>
            <label for="rbCancelReason" class="form-label">Cancellation reason</label>
            <textarea id="rbCancelReason" class="form-control" rows="3" maxlength="500" required></textarea>
        `, [
            {label: 'Back', run: close},
            {label: 'Confirm cancellation', danger: true, run: async () => {
                const reason = ($('rbCancelReason')?.value || '').trim();
                if (!reason) throw new Error('A mandatory cancellation reason is required.');
                await api('cancel', {run_id: runId, reason});
                notify('success', `Run #${runId} cancelled.`);
                close();
                loadRuns();
            }}
        ]);
    }

    async function details(group, page = 1) {
        try {
            const data = await api('detail', {term_id: state.term.academic_term_id, group, tab: state.tab, operation: state.operation, page}, 'GET');
            open('Course and year level', data.students.map(s => `<div class="rb-result-student"><strong>${E(s.full_name)}</strong><small>${E(s.student_number)} · ${E(s.type_label)}</small>${s.reason ? `<p>${E(s.reason)}</p>` : ''}${s.earlier_balance ? '<span class="rb-tag">Prior unpaid balance · information only</span>' : ''}${s.billing_id ? `<p><a href="view-soa.php?id=${parseInt(s.billing_id, 10)}">Statement of Account</a></p>` : ''}</div>`).join('') + '<div id="rbDetailPager" class="rb-pagination"></div>', [{label: 'Close', run: close}]);
            pager($('rbDetailPager'), page, Math.ceil(data.total / 50), p => details(group, p));
        } catch (error) { showError(error.message, () => details(group, page)); }
    }

    async function startPreview(selection) {
        if (!state.ready || !canWrite) return;
        const selector = {...scope(), ...selection};
        open('Generating preview…', '<p role="status">Validating Registrar freshness, eligibility, duplicates, and published fees…</p>');
        try {
            const action = state.operation === 'Reprocess' ? 'reprocess' : state.operation === 'AddMissing' ? 'add-missing' : 'preview';
            const data = await api(action, {term_id: state.term.academic_term_id, selector});
            state.preview = {...data, holds: new Map()};
            renderPreview();
        } catch (error) { showError(error.message, () => startPreview(selection)); }
    }

    function renderPreview() {
        const p = state.preview;
        const rows = p.students.map(entry => {
            const s = entry.student;
            const hold = p.holds.get(s.student_id);
            return `<div class="rb-preview-student" data-student="${s.student_id}"><input type="checkbox" class="rb-check rb-include" aria-label="Include ${E(s.full_name)}" ${hold === undefined ? 'checked' : ''}><div><strong>${E(s.full_name)}</strong><small>${E(s.student_number)} · ${E(s.program_code ?? 'Course unavailable')} / Year ${E(s.year_level ?? 'unavailable')} · ${E(s.type_label)}</small>${entry.error ? `<p class="rb-error">${E(s.context_error === 'YEAR_REQUIRED' ? 'Missing year level in academic source.' : s.context_error === 'PROGRAM_REQUIRED' ? 'Missing course in academic source.' : 'Source review required.')}</p>` : `<small>${entry.preview.items.map(line => E(line.breakdown_name) + ' ' + amount(line.amount)).join(' · ') || 'No new fee'}</small><small>${entry.preview.skipped_items.filter(line => line.skipped_reason === 'ALREADY_CHARGED').map(line => E(line.breakdown_name) + ' · One-Time already charged').join(' · ')}</small>`}${s.earlier_balance ? '<span class="rb-tag">Prior unpaid balance · info only</span>' : ''}${s.state === 'Held' ? `<small>Previously held: ${E(s.reason)}.</small>` : ''}</div><output>${entry.preview ? amount(entry.preview.amount) : 'Needs attention'}</output><div class="rb-hold-reason" ${hold === undefined ? 'hidden' : ''}><label for="rbReason${s.student_id}">Exclusion / hold reason</label><textarea id="rbReason${s.student_id}" maxlength="500" rows="2" ${hold === undefined ? '' : 'required'}>${E(hold ?? '')}</textarea></div></div>`;
        }).join('');
        const dupNotice = (p.duplicate_report || []).length ? `<p class="small text-warning-emphasis">${p.duplicate_report.length} duplicate notice(s) automatically captured for Manager review.</p>` : '';
        open(state.resubmitRunId ? `Resubmit Run #${state.resubmitRunId} — Preview` : 'Preview Bulk Billing', `<p class="rb-muted">${termLabel(p.term)} · Open</p><p><strong>${p.total} student(s) · ${E(p.selector.tab)} tab</strong></p>${dupNotice}<p>Uncheck a student to hold/exclude them with a mandatory documented reason.</p>${rows}<p class="rb-error" id="rbHoldError" role="status"></p><div class="rb-total"><span id="rbIncluded"></span><output id="rbPreviewTotal"></output></div>`, [{label: 'Cancel', run: close}, {label: 'Review & Submit for Approval', primary: true, run: reviewConfirmation}]);
        $('rbDialogBody').querySelectorAll('[data-student]').forEach(row => {
            const id = parseInt(row.dataset.student, 10), box = row.querySelector('.rb-include'), reason = row.querySelector('textarea');
            box.addEventListener('change', () => {
                if (box.checked) p.holds.delete(id); else p.holds.set(id, reason.value);
                reason.required = !box.checked; row.querySelector('.rb-hold-reason').hidden = box.checked;
                if (!box.checked) reason.focus();
                updateTotal();
            });
            reason.addEventListener('input', () => { p.holds.set(id, reason.value); reason.setAttribute('aria-invalid', 'false'); });
        });
        updateTotal();
    }

    function total() { return state.preview.students.reduce((sum, e) => sum + (state.preview.holds.has(e.student.student_id) ? 0n : money.toCentavos(e.preview?.amount ?? '0.00')), 0n); }
    function updateTotal() { $('rbIncluded').textContent = `Total for ${state.preview.total - state.preview.holds.size} included student(s)`; $('rbPreviewTotal').textContent = '₱' + money.formatCentavos(total()); }

    function reviewConfirmation() {
        const p = state.preview;
        for (const [id, reason] of p.holds) {
            if (!reason.trim()) {
                const input = $('rbReason' + id);
                input.setAttribute('aria-invalid', 'true');
                $('rbHoldError').textContent = 'A reason is required for every held/excluded student.';
                input.focus();
                return;
            }
        }
        const holdsPayload = [...p.holds].map(([student_id, reason]) => ({student_id, reason}));
        const extraFields = state.resubmitRunId
            ? `<div class="mt-3"><label for="rbResubmitRemarks" class="form-label">Correction remarks (optional)</label><input id="rbResubmitRemarks" class="form-control" maxlength="500" placeholder="Summary of corrections made"></div>`
            : `<div class="mt-3"><label for="rbParentRun" class="form-label">Parent Run ID (optional — for Supplemental Bulk Billing)</label><input id="rbParentRun" type="number" min="1" class="form-control" placeholder="Leave blank for primary run"></div>`;
        open(state.resubmitRunId ? `Resubmit Run #${state.resubmitRunId}?` : 'Submit for Accounting Manager Approval?', `
            <p class="rb-muted">${termLabel(p.term)}</p>
            <p><strong>${p.total - p.holds.size} student(s) included · ${p.holds.size} student(s) held/excluded</strong></p>
            <div class="rb-total"><span>Frozen Snapshot Total</span><output>₱${money.formatCentavos(total())}</output></div>
            <p class="mt-3">Submitting freezes the snapshot and sends this run to the Accounting Manager approval queue (valid for 7 calendar days). Posting executes only after Manager approval.</p>
            ${extraFields}
        `, [
            {label: 'Back', run: renderPreview},
            ...(state.resubmitRunId ? [] : [{label: 'Save as Draft', run: async () => {
                const parentRaw = ($('rbParentRun')?.value || '').trim();
                const payload = {ticket: p.ticket, holds: holdsPayload, save_as_draft: true};
                if (parentRaw) payload.parent_run_id = Number(parentRaw);
                const run = await api('confirm', payload);
                notify('success', `Draft Bulk Billing run #${run.run_id} saved.`);
                state.selected.clear(); close(); await load();
            }}]),
            {label: state.resubmitRunId ? 'Resubmit for Approval' : 'Submit for Manager Approval', primary: true, run: async () => {
                if (state.resubmitRunId) {
                    const remarks = ($('rbResubmitRemarks')?.value || '').trim();
                    const run = await api('resubmit', {run_id: state.resubmitRunId, ticket: p.ticket, holds: holdsPayload, remarks});
                    notify('success', `Run #${run.run_id} resubmitted (v${run.revision_no}) for Accounting Manager approval.`);
                    state.resubmitRunId = null;
                } else {
                    const parentRaw = ($('rbParentRun')?.value || '').trim();
                    const payload = {ticket: p.ticket, holds: holdsPayload};
                    if (parentRaw) payload.parent_run_id = Number(parentRaw);
                    const run = await api('confirm', payload);
                    notify('success', `Run #${run.run_id} submitted for Accounting Manager approval.`);
                }
                state.selected.clear(); close(); await load();
            }}
        ]);
    }

    async function processRun(run) {
        state.processing = true;
        dialog.querySelector('.rb-close').disabled = true;
        open(`Posting Approved Run #${run.run_id}…`, '<p role="status">Executing approved student assessments through the canonical billing writer…</p>');
        try {
            let result;
            do {
                const payload = {run_id: run.run_id, limit: 50};
                if (run.intent) payload.intent = run.intent;
                result = await api('process', payload);
                $('rbDialogBody').innerHTML = `<p role="status">${result.counts.Billed} billed · ${result.counts.NoChange} unchanged · ${result.counts.NeedsAttention} needs attention · ${result.counts.Pending + result.counts.Processing} pending</p>`;
            } while (!result.complete);
            state.processing = false;
            notify(result.status === 'POSTED' ? 'success' : 'warning', `Run #${run.run_id} finished with status ${result.status}.`);
            open(`Billing run ${result.status}`, `<p><strong>${result.counts.Billed} billed · ${result.counts.NoChange} unchanged · ${result.counts.NeedsAttention} needs attention · ${result.counts.Held} held</strong></p>`, [{label: 'Done', run: close}]);
            state.selected.clear();
            await load();
        } catch (error) {
            state.processing = false;
            showError(error.message, () => processRun(run));
        } finally {
            dialog.querySelector('.rb-close').disabled = false;
        }
    }

    async function attention(page = 1) {
        if (!state.term) return;
        try {
            const data = await api('attention', {term_id: state.term.academic_term_id, page}, 'GET');
            open('Needs attention', data.students.length ? data.students.map(s => `<div class="rb-result-student"><strong>${E(s.full_name)}</strong><small>${E(s.student_number)}</small><p class="rb-error">${E(s.reason ?? (s.context_error === 'YEAR_REQUIRED' ? 'Missing year level in academic source.' : 'Missing course in academic source.'))}</p></div>`).join('') + '<div class="rb-pagination" id="rbAttentionPager"></div>' : '<p class="rb-muted">No students require source attention.</p>', [{label: 'Close', run: close}, ...(canRetry && data.total ? [{label: 'Preview reprocess', primary: true, run: () => { close(); switchOperation('Reprocess'); }}] : [])]);
            if ($('rbAttentionPager')) pager($('rbAttentionPager'), page, Math.ceil(data.total / 50), attention);
        } catch (error) { showError(error.message, () => attention(page)); }
    }

    function switchOperation(operation) { state.operation = operation; state.page = 1; state.selected.clear(); load(); }
    document.querySelectorAll('.rb-tab').forEach(tab => {
        tab.addEventListener('click', () => {
            state.tab = tab.dataset.tab; state.page = 1; state.selected.clear();
            document.querySelectorAll('.rb-tab').forEach(t => { t.setAttribute('aria-selected', String(t === tab)); t.tabIndex = t === tab ? 0 : -1; });
            $('rbGroups').setAttribute('aria-labelledby', tab.id);
            load();
        });
        tab.addEventListener('keydown', e => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
            e.preventDefault();
            const tabs = [...document.querySelectorAll('.rb-tab')], i = tabs.indexOf(tab);
            const next = e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : (i + (e.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
            tabs[next].focus(); tabs[next].click();
        });
    });
    $('rbFilters').addEventListener('submit', e => { e.preventDefault(); state.page = 1; state.selected.clear(); load(); });
    $('rbAll')?.addEventListener('click', () => startPreview({all: true}));
    $('rbSelectedPreview')?.addEventListener('click', () => startPreview({groups: [...state.selected.keys()]}));
    $('rbAttention').addEventListener('click', () => attention());
    $('rbMissing').addEventListener('click', () => switchOperation('AddMissing'));
    $('rbWaitingView').addEventListener('click', () => switchOperation('Generate'));
    $('rbReload').addEventListener('click', () => load());
    $('rbRefreshRuns')?.addEventListener('click', () => loadRuns());
    $('rbRunStatusFilter')?.addEventListener('change', () => loadRuns());
    applyInitialDeepLinkParams();
    load();

    // -------------------------------------------------------------------------
    // Phase 11C: Individual Student Billing Controller (published-schedule-billing.php)
    // -------------------------------------------------------------------------
    const individualApi = app.dataset.individualApi || '';
    const searchApi = app.dataset.searchApi || '';
    const soaBaseUrl = app.dataset.soaUrl || 'view-soa.php';
    const indForm = $('indStudentSearchForm');
    if (indForm && app.dataset.individual === '1' && individualApi && searchApi) {
        let indStudent = null;

        async function callIndividual(action, context) {
            if (!state.term || !state.term.academic_term_id) {
                throw new Error('No open academic term is currently loaded. Refresh the page and try again.');
            }
            const res = await fetch(individualApi, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': app.dataset.csrf
                },
                body: JSON.stringify({
                    scope: 'student',
                    action,
                    academic_term_id: Number(state.term.academic_term_id),
                    context
                })
            });
            const body = await res.json();
            if (!res.ok || !body.ok) {
                throw new Error(body.message || body.error || 'Individual billing request failed.');
            }
            return body.data;
        }

        function buildStudentContext() {
            if (!indStudent || !state.term) return null;
            return {
                student_id: Number(indStudent.student_id),
                student_number: indStudent.student_number,
                full_name: indStudent.name || indStudent.full_name || '',
                academic_year: state.term.ay_code,
                semester: state.term.semester_type,
                program_code: indStudent.program_code,
                year_level: indStudent.year_level,
                student_type: indStudent.student_type || 'Continuing',
                enrollment_status: indStudent.enrollment_status || 'Enrolled',
                financially_eligible: true
            };
        }

        indForm.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const snum = ($('indStudentSearch')?.value || '').trim().toUpperCase();
            if (!/^S\d{9}$/i.test(snum)) {
                notify('warning', 'Enter a valid canonical student number (e.g., S202600142).');
                return;
            }
            const btn = $('btnIndLookup');
            if (btn) btn.disabled = true;
            try {
                const res = await fetch(searchApi + '?student_number=' + encodeURIComponent(snum), {
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json' }
                });
                const data = await res.json();
                if (!res.ok || !data.success || !data.student_id) {
                    throw new Error(data.error || 'Student record not found for ' + snum + '.');
                }
                indStudent = data;
                $('indStudentEmpty')?.classList.add('d-none');
                $('indStudentContextCard')?.classList.remove('d-none');
                $('indCtxName').textContent = data.name || 'Unknown Student';
                $('indCtxNumber').textContent = data.student_number || snum;
                $('indCtxStatus').textContent = data.enrollment_status || 'Enrolled';
                $('indCtxProgram').textContent = data.program_code || 'Missing';
                $('indCtxYear').textContent = data.year_level ? 'Year ' + data.year_level : (data.year_level_label || 'Missing');
                $('indCtxType').textContent = data.student_type || 'Continuing';
                $('indCtxSoa').innerHTML = data.existing_billing_id
                    ? `<a href="${E(soaBaseUrl)}?id=${Number(data.existing_billing_id)}" class="fw-semibold text-primary">Billing #${Number(data.existing_billing_id)} · View SOA</a>`
                    : '<span class="text-muted">Not yet billed</span>';
                $('indPreviewPanel').innerHTML = '<div class="mgr-modal-empty py-4"><span class="mgr-modal-empty__icon"><i class="ti ti-file-invoice" aria-hidden="true"></i></span><h3>Student context loaded</h3><p>Click <strong>Preview Published Fees</strong> to compute eligible fees for this term.</p></div>';
            } catch (err) {
                notify('error', err.message);
            } finally {
                if (btn) btn.disabled = false;
            }
        });

        $('btnIndPreview')?.addEventListener('click', async () => {
            const ctx = buildStudentContext();
            if (!ctx) return;
            const btn = $('btnIndPreview');
            btn.disabled = true;
            $('indPreviewPanel').innerHTML = '<p class="small text-muted py-3">Calculating published fee schedule preview…</p>';
            try {
                const preview = await callIndividual('preview', ctx);
                const lines = Array.isArray(preview.items)
                    ? preview.items
                    : (Array.isArray(preview.added_lines || preview.lines) ? (preview.added_lines || preview.lines) : []);
                const skipped = Array.isArray(preview.skipped_items)
                    ? preview.skipped_items
                    : (Array.isArray(preview.skipped) ? preview.skipped : []);
                const total = preview.amount ?? preview.added_total ?? preview.total_amount ?? '0.00';
                const hasBillable = lines.length > 0;

                const lineRows = lines.length
                    ? lines.map((l) => `<tr>
                        <td><span class="small text-muted d-block">${E(l.group_name || '')}</span><strong>${E(l.fee_name || l.breakdown_name || 'Fee item')}</strong></td>
                        <td><span class="mgr-status-pill is-info">${E(l.charge_behavior || l.behavior || 'Standard')}</span></td>
                        <td class="text-end fw-semibold mgr-tabular">${amount(l.amount)}</td>
                    </tr>`).join('')
                    : '<tr><td colspan="3" class="text-center text-muted py-3">No new fees to add for this student in the active term.</td></tr>';

                const skipHtml = skipped.length
                    ? `<div class="mt-3 pt-3 border-top"><h3 class="h6 small text-uppercase text-muted fw-bold mb-2">Skipped / Already Billed (${skipped.length})</h3><ul class="list-unstyled small mb-0">${skipped.map((s) => `<li class="py-1 border-bottom">${E(s.fee_name || s.breakdown_name || 'Fee')} — <span class="text-muted">${E(s.skipped_reason || s.reason || 'Skipped')}</span></li>`).join('')}</ul></div>`
                    : '';

                const plainTermText = state.term
                    ? `${state.term.ay_code || ''} · ${formatSemester(state.term.semester_type)}`
                    : 'active term';

                $('indPreviewPanel').innerHTML = `
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Fee Group &amp; Item</th><th>Behavior</th><th class="text-end">Amount (PHP)</th></tr></thead>
                            <tbody>${lineRows}</tbody>
                            <tfoot><tr class="fw-bold"><td colspan="2" class="text-end">Total New Assessment:</td><td class="text-end text-primary fs-6 mgr-tabular">${amount(total)}</td></tr></tfoot>
                        </table>
                    </div>
                    ${skipHtml}
                    <div class="mgr-decision-bar mt-4">
                        <small class="text-muted">Active published schedule · ${state.term ? termLabel(state.term) : ''}</small>
                        <div class="d-flex flex-wrap gap-2">
                            ${indStudent.existing_billing_id ? `<a class="btn btn-outline-primary btn-sm" href="${E(soaBaseUrl)}?id=${Number(indStudent.existing_billing_id)}"><i class="ti ti-file-text me-1" aria-hidden="true"></i>View SOA</a>` : ''}
                            ${hasBillable ? `<button type="button" class="btn btn-primary btn-sm" id="btnIndGenerate"><i class="ti ti-check me-1" aria-hidden="true"></i>Generate Individual Billing</button>` : ''}
                        </div>
                    </div>`;

                $('btnIndGenerate')?.addEventListener('click', async () => {
                    const confirmMsg = `Generate individual assessment (${amount(total)}) for ${indStudent.name} (${indStudent.student_number}) under ${plainTermText}?`;
                    if (popup && typeof popup.confirm === 'function') {
                        const ok = await popup.confirm({
                            title: 'Generate Individual Student Billing',
                            message: confirmMsg,
                            actionLabel: 'Generate Billing',
                            tone: 'primary'
                        });
                        if (!ok) return;
                    }
                    const genBtn = $('btnIndGenerate');
                    if (genBtn) genBtn.disabled = true;
                    try {
                        const result = await callIndividual('generate', ctx);
                        const newBillId = result.billing_id || indStudent.existing_billing_id;
                        if (newBillId) indStudent.existing_billing_id = newBillId;
                        notify('success', `Individual billing generated (${result.outcome || 'ADDED'}).`);
                        $('indPreviewPanel').innerHTML = `
                            <div class="mgr-modal-empty py-4">
                                <span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span>
                                <h3>Individual Billing Posted</h3>
                                <p class="mb-3">Outcome: <strong>${E(result.outcome || 'ADDED')}</strong> · Student ${E(indStudent.name)} (${E(indStudent.student_number)}).</p>
                                ${newBillId ? `<a class="btn btn-primary btn-sm" href="${E(soaBaseUrl)}?id=${Number(newBillId)}"><i class="ti ti-file-text me-1" aria-hidden="true"></i>Open Statement of Account (SOA)</a>` : ''}
                            </div>`;
                        await load();
                    } catch (err) {
                        notify('error', err.message);
                        if (genBtn) genBtn.disabled = false;
                    }
                });
            } catch (err) {
                notify('error', err.message);
                $('indPreviewPanel').innerHTML = `<div class="mgr-modal-empty py-4"><span class="mgr-modal-empty__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span><h3>Preview Unavailable</h3><p>${E(err.message)}</p></div>`;
            } finally {
                btn.disabled = false;
            }
        });
    }
})();
