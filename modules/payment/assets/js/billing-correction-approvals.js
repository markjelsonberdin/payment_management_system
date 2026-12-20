(() => {
  'use strict';
  const app = document.getElementById('billingCorrectionApprovalApp');
  if (!app) return;
  const list = document.getElementById('billingCorrectionApprovalList');
  const notice = document.getElementById('billingCorrectionApprovalNotice');
  const moneyFmt = window.SMS2MoneyFormat;
  const popup = window.smsPopup || null;
  const esc = value => String(value ?? '').replace(/[&<>"']/g, ch => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
  const money = value => '₱' + (moneyFmt ? moneyFmt.formatDecimal(String(value ?? '0.00')) : String(value ?? '0.00'));
  const notify = (type, msg) => {
    if (popup && typeof popup.notify === 'function') popup.notify(type, msg);
    notice.textContent = msg;
  };
  const call = async (action, payload = {}) => {
    const response = await fetch(app.dataset.api, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': app.dataset.csrf },
      body: JSON.stringify({ action, ...payload })
    });
    const body = await response.json();
    if (body.csrf_token) app.dataset.csrf = body.csrf_token;
    if (!response.ok || !body.ok) throw new Error(body.message || body.error || 'Correction request failed.');
    return body.data;
  };

  const load = async () => {
    list.textContent = 'Loading OR-03 correction requests…';
    try {
      const rows = await call('list_pending', { limit: 50 });
      if (!rows.length) {
        list.innerHTML = '<p class="text-muted mb-0">No pending or awaiting-posting OR-03 billing correction requests.</p>';
        return;
      }
      const html = rows.map(r => {
        const isAwaitingPost = r.status === 'ApprovedPendingPosting';
        let creditNote = '';
        try {
          const after = JSON.parse(r.requested_after_snapshot || '{}');
          if (after.projected_student_credit_deposit_centavos > 0) {
            creditNote = `<small class="d-block text-primary">Credit transfer: ${money(after.projected_student_credit_deposit)}</small>`;
          }
        } catch (_) {}
        return '<tr>' +
          '<td>#' + esc(r.correction_request_id) + '<small class="d-block text-muted">' + esc(r.source_module || 'BILLING') + ' · ' + esc(r.status) + '</small></td>' +
          '<td>' + esc(r.student_number) + '<small class="d-block text-muted">' + esc(r.full_name) + '</small></td>' +
          '<td>' + esc(r.fee_name_snapshot) + '<small class="d-block text-muted">Item #' + esc(r.billing_item_id) + ' · Billing #' + esc(r.billing_id) + '</small></td>' +
          '<td>' + money(r.original_amount) + '<small class="d-block text-muted">Paid ' + money(r.original_paid_amount) + '</small></td>' +
          '<td>' + money(r.requested_amount) + '<small class="d-block text-muted">Delta ' + money(r.requested_delta) + '</small>' + creditNote + '</td>' +
          '<td class="text-wrap" style="min-width:180px">' + esc(r.reason) + '<small class="d-block text-muted">Ref: ' + esc(r.evidence_reference || '—') + '</small></td>' +
          '<td>' + esc(r.requested_by_name) + '</td>' +
          '<td>' + (isAwaitingPost
            ? '<button type="button" class="btn btn-sm btn-primary" data-post-id="' + esc(r.correction_request_id) + '">Post Adjustment</button>'
            : '<input type="text" class="form-control form-control-sm mb-1" data-reason-for="' + esc(r.correction_request_id) + '" maxlength="500" placeholder="Decision reason (required)">' +
              '<button type="button" class="btn btn-sm btn-primary me-1" data-decision="approve" data-id="' + esc(r.correction_request_id) + '">Approve &amp; Post</button>' +
              '<button type="button" class="btn btn-sm btn-outline-danger" data-decision="reject" data-id="' + esc(r.correction_request_id) + '">Reject</button>') +
          '</td>' +
          '</tr>';
      }).join('');
      list.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Request</th><th>Student</th><th>Billing Item</th><th>Current</th><th>Requested</th><th>Reason &amp; Evidence</th><th>Maker</th><th>Decision</th></tr></thead><tbody>' + html + '</tbody></table></div>';

      list.querySelectorAll('[data-decision]').forEach(button => button.addEventListener('click', async () => {
        const id = Number(button.dataset.id);
        const decision = button.dataset.decision;
        const reasonInput = list.querySelector('[data-reason-for="' + id + '"]');
        const decisionReason = (reasonInput ? reasonInput.value : '').trim();
        if (!decisionReason) { notify('error', 'A decision reason is required.'); if (reasonInput) reasonInput.focus(); return; }
        button.disabled = true;
        try {
          const result = await call('decide', {
            correction_request_id: id,
            decision,
            decision_reason: decisionReason,
            auto_post: decision === 'approve'
          });
          if (result.status === 'Posted') notify('success', `OR-03 adjustment #${id} approved and posted atomically.`);
          else if (result.status === 'ApprovedPendingPosting') notify('info', `OR-03 request #${id} approved; ready for posting.`);
          else if (result.status === 'Rejected') notify('info', `OR-03 request #${id} rejected. No financial record changed.`);
          else notify('warning', `OR-03 request #${id} became ${result.status}. No adjustment was posted.`);
          await load();
        } catch (error) {
          notify('error', error.message);
          button.disabled = false;
        }
      }));

      list.querySelectorAll('[data-post-id]').forEach(button => button.addEventListener('click', async () => {
        const id = Number(button.dataset.postId);
        button.disabled = true;
        try {
          const result = await call('post_adjustment', { correction_request_id: id });
          notify('success', `OR-03 adjustment #${id} posted (${result.status}).`);
          await load();
        } catch (error) {
          notify('error', error.message);
          button.disabled = false;
        }
      }));
    } catch (error) {
      list.innerHTML = '<p class="text-danger mb-0">' + esc(error.message) + '</p>';
    }
  };
  load();
})();
