(() => {
  'use strict';
  const app = document.getElementById('cashierVoidApprovalApp');
  if (!app) return;
  const api = app.dataset.api;
  const list = document.getElementById('cashierVoidApprovalList');
  const notice = document.getElementById('cashierVoidApprovalNotice');
  const badge = document.getElementById('mgrBadgeVoids');
  const tabButtons = Array.from(app.querySelectorAll('[data-void-tab]'));
  const moneyFmt = window.SMS2MoneyFormat || null;
  const popup = window.smsPopup || null;
  let csrf = app.dataset.csrf || '';
  let activeTab = 'pending';
  let recentCache = null;

  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
  const money = (value) => '₱' + (moneyFmt && typeof moneyFmt.formatDecimal === 'function' ? moneyFmt.formatDecimal(String(value ?? '0.00')) : String(value ?? '0.00'));
  const notify = (type, msg, title = 'Cashier Void Requests') => {
    const mapped = type === 'danger' ? 'error' : type;
    if (popup && typeof popup.notify === 'function') popup.notify({ type: mapped, title, message: msg });
    if (notice) {
      notice.textContent = msg;
      notice.className = 'small mb-2 ' + (mapped === 'error' ? 'text-danger' : mapped === 'warning' ? 'text-warning' : 'text-success');
    }
  };
  const confirmAction = async (title, message) => {
    if (popup && typeof popup.confirm === 'function') {
      return await popup.confirm({ title, message, actionLabel: 'Confirm Decision', tone: 'primary' });
    }
    return true;
  };

  const call = async (action, payload = {}) => {
    const response = await fetch(api, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ action, ...payload })
    });
    const body = await response.json();
    if (body.csrf_token) csrf = body.csrf_token;
    if (!response.ok || !body.ok) throw new Error(body.message || body.error || 'Cashier void approval failed.');
    if (body.data?.audit_status) {
      const msg = body.data.audit_status === 'delivered'
        ? 'Decision saved and audit event delivered.'
        : 'Decision saved; audit event delivery status: ' + body.data.audit_status + '.';
      notify(body.data.audit_status === 'delivered' ? 'success' : 'warning', msg);
    }
    return body.data;
  };

  const decisionStatusPill = (status) => {
    const s = String(status || '');
    const cls = s === 'Executed'
      ? 'is-success'
      : s === 'Approved'
        ? 'is-info'
        : s === 'Rejected'
          ? 'is-danger'
          : 'is-neutral';
    return `<span class="mgr-status-pill ${cls}">${esc(s || 'Unknown')}</span>`;
  };

  const renderRecent = (rows) => {
    if (!rows.length) {
      list.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-history" aria-hidden="true"></i></span><h3>No recent decisions</h3><p>No recent Cashier School Sale void decisions have been recorded yet.</p></div>';
      return;
    }
    list.innerHTML = `<div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <thead><tr><th>Request # &amp; Original OR #</th><th>Student Name &amp; ID</th><th>School Item &amp; Variant (Qty)</th><th class="text-end">Refund Total</th><th>Status</th><th>Decision Note &amp; Timestamp</th></tr></thead>
      <tbody>${rows.map((r) => `<tr>
        <td><strong>#SV-${esc(r.request_id)}</strong><small class="d-block text-muted mgr-tabular">${esc(r.receipt_number || '—')}</small>${r.refund_slip_number ? '<small class="d-block text-primary mgr-tabular">Slip: ' + esc(r.refund_slip_number) + '</small>' : ''}</td>
        <td><strong>${esc(r.full_name)}</strong><small class="d-block text-muted mgr-tabular">${esc(r.student_number)}</small></td>
        <td><div class="fw-medium">${esc(r.item_name_snapshot)}</div><small class="d-block text-muted">${r.variant_name_snapshot ? esc(r.variant_name_snapshot) + ' · ' : ''}Qty ${esc(r.quantity_snapshot)}</small></td>
        <td class="text-end fw-semibold mgr-tabular">${money(r.refund_total)}</td>
        <td>${decisionStatusPill(r.status)}</td>
        <td class="small"><div>${esc(r.decision_note || '—')}</div><small class="d-block text-muted mgr-tabular">${esc(r.decided_at || '—')}</small></td>
      </tr>`).join('')}</tbody></table></div>`;
  };

  const loadRecent = async (forceRefresh = false) => {
    if (!forceRefresh && Array.isArray(recentCache)) {
      renderRecent(recentCache);
      return;
    }
    list.innerHTML = '<p class="text-muted small mb-0">Loading recent Cashier void decisions…</p>';
    try {
      const data = await call('recent_decisions', { limit: 20 });
      recentCache = Array.isArray(data?.decisions) ? data.decisions : [];
      if (activeTab === 'recent') renderRecent(recentCache);
    } catch (error) {
      if (activeTab === 'recent') {
        list.innerHTML = `<p class="text-danger small mb-0">${esc(error.message)}</p>`;
        notify('error', error.message);
      }
    }
  };

  const renderPending = (requests) => {
    if (badge) badge.textContent = `${requests.length} Pending`;
    if (activeTab !== 'pending') return;
    if (!requests.length) {
      list.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span><h3>All caught up</h3><p>All caught up — no pending School Sale void requests awaiting Manager decision.</p></div>';
      return;
    }
    list.innerHTML = `<div class="table-responsive"><table class="table table-sm align-middle mb-0">
      <thead><tr><th>Request # &amp; Original OR #</th><th>Student Name &amp; ID</th><th>Requesting Cashier</th><th>School Item &amp; Variant (Qty)</th><th class="text-end">Refund Total</th><th>Cashier Reason</th><th>Manager Decision</th></tr></thead>
      <tbody>${requests.map((request) => `<tr>
        <td><strong>#SV-${Number(request.request_id)}</strong><small class="d-block text-muted mgr-tabular">${esc(request.receipt_number)} · ${esc(request.sold_at)}</small></td>
        <td><strong>${esc(request.full_name)}</strong><small class="d-block text-muted mgr-tabular">${esc(request.student_number)}</small></td>
        <td class="small">Cashier #${Number(request.requesting_cashier_user_id)}</td>
        <td><div class="fw-medium">${esc(request.item_name_snapshot)}</div>${request.variant_name_snapshot ? '<small class="d-block text-muted">' + esc(request.variant_name_snapshot) + ' (Qty: ' + Number(request.quantity_snapshot) + ')</small>' : '<small class="d-block text-muted">Full line · Qty ' + Number(request.quantity_snapshot) + '</small>'}</td>
        <td class="text-end fw-semibold mgr-tabular">${money(request.refund_total)}</td>
        <td class="small">${esc(request.reason)}</td>
        <td style="min-width:230px">
          <input class="form-control form-control-sm mb-2" maxlength="500" data-void-note="${Number(request.request_id)}" placeholder="Optional approval note / mandatory reject reason">
          <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-sm btn-primary flex-grow-1" data-void-approve="${Number(request.request_id)}"><i class="ti ti-check" aria-hidden="true"></i><span>Approve</span></button>
            <button type="button" class="btn btn-sm btn-outline-danger" data-void-reject="${Number(request.request_id)}"><i class="ti ti-x" aria-hidden="true"></i><span>Reject</span></button>
          </div>
        </td>
      </tr>`).join('')}</tbody></table></div>`;

    list.querySelectorAll('[data-void-approve]').forEach((button) => button.addEventListener('click', async () => {
      const id = Number(button.dataset.voidApprove);
      const note = list.querySelector(`[data-void-note="${id}"]`)?.value.trim() || '';
      const ok = await confirmAction('Approve School Sale Void', `Approve full-line School Sale cash refund request #${id}? The requesting Cashier must still execute it.`);
      if (!ok) return;
      button.disabled = true;
      try {
        await call('approve', { request_id: id, decision_note: note });
        recentCache = null;
        await refreshPending();
      } catch (error) {
        notify('error', error.message);
        button.disabled = false;
      }
    }));

    list.querySelectorAll('[data-void-reject]').forEach((button) => button.addEventListener('click', async () => {
      const id = Number(button.dataset.voidReject);
      const input = list.querySelector(`[data-void-note="${id}"]`);
      const note = input ? input.value.trim() : '';
      if (!note) {
        notify('warning', 'A rejection reason is required.');
        if (input) input.focus();
        return;
      }
      const ok = await confirmAction('Reject School Sale Void', `Reject School Sale void request #${id}? No refund will be authorized.`);
      if (!ok) return;
      button.disabled = true;
      try {
        await call('reject', { request_id: id, decision_note: note });
        recentCache = null;
        await refreshPending();
      } catch (error) {
        notify('error', error.message);
        button.disabled = false;
      }
    }));
  };

  const refreshPending = async () => {
    list.innerHTML = '<p class="text-muted small mb-0">Loading pending Cashier void requests…</p>';
    try {
      const data = await call('manager_queue', { status: 'Pending' });
      renderPending(data.requests || []);
    } catch (error) {
      if (activeTab === 'pending') {
        list.innerHTML = `<p class="text-danger small mb-0">${esc(error.message)}</p>`;
        notify('error', error.message);
      }
    }
  };

  const switchTab = (tab, forceRefresh = false) => {
    activeTab = tab === 'recent' ? 'recent' : 'pending';
    tabButtons.forEach((btn) => {
      const isActive = btn.dataset.voidTab === activeTab;
      btn.classList.toggle('is-active', isActive);
      btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
    });
    if (activeTab === 'recent') loadRecent(forceRefresh);
    else refreshPending();
  };

  tabButtons.forEach((btn) => btn.addEventListener('click', () => switchTab(btn.dataset.voidTab, false)));

  const modal = document.getElementById('modalCashierVoids');
  if (modal) {
    modal.addEventListener('shown.bs.modal', () => {
      recentCache = null;
      switchTab(activeTab, true);
    });
  }
  refreshPending();
})();
