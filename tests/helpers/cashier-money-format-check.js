'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const root = process.argv[2];
const money = require(path.join(root, 'modules/payment/assets/js/money-format.js'));
let checks = 0;
function check(ok, label) { checks++; console.log((ok ? 'PASS: ' : 'FAIL: ') + label); if (!ok) throw new Error(label); }
for (const [input, output] of [['12345.60','12,345.60'],['1234.50','1,234.50'],['0.00','0.00'],['999.99','999.99'],['1000','1,000.00'],['1000000.05','1,000,000.05'],['-1234.5','-1,234.50'],['abc','abc'],['','']]) {
    check(money.formatDecimal(input) === output, 'exact formatter ' + JSON.stringify(input));
}
check(money.formatCentavos(money.toCentavos('1.10') - money.toCentavos('0.90')) === '0.20', 'Cashier change preview is exact in centavos');
check(money.formatCentavos(money.toCentavos('400.11') + money.toCentavos('600.22')) === '1,000.33', 'Cashier breakdown sum is exact in centavos');
check(money.toCentavos('1.005') === null && money.toCentavos('abc') === null, 'non-centavo input is not rounded');
const client = fs.readFileSync(path.join(root, 'modules/payment/assets/js/payment-collection.js'), 'utf8');
for (const [id, expected] of [['lblTotalAmount','₱ 12,345.60'],['lblRemainingBalance','₱ 1,234.50'],['reviewBalance','₱ 1,234.50']]) {
    const match = client.match(new RegExp("getElementById\\('" + id + "'\\)\\.textContent = ([^;]+);"));
    check(Boolean(match) && vm.runInNewContext(match[1], { moneyFormat: money, data: { total_amount:'12345.60', balance:'1234.50' }, activeBalance:'1234.50' }) === expected, 'actual Cashier label ' + id);
}
const page = fs.readFileSync(path.join(root, 'modules/payment/pages/cashier/payment-collection-portal.php'), 'utf8');
check(page.indexOf('assets/js/money-format.js') >= 0 && page.indexOf('assets/js/money-format.js') < page.indexOf('assets/js/payment-collection.js'), 'page loads the shared formatter before its consumer');
const formatter = fs.readFileSync(path.join(root, 'modules/payment/assets/js/money-format.js'), 'utf8');
check(!/\b(?:parseFloat|Number)\s*\(|\.toFixed\s*\(/.test(formatter + client), 'formatter and Cashier money paths contain no float conversion or rounding');
const dashboard = fs.readFileSync(path.join(root, 'modules/payment/pages/cashier/dashboard.php'), 'utf8');
const billingFormatter = dashboard.match(/const billingMoney=([^;]+);/);
check(Boolean(billingFormatter) && vm.runInNewContext('(' + billingFormatter[1] + ')', {window:{SMS2MoneyFormat:money}})('1234.50') === '₱1,234.50' && dashboard.indexOf('assets/js/money-format.js') < dashboard.indexOf('const billingMoney='), 'Cashier dashboard lookup loads and uses the same exact formatter');
check(dashboard.includes("getElementById('lookupBalance').textContent=billingMoney(data.balance)") && dashboard.includes('billingMoney(c.category_total)'), 'other Cashier lookup balance and category DECIMAL fields share the formatter');
console.log('PASS: ' + checks + ' Cashier DECIMAL display checks.');
