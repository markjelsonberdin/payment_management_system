(() => {
  const app = document.getElementById('billingCorrectionApprovalApp');
  if (!app) return;
  const list = document.getElementById('billingCorrectionApprovalList');
  const notice = document.getElementById('billingCorrectionApprovalNotice');
  const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
  const money = value => '₱' + Number(value || 0).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
  const call = async (action, payload={}) => {
    const response = await fetch(app.dataset.api,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':app.dataset.csrf},body:JSON.stringify({action,...payload})});
    const body = await response.json();
    if (!response.ok || !body.ok) throw new Error(body.message || body.error || 'Correction request failed.');
    if (body.csrf_token) app.dataset.csrf = body.csrf_token;
    return body.data;
  };
  const load = async () => {
    list.textContent = 'Loading correction requests…';
    try {
      const rows = await call('list_pending',{limit:50});
      if (!rows.length) { list.innerHTML = '<p class="text-muted mb-0">No pending billing correction requests.</p>'; return; }
      const html = rows.map(r => '<tr>' +
        '<td>#' + esc(r.correction_request_id) + '<small class="d-block text-muted">' + esc(r.created_at) + '</small></td>' +
        '<td>' + esc(r.student_number) + '<small class="d-block text-muted">' + esc(r.full_name) + '</small></td>' +
        '<td>' + esc(r.fee_name_snapshot) + '<small class="d-block text-muted">Item #' + esc(r.billing_item_id) + ' · Billing #' + esc(r.billing_id) + '</small></td>' +
        '<td>' + money(r.original_amount) + '<small class="d-block text-muted">Paid ' + money(r.original_paid_amount) + '</small></td>' +
        '<td>' + money(r.requested_amount) + '<small class="d-block text-muted">Delta ' + money(r.requested_delta) + '</small></td>' +
        '<td class="text-wrap" style="min-width:180px">' + esc(r.reason) + '</td>' +
        '<td>' + esc(r.requested_by_name) + '</td>' +
        '<td><button type="button" class="btn btn-sm btn-success me-1" data-decision="approve" data-id="' + esc(r.correction_request_id) + '">Approve</button><button type="button" class="btn btn-sm btn-outline-danger" data-decision="reject" data-id="' + esc(r.correction_request_id) + '">Reject</button></td>' +
        '</tr>').join('');
      list.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Request</th><th>Student</th><th>Billing Item</th><th>Current</th><th>Requested</th><th>Reason</th><th>Requested By</th><th>Decision</th></tr></thead><tbody>' + html + '</tbody></table></div>';
      list.querySelectorAll('[data-decision]').forEach(button => button.addEventListener('click', async () => {
        const decision = button.dataset.decision;
        const decisionReason = window.prompt(decision === 'approve' ? 'Reason for approving this correction request:' : 'Reason for rejecting this correction request:');
        if (decisionReason === null) return;
        if (!decisionReason.trim()) { notice.textContent = 'A decision reason is required.'; return; }
        button.disabled = true;
        try {
          const result = await call('decide',{correction_request_id:Number(button.dataset.id),decision,decision_reason:decisionReason});
          if (result.status === 'ApprovedPendingPosting') notice.textContent = 'Approved. The adjustment intent is saved, but the original billing item and balance remain unchanged until ledger posting is implemented.';
          else if (result.status === 'Rejected') notice.textContent = 'Request rejected. No financial record was changed.';
          else notice.textContent = 'The request became stale because the billing item changed. No adjustment was posted.';
          await load();
        } catch (error) {
          notice.textContent = error.message;
          button.disabled = false;
        }
      }));
    } catch (error) {
      list.innerHTML = '<div class="alert alert-danger">' + esc(error.message) + '</div>';
    }
  };
  load();
})();
