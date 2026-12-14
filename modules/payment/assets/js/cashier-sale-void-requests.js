(() => {
  'use strict';
  const app = document.getElementById('cashierVoidRequestsApp');
  if (!app) return;
  const api = app.dataset.api;
  const linesNode = document.getElementById('cashierVoidAvailableLines');
  const requestsNode = document.getElementById('cashierVoidMyRequests');
  let csrf = app.dataset.csrf || '';
  const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
  const money = value => new Intl.NumberFormat('en-PH', {style:'currency', currency:'PHP'}).format(Number(value || 0));
  const call = async (action, payload = {}) => {
    const response = await fetch(api, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {'Content-Type':'application/json', 'X-CSRF-Token':csrf},
      body: JSON.stringify({action, ...payload})
    });
    const body = await response.json();
    if (!response.ok || !body.ok) throw new Error(body.message || body.error || 'School Sale void request failed.');
    if (body.csrf_token) csrf = body.csrf_token;
    const notice = document.getElementById('cashierVoidNotice');
    if (notice && body.data?.audit_status) {
      notice.textContent = body.data.audit_status === 'delivered' ? 'Action saved and audit event delivered.' : 'Action saved; audit event delivery status: ' + body.data.audit_status + '. The durable outbox will retry if needed.';
      notice.className = 'small mb-2 ' + (body.data.audit_status === 'delivered' ? 'text-success' : 'text-warning');
    }
    return body.data;
  };
  const renderLines = lines => {
    if (!lines.length) {
      linesNode.innerHTML = '<p class="text-muted mb-0">No eligible completed School Sale lines are available for a new void request.</p>';
      return;
    }
    linesNode.innerHTML = `<div class="table-responsive"><table class="table align-middle">
      <thead><tr><th>Student / Receipt</th><th>Item</th><th>Qty</th><th>Unit Price</th><th>Refund</th><th>Reason</th><th></th></tr></thead>
      <tbody>${lines.map(line => `<tr>
        <td>${esc(line.student_number)}<small class="d-block text-muted">${esc(line.full_name)} · OR ${esc(line.receipt_number)}</small></td>
        <td>${esc(line.item_name_snapshot)}${line.variant_name_snapshot ? '<small class="d-block text-muted">'+esc(line.variant_name_snapshot)+'</small>' : ''} </td><td>${Number(line.quantity)}</td>
        <td>${money(line.unit_price_snapshot)}</td><td class="fw-semibold">${money(line.line_total)}</td>
        <td><input class="form-control form-control-sm" maxlength="500" data-void-reason="${Number(line.cash_sale_line_id)}" placeholder="Reason required"></td>
        <td><button type="button" class="btn btn-sm btn-outline-danger" data-void-request="${Number(line.cash_sale_line_id)}">Request void</button></td>
      </tr>`).join('')}</tbody></table></div>`;
    linesNode.querySelectorAll('[data-void-request]').forEach(button => button.addEventListener('click', async () => {
      const lineId = Number(button.dataset.voidRequest);
      const reason = linesNode.querySelector(`[data-void-reason="${lineId}"]`)?.value.trim() || '';
      if (!reason) { alert('Enter a reason before submitting the request.'); return; }
      if (!confirm('Submit this full-line School Sale cash-refund request for Accounting Manager approval?')) return;
      button.disabled = true;
      try {
        await call('request', {cash_sale_line_id:lineId, reason});
        await refresh();
      } catch (error) {
        alert(error.message);
        button.disabled = false;
      }
    }));
  };
  const renderRequests = requests => {
    if (!requests.length) {
      requestsNode.innerHTML = '<p class="text-muted mb-0">You have no School Sale void requests.</p>';
      return;
    }
    requestsNode.innerHTML = `<div class="table-responsive"><table class="table align-middle">
      <thead><tr><th>Request</th><th>Item / Student</th><th>Refund</th><th>Reason / Decision</th><th>Status</th><th></th></tr></thead>
      <tbody>${requests.map(request => `<tr>
        <td>#${Number(request.request_id)}<small class="d-block text-muted">OR ${esc(request.receipt_number)}</small></td>
        <td>${esc(request.item_name_snapshot)}${request.variant_name_snapshot ? '<small class="d-block text-muted">'+esc(request.variant_name_snapshot)+'</small>' : ''}<small class="d-block text-muted">${esc(request.student_number)} · ${esc(request.full_name)}</small></td>
        <td class="fw-semibold">${money(request.refund_total)}</td>
        <td>${esc(request.reason)}${request.decision_note ? `<small class="d-block text-muted">Manager: ${esc(request.decision_note)}</small>` : ''}${request.refund_slip_number ? `<small class="d-block text-muted">Refund slip: ${esc(request.refund_slip_number)}</small>` : ''}</td>
        <td><span class="badge text-bg-${request.status==='Approved'?'success':request.status==='Rejected'?'secondary':request.status==='Executed'?'dark':'warning'}">${esc(request.status)}</span></td>
        <td>${request.status==='Approved' ? `<button type="button" class="btn btn-sm btn-danger" data-void-execute="${Number(request.request_id)}">Execute cash refund</button>` : request.status==='Executed' ? `<small class="text-muted">Refund slip recorded</small>` : ''}</td>
      </tr>`).join('')}</tbody></table></div>`;
    requestsNode.querySelectorAll('[data-void-execute]').forEach(button => button.addEventListener('click', async () => {
      const requestId = Number(button.dataset.voidExecute);
      if (!confirm('Confirm that the full cash refund is physically ready to be handed back? This records the immutable refund and line reversal.')) return;
      button.disabled = true;
      try {
        await call('execute', {request_id:requestId});
        await refresh();
      } catch (error) {
        alert(error.message);
        button.disabled = false;
      }
    }));
  };
  const refresh = async () => {
    linesNode.textContent = 'Loading eligible sale lines…';
    requestsNode.textContent = 'Loading your requests…';
    try {
      const [lines, requests] = await Promise.all([call('available_lines'), call('my_requests')]);
      renderLines(lines.lines || []);
      renderRequests(requests.requests || []);
    } catch (error) {
      linesNode.innerHTML = `<div class="alert alert-danger">${esc(error.message)}</div>`;
      requestsNode.innerHTML = '';
    }
  };
  refresh();
})();
