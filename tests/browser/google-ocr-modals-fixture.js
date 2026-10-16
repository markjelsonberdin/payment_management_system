/* Development-only browser fixture. Every request is answered here; network is also CSP-blocked. */
(() => {
  'use strict';
  const root = document.getElementById('ocrAdminApp');
  const statusNode = document.getElementById('fixtureStatus');
  const query = new URLSearchParams(window.location.search);
  const knownSaveScenarios = ['success', 'validation', 'failure', 'missing', 'invalid'];
  const saveScenario = knownSaveScenarios.includes(query.get('save')) ? query.get('save') : '';
  const persistedFixture = {
    project: 'sms2-component-test', mode: 'DOCUMENT_TEXT_DETECTION', quota: '900', enabled: '0', updated: '2026-10-14T09:30:00+08:00'
  };
  if (saveScenario === 'success') {
    try {
      const stored = JSON.parse(sessionStorage.getItem('ocr-fixture-last-saved') || 'null');
      if (stored && typeof stored === 'object') Object.assign(persistedFixture, stored);
    } catch (_) { /* Ignore malformed local fixture state and use the safe default. */ }
  }

  if (saveScenario) {
    root.dataset.saveResult = ['validation', 'failure'].includes(saveScenario) ? 'FAILED' : 'SAVED';
    root.dataset.saveCategory = saveScenario === 'validation' ? 'OCR_LIMIT_INVALID' : 'OCR_CONFIG_SAVE_FAILED';
    root.dataset.saveMessage = saveScenario === 'validation' ? 'Set a monthly OCR limit from 1 through 900.' : 'The configuration could not be saved.';
    root.dataset.savedProject = persistedFixture.project;
    root.dataset.savedMode = persistedFixture.mode;
    root.dataset.savedQuota = persistedFixture.quota;
    root.dataset.savedEnabled = persistedFixture.enabled;
    root.dataset.savedUpdatedAt = persistedFixture.updated;
    if (saveScenario === 'missing') {
      root.dataset.savedMode = '';
      root.dataset.savedQuota = '';
      root.dataset.savedUpdatedAt = '';
    } else if (saveScenario === 'invalid') {
      root.dataset.savedQuota = '9000';
      root.dataset.savedUpdatedAt = 'not-a-timestamp';
    }
  }

  const counters = { status: 0, diagnostic: 0, save: Number(sessionStorage.getItem('ocr-fixture-save-count') || 0), blocked: 0 };
  const modalEvents = { showCalls: 0, lastShow: 'none', state: 'idle' };
  let lastUiError = '';
  let recordedDiagnosticCount = 0;
  let diagnosticRefreshFailure = false;
  const statusPayload = {
    ok: true,
    data: {
      configuration: { enabled: false, project_id: 'sms2-component-test', mode: 'DOCUMENT_TEXT_DETECTION', monthly_limit: 900, project_matches: true, mode_valid: true, credential_status: 'CONFIGURED' },
      readiness: { state: 'PENDING', steps: [
        { state: 'verified', label: 'Fixture configuration', detail: 'Mock configuration fields only.' },
        { state: 'pending', label: 'Provider authentication', detail: 'Not requested until the diagnostic button is used.' },
        { state: 'pending', label: 'Live OCR processing', detail: 'Not tested by this component fixture.' }
      ] },
      diagnostic: {},
      usage: { available: true, record_present: true, month: '2026-10-01', consumed: 0, reserved: 0, remaining: 900, configured_limit: 900, provider_attempts: 0, successful: 0, failed: 0, cache_hits: 0 },
      lifecycle_states: [], failure_categories: [], stale_incomplete: 0
    }
  };

  function updateFixtureStatus(extra = '') {
    const activeId = document.activeElement?.id || document.activeElement?.tagName || 'unknown';
    const visibleModals = [...document.querySelectorAll('.modal.show')].map((modal) => modal.id).join(',') || 'none';
    const overflow = document.documentElement.scrollWidth > document.documentElement.clientWidth;
    statusNode.textContent = `Mock-only calls — status: ${counters.status}; diagnostic: ${counters.diagnostic}; simulated save submits: ${counters.save}; blocked/unexpected: ${counters.blocked}; completion=${root.dataset.saveResult || 'none'}; bootstrap=${Boolean(window.bootstrap?.Modal)}; modal show calls=${modalEvents.showCalls}; last modal=${modalEvents.lastShow}; modal state=${modalEvents.state}; open modal=${visibleModals}; focus=${activeId}; horizontal overflow=${overflow}; app error=${lastUiError || 'none'}.${extra ? ` ${extra}` : ''}`;
  }

  function result(payload, status = 200) {
    return { ok: status >= 200 && status < 300, status, json: async () => payload };
  }

  const diagnosticScenarios = {
    VERIFIED: { authentication: 'VERIFIED', error_category: 'NONE' },
    CONFIGURATION_MISMATCH: { authentication: 'UNVERIFIED', error_category: 'CONFIGURATION_MISMATCH' },
    AUTHENTICATION_REJECTED: { authentication: 'FAILED', error_category: 'AUTHENTICATION_REJECTED' },
    TLS_CA_ERROR: { authentication: 'FAILED', error_category: 'TLS_CA_ERROR' },
    NETWORK_ERROR: { authentication: 'FAILED', error_category: 'NETWORK_ERROR' },
    TIMEOUT: { authentication: 'FAILED', error_category: 'TIMEOUT' },
    OAUTH_ENDPOINT_ERROR: { authentication: 'FAILED', error_category: 'OAUTH_ENDPOINT_ERROR' }
  };

  // Hard-deny all requests except the two fixture-only pseudo-URLs.
  window.fetch = async (input, init = {}) => {
    const url = String(input);
    if (url === 'fixture:status') {
      counters.status += 1;
      updateFixtureStatus();
      if (diagnosticRefreshFailure && recordedDiagnosticCount > 0) return result({ ok: false, error: 'OCR_STATUS_UNAVAILABLE' }, 503);
      return result(statusPayload);
    }
    if (url === 'fixture:diagnostic') {
      counters.diagnostic += 1;
      updateFixtureStatus();
      const delay = document.getElementById('fixtureHoldDiagnostic').checked ? 10000 : 1800;
      await new Promise((resolve) => window.setTimeout(resolve, delay));
      const scenario = document.getElementById('fixtureDiagnosticScenario').value;
      if (scenario === 'TRANSPORT_ERROR') throw new Error('fixture transport failure');
      if (scenario === 'CSRF_INVALID') return result({ ok: false, error: 'CSRF_INVALID' }, 403);
      if (scenario === 'SESSION_EXPIRED') return result({ ok: false, error: 'AUTHENTICATION_REQUIRED' }, 401);
      const formData = init.body instanceof FormData ? init.body : new FormData(document.getElementById('ocrDiagnosticForm'));
      const submittedId = String(formData.get('correlation_id') || '');
      const diagnostic = diagnosticScenarios[scenario] || { authentication: 'UNVERIFIED', error_category: 'UNCLASSIFIED' };
      recordedDiagnosticCount += 1;
      statusPayload.data.diagnostic = {
        authentication_state: diagnostic.authentication,
        diagnostic_current: true,
        last_status: diagnostic.authentication === 'VERIFIED' ? 'SUCCEEDED' : 'FAILED',
        last_successful: diagnostic.authentication === 'VERIFIED' ? '2026-10-14T09:30:00+08:00' : null,
        last_failed: diagnostic.authentication === 'VERIFIED' ? null : '2026-10-14T09:30:00+08:00',
        error_category: diagnostic.error_category
      };
      const correlation = scenario === 'INVALID_REFERENCE' ? '12345678-1234-4234-8234-123456789abc' : submittedId;
      updateFixtureStatus(`last response=${diagnostic.error_category}`);
      return result({
        ok: true, recorded: true, correlation_id: correlation, credential_configuration: 'CONFIGURED',
        diagnostic: { ...diagnostic, checked_at: '2026-10-14T09:30:00+08:00', provider_capability: 'UNVERIFIED', actual_ocr_processing: 'UNVERIFIED' }
      });
    }
    counters.blocked += 1;
    updateFixtureStatus(`Blocked unexpected URL: ${url}`);
    throw new Error('Fixture denied an unexpected request.');
  };

  if (window.bootstrap?.Modal?.prototype?.show) {
    const originalShow = window.bootstrap.Modal.prototype.show;
    window.bootstrap.Modal.prototype.show = function (...args) {
      modalEvents.showCalls += 1;
      modalEvents.lastShow = this._element?.id || 'unknown';
      const response = originalShow.apply(this, args);
      modalEvents.state = `shown=${this._isShown}; transitioning=${this._isTransitioning}; class=${this._element?.className || ''}`;
      window.setTimeout(() => {
        const backdrop = document.querySelector('.modal-backdrop');
        const duration = this._element ? getComputedStyle(this._element).transitionDuration : 'n/a';
        modalEvents.state = `shown=${this._isShown}; transitioning=${this._isTransitioning}; class=${this._element?.className || ''}; backdrop=${backdrop?.className || 'none'}; duration=${duration}`;
        updateFixtureStatus();
      }, 350);
      return response;
    };
  }
  window.addEventListener('error', (event) => {
    lastUiError = 'uncaught script error';
    updateFixtureStatus();
  });

  // Safe clipboard stub records only the generated diagnostic reference.
  try {
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: async (text) => {
      window.__fixtureCopiedReference = String(text);
      document.getElementById('fixtureClipboardStatus').textContent = `Mock clipboard copied: ${String(text)}`;
    } } });
  } catch (_) { /* The UI will show its normal “Copy unavailable” fallback. */ }

  window.__ocrModalFixture = {
    counters,
    get blockedRequests() { return counters.blocked; },
    get copiedReference() { return window.__fixtureCopiedReference || ''; }
  };
  updateFixtureStatus();

  document.addEventListener('DOMContentLoaded', () => {
    const reportUiState = () => updateFixtureStatus();
    document.querySelectorAll('.modal').forEach((modal) => {
      modal.addEventListener('shown.bs.modal', reportUiState);
      modal.addEventListener('hidden.bs.modal', reportUiState);
    });
    window.setTimeout(reportUiState, 500);
    document.getElementById('fixtureFailRefresh').addEventListener('change', (event) => {
      diagnosticRefreshFailure = event.currentTarget.checked;
      updateFixtureStatus(diagnosticRefreshFailure ? 'status will fail after a recorded diagnostic' : 'status refresh succeeds');
    });
    document.getElementById('fixtureReload').addEventListener('click', () => window.location.reload());
    document.getElementById('fixturePrepareChange').addEventListener('click', () => {
      const form = document.getElementById('ocrConfigurationForm');
      const project = document.getElementById('projectId');
      const quota = document.getElementById('monthlyLimit');
      const enabled = document.getElementById('ocrEnabled');
      project.value = form.dataset.originalProject;
      quota.value = form.dataset.originalLimit;
      enabled.checked = form.dataset.originalEnabled === '1';
      switch (document.getElementById('fixtureChangeCase').value) {
        case 'project': project.value = 'sms2-component-test-updated'; break;
        case 'quota': quota.value = '450'; break;
        case 'switch': enabled.checked = true; break;
        case 'multiple': project.value = 'sms2-component-test-updated'; quota.value = '450'; break;
        default: break;
      }
      form.requestSubmit(document.getElementById('ocrSaveButton'));
    });

    const form = document.getElementById('ocrConfigurationForm');
    form.addEventListener('submit', (event) => {
      if (event.defaultPrevented) return; // The real app script owns the first confirmation submit.
      event.preventDefault();
      counters.save += 1;
      sessionStorage.setItem('ocr-fixture-save-count', String(counters.save));
      updateFixtureStatus('simulated form post intercepted locally; no application route contacted');
      const scenario = document.getElementById('fixtureSaveScenario').value;
      if (scenario === 'success') {
        const formData = new FormData(form);
        const evidence = {
          project: String(formData.get('project_id') || ''),
          mode: String(formData.get('mode') || ''),
          quota: String(formData.get('monthly_limit') || ''),
          enabled: document.getElementById('ocrEnabled').checked ? '1' : '0',
          updated: '2026-10-14T09:30:00+08:00'
        };
        sessionStorage.setItem('ocr-fixture-last-saved', JSON.stringify(evidence));
      }
      const next = new URL(window.location.href);
      next.search = `?save=${encodeURIComponent(scenario)}`;
      window.location.assign(next.href);
    });
  });
})();
