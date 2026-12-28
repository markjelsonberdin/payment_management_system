(() => {
  'use strict';

  const app = document.getElementById('billingCorrectionRequestApp');
  const form = document.getElementById('billingCorrectionRequestForm');
  const notice = document.getElementById('billingCorrectionRequestNotice');
  if (!app || !form || !notice) {
    return;
  }

  function notify(type, title, message) {
    if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
      window.smsPopup.notify({ type: type, title: title, message: message });
    }
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const data = new FormData(form);
    const billingItemId = Number(data.get('billing_item_id') || 0);
    const requestedAmount = String(data.get('requested_amount') || '').trim();
    const evidenceReference = String(data.get('evidence_reference') || '').trim();
    const evidenceFileRef = String(data.get('evidence_file_ref') || '').trim();
    const reason = String(data.get('reason') || '').trim();

    if (!Number.isInteger(billingItemId) || billingItemId <= 0) {
      const msg = 'Select a valid billing item to correct.';
      notice.textContent = msg;
      notify('warning', 'Billing Item Required', msg);
      return;
    }
    if (!/^\d+(?:\.\d{1,2})?$/.test(requestedAmount)) {
      const msg = 'Enter a non-negative peso amount (0.00 or higher, up to two decimal places).';
      notice.textContent = msg;
      notify('warning', 'Invalid Amount', msg);
      return;
    }
    if (!evidenceReference || evidenceReference.length > 120) {
      const msg = 'Evidence Reference is required (1 to 120 characters).';
      notice.textContent = msg;
      notify('warning', 'Evidence Reference Required', msg);
      return;
    }
    if (!evidenceFileRef || evidenceFileRef.length > 255) {
      const msg = 'Evidence Document / File Reference is required (1 to 255 characters).';
      notice.textContent = msg;
      notify('warning', 'Evidence Document Required', msg);
      return;
    }
    if (!reason || reason.length > 500) {
      const msg = 'Correction reason is required (1 to 500 characters).';
      notice.textContent = msg;
      notify('warning', 'Reason Required', msg);
      return;
    }

    const payload = {
      action: 'request_amount_change',
      billing_item_id: billingItemId,
      requested_amount: requestedAmount,
      evidence_reference: evidenceReference,
      evidence_file_ref: evidenceFileRef,
      reason: reason,
    };

    const button = form.querySelector('button[type="submit"]');
    if (button) {
      button.disabled = true;
    }
    notice.textContent = 'Submitting OR-03 correction request…';

    try {
      const response = await fetch(app.dataset.api, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': app.dataset.csrf || '',
        },
        body: JSON.stringify(payload),
      });
      const body = await response.json();
      if (!response.ok || !body.ok) {
        throw new Error(body.message || body.error || 'Correction request could not be submitted.');
      }
      if (body.csrf_token) {
        app.dataset.csrf = body.csrf_token;
      }
      const successMsg = 'OR-03 Request #' + body.data.correction_request_id + ' submitted for Accounting Manager review. Balances remain unchanged until approved and posted.';
      notice.textContent = successMsg;
      notify('success', 'Correction Request Submitted', successMsg);
      form.reset();
    } catch (error) {
      const errMsg = (error && error.message) ? error.message : 'Correction request could not be submitted.';
      notice.textContent = errMsg;
      notify('error', 'Submission Failed', errMsg);
    } finally {
      if (button) {
        button.disabled = false;
      }
    }
  });
})();
