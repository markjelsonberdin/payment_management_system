document.addEventListener('DOMContentLoaded', () => {
  const app = document.getElementById('officerDashboard');
  if (!app) return;

  const form = document.getElementById('officerDashboardFilters');
  const yearSelect = document.getElementById('officerAcademicYear');
  const semSelect = document.getElementById('officerSemester');
  const stateEl = document.getElementById('officerDashboardState');
  const updatedEl = document.getElementById('officerDashboardUpdated');
  const refreshBtn = document.getElementById('officerRefreshBtn');

  const charts = {};
  let hasInitializedScope = false;
  let lastDashboardData = null;
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  }[c]));
  const numFmt = (n) => Number(n || 0).toLocaleString('en-PH');
  const billingUrl = (params) => `${app.dataset.billingUrl}?${new URLSearchParams(params)}`;
  const formatSemesterLabel = (sem) => (sem === 'Summer' ? 'Summer Term' : `${sem || '1st'} Semester`);
  const canonicalBulkStatus = (status) => {
    const s = String(status || '').trim();
    if (s === 'Approved') return 'APPROVED_PENDING_POSTING';
    if (s === 'Failed' || s === 'CompletedWithExceptions') return 'POSTING_FAILED';
    if (s === 'Draft' || s === 'Running') return 'DRAFT';
    if (s === 'Completed') return 'POSTED';
    return s;
  };
  const dateTime = (v) => {
    if (!v) return '—';
    const d = new Date(String(v).replace(' ', 'T'));
    return Number.isNaN(d.getTime())
      ? String(v)
      : d.toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'short' });
  };

  function makeChart(id, config) {
    if (charts[id]) charts[id].destroy();
    const canvas = document.getElementById(id);
    if (canvas) charts[id] = new Chart(canvas, config);
  }

  function statusPillMeta(run) {
    const s = String(run.status || '');
    if (['Approved', 'APPROVED_PENDING_POSTING', 'POSTED', 'Completed'].includes(s)) {
      const label = s === 'APPROVED_PENDING_POSTING' ? 'Approved' : (s === 'POSTED' ? 'Posted' : s);
      return { label, pill: 'ap-pill--success', action: s === 'Approved' || s === 'APPROVED_PENDING_POSTING' ? 'Post / View' : 'View', linkClass: 'ap-table-link--primary' };
    }
    if (['Failed', 'POSTING_FAILED', 'CompletedWithExceptions', 'RETURNED_FOR_CORRECTION'].includes(s)) {
      const fCnt = Number(run.failed_count || 0);
      const label = s === 'RETURNED_FOR_CORRECTION'
        ? 'Returned'
        : (fCnt > 0 ? `Failed (${fCnt})` : 'Needs Action');
      return { label, pill: 'ap-pill--error', action: 'Resume', linkClass: 'ap-table-link--error' };
    }
    if (['Running', 'Draft', 'DRAFT', 'SUBMITTED', 'RESUBMITTED'].includes(s)) {
      const label = ['SUBMITTED', 'RESUBMITTED'].includes(s) ? 'Awaiting Manager' : 'Needs Review';
      return { label, pill: 'ap-pill--info', action: 'Resume', linkClass: 'ap-table-link--primary' };
    }
    return { label: s || 'Pending', pill: 'ap-pill--neutral', action: 'View', linkClass: 'ap-table-link--primary' };
  }

  function renderKpis(data) {
    const k = data.kpis || {};
    const scopeAy = esc((data.scope?.academic_year || '').replace('-', '–'));
    const failedCnt = Number(k.runs_failed_count || 0);
    const draftCnt = Number(k.runs_draft_review_count || 0);
    const needsTotal = Number(k.runs_needing_action || 0);
    const weekAdded = Number(k.approved_runs_this_week || 0);
    const waitingBank = Number(k.concerns_waiting_bank || 0);

    const cards = [
      {
        key: 'individual',
        accent: 'is-primary',
        label: 'Active Fee Versions',
        value: numFmt(k.active_fees),
        valueClass: '',
        note: `Published for AY ${scopeAy || 'Selected'}`,
        noteClass: 'ap-kpi-note--success',
        noteIcon: 'ti-circle-check',
        icon: 'ti-layers-subtract',
        iconClass: 'ap-kpi-icon--primary',
      },
      {
        key: 'approved',
        accent: 'is-success',
        label: 'Approved Runs',
        value: numFmt(k.approved_runs),
        valueClass: '',
        note: weekAdded > 0 ? `+${numFmt(weekAdded)} this week` : 'Ready for posting',
        noteClass: 'ap-kpi-note--success',
        noteIcon: 'ti-trending-up',
        icon: 'ti-circle-check',
        iconClass: 'ap-kpi-icon--success',
      },
      {
        key: 'action',
        accent: needsTotal > 0 ? 'is-danger' : 'is-success',
        label: 'Runs Needing Action',
        value: numFmt(needsTotal),
        valueClass: needsTotal > 0 ? 'ap-kpi-value--error' : '',
        note: needsTotal > 0 ? `${numFmt(failedCnt)} failed, ${numFmt(draftCnt)} draft/review` : 'All runs clear',
        noteClass: needsTotal > 0 ? 'ap-kpi-note--error' : 'ap-kpi-note--success',
        noteIcon: '',
        icon: 'ti-alert-triangle',
        iconClass: needsTotal > 0 ? 'ap-kpi-icon--error' : 'ap-kpi-icon--success',
      },
      {
        key: 'concerns',
        accent: waitingBank > 0 ? 'is-warning' : 'is-info',
        label: 'Pending Payment Concerns',
        value: numFmt(k.pending_concerns),
        valueClass: '',
        note: waitingBank > 0 ? `${numFmt(waitingBank)} flagged for AUB check` : 'Queue up to date',
        noteClass: waitingBank > 0 ? 'ap-kpi-note--info' : '',
        noteIcon: '',
        icon: 'ti-headset',
        iconClass: 'ap-kpi-icon--secondary',
      },
    ];

    document.getElementById('officerKpis').innerHTML = cards.map((c) => `
      <div class="col-12 col-sm-6 col-xl-3">
        <a class="ap-card ap-kpi-card ${c.accent}" data-kpi="${c.key}" href="#">
          <div>
            <div class="ap-kpi-top">
              <span class="ap-label-xs mb-0">${esc(c.label)}</span>
              <span class="ap-kpi-icon ${c.iconClass}" aria-hidden="true"><i class="ti ${c.icon}"></i></span>
            </div>
            <div class="ap-kpi-value ${c.valueClass}">${esc(c.value)}</div>
          </div>
          <p class="ap-kpi-note ${c.noteClass}">
            ${c.noteIcon ? `<i class="ti ${c.noteIcon}" aria-hidden="true"></i>` : ''}
            <span>${esc(c.note)}</span>
          </p>
        </a>
      </div>
    `).join('');

    document.querySelectorAll('[data-kpi]').forEach((link) => {
      link.addEventListener('click', (event) => {
        event.preventDefault();
        const key = link.dataset.kpi;
        if (key === 'individual') location.href = billingUrl({ tab: 'individual' });
        if (key === 'approved') location.href = billingUrl({ tab: 'bulk', bulk_status: 'APPROVED_PENDING_POSTING' });
        if (key === 'action') location.href = billingUrl({ tab: 'bulk', bulk_status: 'POSTING_FAILED,RETURNED_FOR_CORRECTION' });
        if (key === 'concerns') location.href = app.dataset.concernsUrl;
      });
    });
  }

  function renderTrend(data) {
    const trend = data.assessment_trend || {};
    const labels = (trend.labels || []).map((l) => String(l).split(' · ')[0]);
    const bulkVals = trend.bulk || [];
    const indivVals = trend.individual || [];
    const hasAny = [...bulkVals, ...indivVals].some((v) => Number(v) > 0);
    const empty = document.getElementById('assessmentTrendEmpty');
    const wrap = document.getElementById('assessmentTrendWrap');

    if (!hasAny) {
      wrap.classList.add('d-none');
      empty.classList.remove('d-none');
      empty.textContent = 'No completed student fee assessments recorded in the last 7 days.';
      return;
    }

    empty.classList.add('d-none');
    wrap.classList.remove('d-none');

    const rootStyles = window.getComputedStyle(app);
    const tickColor = rootStyles.getPropertyValue('--ap-ink-muted').trim() || '#667085';
    const gridColor = rootStyles.getPropertyValue('--ap-border').trim() || 'rgba(197, 197, 211, 0.35)';

    makeChart('assessmentTrendChart', {
      type: 'bar',
      data: {
        labels,
        datasets: [
          {
            label: 'Bulk Runs',
            data: bulkVals,
            backgroundColor: '#1e3a8a',
            borderRadius: { bottomLeft: 4, bottomRight: 4 },
            maxBarThickness: 34,
          },
          {
            label: 'Individual',
            data: indivVals,
            backgroundColor: '#27c38a',
            borderRadius: { topLeft: 4, topRight: 4 },
            maxBarThickness: 34,
          },
        ],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
          legend: { display: false },
          tooltip: {
            mode: 'index',
            intersect: false,
          },
        },
        scales: {
          x: {
            stacked: true,
            grid: { display: false },
            ticks: { color: tickColor, font: { size: 11, weight: '600' } },
          },
          y: {
            stacked: true,
            beginAtZero: true,
            border: { display: false },
            grid: { color: gridColor },
            ticks: { precision: 0, color: tickColor, font: { size: 11 } },
          },
        },
      },
    });
  }

  function renderOutcomes(data) {
    const s = data.outcomes_summary || { total: 0, assigned: 0, skipped: 0, failed: 0, assigned_pct: 0, skipped_pct: 0, failed_pct: 0 };
    const empty = document.getElementById('outcomesEmpty');
    const wrap = document.getElementById('outcomesWrap');

    if (!Number(s.total)) {
      wrap.classList.add('d-none');
      empty.classList.remove('d-none');
      empty.textContent = 'No bulk assignment outcomes recorded for this term yet.';
      return;
    }

    empty.classList.add('d-none');
    wrap.classList.remove('d-none');
    document.getElementById('outcomesTotalValue').textContent = numFmt(s.total);
    document.getElementById('outcomesLegend').innerHTML = `
      <div class="ap-donut-legend-row">
        <span><span class="ap-legend-dot" style="background:#27c38a"></span>Assigned</span>
        <strong>${esc(s.assigned_pct)}%</strong>
      </div>
      <div class="ap-donut-legend-row">
        <span><span class="ap-legend-dot" style="background:#2170e4"></span>Skipped</span>
        <strong>${esc(s.skipped_pct)}%</strong>
      </div>
      <div class="ap-donut-legend-row">
        <span><span class="ap-legend-dot" style="background:#ba1a1a"></span>Failed</span>
        <strong class="text-danger">${esc(s.failed_pct)}%</strong>
      </div>
    `;

    makeChart('outcomesChart', {
      type: 'doughnut',
      data: {
        labels: ['Assigned', 'Skipped', 'Failed'],
        datasets: [{
          data: [Number(s.assigned), Number(s.skipped), Number(s.failed)],
          backgroundColor: ['#27c38a', '#2170e4', '#ba1a1a'],
          borderWidth: 0,
          hoverOffset: 4,
        }],
      },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        cutout: '72%',
        plugins: {
          legend: { display: false },
          tooltip: {
            callbacks: {
              label: (ctx) => `${ctx.label}: ${numFmt(ctx.raw)}`,
            },
          },
        },
      },
    });
  }

  function renderQueue(data) {
    const rows = data.work_queue || [];
    const tbody = document.getElementById('workQueueRows');
    const mobileHost = document.getElementById('workQueueMobile');

    if (!rows.length) {
      tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">No active or recent bulk billing runs for this term.</td></tr>';
      mobileHost.innerHTML = '<div class="ap-empty-state text-muted small">No active or recent bulk billing runs for this term.</div>';
      return;
    }

    tbody.innerHTML = rows.map((run) => {
      const m = statusPillMeta(run);
      const href = billingUrl({ tab: 'bulk', run_id: run.run_id });
      const semShort = run.semester === 'Summer' ? 'Summer' : `${run.semester} Sem`;
      return `
        <tr>
          <td class="fw-semibold" style="color:var(--ap-primary)">${esc(run.run_code || ('#' + run.run_id))}</td>
          <td class="text-muted">${esc(semShort)}</td>
          <td>${esc(run.cohort_label)}</td>
          <td>${numFmt(run.student_count)}</td>
          <td><span class="ap-pill ${m.pill}">${esc(m.label)}</span></td>
          <td class="text-end"><a class="ap-table-link ${m.linkClass}" href="${esc(href)}">${esc(m.action)}</a></td>
        </tr>
      `;
    }).join('');

    mobileHost.innerHTML = rows.map((run) => {
      const m = statusPillMeta(run);
      const href = billingUrl({ tab: 'bulk', run_id: run.run_id });
      const semShort = run.semester === 'Summer' ? 'Summer' : `${run.semester} Sem`;
      return `
        <div class="ap-mobile-row">
          <div class="d-flex justify-content-between align-items-center mb-1">
            <span class="fw-semibold" style="color:var(--ap-primary)">${esc(run.run_code || ('#' + run.run_id))}</span>
            <span class="ap-pill ${m.pill}">${esc(m.label)}</span>
          </div>
          <div class="small text-muted mb-1">${esc(semShort)} · ${esc(run.cohort_label)} · ${numFmt(run.student_count)} Student(s)</div>
          <a class="ap-table-link ${m.linkClass}" href="${esc(href)}">${esc(m.action)} →</a>
        </div>
      `;
    }).join('');
  }

  function renderAttention(data) {
    const a = data.attention || {};
    const items = a.items || [];
    const total = Number(a.total_items || items.length || 0);
    const badge = document.getElementById('attentionCountBadge');
    const host = document.getElementById('attentionRequired');

    badge.textContent = `${numFmt(total)} Item${total === 1 ? '' : 's'}`;
    badge.className = `ap-pill ${total > 0 ? 'ap-pill--error' : 'ap-pill--success'}`;

    if (!items.length) {
      host.innerHTML = '<div class="ap-notice ap-notice--success"><i class="ti ti-circle-check fs-5" aria-hidden="true"></i><div><p class="ap-notice-title">All Clear</p><p class="ap-notice-sub">No runs, concerns, or unmatched AUB rows require immediate attention.</p></div></div>';
      return;
    }

    host.innerHTML = items.map((item) => {
      const isErr = item.tone === 'error';
      let href = billingUrl({ tab: 'bulk' });
      if (item.target === 'concerns') href = app.dataset.concernsUrl;
      else if (item.target === 'aub') href = app.dataset.aubUrl;
      else if (item.run_id) href = billingUrl({ tab: 'bulk', run_id: item.run_id });
      else if (item.bulk_status) href = billingUrl({ tab: 'bulk', bulk_status: canonicalBulkStatus(item.bulk_status) });

      return `
        <a class="ap-notice ${isErr ? 'ap-notice--error' : 'ap-notice--info'}" href="${esc(href)}">
          <i class="ti ${isErr ? 'ti-alert-circle' : 'ti-clock-exclamation'} fs-5 flex-shrink-0 mt-1" aria-hidden="true"></i>
          <div>
            <p class="ap-notice-title">${esc(item.title)}</p>
            <p class="ap-notice-sub">${esc(item.subtitle)}</p>
          </div>
        </a>
      `;
    }).join('');
  }

  function renderActivity(data) {
    const rows = data.recent_activity || [];
    const host = document.getElementById('recentOperationalList');

    if (!rows.length) {
      host.innerHTML = '<li class="text-muted small py-3 text-center">No recent operational activity recorded for this term yet.</li>';
      return;
    }

    host.innerHTML = rows.map((r) => {
      const dotCls = {
        success: 'ap-activity-dot--success',
        info: 'ap-activity-dot--info',
        error: 'ap-activity-dot--error',
      }[r.tone] || 'ap-activity-dot--primary';
      return `
        <li class="ap-activity-item">
          <span class="ap-activity-dot ${dotCls}" aria-hidden="true"></span>
          <div class="min-w-0 flex-grow-1">
            <div class="small fw-medium">${esc(r.detail)}</div>
            <div class="text-muted" style="font-size:0.72rem">${esc(dateTime(r.occurred_at))}</div>
          </div>
        </li>
      `;
    }).join('');
  }

  function renderMySummary(data) {
    const m = data.my_summary || {};
    const ay = (data.scope?.academic_year || '').replace('-', '–');
    const sem = data.scope?.semester === 'Summer' ? 'Summer Term' : `${data.scope?.semester || '1st'} Semester`;
    document.getElementById('mySummaryScopeNote').textContent =
      `Personal summary scoped strictly to your own Accounting Officer runs for AY ${ay} (${sem}).`;
    document.getElementById('mySummaryRuns').textContent = numFmt(m.my_runs);
    document.getElementById('mySummaryStudents').textContent = numFmt(m.assessed_students);
    document.getElementById('mySummaryTotal').textContent = m.assessed_total_display || '₱0.00';
  }

  function bindQuickActions() {
    document.querySelectorAll('[data-quick]').forEach((link) => {
      if (link.dataset.bound === '1') return;
      link.dataset.bound = '1';
      link.addEventListener('click', (e) => {
        e.preventDefault();
        const q = link.dataset.quick;
        if (q === 'individual') location.href = billingUrl({ tab: 'individual' });
        if (q === 'bulk') location.href = billingUrl({ tab: 'bulk' });
        if (q === 'concerns') location.href = app.dataset.concernsUrl;
        if (q === 'aub') location.href = app.dataset.aubUrl;
      });
    });
  }

  async function load(event) {
    if (event) event.preventDefault();
    if (stateEl) {
      stateEl.className = 'small text-muted';
      stateEl.textContent = 'Loading operational dashboard…';
    }
    if (refreshBtn) refreshBtn.disabled = true;

    try {
      const params = new URLSearchParams();
      if (hasInitializedScope) {
        if (yearSelect.value) params.set('academic_year', yearSelect.value);
        if (semSelect.value) params.set('semester', semSelect.value);
      }

      const query = params.toString();
      const response = await fetch(query ? `${app.dataset.api}?${query}` : app.dataset.api, { credentials: 'same-origin' });
      const data = await response.json();
      if (!response.ok || !data.ok) {
        throw new Error('Operational dashboard could not be loaded.');
      }

      if (!yearSelect.options.length) {
        const seenYears = new Set();
        const uniqueYears = [];
        (data.filter_options?.terms || []).forEach((t) => {
          if (t.academic_year && !seenYears.has(t.academic_year)) {
            seenYears.add(t.academic_year);
            uniqueYears.push(t.academic_year);
          }
        });
        yearSelect.innerHTML = uniqueYears
          .map((ay) => `<option value="${esc(ay)}">AY ${esc(ay.replace('-', '–'))}</option>`)
          .join('');
      }
      yearSelect.value = data.scope.academic_year;
      semSelect.value = data.scope.semester;
      hasInitializedScope = true;
      lastDashboardData = data;

      renderKpis(data);
      renderTrend(data);
      renderOutcomes(data);
      renderQueue(data);
      renderAttention(data);
      renderActivity(data);
      renderMySummary(data);

      if (updatedEl) updatedEl.textContent = `Updated ${new Date().toLocaleTimeString('en-PH', { timeStyle: 'short' })}`;
      if (stateEl) stateEl.textContent = `AY ${data.scope.academic_year.replace('-', '–')} · ${formatSemesterLabel(data.scope.semester)} · Live operational metrics`;
      bindQuickActions();
    } catch {
      if (stateEl) stateEl.textContent = 'Operational dashboard data could not be loaded.';
      window.smsPopup?.notify({
        type: 'error',
        title: 'Dashboard unavailable',
        message: 'Operational dashboard is temporarily unavailable. Please try again.',
      });
    } finally {
      if (refreshBtn) refreshBtn.disabled = false;
    }
  }

  const themeObserver = new MutationObserver(() => {
    if (lastDashboardData) renderTrend(lastDashboardData);
  });
  themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });

  yearSelect.addEventListener('change', load);
  semSelect.addEventListener('change', load);
  form.addEventListener('submit', load);
  if (refreshBtn) refreshBtn.addEventListener('click', load);
  bindQuickActions();
  load();
});
