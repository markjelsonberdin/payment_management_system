(() => {
  'use strict';
  const app = document.getElementById('billingCorrectionApprovalApp');
  if (!app) return;
  const list = document.getElementById('billingCorrectionApprovalList');
  const notice = document.getElementById('billingCorrectionApprovalNotice');
  const badge = document.getElementById('mgrBadgeCorrections');
  const tabButtons = Array.from(app.querySelectorAll('[data-corr-tab]'));
  const moneyFmt = window.SMS2MoneyFormat || null;
  const popup = window.smsPopup || null;
  let activeTab = 'pending';
  let recentCache = null;

  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
  const money = (value) => '₱' + (moneyFmt && typeof moneyFmt.formatDecimal === 'function' ? moneyFmt.formatDecimal(String(value ?? '0.00')) : String(value ?? '0.00'));
  const notify = (type, msg, title = 'Billing Corrections') => {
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

  const decisionStatusPill = (status) => {
    const s = String(status || '');
    const cls = s === 'Posted'
      ? 'is-success'
      : s === 'ApprovedPendingPosting'
        ? 'is-info'
        : s === 'Rejected'
          ? 'is-danger'
          : 'is-neutral';
    return '<span class="mgr-status-pill ' + cls + '">' + esc(s || 'Unknown') + '</span>';
  };

  const renderRecent = (rows) => {
    if (!rows.length) {
      list.innerHTML = '<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-history" aria-hidden="true"></i></span><h3>No recent decisions</h3><p>No recent OR-03 billing correction decisions have been recorded yet.</p></div>';
      return;
    }
    const html = rows.map((r) => {
      const deltaStr = String(r.requested_delta ?? '0.00');
      const isNeg = deltaStr.trim().startsWith('-');
      const decidedAt = r.decided_at || r.posted_at || r.created_at || '—';
      const srcMod = r.source_module ? esc(r.source_module) + ' · ' : '';
      const evRef = r.evidence_reference ? '<small class="d-block text-primary mt-1">Ref: ' + esc(r.evidence_reference) + '</small>' : '';
      return '<tr>' +
        '<td><strong>#BC-' + esc(r.correction_request_id) + '</strong><small class="d-block text-muted">' + srcMod + esc(decidedAt) + '</small></td>' +
        '<td><strong>' + esc(r.full_name) + '</strong><small class="d-block text-muted mgr-tabular">' + esc(r.student_number) + '</small></td>' +
        '<td>' + esc(r.fee_name_snapshot) + '</td>' +
        '<td class="text-end mgr-tabular"><span class="text-muted text-decoration-line-through d-block small">' + money(r.original_amount) + '</span><span class="fw-bold d-block">' + money(r.requested_amount) + '</span><small class="d-block fw-semibold ' + (isNeg ? 'text-danger' : 'text-success') + '">' + (isNeg ? '' : '+') + money(r.requested_delta) + '</small></td>' +
        '<td>' + decisionStatusPill(r.status) + '</td>' +
        '<td class="text-wrap small" style="min-width:190px">' + esc(r.decision_reason || '—') + evRef + '</td>' +
        '<td class="small">' + esc(r.approved_by_name || '—') + '<small class="d-block text-muted">Req: ' + esc(r.requested_by_name || '—') + '</small></td>' +
        '</tr>';
    }).join('');
    list.innerHTML = '<div class="table-responsive"><table class="table table-sm align-middle mb-0"><thead><tr><th>Request # &amp; Decided</th><th>Student Name &amp; ID</th><th>Billing Item</th><th class="text-end">Original vs Requested (Delta)</th><th>Status</th><th>Decision Remarks</th><th>Decided By</th></tr></thead><tbody>' + html + '</tbody></table></div>';
  };

  const loadRecent = async (forceRefresh = false) => {
    if (!forceRefresh && Array.isArray(recentCache)) {
      renderRecent(recentCache);
      return;
    }
    list.innerHTML = '<p class="text-muted small mb-0">Loading recent OR-03 correction decisions…</p>';
    try {
      const data = await call('list_recent_decisions', { limit: 20 });
      recentCache = Array.isArray(data?.decisions) ? data.decisions : [];
      if (activeTab === 'recent') renderRecent(recentCache);
    } catch (error) {
      if (activeTab === 'recent') {
        list.innerHTML = '<p class="text-danger small mb-0">' + esc(error.message) + '</p>';
      }
    }
  };

  const loadPending = async () => {
    list.innerHTML = '<p class="text-muted small mb-0">Loading OR-03 correction requests…</p>';
    try {
      const rows = await call('list_pending', { limit: 50 });
      if (badge) {
        const pendingCount = rows.filter((r) => r.status === 'PendingManagerReview').length;
        badge.textContent = `${pendingCount} Pending`;
      }
      if (activeTab !== 'pending') return;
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
            ? '<button type="button" class="btn btn-sm btn-primary w-100" data-post-id="' + esc(r.correction_request_id) + '"><i class="ti ti-send" aria-hidden="true"></i><span>Post Adjustment</span></button>'
            : '<input type="text" class="form-control form-control-sm mb-2" data-reason-for="' + esc(r.correction_request_id) + '" maxlength="500" placeholder="Mandatory decision remarks…">' +
              '<div class="d-flex flex-wrap gap-2"><button type="button" class="btn btn-sm btn-primary flex-grow-1" data-decision="approve" data-id="' + esc(r.correction_request_id) + '"><i class="ti ti-check" aria-hidden="true"></i><span>Approve &amp; Post</span></button>' +
              '<button type="button" class="btn btn-sm btn-outline-danger" data-decision="reject" data-id="' + esc(r.correction_request_id) + '"><i class="ti ti-x" aria-hidden="true"></i><span>Reject</span></button></div>') +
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
          recentCache = null;
          if (result.status === 'Posted') notify('success', `OR-03 adjustment #${id} approved and posted atomically.`);
          else if (result.status === 'ApprovedPendingPosting') notify('info', `OR-03 request #${id} approved; ready for posting.`);
          else if (result.status === 'Rejected') notify('info', `OR-03 request #${id} rejected. No financial record changed.`);
          else notify('warning', `OR-03 request #${id} became ${result.status}. No adjustment was posted.`);
          await loadPending();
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
          recentCache = null;
          notify('success', `OR-03 adjustment #${id} posted (${result.status}).`);
          await loadPending();
        } catch (error) {
          notify('error', error.message);
          button.disabled = false;
        }
      }));
    } catch (error) {
      if (activeTab === 'pending') {
        list.innerHTML = '<p class="text-danger small mb-0">' + esc(error.message) + '</p>';
      }
    }
  };

  const switchTab = (tab, forceRefresh = false) => {
    activeTab = tab === 'recent' ? 'recent' : 'pending';
    tabButtons.forEach((btn) => {
      const isActive = btn.dataset.corrTab === activeTab;
      btn.classList.toggle('is-active', isActive);
      btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
    });
    if (activeTab === 'recent') loadRecent(forceRefresh);
    else loadPending();
  };

  tabButtons.forEach((btn) => btn.addEventListener('click', () => switchTab(btn.dataset.corrTab, false)));

  const modal = document.getElementById('modalBillingCorrections');
  if (modal) {
    modal.addEventListener('shown.bs.modal', () => {
      recentCache = null;
      switchTab(activeTab, true);
    });
  }
  loadPending();
})();
