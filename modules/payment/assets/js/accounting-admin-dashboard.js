(function () {
  'use strict';

  const root = document.getElementById('accountingAdminDashboard');
  if (!root) return;
  const state = {
    report: window.ACCOUNTING_ADMIN_DASHBOARD_BOOTSTRAP || null,
    charts: {},
    inFlight: false,
    queued: false,
    version: 0,
    lastSuccess: null,
    timer: null,
    lastVisibleRefresh: 0,
    periodChanged: false,
    notifiedWarningKey: ''
  };
  const byId = (id) => document.getElementById(id);
  const moneyFmt = window.SMS2MoneyFormat || null;
  const popup = window.smsPopup || null;
  const amount = (value) => {
    if (value === null || value === undefined || value === '' || !Number.isFinite(Number(value))) {
      return 'Unavailable';
    }
    if (moneyFmt && typeof moneyFmt.formatDecimal === 'function') {
      return '₱' + moneyFmt.formatDecimal(String(value));
    }
    return new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', minimumFractionDigits: 2 }).format(Number(value));
  };
  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const timestamp = (value) => {
    if (!value) return 'Unavailable';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? String(value) : new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila' }).format(date) + ' PHT';
  };
  const barColors = ['#1E3A8A', '#2563EB', '#4059AA', '#64748B', '#08734E', '#8A5A00'];
  const methodColors = {
    'QR Ph': '#2563EB',
    'Cash': '#1E3A8A',
    'Bank Transfer': '#08734E',
    'Unclassified': '#64748B'
  };
  const methodTotal = (data, label) => {
    if (data.section_status?.payment_methods === 'error') return null;
    const row = (data.payment_methods || []).find((item) => item.label === label);
    return row && row.total !== null && row.total !== undefined ? row.total : null;
  };

  function setRefreshState(kind, message) {
    const pill = byId('accountingRefreshStatus');
    const syncLabel = byId('accountingSyncLabel');
    if (pill) {
      pill.classList.toggle('is-stale', kind === 'stale');
      pill.classList.toggle('is-error', kind === 'error');
      pill.classList.toggle('is-refreshing', kind === 'loading');
    }
    if (syncLabel) {
      syncLabel.textContent = kind === 'loading' ? 'Syncing…' : kind === 'stale' ? 'Stale' : kind === 'error' ? 'Unavailable' : 'Synced';
    }
    const refreshButton = byId('accountingRefreshButton');
    if (refreshButton) {
      refreshButton.disabled = kind === 'loading';
      refreshButton.classList.toggle('is-spinning', kind === 'loading');
      refreshButton.setAttribute('aria-busy', kind === 'loading' ? 'true' : 'false');
    }
    const msgEl = byId('accountingRefreshMessage');
    if (msgEl) msgEl.textContent = message;
  }

  // Zero top inline warning strips: surface degraded warnings via smsPopup.notify() once per distinct warning set
  function surfaceWarnings(data) {
    const warnings = [...(data.integrity_warnings || [])];
    if (data.section_status?.payment_methods === 'error') warnings.push('Payment method evidence could not be loaded.');
    if (data.section_status?.outstanding_balance === 'error') warnings.push('Current outstanding balance could not be verified.');
    const key = warnings.join('|');
    if (key !== '' && key !== state.notifiedWarningKey && popup && typeof popup.notify === 'function') {
      state.notifiedWarningKey = key;
      popup.notify({ type: 'warning', title: 'Financial Oversight Notice', message: warnings[0] });
    }
  }

  function renderKpis(data) {
    const kpis = data.kpis || {};
    const scopeLabel = `${data.scope?.academic_year || ''} · ${data.scope?.semester || ''}`.trim();
    const rows = [
      ['Walk-In Cash Payments', methodTotal(data, 'Cash'), 'Cash paid directly at the Cashier Desk', 'Cashier Desk', 'ti-cash-banknote', ''],
      ['Online QR Ph Payments', methodTotal(data, 'QR Ph'), 'Verified PayMongo QR Ph student payments', 'PayMongo QR Ph', 'ti-qrcode', ''],
      ['Total Tuition & Fee Collections', kpis.official_academic_collections, 'Combined verified tuition and school fee payments', `${Number(kpis.verified_payment_count || 0).toLocaleString()} txns`, 'ti-building-bank', ''],
      ['Bank Transfer Payments (AUB)', methodTotal(data, 'Bank Transfer'), 'Verified AUB bank deposits matched to students', 'AUB Bank', 'ti-wallet', 'is-success'],
      ['Unpaid Student Balances', kpis.outstanding_balance, `Remaining tuition & fees due as of ${timestamp(kpis.outstanding_as_of)}`, 'Selected Term', 'ti-receipt', 'is-danger'],
      ['Collection Rate', kpis.collection_efficiency === null ? null : `${Number(kpis.collection_efficiency).toFixed(1)}%`, kpis.net_assessed_amount === null ? 'Net assessment unavailable' : `${amount(kpis.term_to_date_collections)} collected of ${amount(kpis.net_assessed_amount)} billed`, scopeLabel || 'Term', 'ti-trending-up', 'is-success']
    ];
    byId('accountingKpis').innerHTML = rows.map(([label, value, note, tag, icon, tone]) => `
      <article class="accounting-kpi ${tone}">
        <div>
          <div class="accounting-kpi__top">
            <span class="accounting-kpi__label">${esc(label)}</span>
            <span class="accounting-kpi__icon"><i class="ti ${esc(icon)}" aria-hidden="true"></i></span>
          </div>
          <p class="accounting-kpi__value">${typeof value === 'string' && value.endsWith('%') ? esc(value) : amount(value)}</p>
        </div>
        <p class="accounting-kpi__foot">
          <span>${esc(note)}</span>
          <span class="accounting-kpi__tag">${esc(tag)}</span>
        </p>
      </article>`).join('');
  }

  function renderProgress(data) {
    const container = byId('accountingProgress');
    if (!container) return;
    const k = data.kpis || {};
    const progress = data.dashboard_metrics?.progress || {};
    if (!progress.available || !Number.isFinite(Number(progress.collected_percentage)) || !Number.isFinite(Number(progress.outstanding_percentage))) {
      container.innerHTML = `
        <div class="accounting-panel__heading">
          <div>
            <h2>Assessment vs. Collections Progress</h2>
            <p>Selected term total assessed receivables against verified academic collections</p>
          </div>
          <span class="accounting-panel__pill">Unavailable</span>
        </div>
        <p class="small text-muted mb-0">${esc(progress.message || 'Current assessment, term-to-date collection, and balance evidence are incomplete.')}</p>`;
      return;
    }
    const pct = Math.max(0, Math.min(100, Number(progress.collected_percentage)));
    const outPct = Math.max(0, Math.min(100 - pct, Number(progress.outstanding_percentage)));
    container.innerHTML = `
      <div class="accounting-panel__heading">
        <div>
          <h2>Assessment vs. Collections Progress</h2>
          <p>Selected term total assessed receivables against verified academic collections</p>
        </div>
        <span class="accounting-panel__pill">${pct.toFixed(1)}% Collected</span>
      </div>
      <div class="accounting-progress__track" role="img" aria-label="${pct.toFixed(1)} percent collected and ${outPct.toFixed(1)} percent remaining balance">
        <div class="accounting-progress__collected" style="width:${pct}%"></div>
        <div class="accounting-progress__outstanding" style="width:${outPct}%"></div>
      </div>
      <div class="mgr-progress-stats">
        <div class="mgr-progress-stat"><span>Total Assessed</span><strong>${amount(k.net_assessed_amount)}</strong></div>
        <div class="mgr-progress-stat is-primary"><span>Verified Collected</span><strong>${amount(k.term_to_date_collections)}</strong></div>
        <div class="mgr-progress-stat"><span>Remaining Balance</span><strong>${amount(k.outstanding_balance)}</strong></div>
      </div>`;
  }

  function renderCategories(data) {
    const rows = data.fee_categories || [];
    const target = byId('accountingFeeCategories');
    const foot = byId('accountingCategoryFoot');
    if (!target) return;
    if (data.section_status?.fee_categories === 'error') {
      target.innerHTML = '<p class="small text-muted mb-0">Fee-category breakdown is temporarily unavailable.</p>';
      if (foot) foot.textContent = 'The category query did not return verified data.';
      return;
    }
    target.innerHTML = rows.length ? rows.map((row, index) => {
      const ratio = row.percentage_of_collections;
      const safeRatio = ratio === null || ratio === undefined ? null : Math.max(0, Math.min(100, Number(ratio)));
      return `<div>
        <div class="accounting-bar__meta">
          <span class="accounting-bar__label">${esc(row.label || 'Unmapped')}</span>
          <span class="accounting-bar__amount">${amount(row.total)} <small class="text-muted">(${safeRatio === null ? 'N/A' : `${safeRatio.toFixed(1)}%`})</small></span>
        </div>
        <div class="accounting-bar__track"><div class="accounting-bar__fill" style="width:${safeRatio === null ? 0 : safeRatio}%;background:${barColors[index % barColors.length]}"></div></div>
      </div>`;
    }).join('') : '<p class="small text-muted mb-0">No eligible academic fee allocations for this period.</p>';
    const sum = data.reconciliation?.category_total;
    if (foot) {
      foot.textContent = `Category total ${amount(sum)} · ${data.reconciliation?.categories_match ? 'matches Gross Academic Collections' : 'reconciliation review recommended'}.`;
    }
  }

  function chart(id, config) {
    const canvas = byId(id);
    if (!canvas || typeof window.Chart === 'undefined') return;
    if (state.charts[id]) {
      const existing = state.charts[id];
      existing.data.labels = config.data.labels;
      existing.data.datasets = config.data.datasets;
      existing.options = config.options;
      existing.update('active');
      return;
    }
    state.charts[id] = new window.Chart(canvas, config);
  }

  function renderMethods(data) {
    const listEl = byId('accountingMethodsList');
    const footEl = byId('accountingMethodsFoot');
    if (!listEl) return;
    const methods = data.payment_methods || [];
    const available = data.section_status?.payment_methods !== 'error';
    if (!available) {
      listEl.innerHTML = '<p class="small text-muted mb-0">Payment-method breakdown is temporarily unavailable.</p>';
      if (footEl) footEl.textContent = 'Payment-method evidence unavailable.';
      return;
    }
    if (!methods.length) {
      listEl.innerHTML = '<p class="small text-muted mb-0">No verified academic allocations in this period.</p>';
    } else {
      listEl.innerHTML = methods.map((row, idx) => {
        const label = String(row.label || 'Unclassified');
        const dotColor = methodColors[label] || barColors[idx % barColors.length];
        const pct = row.percentage_of_collections === null || row.percentage_of_collections === undefined
          ? '—'
          : `${Number(row.percentage_of_collections).toFixed(1)}%`;
        return `<div class="mgr-method-row">
          <div class="mgr-method-row__left"><span class="mgr-method-row__dot" style="background:${dotColor}"></span><span>${esc(label)}</span></div>
          <div class="mgr-method-row__right"><strong>${esc(pct)}</strong><small>${amount(row.total)}</small></div>
        </div>`;
      }).join('');
    }
    const sum = data.reconciliation?.payment_method_total;
    const matched = data.reconciliation?.payment_methods_match;
    if (footEl) {
      footEl.textContent = `Method total ${amount(sum)} · ${matched ? 'reconciled with Gross Academic Collections' : 'review recommended'}.`;
    }
  }

  function renderMovement(data) {
    const trend = data.trend || {};
    const labels = trend.labels || [];
    const current = (trend.current || []).map(Number);
    const hasSplit = Array.isArray(trend.digital) && Array.isArray(trend.cash) && trend.digital.length === labels.length && trend.cash.length === labels.length;
    const digital = hasSplit ? trend.digital.map(Number) : current;
    const cash = hasSplit ? trend.cash.map(Number) : labels.map(() => 0);
    const chartWrap = byId('accountingMovementWrap');
    const stateMessage = byId('accountingMovementState');
    const sub = byId('accountingMovementSub');
    if (sub) {
      sub.textContent = `By verified date (${data.scope?.period_label || data.scope?.period || 'selected period'})`;
    }
    const hasTrend = labels.length > 0;
    if (chartWrap) chartWrap.hidden = !hasTrend;
    if (stateMessage) stateMessage.hidden = hasTrend;
    if (!hasTrend) {
      if (stateMessage) {
        stateMessage.textContent = data.section_status?.trend === 'error'
          ? 'Collection movement is unavailable because its source query failed.'
          : 'No verified collection movement in the selected date range.';
      }
      return;
    }
    const lastIdx = labels.length - 1;
    const digitalColors = labels.map((_, idx) => (idx === lastIdx ? '#2563EB' : '#1E3A8A'));
    const cashColors = labels.map((_, idx) => (idx === lastIdx ? '#93C5FD' : '#B4C6FC'));
    chart('accountingMovementChart', {
      type: 'bar',
      data: {
        labels,
        datasets: [
          {
            label: 'Digital',
            data: digital,
            backgroundColor: digitalColors,
            hoverBackgroundColor: '#1D4ED8',
            borderRadius: { topLeft: 4, topRight: 4, bottomLeft: 0, bottomRight: 0 },
            borderSkipped: false,
            maxBarThickness: 28,
            barPercentage: 0.58,
            categoryPercentage: 0.78
          },
          {
            label: 'Cash',
            data: cash,
            backgroundColor: cashColors,
            hoverBackgroundColor: '#60A5FA',
            borderRadius: { topLeft: 4, topRight: 4, bottomLeft: 0, bottomRight: 0 },
            borderSkipped: false,
            maxBarThickness: 28,
            barPercentage: 0.58,
            categoryPercentage: 0.78
          }
        ]
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { intersect: false, mode: 'index' },
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              label: (context) => ` ${context.dataset.label}: ${amount(context.raw)}`,
              footer: (items) => `Total: ${amount(items.reduce((acc, item) => acc + Number(item.raw || 0), 0))}`
            }
          }
        },
        scales: {
          x: {
            stacked: true,
            grid: { display: false },
            border: { display: true, color: '#E2E8F0' },
            ticks: {
              maxRotation: 0,
              autoSkipPadding: 10,
              color: (ctx) => (ctx.index === lastIdx ? '#1D4ED8' : '#475569'),
              font: (ctx) => ({ weight: ctx.index === lastIdx ? '700' : '500', size: 11 })
            }
          },
          y: { stacked: true, display: false, beginAtZero: true, grid: { display: false } }
        }
      }
    });
  }

  function renderSchoolSales(data) {
    const sales = data.school_sales || {};
    const tbody = byId('accountingSchoolSalesBody');
    const pill = byId('accountingSalesTotal');
    const disc = byId('accountingSalesDisclosure');
    if (!tbody) return;
    const available = sales.total !== null && sales.total !== undefined && data.section_status?.school_sales !== 'unavailable';
    if (pill) pill.textContent = available ? `Non-Academic · ${amount(sales.total)}` : 'Non-Academic';
    if (disc) disc.textContent = sales.disclosure || 'School Sales is separate and based on sold date';
    const cats = Array.isArray(sales.categories) ? sales.categories : [];
    if (!available) {
      tbody.innerHTML = '<tr><td colspan="3" class="text-muted text-center py-3">School sales summary is currently unavailable.</td></tr>';
      return;
    }
    if (!cats.length) {
      tbody.innerHTML = '<tr><td colspan="3" class="text-muted text-center py-3">No completed School Sales recorded for this period.</td></tr>';
      return;
    }
    tbody.innerHTML = cats.map((row) => `<tr>
      <td class="fw-medium">${esc(row.label || 'Uncategorized')}</td>
      <td class="text-end text-muted">${row.units !== undefined && row.units !== null ? Number(row.units).toLocaleString() : '—'}</td>
      <td class="text-end fw-semibold">${amount(row.total)}</td>
    </tr>`).join('');
  }

  function renderSources(data) {
    const grid = byId('accountingSourceDetails');
    const foot = byId('accountingSourceFoot');
    if (!grid) return;
    const k = data.kpis || {};
    const sec = data.section_status || {};
    const tiles = [
      ['Assessment', sec.outstanding_balance === 'error' ? 'Review' : 'Live', sec.outstanding_balance === 'error' ? 'is-warn' : 'is-live', `Updated ${timestamp(k.assessment_updated_at)}`],
      ['Cashier', sec.payment_methods === 'error' ? 'Review' : 'Live', sec.payment_methods === 'error' ? 'is-warn' : 'is-live', `Synced ${timestamp(data.generated_at)}`],
      ['QR Ph', sec.payment_methods === 'error' ? 'Review' : 'Live', sec.payment_methods === 'error' ? 'is-warn' : 'is-live', 'Live PayMongo webhook allocations'],
      ['Bank Transfers', 'Batch', 'is-batch', 'AUB CSV reconciliation verified feed']
    ];
    grid.innerHTML = tiles.map(([name, badge, cls, meta]) => `
      <div class="mgr-source-tile">
        <div class="mgr-source-tile__top">
          <strong>${esc(name)}</strong>
          <span class="mgr-status-chip ${cls}">${esc(badge)}</span>
        </div>
        <p class="mgr-source-tile__meta">${esc(meta)}</p>
      </div>`).join('');
    if (foot) {
      foot.textContent = `${data.data_basis?.gross_net || 'Gross collections represent verified academic allocations.'} Outstanding balance snapshot as of ${timestamp(k.outstanding_as_of)}.`;
    }
  }

  function renderRecent(data) {
    const rows = data.recent_collections || [];
    const tbody = byId('accountingRecentRows');
    const mobile = byId('accountingRecentMobile');
    if (tbody) {
      tbody.innerHTML = rows.length ? rows.map((row) => `<tr>
        <td>${esc(timestamp(row.verified_at))}<small class="d-block text-muted">${esc(row.receipt_number || row.reference_number || '—')}</small></td>
        <td><strong>${esc(row.full_name || 'Payer unavailable')}</strong><small class="d-block text-muted">${esc(row.student_number || '')}</small></td>
        <td>${esc(row.allocation_breakdown || 'Unmapped')}</td>
        <td>${esc(row.payment_channel || 'Unclassified')}</td>
        <td class="text-end fw-bold">${amount(row.total_applied)}</td>
        <td class="text-end"><span class="mgr-status-chip is-live">Verified</span></td>
      </tr>`).join('') : '<tr><td class="accounting-empty" colspan="6">No verified collections in the selected period.</td></tr>';
    }
    if (mobile) {
      mobile.innerHTML = rows.length ? rows.map((row) => `<div class="mgr-mobile-card">
        <div class="mgr-mobile-card__row">
          <strong class="small">${esc(row.student_number ? `${row.student_number} · ` : '')}${esc(row.full_name || 'Payer unavailable')}</strong>
          <span class="mgr-status-chip is-live">Verified</span>
        </div>
        <div class="mgr-mobile-card__row mt-1">
          <span class="small text-muted">${esc(row.allocation_breakdown || 'Unmapped')} · ${esc(row.payment_channel || 'Unclassified')}</span>
          <strong class="small">${amount(row.total_applied)}</strong>
        </div>
        <div class="mgr-mobile-card__meta">${esc(timestamp(row.verified_at))} · ${esc(row.receipt_number || row.reference_number || '—')}</div>
      </div>`).join('') : '<div class="accounting-empty">No verified collections in the selected period.</div>';
    }
  }

  function render(data) {
    state.report = data;
    state.lastSuccess = data.generated_at || new Date().toISOString();
    surfaceWarnings(data);
    renderKpis(data);
    renderProgress(data);
    renderCategories(data);
    renderMethods(data);
    renderMovement(data);
    renderSchoolSales(data);
    renderSources(data);
    renderRecent(data);
    setRefreshState('ok', `Last updated: ${timestamp(data.generated_at)} · Institutional Accounting View`);
    byId('accountingDashboardContent')?.setAttribute('aria-busy', 'false');
  }

  function currentFilters() {
    const params = new URLSearchParams(window.location.search);
    params.delete('format');
    const selectedTerm = byId('accountingAcademicYear')?.value || '';
    if (selectedTerm) {
      const [year, semester] = selectedTerm.split('|');
      params.set('academic_year', year);
      params.set('semester', semester);
    }
    const period = document.querySelector('.accounting-period-button.is-active')?.dataset.period || state.report?.scope?.period || 'today';
    params.set('period', period);
    if (period === 'custom') {
      params.set('start_date', byId('accountingStartDate')?.value || '');
      params.set('end_date', byId('accountingEndDate')?.value || '');
    } else {
      params.delete('start_date');
      params.delete('end_date');
    }
    const now = new Date();
    if (period === 'month') {
      params.set('period_month', state.periodChanged ? String(now.getMonth() + 1) : (params.get('period_month') || String(now.getMonth() + 1)));
      params.set('period_year', state.periodChanged ? String(now.getFullYear()) : (params.get('period_year') || String(now.getFullYear())));
    }
    if (period === 'year') {
      params.set('period_year', state.periodChanged ? String(now.getFullYear()) : (params.get('period_year') || String(now.getFullYear())));
    }
    params.set('format', 'json');
    return params;
  }

  async function refresh() {
    if (document.visibilityState !== 'visible') return;
    if (state.inFlight) { state.queued = true; return; }
    state.queued = false;
    state.inFlight = true;
    const requestVersion = state.version;
    const params = currentFilters();
    byId('accountingDashboardContent')?.setAttribute('aria-busy', 'true');
    setRefreshState('loading', 'Checking for latest institutional ledger activity…');
    try {
      const endpoint = root.dataset.endpoint || window.location.pathname;
      const response = await fetch(`${endpoint}?${params.toString()}`, {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      });
      const contentType = response.headers.get('content-type') || '';
      if (!contentType.includes('application/json')) throw new Error('SESSION_OR_PERMISSION');
      const payload = await response.json();
      if (response.status === 401 || response.status === 403) throw new Error(response.status === 401 ? 'SESSION_EXPIRED' : 'ACCESS_DENIED');
      if (!response.ok || !payload.ok || !payload.data) throw new Error(payload.error || 'REFRESH_FAILED');
      if (requestVersion === state.version) render(payload.data);
    } catch (error) {
      if (requestVersion === state.version) {
        const reason = error.message === 'SESSION_OR_PERMISSION' || error.message === 'SESSION_EXPIRED'
          ? 'Session expired. Sign in again to refresh.'
          : error.message === 'ACCESS_DENIED'
            ? 'Accounting Manager dashboard permission denied.'
            : 'Latest refresh failed; showing last verified snapshot.';
        setRefreshState('stale', `${reason}${state.lastSuccess ? ` Last verified: ${timestamp(state.lastSuccess)}.` : ''}`);
        byId('accountingDashboardContent')?.setAttribute('aria-busy', 'false');
      }
    } finally {
      state.inFlight = false;
      if (state.queued && document.visibilityState === 'visible') { state.queued = false; refresh(); }
    }
  }

  document.querySelectorAll('.accounting-period-button').forEach((button) => button.addEventListener('click', () => {
    document.querySelectorAll('.accounting-period-button').forEach((item) => {
      item.classList.remove('is-active');
      item.setAttribute('aria-pressed', 'false');
    });
    button.classList.add('is-active');
    button.setAttribute('aria-pressed', 'true');
    const customWrap = document.querySelector('.accounting-dashboard__custom-range');
    if (customWrap) customWrap.hidden = button.dataset.period !== 'custom';
    state.periodChanged = true;
    state.version += 1;
    refresh();
  }));
  byId('accountingRefreshButton')?.addEventListener('click', () => { state.version += 1; refresh(); });
  ['accountingAcademicYear', 'accountingStartDate', 'accountingEndDate'].forEach((id) => byId(id)?.addEventListener('change', () => {
    state.version += 1;
    refresh();
  }));

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      const now = Date.now();
      if (now - state.lastVisibleRefresh < 1000) return;
      state.lastVisibleRefresh = now;
      refresh();
      startPolling();
    } else {
      stopPolling();
    }
  });
  function startPolling() {
    stopPolling();
    if (document.visibilityState === 'visible') state.timer = window.setInterval(refresh, 30000);
  }
  function stopPolling() { if (state.timer) { window.clearInterval(state.timer); state.timer = null; } }

  if (state.report) render(state.report);
  startPolling();
})();
