<?php
declare(strict_types=1);

// The Collection Report uses real data and the shared kit, and the ledger table narrows only for its details panel.
$root = dirname(__DIR__);
$read = static fn (string $path): string => (string) file_get_contents($root . '/' . $path);
$page = $read('modules/payment/pages/accounting/collection-reporting-integrated.php');
$service = $read('modules/payment/includes/AccountingReportingService.php');
$kit = $read('assets/css/pms-ui.css');
$kitJs = $read('assets/js/pms-ui.js');
$helpers = $read('includes/ui-components.php');
$popup = $read('assets/js/sms-popup.js');
$ledger = $read('modules/payment/pages/accounting/payment-history-ledger-system.php');
$ledgerJs = $read('modules/payment/assets/js/payment-history-ledger.js');
$ledgerCss = $read('modules/payment/assets/css/accounting/payment-history.css');

$checks = [
    'The page keeps its server-side permission check' => str_contains($page, "requirePaymentPermission('report.view')"),
    'Excel export stays behind its own permission' => str_contains($page, 'if ($canExportReport)'),
    'Excel export ignores the on-screen status filter' => str_contains($page, "unset(\$exportQuery['page'], \$exportQuery['page_size'], \$exportQuery['payment_status'])"),
    'The page loads the report with every status' => str_contains($page, 'loadForCollectionReport($reportInput)'),
    'The page shows only the reference sections' => !str_contains($page, 'reportBreakdown') && !str_contains($page, 'Collection Trend') && !str_contains($page, 'pms-basis') && !str_contains($page, 'Quick period'),
    'Fee Category Statement opens real category totals' => str_contains($page, "\$report['fee_categories']") && str_contains($page, 'json_encode($feeStatement'),
    'Verifier names come from the core database with bound values' => str_contains($page, "db()->prepare('SELECT id, full_name FROM users WHERE id IN ("),
    'Each Accounting Admin page has the header card' => array_reduce(['modules/payment/index.php', 'modules/payment/pages/accounting_admin/dashboard.php', 'modules/payment/pages/accounting/payment-history-ledger-system.php', 'modules/payment/pages/accounting/collection-reporting-integrated.php', 'modules/payment/pages/accounting_admin/payment-fee-policy.php', 'modules/payment/pages/accounting/fee-setup-configuration.php', 'modules/payment/pages/accounting_admin/school-sales-catalog.php'], static fn (bool $all, string $file): bool => $all && str_contains($read($file), 'pms-ui') && str_contains($read($file), 'pms-head__badge'), true),
    'Fee items use bound values' => str_contains($service, "array_fill(0,count(\$params),'?')"),
    'Amounts use the peso symbol' => str_contains($page, '₱<?= number_format'),
    'The status filter is checked against a fixed list' => str_contains($service, 'isset(self::TRANSACTION_STATUSES[$status])'),
    'Verified rows follow the official rule' => str_contains($service, "' WHERE (('.PaymentReportingScope::officialCondition('p')"),
    'Test-mode online payments stay out' => str_contains($service, "COALESCE(p.gateway_environment,'')<>'test'"),
    'Report filters use bound values' => str_contains($service, "\$where.=' AND p.payment_status=?'") && !str_contains($service, "payment_status='.\$status"),
    'No certification claims the system cannot back' => !preg_match('/ISO 9001|COA Circular|CHED Guidelines|Certified Official/i', $page),
    'No fake version badge' => !str_contains($page, 'SMS2-PMS v'),
    'No Tailwind or Material Symbols from the reference' => !str_contains($page, 'tailwind') && !str_contains($page, 'material-symbols'),
    'No inline event handlers' => !preg_match('/\son(click|change|submit)=/i', $page),
    'The kit loads on every page' => str_contains($read('includes/header.php'), 'assets/css/pms-ui.css?v=') && str_contains($read('includes/scripts.php'), 'assets/js/pms-ui.js?v='),
    'The kit follows dark mode' => str_contains($kit, '[data-theme="dark"] .pms-ui'),
    'The kit prints without its controls' => str_contains($kit, '.pms-no-print { display: none !important; }'),
    'Tables scroll inside their own box' => str_contains($kit, '.pms-table-wrap { width: 100%; overflow-x: auto; }'),
    'Helpers escape what they print' => substr_count($helpers, 'pmsUiEscape(') >= 10,
    'Details open through the shared pop-up' => str_contains($kitJs, 'window.smsPopup.details(details)') && str_contains($popup, 'details: details'),
    'Details add text, not markup' => str_contains($popup, "list.appendChild(make('dd', null, row[1]))"),
    'The ledger table starts at full width' => str_contains($ledger, 'class="col-12 ph-history-main"') && !str_contains($ledger, 'col-12 col-xl-8'),
    'Opening details narrows the table' => str_contains($ledgerJs, "panel.parentElement.classList.add('is-detail-open')"),
    'Closing details restores it' => str_contains($ledgerJs, "panel.parentElement.classList.remove('is-detail-open')"),
    'Only desktop narrows, since smaller screens use an overlay' => (bool) preg_match('/@media \(min-width: 1200px\)\s*\{\s*\.ph-history-layout\.is-detail-open > \.ph-history-main/', $ledgerCss),
    'Ledger channel labels stay readable in dark mode' => str_contains($ledger, '<span class="pms-pill"><?= htmlspecialchars((string) ($pay[\'payment_channel\']'),
];

$failed = array_keys(array_filter($checks, static fn (bool $passed): bool => !$passed));
if ($failed !== []) {
    fwrite(STDERR, "FAIL payment-collection-report-regression:\n - " . implode("\n - ", $failed) . "\n");
    exit(1);
}
echo 'PASS payment-collection-report-regression (' . count($checks) . " checks)\n";
