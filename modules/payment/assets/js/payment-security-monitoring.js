document.addEventListener('DOMContentLoaded', () => {
  'use strict';
  const app = document.getElementById('paymentSecurityApp');
  if (!app) return;
  const byId = id => document.getElementById(id);
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const state = {personnelPage: 1, eventPage: 1, personnelPages: 1, eventPages: 1};
  let currentPersonnel = [];
  let currentEvents = [];
  let currentAlerts = [];
  let loadInFlight = false;
  let lastLoadAt = 0;
  const eventModal = new bootstrap.Modal(byId('securityEventModal'));

  function query() {
    const params = new URLSearchParams();
    new FormData(byId('personnelFilters')).forEach((value, key) => { if (String(value).trim()) params.set(key, String(value).trim()); });
    new FormData(byId('eventFilters')).forEach((value, key) => { if (String(value).trim()) params.set(key, String(value).trim()); });
    params.set('personnel_page', String(state.personnelPage));
    params.set('event_page', String(state.eventPage));
    if (!params.has('page_size')) params.set('page_size', '25');
    return params;
  }

  function displayLabel(value) {
    return String(value ?? '').replaceAll('_', ' ').toLowerCase().replace(/\b\w/g, char => char.toUpperCase());
  }
  function badge(value, kind) {
    return `<span class="badge mis-status-badge bg-${kind}">${esc(displayLabel(value))}</span>`;
  }
  function roleLabel(role) {
    return role === 'accounting_manager' ? 'Accounting Manager' : role === 'accounting_admin' ? 'Accounting Admin' : role === 'accounting_officer' ? 'Accounting Officer' : role === 'cashier' ? 'Cashier' : role === 'mis_admin' ? 'MIS Admin' : 'Unknown';
  }
  function dateTime(value) {
    if (!value) return '—';
    const date = new Date(String(value).replace(' ', 'T') + '+08:00');
    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString('en-PH', {
      timeZone: 'Asia/Manila', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit'
    });
  }
  // The page refreshes every 30 seconds, so a continuing failure pops up once until a load succeeds.
  let noticeShown = '';
  function notice(text = '') {
    if (!text) {
      noticeShown = '';
      return;
    }
    if (text === noticeShown) return;
    noticeShown = text;
    window.smsPopup?.notify({type: 'error', message: text});
  }

  function renderPager(id, page, pages, onChange) {
    const host = byId(id);
    const link = (number, label = String(number), current = false, ariaLabel = '') =>
      current
        ? `<li class="page-item active"><span class="page-link" aria-current="page">${label}</span></li>`
        : `<li class="page-item"><a class="page-link" href="#" data-page="${number}" aria-label="${ariaLabel || `Go to page ${number}`}">${label}</a></li>`;
    const disabled = (label, aria) => `<li class="page-item disabled"><span class="page-link" aria-disabled="true" aria-label="${aria}">${label}</span></li>`;
    const previousIcon = '<i class="ti ti-chevron-left" aria-hidden="true"></i>';
    const nextIcon = '<i class="ti ti-chevron-right" aria-hidden="true"></i>';
    let html = page > 1 ? link(page - 1, previousIcon, false, 'Previous page') : disabled(previousIcon, 'Previous page');
    const start = Math.max(1, page - 2);
    const end = Math.min(pages, page + 2);
    if (start > 1) {
      html += link(1);
      if (start > 2) html += '<li class="page-item disabled" aria-hidden="true"><span class="page-link">…</span></li>';
    }
    for (let number = start; number <= end; number += 1) html += link(number, String(number), number === page);
    if (end < pages) {
      if (end < pages - 1) html += '<li class="page-item disabled" aria-hidden="true"><span class="page-link">…</span></li>';
      html += link(pages);
    }
    html += page < pages ? link(page + 1, nextIcon, false, 'Next page') : disabled(nextIcon, 'Next page');
    host.innerHTML = html;
    host.querySelectorAll('[data-page]').forEach(item => item.addEventListener('click', event => {
      event.preventDefault();
      onChange(Number(item.dataset.page));
    }));
  }

  function resultBadge(result) {
    return badge(result, result === 'SUCCESS' ? 'success' : result === 'LOCKED' ? 'danger' : result === 'RECORDED' ? 'secondary' : 'warning text-dark');
  }

  function severityBadge(value) {
    const tone = value === 'warning' ? 'warning' : value === 'danger' || value === 'critical' ? 'danger' : 'info';
    return `<span class="security-severity is-${tone}">${esc(displayLabel(value || 'info'))}</span>`;
  }

  function renderSummary(summary) {
    const cards = [
      ['Locked Accounts', summary.locked_accounts, 'danger', 'Currently locked Payment personnel.', 'ti-lock', 'Current state'],
      ['Failed Attempts', summary.accounts_with_failed_attempts, 'warning', 'Accounts with current failed counters.', 'ti-login', 'Counter state'],
      ['Disabled Accounts', summary.disabled_accounts, 'neutral', 'Administratively disabled personnel.', 'ti-user-off', 'Administrative'],
      ['Revoked Sessions', summary.recent_session_revocations, 'info', 'Persisted revocations in the last 30 days.', 'ti-logout', 'Recorded events']
    ];
    byId('securitySummaryCards').innerHTML = cards.map(([label, value, tone, description, icon, source]) =>
      `<article class="security-summary-card is-${tone}"><div class="security-summary-top"><span>${esc(label)}</span><span class="security-summary-icon"><i class="ti ${icon}" aria-hidden="true"></i></span></div>` +
      `<div class="security-summary-value">${Number(value)}<small>${Number(value) === 1 ? 'record' : 'records'}</small></div><p>${esc(description)}</p>` +
      `<div class="security-summary-footer"><span><i class="ti ti-database" aria-hidden="true"></i>${esc(source)}</span><small>Live</small></div></article>`
    ).join('');

    byId('accountSecuritySnapshot').innerHTML = [
      ['Authentication locks', summary.locked_accounts, 'ti-lock', 'danger'],
      ['Accounts with failed counters', summary.accounts_with_failed_attempts, 'ti-alert-triangle', 'warning'],
      ['Administrative disables', summary.disabled_accounts, 'ti-user-off', 'neutral'],
      ['Recent session revocations', summary.recent_session_revocations, 'ti-logout', 'info']
    ].map(([label, value, icon, tone]) =>
      `<div class="security-snapshot-row is-${tone}"><span class="security-snapshot-icon"><i class="ti ${icon}" aria-hidden="true"></i></span><div><strong>${esc(label)}</strong><span>Authoritative current or persisted state</span></div><b>${Number(value)}</b></div>`
    ).join('');
  }

  function renderPersonnel(data) {
    currentPersonnel = data.items;
    byId('personnelSecurityRows').innerHTML = data.items.length ? data.items.map(user => {
      const locked = user.security_state === 'LOCKED';
      const action = locked && app.dataset.canUnlock === '1'
        ? `<button type="button" class="btn btn-sm btn-outline-info unlock-account" data-id="${Number(user.id)}" title="Unlock account" aria-label="Unlock account for ${esc(user.full_name)}"><i class="ti ti-lock-open" aria-hidden="true"></i></button>`
        : '<span class="text-muted">—</span>';
      return `<tr><td><div class="security-personnel"><span>${esc(user.full_name).slice(0, 1).toUpperCase()}</span><div><strong>${esc(user.full_name)}</strong><small>@${esc(user.username)} · ${esc(user.email)}</small></div></div></td><td>${esc(roleLabel(user.role_key))}</td>` +
        `<td>${badge(user.administrative_state, user.administrative_state === 'ACTIVE' ? 'success' : 'secondary')}</td>` +
        `<td>${badge(user.security_state, locked ? 'danger' : user.security_state === 'LOCK_EXPIRED' ? 'warning text-dark' : 'success')}</td>` +
        `<td><strong>${Number(user.current_failed_attempts)}</strong></td><td>${dateTime(user.locked_until)}</td><td>${dateTime(user.last_security_activity)}</td><td class="text-end">${action}</td></tr>`;
    }).join('') : '<tr><td colspan="8"><div class="security-empty-state"><i class="ti ti-users-off" aria-hidden="true"></i><span>No Payment personnel match the active filters.</span></div></td></tr>';
    state.personnelPages = data.pages;
    state.personnelPage = data.page;
    byId('personnelCount').textContent = `${data.total} account(s) · Page ${data.page} of ${data.pages}`;
    renderPager('personnelPagination', data.page, data.pages, page => { state.personnelPage = page; load(); });
  }

  function recentIcon(type) {
    const icons = {
      ACCOUNT_LOCKED: 'ti-lock', LOGIN_FAILED: 'ti-login-2', UNKNOWN_LOGIN_ATTEMPT: 'ti-user-question',
      LOGIN_2FA_FAILED: 'ti-shield-exclamation', LOGIN_SUCCESS: 'ti-login', LOGOUT: 'ti-logout',
      PASSWORD_CHANGED: 'ti-key', PASSWORD_RESET: 'ti-key', PASSKEY_ADDED: 'ti-fingerprint', PASSKEY_REMOVED: 'ti-fingerprint-off',
      PAYMENT_USER_PASSWORD_RESET: 'ti-key',
      PAYMENT_USER_UNLOCKED: 'ti-lock-open', PAYMENT_USER_ROLE_CHANGED: 'ti-user-cog',
      PAYMENT_USER_ACTIVATED: 'ti-user-check', PAYMENT_USER_DEACTIVATED: 'ti-user-off'
    };
    return icons[type] || 'ti-shield';
  }

  function renderRecentActivity(data) {
    const items = data.items.slice(0, 5);
    byId('recentSecurityActivity').innerHTML = items.length ? items.map(item =>
      `<button type="button" class="security-recent-item view-security-event" data-id="${Number(item.id)}"><span class="security-recent-icon"><i class="ti ${recentIcon(item.event_type)}" aria-hidden="true"></i></span>` +
      `<span class="security-recent-copy"><strong>${esc(item.event)}</strong><small>${esc(item.target)} · ${dateTime(item.created_at)}</small></span>${severityBadge(item.severity)}</button>`
    ).join('') : '<div class="security-empty-state"><i class="ti ti-shield-check" aria-hidden="true"></i><span>No attributable security events match the current filters.</span></div>';
  }

  function renderEvents(data) {
    currentEvents = data.items;
    byId('securityEventRows').innerHTML = data.items.length ? data.items.map(item =>
      `<tr><td><span class="security-date">${dateTime(item.created_at)}</span></td><td><div class="security-event-name"><i class="ti ${recentIcon(item.event_type)}" aria-hidden="true"></i><strong>${esc(item.event)}</strong></div>${item.detail ? `<small class="security-event-detail">${esc(item.detail)}</small>` : ''}</td>` +
      `<td><strong>${esc(item.target)}</strong><small>${esc(item.actor === 'System' ? 'System policy event' : 'Actor: ' + item.actor)}</small></td><td>${esc(roleLabel(item.role_key))}</td>` +
      `<td>${severityBadge(item.severity)}</td><td>${resultBadge(item.result)}</td>` +
      `<td class="text-end"><button type="button" class="btn btn-sm btn-light view-security-event" data-id="${Number(item.id)}" aria-label="View ${esc(item.event)} details"><i class="ti ti-eye" aria-hidden="true"></i></button></td></tr>`
    ).join('') : '<tr><td colspan="7"><div class="security-empty-state"><i class="ti ti-database-off" aria-hidden="true"></i><span>No security events match the active filters.</span></div></td></tr>';
    state.eventPages = data.pages;
    state.eventPage = data.page;
    byId('eventCount').textContent = `${data.total} event(s) · Page ${data.page} of ${data.pages}`;
    renderPager('eventPagination', data.page, data.pages, page => { state.eventPage = page; load(); });
    renderRecentActivity(data);
  }

  function renderGlobalAnonymousAttempts(data) {
    const host = byId('globalAnonymousAttempts');
    if (!data || !host) return;
    const items = data.items || [];
    host.innerHTML = `<div class="security-snapshot-row is-warning"><span class="security-snapshot-icon"><i class="ti ti-world-exclamation" aria-hidden="true"></i></span><div><strong>Last 24 hours</strong><span>${Number(data.total_24h || 0)} attempt(s). Not included in staff alerts.</span></div><b>${Number(data.total_24h || 0)}</b></div>` +
      (items.length ? items.map(item => `<div class="security-recent-item"><span class="security-recent-icon"><i class="ti ti-user-question" aria-hidden="true"></i></span><span class="security-recent-copy"><strong>${esc(item.event)}</strong><small>${dateTime(item.created_at)} · ${esc(item.ip_address || 'Origin not recorded')}</small></span></div>`).join('') : '<div class="security-empty-state"><i class="ti ti-shield-check" aria-hidden="true"></i><span>No global anonymous attempts recorded.</span></div>');
  }

  function renderBehavior(alerts, meta) {
    const notes = [];
    if (meta.append_only !== true) notes.push('The database rule that blocks editing or deleting audit records is not confirmed on this database.');
    if (!meta.ip_reliable) notes.push('Address-based alerts are off until TRUSTED_PROXY_CIDRS is set, because addresses may show the hosting proxy instead of the real visitor.');
    byId('behaviorNotes').innerHTML = notes.map(note => `<p class="security-behavior-note"><i class="ti ti-info-circle" aria-hidden="true"></i><span>${esc(note)}</span></p>`).join('');
    currentAlerts = alerts;
    const icons = {repeated_access_denied: 'ti-ban', repeated_failed_sign_ins: 'ti-login-2', bulk_export: 'ti-file-export', security_change: 'ti-user-cog', off_hours_activity: 'ti-clock-exclamation', many_sign_in_ips: 'ti-network', failures_from_one_ip: 'ti-world-exclamation', new_sign_in_address: 'ti-map-pin'};
    byId('behaviorAlerts').innerHTML = alerts.length ? alerts.map((alert, index) =>
      `<button type="button" class="security-recent-item view-behavior-alert" data-index="${index}"><span class="security-recent-icon"><i class="ti ${icons[alert.key] || 'ti-shield'}" aria-hidden="true"></i></span>` +
      `<span class="security-recent-copy"><strong>${esc(alert.title)}</strong><small>${esc(alert.detail)}${alert.last_at ? ' · ' + dateTime(alert.last_at) : ''}</small></span>${severityBadge(alert.severity)}</button>`
    ).join('') : '<div class="security-empty-state"><i class="ti ti-shield-check" aria-hidden="true"></i><span>No behavior needs review in the last 24 hours.</span></div>';
  }

  function renderPersonnelOptions(options) {
    const select = byId('eventPersonnel');
    if (select.options.length > 1) return;
    options.forEach(person => select.add(new Option(person.full_name, String(person.id))));
  }

  function openEvent(id) {
    const item = currentEvents.find(event => Number(event.id) === Number(id));
    if (!item) return;
    byId('securityEventModalTitle').textContent = item.event;
    const detail = (label, value, extra = '', tag = '') => `<div class="security-modal-detail ${extra}"><span>${esc(label)}</span><strong>${esc(value)}${tag}</strong></div>`;
    const recorded = (label, value, extra = '') => value ? detail(label, value, extra) : detail(label, 'Not recorded', 'is-empty');
    const recordBadge = (label, tone) => `<span class="security-record-badge is-${tone}"><i aria-hidden="true"></i>${esc(displayLabel(label))}</span>`;
    const severityTone = item.severity === 'warning' ? 'warning' : item.severity === 'danger' || item.severity === 'critical' ? 'danger' : 'info';
    const resultTone = item.result === 'SUCCESS' ? 'success' : item.result === 'RECORDED' ? 'info' : 'danger';
    byId('securityEventModalStatus').innerHTML = recordBadge(item.severity || 'info', severityTone) + recordBadge(item.result, resultTone);
    const originTag = item.ip_address ? '<em>Masked</em>' : '';
    byId('securityEventModalBody').innerHTML =
      `<div class="security-modal-grid">${detail('Timestamp (UTC+08:00)', dateTime(item.created_at))}${recorded('Personnel account', item.target)}${detail('Payment role', roleLabel(item.role_key) || 'Unavailable')}${recorded('Recorded actor', item.actor)}${recorded('Safe context', item.safe_context, resultTone === 'danger' ? 'is-alert' : '')}${recorded('Correlation ID', item.correlation_id, 'is-code')}` +
      (item.ip_address ? detail('Origin IP (partly hidden)', item.ip_address, 'is-code', originTag) : detail('Origin IP (partly hidden)', 'Not recorded', 'is-empty')) + '</div>';
    eventModal.show();
  }

  async function load() {
    if (loadInFlight) return;
    loadInFlight = true;
    lastLoadAt = Date.now();
    notice();
    app.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(`${app.dataset.api}?${query()}`, {
        credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}
      });
      const body = await response.json();
      if (!response.ok || !body.ok) throw new Error(body.message || 'Security monitoring is unavailable.');
      renderSummary(body.data.summary);
      renderPersonnel(body.data.personnel);
      renderEvents(body.data.events);
      renderGlobalAnonymousAttempts(body.data.global_anonymous_attempts);
      renderBehavior(body.data.behavior_alerts, body.data.meta);
      renderPersonnelOptions(body.data.meta.personnel_options);
    } catch (error) {
      notice(error.message || 'Security monitoring is unavailable.');
      byId('securitySummaryCards').innerHTML = '<div class="security-empty-state is-error">Unable to load security summary.</div>';
      byId('accountSecuritySnapshot').innerHTML = '<div class="security-empty-state is-error">Account security state unavailable.</div>';
      byId('recentSecurityActivity').innerHTML = '<div class="security-empty-state is-error">Recent events unavailable.</div>';
      byId('personnelSecurityRows').innerHTML = '<tr><td colspan="8"><div class="security-empty-state is-error">Unable to load account security data.</div></td></tr>';
      byId('securityEventRows').innerHTML = '<tr><td colspan="7"><div class="security-empty-state is-error">Unable to load security events.</div></td></tr>';
      byId('globalAnonymousAttempts').innerHTML = '<div class="security-empty-state is-error">Unknown account login attempts are unavailable.</div>';
      byId('behaviorAlerts').innerHTML = '<div class="security-empty-state is-error">Behavior alerts unavailable.</div>';
    } finally {
      app.removeAttribute('aria-busy');
      loadInFlight = false;
    }
  }

  async function unlock(user) {
    const decision = await window.smsPopup.confirm({
      tone: 'primary', icon: 'ti-lock-open', title: 'Unlock User Account', subtitle: 'MIS Admin clearance required',
      person: {name: user.full_name, tags: [{label: roleLabel(user.role_key), tone: 'primary'}, {label: user.security_state, tone: 'danger'}]},
      impactTitle: 'What this changes',
      impact: `This clears only the account lock and failed sign-in counter. Administrative status stays ${user.administrative_state}, and the password does not change.`,
      actionLabel: 'Unlock Account', actionIcon: 'ti-lock-open'
    });
    if (!decision) return;
    const response = await fetch(app.dataset.personnelApi, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: {'Content-Type': 'application/json', 'X-CSRF-Token': app.dataset.csrf},
      body: JSON.stringify({action: 'unlock', user_id: Number(user.id)})
    });
    const body = await response.json();
    if (!response.ok || !body.ok) throw new Error(body.message || 'Unable to unlock the account.');
    if (body.csrf_token) app.dataset.csrf = body.csrf_token;
    await load();
  }

  byId('personnelFilters').addEventListener('submit', event => { event.preventDefault(); state.personnelPage = 1; load(); });
  byId('eventFilters').addEventListener('submit', event => { event.preventDefault(); state.eventPage = 1; load(); });
  byId('personnelReset').addEventListener('click', () => { byId('personnelFilters').reset(); state.personnelPage = 1; load(); });
  byId('eventReset').addEventListener('click', () => { byId('eventFilters').reset(); state.eventPage = 1; load(); });
  byId('personnelSecurityRows').addEventListener('click', event => {
    const button = event.target.closest('.unlock-account');
    if (!button) return;
    const user = currentPersonnel.find(item => Number(item.id) === Number(button.dataset.id));
    if (user) unlock(user).catch(error => notice(error.message));
  });
  byId('behaviorAlerts').addEventListener('click', event => {
    const button = event.target.closest('.view-behavior-alert');
    if (!button) return;
    const filter = currentAlerts[Number(button.dataset.index)].filter || {};
    byId('eventFilters').reset();
    byId('eventPersonnel').value = filter.target_user ? String(filter.target_user) : '';
    byId('eventType').value = filter.event_type || '';
    state.eventPage = 1;
    load();
    byId('repositoryTitle').scrollIntoView({behavior: 'smooth', block: 'start'});
  });
  [byId('securityEventRows'), byId('recentSecurityActivity')].forEach(host => host.addEventListener('click', event => {
    const button = event.target.closest('.view-security-event');
    if (button) openEvent(Number(button.dataset.id));
  }));

  const initial = new URLSearchParams(location.search);
  if (initial.get('state') === 'locked') byId('lockState').value = 'locked';
  if (initial.get('filter') === 'failed_attempts') byId('failedAttempts').value = 'present';
  load();
  window.setInterval(() => {
    if (document.visibilityState === 'visible') load();
  }, 30000);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && Date.now() - lastLoadAt >= 30000) load();
  });
});
