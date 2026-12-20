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
    periodChanged: false
  };
  const byId = (id) => document.getElementById(id);
  const amount = (value) => value === null || value === undefined || !Number.isFinite(Number(value))
    ? 'Unavailable'
    : new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', minimumFractionDigits: 2 }).format(Number(value));
  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const timestamp = (value) => {
    if (!value) return 'Unavailable';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? String(value) : new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila' }).format(date) + ' PHT';
  };
  const colors = ['#082b78', '#1764cf', '#08734e', '#8a5a00', '#7a4daf', '#d14b55', '#65758b'];
  const methodTotal = (data, label) => {
    if (data.section_status?.payment_methods === 'error') return null;
    const row = (data.payment_methods || []).find((item) => item.label === label);
    return row && row.total !== null && row.total !== undefined ? row.total : null;
  };

  function setRefreshState(kind, message) {
    const node = byId('accountingRefreshStatus');
    node.classList.toggle('is-stale', kind === 'stale');
    node.classList.toggle('is-error', kind === 'error');
    node.classList.toggle('is-refreshing', kind === 'loading');
    const refreshButton = byId('accountingRefreshButton');
    if (refreshButton) {
      refreshButton.disabled = kind === 'loading';
      refreshButton.setAttribute('aria-busy', kind === 'loading' ? 'true' : 'false');
    }
    byId('accountingRefreshMessage').textContent = message;
  }

  function renderWarnings(data) {
    const warnings = [...(data.integrity_warnings || [])];
    if (data.section_status?.payment_methods === 'error') warnings.push('Payment method evidence could not be loaded; the method chart is unavailable.');
    if (data.section_status?.school_sales === 'unavailable') warnings.push(data.school_sales?.disclosure || 'School sales data is unavailable.');
    if (data.section_status?.outstanding_balance === 'error') warnings.push('Current outstanding balance could not be verified.');
    byId('accountingWarnings').innerHTML = warnings.map((warning) => `<div class="accounting-dashboard__warning">${esc(warning)}</div>`).join('');
  }

  function renderKpis(data) {
    const kpis = data.kpis || {};
    const rows = [
      ['Cash Payments', methodTotal(data, 'Cash'), 'Verified Cashier Walk-in allocations', 'ti-cash-banknote', ''],
      ['Online Payments · QR Ph', methodTotal(data, 'QR Ph'), 'Live PayMongo QR Ph evidence', 'ti-qrcode', ''],
      ['Total Collections · Gross', kpis.official_academic_collections, 'Eligible academic fee allocations in selected period', 'ti-wallet', 'accounting-kpi--hero'],
      ['Bank Transfers', methodTotal(data, 'Bank Transfer'), 'Accounting-verified and matched AUB evidence', 'ti-building-bank', ''],
      ['Outstanding Balance · Current', kpis.outstanding_balance, `Current balance snapshot · as of ${timestamp(kpis.outstanding_as_of)}`, 'ti-receipt', ''],
      ['Collection Efficiency', kpis.collection_efficiency === null ? null : `${Number(kpis.collection_efficiency).toFixed(1)}%`, kpis.net_assessed_amount === null ? 'Current assessment unavailable; ratio not calculated.' : `${amount(kpis.term_to_date_collections)} term-to-date ÷ ${amount(kpis.net_assessed_amount)} current net assessed`, 'ti-gauge', '']
    ];
    byId('accountingKpis').innerHTML = rows.map(([label, value, note, icon, tone]) => `
      <article class="accounting-kpi ${tone}"><div><div class="accounting-kpi__top"><span class="accounting-kpi__label">${esc(label)}</span><span class="accounting-kpi__icon"><i class="ti ${esc(icon)}" aria-hidden="true"></i></span></div>
      <p class="accounting-kpi__value">${typeof value === 'string' && value.endsWith('%') ? esc(value) : amount(value)}</p></div><p class="accounting-kpi__note">${esc(note)}</p></article>`).join('');
  }

  function renderProgress(data) {
    const section = byId('accountingProgress');
    const k = data.kpis || {};
    const progress = data.dashboard_metrics?.progress || {};
    if (!progress.available || !Number.isFinite(Number(progress.collected_percentage)) || !Number.isFinite(Number(progress.outstanding_percentage))) {
      section.hidden = false;
      section.innerHTML = `<div class="accounting-progress__header"><strong>Collection progress unavailable</strong><span>Cannot verify a reconciled current assessment snapshot.</span></div><p class="accounting-panel__foot mb-0">${esc(progress.message || 'Current assessment, term-to-date collection, and balance evidence are incomplete or do not reconcile.')}</p>`;
      return;
    }
    const percentage = Number(progress.collected_percentage);
    const outstandingPercentage = Number(progress.outstanding_percentage);
    section.hidden = false;
    section.innerHTML = `<div class="accounting-progress__header"><strong>Term Assessment vs. Current Collections &amp; Balance</strong><span>Collected ${amount(k.term_to_date_collections)} (${percentage.toFixed(1)}%) · Current balance ${amount(k.outstanding_balance)}</span></div><div class="accounting-progress__track" role="img" aria-label="${percentage.toFixed(1)} percent collected and ${outstandingPercentage.toFixed(1)} percent current balance against net assessment"><div class="accounting-progress__collected" style="width:${percentage}%"></div><div class="accounting-progress__outstanding" style="width:${outstandingPercentage}%"></div></div><p class="accounting-panel__foot">Current net assessment ${amount(k.net_assessed_amount)} · Outstanding balance is a current snapshot as of ${esc(timestamp(k.outstanding_as_of))}; this is not a historical balance for the selected collection period.</p>`;
  }

  function renderCategories(data) {
    const rows = data.fee_categories || [];
    const total = data.kpis?.official_academic_collections;
    if (data.section_status?.fee_categories === 'error') {
      byId('accountingFeeCategories').innerHTML = '<p class="text-muted mb-0">Fee-category data is unavailable.</p>';
      byId('accountingCategoryFoot').textContent = 'The category query did not return verified data.';
      return;
    }
    byId('accountingFeeCategories').innerHTML = rows.length ? rows.map((row, index) => {
      const ratio = row.percentage_of_collections;
      const safeRatio = ratio === null || ratio === undefined ? null : Math.max(0, Math.min(100, Number(ratio)));
      return `<div><div class="accounting-bar__meta"><span class="accounting-bar__label">${esc(row.label || 'Unmapped')}</span><span class="accounting-bar__amount">${amount(row.total)} <small class="text-muted">${safeRatio === null ? 'N/A' : `${safeRatio.toFixed(1)}%`}</small></span></div><div class="accounting-bar__track"><div class="accounting-bar__fill" style="width:${safeRatio === null ? 0 : safeRatio}%;background:${colors[index % colors.length]}"></div></div></div>`;
    }).join('') : '<p class="text-muted mb-0">No eligible allocations for this period.</p>';
    const sum = data.reconciliation?.category_total;
    byId('accountingCategoryFoot').textContent = `Category total ${amount(sum)} · ${data.reconciliation?.categories_match ? 'matches Total Collections' : 'reconciliation requires review'}. Unmapped allocations remain included.`;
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
      const pLabel = data.scope?.period_label || data.scope?.period || 'selected period';
      sub.textContent = `By verified date (${pLabel})`;
    }
    const hasTrend = labels.length > 0;
    chartWrap.hidden = !hasTrend;
    stateMessage.hidden = hasTrend;
    if (!hasTrend) {
      stateMessage.textContent = data.section_status?.trend === 'error' ? 'Collection movement is unavailable because its source query failed.' : 'No verified collection movement in the selected date range.';
      return;
    }
    const lastIdx = labels.length - 1;
    const digitalColors = labels.map((_, idx) => (idx === lastIdx ? '#2563EB' : '#1E3A8A'));
    const cashColors = labels.map((_, idx) => (idx === lastIdx ? '#93C5FD' : '#B4C6FC'));
    const datasets = [
      {
        label: 'Digital',
        data: digital,
        backgroundColor: digitalColors,
        hoverBackgroundColor: '#1D4ED8',
        borderRadius: { topLeft: 4, topRight: 4, bottomLeft: 0, bottomRight: 0 },
        borderSkipped: false,
        maxBarThickness: 32,
        barPercentage: 0.56,
        categoryPercentage: 0.78
      },
      {
        label: 'Cash',
        data: cash,
        backgroundColor: cashColors,
        hoverBackgroundColor: '#60A5FA',
        borderRadius: { topLeft: 4, topRight: 4, bottomLeft: 0, bottomRight: 0 },
        borderSkipped: false,
        maxBarThickness: 32,
        barPercentage: 0.56,
        categoryPercentage: 0.78
      }
    ];
    if (state.charts['accountingMovementChart'] && state.charts['accountingMovementChart'].config.type !== 'bar') {
      state.charts['accountingMovementChart'].destroy();
      delete state.charts['accountingMovementChart'];
    }
    chart('accountingMovementChart', {
      type: 'bar',
      data: { labels, datasets },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        interaction: { intersect: false, mode: 'index' },
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              label: (context) => ` ${context.dataset.label}: ${amount(context.raw)}`,
              footer: (items) => {
                const sum = items.reduce((acc, item) => acc + Number(item.raw || 0), 0);
                return `Total: ${amount(sum)}`;
              }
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
              font: (ctx) => ({ weight: ctx.index === lastIdx ? '700' : '500', size: 12 })
            }
          },
          y: {
            stacked: true,
            display: false,
            beginAtZero: true,
            grid: { display: false }
          }
        }
      }
    });
  }

  function renderDonut(data, canvasId, legendId, centerId, rows, centerTitle, centerValue, centerSub) {
    const valid = rows.filter((row) => Number(row.total) > 0);
    const labels = rows.map((row) => String(row.display_label || row.label));
    chart(canvasId, {
      type: 'doughnut',
      data: { labels, datasets: [{ data: rows.map((row) => Number(row.total || 0)), backgroundColor: rows.map((_, index) => colors[index % colors.length]), borderWidth: 2, borderColor: getComputedStyle(root).getPropertyValue('--acct-panel').trim() || '#fff' }] },
      options: { responsive: true, maintainAspectRatio: false, cutout: '70%', plugins: { legend: { display: false }, tooltip: { callbacks: { label: (context) => ` ${context.label}: ${amount(context.raw)}` } } } }
    });
    byId(legendId).innerHTML = valid.length ? valid.map((row, index) => `<div class="accounting-legend__row"><span class="accounting-legend__dot" style="background:${colors[rows.indexOf(row) % colors.length]}"></span><span class="accounting-legend__label">${esc(row.display_label || row.label)}</span><span class="accounting-legend__amount">${amount(row.total)}</span></div>`).join('') : '<p class="text-muted mb-0">No verified amounts for this period.</p>';
    byId(centerId).innerHTML = `<span>${esc(centerTitle)}</span><strong>${esc(centerValue)}</strong><span>${esc(centerSub)}</span>`;
  }

  function renderSales(data) {
    const sales = data.school_sales || {};
    const available = sales.total !== null && sales.total !== undefined && data.section_status?.school_sales !== 'unavailable';
    byId('accountingSalesTotal').textContent = available ? amount(sales.total) : 'Unavailable';
    const salesRows = sales.categories || [];
    renderDonut(data, 'accountingSalesChart', 'accountingSalesLegend', 'accountingSalesCenter', salesRows, 'School Sales', available ? amount(sales.total) : 'N/A', sales.units === null ? 'units unavailable' : `${Number(sales.units).toLocaleString()} units`);
    byId('accountingSalesDisclosure').textContent = sales.disclosure || 'Completed sales are separate from academic fee collections; period uses sale date.';
  }

  function renderMethods(data) {
    const methods = data.payment_methods || [];
    const methodTotalSum = data.reconciliation?.payment_method_total;
    const matched = data.reconciliation?.payment_methods_match;
    const available = data.section_status?.payment_methods !== 'error';
    const displayMethods = available ? methods.map((row) => ({ ...row, display_label: row.percentage_of_collections === null || row.percentage_of_collections === undefined ? row.label : `${row.label} · ${Number(row.percentage_of_collections).toFixed(1)}%` })) : [];
    renderDonut(data, 'accountingMethodsChart', 'accountingMethodsLegend', 'accountingMethodsCenter', displayMethods, 'Allocations', available ? amount(methodTotalSum) : 'Unavailable', available ? (matched ? 'reconciled' : 'review needed') : 'evidence unavailable');
    byId('accountingMethodsFoot').textContent = data.section_status?.payment_methods === 'error' ? 'Payment-method evidence is unavailable.' : `Payment-method total ${amount(methodTotalSum)} · ${matched ? 'matches Total Collections' : 'does not currently reconcile'}. Unclassified is retained in the total.`;
  }

  function renderRecent(data) {
    const rows = data.recent_collections || [];
    byId('accountingRecentRows').innerHTML = rows.length ? rows.map((row) => `<tr><td>${esc(timestamp(row.verified_at))}<small class="d-block text-muted">${esc(row.receipt_number || row.reference_number || 'Reference unavailable')}</small></td><td><strong>${esc(row.full_name || 'Payer unavailable')}</strong><small class="d-block text-muted">${esc(row.student_number || '')}</small></td><td>${esc(row.allocation_breakdown || 'Unmapped')}</td><td>${esc(row.payment_channel || 'Unclassified')}</td><td class="text-end fw-bold">${amount(row.total_applied)}</td><td><span class="badge text-bg-success">Verified</span></td></tr>`).join('') : '<tr><td class="accounting-empty" colspan="6">No verified collections in the selected period.</td></tr>';
  }

  function renderSources(data) {
    const k = data.kpis || {};
    const rows = [
      ['Selected period', data.scope?.period_label || data.scope?.period || 'Unavailable'],
      ['Academic term', `${data.scope?.academic_year || 'Unavailable'} · ${data.scope?.semester || 'Unavailable'} semester`],
      ['Report refreshed', timestamp(data.generated_at)],
      ['Outstanding balance basis', `Current snapshot · as of ${timestamp(k.outstanding_as_of)}`],
      ['Latest billing record update', timestamp(k.assessment_updated_at)],
      ['Current net assessed amount', amount(k.net_assessed_amount)],
      ['Efficiency formula', k.efficiency_formula || 'Unavailable'],
      ['Efficiency limitation', k.efficiency_basis || 'Unavailable'],
      ['Collection source', data.data_basis?.collections || 'Unavailable'],
      ['Fee / payout disclosure', data.data_basis?.gross_net || 'Unavailable'],
      ['School sales source', data.school_sales?.disclosure || 'Unavailable']
    ];
    byId('accountingSourceDetails').innerHTML = rows.map(([label, value]) => `<div><dt>${esc(label)}</dt><dd>${esc(value)}</dd></div>`).join('');
  }

  function render(data) {
    state.report = data;
    state.lastSuccess = data.generated_at || new Date().toISOString();
    renderWarnings(data);
    renderKpis(data);
    renderProgress(data);
    renderCategories(data);
    renderMovement(data);
    renderSales(data);
    renderMethods(data);
    renderRecent(data);
    renderSources(data);
    setRefreshState('ok', `Report refreshed ${timestamp(data.generated_at)} · next automatic check in 30 seconds while this tab is visible.`);
    byId('accountingDashboardContent').setAttribute('aria-busy', 'false');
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
      params.delete('start_date'); params.delete('end_date');
    }
    const now = new Date();
    if (period === 'month') {
      params.set('period_month', state.periodChanged ? String(now.getMonth() + 1) : (params.get('period_month') || String(now.getMonth() + 1)));
      params.set('period_year', state.periodChanged ? String(now.getFullYear()) : (params.get('period_year') || String(now.getFullYear())));
    }
    if (period === 'year') params.set('period_year', state.periodChanged ? String(now.getFullYear()) : (params.get('period_year') || String(now.getFullYear())));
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
    byId('accountingDashboardContent').setAttribute('aria-busy', 'true');
    setRefreshState('loading', 'Checking for new accounting activity…');
    try {
      const endpoint = root.dataset.endpoint || window.location.pathname;
      const response = await fetch(`${endpoint}?${params.toString()}`, { method: 'GET', credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
      const contentType = response.headers.get('content-type') || '';
      if (!contentType.includes('application/json')) throw new Error('SESSION_OR_PERMISSION');
      const payload = await response.json();
      if (response.status === 401 || response.status === 403) throw new Error(response.status === 401 ? 'SESSION_EXPIRED' : 'ACCESS_DENIED');
      if (!response.ok || !payload.ok || !payload.data) throw new Error(payload.error || 'REFRESH_FAILED');
      if (requestVersion === state.version) render(payload.data);
    } catch (error) {
      if (requestVersion === state.version) {
        const reason = error.message === 'SESSION_OR_PERMISSION' ? 'Session expired or access was denied. Sign in again to refresh this dashboard.' : error.message === 'ACCESS_DENIED' ? 'Your Accounting Manager dashboard permission was denied.' : error.message === 'SESSION_EXPIRED' ? 'Your session expired. Sign in again to refresh this dashboard.' : 'Latest refresh failed; showing the last successful report as stale.';
        setRefreshState('stale', `${reason}${state.lastSuccess ? ` Last successful data: ${timestamp(state.lastSuccess)}.` : ''}`);
        byId('accountingDashboardContent').setAttribute('aria-busy', 'false');
      }
    } finally {
      state.inFlight = false;
      if (state.queued && document.visibilityState === 'visible') { state.queued = false; refresh(); }
    }
  }

  document.querySelectorAll('.accounting-period-button').forEach((button) => button.addEventListener('click', () => {
    document.querySelectorAll('.accounting-period-button').forEach((item) => { item.classList.remove('is-active'); item.setAttribute('aria-pressed', 'false'); });
    button.classList.add('is-active'); button.setAttribute('aria-pressed', 'true');
    document.querySelector('.accounting-dashboard__custom-range').hidden = button.dataset.period !== 'custom';
    state.periodChanged = true; state.version += 1; refresh();
  }));
  byId('accountingRefreshButton')?.addEventListener('click', () => { state.version += 1; refresh(); });
  ['accountingAcademicYear', 'accountingStartDate', 'accountingEndDate'].forEach((id) => byId(id)?.addEventListener('change', () => { state.version += 1; refresh(); }));

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      const now = Date.now();
      if (now - state.lastVisibleRefresh < 1000) return;
      state.lastVisibleRefresh = now;
      refresh();
      startPolling();
    } else stopPolling();
  });
  function startPolling() {
    stopPolling();
    if (document.visibilityState === 'visible') state.timer = window.setInterval(refresh, 30000);
  }
  function stopPolling() { if (state.timer) { window.clearInterval(state.timer); state.timer = null; } }

  if (state.report) render(state.report);
  startPolling();
})();
