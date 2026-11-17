<?php

declare(strict_types=1);

/*
 * FS-T4 test run on the isolated test database (pms_payment_db_test), in order:
 *   1. AcademicTermService regression (single connection, rolled back, synthetic fixtures)
 *   2. Lock-order regression (every write path takes the calendar lock first)
 *   3. FS-T4b real concurrency races (two processes, default 30 iterations each)
 *   4. FS-T5b Academic Terms API (controller, CSRF, 403, idempotent writes; rolled back)
 *   5. FS-T7 Fee Catalogue (service + API; rolled back) and a two-process rename race
 *   6. FS-T8 Fee Schedule versions (service + API; rolled back) and a two-process activation race
 *   7. FS-T9 Copy Schedule (rolled back)
 *   8. FS-T11 published schedule reader; 9. D-1 snapshot-isolation conflicts; 10. D-1b cashier OR race
 *  11. FS-T12 migration C: two-process races (one assessment billing per student-term; one breakdown charge per
 *      student-term across billings) and two-session One-Time ledger checks
 * All use the production session sql_mode unless ACADEMIC_TERM_TEST_SQL_MODE=SERVER.
 *
 * Usage: ACADEMIC_TERM_TEST_PORT=... ACADEMIC_TERM_TEST_USER=... ACADEMIC_TERM_TEST_PASS=... \
 *        php tests/run-academic-term-tests.php [--iterations=30]
 */

require_once __DIR__ . '/helpers/academic-term-test-db.php';

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "NOT RUN: ACADEMIC_TERM_TEST_* settings are not set. No database access was attempted.\n";
    exit(0);
}
$iterations = max(1, (int) (getopt('', ['iterations:'])['iterations'] ?? 30));
$server = academicTestServer();
$env = getenv();
$env['ACADEMIC_TERM_DEV_DSN'] = "mysql:host={$server['host']};port={$server['port']};dbname=" . ACADEMIC_TERM_TEST_DB . ';charset=utf8mb4';
$env['ACADEMIC_TERM_DEV_USER'] = $server['user'];
$env['ACADEMIC_TERM_DEV_PASS'] = $server['pass'];

$suite = [
    'service regression' => [__DIR__ . '/payment-academic-term-service-mariadb-regression.php'],
    'lock order' => [__DIR__ . '/payment-academic-term-lock-order-mariadb-regression.php'],
    'concurrency' => [__DIR__ . '/payment-academic-term-concurrency-mariadb-regression.php', "--iterations=$iterations"],
    'api' => [__DIR__ . '/payment-academic-term-api-mariadb-regression.php'],
    'fee catalogue' => [__DIR__ . '/payment-fee-catalog-mariadb-regression.php'],
    'fee schedule' => [__DIR__ . '/payment-fee-schedule-mariadb-regression.php'],
    'copy schedule' => [__DIR__ . '/payment-fee-copy-schedule-mariadb-regression.php'],
    'published schedule (FS-T11)' => [__DIR__ . '/payment-published-fee-schedule-mariadb-regression.php'],
    'snapshot isolation conflicts (D-1)' => [__DIR__ . '/payment-snapshot-isolation-conflict-mariadb-regression.php'],
    'cashier OR race (D-1b)' => [__DIR__ . '/payment-cashier-or-race-mariadb-regression.php'],
    'billing schema C (FS-T12)' => [__DIR__ . '/payment-billing-schema-c-mariadb-regression.php', '--rounds=20'],
];
$failed = 0;
foreach ($suite as $label => $args) {
    echo "=== $label\n";
    // Capture and relay each child's output, so a redirected log keeps every line in order.
    $proc = proc_open(array_merge([PHP_BINARY], $args), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env, ['bypass_shell' => true]);
    echo (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($proc);
    if ($code !== 0) $failed++;
}
$total = count($suite);
echo $failed === 0 ? "SUITE PASS: $total/$total\n" : "SUITE FAIL: $failed of $total failed\n";
exit($failed === 0 ? 0 : 1);
