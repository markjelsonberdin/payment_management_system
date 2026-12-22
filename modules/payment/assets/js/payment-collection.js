document.addEventListener("DOMContentLoaded", function () {
    const moneyFormat = window.SMS2MoneyFormat;
    const btnSearch = document.getElementById('btnSearchStudent');
    const searchInput = document.getElementById('searchStudentNumber');
    const billingInfoBox = document.getElementById('studentBillingInfo');
    const paymentPanel = document.getElementById('paymentPanel');
    const inputAmountPaid = document.getElementById('inputAmountPaid');
    const lblChangeAmount = document.getElementById('lblChangeAmount');
    const btnProcess = document.getElementById('btnProcessPayment');
    const lookupErrorEl = document.getElementById('studentLookupError');

    function notify(type, title, message) {
        if (window.smsPopup && typeof window.smsPopup.notify === 'function') {
            window.smsPopup.notify({ type: type === 'danger' ? 'error' : type, title: title, message: message });
        }
    }

    function setLookupError(msg) {
        if (!lookupErrorEl) return;
        if (!msg) {
            lookupErrorEl.textContent = '';
            lookupErrorEl.classList.add('d-none');
            return;
        }
        lookupErrorEl.textContent = msg;
        lookupErrorEl.classList.remove('d-none');
    }

    let activeBalance = '0.00';
    const prefillStudent = new URLSearchParams(window.location.search).get('student_number');

    btnSearch.addEventListener('click', function () {
        let sn = searchInput.value.trim();
        if (!sn) return;
        if (!window.SMS2StudentSearch || !window.SMS2StudentSearch.isCompleteStudentNumber(sn)) {
            return;
        }

        fetch('../../api/fetch_collection_billing.php?student_number=' + encodeURIComponent(sn))
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    // Fill UI labels
                    document.getElementById('lblStudentName').textContent = data.name;
                    document.getElementById('lblStudentNo').textContent = data.student_number;
                    document.getElementById('lblCourseYear').textContent = data.course_year;
                    document.getElementById('lblBillingId').textContent = '#' + data.billing_id.toString().padStart(5, '0');
                    document.getElementById('lblBillingTerm').textContent = data.billing_type || 'Assessment';
                    document.getElementById('lblAcademicTerm').textContent = [data.academic_year, data.semester].filter(Boolean).join(' • ') || 'Not available';
                    document.getElementById('lblTotalAmount').textContent = '₱ ' + moneyFormat.formatDecimal(data.total_amount);
                    document.getElementById('lblRemainingBalance').textContent = '₱ ' + moneyFormat.formatDecimal(data.balance);

                    // Set hidden inputs
                    document.getElementById('inputBillingId').value = data.billing_id;
                    document.getElementById('inputStudentId').value = data.student_id;
                    activeBalance = data.balance;

                    // Unpaid Fees Breakdown Logic. Values originate in the database,
                    // so render them as text instead of interpolating them into HTML.
                    const breakdownContainer = document.getElementById('unpaidFeesContainer');
                    const breakdownList = document.getElementById('unpaidFeesList');
                    breakdownList.replaceChildren();

                    setLookupError('');
                    if (data.breakdown) {
                        if (data.breakdown.has_error) {
                            const errorNotice = document.createElement('div');
                            errorNotice.className = 'mgr-drawer-section small text-danger mb-0';
                            errorNotice.setAttribute('role', 'status');
                            errorNotice.textContent = data.breakdown.error_message || 'Billing details need review.';
                            breakdownList.appendChild(errorNotice);
                            breakdownContainer.classList.remove('d-none');

                            // Prevent payment processing because of inconsistency
                            paymentPanel.style.pointerEvents = 'none';
                            paymentPanel.classList.add('opacity-50');
                            notify('error', 'Billing Review Required', data.breakdown.error_message || 'Billing details need review.');
                            return;
                        } else if (data.breakdown.categories && data.breakdown.categories.length > 0) {
                            const categorySelect = document.getElementById('inputCategoryId');
                            if (categorySelect) {
                                categorySelect.replaceChildren(new Option('Select unpaid category', ''));
                                data.breakdown.categories.filter(cat => Number.isInteger(cat.category_id) && cat.category_id > 0).forEach(cat => {
                                    const option = document.createElement('option');
                                    option.value = cat.category_id;
                                    option.textContent = `${String(cat.category_name ?? '')} — ₱ ${moneyFormat.formatDecimal(cat.category_total)}`;
                                    categorySelect.appendChild(option);
                                });
                            }
                            let grandTotal = 0n;
                            (data.breakdown.ordered_categories ?? data.breakdown.categories).forEach(cat => {
                                const categoryTotal = moneyFormat.toCentavos(cat.category_total) ?? 0n;
                                grandTotal += categoryTotal;
                                const details = document.createElement('details');
                                details.className = 'mgr-drawer-section mb-2 p-0';
                                const summary = document.createElement('summary');
                                summary.className = 'd-flex justify-content-between align-items-center px-3 py-2 fw-semibold';
                                summary.style.cursor = 'pointer';
                                const categoryName = document.createElement('span');
                                categoryName.textContent = String(cat.category_name ?? 'Uncategorized');
                                const categoryAmount = document.createElement('span');
                                categoryAmount.className = 'text-danger mgr-tabular';
                                categoryAmount.textContent = `₱ ${moneyFormat.formatCentavos(categoryTotal)}`;
                                summary.append(categoryName, categoryAmount);
                                details.appendChild(summary);
                                const feeList = document.createElement('div');
                                feeList.className = 'border-top px-3 pt-2 pb-1';
                                cat.fees.forEach(fee => {
                                    const row = document.createElement('div');
                                    row.className = 'd-flex justify-content-between gap-2 align-items-start mb-2 small';
                                    const description = document.createElement('span');
                                    description.appendChild(document.createTextNode(String(fee.fee_name ?? 'Fee')));
                                    if (fee.source_context) {
                                        const source = document.createElement('span');
                                        source.className = 'mgr-status-pill is-neutral ms-1';
                                        source.textContent = String(fee.source_context);
                                        description.appendChild(source);
                                    }
                                    const remaining = document.createElement('strong');
                                    remaining.className = 'mgr-tabular';
                                    remaining.textContent = `₱ ${moneyFormat.formatDecimal(fee.remaining_amount)}`;
                                    row.append(description, remaining);
                                    feeList.appendChild(row);
                                });
                                details.appendChild(feeList);
                                breakdownList.appendChild(details);
                            });
                            const totalRow = document.createElement('div');
                            totalRow.className = 'd-flex justify-content-between align-items-center mt-3 pt-2 border-top';
                            const totalLabel = document.createElement('span');
                            totalLabel.className = 'fw-bolder';
                            totalLabel.textContent = 'TOTAL OUTSTANDING';
                            const totalAmount = document.createElement('span');
                            totalAmount.className = 'fw-bolder text-danger mgr-tabular';
                            totalAmount.textContent = `₱ ${moneyFormat.formatCentavos(grandTotal)}`;
                            totalRow.append(totalLabel, totalAmount);
                            breakdownList.appendChild(totalRow);
                            breakdownContainer.classList.remove('d-none');
                        } else {
                            breakdownContainer.classList.add('d-none');
                        }
                    } else {
                        breakdownContainer.classList.add('d-none');
                    }

                    // Unlock right panel
                    billingInfoBox.classList.remove('d-none');
                    paymentPanel.style.pointerEvents = 'auto';
                    paymentPanel.classList.remove('opacity-50');

                    inputAmountPaid.value = '';
                    lblChangeAmount.textContent = '₱ 0.00';
                    btnProcess.disabled = true;
                } else {
                    const notFoundMsg = data.message || 'Student record not found.';
                    setLookupError(notFoundMsg);
                    notify('warning', 'Student Lookup', notFoundMsg);
                    billingInfoBox.classList.add('d-none');
                    paymentPanel.style.pointerEvents = 'none';
                    paymentPanel.classList.add('opacity-50');
                }
            })
            .catch(() => {
                const errMsg = 'Unable to reach billing lookup service. Please try again.';
                setLookupError(errMsg);
                notify('error', 'Lookup Failed', errMsg);
            });
    });

    const paymentContextSelect = document.getElementById('inputPaymentContext');
    const categoryWrapper = document.getElementById('categorySelectionWrapper');
    const categorySelectEl = document.getElementById('inputCategoryId');
    if (paymentContextSelect && categoryWrapper) {
        const syncCategoryVisibility = function () {
            const isCategoryMode = paymentContextSelect.value === 'CATEGORY_PRIORITY';
            categoryWrapper.classList.toggle('d-none', !isCategoryMode);
            if (categorySelectEl) {
                categorySelectEl.required = isCategoryMode;
                if (!isCategoryMode) categorySelectEl.value = '';
            }
        };
        paymentContextSelect.addEventListener('change', syncCategoryVisibility);
        syncCategoryVisibility();
    }

    const inputCashReceived = document.getElementById('inputCashReceived');

    // Validation & Change Computation
    function validateAndCompute() {
        const applied = moneyFormat.toCentavos(inputAmountPaid.value) ?? 0n;
        const cash = moneyFormat.toCentavos(inputCashReceived.value) ?? 0n;

        // Reset state
        btnProcess.disabled = true;
        
        if (applied <= 0n) {
            lblChangeAmount.textContent = '₱ 0.00';
            lblChangeAmount.className = 'fw-bolder fs-5 mgr-tabular';
            return;
        }

        // 1. Validate Amount Applied against Balance
        if (applied > (moneyFormat.toCentavos(activeBalance) ?? 0n)) {
            lblChangeAmount.textContent = 'Error: Applied amount exceeds balance!';
            lblChangeAmount.className = 'fw-bold small text-danger';
            return;
        }

        // 2. Compute Change if Cash is provided
        if (inputCashReceived.value !== '') {
            if (cash < applied) {
                lblChangeAmount.textContent = 'Error: Cash received is insufficient!';
                lblChangeAmount.className = 'fw-bold small text-danger';
                return;
            }
            let change = cash - applied;
            lblChangeAmount.textContent = '₱ ' + moneyFormat.formatCentavos(change);
            lblChangeAmount.className = 'fw-bolder fs-5 text-success mgr-tabular';
        } else {
            lblChangeAmount.textContent = '₱ 0.00';
            lblChangeAmount.className = 'fw-bolder fs-5 mgr-tabular';
        }

        // All good
        btnProcess.disabled = false;
    }

    inputAmountPaid.addEventListener('input', validateAndCompute);
    if (inputCashReceived) {
        inputCashReceived.addEventListener('input', validateAndCompute);
    }
    if (prefillStudent) {
        searchInput.value = prefillStudent;
        btnSearch.click();
    }

    // The browser only presents a review; PHP remains authoritative for validation and allocation.
    const paymentForm = document.getElementById('paymentForm');
    const reviewModalElement = document.getElementById('paymentReviewModal');
    const confirmPaymentButton = document.getElementById('btnConfirmPayment');
    if (paymentForm && reviewModalElement && confirmPaymentButton && window.bootstrap) {
        const reviewModal = new bootstrap.Modal(reviewModalElement);
        const money = cents => '₱ ' + moneyFormat.formatCentavos(cents);
        paymentForm.addEventListener('submit', function (event) {
            if (paymentForm.dataset.confirmed === '1') return;
            event.preventDefault();
            const applied = moneyFormat.toCentavos(inputAmountPaid.value) ?? 0n;
            const cash = moneyFormat.toCentavos(inputCashReceived.value) ?? applied;
            const selectedCategory = document.getElementById('inputCategoryId');
            const context = selectedCategory && selectedCategory.value ? selectedCategory.options[selectedCategory.selectedIndex].text : 'General allocation';
            document.getElementById('reviewStudent').textContent = document.getElementById('lblStudentName').textContent + ' (' + document.getElementById('lblStudentNo').textContent + ')';
            document.getElementById('reviewContext').textContent = context;
            document.getElementById('reviewBalance').textContent = '₱ ' + moneyFormat.formatDecimal(activeBalance);
            document.getElementById('reviewAmount').textContent = money(applied);
            document.getElementById('reviewCash').textContent = money(cash);
            document.getElementById('reviewChange').textContent = money(cash - applied);
            document.getElementById('reviewCashier').textContent = paymentForm.dataset.cashierName || 'Authenticated cashier';
            reviewModal.show();
        });
        confirmPaymentButton.addEventListener('click', function () {
            confirmPaymentButton.disabled = true;
            confirmPaymentButton.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Processing...';
            btnProcess.disabled = true;
            paymentForm.dataset.confirmed = '1';
            paymentForm.submit();
        });
        reviewModalElement.addEventListener('hidden.bs.modal', function () {
            if (paymentForm.dataset.confirmed !== '1') confirmPaymentButton.disabled = false;
        });
    }
});
