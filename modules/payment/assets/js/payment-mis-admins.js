document.addEventListener('DOMContentLoaded', () => {
  'use strict';
  const app = document.getElementById('accountingUsersApp');
  const rows = document.getElementById('misAdminRows');
  if (!app || !rows) return;
  const can = name => app.dataset[name] === '1';
  const currentUser = Number(app.dataset.currentUser);
  const message = document.getElementById('misAdminsMessage');
  const form = document.getElementById('misAdminForm');
  const formMessage = document.getElementById('misAdminFormMessage');
  const modal = new bootstrap.Modal(document.getElementById('misAdminModal'));
  let admins = [];
  let saving = false;

  const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[char]));
  const danger = text => `<div class="alert alert-danger m-3 mb-0">${esc(text)}</div>`;

  async function call(action, data = {}) {
    const response = await fetch(app.dataset.api, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: {'Content-Type': 'application/json', 'X-CSRF-Token': app.dataset.csrf},
      body: JSON.stringify({action, ...data})
    });
    const body = await response.json();
    if (body.csrf_token) app.dataset.csrf = body.csrf_token;
    if (!response.ok || !body.ok) throw new Error(body.message || 'Request failed.');
    return body.data;
  }

  const isLocked = admin => admin.status === 'locked'
    || (admin.locked_until && new Date(String(admin.locked_until).replace(' ', 'T') + '+08:00') > new Date());

  function render() {
    rows.innerHTML = admins.map(admin => {
      const id = Number(admin.id);
      const locked = isLocked(admin);
      const isSelf = id === currentUser;
      const actions = [];
      if (!isSelf && locked && can('canUnlock')) actions.push(`<button type="button" class="btn btn-sm btn-outline-info" data-action="unlock_mis_admin" data-id="${id}" title="Unlock" aria-label="Unlock ${esc(admin.full_name)}"><i class="ti ti-lock-open" aria-hidden="true"></i></button>`);
      if (!isSelf && admin.status === 'inactive' && can('canActivate')) actions.push(`<button type="button" class="btn btn-sm btn-outline-success" data-action="activate_mis_admin" data-id="${id}" title="Activate" aria-label="Activate ${esc(admin.full_name)}"><i class="ti ti-user-check" aria-hidden="true"></i></button>`);
      if (!isSelf && admin.status !== 'inactive' && can('canDeactivate')) actions.push(`<button type="button" class="btn btn-sm btn-outline-danger" data-action="deactivate_mis_admin" data-id="${id}" title="Deactivate" aria-label="Deactivate ${esc(admin.full_name)}"><i class="ti ti-user-off" aria-hidden="true"></i></button>`);
      return `<tr><td class="ps-4"><div class="fw-semibold">${esc(admin.full_name)}${isSelf ? ' <span class="badge bg-light text-dark border">You</span>' : ''}</div><div class="mis-user-handle">@${esc(admin.username)}</div></td>` +
        `<td>${esc(admin.email)}</td>` +
        `<td><span class="badge mis-status-badge ${admin.status === 'inactive' ? 'bg-secondary-subtle text-secondary' : 'bg-success-subtle text-success'}">${admin.status === 'inactive' ? 'Inactive' : 'Active'}</span></td>` +
        `<td><span class="badge mis-status-badge ${locked ? 'bg-danger-subtle text-danger' : 'bg-success-subtle text-success'}">${locked ? 'Locked' : 'Unlocked'}</span></td>` +
        `<td>${Number(admin.must_change_password) ? '<span class="badge bg-warning-subtle text-warning-emphasis">Required</span>' : '<span class="text-muted">Not required</span>'}</td>` +
        `<td class="text-end pe-4">${actions.join(' ') || '<span class="text-muted">—</span>'}</td></tr>`;
    }).join('') || '<tr><td colspan="6" class="text-center py-4 text-muted">No MIS Admins found.</td></tr>';
  }

  async function load() {
    admins = await call('list_mis_admins');
    render();
  }

  rows.addEventListener('click', async event => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const words = {unlock_mis_admin: 'Unlock', activate_mis_admin: 'Activate', deactivate_mis_admin: 'Deactivate'};
    if (!confirm(`${words[button.dataset.action]} this MIS Admin?`)) return;
    button.disabled = true;
    try {
      await call(button.dataset.action, {user_id: Number(button.dataset.id)});
      message.innerHTML = '';
      await load();
    } catch (error) {
      message.innerHTML = danger(error.message);
      button.disabled = false;
    }
  });

  document.getElementById('newMisAdmin')?.addEventListener('click', () => {
    form.reset();
    formMessage.innerHTML = '';
    modal.show();
  });

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (saving) return;
    formMessage.innerHTML = '';
    if (!form.checkValidity()) {
      form.reportValidity();
      return;
    }
    const data = Object.fromEntries(new FormData(form));
    if (data.password !== data.password_confirm) {
      formMessage.innerHTML = '<div class="alert alert-danger py-2 mb-3">Password confirmation does not match.</div>';
      return;
    }
    saving = true;
    const submit = form.querySelector('[type="submit"]');
    submit.disabled = true;
    try {
      await call('create_mis_admin', data);
      form.reset();
      modal.hide();
      message.innerHTML = '';
      await load();
    } catch (error) {
      form.actor_password.value = '';
      formMessage.innerHTML = `<div class="alert alert-danger py-2 mb-3">${esc(error.message)}</div>`;
    } finally {
      saving = false;
      submit.disabled = false;
    }
  });

  load().catch(error => { message.innerHTML = danger(error.message); });
});
