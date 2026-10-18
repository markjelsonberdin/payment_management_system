'use strict';

const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');

const source = fs.readFileSync('modules/payment/assets/js/accounting-admin-dashboard.js', 'utf8');
const nodes = new Map();
function node(id) {
  if (!nodes.has(id)) nodes.set(id, {
    id, dataset: {}, innerHTML: '', textContent: '', hidden: false, attributes: {}, listeners: {},
    classList: { values: new Set(), add(v) { this.values.add(v); }, remove(v) { this.values.delete(v); }, toggle(v, on) { on ? this.values.add(v) : this.values.delete(v); }, contains(v) { return this.values.has(v); } },
    setAttribute(k, v) { this.attributes[k] = v; }, addEventListener(k, fn) { this.listeners[k] = fn; }
  });
  return nodes.get(id);
}
const buttons = ['today', 'month'].map((period) => {
  const item = node(`button-${period}`);
  item.dataset.period = period;
  item.listeners = {};
  item.addEventListener = function (event, listener) { this.listeners[event] = listener; };
  item.classList = { values: new Set(period === 'today' ? ['is-active'] : []), add(v) { this.values.add(v); }, remove(v) { this.values.delete(v); }, toggle(v, on) { on ? this.values.add(v) : this.values.delete(v); } };
  return item;
});
let visibilityListener;
let intervalCallback;
let intervalDelay;
let fetchCalls = 0;
const resolvers = [];
const document = {
  visibilityState: 'visible',
  getElementById: node,
  querySelectorAll(selector) { return selector === '.accounting-period-button' ? buttons : []; },
  querySelector(selector) {
    if (selector === '.accounting-dashboard__custom-range') return node('custom-range');
    if (selector === '.accounting-period-button.is-active') return buttons.find((button) => button.classList.values.has('is-active')) || buttons[0];
    return null;
  },
  addEventListener(event, callback) { if (event === 'visibilitychange') visibilityListener = callback; }
};
const window = {
  ACCOUNTING_ADMIN_DASHBOARD_BOOTSTRAP: {
    generated_at: '2026-10-18T10:00:00+08:00',
    scope: { period: 'today', period_label: 'Today', academic_year: '2026-2027', semester: '1st' },
    kpis: { official_academic_collections: 0, term_to_date_collections: 0, outstanding_balance: 0, net_assessed_amount: 1, collection_efficiency: 0, outstanding_as_of: '2026-10-18T10:00:00+08:00' },
    fee_categories: [], payment_methods: [], trend: { labels: [], current: [] }, recent_collections: [],
    filter_options: { terms: [] }, integrity_warnings: [], section_status: { payment_methods: 'ok', school_sales: 'unavailable' },
    school_sales: { total: null, categories: [], disclosure: 'Unavailable' }, reconciliation: { categories_match: true, payment_methods_match: true, status: 'matched' },
    data_basis: {}
  },
  location: { pathname: '/modules/payment/pages/accounting_admin/dashboard.php', search: '' },
  setInterval(fn, delay) { intervalCallback = fn; intervalDelay = delay; return 1; },
  clearInterval() { intervalCallback = null; },
  setTimeout
};
const context = {
  window, document, URLSearchParams, Intl, Number, Math, Date, Promise, setTimeout,
  getComputedStyle: () => ({ getPropertyValue: () => '#fff' }),
  fetch: () => {
    fetchCalls += 1;
    return new Promise((resolve, reject) => resolvers.push({ resolve, reject }));
  },
  console
};
node('accountingAdminDashboard').dataset.endpoint = '/modules/payment/pages/accounting_admin/dashboard.php';
vm.runInNewContext(source, context, { filename: 'accounting-admin-dashboard.js' });

function response(data, status = 200, contentType = 'application/json') {
  return { ok: status >= 200 && status < 300, status, headers: { get: () => contentType }, json: async () => ({ ok: true, data }) };
}
function report(generated) {
  return { ...window.ACCOUNTING_ADMIN_DASHBOARD_BOOTSTRAP, generated_at: generated };
}
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

