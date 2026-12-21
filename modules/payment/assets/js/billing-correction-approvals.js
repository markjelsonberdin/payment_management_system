(() => {
  'use strict';
  const app = document.getElementById('billingCorrectionApprovalApp');
  if (!app) return;
  const list = document.getElementById('billingCorrectionApprovalList');
  const notice = document.getElementById('billingCorrectionApprovalNotice');
  const badge = document.getElementById('mgrBadgeCorrections');
  const moneyFmt = window.SMS2MoneyFormat || null;
  const popup = window.smsPopup || null;
  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
  const money = (value) => '₱' + (moneyFmt && typeof moneyFmt.formatDecimal === 'function' ? moneyFmt.formatDecimal(String(value ?? '0.00')) : String(value ?? '0.00'));
  const notify = (type, msg) => {
    if (popup && typeof popup.notify === 'function') popup.notify(type, msg);
    if (notice) {
      notice.textContent = msg;
      notice.className = 'small mb-2 ' + (type === 'error' ? 'text-danger' : type === 'warning' ? 'text-warning' : 'text-success');
    }
  };
  const confirmAction = async (title, message) => {
    if (popup && typeof popup.confirm === 'function') {
      return await popup.confirm({ title, message });
    }
    return true;
  };
  const call = async (action, payload = {}) => {
    const response = await fetch(app.dataset.api, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': app.dataset.csrf },
      body: JSON.stringify({ action, ...payload })
    });
    const body = await response.json();
    if (body.csrf_token) app.dataset.csrf = body.csrf_token;
    if (!response.ok || !body.ok) throw new Error(body.message || body.error || 'Correction request failed.');
    return body.data;
  };

  const load = async () => {
    list.innerHTML = '<p class="text-muted small mb-0">Loading OR-03 correction requests…</p>';
    try {
      const rows = await call('list_pending', { limit: 50 });
      if (badge) {
        const pendingCount = rows.filter((r) => r.status === 'PendingManagerReview').length;
        badge.textContent = `${pendingCount} Pending`;
      }
      if (!rows.length) {
        list.innerHTML = '<div class="text-center text-muted py-4"><i class="ti ti-circle-check d-block fs-3 mb-2" aria-hidden="true"></i><p class="mb-0">No pending or awaiting-posting OR-03 billing correction requests.</p></div>';
        return;
      }
      const html = rows.map((r) => {
        const isAwaitingPost = r.status === 'ApprovedPendingPosting';
        let creditNote = '';
        try {
          const after = JSON.parse(r.requested_after_snapshot || '{}');
          if (after.projected_student_credit_deposit_centavos > 0) {
            creditNote = `<small class="d-block text-primary">Credit transfer: ${money(after.projected_student_credit_deposit)}</small>`;
          }
        } catch (_) {}
        return '<tr>' +
          '<td><strong>#' + esc(r.correction_request_id) + '</strong><small class="d-block text-muted">' + esc(r.source_module || 'BILLING') + ' · ' + esc(r.status) + '</small></td>' +
          '<td>' + esc(r.student_number) + '<small class="d-block text-muted">' + esc(r.full_name) + '</small></td>' +
          '<td>' + esc(r.fee_name_snapshot) + '<small class="d-block text-muted">Item #' + esc(r.billing_item_id) + ' · Billing #' + esc(r.billing_id) + '</small></td>' +
          '<td class="text-end">' + money(r.original_amount) + '<small class="d-block text-muted">Paid ' + money(r.original_paid_amount) + '</small></td>' +
          '<td class="text-end fw-semibold">' + money(r.requested_amount) + '<small class="d-block text-muted">Delta ' + money(r.requested_delta) + '</small>' + creditNote + '</td>' +
          '<td class="text-wrap small" style="min-width:180px">' + esc(r.reason) + '<small class="d-block text-muted">Ref: ' + esc(r.evidence_reference || '—') + '</small></td>' +
          '<td>' + esc(r.requested_by_name) + '</td>' +
          '<td style="min-width:220px">' + (isAwaitingPost
            ? '<button type="button" class="btn btn-sm btn-primary" data-post-id="' + esc(r.correction_request_id) + '">Post Adjustment</button>'
            : '<input type="text" class="form-control form-control-sm mb-2" data-reason-for="' + esc(r.correction_request_id) + '" maxlength="500" placeholder="Decision reason (required)">' +
              '<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-sm btn-primary" data-decision="approve" data-id="' + esc(r.correction_request_id) + '">Approve &amp; Post</button>' +
              '<button type="button" class="btn btn-sm btn-outline-danger" data-decision="reject" data-id="' + esc(r.correction_request_id) + '">Reject</button></div>') +
          '</td>' +
          '</tr>';
      }).join('');
      list.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Request</th><th>Student</th><th>Billing Item</th><th class="text-end">Current</th><th class="text-end">Requested</th><th>Reason &amp; Evidence</th><th>Maker</th><th>Decision</th></tr></thead><tbody>' + html + '</tbody></table></div>';

      list.querySelectorAll('[data-decision]').forEach((button) => button.addEventListener('click', async () => {
        const id = Number(button.dataset.id);
        const decision = button.dataset.decision;
        const reasonInput = list.querySelector('[data-reason-for="' + id + '"]');
        const decisionReason = (reasonInput ? reasonInput.value : '').trim();
        if (!decisionReason) {
          notify('warning', 'A decision reason is required.');
          if (reasonInput) reasonInput.focus();
          return;
        }
        const ok = await confirmAction(
          decision === 'approve' ? 'Approve & Post Billing Correction' : 'Reject Billing Correction',
          decision === 'approve'
            ? `Approve and atomically post OR-03 correction #${id}? This records a permanent financial adjustment.`
            : `Reject OR-03 correction request #${id}? No financial record will be modified.`
        );
        if (!ok) return;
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

      list.querySelectorAll('[data-post-id]').forEach((button) => button.addEventListener('click', async () => {
        const id = Number(button.dataset.postId);
        const ok = await confirmAction('Post Approved Billing Adjustment', `Post approved OR-03 adjustment #${id} to the student ledger?`);
        if (!ok) return;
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
      list.innerHTML = '<p class="text-danger small mb-0">' + esc(error.message) + '</p>';
    }
  };

  const modal = document.getElementById('modalBillingCorrections');
  if (modal) modal.addEventListener('shown.bs.modal', load);
  load();
})();
