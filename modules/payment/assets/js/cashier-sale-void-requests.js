(() => {
  'use strict';
  const app = document.getElementById('cashierVoidRequestsApp');
  if (!app) return;
  const api = app.dataset.api;
  const linesNode = document.getElementById('cashierVoidAvailableLines');
  const requestsNode = document.getElementById('cashierVoidMyRequests');
  const kpiEligible = document.getElementById('voidKpiEligible');
  const kpiPending = document.getElementById('voidKpiPending');
  const kpiApproved = document.getElementById('voidKpiApproved');
  const moneyFmt = window.SMS2MoneyFormat || null;
  let csrf = app.dataset.csrf || '';

  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
  const money = (value) => {
    if (moneyFmt && typeof moneyFmt.formatDecimal === 'function') {
      return '₱ ' + moneyFmt.formatDecimal(String(value ?? '0.00'));
    }
    return '₱ ' + String(value ?? '0.00');
  };
  const notify = (type, title, message) => {
    if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
      window.smsPopup.notify({ type: type === 'danger' ? 'error' : type, title: title, message: message });
    }
  };
  const confirmAction = async (opts) => {
    if (window.smsPopup && typeof window.smsPopup.confirm === 'function') {
      return await window.smsPopup.confirm(opts);
    }
    return false;
  };
  const statusPill = (status) => {
    const tone = status === 'Approved' ? 'is-success'
      : status === 'Rejected' ? 'is-neutral'
      : status === 'Executed' ? 'is-info'
      : 'is-warning';
    return `<span class="mgr-status-pill ${tone}">${esc(status)}</span>`;
  };

  const call = async (action, payload = {}) => {
    const response = await fetch(api, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ action, ...payload })
    });
    const body = await response.json();
    if (!response.ok || !body.ok) throw new Error(body.message || body.error || 'School Sale void request failed.');
    if (body.csrf_token) csrf = body.csrf_token;
    const notice = document.getElementById('cashierVoidNotice');
    if (notice && body.data?.audit_status) {
      notice.textContent = body.data.audit_status === 'delivered'
        ? 'Action saved and audit event delivered.'
        : 'Action saved; audit event delivery status: ' + body.data.audit_status + '. The durable outbox will retry if needed.';
      notice.className = 'small mb-2 ' + (body.data.audit_status === 'delivered' ? 'text-success' : 'text-warning');
    }
    return body.data;
  };

  const bindLineActions = () => {
    linesNode.querySelectorAll('[data-void-request]').forEach((button) => {
      button.addEventListener('click', async () => {
        const lineId = Number(button.dataset.voidRequest);
        const scope = button.dataset.voidScope || 'desktop';
        const reasonInput = linesNode.querySelector(`[data-void-reason="${lineId}"][data-void-scope="${scope}"]`)
          || linesNode.querySelector(`[data-void-reason="${lineId}"]`);
        const reason = (reasonInput?.value || '').trim();
        if (!reason) {
          notify('warning', 'Reason Required', 'Enter a documented reason before submitting the void request.');
          reasonInput?.focus();
          return;
        }
        const ok = await confirmAction({
          title: 'Submit School Sale Void Request',
          message: 'Submit this full-line School Sale cash-refund request for independent Accounting Manager approval?',
          actionLabel: 'Submit Request',
          tone: 'warning'
        });
        if (!ok) return;
        button.disabled = true;
        try {
          await call('request', { cash_sale_line_id: lineId, reason });
          notify('success', 'Void Request Submitted', 'Submitted to the Accounting Manager approval queue.');
          await refresh();
        } catch (error) {
          notify('error', 'Void Request Failed', error.message);
          button.disabled = false;
        }
      });
    });
  };

  const renderLines = (lines) => {
    if (kpiEligible) kpiEligible.textContent = String(lines.length);
    if (!lines.length) {
      linesNode.innerHTML = `<div class="mgr-modal-empty">
        <span class="mgr-modal-empty__icon"><i class="ti ti-circle-check" aria-hidden="true"></i></span>
        <h3>No Eligible Sale Lines</h3>
        <p>No eligible completed School Sale lines are available for a new void request.</p>
      </div>`;
      return;
    }

    const desktopHtml = `<div class="table-responsive mgr-desktop-table"><table class="table table-hover align-middle mb-0">
      <thead><tr><th>Student / Receipt</th><th>Item</th><th class="text-center">Qty</th><th class="text-end">Unit Price</th><th class="text-end">Refund</th><th>Reason</th><th class="text-end">Action</th></tr></thead>
      <tbody>${lines.map((line) => `<tr>
        <td><span class="fw-semibold mgr-tabular">${esc(line.student_number)}</span><small class="d-block text-muted">${esc(line.full_name)} · OR ${esc(line.receipt_number)}</small></td>
        <td><span class="fw-semibold">${esc(line.item_name_snapshot)}</span>${line.variant_name_snapshot ? '<small class="d-block text-muted">' + esc(line.variant_name_snapshot) + '</small>' : ''}</td>
        <td class="text-center mgr-tabular">${Number(line.quantity)}</td>
        <td class="text-end mgr-tabular">${money(line.unit_price_snapshot)}</td>
        <td class="text-end fw-semibold mgr-tabular">${money(line.line_total)}</td>
        <td><input class="form-control form-control-sm" maxlength="500" data-void-reason="${Number(line.cash_sale_line_id)}" data-void-scope="desktop" placeholder="Reason required"></td>
        <td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger" data-void-request="${Number(line.cash_sale_line_id)}" data-void-scope="desktop"><i class="ti ti-receipt-refund" aria-hidden="true"></i><span>Request void</span></button></td>
      </tr>`).join('')}</tbody></table></div>`;

    const mobileHtml = `<div class="mgr-mobile-cards">${lines.map((line) => `<div class="mgr-mobile-card">
      <div class="mgr-mobile-card__row">
        <strong class="text-primary mgr-tabular">OR ${esc(line.receipt_number)}</strong>
        <strong class="mgr-tabular">${money(line.line_total)}</strong>
      </div>
      <div class="fw-semibold mt-1">${esc(line.item_name_snapshot)}${line.variant_name_snapshot ? ' · ' + esc(line.variant_name_snapshot) : ''} (Qty ${Number(line.quantity)})</div>
      <div class="mgr-mobile-card__meta">${esc(line.full_name)} (${esc(line.student_number)}) · Unit ${money(line.unit_price_snapshot)}</div>
      <div class="mt-2 d-flex flex-column gap-2">
        <input class="form-control form-control-sm" maxlength="500" data-void-reason="${Number(line.cash_sale_line_id)}" data-void-scope="mobile" placeholder="Mandatory void reason">
        <button type="button" class="btn btn-sm btn-outline-danger w-100" data-void-request="${Number(line.cash_sale_line_id)}" data-void-scope="mobile"><i class="ti ti-receipt-refund" aria-hidden="true"></i><span>Request Void</span></button>
      </div>
    </div>`).join('')}</div>`;

    linesNode.innerHTML = desktopHtml + mobileHtml;
    bindLineActions();
  };

  const renderRequests = (requests) => {
    const pendingCount = requests.filter((r) => r.status === 'Pending').length;
    const approvedCount = requests.filter((r) => r.status === 'Approved').length;
    if (kpiPending) kpiPending.textContent = String(pendingCount);
    if (kpiApproved) kpiApproved.textContent = String(approvedCount);

    if (!requests.length) {
      requestsNode.innerHTML = `<div class="mgr-modal-empty">
        <span class="mgr-modal-empty__icon"><i class="ti ti-receipt-refund" aria-hidden="true"></i></span>
        <h3>All Caught Up</h3>
        <p>You have no School Sale void requests recorded.</p>
      </div>`;
      return;
    }

    const desktopHtml = `<div class="table-responsive mgr-desktop-table"><table class="table table-hover align-middle mb-0">
      <thead><tr><th>Request</th><th>Item / Student</th><th class="text-end">Refund</th><th>Reason / Decision</th><th>Status</th><th class="text-end">Action</th></tr></thead>
      <tbody>${requests.map((request) => `<tr>
        <td class="fw-bold text-primary mgr-tabular">#${Number(request.request_id)}<small class="d-block text-muted fw-normal">OR ${esc(request.receipt_number)}</small></td>
        <td><span class="fw-semibold">${esc(request.item_name_snapshot)}</span>${request.variant_name_snapshot ? '<small class="d-block text-muted">' + esc(request.variant_name_snapshot) + '</small>' : ''}<small class="d-block text-muted mgr-tabular">${esc(request.student_number)} · ${esc(request.full_name)}</small></td>
        <td class="text-end fw-semibold mgr-tabular">${money(request.refund_total)}</td>
        <td class="small">${esc(request.reason)}${request.decision_note ? `<small class="d-block text-muted">Manager: ${esc(request.decision_note)}</small>` : ''}${request.refund_slip_number ? `<small class="d-block text-muted mgr-tabular">Refund slip: ${esc(request.refund_slip_number)}</small>` : ''}</td>
        <td>${statusPill(request.status)}</td>
        <td class="text-end">${request.status === 'Approved' ? `<button type="button" class="btn btn-sm btn-danger" data-void-execute="${Number(request.request_id)}"><i class="ti ti-cash-banknote" aria-hidden="true"></i><span>Execute cash refund</span></button>` : request.status === 'Executed' ? '<small class="text-muted">Refund slip recorded</small>' : '<small class="text-muted">—</small>'}</td>
      </tr>`).join('')}</tbody></table></div>`;

    const mobileHtml = `<div class="mgr-mobile-cards">${requests.map((request) => `<div class="mgr-mobile-card">
      <div class="mgr-mobile-card__row">
        <strong class="text-primary mgr-tabular">Request #${Number(request.request_id)} · OR ${esc(request.receipt_number)}</strong>
        ${statusPill(request.status)}
      </div>
      <div class="fw-semibold mt-1">${esc(request.item_name_snapshot)}${request.variant_name_snapshot ? ' · ' + esc(request.variant_name_snapshot) : ''}</div>
      <div class="mgr-mobile-card__meta">${esc(request.full_name)} (${esc(request.student_number)}) · ${esc(request.reason)}</div>
      <div class="mgr-mobile-card__row mt-2">
        <strong class="mgr-tabular">${money(request.refund_total)}</strong>
        ${request.status === 'Approved' ? `<button type="button" class="btn btn-sm btn-danger" data-void-execute="${Number(request.request_id)}"><i class="ti ti-cash-banknote" aria-hidden="true"></i><span>Execute Refund</span></button>` : request.refund_slip_number ? `<small class="text-muted mgr-tabular">Slip: ${esc(request.refund_slip_number)}</small>` : ''}
      </div>
    </div>`).join('')}</div>`;

    requestsNode.innerHTML = desktopHtml + mobileHtml;
    requestsNode.querySelectorAll('[data-void-execute]').forEach((button) => {
      button.addEventListener('click', async () => {
        const requestId = Number(button.dataset.voidExecute);
        const ok = await confirmAction({
          title: 'Execute Physical Cash Refund',
          message: 'Confirm that the full cash refund is physically ready to be handed back? This records an immutable refund slip and line reversal.',
          actionLabel: 'Confirm Cash Refund',
          tone: 'danger'
        });
        if (!ok) return;
        button.disabled = true;
        try {
          await call('execute', { request_id: requestId });
          notify('success', 'Cash Refund Executed', 'Immutable refund slip and reversal recorded.');
          await refresh();
        } catch (error) {
          notify('error', 'Refund Execution Failed', error.message);
          button.disabled = false;
        }
      });
    });
  };

  const refresh = async () => {
    linesNode.innerHTML = '<p class="small text-muted mb-0">Loading eligible sale lines…</p>';
    requestsNode.innerHTML = '<p class="small text-muted mb-0">Loading your requests…</p>';
    try {
      const [lines, requests] = await Promise.all([call('available_lines'), call('my_requests')]);
      renderLines(lines.lines || []);
      renderRequests(requests.requests || []);
    } catch (error) {
      linesNode.innerHTML = `<div class="mgr-modal-empty">
        <span class="mgr-modal-empty__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span>
        <h3>Unable to Load Void Requests</h3>
        <p>${esc(error.message)}</p>
      </div>`;
      requestsNode.innerHTML = '';
      notify('error', 'Load Error', error.message);
    }
  };
  refresh();
})();
