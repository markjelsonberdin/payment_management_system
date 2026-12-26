(function () {
    'use strict';

    const ALLOWED_MODAL_HASHES = new Set([
        '#modalBillingCorrections',
        '#modalCashierVoids',
        '#modalCashDiscrepancies',
        '#modalStudentCredits',
    ]);

    function openDeepLinkedApprovalModal() {
        const hash = window.location.hash || '';
        if (!ALLOWED_MODAL_HASHES.has(hash)) {
            return;
        }
        const modalEl = document.getElementById(hash.slice(1));
        if (!modalEl || !window.bootstrap || !window.bootstrap.Modal) {
            return;
        }

        const reminders = document.getElementById('managerTaskReminders');
        if (reminders && typeof reminders.scrollIntoView === 'function') {
            reminders.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        ALLOWED_MODAL_HASHES.forEach(function (allowedHash) {
            if (allowedHash === hash) {
                return;
            }
            const otherEl = document.getElementById(allowedHash.slice(1));
            if (otherEl && otherEl.classList.contains('show')) {
                const otherInstance = window.bootstrap.Modal.getInstance(otherEl);
                if (otherInstance) {
                    otherInstance.hide();
                }
            }
        });

        window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }

    if (document.readyState === 'complete') {
        openDeepLinkedApprovalModal();
    } else {
        window.addEventListener('load', openDeepLinkedApprovalModal);
    }
    window.addEventListener('hashchange', openDeepLinkedApprovalModal);
})();
