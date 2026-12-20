(() => {
  'use strict';
  const app = document.getElementById('cashierVoidApprovalApp');
  if (!app) return;
  const api = app.dataset.api;
  const list = document.getElementById('cashierVoidApprovalList');
  let csrf = app.dataset.csrf || '';
  const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
  const money = value => new Intl.NumberFormat('en-PH', {style:'currency', currency:'PHP'}).format(Number(value || 0));
  const call = async (action, payload = {}) => {
    const response = await fetch(api, {
      method:'POST', credentials:'same-origin',
      headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},
      body:JSON.stringify({action,...payload})
    });
    const body = await response.json();
    if (!response.ok || !body.ok) throw new Error(body.message || body.error || 'Cashier void approval failed.');
    if (body.csrf_token) csrf = body.csrf_token;
    const notice = document.getElementById('cashierVoidApprovalNotice');
    if (notice && body.data?.audit_status) {
      notice.textContent = body.data.audit_status === 'delivered' ? 'Decision saved and audit event delivered.' : 'Decision saved; audit event delivery status: ' + body.data.audit_status + '. The durable outbox will retry if needed.';
      notice.className = 'small mb-2 ' + (body.data.audit_status === 'delivered' ? 'text-success' : 'text-warning');
    }
    return body.data;
  };
  const render = requests => {
    if (!requests.length) {
      list.innerHTML = '<p class="text-muted mb-0">No pending Cashier School Sale void requests.</p>';
      return;
    }
    list.innerHTML = `<div class="table-responsive"><table class="table align-middle">
      <thead><tr><th>Request / Sale</th><th>Student</th><th>Cashier</th><th>Item</th><th>Refund</th><th>Cashier reason</th><th>Manager decision</th></tr></thead>
      <tbody>${requests.map(request => `<tr>
        <td>#${Number(request.request_id)}<small class="d-block text-muted">OR ${esc(request.receipt_number)} · ${esc(request.sold_at)}</small></td>
        <td>${esc(request.student_number)}<small class="d-block text-muted">${esc(request.full_name)}</small></td>
        <td>#${Number(request.requesting_cashier_user_id)}</td>
        <td>${esc(request.item_name_snapshot)}${request.variant_name_snapshot ? '<small class="d-block text-muted">'+esc(request.variant_name_snapshot)+'</small>' : ''}<small class="d-block text-muted">Full line · Qty ${Number(request.quantity_snapshot)}</small></td>
        <td class="fw-semibold">${money(request.refund_total)}</td>
        <td>${esc(request.reason)}</td>
        <td style="min-width:250px">
          <input class="form-control form-control-sm mb-2" maxlength="500" data-void-note="${Number(request.request_id)}" placeholder="Optional approval note / required rejection reason">
          <div class="d-flex gap-2">
            <button type="button" class="btn btn-sm btn-success" data-void-approve="${Number(request.request_id)}">Approve</button>
            <button type="button" class="btn btn-sm btn-outline-danger" data-void-reject="${Number(request.request_id)}">Reject</button>
          </div>
        </td>
      </tr>`).join('')}</tbody></table></div>`;
    list.querySelectorAll('[data-void-approve]').forEach(button => button.addEventListener('click', async () => {
      const id = Number(button.dataset.voidApprove);
      const note = list.querySelector(`[data-void-note="${id}"]`)?.value.trim() || '';
      if (!confirm('Approve this full-line School Sale cash refund? The Cashier must still execute it.')) return;
      button.disabled = true;
      try { await call('approve',{request_id:id,decision_note:note}); await refresh(); }
      catch (error) { alert(error.message); button.disabled = false; }
    }));
    list.querySelectorAll('[data-void-reject]').forEach(button => button.addEventListener('click', async () => {
      const id = Number(button.dataset.voidReject);
      const note = list.querySelector(`[data-void-note="${id}"]`)?.value.trim() || '';
      if (!note) { alert('A rejection reason is required.'); return; }
      if (!confirm('Reject this School Sale void request?')) return;
      button.disabled = true;
      try { await call('reject',{request_id:id,decision_note:note}); await refresh(); }
      catch (error) { alert(error.message); button.disabled = false; }
    }));
  };
  const refresh = async () => {
    list.textContent = 'Loading pending Cashier void requests…';
    try { const data = await call('manager_queue',{status:'Pending'}); render(data.requests || []); }
    catch (error) { list.innerHTML = `<div class="alert alert-danger">${esc(error.message)}</div>`; }
  };
  refresh();
})();
