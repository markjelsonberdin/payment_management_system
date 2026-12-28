document.addEventListener("DOMContentLoaded", function () {
    const moneyFormat = window.SMS2MoneyFormat;
    const btnSearch = document.getElementById('btnSearchStudent');
    const searchInput = document.getElementById('searchStudentNumber');
    const searchDropdown = document.getElementById('studentSearchDropdown');
    const billingInfoBox = document.getElementById('studentBillingInfo');
    const paymentPanel = document.getElementById('paymentPanel');
    const inputAmountPaid = document.getElementById('inputAmountPaid');
    const inputCashReceived = document.getElementById('inputCashReceived');
    const lblChangeAmount = document.getElementById('lblChangeAmount');
    const cashChangePreview = document.getElementById('cashChangePreview');
    const btnProcess = document.getElementById('btnProcessPayment');
    const lookupErrorEl = document.getElementById('studentLookupError');
    const billingTermSelectorWrap = document.getElementById('billingTermSelectorWrap');
    const billingTermSelect = document.getElementById('billingTermSelect');
    const termStatusBadge = document.getElementById('studentTermStatusBadge');
    const adjustmentStrip = document.getElementById('billingAdjustmentStrip');
    const btnQuickEnrollmentMin = document.getElementById('btnQuickEnrollmentMin');
    const waterfallPreview = document.getElementById('allocationWaterfallPreview');
    const waterfallScopeMeta = document.getElementById('allocationWaterfallScopeMeta');
    const waterfallWarning = document.getElementById('allocationWaterfallWarning');
    const waterfallList = document.getElementById('allocationWaterfallList');
    const paymentContextSelect = document.getElementById('inputPaymentContext');
    const categoryWrapper = document.getElementById('categorySelectionWrapper');
    const categorySelectEl = document.getElementById('inputCategoryId');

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

    function centavosToInputDecimal(cents) {
        const safe = cents < 0n ? 0n : cents;
        return (safe / 100n).toString() + '.' + (safe % 100n).toString().padStart(2, '0');
    }

    function hideSearchDropdown() {
        if (!searchDropdown) return;
        searchDropdown.classList.add('d-none');
        searchDropdown.replaceChildren();
    }

    let activeBalance = '0.00';
    let activeBillingData = null;
    let activeStudentNumber = '';
    let orderedFeeItems = [];
    let searchDebounceTimer = null;
    let searchRequestToken = 0;

    function renderTermStatusBadge(termStatus) {
        if (!termStatusBadge) return;
        const normalized = String(termStatus || '').toUpperCase();
        if (!normalized || normalized === 'LEGACY') {
            termStatusBadge.classList.add('d-none');
            termStatusBadge.textContent = '';
            return;
        }
        termStatusBadge.textContent = normalized;
        let tone = 'is-neutral';
        if (normalized === 'OPEN') tone = 'is-success';
        else if (normalized === 'CLOSED' || normalized === 'ARCHIVED') tone = 'is-warning';
        termStatusBadge.className = 'mgr-status-pill ' + tone;
    }

    function renderAdjustmentStrip(authSummary) {
        if (!adjustmentStrip) return;
        if (!authSummary || !authSummary.has_adjustments_or_credits) {
            adjustmentStrip.classList.add('d-none');
            return;
        }
        const origEl = document.getElementById('lblAdjOriginal');
        const debitWrap = document.getElementById('lblAdjDebitWrap');
        const debitEl = document.getElementById('lblAdjDebit');
        const creditWrap = document.getElementById('lblAdjCreditWrap');
        const creditEl = document.getElementById('lblAdjCredit');
        const studentCreditWrap = document.getElementById('lblAdjStudentCreditWrap');
        const studentCreditEl = document.getElementById('lblAdjStudentCredit');

        const debitCents = moneyFormat.toCentavos(authSummary.debit_adjustments) ?? 0n;
        const creditCents = moneyFormat.toCentavos(authSummary.credit_adjustments) ?? 0n;
        const appCents = moneyFormat.toCentavos(authSummary.credit_applications) ?? 0n;

        if (origEl) origEl.textContent = '₱ ' + moneyFormat.formatDecimal(authSummary.original_gross);
        if (debitWrap && debitEl) {
            debitWrap.classList.toggle('d-none', debitCents <= 0n);
            debitEl.textContent = '+₱ ' + moneyFormat.formatCentavos(debitCents);
        }
        if (creditWrap && creditEl) {
            creditWrap.classList.toggle('d-none', creditCents <= 0n);
            creditEl.textContent = '-₱ ' + moneyFormat.formatCentavos(creditCents);
        }
        if (studentCreditWrap && studentCreditEl) {
            studentCreditWrap.classList.toggle('d-none', appCents <= 0n);
            studentCreditEl.textContent = '-₱ ' + moneyFormat.formatCentavos(appCents);
        }
        adjustmentStrip.classList.remove('d-none');
    }

    function renderMultiTermSelector(unpaidBillings, activeBillingId) {
        if (!billingTermSelectorWrap || !billingTermSelect) return;
        if (!Array.isArray(unpaidBillings) || unpaidBillings.length <= 1) {
            billingTermSelectorWrap.classList.add('d-none');
            billingTermSelect.replaceChildren();
            return;
        }
        billingTermSelect.replaceChildren();
        unpaidBillings.forEach(function (term) {
            const opt = document.createElement('option');
            opt.value = String(term.billing_id);
            const termTag = term.term_status && term.term_status !== 'LEGACY' ? ' [' + String(term.term_status) + ']' : '';
            opt.textContent = [term.academic_year, term.semester].filter(Boolean).join(' ') + termTag
                + ' (' + String(term.billing_type || 'Assessment') + ') — ₱ ' + moneyFormat.formatDecimal(term.outstanding_balance);
            if (String(term.billing_id) === String(activeBillingId)) {
                opt.selected = true;
            }
            billingTermSelect.appendChild(opt);
        });
        billingTermSelectorWrap.classList.remove('d-none');
    }

    function getActiveScopeInfo() {
        const balanceCents = moneyFormat.toCentavos(activeBalance) ?? 0n;
        if (!activeBillingData) {
            return { items: [], scopeCapCents: 0n, minRequiredCents: 0n, scopeError: '', label: 'General Priority' };
        }
        const mode = paymentContextSelect ? paymentContextSelect.value : 'GENERAL_PRIORITY';
        if (mode === 'ENROLLMENT_PRIORITY') {
            if (String(activeBillingData.billing_type || '') !== 'Enrollment') {
                return {
                    items: [],
                    scopeCapCents: 0n,
                    minRequiredCents: 0n,
                    scopeError: 'Enrollment Priority Mode applies only to Enrollment billings.',
                    label: 'Enrollment Priority'
                };
            }
            const enrollItems = orderedFeeItems.filter(function (f) { return Boolean(f.in_enrollment_priority); });
            const scopeCents = moneyFormat.toCentavos(activeBillingData.enrollment_scope_remaining) ?? 0n;
            const minCents = moneyFormat.toCentavos(activeBillingData.enrollment_minimum) ?? 0n;
            return {
                items: enrollItems,
                scopeCapCents: scopeCents,
                minRequiredCents: minCents,
                scopeError: scopeCents <= 0n ? 'No eligible enrollment-priority items remain on this billing.' : '',
                label: 'Enrollment Priority'
            };
        }
        if (mode === 'CATEGORY_PRIORITY') {
            const selectedCat = categorySelectEl ? String(categorySelectEl.value || '') : '';
            if (!selectedCat) {
                return {
                    items: [],
                    scopeCapCents: 0n,
                    minRequiredCents: 0n,
                    scopeError: 'Select a specific fee category to preview allocation.',
                    label: 'Designated Category'
                };
            }
            const catItems = orderedFeeItems.filter(function (f) {
                return f.category_id !== null && String(f.category_id) === selectedCat && f.fee_catalog_group_id === null;
            });
            let sum = 0n;
            catItems.forEach(function (f) {
                sum += moneyFormat.toCentavos(f.remaining_amount) ?? 0n;
            });
            const capped = sum > balanceCents ? balanceCents : sum;
            const catLabel = categorySelectEl && categorySelectEl.selectedIndex >= 0
                ? categorySelectEl.options[categorySelectEl.selectedIndex].text
                : 'Designated Category';
            return {
                items: catItems,
                scopeCapCents: capped,
                minRequiredCents: 0n,
                scopeError: capped <= 0n ? 'No unpaid fees remain in the selected category.' : '',
                label: catLabel
            };
        }
        return {
            items: orderedFeeItems.slice(),
            scopeCapCents: balanceCents,
            minRequiredCents: 0n,
            scopeError: '',
            label: 'General Priority'
        };
    }

    function renderAllocationWaterfall(appliedCents) {
        if (!waterfallPreview || !waterfallList || !waterfallWarning || !waterfallScopeMeta) return { blocked: false };
        if (!activeBillingData) {
            waterfallPreview.classList.add('d-none');
            return { blocked: false };
        }
        const scope = getActiveScopeInfo();
        waterfallPreview.classList.remove('d-none');
        waterfallScopeMeta.textContent = 'Scope Payable: ₱ ' + moneyFormat.formatCentavos(scope.scopeCapCents);
        waterfallList.replaceChildren();
        waterfallWarning.textContent = '';
        waterfallWarning.classList.add('d-none');

        let warningMsg = '';
        let blocked = false;
        if (scope.scopeError) {
            warningMsg = scope.scopeError;
            blocked = true;
        } else if (appliedCents > 0n) {
            if (appliedCents > scope.scopeCapCents) {
                warningMsg = 'Amount exceeds the payable balance for ' + scope.label + ' (₱ ' + moneyFormat.formatCentavos(scope.scopeCapCents) + ').';
                blocked = true;
            } else if (scope.minRequiredCents > 0n && appliedCents < scope.minRequiredCents) {
                if (scope.scopeCapCents < 100000n) {
                    warningMsg = 'Enrollment payment must be exactly the remaining enrollment balance of ₱ ' + moneyFormat.formatCentavos(scope.scopeCapCents) + '.';
                } else {
                    warningMsg = 'Enrollment payment must be at least ₱ ' + moneyFormat.formatCentavos(scope.minRequiredCents) + '.';
                }
                blocked = true;
            }
        }

        if (warningMsg) {
            waterfallWarning.textContent = warningMsg;
            waterfallWarning.classList.remove('d-none');
        }

        if (appliedCents <= 0n || scope.items.length === 0) {
            const hint = document.createElement('div');
            hint.className = 'text-muted';
            hint.textContent = appliedCents <= 0n
                ? 'Enter an amount or tap a Quick Amount button to preview item allocation.'
                : 'No items eligible in this payment context.';
            waterfallList.appendChild(hint);
            return { blocked: blocked };
        }

        let remainingToAllocate = appliedCents > scope.scopeCapCents ? scope.scopeCapCents : appliedCents;
        scope.items.forEach(function (fee) {
            if (remainingToAllocate <= 0n) return;
            const itemCents = moneyFormat.toCentavos(fee.remaining_amount) ?? 0n;
            if (itemCents <= 0n) return;
            const allocCents = remainingToAllocate < itemCents ? remainingToAllocate : itemCents;
            const leftAfter = itemCents - allocCents;
            remainingToAllocate -= allocCents;

            const row = document.createElement('div');
            row.className = 'd-flex justify-content-between align-items-center gap-2 py-1 border-bottom';
            const left = document.createElement('span');
            left.textContent = String(fee.fee_name || 'Fee');
            const badge = document.createElement('span');
            badge.className = 'mgr-status-pill ms-2 ' + (leftAfter === 0n ? 'is-success' : 'is-warning');
            badge.textContent = leftAfter === 0n ? 'Paid' : 'Partial (₱ ' + moneyFormat.formatCentavos(leftAfter) + ' left)';
            left.appendChild(badge);

            const amt = document.createElement('strong');
            amt.className = 'mgr-tabular text-success';
            amt.textContent = '₱ ' + moneyFormat.formatCentavos(allocCents);
            row.append(left, amt);
            waterfallList.appendChild(row);
        });

        return { blocked: blocked };
    }

    function loadStudentBilling(studentNumber, billingId) {
        const sn = String(studentNumber || '').trim();
        if (!sn) return;
        hideSearchDropdown();

        let url = '../../api/fetch_collection_billing.php?student_number=' + encodeURIComponent(sn);
        if (billingId) {
            url += '&billing_id=' + encodeURIComponent(String(billingId));
        }

        fetch(url)
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (data.success) {
                    activeBillingData = data;
                    activeStudentNumber = String(data.student_number || sn);
                    activeBalance = String(data.balance || '0.00');
                    orderedFeeItems = [];

                    document.getElementById('lblStudentName').textContent = data.name;
                    document.getElementById('lblStudentNo').textContent = data.student_number;
                    document.getElementById('lblCourseYear').textContent = data.course_year;
                    document.getElementById('lblBillingId').textContent = '#' + data.billing_id.toString().padStart(5, '0');
                    document.getElementById('lblBillingTerm').textContent = data.billing_type || 'Assessment';
                    document.getElementById('lblAcademicTerm').textContent = [data.academic_year, data.semester].filter(Boolean).join(' • ') || 'Not available';
                    document.getElementById('lblTotalAmount').textContent = '₱ ' + moneyFormat.formatDecimal(data.total_amount);
                    document.getElementById('lblRemainingBalance').textContent = '₱ ' + moneyFormat.formatDecimal(data.balance);

                    renderTermStatusBadge(data.term_status);
                    renderMultiTermSelector(data.unpaid_billings || [], data.billing_id);
                    renderAdjustmentStrip(data.authoritative_summary || null);

                    document.getElementById('inputBillingId').value = data.billing_id;
                    document.getElementById('inputStudentId').value = data.student_id;

                    if (btnQuickEnrollmentMin) {
                        const enrollMinCents = moneyFormat.toCentavos(data.enrollment_minimum) ?? 0n;
                        const showEnrollMin = String(data.billing_type || '') === 'Enrollment' && enrollMinCents > 0n;
                        btnQuickEnrollmentMin.classList.toggle('d-none', !showEnrollMin);
                        if (showEnrollMin) {
                            btnQuickEnrollmentMin.textContent = 'Enrollment Min (₱' + moneyFormat.formatCentavos(enrollMinCents) + ')';
                        }
                    }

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
                                    orderedFeeItems.push(fee);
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
                            totalAmount.textContent = `₱ ${moneyFormat.formatDecimal(activeBalance)}`;
                            totalRow.append(totalLabel, totalAmount);
                            breakdownList.appendChild(totalRow);
                            breakdownContainer.classList.remove('d-none');
                        } else {
                            breakdownContainer.classList.add('d-none');
                        }
                    } else {
                        breakdownContainer.classList.add('d-none');
                    }

                    billingInfoBox.classList.remove('d-none');
                    paymentPanel.style.pointerEvents = 'auto';
                    paymentPanel.classList.remove('opacity-50');

                    inputAmountPaid.value = '';
                    if (inputCashReceived) inputCashReceived.value = '';
                    lblChangeAmount.textContent = '₱ 0.00';
                    lblChangeAmount.className = 'fw-bolder fs-5 mgr-tabular';
                    if (cashChangePreview) cashChangePreview.textContent = 'Enter cash received to auto-compute change.';
                    btnProcess.disabled = true;
                    renderAllocationWaterfall(0n);
                } else {
                    const notFoundMsg = data.message || 'Student record not found.';
                    activeBillingData = null;
                    orderedFeeItems = [];
                    setLookupError(notFoundMsg);
                    notify('warning', 'Student Lookup', notFoundMsg);
                    billingInfoBox.classList.add('d-none');
                    paymentPanel.style.pointerEvents = 'none';
                    paymentPanel.classList.add('opacity-50');
                    if (waterfallPreview) waterfallPreview.classList.add('d-none');
                }
            })
            .catch(function () {
                const errMsg = 'Unable to reach billing lookup service. Please try again.';
                setLookupError(errMsg);
                notify('error', 'Lookup Failed', errMsg);
            });
    }

    function renderSearchSuggestions(students) {
        if (!searchDropdown) return;
        searchDropdown.replaceChildren();
        if (!Array.isArray(students) || students.length === 0) {
            hideSearchDropdown();
            return;
        }
        students.forEach(function (st) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'list-group-item list-group-item-action d-flex justify-content-between align-items-center text-start py-2';
            btn.setAttribute('role', 'option');

            const left = document.createElement('span');
            const nameEl = document.createElement('strong');
            nameEl.className = 'd-block small';
            nameEl.textContent = String(st.full_name || 'Unknown Student');
            const metaEl = document.createElement('span');
            metaEl.className = 'text-muted small';
            metaEl.textContent = [st.student_number, st.course, st.year_level ? ('Year ' + st.year_level) : ''].filter(Boolean).join(' · ');
            left.append(nameEl, metaEl);

            const pill = document.createElement('span');
            pill.className = 'mgr-status-pill is-neutral';
            pill.textContent = String(st.student_number || '');
            btn.append(left, pill);

            btn.addEventListener('click', function () {
                const chosenNo = String(st.student_number || '').trim();
                searchInput.value = chosenNo;
                hideSearchDropdown();
                loadStudentBilling(chosenNo);
            });
            searchDropdown.appendChild(btn);
        });
        searchDropdown.classList.remove('d-none');
    }

    function fetchStudentMatches(query, onDone) {
        const token = ++searchRequestToken;
        fetch('../../api/cashier-student-search.php?q=' + encodeURIComponent(query))
            .then(function (res) { return res.json(); })
            .then(function (data) {
                if (token !== searchRequestToken) return;
                onDone(data && data.success && Array.isArray(data.students) ? data.students : []);
            })
            .catch(function () {
                if (token !== searchRequestToken) return;
                onDone([]);
            });
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            const q = searchInput.value.trim();
            if (searchDebounceTimer) {
                clearTimeout(searchDebounceTimer);
                searchDebounceTimer = null;
            }
            if (q.length < 2) {
                hideSearchDropdown();
                return;
            }
            searchDebounceTimer = setTimeout(function () {
                fetchStudentMatches(q, function (students) {
                    renderSearchSuggestions(students);
                });
            }, 220);
        });

        document.addEventListener('click', function (ev) {
            if (searchDropdown && !searchDropdown.contains(ev.target) && ev.target !== searchInput) {
                hideSearchDropdown();
            }
        });
    }

    if (billingTermSelect) {
        billingTermSelect.addEventListener('change', function () {
            const chosenBillingId = billingTermSelect.value;
            if (activeStudentNumber && chosenBillingId) {
                loadStudentBilling(activeStudentNumber, chosenBillingId);
            }
        });
    }

    btnSearch.addEventListener('click', function () {
        const sn = searchInput.value.trim();
        if (!sn) {
            const emptyMsg = 'Enter a Student Number or Full Name to search.';
            setLookupError(emptyMsg);
            notify('warning', 'Student Search', emptyMsg);
            return;
        }
        setLookupError('');
        if (window.SMS2StudentSearch && window.SMS2StudentSearch.isCompleteStudentNumber(sn)) {
            loadStudentBilling(sn);
            return;
        }
        if (sn.length < 2) {
            const shortMsg = 'Enter at least 2 characters to search by Student Number or Full Name.';
            setLookupError(shortMsg);
            notify('warning', 'Student Search', shortMsg);
            return;
        }
        fetchStudentMatches(sn, function (students) {
            if (students.length === 0) {
                const noMatchMsg = 'No student found matching "' + sn + '". Check the student number or spelling.';
                setLookupError(noMatchMsg);
                notify('warning', 'Student Search', noMatchMsg);
                hideSearchDropdown();
                return;
            }
            if (students.length === 1) {
                const matchedNo = String(students[0].student_number || '').trim();
                searchInput.value = matchedNo;
                hideSearchDropdown();
                loadStudentBilling(matchedNo);
                return;
            }
            renderSearchSuggestions(students);
            setLookupError('Multiple students matched "' + sn + '". Select the student from the suggestions list.');
        });
    });

    if (paymentContextSelect && categoryWrapper) {
        const syncCategoryVisibility = function () {
            const isCategoryMode = paymentContextSelect.value === 'CATEGORY_PRIORITY';
            categoryWrapper.classList.toggle('d-none', !isCategoryMode);
            if (categorySelectEl) {
                categorySelectEl.required = isCategoryMode;
                if (!isCategoryMode) categorySelectEl.value = '';
            }
            validateAndCompute();
        };
        paymentContextSelect.addEventListener('change', syncCategoryVisibility);
        if (categorySelectEl) {
            categorySelectEl.addEventListener('change', validateAndCompute);
        }
        syncCategoryVisibility();
    }

    // Validation, Auto-Change & Live Allocation Waterfall Computation (Pure BigInt Centavos)
    function validateAndCompute() {
        const applied = moneyFormat.toCentavos(inputAmountPaid.value) ?? 0n;
        const cash = inputCashReceived ? (moneyFormat.toCentavos(inputCashReceived.value) ?? 0n) : 0n;
        const balanceCents = moneyFormat.toCentavos(activeBalance) ?? 0n;

        btnProcess.disabled = true;
        const waterfallResult = renderAllocationWaterfall(applied);

        if (applied <= 0n) {
            lblChangeAmount.textContent = '₱ 0.00';
            lblChangeAmount.className = 'fw-bolder fs-5 mgr-tabular';
            if (cashChangePreview) cashChangePreview.textContent = 'Enter amount applied and cash received.';
            return;
        }

        if (applied > balanceCents) {
            lblChangeAmount.textContent = 'Error: Applied amount exceeds balance!';
            lblChangeAmount.className = 'fw-bold small text-danger';
            if (cashChangePreview) cashChangePreview.textContent = 'Maximum payable balance is ₱ ' + moneyFormat.formatCentavos(balanceCents) + '.';
            return;
        }

        if (inputCashReceived && inputCashReceived.value !== '') {
            if (cash < applied) {
                const shortfall = applied - cash;
                lblChangeAmount.textContent = 'Error: Cash received is insufficient!';
                lblChangeAmount.className = 'fw-bold small text-danger';
                if (cashChangePreview) cashChangePreview.textContent = 'Short by ₱ ' + moneyFormat.formatCentavos(shortfall) + '.';
                return;
            }
            const change = cash - applied;
            lblChangeAmount.textContent = '₱ ' + moneyFormat.formatCentavos(change);
            lblChangeAmount.className = 'fw-bolder fs-5 text-success mgr-tabular';
            if (cashChangePreview) {
                cashChangePreview.textContent = change === 0n
                    ? 'Exact cash tendered — no change due.'
                    : 'Return ₱ ' + moneyFormat.formatCentavos(change) + ' change to student.';
            }
        } else {
            lblChangeAmount.textContent = '₱ 0.00';
            lblChangeAmount.className = 'fw-bolder fs-5 mgr-tabular';
            if (cashChangePreview) cashChangePreview.textContent = 'Blank cash received defaults to exact tender (₱ ' + moneyFormat.formatCentavos(applied) + ').';
        }

        if (waterfallResult.blocked) {
            return;
        }

        btnProcess.disabled = false;
    }

    // Wire Quick-Denomination Amount Bar (A2) — Pure BigInt Centavos
    const quickTenderBar = document.getElementById('quickTenderBar');
    if (quickTenderBar) {
        quickTenderBar.addEventListener('click', function (ev) {
            const btn = ev.target.closest('button');
            if (!btn || !activeBillingData) return;
            const action = btn.getAttribute('data-quick-tender');
            const addStr = btn.getAttribute('data-quick-tender-add');

            if (action === 'clear') {
                inputAmountPaid.value = '';
                if (inputCashReceived) inputCashReceived.value = '';
                validateAndCompute();
                return;
            }
            if (action === 'exact') {
                const scope = getActiveScopeInfo();
                const targetCents = scope.scopeCapCents > 0n ? scope.scopeCapCents : (moneyFormat.toCentavos(activeBalance) ?? 0n);
                inputAmountPaid.value = centavosToInputDecimal(targetCents);
                if (inputCashReceived && (inputCashReceived.value === '' || (moneyFormat.toCentavos(inputCashReceived.value) ?? 0n) < targetCents)) {
                    inputCashReceived.value = centavosToInputDecimal(targetCents);
                }
                validateAndCompute();
                return;
            }
            if (action === 'enrollment_min') {
                const minCents = moneyFormat.toCentavos(activeBillingData.enrollment_minimum) ?? 0n;
                if (minCents <= 0n) return;
                if (paymentContextSelect && String(activeBillingData.billing_type || '') === 'Enrollment') {
                    paymentContextSelect.value = 'ENROLLMENT_PRIORITY';
                    paymentContextSelect.dispatchEvent(new Event('change'));
                }
                inputAmountPaid.value = centavosToInputDecimal(minCents);
                if (inputCashReceived && (inputCashReceived.value === '' || (moneyFormat.toCentavos(inputCashReceived.value) ?? 0n) < minCents)) {
                    inputCashReceived.value = centavosToInputDecimal(minCents);
                }
                validateAndCompute();
                return;
            }
            if (addStr && /^\d+$/.test(addStr)) {
                const delta = BigInt(addStr);
                const current = moneyFormat.toCentavos(inputAmountPaid.value) ?? 0n;
                const scope = getActiveScopeInfo();
                const cap = scope.scopeCapCents > 0n ? scope.scopeCapCents : (moneyFormat.toCentavos(activeBalance) ?? 0n);
                const next = current + delta > cap ? cap : current + delta;
                inputAmountPaid.value = centavosToInputDecimal(next);
                validateAndCompute();
            }
        });
    }

    // Wire Quick Cash Received Buttons — Pure BigInt Centavos
    const quickCashBar = document.getElementById('quickCashTenderBar');
    if (quickCashBar && inputCashReceived) {
        quickCashBar.addEventListener('click', function (ev) {
            const btn = ev.target.closest('button');
            if (!btn || !activeBillingData) return;
            const action = btn.getAttribute('data-quick-cash');
            const addStr = btn.getAttribute('data-quick-cash-add');
            if (action === 'exact') {
                const applied = moneyFormat.toCentavos(inputAmountPaid.value) ?? 0n;
                if (applied > 0n) {
                    inputCashReceived.value = centavosToInputDecimal(applied);
                    validateAndCompute();
                }
                return;
            }
            if (addStr && /^\d+$/.test(addStr)) {
                const delta = BigInt(addStr);
                const current = moneyFormat.toCentavos(inputCashReceived.value) ?? 0n;
                inputCashReceived.value = centavosToInputDecimal(current + delta);
                validateAndCompute();
            }
        });
    }

    inputAmountPaid.addEventListener('input', validateAndCompute);
    if (inputCashReceived) {
        inputCashReceived.addEventListener('input', validateAndCompute);
    }

    const prefillStudent = new URLSearchParams(window.location.search).get('student_number');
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
            if (btnProcess && btnProcess.disabled) { event.preventDefault(); return; }
            event.preventDefault();
            const applied = moneyFormat.toCentavos(inputAmountPaid.value) ?? 0n;
            const cash = inputCashReceived && inputCashReceived.value !== ''
                ? (moneyFormat.toCentavos(inputCashReceived.value) ?? applied)
                : applied;
            const mode = paymentContextSelect ? paymentContextSelect.value : 'GENERAL_PRIORITY';
            let contextLabel = 'General Priority';
            if (mode === 'ENROLLMENT_PRIORITY') {
                contextLabel = 'Enrollment Priority';
            } else if (mode === 'CATEGORY_PRIORITY') {
                contextLabel = categorySelectEl && categorySelectEl.value
                    ? 'Category: ' + categorySelectEl.options[categorySelectEl.selectedIndex].text
                    : 'Designated Category';
            } else if (mode === 'SPECIFIC_ITEM' || mode === 'SPECIFIC_ITEMS') {
                contextLabel = 'Specific Items';
            }
            document.getElementById('reviewStudent').textContent = document.getElementById('lblStudentName').textContent + ' (' + document.getElementById('lblStudentNo').textContent + ')';
            document.getElementById('reviewContext').textContent = contextLabel;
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
