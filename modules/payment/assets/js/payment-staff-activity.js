document.addEventListener('DOMContentLoaded', () => {
  'use strict';
  const app = document.getElementById('staffActivityApp');
  if (!app) return;
  const byId = id => document.getElementById(id);
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
  const form = byId('activityFilters');
  const modal = new bootstrap.Modal(byId('activityModal'));
  const REFRESH_MS = 60000;
  const ROLE_LABELS = {mis_admin: 'MIS Admin', accounting_admin: 'Accounting Admin', accounting_officer: 'Accounting Officer', cashier: 'Cashier', student: 'Student'};
  const ALERT_ICONS = {
    repeated_failed_sign_ins: 'ti-login-2', repeated_access_denied: 'ti-ban', bulk_export: 'ti-file-export',
    privileged_change: 'ti-user-cog', off_hours_activity: 'ti-moon', many_sign_in_ips: 'ti-world',
    failures_from_one_ip: 'ti-world-exclamation', new_sign_in_address: 'ti-map-pin'
  };
  let page = 1;
  let events = [];
  let staffOptionsLoaded = false;
  let inFlight = false;

  function params() {
    const query = new URLSearchParams();
    new FormData(form).forEach((value, key) => { if (String(value).trim()) query.set(key, String(value).trim()); });
    return query;
  }
  function dateTime(value) {
    if (!value) return '—';
    const date = new Date(String(value).replace(' ', 'T') + '+08:00');
    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString('en-PH', {
      timeZone: 'Asia/Manila', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit'
    });
  }
  function severity(value) {
    const tone = value === 'danger' ? 'danger' : value === 'warning' ? 'warning' : 'info';
    const label = value === 'danger' ? 'High' : value === 'warning' ? 'Medium' : 'Review';
    return `<span class="security-severity is-${tone}">${label}</span>`;
  }
  function notice(text = '') {
    const el = byId('activityNotice');
    el.className = text ? 'alert alert-danger py-2 px-3 mb-3' : 'd-none';
    el.textContent = text;
  }

  function renderSummary(summary) {
    const cards = [
      ['Behavior to Review', summary.alerts, summary.alerts_high > 0 ? 'danger' : 'warning', `${Number(summary.alerts_high)} marked high, last 24 hours.`, 'ti-alert-triangle'],
      ['Recorded Actions', summary.events, 'info', 'Matching the filters below.', 'ti-history'],
      ['Active Staff', summary.active_staff, 'neutral', `Of ${Number(summary.staff)} staff, in the selected dates.`, 'ti-users'],
      ['Access Denied', summary.denied, 'warning', 'Staff attempts outside their role.', 'ti-ban']
    ];
    byId('activitySummary').innerHTML = cards.map(([label, value, tone, description, icon]) =>
      `<article class="security-summary-card is-${tone}"><div class="security-summary-top"><span>${esc(label)}</span><span class="security-summary-icon"><i class="ti ${icon}" aria-hidden="true"></i></span></div>` +
      `<div class="security-summary-value">${Number(value)}</div><p>${esc(description)}</p></article>`
    ).join('');
  }

  function renderHealth(meta) {
    const notes = [];
    if (meta.append_only !== true) notes.push('The database rule that blocks editing or deleting audit records is not confirmed on this database.');
    if (!meta.ip_reliable) notes.push('IP addresses may show the hosting proxy instead of the real visitor, so address-based alerts are off until TRUSTED_PROXY_CIDRS is set.');
    if (Number(meta.undelivered_audit_events) > 0) notes.push(`${Number(meta.undelivered_audit_events)} audit record(s) from the Payment database have not reached this log yet.`);
    byId('activityHealth').innerHTML = notes.map(note =>
      `<p class="staff-activity-note"><i class="ti ti-info-circle" aria-hidden="true"></i><span>${esc(note)}</span></p>`).join('');
  }

  function renderAlerts(alerts) {
    byId('behaviorAlerts').innerHTML = alerts.length ? alerts.map((alert, index) =>
      `<button type="button" class="security-recent-item staff-alert" data-index="${index}"><span class="security-recent-icon"><i class="ti ${ALERT_ICONS[alert.key] || 'ti-shield'}" aria-hidden="true"></i></span>` +
      `<span class="security-recent-copy"><strong>${esc(alert.title)}</strong><small>${esc(alert.detail)}${alert.last_at ? ' · ' + dateTime(alert.last_at) : ''}</small></span>${severity(alert.severity)}</button>`
    ).join('') : '<div class="security-empty-state"><i class="ti ti-shield-check" aria-hidden="true"></i><span>Nothing to review from the last 24 hours.</span></div>';
    byId('behaviorAlerts').querySelectorAll('.staff-alert').forEach(button => button.addEventListener('click', () => {
      const filter = alerts[Number(button.dataset.index)].filter || {};
      const today = new Date().toLocaleDateString('en-CA', {timeZone: 'Asia/Manila'});
      form.reset();
      form.elements.date_to.value = today;
      form.elements.date_from.value = new Date(Date.now() - 86400000).toLocaleDateString('en-CA', {timeZone: 'Asia/Manila'});
      pendingAction = filter.action || '';
      Object.entries(filter).forEach(([key, value]) => { if (form.elements[key]) form.elements[key].value = String(value); });
      page = 1;
      load();
      byId('logTitle').scrollIntoView({behavior: 'smooth', block: 'start'});
    }));
  }

  let pendingAction = '';

  function renderStaff(staff) {
    byId('staffRows').innerHTML = staff.length ? staff.map(person => {
      const flag = (value, tone) => `<span class="staff-count${Number(value) > 0 ? ` is-${tone}` : ''}">${Number(value)}</span>`;
      return `<tr><td><button type="button" class="staff-person" data-id="${Number(person.id)}"><strong>${esc(person.full_name)}</strong><small>@${esc(person.username)}${person.status === 'active' ? '' : ' · ' + esc(person.status)}</small></button></td>` +
        `<td>${esc(ROLE_LABELS[person.role_key] || person.role_key)}</td><td class="text-end">${Number(person.sign_ins)}</td><td class="text-end">${flag(person.failed, 'warning')}</td>` +
        `<td class="text-end">${Number(person.financial)}</td><td class="text-end">${Number(person.exports)}</td><td class="text-end">${flag(person.denied, 'danger')}</td><td>${dateTime(person.last_at)}</td></tr>`;
    }).join('') : '<tr><td colspan="8"><div class="security-empty-state"><i class="ti ti-users-off" aria-hidden="true"></i><span>No staff accounts found.</span></div></td></tr>';
    byId('staffRows').querySelectorAll('.staff-person').forEach(button => button.addEventListener('click', () => {
      form.elements.actor.value = button.dataset.id;
      page = 1;
      load();
      byId('logTitle').scrollIntoView({behavior: 'smooth', block: 'start'});
    }));
    if (!staffOptionsLoaded) {
      form.elements.actor.insertAdjacentHTML('beforeend', staff.map(person =>
        `<option value="${Number(person.id)}">${esc(person.full_name)} (${esc(ROLE_LABELS[person.role_key] || person.role_key)})</option>`).join(''));
      staffOptionsLoaded = true;
    }
  }

  function renderActions(actions, selected) {
    const category = form.elements.category.value;
    const options = actions.filter(item => !category || item.category === category);
    form.elements.action.innerHTML = '<option value="">All actions</option>' + options.map(item =>
      `<option value="${esc(item.action)}"${item.action === selected ? ' selected' : ''}>${esc(item.label)}</option>`).join('');
  }

  function renderEvents(data) {
    events = data.items;
    byId('activityRows').innerHTML = events.length ? events.map((item, index) =>
      `<tr><td><span class="security-date">${dateTime(item.created_at)}</span></td><td><strong>${esc(item.actor)}</strong><small>${esc(ROLE_LABELS[item.role_key] || item.role_key || 'No account')}</small></td>` +
      `<td><strong>${esc(item.event)}</strong></td><td class="staff-activity-detail">${esc(item.detail)}</td><td>${esc(item.ip_address || '—')}</td><td>${severityOutcome(item)}</td>` +
      `<td class="text-end"><button type="button" class="btn btn-sm btn-light staff-record" data-index="${index}" aria-label="Open record for ${esc(item.event)}"><i class="ti ti-eye" aria-hidden="true"></i></button></td></tr>`
    ).join('') : '<tr><td colspan="7"><div class="security-empty-state"><i class="ti ti-history-off" aria-hidden="true"></i><span>No activity matches these filters.</span></div></td></tr>';
    byId('activityRows').querySelectorAll('.staff-record').forEach(button => button.addEventListener('click', () => openRecord(events[Number(button.dataset.index)])));
    byId('activityCount').textContent = `${Number(data.total)} record(s) · Page ${Number(data.page)} of ${Number(data.pages)}`;
    renderPager(data.page, data.pages);
  }

  function severityOutcome(item) {
    return `<span class="security-severity is-${item.outcome === 'Denied' ? 'warning' : 'info'}">${esc(item.outcome)}</span>`;
  }

  function renderPager(current, pages) {
    const item = (number, label, disabled, active) => disabled || active
      ? `<li class="page-item ${active ? 'active' : 'disabled'}"><span class="page-link">${label}</span></li>`
      : `<li class="page-item"><a class="page-link" href="#" data-page="${number}">${label}</a></li>`;
    let html = item(current - 1, '<i class="ti ti-chevron-left" aria-label="Previous page"></i>', current <= 1, false);
    for (let number = Math.max(1, current - 2); number <= Math.min(pages, current + 2); number += 1) html += item(number, String(number), false, number === current);
    html += item(current + 1, '<i class="ti ti-chevron-right" aria-label="Next page"></i>', current >= pages, false);
    const host = byId('activityPagination');
    host.innerHTML = html;
    host.querySelectorAll('[data-page]').forEach(link => link.addEventListener('click', event => {
      event.preventDefault();
      page = Number(link.dataset.page);
      load();
    }));
  }

  function openRecord(item) {
    const row = (label, value) => value ? `<dt>${esc(label)}</dt><dd>${esc(value)}</dd>` : '';
    const state = (label, value) => value ? `<dt>${esc(label)}</dt><dd><pre class="staff-activity-state">${esc(JSON.stringify(value, null, 2))}</pre></dd>` : '';
    byId('activityModalTitle').textContent = item.event;
    byId('activityModalBody').innerHTML = `<dl class="staff-activity-record">` +
      row('Date and time', dateTime(item.created_at)) + row('Person', item.actor) + row('Role', ROLE_LABELS[item.role_key] || item.role_key) +
      row('Outcome', item.outcome) + row('Detail', item.detail) + row('Module', item.module) + row('Record', item.entity) +
      row('IP address', item.ip_address) + row('Browser', item.user_agent) + row('Reference', item.correlation_id) +
      state('Before', item.before) + state('After', item.after) + '</dl>';
    modal.show();
  }

  async function load() {
    if (inFlight) return;
    inFlight = true;
    const query = params();
    if (pendingAction) { query.set('action', pendingAction); }
    const selectedAction = query.get('action') || '';
    query.set('page', String(page));
    if (!query.has('page_size')) query.set('page_size', '25');
    try {
      const response = await fetch(`${app.dataset.api}?${query}`, {headers: {Accept: 'application/json'}, credentials: 'same-origin'});
      const body = await response.json();
      if (!response.ok || !body.ok) throw new Error(body.message || 'Staff activity is unavailable.');
      const data = body.data;
      notice();
      form.elements.date_from.value = data.filters.date_from;
      form.elements.date_to.value = data.filters.date_to;
      renderSummary(data.summary);
      renderHealth(data.meta);
      renderAlerts(data.alerts);
      renderStaff(data.staff);
      renderActions(data.actions, selectedAction);
      renderEvents(data.events);
      page = data.events.page;
      pendingAction = '';
    } catch (error) {
      notice(error.message || 'Staff activity is unavailable.');
    } finally {
      inFlight = false;
    }
  }

  form.addEventListener('submit', event => { event.preventDefault(); page = 1; load(); });
  form.elements.category.addEventListener('change', () => { form.elements.action.value = ''; });
  byId('activityReset').addEventListener('click', () => { form.reset(); form.elements.date_from.value = ''; form.elements.date_to.value = ''; page = 1; load(); });
  byId('activityExport').addEventListener('click', () => {
    const query = params();
    query.delete('page_size');
    query.set('export', 'csv');
    window.location.href = `${app.dataset.api}?${query}`;
  });
  setInterval(() => { if (!document.hidden && page === 1 && !byId('activityModal').classList.contains('show')) load(); }, REFRESH_MS);
  load();
});
