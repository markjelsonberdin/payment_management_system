// Synthetic browser security smoke test. No school credentials or real payment APIs.
// Requires the test-only PHP server and temporary runner secret from env.
const { chromium } = require('playwright');
(async () => {
  const base = process.env.PAYMENT_BROWSER_BASE_URL;
  const token = process.env.PAYMENT_HTTP_FIXTURE_TOKEN;
  if (!base?.startsWith('http://127.0.0.1:') || !token || token.length < 32) {
    throw new Error('Isolated browser test environment required.');
  }
  const browser = await chromium.launch({ headless: true });
  let checks = 0;
  const assert = (condition, label) => {
    if (!condition) throw new Error('FAIL: ' + label);
    checks++;
  };
  try {
    for (const role of ['mis_admin', 'accounting_admin', 'accounting_officer', 'cashier']) {
      for (const factor of ['totp', 'passkey']) {
        const context = await browser.newContext({ baseURL: base });
        await context.route('**/*', async route => {
          const url = new URL(route.request().url());
          if (url.origin === base) {
            return route.continue({ headers: {
              ...route.request().headers(), 'x-payment-fixture-token': token
            } });
          }
          return route.abort();
        });
        const page = await context.newPage();
        await page.goto('/browser');
        assert((await page.title()).includes('synthetic browser fixture'), 'Synthetic UI loaded');
        await page.selectOption('#role', role);
        await page.click('#password');
        await page.locator('#state[data-stage="pending"]').waitFor();
        const pre = await page.request.get('/portal', { headers: { 'x-payment-fixture-token': token } });
        assert(pre.status() === 403, role + ' password stage blocked');
        await page.selectOption('#factor', factor);
        await page.click('#verify');
        await page.locator('#state[data-stage="authorized"]').waitFor();
        const route = await page.locator('#state').getAttribute('data-portal');
        assert(route?.startsWith('/modules/payment/pages/'), role + ' verified route');
        await page.locator('#portal').click();
        await page.locator('main[data-authorized="true"]').waitFor();
        assert(await page.locator('main').getAttribute('data-portal') === route,
          role + ' authorized browser portal');
        await page.goto('/browser');
        await page.click('#logout');
        const blocked = await page.request.get('/browser/portal', { headers: { 'x-payment-fixture-token': token } });
        assert(blocked.status() === 403, role + ' logout denied');
        await context.close();
      }
    }
    console.log('Synthetic Playwright browser security: ' + checks + ' checks passed.');
  } finally {
    await browser.close();
  }
})().catch(err => { console.error(err.message); process.exit(1); });
