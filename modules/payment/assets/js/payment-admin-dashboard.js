(() => {
  'use strict';
  const byId = id => document.getElementById(id);
  if (!byId('misOverview')) return;

  const links = window.MIS_OVERVIEW_LINKS || {};
  let requestInFlight = false;
  let paymongoStatus = null;
  let latestOverview = null;
  let latestSecurity = null;
  let paymongoStatusInFlight = false;
  let lastPaymongoCheck = 0;
  let lastDashboardLoad = 0;
  let degradedNotified = false;

  const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[char]));
  const number = value => Number.isFinite(Number(value)) ? Number(value).toLocaleString() : '—';
  const titleCase = value => String(value || '').toLowerCase().replace(/(^|[_\s-])\w/g, part => part.toUpperCase()).replaceAll('_', ' ');

  function statusPill(label, tone = 'neutral') {
    return '<span class="mis-dashboard-status is-' + tone + '"><span></span>' + esc(label) + '</span>';
  }

  function setLoading() {
    byId('roleCounts').textContent = 'Loading role counts…';
    byId('securitySummary').textContent = 'Loading account security…';
    byId('adminKpis').innerHTML = Array.from({length: 4}, () =>
      '<div class="mis-dashboard-kpi is-loading"><span></span><span></span><span></span></div>').join('');
    byId('integrationHealth').innerHTML = '<div class="mis-dashboard-state"><i class="ti ti-loader-2"></i>Loading integration configuration…</div>';
    byId('recentSecurityEvents').innerHTML = '<div class="mis-dashboard-state"><i class="ti ti-loader-2"></i>Loading security events…</div>';
  }

  function kpiCard({label, value, detail, description, icon, tone, status, href, progress}) {
    return '<article class="mis-dashboard-kpi is-' + tone + '">' +
      '<div class="mis-dashboard-kpi-top"><span>' + esc(label) + '</span><span class="mis-dashboard-kpi-icon"><i class="ti ' + esc(icon) + '" aria-hidden="true"></i></span></div>' +
      '<div class="mis-dashboard-kpi-value">' + esc(value) + (detail ? '<small>' + esc(detail) + '</small>' : '') + '</div>' +
      (progress === undefined ? '' : '<div class="mis-personnel-progress" role="progressbar" aria-label="Active personnel" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + progress + '"><span style="width:' + progress + '%"></span></div>') +
      '<p>' + esc(description) + '</p><div class="mis-dashboard-kpi-footer">' + status +
      (href ? '<a href="' + esc(href) + '" aria-label="View ' + esc(label) + ' details"><i class="ti ti-arrow-up-right"></i></a>' : '') + '</div></article>';
  }

  function renderKpis(overview, security) {
    const accounts = overview.accounts;
    const summary = security?.summary || null;
    const failedSignIns = summary ? Number(summary.recent_failed_sign_ins_24h || 0) : null;
    const recentLockouts = summary ? Number(summary.recent_lockouts_24h || 0) : null;
    const alertCount = summary ? failedSignIns + recentLockouts : null;
    const ocr = overview.ocr;
    const paymongo = overview.paymongo;
    const ocrReadiness = ocr?.readiness?.state || 'UNAVAILABLE';
    const ocrState = titleCase(ocrReadiness);
    const paymongoConfigured = !!(paymongo && paymongo.api_credentials && paymongo.webhook_secret);
    const paymongoState = paymongoStatus?.unavailable ? 'Status Unavailable' : (paymongoStatus?.gateway?.status || (!paymongo ? 'Unavailable' : (paymongoConfigured ? 'Checking' : 'Not Configured')));
    const paymongoReady = ['LIVE READY', 'TEST READY'].includes(paymongoState);
    const roles = accounts?.by_role;
    const roleDescription = roles
      ? 'Manager ' + number(roles.accounting_manager) + ' · Admin ' + number(roles.accounting_admin) + ' · Officer ' + number(roles.accounting_officer) + ' · Cashier ' + number(roles.cashier)
      : 'Role breakdown unavailable.';
    byId('roleCounts').innerHTML = roles ? Object.entries(roles).map(([role, count]) =>
      '<span class="mis-dashboard-role-count"><strong>' + esc(titleCase(role)) + '</strong><span>' + esc(number(count)) + '</span></span>').join('') : 'Role counts unavailable.';
    byId('securitySummary').textContent = accounts ? 'Total: ' + number(accounts.total) + ' · Active: ' + number(accounts.active) + ' · Inactive: ' + number(accounts.inactive) + ' · Temporarily locked: ' + number(accounts.locked) + ' · Current failed attempts: ' + number(accounts.failed_attempts) : 'Account security summary unavailable.';

    byId('adminKpis').innerHTML = [
      kpiCard({
        label: 'Active Personnel', value: accounts ? number(accounts.active) : 'Unavailable',
        detail: accounts ? 'of ' + number(accounts.total) + ' accounts' : '', description: roleDescription,
        progress: accounts ? Math.max(0, Math.min(100, accounts.total > 0 ? Math.round(accounts.active / accounts.total * 100) : 0)) : undefined,
        icon: 'ti-id-badge-2', tone: 'primary',
        status: statusPill(!accounts ? 'Unavailable' : Number(accounts.active) > 0 ? 'Operational' : 'No active accounts', accounts && Number(accounts.active) > 0 ? 'success' : 'neutral'),
        href: links.users
      }),
      kpiCard({
        label: 'Security Alerts', value: alertCount === null ? 'Unavailable' : number(alertCount),
        detail: alertCount === null ? '' : alertCount === 1 ? 'event in 24h' : 'events in 24h',
        description: alertCount === null ? 'Security monitoring data is unavailable.' : `${number(failedSignIns)} failed sign-ins · ${number(recentLockouts)} lockouts.`,
        icon: 'ti-shield-exclamation', tone: alertCount > 0 ? 'danger' : 'success',
        status: statusPill(alertCount === null ? 'Unavailable' : alertCount > 0 ? 'Needs attention' : 'No recent alerts', alertCount === null ? 'neutral' : alertCount > 0 ? 'danger' : 'success'),
        href: links.security
      }),
      kpiCard({
        label: 'Google OCR', value: ocrState, detail: '', description: 'Verified OCR readiness; OAuth alone does not mean processing is ready.',
        icon: 'ti-scan', tone: ocrReadiness === 'READY' ? 'success' : ocrReadiness === 'BLOCKED' || ocrReadiness === 'DEGRADED' ? 'danger' : 'neutral',
        status: statusPill(ocrReadiness === 'READY' ? 'Ready' : ocr?.enabled ? 'Pending verification' : 'Disabled', ocrReadiness === 'READY' ? 'success' : ocrReadiness === 'BLOCKED' ? 'danger' : 'neutral'),
        href: links.ocr
      }),
      kpiCard({
        label: 'PayMongo QR Ph', value: paymongoState, detail: paymongo?.environment ? titleCase(paymongo.environment) + ' mode' : '',
        description: paymongoStatus?.gateway?.message || 'QR Ph integration status.', icon: 'ti-qrcode', tone: paymongoReady ? 'success' : paymongoStatus ? 'warning' : 'neutral',
        status: statusPill(paymongoStatus?.unavailable ? 'Check unavailable' : paymongoStatus ? (paymongoReady ? 'Connected' : 'Needs attention') : (paymongoConfigured ? 'Checking' : 'Not configured'), paymongoReady ? 'success' : paymongoStatus && !paymongoStatus.unavailable ? 'warning' : 'neutral'),
        href: links.paymongo
      })
    ].join('');
  }

  function step(label, detail, state) {
    const icon = state === 'ok' ? 'ti-circle-check-filled' : state === 'error' ? 'ti-alert-circle-filled' : 'ti-circle';
    return '<div class="mis-integration-step is-' + state + '"><i class="ti ' + icon + '" aria-hidden="true"></i><div><strong>' +
      esc(label) + '</strong><span>' + esc(detail) + '</span></div></div>';
  }

  function integrationCard(title, icon, badge, tone, steps) {
    return '<article class="mis-integration-card"><div class="mis-integration-title"><div><i class="ti ' + esc(icon) +
      '" aria-hidden="true"></i><strong>' + esc(title) + '</strong></div>' + statusPill(badge, tone) +
      '</div><div class="mis-integration-steps">' + steps.join('') + '</div></article>';
  }

  function renderIntegrations(data) {
    const paymongo = data.paymongo;
    const ocr = data.ocr;
    const payConfigured = !!(paymongo && paymongo.api_credentials && paymongo.webhook_secret);
    const providerVerified = !!paymongoStatus && !paymongoStatus.unavailable;
    const apiConnected = !!paymongoStatus?.api?.connected;
    const webhookReady = paymongoStatus?.webhook?.status === 'ready';
    const verification = paymongoStatus?.verification || {};
    const ready = ['LIVE READY', 'TEST READY'].includes(paymongoStatus?.gateway?.status);
    const paymongoBadge = !payConfigured ? 'Incomplete' : !paymongoStatus ? 'Checking' : paymongoStatus.unavailable ? 'Unavailable' : ready ? 'Ready' : 'Needs attention';
    const paymongoTone = !payConfigured ? 'warning' : !paymongoStatus || paymongoStatus.unavailable ? 'neutral' : ready ? 'success' : 'danger';
    const readiness = ocr?.readiness || {};
    const readinessState = readiness.state || 'UNAVAILABLE';
    const readinessSteps = Array.isArray(readiness.steps) ? readiness.steps.map(item =>
      step(item.label || 'OCR readiness', item.detail || 'Status unavailable.', item.state === 'verified' ? 'ok' : item.state === 'blocked' ? 'error' : 'pending')) : [];
    byId('integrationHealth').innerHTML =
      integrationCard('PayMongo QR Ph', 'ti-qrcode', paymongoBadge, paymongoTone, [
        step('Configuration', paymongo?.environment ? titleCase(paymongo.environment) + ' mode saved' : 'Environment unavailable', paymongo?.environment ? 'ok' : 'pending'),
        step('API credentials', paymongo?.api_credentials ? 'Protected credential present' : 'Credential missing', paymongo?.api_credentials ? 'ok' : 'error'),
        step('Webhook secret', paymongo?.webhook_secret ? 'Protected secret present' : 'Secret missing', paymongo?.webhook_secret ? 'ok' : 'error'),
        step('Provider connectivity', !paymongoStatus ? 'Checking provider status…' : paymongoStatus.unavailable ? 'Status check unavailable; open PayMongo Integration to retry.' : apiConnected ? (paymongoStatus.api.message || 'PayMongo API connected.') : (paymongoStatus.api.message || 'PayMongo API connection failed.'), !providerVerified ? 'pending' : apiConnected ? 'ok' : 'error'),
        step('Webhook status', !paymongoStatus ? 'Waiting for provider check.' : paymongoStatus.unavailable ? 'Could not verify current webhook status.' : (paymongoStatus.webhook.message || paymongoStatus.webhook.status), !providerVerified ? 'pending' : webhookReady ? 'ok' : 'error'),
        step('Provider verification freshness', !verification.checked_at ? 'No provider verification recorded.' : `${verification.status === 'FAILED' ? 'Latest check failed; ' : ''}checked ${number(Math.floor(Number(verification.age_seconds || 0) / 60))} min ago via ${titleCase(verification.source || 'unknown')}${verification.stale ? ' · stale (>5 min)' : ''}`, !verification.checked_at ? 'pending' : verification.stale || verification.status === 'FAILED' ? 'error' : 'ok')
      ]) +
      integrationCard('Google OCR', 'ti-scan', readinessState === 'READY' ? 'Ready' : titleCase(readinessState),
        readinessState === 'READY' ? 'success' : readinessState === 'BLOCKED' || readinessState === 'DEGRADED' ? 'danger' : 'warning', readinessSteps);
  }

  function eventIcon(type) {
    const map = {LOGIN_FAILED: 'ti-login-2', ACCOUNT_LOCKED: 'ti-lock', PAYMENT_USER_UNLOCKED: 'ti-lock-open',
      PAYMENT_USER_PASSWORD_RESET: 'ti-key', PAYMENT_USER_DEACTIVATED: 'ti-user-off',
      PAYMENT_USER_ACTIVATED: 'ti-user-check', PAYMENT_USER_ROLE_CHANGED: 'ti-user-cog'};
    return map[type] || 'ti-shield';
  }

  function formatDate(value) {
    if (!value) return 'Time unavailable';
    const date = new Date(String(value).replace(' ', 'T') + '+08:00');
    return Number.isNaN(date.getTime()) ? 'Time unavailable' : date.toLocaleString('en-PH', {
      month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit'
    });
  }

  function renderSecurity(security) {
    const target = byId('recentSecurityEvents');
    if (!security) {
      target.innerHTML = '<div class="mis-dashboard-state is-warning"><i class="ti ti-shield-off"></i>Security events are unavailable or not authorized.</div>';
      return;
    }
    const items = (security.events?.items || []).slice(0, 5);
    if (!items.length) {
      target.innerHTML = '<div class="mis-dashboard-state"><i class="ti ti-shield-check"></i>No recent Payment personnel security events.</div>';
      return;
    }
    target.innerHTML = items.map(item => '<div class="mis-security-event"><span class="mis-security-event-icon"><i class="ti ' +
      eventIcon(item.event_type) + '" aria-hidden="true"></i></span><div class="mis-security-event-copy"><strong>' +
      esc(item.event) + '</strong><span>' + esc(item.target || item.actor || 'Payment personnel') + ' · ' +
      esc(formatDate(item.created_at)) + '</span></div><div class="mis-security-event-meta">' +
      '<span class="mis-event-severity is-' + esc(item.severity || 'info') + '">' + esc(titleCase(item.severity || 'info')) +
      '</span><small>' + esc(titleCase(item.result || 'unknown')) + '</small></div></div>').join('');
  }

  async function fetchJson(url) {
    const response = await fetch(url, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}});
    const body = await response.json();
    if (!response.ok || !body.ok) throw new Error(body.message || 'Unavailable');
    return body.data || body;
  }

  async function refreshPaymongoStatus(force = false) {
    if (paymongoStatusInFlight || !window.MIS_PAYMONGO_STATUS_API || (document.visibilityState !== 'visible' && !force)) return;
    paymongoStatusInFlight = true;
    try {
      const query = new URLSearchParams({provider_check: '1'});
      if (force) query.set('force', '1');
      const response = await fetch(window.MIS_PAYMONGO_STATUS_API + '?' + query.toString(), {
        credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}
      });
      const body = await response.json();
      if (!response.ok || body.error || !body.gateway || !body.api || !body.webhook) {
        throw new Error(body.message || body.error || 'PayMongo status unavailable');
      }
      paymongoStatus = body;
      if (latestOverview) {
        renderKpis(latestOverview, latestSecurity);
        renderIntegrations(latestOverview);
      }
    } catch (error) {
      paymongoStatus = {unavailable: true};
      if (latestOverview) {
        renderKpis(latestOverview, latestSecurity);
        renderIntegrations(latestOverview);
      }
    } finally {
      lastPaymongoCheck = Date.now();
      paymongoStatusInFlight = false;
    }
  }

  async function load(initial = false) {
    if (requestInFlight) return;
    requestInFlight = true;
    lastDashboardLoad = Date.now();
    if (initial) setLoading();

    try {
      const [overviewResult, securityResult] = await Promise.allSettled([
        fetchJson(window.MIS_OVERVIEW_API),
        fetchJson(window.MIS_SECURITY_API + '?page_size=25&event_page=1')
      ]);

      if (overviewResult.status === 'rejected') {
        if (initial) {
          degradedNotified = true;
          window.smsPopup?.notify({type: 'error', title: 'Dashboard unavailable', message: 'The dashboard data could not be loaded. Automatic retry continues.'});
          byId('adminKpis').innerHTML = '<div class="mis-dashboard-state is-error">Dashboard summary unavailable.</div>';
          byId('integrationHealth').innerHTML = '<div class="mis-dashboard-state is-error">Integration configuration unavailable.</div>';
          byId('roleCounts').textContent = 'Role counts unavailable.';
          byId('securitySummary').textContent = 'Account security summary unavailable.';
          renderSecurity(securityResult.status === 'fulfilled' ? securityResult.value : null);
        } else if (!degradedNotified) {
          degradedNotified = true;
          window.smsPopup?.notify({type: 'warning', title: 'Live update paused', message: 'Showing the last loaded data while automatic retry continues.'});
        }
        return;
      }

      const overview = overviewResult.value;
      latestOverview = overview;
      const security = securityResult.status === 'fulfilled' ? securityResult.value : null;
      latestSecurity = security;
      renderKpis(overview, security);
      renderIntegrations(overview);
      renderSecurity(security);
      const partial = Object.values(overview.section_status || {}).includes('error') || !security;
      if (partial && !degradedNotified) {
        degradedNotified = true;
        window.smsPopup?.notify({type: 'warning', title: 'Partial dashboard data', message: 'Some sections are temporarily unavailable. Automatic retry continues.'});
      } else if (!partial) {
        degradedNotified = false;
      }
    } finally {
      requestInFlight = false;
    }
  }

  load(true);
  refreshPaymongoStatus();
  window.setInterval(() => {
    if (document.visibilityState === 'visible' && Date.now() - lastPaymongoCheck >= 300000) refreshPaymongoStatus();
  }, 30000);
  window.setInterval(() => {
    if (document.visibilityState === 'visible' && Date.now() - lastDashboardLoad >= 30000) load();
  }, 30000);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      if (Date.now() - lastDashboardLoad >= 30000) load();
      if (Date.now() - lastPaymongoCheck >= 300000) refreshPaymongoStatus();
    }
  });
})();