(async () => {
  assert.equal(intervalDelay, 30000, 'polling interval is exactly 30 seconds');
  assert.equal(typeof intervalCallback, 'function', 'visible tab starts polling');
  assert.match(node('accountingKpis').innerHTML, /Unavailable/, 'missing method evidence is not displayed as a verified zero');
  assert.match(node('accountingProgress').innerHTML, /progress unavailable/i, 'unreconciled progress has an explicit unavailable state');

  document.visibilityState = 'hidden';
  intervalCallback();
  await flush();
  assert.equal(fetchCalls, 0, 'hidden-tab timer does not request dashboard data');
  document.visibilityState = 'visible';
  visibilityListener();
  assert.equal(fetchCalls, 1, 'returning to visible immediately refreshes once');

  buttons[1].listeners.click();
  assert.equal(fetchCalls, 1, 'filter changes do not overlap an in-flight request');
  resolvers.shift().resolve(response(report('2026-10-18T10:01:00+08:00')));
  await flush();
  await flush();
  assert.equal(fetchCalls, 2, 'latest changed filter is fetched once after in-flight request settles');
  assert.equal(node('accountingRefreshMessage').textContent.includes('10:01'), false, 'stale filter response does not replace current dashboard content');
  const latestReport = report('2026-10-18T10:02:00+08:00');
  latestReport.kpis = { ...latestReport.kpis, official_academic_collections: 40, term_to_date_collections: 50, net_assessed_amount: 100, outstanding_balance: 50 };
  latestReport.fee_categories = [{ label: 'Test category', total: 40, percentage_of_collections: 12.3 }];
  latestReport.payment_methods = [{ label: 'Cash', total: 40, percentage_of_collections: 12.3 }];
  latestReport.reconciliation = { category_total: 40, payment_method_total: 40, categories_match: true, payment_methods_match: true, status: 'matched' };
  latestReport.dashboard_metrics = { progress: { available: true, collected_percentage: 50, outstanding_percentage: 50 } };
  resolvers.shift().resolve(response(latestReport));
  await flush();
  assert.equal(node('accountingRefreshMessage').textContent.includes('10:02'), true, 'latest filter response renders');
  assert.match(node('accountingFeeCategories').innerHTML, /12\.3%/, 'category percentage is rendered from the server report');
  assert.match(node('accountingMethodsLegend').innerHTML, /Cash · 12\.3%/, 'method percentage is rendered from the server report');
  assert.match(node('accountingProgress').innerHTML, /width:50%/, 'collection progress uses server-computed percentages');

  buttons[0].listeners.click();
  assert.equal(fetchCalls, 3, 'new refresh starts after the previous request completes');
  resolvers.shift().resolve(response(null, 500));
  await flush();
  assert.equal(node('accountingRefreshStatus').classList.contains('is-stale'), true, 'failed refresh marks last successful data stale');
  assert.equal(node('accountingRefreshMessage').textContent.includes('10:02'), true, 'failed refresh preserves last successful timestamp');

  buttons[1].listeners.click();
  resolvers.shift().resolve(response({ error: 'denied' }, 403));
  await flush();
  assert.match(node('accountingRefreshMessage').textContent, /permission was denied/i, '403 permission denial is reported without discarding last successful data');

  buttons[0].listeners.click();
  resolvers.shift().resolve(response(null, 200, 'text/html'));
  await flush();
  assert.match(node('accountingRefreshMessage').textContent, /session expired or access was denied/i, 'HTML login redirect is detected as expired session/access');

  document.visibilityState = 'hidden';
  visibilityListener();
  assert.equal(intervalCallback, null, 'hidden tab stops its timer');
  process.stdout.write('PASS: Accounting Admin dashboard polling, no-overlap, stale-response and stale-data regression checks.\n');
})().catch((error) => { process.stderr.write(`${error.stack || error}\n`); process.exitCode = 1; });
