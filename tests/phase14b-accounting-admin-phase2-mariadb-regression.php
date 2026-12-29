<?php
declare(strict_types=1);

/**
 * Phase 14B Live MariaDB 11.8.8 Regression Test — Accounting Admin Phase 2:
 * - Server-validated `?tab=` and `?term_id=` deep-linking for `fee-setup.php`
 * - Strict RBAC fallback when `?tab=terms` is requested without `academic_term.manage`
 * - Strict MariaDB `academic_terms` existence validation rejecting crafted/non-existent `term_id`
 * - Server-validated `?tab=` deep-linking for `school-sales-catalog.php` (`items|categories|inventory`)
 * - URL persistence (`history.replaceState`) on tab and term switches
 *
 * Runs strictly on disposable schema `p14b_pay_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_USER is not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/AccountingAdminNavigationValidator.php';

$pass = 0;
function p14bAssert(bool $cond, string $label): void
{
    global $pass;
    if (!$cond) {
        throw new RuntimeException('FAILED: ' . $label);
    }
    $pass++;
    echo "[PASS] {$label}\n";
}

$srv = academicTestServer();
$payDb = 'p14b_pay_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    academicTestPdoOptions()
);
academicTestApplySession($rootPdo);

$importSql = static function (string $dbName, string $sqlPath) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%s --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        escapeshellarg($srv['port']),
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($dbName),
        $sqlPath
    );
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('SQL import failed (' . basename($sqlPath) . '): ' . implode("\n", array_slice($out, 0, 10)));
    }
};

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $importSql($payDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($pdo);

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec('DELETE FROM academic_terms');
    $pdo->exec('DELETE FROM academic_years');
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $pdo->exec("INSERT INTO academic_years (academic_year_id, ay_code, start_date, end_date, created_by) VALUES (1, '2026-2027', '2026-08-01', '2027-06-30', 1)");
    $pdo->exec("INSERT INTO academic_terms (academic_term_id, academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by) VALUES (10, 1, '1st', '1st Sem', '2026-08-01', '2026-12-20', 'OPEN', NOW(), 1, 1)");
    $pdo->exec("INSERT INTO academic_terms (academic_term_id, academic_year_id, semester_type, term_name, start_date, end_date, status, created_by) VALUES (11, 1, '2nd', '2nd Sem', '2027-01-10', '2027-05-30', 'UPCOMING', 1)");

    // 1. Valid Fee Setup tabs & term_id
    $c1 = AccountingAdminNavigationValidator::resolveFeeSetupContext($pdo, ['tab' => 'schedule', 'term_id' => '11'], true);
    p14bAssert($c1['initial_tab'] === 'schedule' && $c1['initial_term_id'] === 11 && $c1['tab_fallback_reason'] === null, 'Valid schedule tab and existing term_id=11 resolved cleanly');

    $c2 = AccountingAdminNavigationValidator::resolveFeeSetupContext($pdo, ['tab' => 'catalogue'], true);
    p14bAssert($c2['initial_tab'] === 'catalogue' && $c2['initial_term_id'] === null, 'Valid catalogue tab resolved cleanly');

    $c3 = AccountingAdminNavigationValidator::resolveFeeSetupContext($pdo, ['tab' => 'terms'], true);
    p14bAssert($c3['initial_tab'] === 'terms' && $c3['tab_fallback_reason'] === null, 'Authorized admin resolves terms tab cleanly');

    // 2. Security: unauthorized terms tab MUST fall back server-side to schedule
    $c4 = AccountingAdminNavigationValidator::resolveFeeSetupContext($pdo, ['tab' => 'terms'], false);
    p14bAssert($c4['initial_tab'] === 'schedule' && $c4['tab_fallback_reason'] === 'UNAUTHORIZED_TAB', 'Unauthorized ?tab=terms falls back server-side to schedule');

    // 3. Security: unknown/XSS tab & crafted/non-existent term_id MUST be rejected safely (process-first default: terms when authorized, schedule when not)
    $c5 = AccountingAdminNavigationValidator::resolveFeeSetupContext($pdo, ['tab' => '<script>alert(1)</script>', 'term_id' => '10 OR 1=1'], true);
    p14bAssert($c5['initial_tab'] === 'terms' && $c5['initial_term_id'] === null && $c5['tab_fallback_reason'] === 'INVALID_TAB', 'Crafted XSS tab and SQL-injected term_id rejected safely (falls back to Step 1 terms for authorized admin)');

    $c5b = AccountingAdminNavigationValidator::resolveFeeSetupContext($pdo, [], true);
    p14bAssert($c5b['initial_tab'] === 'terms' && $c5b['tab_fallback_reason'] === null, 'Omitted Fee Setup tab defaults to Step 1 terms for authorized admin');

    $c5c = AccountingAdminNavigationValidator::resolveFeeSetupContext($pdo, [], false);
    p14bAssert($c5c['initial_tab'] === 'schedule' && $c5c['tab_fallback_reason'] === null, 'Omitted Fee Setup tab safely falls back to schedule when academic_term.manage is absent');

    $c6 = AccountingAdminNavigationValidator::resolveFeeSetupContext($pdo, ['tab' => 'schedule', 'term_id' => '999999'], true);
    p14bAssert($c6['initial_term_id'] === null, 'Non-existent term_id=999999 returns null instead of passing invalid term');

    $c7 = AccountingAdminNavigationValidator::resolveFeeSetupContext($pdo, ['tab' => 'schedule', 'term_id' => '-5'], true);
    p14bAssert($c7['initial_term_id'] === null, 'Negative term_id=-5 returns null');

    // 4. School Sales tab allowlist (process-first default: categories)
    p14bAssert(AccountingAdminNavigationValidator::resolveSchoolSalesTab(['tab' => 'inventory']) === 'inventory', 'School Sales ?tab=inventory allowed');
    p14bAssert(AccountingAdminNavigationValidator::resolveSchoolSalesTab(['tab' => 'categories']) === 'categories', 'School Sales ?tab=categories allowed');
    p14bAssert(AccountingAdminNavigationValidator::resolveSchoolSalesTab(['tab' => 'items']) === 'items', 'School Sales ?tab=items allowed');
    p14bAssert(AccountingAdminNavigationValidator::resolveSchoolSalesTab(['tab' => '../../etc/passwd']) === 'categories', 'School Sales crafted tab safely defaults to Step 1 categories');
    p14bAssert(AccountingAdminNavigationValidator::resolveSchoolSalesTab([]) === 'categories', 'School Sales omitted tab defaults to Step 1 categories');

    // 5. Integration contract across PHP & JS files
    $feePhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/fee-setup.php');
    $tabsJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/fee-setup-tabs.js');
    $catJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/fee-setup-catalogue.js');
    $schJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/fee-setup-schedule.js');
    $ssPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting_admin/school-sales-catalog.php');
    $ssInvJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/school-sales-inventory-admin.js');

    p14bAssert(
        str_contains($feePhp, 'AccountingAdminNavigationValidator::resolveFeeSetupContext(')
        && str_contains($feePhp, 'data-initial-tab=')
        && str_contains($feePhp, 'data-initial-term-id='),
        'fee-setup.php validates ?tab= and ?term_id= server-side and exposes data-initial-* attributes'
    );
    p14bAssert(
        str_contains($tabsJs, 'data-initial-tab')
        && str_contains($tabsJs, 'replaceState')
        && str_contains($catJs, "getAttribute('data-tab') === 'catalogue'")
        && str_contains($schJs, 'data-initial-term-id')
        && str_contains($schJs, 'replaceState'),
        'Fee Setup JS controllers honor server-validated initial tab/term and persist selection via history.replaceState'
    );
    p14bAssert(
        str_contains($ssPhp, 'AccountingAdminNavigationValidator::resolveSchoolSalesTab(')
        && str_contains($ssInvJs, 'replaceState'),
        'school-sales-catalog.php validates ?tab= server-side and persists tab selection via history.replaceState'
    );

    echo "\nPhase 14B Accounting Admin Phase 2 Summary: {$pass} passed.\n";
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
}
