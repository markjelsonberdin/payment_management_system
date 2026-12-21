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
    const mapped = type === 'danger' ? 'error' : type;
    if (popup && typeof popup.notify === 'function') popup.notify({ type: mapped, message: msg });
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
        list.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span><h3>All caught up</h3><p>All caught up — no pending items awaiting Manager decision.</p></div>';
        return;
      }
      const html = rows.map((r) => {
        const isAwaitingPost = r.status === 'ApprovedPendingPosting';
        let creditNote = '';
        try {
          const after = JSON.parse(r.requested_after_snapshot || '{}');
          if (after.projected_student_credit_deposit_centavos > 0) {
            creditNote = `<div class="mt-1"><span class="mgr-delta-pill">Student Credit Transfer · ${money(after.projected_student_credit_deposit)}</span></div>`;
          }
        } catch (_) {}
        const deltaStr = String(r.requested_delta ?? '0.00');
        const isNeg = deltaStr.trim().startsWith('-');
        return '<tr>' +
          '<td><strong>#BC-' + esc(r.correction_request_id) + '</strong><small class="d-block text-muted">' + esc(r.source_module || 'BILLING') + ' · ' + esc(r.status) + '</small></td>' +
          '<td><strong>' + esc(r.full_name) + '</strong><small class="d-block text-muted mgr-tabular">' + esc(r.student_number) + '</small></td>' +
          '<td>' + esc(r.fee_name_snapshot) + '<small class="d-block text-muted">Item #' + esc(r.billing_item_id) + ' · Billing #' + esc(r.billing_id) + '</small></td>' +
          '<td class="text-end mgr-tabular"><span class="text-muted text-decoration-line-through d-block small">' + money(r.original_amount) + '</span><span class="fw-bold d-block">' + money(r.requested_amount) + '</span><small class="d-block fw-semibold ' + (isNeg ? 'text-danger' : 'text-success') + '">' + (isNeg ? '' : '+') + money(r.requested_delta) + '</small>' + creditNote + '</td>' +
          '<td class="text-wrap small" style="min-width:180px">' + esc(r.reason) + '<small class="d-block text-primary mt-1">Ref: ' + esc(r.evidence_reference || '—') + '</small></td>' +
          '<td class="small">' + esc(r.requested_by_name) + '<small class="d-block text-muted">Acct. Officer</small></td>' +
          '<td style="min-width:230px">' + (isAwaitingPost
            ? '<button type="button" class="btn btn-sm btn-primary w-100" data-post-id="' + esc(r.correction_request_id) + '">Post Adjustment</button>'
            : '<input type="text" class="form-control form-control-sm mb-2" data-reason-for="' + esc(r.correction_request_id) + '" maxlength="500" placeholder="Mandatory decision remarks…">' +
              '<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-sm btn-primary flex-grow-1" data-decision="approve" data-id="' + esc(r.correction_request_id) + '">Approve &amp; Post</button>' +
              '<button type="button" class="btn btn-sm btn-outline-danger" data-decision="reject" data-id="' + esc(r.correction_request_id) + '">Reject</button></div>') +
          '</td>' +
          '</tr>';
      }).join('');
      list.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Request # &amp; Source</th><th>Student Name &amp; ID</th><th>Billing Item</th><th class="text-end">Current vs Requested (Delta)</th><th>Officer Reason &amp; Evidence Ref</th><th>Maker Name</th><th>Decision</th></tr></thead><tbody>' + html + '</tbody></table></div>';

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
