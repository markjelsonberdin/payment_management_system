(() => {
    'use strict';
    const root = document.getElementById('ocrAdminApp');
    if (!root) return;
    const byId = (id) => document.getElementById(id);
    const value = (input, fallback = 'Unavailable') => input === null || input === undefined || input === '' ? fallback : String(input);
    const setText = (id, input, fallback) => { const node = byId(id); if (node) node.textContent = value(input, fallback); };
    const state = (id, input) => { const node = byId(id); if (node) node.dataset.state = input; };
    const badge = (id, label, status = '') => { const node = byId(id); if (node) { node.textContent = label; node.className = `ocr-pill ${status}`; } };
    const titleCase = (input) => value(input).replaceAll('_', ' ').toLowerCase().replace(/\b\w/g, (letter) => letter.toUpperCase());
    const monthLabel = (input) => {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(input || '')) return 'Current Asia/Manila billing month';
        const [year, month] = input.split('-').map(Number);
        return new Intl.DateTimeFormat('en-PH', { month: 'long', year: 'numeric', timeZone: 'Asia/Manila' }).format(new Date(Date.UTC(year, month - 1, 1)));
    };
    const timeLabel = (input) => {
        if (!input) return 'Not recorded';
        const date = new Date(input);
        return Number.isNaN(date.getTime()) ? input : new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila' }).format(date);
    };
    function renderRows(id, rows, key) {
        const body = byId(id); if (!body) return; body.replaceChildren();
        if (!Array.isArray(rows) || rows.length === 0) { const row = body.insertRow(); const cell = row.insertCell(); cell.colSpan = 2; cell.className = 'text-muted'; cell.textContent = 'No recorded data this month.'; return; }
        rows.forEach((item) => { const row = body.insertRow(); row.insertCell().textContent = titleCase(item[key] || 'UNCLASSIFIED'); row.insertCell().textContent = value(item.total); });
    }
    function renderConfiguration(data) {
        const config = data.configuration || {};
        const readiness = data.readiness || {};
        const label = value(readiness.state, config.enabled ? 'NOT_CONFIGURED' : 'DISABLED').replaceAll('_', ' ');
        const note = readiness.state === 'READY' ? 'Current configuration and OCR processing have been verified.'
            : readiness.state === 'AUTHENTICATED' ? 'OAuth is verified; actual Vision OCR processing is still pending.'
                : config.enabled ? 'Receipt scanning is enabled, but one or more readiness checks are incomplete.' : 'Receipt OCR processing is currently turned off.';
        const cardState = readiness.state === 'READY' ? 'success'
            : readiness.state === 'BLOCKED' || readiness.state === 'DEGRADED' ? 'danger'
                : readiness.state === 'NOT_CONFIGURED' ? 'warning' : '';
        setText('ocrSummaryStatus', label); setText('ocrSummaryStatusNote', note); state('ocrStatusCard', cardState);
        const projectReady = config.project_matches === true && config.mode_valid === true;
        badge('ocrConfigurationBadge', projectReady ? 'Project Match' : 'Project Mismatch', projectReady ? 'success' : 'danger');
        badge('ocrCredentialBadge', titleCase(config.credential_status), config.credential_status === 'CONFIGURED' ? 'success' : 'warning');
    }
    function renderReadiness(data) {
        const readiness = data.readiness || {};
        const steps = Array.isArray(readiness.steps) ? readiness.steps : [];
        const badgeTone = readiness.state === 'READY' ? 'success' : readiness.state === 'BLOCKED' || readiness.state === 'DEGRADED' ? 'danger' : 'warning';
        badge('ocrReadinessBadge', value(readiness.state, 'UNAVAILABLE'), badgeTone);
        const target = byId('ocrReadinessSteps');
        if (!target) return;
        target.replaceChildren();
        if (!steps.length) {
            const item = document.createElement('div'); item.className = 'ocr-readiness-step is-blocked';
            item.textContent = 'Readiness data is unavailable.'; target.append(item); return;
        }
        const icons = { verified: 'ti-circle-check-filled', blocked: 'ti-alert-circle-filled', pending: 'ti-clock' };
        steps.forEach((step) => {
            const item = document.createElement('div'); item.className = `ocr-readiness-step is-${step.state || 'pending'}`;
            const icon = document.createElement('i'); icon.className = `ti ${icons[step.state] || icons.pending}`; icon.setAttribute('aria-hidden', 'true');
            const copy = document.createElement('div'); const title = document.createElement('strong'); title.textContent = step.label || 'Readiness check';
            const detail = document.createElement('span'); detail.textContent = step.detail || 'Status unavailable.';
            copy.append(title, detail); item.append(icon, copy); target.append(item);
        });
    }
    function renderDiagnostic(data) {
        const diagnostic = data.diagnostic || {}; let label = 'Not Checked', note = 'No persisted OAuth diagnostic.', cardState = '';
        if (diagnostic.authentication_state === 'VERIFIED' && diagnostic.diagnostic_current) { label = 'Verified'; note = 'OAuth authentication was verified for the current configuration.'; cardState = 'success'; }
        else if (diagnostic.authentication_state === 'FAILED' && diagnostic.diagnostic_current) { label = 'Failed'; note = 'The latest OAuth diagnostic failed for the current configuration.'; cardState = 'danger'; }
        else if (diagnostic.last_status) { label = 'Stale'; note = 'Configuration changed since the last OAuth diagnostic.'; cardState = 'warning'; }
        else if (data.configuration?.credential_status !== 'CONFIGURED') { label = 'Not Configured'; note = 'Credential readiness is incomplete.'; cardState = 'warning'; }
        setText('ocrSummaryAuth', label); setText('ocrSummaryAuthNote', note); setText('ocrCredentialDiagnostic', label); state('ocrAuthCard', cardState);
        setText('ocrDiagnosticStatus', diagnostic.last_status ? titleCase(diagnostic.last_status) : 'Not Checked');
        setText('ocrDiagnosticTime', timeLabel(diagnostic.last_successful || diagnostic.last_failed));
        setText('ocrAuthentication', label); setText('ocrErrorCategory', diagnostic.error_category && diagnostic.error_category !== 'NONE' ? titleCase(diagnostic.error_category) : 'None recorded');
    }
    function renderUsage(data) {
        const usage = data.usage || {}, available = usage.available === true, recorded = available && usage.record_present === true;
        const used = recorded ? Number(usage.consumed || 0) + Number(usage.reserved || 0) : null;
        const limit = recorded ? Number(usage.configured_limit) : null;
        const percentage = limit > 0 ? Math.min(100, Math.max(0, used / limit * 100)) : 0;
        const period = monthLabel(usage.month);
        setText('ocrSummaryUsage', recorded ? `${used} units` : 'Unavailable'); setText('ocrSummaryMonth', period);
        setText('ocrSummaryRemaining', recorded ? `${usage.remaining} units` : 'Unavailable'); setText('ocrSummaryQuotaNote', 'Application ceiling, not Google Cloud allowance.');
        state('ocrUsageCard', recorded ? (percentage >= 90 ? 'warning' : 'success') : ''); state('ocrQuotaCard', recorded ? (Number(usage.remaining) === 0 ? 'danger' : 'success') : '');
        badge('ocrUsageAvailability', available ? (recorded ? 'Persisted Data' : 'No Monthly Record') : 'Unavailable', recorded ? 'success' : available ? '' : 'danger');
        setText('ocrUsagePeriod', `${period} · Asia/Manila`); setText('ocrQuotaFraction', recorded ? `${used} of ${limit} units used (${percentage.toFixed(1)}%)` : 'Usage unavailable');
        setText('ocrQuotaCeiling', recorded ? `Ceiling: ${limit} units` : 'Ceiling unavailable');
        const bar = byId('ocrQuotaProgress'); if (bar) bar.style.width = `${percentage}%`;
        [['ocrConsumed',recorded?usage.consumed:null],['ocrReserved',recorded?usage.reserved:null],['ocrRemaining',recorded?usage.remaining:null],['ocrProviderAttempts',available?usage.provider_attempts:null],['ocrSuccessful',recorded?usage.successful:null],['ocrFailed',recorded?usage.failed:null],['ocrCacheHits',available?usage.cache_hits:null],['ocrStale',available?data.stale_incomplete:null],['ocrConsumedLegend',recorded?usage.consumed:null],['ocrReservedLegend',recorded?usage.reserved:null],['ocrAvailableLegend',recorded?usage.remaining:null]].forEach(([id,item]) => setText(id,item));
    }
    const modalIds = ['ocrConfirmModal', 'ocrSaveResultModal', 'ocrDiagnosticResultModal'];
    function modalIsOpen(exceptId = '') {
        return modalIds.some((id) => id !== exceptId && byId(id)?.classList.contains('show'));
    }
    function showModal(id, options = {}) {
        const element = byId(id);
        if (!element || modalIsOpen(id) || !window.bootstrap?.Modal) return false;
        window.bootstrap.Modal.getOrCreateInstance(element, options).show();
        return true;
    }
    function appendDetail(container, label, detail) {
        const row = document.createElement('div'); row.className = 'ocr-result-row';
        const name = document.createElement('strong'); name.textContent = label;
        const text = document.createElement('span'); text.textContent = value(detail);
        row.append(name, text); container.append(row);
        return row;
    }
    function setModalSummary(id, text, status, iconName) {
        const node = byId(id); if (!node) return;
        node.replaceChildren();
        const icon = document.createElement('i'); icon.className = `ti ${iconName}`; icon.setAttribute('aria-hidden', 'true');
        const label = document.createElement('span'); label.textContent = text;
        node.append(icon, label); node.dataset.state = status;
    }
    function renderSaveResult() {
        let status = root.dataset.saveResult;
        if (status === 'SAVED') {
            const project = root.dataset.savedProject || '';
            const enabled = root.dataset.savedEnabled || '';
            const quota = Number(root.dataset.savedQuota);
            const updatedAt = root.dataset.savedUpdatedAt || '';
            const evidenceValid = (project === '' ? enabled === '0' : /^[a-z][a-z0-9-]{4,28}[a-z0-9]$/.test(project))
                && root.dataset.savedMode === 'DOCUMENT_TEXT_DETECTION'
                && /^[1-9]\d{0,2}$/.test(root.dataset.savedQuota || '') && quota >= 1 && quota <= 900
                && ['0', '1'].includes(enabled)
                && updatedAt !== '' && !Number.isNaN(Date.parse(updatedAt));
            if (!evidenceValid) {
                status = 'FAILED';
                root.dataset.saveCategory = 'OCR_SAVE_EVIDENCE_INVALID';
                root.dataset.saveMessage = 'Save completion evidence was incomplete or invalid. No successful save is confirmed.';
            }
        }
        if (!status) return;
        const details = byId('ocrSaveResultDetails');
        const failure = byId('ocrSaveResultFailure');
        if (status === 'SAVED') {
            setModalSummary('ocrSaveResultSummary', 'Configuration saved successfully. Values below were read back from persisted settings.', 'success', 'ti-circle-check-filled');
            if (details) {
                details.replaceChildren();
                appendDetail(details, 'Project ID', root.dataset.savedProject);
                appendDetail(details, 'Detection Mode', root.dataset.savedMode);
                appendDetail(details, 'Monthly Quota', `${root.dataset.savedQuota} units`);
                appendDetail(details, 'OCR Processing', root.dataset.savedEnabled === '1' ? 'Enabled' : 'Disabled');
                appendDetail(details, 'Last Updated', timeLabel(root.dataset.savedUpdatedAt));
            }
            if (failure) failure.hidden = true;
        } else if (status === 'FAILED') {
            setModalSummary('ocrSaveResultSummary', 'Save Failed. No successful save was confirmed.', 'danger', 'ti-alert-circle-filled');
            if (details) details.replaceChildren();
            if (failure) {
                failure.hidden = false; failure.replaceChildren();
                const icon = document.createElement('i'); icon.className = 'ti ti-alert-triangle'; icon.setAttribute('aria-hidden', 'true');
                const message = document.createElement('span');
                const category = /^[A-Z0-9_]{1,64}$/.test(root.dataset.saveCategory || '') ? root.dataset.saveCategory : 'OCR_CONFIG_SAVE_FAILED';
                message.textContent = `${category.replaceAll('_', ' ')}: ${root.dataset.saveMessage || 'Review the configuration and retry.'}`;
                failure.append(icon, message);
            }
        }
        if (!showModal('ocrSaveResultModal')) {
            const fallback = status === 'SAVED' ? 'Configuration saved successfully.' : (root.dataset.saveMessage || 'Configuration save failed.');
            setText('ocrStatusMessage', fallback);
        }
    }
    let lastDiagnosticNotice = '';
    async function refresh() {
        try {
            const response = await fetch(root.dataset.statusUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const payload = await response.json();
            if (!response.ok || !payload.ok) throw new Error('OCR_STATUS_UNAVAILABLE');
            const data = payload.data || {};
            renderConfiguration(data); renderReadiness(data); renderDiagnostic(data); renderUsage(data);
            renderRows('ocrLifecycleRows', data.lifecycle_states, 'lifecycle_state');
            renderRows('ocrFailureRows', data.failure_categories, 'category');
            return true;
        } catch (error) {
            badge('ocrUsageAvailability', 'Unavailable', 'danger');
            setText('ocrStatusMessage', lastDiagnosticNotice ? `${lastDiagnosticNotice} Status refresh also failed.` : 'OCR status is temporarily unavailable.');
            return false;
        }
    }
    const diagnosticForm = byId('ocrDiagnosticForm');
    let diagnosticRunning = false;
    let recordedReference = '';
    function setDiagnosticLoading() {
        setModalSummary('ocrDiagnosticModalSummary', 'Running non-billable configuration and OAuth checks…', 'pending', 'ti-clock');
        byId('ocrDiagnosticLoading').hidden = false;
        byId('ocrDiagnosticModalDetails').hidden = true;
        byId('ocrDiagnosticTransportError').hidden = true;
        byId('ocrCopyDiagnosticReference').hidden = true;
        recordedReference = '';
        byId('ocrDiagnosticClose').disabled = true;
    }
    function renderDiagnosticResult(payload, submittedCorrelationId) {
        const diagnostic = payload.diagnostic || {};
        const category = typeof diagnostic.error_category === 'string' && /^[A-Z0-9_]{1,64}$/.test(diagnostic.error_category) ? diagnostic.error_category : 'UNCLASSIFIED';
        const timestamp = typeof diagnostic.checked_at === 'string' && !Number.isNaN(Date.parse(diagnostic.checked_at)) ? timeLabel(diagnostic.checked_at) : 'Unavailable';
        const correlation = typeof payload.correlation_id === 'string' ? payload.correlation_id : '';
        const validUuid = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(correlation);
        const isRecorded = payload.ok === true && payload.recorded === true && validUuid && correlation === submittedCorrelationId;
        const auth = isRecorded && ['VERIFIED', 'FAILED', 'UNVERIFIED'].includes(diagnostic.authentication) ? diagnostic.authentication : 'UNVERIFIED';
        const details = byId('ocrDiagnosticModalDetails'); details.replaceChildren();
        const authRow = appendDetail(details, 'Authentication Result', auth);
        authRow.dataset.state = auth === 'VERIFIED' ? 'success' : auth === 'FAILED' ? 'danger' : 'warning';
        appendDetail(details, 'Safe Error Category', category.replaceAll('_', ' '));
        appendDetail(details, 'Diagnostic Timestamp', timestamp);
        appendDetail(details, 'Credential Configuration', ['CONFIGURED', 'NOT_CONFIGURED'].includes(payload.credential_configuration) ? payload.credential_configuration.replaceAll('_', ' ') : 'UNVERIFIED');
        appendDetail(details, 'Provider Capability', diagnostic.provider_capability === 'VERIFIED' ? 'VERIFIED' : 'UNVERIFIED');
        appendDetail(details, 'Actual OCR Processing', diagnostic.actual_ocr_processing === 'VERIFIED' ? 'VERIFIED' : 'UNVERIFIED');
        if (isRecorded) {
            appendDetail(details, 'Recorded Correlation Reference', correlation);
            recordedReference = correlation;
            byId('ocrCopyDiagnosticReference').hidden = false;
        }
        byId('ocrDiagnosticLoading').hidden = true;
        details.hidden = false;
        byId('ocrDiagnosticTransportError').hidden = true;
        byId('ocrDiagnosticClose').disabled = false;
        setModalSummary('ocrDiagnosticModalSummary', isRecorded
            ? (auth === 'VERIFIED' ? 'Authentication diagnostic recorded: VERIFIED.' : `Authentication diagnostic recorded: ${auth}.`)
            : 'Diagnostic result could not be confirmed as recorded. No correlation reference is available.',
            isRecorded ? (auth === 'VERIFIED' ? 'success' : auth === 'FAILED' ? 'danger' : 'warning') : 'warning',
            isRecorded && auth === 'VERIFIED' ? 'ti-circle-check-filled' : isRecorded && auth === 'FAILED' ? 'ti-circle-x-filled' : 'ti-alert-triangle');
        lastDiagnosticNotice = isRecorded ? `Authentication diagnostic recorded: ${auth}.` : '';
    }
    const requestErrors = {
        AUTHENTICATION_REQUIRED: 'Your session has expired. Sign in again, then retry.',
        ACTOR_SESSION_STALE: 'Your MIS Admin access changed. Refresh the page and retry.',
        CSRF_INVALID: 'The request could not be verified. Refresh the page and retry.',
        DIAGNOSTIC_REQUEST_INVALID: 'The diagnostic request was invalid. Refresh the page and retry.',
        NOT_AUTHORIZED: 'You are not authorized to run this diagnostic.',
        OCR_DIAGNOSTIC_UNAVAILABLE: 'The diagnostic could not be recorded. Retry after checking the service.',
    };
    function showDiagnosticRequestFailure(category, message) {
        const safeCategory = typeof category === 'string' && /^[A-Z0-9_]{1,64}$/.test(category) ? category : 'TRANSPORT_ERROR';
        const safeMessage = message || requestErrors[safeCategory] || 'No diagnostic completion was confirmed. Check your connection and retry.';
        byId('ocrDiagnosticLoading').hidden = true;
        const details = byId('ocrDiagnosticModalDetails'); details.replaceChildren();
        appendDetail(details, 'Authentication Result', 'UNVERIFIED');
        appendDetail(details, 'Safe Error Category', safeCategory.replaceAll('_', ' '));
        appendDetail(details, 'Diagnostic Timestamp', 'Not recorded');
        appendDetail(details, 'Credential Configuration', 'UNVERIFIED');
        appendDetail(details, 'Provider Capability', 'UNVERIFIED');
        appendDetail(details, 'Actual OCR Processing', 'UNVERIFIED');
        details.hidden = false;
        const error = byId('ocrDiagnosticTransportError'); error.hidden = false; error.replaceChildren();
        const icon = document.createElement('i'); icon.className = 'ti ti-alert-triangle'; icon.setAttribute('aria-hidden', 'true');
        const text = document.createElement('span'); text.textContent = `${safeCategory.replaceAll('_', ' ')}: ${safeMessage}`;
        error.append(icon, text);
        byId('ocrCopyDiagnosticReference').hidden = true;
        byId('ocrDiagnosticClose').disabled = false;
        setModalSummary('ocrDiagnosticModalSummary', 'Request not recorded. Authentication result is UNVERIFIED.', 'danger', 'ti-alert-circle-filled');
        lastDiagnosticNotice = '';
    }
    async function runDiagnostic() {
        const button = byId('ocrRunDiagnostic');
        if (!diagnosticForm || !button || diagnosticRunning || modalIsOpen()) return;
        diagnosticRunning = true; button.disabled = true;
        const saveButton = byId('ocrSaveButton'); if (saveButton) saveButton.disabled = true;
        const modalShown = showModal('ocrDiagnosticResultModal', { backdrop: 'static', keyboard: false });
        if (modalShown) setDiagnosticLoading();
        lastDiagnosticNotice = '';
        try {
            const correlationId = crypto.randomUUID();
            diagnosticForm.querySelector('[name="correlation_id"]').value = correlationId;
            const response = await fetch(root.dataset.diagnosticUrl, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: new FormData(diagnosticForm) });
            let payload;
            try { payload = await response.json(); }
            catch (error) { showDiagnosticRequestFailure('INVALID_RESPONSE', 'The server response could not be verified. No diagnostic reference is available.'); return; }
            if (!response.ok || payload.ok !== true || payload.recorded !== true) {
                const category = payload.error || (response.status === 403 ? 'NOT_AUTHORIZED' : 'REQUEST_FAILED');
                showDiagnosticRequestFailure(category, requestErrors[category] || 'The request did not produce a recorded diagnostic.');
                return;
            }
            renderDiagnosticResult(payload, correlationId);
            await refresh();
        } catch (error) {
            showDiagnosticRequestFailure('TRANSPORT_ERROR', 'The server could not be reached. No diagnostic completion or reference was confirmed.');
        } finally {
            diagnosticRunning = false; button.disabled = false;
            if (saveButton) saveButton.disabled = false;
            byId('ocrDiagnosticClose').disabled = false;
        }
    }
    byId('ocrRunDiagnostic')?.addEventListener('click', runDiagnostic);
    byId('ocrCopyDiagnosticReference')?.addEventListener('click', async (event) => {
        const button = event.currentTarget;
        if (!recordedReference) return;
        try { await navigator.clipboard.writeText(recordedReference); button.textContent = 'Copied'; }
        catch (error) { button.textContent = 'Copy unavailable'; }
    });

    const configForm = byId('ocrConfigurationForm');
    const saveButton = byId('ocrSaveButton');
    let saveModal = null; let saveSubmitting = false;
    function normalizedProject(input) { return (input || '').trim().toLowerCase(); }
    function normalizedLimit(input) {
        const raw = String(input ?? '').trim();
        return /^\d+$/.test(raw) ? String(Number(raw)) : raw;
    }
    function configurationChanges() {
        const rows = [
            { label: 'Google Cloud Project ID', old: configForm.dataset.originalProject || '', next: normalizedProject(byId('projectId')?.value), display: (v) => v || 'Not set' },
            { label: 'Detection Mode', old: (configForm.dataset.originalMode || '').toUpperCase(), next: (byId('ocrMode')?.value || '').toUpperCase(), display: (v) => v || 'Not set' },
            { label: 'Monthly Application Quota', old: normalizedLimit(configForm.dataset.originalLimit), next: normalizedLimit(byId('monthlyLimit')?.value), display: (v) => v ? `${v} units` : 'Not set' },
            { label: 'OCR Processing', old: configForm.dataset.originalEnabled === '1' ? '1' : '0', next: byId('ocrEnabled')?.checked ? '1' : '0', display: (v) => v === '1' ? 'Enabled' : 'Disabled' },
        ];
        return rows.filter((row) => row.old !== row.next).map((row) => ({ ...row, oldDisplay: row.display(row.old), newDisplay: row.display(row.next) }));
    }
    function openConfirmation(changes) {
        const rows = byId('ocrChangeRows'); rows.replaceChildren();
        changes.forEach((change) => {
            const row = document.createElement('div'); row.className = 'ocr-change-row';
            [change.label, change.oldDisplay, change.newDisplay].forEach((entry, index) => {
                const cell = document.createElement(index === 0 ? 'strong' : 'span'); cell.textContent = entry; row.append(cell);
            });
            rows.append(row);
        });
        const enabledChange = changes.find((change) => change.label === 'OCR Processing');
        setText('ocrChangeEffect', enabledChange
            ? (enabledChange.next === '1'
                ? 'Enabling OCR allows authorized receipt scans to call Google Vision and consume the configured application quota.'
                : 'Disabling OCR blocks new receipt scans from invoking the OCR parser.')
            : 'Only the listed saved settings will change. This does not verify OAuth or perform OCR processing.');
        if (window.bootstrap?.Modal) {
            saveModal = window.bootstrap.Modal.getOrCreateInstance(byId('ocrConfirmModal'));
            saveModal.show();
            return true;
        }
        return false;
    }
    if (configForm) configForm.addEventListener('submit', (event) => {
        if (modalIsOpen('ocrConfirmModal')) { event.preventDefault(); return; }
        if (diagnosticRunning || saveSubmitting) { event.preventDefault(); return; }
        if (configForm.dataset.confirmed !== '1') {
            const changes = configurationChanges();
            if (!changes.length) {
                event.preventDefault();
                setText('ocrStatusMessage', 'No configuration changes to save.');
                saveButton?.focus();
                return;
            }
            if (changes.length) {
                event.preventDefault();
                if (!openConfirmation(changes)) {
                    const summary = changes.map((change) => `${change.label}: ${change.oldDisplay} → ${change.newDisplay}`).join('\n');
                    if (!window.confirm(`Review these changes before saving:\n${summary}`)) return;
                    configForm.dataset.confirmed = '1'; configForm.requestSubmit(saveButton);
                }
                return;
            }
        }
        saveSubmitting = true;
        if (saveButton) { saveButton.disabled = true; saveButton.setAttribute('aria-busy', 'true'); }
    });
    byId('ocrConfirmSave')?.addEventListener('click', () => {
        if (!configForm || saveSubmitting) return;
        configForm.dataset.confirmed = '1';
        saveModal?.hide();
        configForm.requestSubmit(saveButton);
    });
    byId('ocrDiagnosticResultModal')?.addEventListener('hidden.bs.modal', () => {
        const button = byId('ocrRunDiagnostic'); if (button && !diagnosticRunning) button.focus();
    });
    byId('ocrConfirmModal')?.addEventListener('hidden.bs.modal', () => {
        if (!saveSubmitting) byId('ocrSaveButton')?.focus();
    });
    byId('ocrSaveResultModal')?.addEventListener('hidden.bs.modal', () => byId('ocrSaveButton')?.focus());
    renderSaveResult();
    refresh();
})();
