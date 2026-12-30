<?php
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();
requirePaymentPermission('payment.cashier_dashboard');
$requestedPeriod = $_GET['period'] ?? 'today';
$reportingControlPeriod = is_string($requestedPeriod) && in_array($requestedPeriod, ['today', 'week', 'month', 'year'], true) ? $requestedPeriod : 'today';
$cashierPhtNow = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
$dashboardMonth = filter_var($_GET['period_month'] ?? $cashierPhtNow->format('n'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: (int) $cashierPhtNow->format('n');
$dashboardYear = filter_var($_GET['period_year'] ?? $cashierPhtNow->format('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 9998]]) ?: (int) $cashierPhtNow->format('Y');
$cashierRole = getCurrentUserRoleKey();
$canCollectAcademic = paymentEffectivePermission($cashierRole, 'payment.collection');
$canSchoolSales = paymentEffectivePermission($cashierRole, 'payment.school_sales') && paymentSchoolSalesSellingEnabled();
$canVoidOrRefund = paymentEffectivePermission($cashierRole, 'cashier.void.request')
  && paymentEffectivePermission($cashierRole, 'cashier.void.execute');
$canWalkInHistory = paymentEffectivePermission($cashierRole, 'payment.walkin_history');
$pageTitle='Dashboard'; $activeModule='payment'; $activePage='cashier/dashboard';
$loadChartJs = true;
$extraHeadCss = [
  BASE_URL . '/modules/payment/assets/css/accounting-admin-dashboard.css?v=9',
  BASE_URL . '/modules/payment/assets/css/cashier/cashier-dashboard.css?v=3',
];
$breadcrumbs=[['label'=>'Payment Management','url'=>BASE_URL.'/modules/payment/index.php'],['label'=>'Dashboard','url'=>null]];
require_once __DIR__ . '/../../includes/PaymentUserGuideWidget.php';
paymentUserGuideRegisterAssets();
require_once ROOT_PATH . '/includes/breadcrumbs.php'; require_once ROOT_PATH . '/includes/layout-start.php';
?>
<?php renderBreadcrumbs($breadcrumbs); ?>
<main class="container-fluid pt-2 pb-4 payment-page pms-ui accounting-dashboard cashier-dashboard">
  <!-- Compact MIS/Stitch Header + Reporting Period Switcher -->
  <header class="mgr-header">
    <div class="mgr-header__title-group">
      <span class="mgr-header__icon"><i class="ti ti-cash-register" aria-hidden="true"></i></span>
      <div>
        <div class="mgr-header__title-row">
          <h1>Cashier Dashboard</h1>
          <span class="mgr-code-pill">Cashier Portal</span>
        </div>
        <p class="mgr-header__sub mb-1">Walk-in cash activity for <strong><?= htmlspecialchars(getCurrentUserName(), ENT_QUOTES, 'UTF-8') ?></strong></p>
        <p id="periodSummary" class="cashier-dashboard__date mb-0"><?= $reportingControlPeriod === 'today' ? 'Today · ' . htmlspecialchars($cashierPhtNow->format('F j, Y'), ENT_QUOTES, 'UTF-8') : 'Loading reporting period…' ?></p>
      </div>
    </div>
    <div class="mgr-header__actions d-flex align-items-center gap-2 flex-wrap">
      <?php paymentUserGuideButton('cashier', 'dashboard'); ?>
      <section class="cashier-period-card" aria-label="Dashboard reporting period">
        <span class="cashier-period-card__label"><i class="ti ti-calendar-stats me-1" aria-hidden="true"></i>Reporting period</span>
        <div class="cashier-period-tabs" role="group" aria-label="Choose dashboard reporting period">
          <?php foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'year' => 'This year'] as $periodValue => $periodLabel): ?>
            <button type="button" class="cashier-period-tab <?= $reportingControlPeriod === $periodValue ? 'is-active' : '' ?>" data-period="<?= $periodValue ?>" aria-pressed="<?= $reportingControlPeriod === $periodValue ? 'true' : 'false' ?>"><?= htmlspecialchars($periodLabel) ?></button>
          <?php endforeach; ?>
        </div>
        <div id="historicalPeriodControls" class="cashier-period-selection d-none">
          <select id="periodMonth" class="form-select form-select-sm d-none" aria-label="Reporting month"><?php for ($m=1; $m<=12; $m++): ?><option value="<?=$m?>" <?=$dashboardMonth===$m?'selected':''?>><?=htmlspecialchars(DateTimeImmutable::createFromFormat('!m', (string)$m)->format('F'))?></option><?php endfor; ?></select>
          <select id="periodYear" class="form-select form-select-sm" aria-label="Reporting year"><option value="<?=$dashboardYear?>" selected><?=$dashboardYear?></option></select>
        </div>
      </section>
    </div>
  </header>

  <?php if ($canCollectAcademic || $canSchoolSales || $canVoidOrRefund || $canWalkInHistory): ?>
    <section class="accounting-panel p-3 mb-4" aria-label="Cashier quick actions panel">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="small fw-bold text-uppercase text-muted"><i class="ti ti-bolt text-primary me-1" aria-hidden="true"></i>Quick Actions</span>
        <nav id="cashierQuickActions" class="d-flex flex-wrap align-items-center gap-2" aria-label="Cashier quick actions">
          <?php if ($canCollectAcademic): ?>
            <a class="btn btn-sm btn-primary fw-semibold" href="<?= BASE_URL ?>/modules/payment/pages/cashier/payment-collection-portal.php">
              <i class="ti ti-cash" aria-hidden="true"></i><span>Collect Academic Payment</span>
            </a>
          <?php endif; ?>
          <?php if ($canSchoolSales): ?>
            <a class="btn btn-sm btn-outline-primary fw-semibold" href="<?= BASE_URL ?>/modules/payment/pages/cashier/payment-collection-portal.php?view=school-items">
              <i class="ti ti-shopping-bag" aria-hidden="true"></i><span>School Sales POS</span>
            </a>
            <a class="btn btn-sm btn-outline-secondary fw-semibold" href="<?= BASE_URL ?>/modules/payment/pages/cashier/payment-collection-portal.php?view=school-items#cashierSchoolSalesClosingApp">
              <i class="ti ti-calculator" aria-hidden="true"></i><span>Daily Cash Closing</span>
            </a>
          <?php endif; ?>
          <?php if ($canVoidOrRefund): ?>
            <a class="btn btn-sm btn-outline-secondary fw-semibold" href="<?= BASE_URL ?>/modules/payment/pages/cashier/school-sale-void-requests.php">
              <i class="ti ti-receipt-refund" aria-hidden="true"></i><span>Voids &amp; Credit Refunds</span>
            </a>
          <?php endif; ?>
          <?php if ($canWalkInHistory): ?>
            <a class="btn btn-sm btn-outline-secondary fw-semibold" href="<?= BASE_URL ?>/modules/payment/pages/cashier/walk-in-transaction-history.php">
              <i class="ti ti-history" aria-hidden="true"></i><span>Transaction History</span>
            </a>
          <?php endif; ?>
        </nav>
      </div>
    </section>
  <?php endif; ?>

  <div id="dashboardAlert" class="small text-muted mb-3" role="status" aria-live="polite">Preparing report…</div>

  <!-- 3x2 Financial & Counter KPI Grid -->
  <section class="mgr-kpi-3x2 mb-4" aria-label="Cashier collection summary">
    <article class="accounting-kpi">
      <div class="accounting-kpi__top"><span class="accounting-kpi__label">Academic Payments</span><span class="accounting-kpi__icon"><i class="ti ti-school" aria-hidden="true"></i></span></div>
      <p id="academicKpi" class="accounting-kpi__value mgr-tabular">—</p>
      <div class="accounting-kpi__foot"><span id="academicCompare">Awaiting report data</span></div>
    </article>
    <article class="accounting-kpi">
      <div class="accounting-kpi__top"><span class="accounting-kpi__label">School Sales</span><span class="accounting-kpi__icon"><i class="ti ti-shopping-bag" aria-hidden="true"></i></span></div>
      <p id="salesKpi" class="accounting-kpi__value mgr-tabular">—</p>
      <div class="accounting-kpi__foot"><span id="salesCompare">Net of approved voids</span></div>
    </article>
    <article class="accounting-kpi">
      <div class="accounting-kpi__top"><span class="accounting-kpi__label">Total Collected</span><span class="accounting-kpi__icon"><i class="ti ti-cash" aria-hidden="true"></i></span></div>
      <p id="totalKpi" class="accounting-kpi__value mgr-tabular">—</p>
      <div class="accounting-kpi__foot"><span id="totalCompare">Net amount posted after change</span></div>
    </article>
    <article class="accounting-kpi">
      <div class="accounting-kpi__top"><span class="accounting-kpi__label">Receipts Rendered</span><span class="accounting-kpi__icon"><i class="ti ti-receipt" aria-hidden="true"></i></span></div>
      <p id="receiptKpi" class="accounting-kpi__value mgr-tabular">—</p>
      <div class="accounting-kpi__foot"><span>First authorized receipt renders only</span></div>
    </article>
    <article class="accounting-kpi">
      <div class="accounting-kpi__top"><span class="accounting-kpi__label">Transactions</span><span class="accounting-kpi__icon"><i class="ti ti-arrows-exchange" aria-hidden="true"></i></span></div>
      <p id="transactionKpi" class="accounting-kpi__value mgr-tabular">—</p>
      <div class="accounting-kpi__foot"><span>Verified walk-ins + completed sales</span></div>
    </article>
    <article class="accounting-kpi cashier-efficiency-card">
      <div class="accounting-kpi__top"><span class="accounting-kpi__label">Collection Efficiency</span><span class="accounting-kpi__icon"><i class="ti ti-target" aria-hidden="true"></i></span></div>
      <p id="collectionEfficiencyKpi" class="accounting-kpi__value mgr-tabular">—</p>
      <div class="accounting-kpi__foot"><span id="collectionEfficiencyNote">Official term collections vs. net assessment</span></div>
    </article>
  </section>

  <!-- Cash Collection Pace Chart -->
  <section class="accounting-panel mb-4" aria-labelledby="cashierTrendTitle">
    <div class="accounting-panel__heading">
      <div>
        <h2 id="cashierTrendTitle" class="mb-0"><i class="ti ti-chart-area-line text-primary me-1" aria-hidden="true"></i>Cash Collection Pace</h2>
        <p id="trendSubtitle" class="mb-0">Current period versus comparable prior period.</p>
      </div>
    </div>
    <div style="height:300px"><canvas id="trendChart" aria-label="Current and comparable prior cash collection trend"></canvas></div>
    <div id="trendState" class="small text-muted mt-2" role="status">Report data will appear here.</div>
  </section>

  <!-- Category Charts 6/6 Split -->
  <div class="row g-4 mb-4">
    <div class="col-xl-6">
      <section class="accounting-panel h-100" aria-labelledby="academicCatChartTitle">
        <div class="accounting-panel__heading">
          <div>
            <h2 id="academicCatChartTitle" class="mb-0"><i class="ti ti-category text-primary me-1" aria-hidden="true"></i>Academic Payments by Category</h2>
            <p class="mb-0">Verified academic allocations only.</p>
          </div>
        </div>
        <div style="height:270px"><canvas id="academicCategoryChart" aria-label="Verified academic allocations by fee category"></canvas></div>
        <div id="academicCategoryState" class="small text-muted mt-2" role="status"></div>
      </section>
    </div>
    <div class="col-xl-6">
      <section class="accounting-panel h-100" aria-labelledby="salesCatChartTitle">
        <div class="accounting-panel__heading">
          <div>
            <h2 id="salesCatChartTitle" class="mb-0"><i class="ti ti-shopping-cart text-primary me-1" aria-hidden="true"></i>School Sales by Category</h2>
            <p class="mb-0">Completed sales net of approved voids; excluded from academic balances.</p>
          </div>
        </div>
        <div style="height:270px"><canvas id="salesCategoryChart" aria-label="Completed school sales by category"></canvas></div>
        <div id="salesCategoryState" class="small text-muted mt-2" role="status"></div>
      </section>
    </div>
  </div>

  <!-- Student Quick Lookup -->
  <section class="accounting-panel mb-4" aria-labelledby="studentQuickLookupTitle">
    <div class="accounting-panel__heading flex-wrap">
      <div>
        <h2 id="studentQuickLookupTitle" class="mb-0"><i class="ti ti-user-search text-primary me-1" aria-hidden="true"></i>Student Quick Lookup</h2>
        <p class="mb-0">Basic balance and unpaid-category summary only.</p>
      </div>
      <div class="d-flex gap-2">
        <a id="dashboardTransactionsLink" class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>/modules/payment/pages/cashier/walk-in-transaction-history.php">
          <i class="ti ti-history me-1" aria-hidden="true"></i>Transactions
        </a>
      </div>
    </div>
    <div class="input-group">
      <span class="input-group-text"><i class="ti ti-search" aria-hidden="true"></i></span>
      <input id="studentQuery" class="form-control" placeholder="Student number or name" autocomplete="off">
      <button id="studentSearch" class="btn btn-primary" type="button"><i class="ti ti-search me-1" aria-hidden="true"></i>Search</button>
    </div>
    <div id="studentResults" class="list-group mt-2 d-none"></div>
    <div id="studentLookupMessage" class="small text-muted mt-2" role="status" aria-live="polite"></div>
    <div id="studentSummary" class="mgr-drawer-section mt-3 mb-0 d-none">
      <div class="d-flex flex-wrap justify-content-between gap-3">
        <div>
          <h3 id="lookupName" class="h5 fw-bold mb-1"></h3>
          <div id="lookupMeta" class="text-muted small"></div>
          <div id="lookupTerm" class="small text-muted mt-1"></div>
        </div>
        <div class="text-end">
          <small class="text-muted text-uppercase fw-bold">Outstanding</small>
          <p id="lookupBalance" class="h4 fw-bold text-danger mb-0 mgr-tabular"></p>
        </div>
      </div>
      <hr>
      <h4 class="mgr-drawer-section__title">Unpaid Categories</h4>
      <div id="lookupCategories" class="d-flex flex-wrap gap-2"></div>
      <div class="d-flex flex-wrap gap-2 mt-3">
        <a id="collectAction" class="btn btn-primary btn-sm"><i class="ti ti-cash me-1" aria-hidden="true"></i>Collect Payment</a>
        <a id="detailsAction" class="btn btn-outline-primary btn-sm"><i class="ti ti-file-description me-1" aria-hidden="true"></i>Full Details</a>
        <?php if (paymentSchoolSalesSellingEnabled()): ?>
          <a id="saleAction" class="btn btn-outline-secondary btn-sm"><i class="ti ti-shopping-cart me-1" aria-hidden="true"></i>New School Sale</a>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <!-- Recent Transactions (Desktop Table + Mobile Stacked Cards) -->
  <section class="accounting-panel" aria-labelledby="recentCashierTxTitle">
    <div class="accounting-panel__heading flex-wrap">
      <div>
        <h2 id="recentCashierTxTitle" class="mb-0"><i class="ti ti-list-details text-primary me-1" aria-hidden="true"></i>Recent Transactions</h2>
        <p class="mb-0">Same successful records used by this dashboard.</p>
      </div>
      <a id="recentTransactionsLink" href="<?= BASE_URL ?>/modules/payment/pages/cashier/walk-in-transaction-history.php" class="btn btn-sm btn-outline-primary"><span>View All</span><i class="ti ti-arrow-right" aria-hidden="true"></i></a>
    </div>
    <div class="table-responsive mgr-desktop-table">
      <table class="table table-hover align-middle mb-0">
        <thead>
          <tr>
            <th>Time</th>
            <th>Student</th>
            <th>Reference / Receipt #</th>
            <th>Payment Type</th>
            <th class="text-end">Applied / Sale Amount</th>
            <th>Status</th>
            <th class="text-center">Action</th>
          </tr>
        </thead>
        <tbody id="recentTransactions">
          <tr><td colspan="7" class="text-center text-muted py-4">Report data will appear here.</td></tr>
        </tbody>
      </table>
    </div>
    <div id="recentTransactionsMobile" class="mgr-mobile-cards" aria-label="Recent cashier transactions mobile list"></div>
  </section>
</main>
<script src="<?= BASE_URL ?>/modules/payment/assets/js/money-format.js"></script>
<script>
(() => {
 const base='<?= BASE_URL ?>', money=v=>'₱'+window.SMS2MoneyFormat.formatDecimal(v===null||v===undefined||v===''?'0.00':String(v));
 const billingMoney=v=>'₱'+window.SMS2MoneyFormat.formatDecimal(v);
 const toCents=v=>{const c=window.SMS2MoneyFormat.toCentavos(String(v??'0.00'));return c===null?0n:c;};
 const formatInt=v=>String(Math.trunc(Number(v)||0)).replace(/\B(?=(\d{3})+(?!\d))/g,',');
 const chartTickMoney=v=>{const n=Number(v);if(!Number.isFinite(n))return '₱0.00';const cents=Math.round(n*100);const neg=cents<0;const abs=Math.abs(cents);return money((neg?'-':'')+Math.floor(abs/100)+'.'+String(abs%100).padStart(2,'0'));};
 const statusPillClass=status=>{if(status==='Voided / Refunded')return 'mgr-status-pill is-danger';if(status==='Partially Refunded')return 'mgr-status-pill is-warning';if(status==='Completed'||status==='Verified')return 'mgr-status-pill is-success';return 'mgr-status-pill is-neutral';};
 const esc=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
 const businessDateTime=v=>{if(!v)return '—';const date=new Date(String(v).replace(' ','T')+'+08:00');return Number.isNaN(date.getTime())?String(v):date.toLocaleString('en-PH',{timeZone:'Asia/Manila'});};
 let trendChart,academicChart,salesChart,requestVersion=0,activePeriod='<?= htmlspecialchars($reportingControlPeriod, ENT_QUOTES, 'UTF-8') ?>',activeMonth=<?= $dashboardMonth ?>,activeYear=<?= $dashboardYear ?>;
 const monthSelect=document.getElementById('periodMonth'),yearSelect=document.getElementById('periodYear');
 function updatePeriodControls(){const wrap=document.getElementById('historicalPeriodControls');wrap.classList.toggle('d-none',!['month','year'].includes(activePeriod));monthSelect.classList.toggle('d-none',activePeriod!=='month');}
 function updateHistoryLinks(){const query=new URLSearchParams();if(['today','week','month','year'].includes(activePeriod))query.set('date_range',activePeriod);if(activePeriod==='month'){query.set('period_month',String(activeMonth));query.set('period_year',String(activeYear));}if(activePeriod==='year')query.set('period_year',String(activeYear));const href=base+'/modules/payment/pages/cashier/walk-in-transaction-history.php?'+query.toString();document.getElementById('dashboardTransactionsLink').href=href;document.getElementById('recentTransactionsLink').href=href;}
 const chartColors=()=>{const style=getComputedStyle(document.documentElement);return{text:style.getPropertyValue('--sms-chart-text').trim()||'#64748b',grid:style.getPropertyValue('--sms-chart-grid').trim()||'rgba(148,163,184,.18)',primary:style.getPropertyValue('--sms-primary').trim()||'#2563eb',prior:style.getPropertyValue('--sms-text-faint').trim()||'#94a3b8'};};
 const chart=(old,id,config)=>{if(old)old.destroy();return new Chart(document.getElementById(id),config)};
 const clearChart=(instance,id)=>{if(instance)instance.destroy();const canvas=document.getElementById(id);canvas.classList.add('d-none');return null};
 const comparison=(entry,label)=>{const cur=toCents(entry?.current??'0.00'),pri=toCents(entry?.prior??'0.00');if(pri<=0n)return 'No comparable prior data';const diff=cur>=pri?cur-pri:pri-cur;const tenths=(diff*1000n+(pri/2n))/pri;const pct=(tenths/10n).toString()+'.'+(tenths%10n).toString();return (cur>=pri?'↑ ':'↓ ')+pct+'% '+label;};
 async function loadDashboard(){const version=++requestVersion;const alert=document.getElementById('dashboardAlert');alert.className='small text-muted mb-3';alert.textContent=version===1?'Preparing report…':'Updating report…';try{const params=new URLSearchParams({period:activePeriod});if(activePeriod==='month'){params.set('period_month',String(activeMonth));params.set('period_year',String(activeYear));}if(activePeriod==='year')params.set('period_year',String(activeYear));const response=await fetch(base+'/modules/payment/api/cashier-dashboard-data.php?'+params.toString(),{credentials:'same-origin'});const data=await response.json();if(version!==requestVersion)return;if(!response.ok||data.error)throw new Error('Unable to load report data.');if(data.section_status?.kpis==='error')throw new Error('Core cashier totals are temporarily unavailable.');
  if(activePeriod==='month')activeMonth=Number(data.period_month)||activeMonth;if(['month','year'].includes(activePeriod))activeYear=Number(data.period_year)||activeYear;const years=[...(data.available_period_years||[]).map(Number),activeYear].filter((year,index,array)=>year>0&&array.indexOf(year)===index).sort((a,b)=>b-a);yearSelect.replaceChildren(...years.map(year=>new Option(String(year),String(year),false,year===activeYear)));monthSelect.value=String(activeMonth);updateHistoryLinks();
  const kpisUnavailable=data.section_status?.kpis==='error';const kpiValue=value=>kpisUnavailable?'Unavailable':money(value);const kpiCount=value=>kpisUnavailable?'Unavailable':formatInt(value);document.getElementById('academicKpi').textContent=kpiValue(data.kpis?.academic);document.getElementById('salesKpi').textContent=kpiValue(data.kpis?.sales);document.getElementById('totalKpi').textContent=kpiValue(data.kpis?.total_cash);document.getElementById('transactionKpi').textContent=kpiCount(data.kpis?.transactions);document.getElementById('receiptKpi').textContent=data.section_status?.receipts==='error'?'Unavailable':kpiCount(data.kpis?.receipts);
  const efficiency=data.collection_efficiency||{};document.getElementById('collectionEfficiencyKpi').textContent=efficiency.status==='error'?'Unavailable':efficiency.percentage===null||efficiency.percentage===undefined?'N/A':window.SMS2MoneyFormat.formatDecimal(String(efficiency.percentage))+'%';document.getElementById('collectionEfficiencyNote').textContent=efficiency.term?`Term-to-date · ${efficiency.term.academic_year} · ${efficiency.term.semester} semester`:'Official term collections vs. net assessment';
  ['academic','sales','total'].forEach(k=>document.getElementById(k+'Compare').textContent=comparison(data.comparison[k],data.comparison_label));document.getElementById('salesCompare').textContent+=' · net of approved voids';document.getElementById('totalCompare').textContent+=' · net after change & voids';document.getElementById('periodSummary').textContent=data.period_label;document.getElementById('trendSubtitle').textContent='Current period versus comparable prior period.';
  const missing=Number(data.data_integrity?.verified_walkins_missing_verified_at||0),mismatches=Number(data.data_integrity?.allocation_mismatch_count||0),integrityMsg=[missing?missing+' verified walk-in payment(s) across all periods are excluded because verification time is missing.':'',mismatches?mismatches+' verified walk-in payment(s) in the selected period need payment-allocation review. Totals reflect allocated amounts.':'' ].filter(Boolean).join(' ');if(integrityMsg&&window.smsPopup&&typeof window.smsPopup.notify==='function'){window.smsPopup.notify({type:'warning',title:'Cashier Data Integrity Notice',message:integrityMsg});}
   const colors=chartColors(),axis={ticks:{color:colors.text},grid:{color:colors.grid}};const trendHasValues=[...(data.trend?.current?.values||[]),...(data.trend?.prior?.values||[])].some(value=>toCents(value)>0n);if(data.section_status?.trend!=='error' && trendHasValues){document.getElementById('trendChart').classList.remove('d-none');trendChart=chart(trendChart,'trendChart',{type:'line',data:{labels:data.trend.current.labels,datasets:[{label:'Current period',data:data.trend.current.values.map(Number),borderColor:colors.primary,backgroundColor:'rgba(37,99,235,.12)',fill:true,tension:.3,borderWidth:2},{label:'Comparable prior',data:data.trend.prior.values.map(Number),borderColor:colors.prior,borderDash:[6,5],tension:.3,borderWidth:2}]},options:{responsive:true,maintainAspectRatio:false,interaction:{mode:'index',intersect:false},plugins:{legend:{position:'bottom',labels:{color:colors.text}}},scales:{x:axis,y:{...axis,beginAtZero:true,ticks:{...axis.ticks,callback:v=>chartTickMoney(v)}}}}});}else{trendChart=clearChart(trendChart,'trendChart');document.getElementById('trendState').textContent='No collections for this period.';}
   const academicRows=(data.academic_categories||[]).filter(row=>toCents(row.total)>0n);if(data.section_status?.academic_categories==='error'){academicChart=clearChart(academicChart,'academicCategoryChart');document.getElementById('academicCategoryState').textContent='Category information is temporarily unavailable.'}else if(academicRows.length){document.getElementById('academicCategoryChart').classList.remove('d-none');academicChart=chart(academicChart,'academicCategoryChart',{type:'bar',data:{labels:academicRows.map(r=>r.label),datasets:[{data:academicRows.map(r=>Number(r.total)),backgroundColor:colors.primary,borderRadius:5}]},options:{indexAxis:'y',responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:{...axis,beginAtZero:true,ticks:{...axis.ticks,callback:v=>chartTickMoney(v)}},y:axis}}});document.getElementById('academicCategoryState').textContent=''}else{academicChart=clearChart(academicChart,'academicCategoryChart');document.getElementById('academicCategoryState').textContent='No academic collections for this period.'}
   const saleRows=(data.sale_categories||[]).filter(row=>toCents(row.total)>0n);if(data.section_status?.sale_categories==='error'){salesChart=clearChart(salesChart,'salesCategoryChart');document.getElementById('salesCategoryState').textContent='School sales category information is temporarily unavailable.'}else if(saleRows.length){document.getElementById('salesCategoryChart').classList.remove('d-none');salesChart=chart(salesChart,'salesCategoryChart',{type:'bar',data:{labels:saleRows.map(r=>r.label),datasets:[{data:saleRows.map(r=>Number(r.total)),backgroundColor:colors.primary,borderRadius:5}]},options:{indexAxis:'y',responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:{...axis,beginAtZero:true,ticks:{...axis.ticks,callback:v=>chartTickMoney(v)}},y:axis}}});document.getElementById('salesCategoryState').textContent=''}else{salesChart=clearChart(salesChart,'salesCategoryChart');document.getElementById('salesCategoryState').textContent='No school sales for this period.'}
  const recent=document.getElementById('recentTransactions');
  const recentMobile=document.getElementById('recentTransactionsMobile');
  if(data.section_status?.recent_transactions==='error'){
    recent.innerHTML='<tr><td colspan="7" class="text-danger">Recent transactions are temporarily unavailable.</td></tr>';
    if(recentMobile) recentMobile.innerHTML='<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span><h3>Transactions Unavailable</h3><p>Recent transactions are temporarily unavailable.</p></div>';
  } else if(data.recent_transactions.length){
    recent.innerHTML=data.recent_transactions.map(row=>{const url=row.transaction_type==='School Sale'?base+'/modules/payment/pages/cashier/print-receipt.php?cash_sale_id='+encodeURIComponent(row.record_id):base+'/modules/payment/pages/cashier/print-receipt.php?payment_id='+encodeURIComponent(row.record_id);const mismatch=Number(row.allocation_mismatch)===1;const amountInfo=mismatch?'<small class="d-block text-danger">Header '+money(row.header_amount)+' · Allocated '+money(row.total)+' · Difference '+money(row.amount_difference)+'</small>':'';const isRefundedSale=row.transaction_type==='School Sale'&&toCents(row.refunded_total)>0n;const refundInfo=isRefundedSale?'<small class="d-block text-muted fw-normal mgr-tabular">Gross '+money(row.gross_total)+' · Refunded '+money(row.refunded_total)+'</small>':'';const pillTone=row.transaction_type==='School Sale'?'is-info':'is-neutral';return '<tr><td class="mgr-tabular">'+esc(businessDateTime(row.happened_at))+'</td><td>'+esc(row.full_name)+'<small class="d-block text-muted mgr-tabular">'+esc(row.student_number)+'</small></td><td class="fw-semibold mgr-tabular">'+esc(row.receipt)+'</td><td><span class="mgr-status-pill '+pillTone+'">'+esc(row.transaction_type)+'</span></td><td class="text-end fw-semibold mgr-tabular">'+money(row.total)+refundInfo+amountInfo+'</td><td><span class="'+statusPillClass(row.status)+'">'+esc(row.status)+'</span></td><td class="text-center"><a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="'+url+'" title="'+(row.transaction_type==='School Sale'?'Print sales invoice':'Print official receipt')+'" aria-label="'+(row.transaction_type==='School Sale'?'Print sales invoice':'Print official receipt')+'"><i class="ti ti-printer" aria-hidden="true"></i></a></td></tr>'}).join('');
    if(recentMobile){
      recentMobile.innerHTML=data.recent_transactions.map(row=>{const url=row.transaction_type==='School Sale'?base+'/modules/payment/pages/cashier/print-receipt.php?cash_sale_id='+encodeURIComponent(row.record_id):base+'/modules/payment/pages/cashier/print-receipt.php?payment_id='+encodeURIComponent(row.record_id);const isRefundedSale=row.transaction_type==='School Sale'&&toCents(row.refunded_total)>0n;const refundInfo=isRefundedSale?'<small class="d-block text-muted fw-normal mgr-tabular">Gross '+money(row.gross_total)+' · Refunded '+money(row.refunded_total)+'</small>':'';const pillTone=row.transaction_type==='School Sale'?'is-info':'is-neutral';return '<div class="mgr-mobile-card"><div class="mgr-mobile-card__row"><strong class="text-primary mgr-tabular">'+esc(row.receipt)+'</strong><span class="mgr-status-pill '+pillTone+'">'+esc(row.transaction_type)+'</span></div><div class="fw-semibold mt-1">'+esc(row.full_name)+' <small class="text-muted mgr-tabular">('+esc(row.student_number)+')</small></div><div class="mgr-mobile-card__meta d-flex flex-wrap align-items-center gap-2 mt-1"><span>'+esc(businessDateTime(row.happened_at))+'</span><span class="'+statusPillClass(row.status)+'">'+esc(row.status)+'</span></div><div class="mgr-mobile-card__row mt-2"><div><strong class="mgr-tabular">'+money(row.total)+'</strong>'+refundInfo+'</div><a class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener" href="'+url+'"><i class="ti ti-printer me-1" aria-hidden="true"></i>Receipt</a></div></div>'}).join('');
    }
  } else {
    recent.innerHTML='<tr><td colspan="7"><div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-receipt-off" aria-hidden="true"></i></span><h3>No Transactions</h3><p>No transactions found for this period.</p></div></td></tr>';
    if(recentMobile) recentMobile.innerHTML='<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-receipt-off" aria-hidden="true"></i></span><h3>No Transactions</h3><p>No transactions found for this period.</p></div>';
  }
  document.getElementById('trendState').textContent=data.section_status?.trend==='error'?'Trend data is temporarily unavailable.':trendHasValues?'Academic payments and net school sales.':'No transactions found for this period.';const recentUnavailable=data.section_status?.recent_transactions==='error';alert.className='small '+(data.partial?'text-warning':'text-muted')+' mb-3';alert.textContent=data.partial?'Some report sections are currently unavailable.':recentUnavailable?'Recent transaction data is temporarily unavailable.':data.recent_transactions.length?'Report updated':'No transactions found for this period.';
 }catch(error){if(version!==requestVersion)return;alert.className='small text-danger mb-3';alert.textContent='Unable to load report data.';if(window.smsPopup&&typeof window.smsPopup.notify==='function'){window.smsPopup.notify({type:'error',title:'Cashier Dashboard Unavailable',message:'Unable to load report data. Please try refreshing the period.'});}['academicKpi','salesKpi','totalKpi','transactionKpi','receiptKpi','collectionEfficiencyKpi'].forEach(id=>document.getElementById(id).textContent='Unavailable');document.getElementById('collectionEfficiencyNote').textContent='Collection efficiency data unavailable.';['academicCompare','salesCompare','totalCompare'].forEach(id=>document.getElementById(id).textContent='Unavailable');document.getElementById('recentTransactions').innerHTML='<tr><td colspan="7" class="text-center text-danger py-4">Report data unavailable.</td></tr>';const rm=document.getElementById('recentTransactionsMobile');if(rm)rm.innerHTML='<div class="mgr-modal-empty"><span class="mgr-modal-empty__icon"><i class="ti ti-alert-triangle" aria-hidden="true"></i></span><h3>Report Data Unavailable</h3><p>Try refreshing the reporting period.</p></div>';document.getElementById('trendState').textContent='Trend data unavailable.';document.getElementById('academicCategoryState').textContent='Category data unavailable.';document.getElementById('salesCategoryState').textContent='Category data unavailable.';trendChart=clearChart(trendChart,'trendChart');academicChart=clearChart(academicChart,'academicCategoryChart');salesChart=clearChart(salesChart,'salesCategoryChart');}}
 const query=document.getElementById('studentQuery'),results=document.getElementById('studentResults'),message=document.getElementById('studentLookupMessage');
 async function loadStudent(number){message.textContent='Loading financial summary…';results.classList.add('d-none');const response=await fetch(base+'/modules/payment/api/fetch_collection_billing.php?student_number='+encodeURIComponent(number),{credentials:'same-origin'});const data=await response.json();if(!response.ok||!data.success)throw new Error(data.message||'Student billing is unavailable.');document.getElementById('lookupName').textContent=data.name+' ('+data.student_number+')';document.getElementById('lookupMeta').textContent=data.course_year;document.getElementById('lookupTerm').textContent=[data.academic_year,data.semester].filter(Boolean).join(' • ');document.getElementById('lookupBalance').textContent=billingMoney(data.balance);document.getElementById('lookupCategories').innerHTML=(data.breakdown?.categories||[]).map(c=>'<span class="mgr-status-pill is-neutral">'+esc(c.category_name)+' · <strong class="mgr-tabular">'+billingMoney(c.category_total)+'</strong></span>').join('')||'<span class="text-muted small">No unpaid categories.</span>';const encoded=encodeURIComponent(data.student_number);document.getElementById('collectAction').href=base+'/modules/payment/pages/cashier/payment-collection-portal.php?student_number='+encoded;document.getElementById('detailsAction').href=base+'/modules/payment/pages/cashier/payment-collection-portal.php?student_number='+encoded+'&mode=details';const saleAction=document.getElementById('saleAction');if(saleAction)saleAction.href=base+'/modules/payment/pages/cashier/payment-collection-portal.php?view=school-items&student_number='+encoded;document.getElementById('studentSummary').classList.remove('d-none');message.textContent='';}
 async function search(){document.getElementById('studentSummary').classList.add('d-none');message.textContent='Searching…';try{const response=await fetch(base+'/modules/payment/api/cashier-student-search.php?q='+encodeURIComponent(query.value.trim()),{credentials:'same-origin'});const data=await response.json();if(!response.ok||!data.success)throw new Error(data.message||'Search failed.');if(!data.students.length){message.textContent='No matching student found.';results.classList.add('d-none');return}if(data.students.length===1){await loadStudent(data.students[0].student_number);return}results.innerHTML=data.students.map(s=>'<button type="button" class="list-group-item list-group-item-action" data-number="'+esc(s.student_number)+'"><strong>'+esc(s.full_name)+'</strong><small class="d-block text-muted">'+esc(s.student_number)+' · '+esc(s.course)+' · Year '+esc(s.year_level)+'</small></button>').join('');results.classList.remove('d-none');message.textContent='Select a student.';results.querySelectorAll('button').forEach(b=>b.addEventListener('click',()=>loadStudent(b.dataset.number).catch(e=>message.textContent=e.message)))}catch(error){message.textContent=error.message;results.classList.add('d-none')}}
 document.querySelectorAll('[data-period]').forEach(button=>button.addEventListener('click',()=>{activePeriod=button.dataset.period;document.querySelectorAll('[data-period]').forEach(option=>{const selected=option===button;option.classList.toggle('is-active',selected);option.setAttribute('aria-pressed',selected?'true':'false')});updatePeriodControls();updateHistoryLinks();loadDashboard()}));
 monthSelect.addEventListener('change',()=>{activeMonth=Number(monthSelect.value);updateHistoryLinks();loadDashboard()});yearSelect.addEventListener('change',()=>{activeYear=Number(yearSelect.value);updateHistoryLinks();loadDashboard()});updatePeriodControls();updateHistoryLinks();
 document.getElementById('studentSearch').addEventListener('click',search);query.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();search()}});loadDashboard();
 window.addEventListener('sms2:themechange',()=>loadDashboard());
})();
</script>
<?php paymentUserGuideDrawer('cashier', 'dashboard'); ?>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>

