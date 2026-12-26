/** Payment History & Ledger filters and adjacent transaction detail panel. */
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('historyFilterForm');
    const loading = document.getElementById('historyLoadingState');
    const tableCard = document.getElementById('historyTableCard');
    const panel = document.getElementById('ledgerDetailPanel');
    const panelBody = document.getElementById('ledgerDetailBody');
    const panelReference = document.getElementById('ledgerDetailReference');
    const closeButton = document.getElementById('ledgerDetailClose');
    const backdrop = document.getElementById('ledgerDetailBackdrop');
    const mobilePanel = window.matchMedia('(max-width: 1199.98px)');
    let returnFocusTo = null;
    let inertedNodes = [];

    function setBackgroundInert(isInert) {
        if (!panel) return;
        if (!isInert) {
            inertedNodes.forEach(function (entry) { entry.node.inert = entry.wasInert; });
            inertedNodes = [];
            return;
        }
        if (inertedNodes.length) return;
        const candidates = [];
        let activeNode = panel;
        while (activeNode && activeNode !== document.body) {
            const parent = activeNode.parentElement;
            if (!parent) break;
            Array.from(parent.children).forEach(function (node) {
                if (node !== activeNode && node !== backdrop) candidates.push(node);
            });
            activeNode = parent;
        }
        inertedNodes = candidates.map(function (node) {
            const entry = { node: node, wasInert: node.inert };
            node.inert = true;
            return entry;
        });
    }

    function make(tag, className, content) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (content !== undefined && content !== null) node.textContent = String(content);
        return node;
    }

    function money(value, fallback) {
        if (value === null || value === undefined || value === '') return fallback || 'Not recorded';
        const raw = String(value).trim();
        const moneyFmt = window.SMS2MoneyFormat || null;
        if (moneyFmt && typeof moneyFmt.toCentavos === 'function' && typeof moneyFmt.formatCentavos === 'function') {
            const cents = moneyFmt.toCentavos(raw);
            if (cents !== null) {
                return cents < 0n
                    ? '-₱ ' + moneyFmt.formatCentavos(-cents)
                    : '₱ ' + moneyFmt.formatCentavos(cents);
            }
        }
        return fallback || 'Not recorded';
    }

    function formatStamp(value) {
        if (!value) return 'Not available';
        const raw = String(value).replace(' ', 'T');
        const hasZone = /(?:Z|[+-]\d{2}:?\d{2})$/i.test(raw);
        const date = new Date(hasZone ? raw : raw + '+08:00');
        if (Number.isNaN(date.getTime())) return String(value);
        return new Intl.DateTimeFormat('en-PH', {
            dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila'
        }).format(date) + ' PHT';
    }

    function section(title) {
        const sectionNode = make('section', 'ph-detail-section');
        sectionNode.appendChild(make('h3', 'ph-detail-section-title', title));
        return sectionNode;
    }

    function field(label, value, className) {
        const wrapper = make('div', className || '');
        wrapper.appendChild(make('span', 'ph-detail-field-label', label));
        wrapper.appendChild(make('span', 'ph-detail-field-value', value || 'Not available'));
        return wrapper;
    }

    function detailRow(label, value, emphasized) {
        const wrapper = make('div', 'ph-detail-allocation');
        wrapper.appendChild(make('span', 'small', label));
        wrapper.appendChild(make('strong', 'small text-end' + (emphasized ? ' text-primary' : ''), value));
        return wrapper;
    }

    function retryNote(message) {
        const note = make('p', 'ph-detail-note mt-3 mb-0');
        note.appendChild(document.createTextNode(message + ' '));
        const retry = make('a', '', 'Retry');
        retry.href = window.location.href;
        note.appendChild(retry);
        return note;
    }

    function statusBadge(status) {
        const styles = {
            Verified: ['is-success', 'ti-circle-check'],
            Pending: ['is-warning', 'ti-clock'],
            Rejected: ['is-danger', 'ti-circle-x'],
            Failed: ['is-muted', 'ti-alert-circle'],
            Cancelled: ['is-muted', 'ti-ban'],
            Expired: ['is-muted', 'ti-clock-off']
        };
        const [tone, icon] = styles[status] || ['is-muted', 'ti-help-circle'];
        const badge = make('span', 'payment-status ' + tone);
        const iconNode = make('i', 'ti ' + icon);
        iconNode.setAttribute('aria-hidden', 'true');
        badge.append(iconNode, document.createTextNode(' ' + (status || 'Unknown')));
        return badge;
    }

    function setMobileSemantics(isMobile) {
        if (!panel) return;
        panel.setAttribute('role', isMobile ? 'dialog' : 'complementary');
        if (isMobile) panel.setAttribute('aria-modal', 'true');
        else panel.removeAttribute('aria-modal');
        if (panel.classList.contains('is-open')) {
            document.body.classList.toggle('ph-detail-open', isMobile);
            setBackgroundInert(isMobile);
        }
    }

    function renderDetails(data) {
        panelBody.replaceChildren();
        panelReference.textContent = data.receipt_number
            ? 'OR ' + data.receipt_number
            : 'Reference ' + (data.reference_number || 'Not available');

        const hero = make('div', 'ph-detail-hero');
        const heroTop = make('div', 'ph-detail-hero__top');
        heroTop.append(
            make('span', '', 'Applied Allocation Amount'),
            make('span', '', data.payment_status || 'Recorded')
        );
        const heroVal = make('div', 'ph-detail-hero__val', data.amount === null ? 'Not posted' : money(data.amount));
        const heroSub = make('div', 'ph-detail-hero__sub', (data.receipt_number ? 'OR ' + data.receipt_number : 'No OR') + ' · ' + (data.reference_number || 'No reference'));
        hero.append(heroTop, heroVal, heroSub);
        panelBody.appendChild(hero);

        const student = section('Student & billing information');
        const studentGrid = make('div', 'row g-3');
        studentGrid.append(
            field('Student name', data.full_name, 'col-12'),
            field('Student number', data.student_number, 'col-6'),
            field('Course / program', data.course, 'col-6'),
            field('Academic year', data.academic_year, 'col-6'),
            field('Semester / term', data.semester, 'col-6')
        );
        if (data.billing_type) studentGrid.appendChild(field('Billing type', data.billing_type, 'col-12'));
        student.appendChild(studentGrid);
        panelBody.appendChild(student);

        const transaction = section('Payment transaction');
        const transactionGrid = make('div', 'row g-3');
        transactionGrid.append(
            field('Official receipt', data.receipt_number || 'No receipt recorded', 'col-6'),
            field('Reference', data.reference_number, 'col-6'),
            field('Payment channel', data.payment_channel, 'col-6'),
            field('Transaction type', data.transaction_type, 'col-6'),
            field('Status', '', 'col-6'),
            field('Reporting date (PHT)', formatStamp(data.recorded_at), 'col-6')
        );
        transactionGrid.lastElementChild.previousElementSibling.lastElementChild.replaceChildren(statusBadge(data.payment_status));
        transaction.appendChild(transactionGrid);
        if (data.detail_error) {
            transaction.appendChild(retryNote('Ledger allocation details are temporarily unavailable.'));
        }
        panelBody.appendChild(transaction);

        const allocations = section('Applied allocation breakdown');
        if (Number(data.allocation_review_count) > 0) {
            allocations.appendChild(make('p', 'ph-detail-warning mb-0',
                Number(data.allocation_review_count) + ' stored allocation record(s) are linked to this payment, but it does not meet the official posting rules. Allocation amounts are hidden from posted totals. An Accounting review is required; no records were changed.'
            ));
        } else if (data.detail_error) {
            allocations.appendChild(make('p', 'ph-detail-note mb-0', 'Allocation items could not be loaded. No allocation values are shown.'));
        } else if (Array.isArray(data.allocations) && data.allocations.length) {
            const moneyFmt = window.SMS2MoneyFormat || null;
            let allocationTotalCents = 0n;
            data.allocations.forEach(function (item) {
                if (moneyFmt && typeof moneyFmt.toCentavos === 'function') {
                    allocationTotalCents += moneyFmt.toCentavos(item.allocated_amount) ?? 0n;
                }
                allocations.appendChild(detailRow(item.fee_name || 'Fee item not named', money(item.allocated_amount), false));
            });
            const formattedTotal = (moneyFmt && typeof moneyFmt.formatCentavos === 'function')
                ? '₱' + moneyFmt.formatCentavos(allocationTotalCents)
                : money(0);
            allocations.appendChild(detailRow('Total allocation items', formattedTotal, true));
        } else {
            allocations.appendChild(make('p', 'ph-detail-note mb-0', data.payment_status === 'Verified'
                ? 'No allocation rows were returned for this transaction.'
                : 'No posted allocation is available while this payment is unverified.'));
        }
        panelBody.appendChild(allocations);

        const checkout = section('Payment amount breakdown');
        checkout.appendChild(detailRow('Applied to student balance', data.amount === null ? (data.allocations && data.allocations.length ? 'Not counted in collections' : 'Not posted') : money(data.amount), false));
        checkout.appendChild(detailRow('Processing fee', money(data.processing_fee, 'Not recorded / not applicable'), false));
        let payerTotal = 'Not recorded';
        let payerLabel = 'Checkout total';
        if (data.checkout_total !== null && data.checkout_total !== undefined) payerTotal = money(data.checkout_total);
        else if (data.cash_received !== null && data.cash_received !== undefined) {
            payerLabel = 'Cash received';
            payerTotal = money(data.cash_received);
        }
        checkout.appendChild(detailRow(payerLabel, payerTotal, true));
        if (data.change_amount !== null && data.change_amount !== undefined) {
            checkout.appendChild(detailRow('Change returned', money(data.change_amount), false));
        }
        panelBody.appendChild(checkout);

        const ledger = section('Current student ledger snapshot');
        if (data.detail_error || !data.ledger || !data.ledger.available) {
            ledger.appendChild(make('p', 'ph-detail-note mb-0', 'Current billing balances are unavailable. No ledger totals are inferred.'));
        } else {
            ledger.appendChild(make('p', 'ph-detail-note', 'This is the current whole-billing snapshot across fee categories; it is not the balance on the historical transaction date.'));
            ledger.appendChild(detailRow('Assessed billing', money(data.ledger.assessed_amount), false));
            const discountCents = window.SMS2MoneyFormat && typeof window.SMS2MoneyFormat.toCentavos === 'function'
                ? window.SMS2MoneyFormat.toCentavos(data.ledger.discount_amount)
                : null;
            if (discountCents !== null && discountCents > 0n) ledger.appendChild(detailRow('Discounts', money(data.ledger.discount_amount), false));
            ledger.appendChild(detailRow('Opening balance', money(data.ledger.opening_balance), false));
            ledger.appendChild(detailRow(data.ledger.is_cashier_scoped
                ? 'Walk-in payments verified by this cashier'
                : 'Verified payments applied to billing', money(data.ledger.payments_total), false));
            ledger.appendChild(detailRow('Current remaining balance · whole billing', money(data.ledger.closing_balance), true));
            if (data.ledger.is_cashier_scoped) {
                ledger.appendChild(make('p', 'ph-detail-note mt-2 mb-0', 'The payment total above is cashier-specific. Assessed billing and remaining balance cover the whole billing record, so those values have different scopes.'));
            }
        }
        panelBody.appendChild(ledger);

        const audit = section('Verification & audit information');
        const auditGrid = make('div', 'row g-3');
        auditGrid.append(
            field('Created', formatStamp(data.created_at), 'col-6'),
            field('Verified', data.verified_at ? formatStamp(data.verified_at) : 'Not verified', 'col-6'),
            field('Verifier', data.verified_by ? 'Staff ID #' + data.verified_by : 'Not recorded', 'col-6'),
            field('Payment date (legacy field)', data.payment_date || 'Not recorded', 'col-6'),
            field('Gateway environment', data.gateway_environment || 'Not recorded', 'col-6'),
            field('Remarks', data.remarks || 'No remarks', 'col-12')
        );
        audit.appendChild(auditGrid);
        panelBody.appendChild(audit);

        if (data.receipt_url) {
            const actions = make('div', 'd-flex justify-content-end mt-3');
            const receiptLink = make('a', 'btn btn-primary');
            receiptLink.href = data.receipt_url;
            receiptLink.target = '_blank';
            receiptLink.rel = 'noopener noreferrer';
            const printIcon = make('i', 'ti ti-printer me-1');
            printIcon.setAttribute('aria-hidden', 'true');
            receiptLink.append(printIcon, document.createTextNode('Print receipt'));
            actions.appendChild(receiptLink);
            panelBody.appendChild(actions);
        }
    }

    function openPanel(button, data) {
        if (!panel) return;
        returnFocusTo = button;
        renderDetails(data);
        panel.classList.remove('d-none');
        panel.classList.add('is-open');
        panel.parentElement.classList.add('is-detail-open');
        panel.setAttribute('aria-hidden', 'false');
        button.setAttribute('aria-expanded', 'true');
        const row = button.closest('tr');
        if (row) row.classList.add('is-selected');
        setMobileSemantics(mobilePanel.matches);
        if (mobilePanel.matches) {
            if (backdrop) backdrop.classList.add('is-visible');
        }
        if (mobilePanel.matches) closeButton.focus();
    }

    function closePanel() {
        if (!panel || !panel.classList.contains('is-open')) return;
        panel.classList.remove('is-open');
        panel.classList.add('d-none');
        panel.parentElement.classList.remove('is-detail-open');
        panel.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('ph-detail-open');
        setBackgroundInert(false);
        if (backdrop) backdrop.classList.remove('is-visible');
        document.querySelectorAll('.js-view-ledger[aria-expanded="true"]').forEach(function (button) {
            button.setAttribute('aria-expanded', 'false');
            const row = button.closest('tr');
            if (row) row.classList.remove('is-selected');
        });
        if (returnFocusTo && returnFocusTo.isConnected) returnFocusTo.focus();
    }

    function setNavigating() {
        if (loading) {
            loading.textContent = 'Updating transaction list…';
            loading.classList.remove('d-none');
        }
        if (tableCard) tableCard.setAttribute('aria-busy', 'true');
    }

    if (form) form.addEventListener('submit', setNavigating);
    document.querySelectorAll('.payment-pagination a.page-link, thead a.text-secondary').forEach(function (link) {
        link.addEventListener('click', setNavigating);
    });
    document.querySelectorAll('.js-view-ledger').forEach(function (button) {
        button.addEventListener('click', function () {
            let data;
            try {
                data = JSON.parse(button.getAttribute('data-ledger') || '{}');
            } catch (error) {
                openPanel(button, { detail_error: true });
                return;
            }
            document.querySelectorAll('.js-view-ledger').forEach(function (otherButton) {
                otherButton.setAttribute('aria-expanded', 'false');
                const row = otherButton.closest('tr');
                if (row) row.classList.remove('is-selected');
            });
            openPanel(button, data);
        });
    });
    if (closeButton) closeButton.addEventListener('click', closePanel);
    if (backdrop) backdrop.addEventListener('click', closePanel);
    document.addEventListener('keydown', function (event) {
        if (!panel || !panel.classList.contains('is-open')) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            closePanel();
            return;
        }
        if (event.key === 'Tab' && mobilePanel.matches) {
            const focusable = Array.from(panel.querySelectorAll('a[href], button:not([disabled]), [tabindex]:not([tabindex="-1"])'));
            if (!focusable.length) return;
            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (!panel.contains(document.activeElement)) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
            } else if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });
    mobilePanel.addEventListener('change', function (event) {
        setMobileSemantics(event.matches);
        if (backdrop) backdrop.classList.toggle('is-visible', event.matches && panel.classList.contains('is-open'));
        if (event.matches && panel && panel.classList.contains('is-open') && closeButton) closeButton.focus();
    });
});
