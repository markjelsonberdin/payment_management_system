/**
 * Shared page behaviour, switched on with data attributes:
 *   data-pms-print                     prints the page
 *   data-pms-details='{"title":...}'   opens smsPopup.details() with that JSON
 *   data-pms-submit                    submits the form when a select changes
 *   data-pms-go                        goes to the selected option's URL
 */
(function () {
    'use strict';

    document.addEventListener('click', function (event) {
        var trigger = event.target.closest('[data-pms-print], [data-pms-details]');
        if (!trigger) return;
        if (trigger.hasAttribute('data-pms-print')) {
            window.print();
            return;
        }
        var details;
        try {
            details = JSON.parse(trigger.getAttribute('data-pms-details') || '');
        } catch (error) {
            window.smsPopup.notify({ type: 'error', message: 'These details could not be opened.' });
            return;
        }
        window.smsPopup.details(details);
    });

    document.addEventListener('change', function (event) {
        var field = event.target;
        if (field.hasAttribute('data-pms-go') && field.value) window.location.assign(field.value);
        else if (field.hasAttribute('data-pms-submit') && field.form) field.form.requestSubmit();
    });
})();
