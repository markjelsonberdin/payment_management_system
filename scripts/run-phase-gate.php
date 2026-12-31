<?php
declare(strict_types=1);

/**
 * Phase 1 (P1-08): Unified Automated CI / Regression Gate Runner.
 *
 * Single reproducible CLI command executing:
 *  1. PHP syntax lint (`php -l`) across services, scripts, gateway APIs, and outbox modules
 *  2. Phase 1 foundation suites (P1-01/02 toolkit, P1-03/07 Compose & D-4 grants, P1-06 API client & zero-banner)
 *  3. Core architectural & security invariants (S0-7 identity, V-01, V-10, no-float, RBAC matrix, security hardening, UI/popup, MIS overview)
 *  4. Optional live MariaDB 11.8.8 suites (`--with-mariadb`) covering P1-05 sweeps, P1-07 live DB privileges, Phase 4A/4B/5
 *
 * Usage:
 *   php scripts/run-phase-gate.php
 *   php scripts/run-phase-gate.php --with-mariadb
 *
 * Never reports skipped tests as passed; exits non-zero on any failure (or MariaDB skip when --with-mariadb is set).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

$opts = getopt('', ['with-mariadb']);
$withMariaDb = isset($opts['with-mariadb']);
$root = dirname(__DIR__);
$phpBin = PHP_BINARY;

$passed = 0;
$skipped = 0;
$failed = 0;
$results = [];

// 1. PHP Lint Gate across Phase 1 & service directories
$lintRoots = [
    'services',
    'scripts',
    'database/migration-foundation',
    'api/v1',
    'internal/v1',
    'modules/payment/includes/gateway',
    'modules/payment/includes/outbox',
];

$lintFiles = [];
foreach ($lintRoots as $relDir) {
    $absDir = $root . '/' . $relDir;
    if (!is_dir($absDir)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && strtolower($file->getExtension()) === 'php') {
            $lintFiles[] = $file->getPathname();
        }
    }
}
sort($lintFiles);

$lintFailures = [];
foreach ($lintFiles as $phpFile) {
    $cmd = sprintf('"%s" -l %s 2>&1', $phpBin, escapeshellarg($phpFile));
    exec($cmd, $out, $code);
    if ($code !== 0) {
        $lintFailures[] = basename($phpFile) . ': ' . implode(' ', $out);
    }
}
if ($lintFailures === []) {
    $passed++;
    $results[] = ['suite' => 'php-lint (' . count($lintFiles) . ' files)', 'status' => 'PASS'];
} else {
    $failed++;
    $results[] = ['suite' => 'php-lint', 'status' => 'FAIL', 'detail' => implode(' | ', $lintFailures)];
}

// 2. Mandatory Fast Static / Security / Boundary / UI Gates
$staticSuites = [
    'tests/phase1-shared-service-toolkit-regression.php',
    'tests/phase1-frontend-api-client-and-no-banner-regression.php',
    'tests/phase1-d4-grants-and-compose-regression.php',
    'tests/payment-service-identity-regression.php',
    'tests/payment-s02e-v01-closed-regression.php',
    'tests/payment-s03-v10-billing-closed-regression.php',
    'tests/payment-cashier-ledger-no-float-regression.php',
    'tests/payment-accounting-role-matrix-regression.php',
    'tests/payment-rbac-enforcement-remediation-regression.php',
    'tests/payment-security-hardening-regression.php',
    'tests/payment-popup-regression.php',
    'tests/payment-shared-ui-port-regression.php',
    'tests/payment-mis-overview-regression.php',
    'tests/phase11a-accounting-manager-ui-regression.php',
    'tests/phase11b-accounting-admin-ui-regression.php',
    'tests/phase11c-accounting-officer-ui-regression.php',
    'tests/phase11d-cashier-ui-regression.php',
    'tests/phase11e-cross-portal-ui-regression.php',
    'tests/phase14d-accounting-admin-phase4-ui-regression.php',
    'tests/phase18d-cross-portal-ui-polish-regression.php',
    'tests/phase18f-per-portal-user-guide-regression.php',
];

// 3. MariaDB 11.8.8 Integration & Privilege Gates
$mariaSuites = [
    'tests/phase1-outbox-periodic-sweeps-mariadb-regression.php',
    'tests/phase1-d4-privileges-mariadb-regression.php',
    'tests/phase2-identity-service-mariadb-regression.php',
    'tests/phase3-database-migration-foundation-mariadb-regression.php',
    'tests/phase4-academic-finance-service-mariadb-regression.php',
    'tests/phase5-payment-ledger-service-mariadb-regression.php',
    'tests/phase6-integration-service-mariadb-regression.php',
    'tests/phase7-payment-concern-service-mariadb-regression.php',
    'tests/phase8-bank-reconciliation-service-mariadb-regression.php',
    'tests/phase9-school-sales-service-mariadb-regression.php',
    'tests/phase10-reporting-service-mariadb-regression.php',
    'tests/phase4a-s06-s05-decoupling-mariadb-regression.php',
    'tests/phase4b-strangler-gateway-mariadb-regression.php',
    'tests/phase5-microservices-security-mariadb-regression.php',
    'tests/phase12-e2e-and-backup-restore-mariadb-regression.php',
    'tests/phase13b-accounting-manager-workflow-mariadb-regression.php',
    'tests/phase13c-student-credit-workflow-mariadb-regression.php',
    'tests/phase14a-accounting-admin-phase1-mariadb-regression.php',
    'tests/phase14b-accounting-admin-phase2-mariadb-regression.php',
    'tests/phase14c-accounting-admin-phase3-mariadb-regression.php',
    'tests/phase15a-fee-setup-batch-a-mariadb-regression.php',
    'tests/phase15b-fee-setup-batch-b-mariadb-regression.php',
    'tests/phase15c-fee-setup-batch-c-mariadb-regression.php',
    'tests/phase16a-accounting-officer-batch1-mariadb-regression.php',
    'tests/phase16b-accounting-officer-batch2-mariadb-regression.php',
    'tests/phase16c-accounting-officer-batch3-mariadb-regression.php',
    'tests/phase16d-accounting-officer-batch4-mariadb-regression.php',
    'tests/phase16e-accounting-officer-batch5-mariadb-regression.php',
    'tests/phase17a-cashier-batch1-mariadb-regression.php',
    'tests/phase17b-cashier-batch2-mariadb-regression.php',
    'tests/phase17c-cashier-batch3-mariadb-regression.php',
    'tests/phase17d-cashier-batch4-mariadb-regression.php',
    'tests/phase17e-cross-portal-staff-hardening-mariadb-regression.php',
    'tests/phase18a-student-api-balance-history-mariadb-regression.php',
    'tests/phase18b-student-api-checkout-concerns-mariadb-regression.php',
    'tests/phase18c-student-portal-webhooks-e2e-mariadb-regression.php',
    'tests/phase18e-report-generation-excel-pdf-regression.php',
    'tests/phase18g-crad-rest-api-mariadb-regression.php',
    'tests/phase18h-billing-hardening-wave1-mariadb-regression.php',
];

$runSuite = static function (string $relPath, bool $failOnSkip) use ($root, $phpBin, &$passed, &$skipped, &$failed, &$results): void {
    $full = $root . '/' . $relPath;
    if (!is_file($full)) {
        $failed++;
        $results[] = ['suite' => $relPath, 'status' => 'FAIL', 'detail' => 'Test file not found'];
        return;
    }
    $out = [];
    $cmd = sprintf('"%s" %s 2>&1', $phpBin, escapeshellarg($full));
    exec($cmd, $out, $code);
    $lastLine = trim((string) end($out));
    if ($code === 0) {
        $passed++;
        $results[] = ['suite' => $relPath, 'status' => 'PASS', 'detail' => $lastLine];
    } elseif ($code === 77 && !$failOnSkip) {
        $skipped++;
        $results[] = ['suite' => $relPath, 'status' => 'SKIP', 'detail' => $lastLine];
    } else {
        $failed++;
        $results[] = ['suite' => $relPath, 'status' => 'FAIL', 'detail' => "exit={$code} | " . implode(' ; ', array_slice($out, -3))];
    }
};

foreach ($staticSuites as $suite) {
    $runSuite($suite, true);
}

if ($withMariaDb) {
    foreach ($mariaSuites as $suite) {
        $runSuite($suite, true);
    }
} else {
    foreach ($mariaSuites as $suite) {
        $skipped++;
        $results[] = ['suite' => $suite, 'status' => 'SKIP', 'detail' => 'Run with --with-mariadb to execute isolated MariaDB 11.8.8 checks'];
    }
}

echo "========================================================================\n";
echo " SMS2 Payment Management System — Unified CI / Regression Gate (P1-08)\n";
echo " Mode: " . ($withMariaDb ? 'FULL (Static + Live MariaDB 11.8.8)' : 'FAST (Static & Security Only)') . "\n";
echo "========================================================================\n";
foreach ($results as $row) {
    $tag = str_pad('[' . $row['status'] . ']', 7);
    echo "{$tag} {$row['suite']}" . (!empty($row['detail']) ? " — {$row['detail']}" : '') . "\n";
}
echo "------------------------------------------------------------------------\n";
echo "SUMMARY: {$passed} PASSED, {$skipped} SKIPPED, {$failed} FAILED\n";
echo "========================================================================\n";

exit($failed === 0 ? 0 : 1);
