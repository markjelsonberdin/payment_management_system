<?php
declare(strict_types=1);

/**
 * Phase 16D (Accounting Officer Portal Hardening — Batch 4) Live MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  - P1-2: `AccountingReportingPageService::dashboardBreakdowns()` recognizes Phase 3C AUB
 *          statement statuses (`Processed`, `In Progress`, `Completed`, `Reopened`) so matched
 *          Payment Concern payments classify as `'Bank Transfer'` (NOT `'Unclassified'`, zero
 *          false unclassified integrity warnings) — verified live on MariaDB 11.8.8.
 *  - P1-4: `database/migrations/d4-ten-service-db-users.sql` grants least-privilege
 *          `INSERT ON payment_db.payment_notifications` to `svc_financial_core` while preserving
 *          V-01 (`svc_evidence` gets zero writes on `payments`/`payment_allocations`/`payment_posting_keys`) —
 *          verified live on MariaDB 11.8.8 via disposable user `p16d_svc_financial_core`
 *          (INSERT into `payment_notifications` succeeds; UPDATE on `fees` fails with error 1142).
 *  - Stale Discount Seed & Batch 1 Carry-Over:
 *          * `payment_accounting_officer_grants.sql` has zero `'payment.discount'` and valid SQL syntax.
 *          * `collection-reporting-integrated.php` checks `'payment.reconciliation.process'` for
 *            `$ssCanVerifyClosing` (not `'payment.reconciliation.view'`).
 *  - P1-8 & Optional Feature #4 (Read-Only CSV Export):
 *          * `bank-reconciliation.php` & `bank-reconciliation-workspace.js` provide pagination
 *            controls (`#brPaginationBar`, `#brPagePrev`, `#brPageNext`, `#brPageInfo`), wire
 *            `evaluate_row` & `investigate_exception`, compute exact centavo discrepancy on manual
 *            payment search (zero hardcoded `false`), enforce granular capability flags
 *            (`canImport`, `canProcess`, `canUnlink`, `canMarkNotApplicable`, `canComplete`, `canReopen`),
 *            bump `bank-reconciliation-workspace.js?v=5`, and implement read-only `#brExportExceptionsBtn`
 *            with spreadsheet formula-injection neutralization (`^[=+\-@]`).
 *
 * Runs strictly on disposable MariaDB 11.8.8 database `p16d_pay_test` and user `p16d_svc_financial_core`
 * (always dropped in `finally`).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/AccountingReportingPageService.php';

$pass = 0;
$fail = 0;
function p16dAssert(bool $cond, string $label): void
{
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "[PASS] {$label}\n";
    } else {
        $fail++;
        echo "[FAIL] {$label}\n";
    }
}

// ============================================================================
// PART 1: Static & Security Guardrails (P1-4, Stale Seed, Carry-Over, P1-8, Feature #4)
// ============================================================================
$d4Path = ROOT_PATH . '/database/migrations/d4-ten-service-db-users.sql';
$officerGrantsPath = ROOT_PATH . '/modules/payment/database/migrations/payment_accounting_officer_grants.sql';
$closingPagePath = ROOT_PATH . '/modules/payment/pages/accounting/collection-reporting-integrated.php';
$reconPhpPath = ROOT_PATH . '/modules/payment/pages/accounting/bank-reconciliation.php';
$reconJsPath = ROOT_PATH . '/modules/payment/assets/js/bank-reconciliation-workspace.js';

$d4Src = (string) file_get_contents($d4Path);
$officerGrantsSrc = (string) file_get_contents($officerGrantsPath);
$closingPageSrc = (string) file_get_contents($closingPagePath);
$reconPhpSrc = (string) file_get_contents($reconPhpPath);
$reconJsSrc = (string) file_get_contents($reconJsPath);

// P1-4 D-4 Grants & V-01 preservation
p16dAssert(
    str_contains($d4Src, "GRANT INSERT ON `payment_db`.`payment_notifications` TO 'svc_financial_core'@'%';"),
    'P1-4 Static: d4-ten-service-db-users.sql grants INSERT on payment_notifications to svc_financial_core'
);

$evidenceWriteLeaks = [];
foreach (preg_split('/\R/', $d4Src) as $line) {
    if (preg_match('/^\s*GRANT\s+(.+?)\s+ON\s+`payment_db`\.`(payments|payment_allocations|payment_posting_keys)`\s+TO\s+\'svc_evidence\'@/i', $line, $m)) {
        if (preg_match('/\b(INSERT|UPDATE|DELETE)\b/i', $m[1])) {
            $evidenceWriteLeaks[] = trim($line);
        }
    }
}
p16dAssert(
    $evidenceWriteLeaks === [] && str_contains($d4Src, 'applyToBilling()'),
    'P1-4 Static: svc_evidence preserves V-01 (zero writes on payments/payment_allocations/payment_posting_keys) and documents Financial Core write boundary'
);

// Stale discount seed removal
p16dAssert(
    !str_contains($officerGrantsSrc, "'payment.discount'")
        && (bool) preg_match("/VALUES\s*\([^;]+\)\s*ON DUPLICATE KEY UPDATE/s", $officerGrantsSrc)
        && !str_contains($officerGrantsSrc, ",\nON DUPLICATE KEY"),
    'Stale Seed Static: payment_accounting_officer_grants.sql removes payment.discount cleanly with valid SQL syntax'
);

// Batch 1 Carry-Over: Closing verification UI gate
p16dAssert(
    str_contains($closingPageSrc, "\$ssCanVerifyClosing = paymentEffectivePermission(\$ssRole, 'payment.reconciliation.process');")
        && !str_contains($closingPageSrc, "\$ssCanVerifyClosing = paymentEffectivePermission(\$ssRole, 'payment.reconciliation.view');"),
    'Batch 1 Carry-Over Static: collection-reporting-integrated.php gates $ssCanVerifyClosing on payment.reconciliation.process'
);

// P1-8 & Optional Feature #4: bank-reconciliation.php
p16dAssert(
    str_contains($reconPhpSrc, "'payment.reconciliation.import'")
        && str_contains($reconPhpSrc, "'payment.reconciliation.process'")
        && str_contains($reconPhpSrc, "'payment.reconciliation.unlink'")
        && str_contains($reconPhpSrc, "'payment.reconciliation.not_applicable'")
        && str_contains($reconPhpSrc, "'payment.reconciliation.complete'")
        && str_contains($reconPhpSrc, "'payment.reconciliation.reopen'")
        && str_contains($reconPhpSrc, 'canImport')
        && str_contains($reconPhpSrc, 'canProcess')
        && str_contains($reconPhpSrc, 'canUnlink')
        && str_contains($reconPhpSrc, 'canMarkNotApplicable')
        && str_contains($reconPhpSrc, 'canComplete')
        && str_contains($reconPhpSrc, 'canReopen'),
    'P1-8 Static: bank-reconciliation.php exports all 6 granular server-verified capability flags in window.SMS2_BANK_RECON'
);

p16dAssert(
    str_contains($reconPhpSrc, 'id="brPaginationBar"')
        && str_contains($reconPhpSrc, 'id="brPagePrev"')
        && str_contains($reconPhpSrc, 'id="brPageNext"')
        && str_contains($reconPhpSrc, 'id="brPageInfo"'),
    'P1-8 Static: bank-reconciliation.php renders pagination controls (#brPaginationBar, #brPagePrev, #brPageNext, #brPageInfo)'
);

p16dAssert(
    str_contains($reconPhpSrc, 'id="brExportExceptionsBtn"')
        && (bool) preg_match('/bank-reconciliation-workspace\.js\?v=([5-9]|\d{2,})/', $reconPhpSrc),
    'Feature #4 Static: bank-reconciliation.php renders #brExportExceptionsBtn and bumps bank-reconciliation-workspace.js (>=v5)'
);

// P1-8 & Optional Feature #4: bank-reconciliation-workspace.js
p16dAssert(
    str_contains($reconJsSrc, 'brPagePrev')
        && str_contains($reconJsSrc, 'brPageNext')
        && str_contains($reconJsSrc, 'brPageInfo')
        && str_contains($reconJsSrc, 'totalPages')
        && str_contains($reconJsSrc, 'Showing '),
    'P1-8 JS Static: bank-reconciliation-workspace.js tracks pagination state and updates #brPageInfo / #brPagePrev / #brPageNext'
);

p16dAssert(
    str_contains($reconJsSrc, "'evaluate_row'")
        && str_contains($reconJsSrc, "'investigate_exception'"),
    'P1-8 JS Static: bank-reconciliation-workspace.js wires evaluate_row and investigate_exception actions'
);

p16dAssert(
    str_contains($reconJsSrc, 'toCentavos')
        && !str_contains($reconJsSrc, ",false)'>Confirm Match")
        && !str_contains($reconJsSrc, ',false)">Confirm Match'),
    'P1-8 JS Static: bank-reconciliation-workspace.js computes exact centavo discrepancy on manual payment search (zero hardcoded false)'
);

p16dAssert(
    str_contains($reconJsSrc, 'canProcess')
        && str_contains($reconJsSrc, 'canUnlink')
        && str_contains($reconJsSrc, 'canMarkNotApplicable')
        && str_contains($reconJsSrc, 'canComplete')
        && str_contains($reconJsSrc, 'canReopen'),
    'P1-8 JS Static: bank-reconciliation-workspace.js enforces granular capability flags for view-only safety'
);

p16dAssert(
    str_contains($reconJsSrc, 'brExportExceptionsBtn')
        && str_contains($reconJsSrc, 'aub-recon-exceptions-')
        && (bool) preg_match('/\^\[=\+\\\\-@/', $reconJsSrc),
    'Feature #4 JS Static: bank-reconciliation-workspace.js implements read-only CSV export with formula-injection neutralization'
);

p16dAssert(
    !str_contains($reconJsSrc, 'bg-white')
        && !preg_match('/(?<![.\w])(alert|confirm|prompt)\s*\(/', $reconJsSrc)
        && !preg_match('/innerHTML\s*=[^;]*message/', $reconJsSrc)
        && !preg_match('/smsPopup\.notify\s*\(\s*[\'"]/', $reconJsSrc)
        && !preg_match('/\btone\s*:/', $reconJsSrc),
    'UI Hygiene Static: bank-reconciliation-workspace.js preserves all phase11c/phase11e/safe-error invariants'
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 Verification (P1-2 & P1-4)
// ============================================================================
$srv = academicTestServer();
$payDb = 'p16d_pay_test';
$tmpFinUser = 'p16d_svc_financial_core';
$tmpSecret = 'P16D_FinCore_Secret_98765!';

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
        escapeshellarg((string) $srv['port']),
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

    $payPdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($payPdo);

    // --- P1-2 Live MariaDB Test: Phase 3C AUB Statement Status Classification ---
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (1641, 51641, 'S202600164', 'Santos, Maria Clara', 'BSIT', '2', 'Enrolled')");
    $payPdo->exec("INSERT INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1641, 'Tuition', 1, 'Active')");
    $payPdo->exec("INSERT INTO fees (fee_id, fee_name, category_id, default_amount, is_required, status) VALUES (1641, 'Tuition Fee', 1641, '6000.00', 1, 'Active')");
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (1641, 1641, 'Assessment', '2026-2027', '1st', '6000.00', '0.00', '6000.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (1641, 1641, 1641, 'Tuition Fee', 'Assessment', '6000.00', '0.00', '6000.00', 'Unpaid')");

    $paymentsToSeed = [
        [164101, '3000.00', 'AUB-P16D-COMPLETED', 'OR-P16D-01', '2026-12-15 10:00:00', 16401, 'Completed', 'aub-completed.csv'],
        [164102, '2000.00', 'AUB-P16D-INPROG', 'OR-P16D-02', '2026-12-15 11:00:00', 16402, 'In Progress', 'aub-in-progress.csv'],
        [164103, '1000.00', 'AUB-P16D-REOPENED', 'OR-P16D-03', '2026-12-15 12:00:00', 16403, 'Reopened', 'aub-reopened.csv'],
    ];

    foreach ($paymentsToSeed as [$pid, $amt, $ref, $orNum, $verifiedAt, $stmtId, $stmtStatus, $fname]) {
        $payPdo->prepare(
            "INSERT INTO payments (
                payment_id, student_id, billing_id, verified_by,
                transaction_type, payment_method, amount, payment_channel,
                reference_number, payment_status, payment_date, receipt_number, verified_at
             ) VALUES (?, 1641, 1641, 901, 'Payment Concern', 'Bank Transfer', ?, 'Bank', ?, 'Verified', '2026-12-15', ?, ?)"
        )->execute([$pid, $amt, $ref, $orNum, $verifiedAt]);

        $payPdo->prepare(
            "INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES (?, 1641, ?)"
        )->execute([$pid, $amt]);

        $payPdo->prepare(
            "INSERT INTO bank_statements (id, source_bank, filename, file_hash, uploaded_by, status, row_count)
             VALUES (?, 'AUB', ?, ?, 901, ?, 1)"
        )->execute([$stmtId, $fname, hash('sha256', $fname), $stmtStatus]);

        $payPdo->prepare(
            "INSERT INTO bank_statement_rows (
                statement_id, transaction_date, reference_number, description, amount,
                status, matched_payment_id, match_target_type, matched_by, matched_at, row_fingerprint
             ) VALUES (?, '2026-12-15', ?, 'Tuition bank transfer', ?, 'Matched', ?, 'OFFICIAL_PAYMENT', 901, ?, ?)"
        )->execute([$stmtId, $ref, $amt, $pid, $verifiedAt, hash('sha256', 'row:' . $ref)]);
    }

    $reportSvc = new AccountingReportingPageService($payPdo);
    $report = $reportSvc->loadForDashboard([
        'academic_year' => '2026-2027',
        'semester' => '1st',
        'period' => 'custom',
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-31',
    ]);

    $methodTotals = [];
    foreach ($report['payment_methods'] ?? [] as $row) {
        $methodTotals[(string) $row['label']] = (float) $row['total'];
    }
    $warnings = $report['integrity_warnings'] ?? [];
    $hasUnclassifiedWarning = false;
    foreach ($warnings as $w) {
        if (str_contains((string) $w, 'Unclassified')) {
            $hasUnclassifiedWarning = true;
            break;
        }
    }

    p16dAssert(
        abs(($methodTotals['Bank Transfer'] ?? 0.0) - 6000.0) < 0.001,
        'P1-2 Live MariaDB: Phase 3C Completed + In Progress + Reopened AUB statements classify matched concerns under Bank Transfer (got ' . ($methodTotals['Bank Transfer'] ?? 'null') . ')'
    );
    p16dAssert(
        abs(($methodTotals['Unclassified'] ?? -1.0) - 0.0) < 0.001 && !$hasUnclassifiedWarning,
        'P1-2 Live MariaDB: Zero Unclassified total and zero false unclassified integrity warning (got Unclassified=' . ($methodTotals['Unclassified'] ?? 'null') . ')'
    );

    // --- P1-4 Live MariaDB Real svc_financial_core Least-Privilege Test ---
    $rootPdo->exec("DROP USER IF EXISTS '{$tmpFinUser}'@'127.0.0.1'");
    $rootPdo->exec("CREATE USER '{$tmpFinUser}'@'127.0.0.1' IDENTIFIED BY '{$tmpSecret}'");

    $finGrantCount = 0;
    foreach (preg_split('/\R/', $d4Src) as $line) {
        $trimmed = trim($line);
        if (preg_match('/^GRANT\s+.+\s+TO\s+\'svc_financial_core\'@\'%\';$/i', $trimmed)) {
            $rewritten = str_replace(
                ['`payment_db`', "'svc_financial_core'@'%'"],
                ["`{$payDb}`", "'{$tmpFinUser}'@'127.0.0.1'"],
                rtrim($trimmed, ';')
            );
            $rootPdo->exec($rewritten);
            $finGrantCount++;
        }
    }
    $rootPdo->exec('FLUSH PRIVILEGES');
    p16dAssert($finGrantCount >= 35, "P1-4 Live MariaDB: Applied {$finGrantCount} exact svc_financial_core grants to disposable user {$tmpFinUser}");

    $finPdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $tmpFinUser,
        $tmpSecret,
        academicTestPdoOptions()
    );

    $insertOk = false;
    try {
        $finPdo->prepare(
            "INSERT INTO payment_notifications (recipient_user_id, event_key, title, body, target_url)
             VALUES (901, 'p16d-fin-core-notif-1', 'OR-03 Test', 'Least-privilege insert verified', '/modules/payment/pages/accounting_manager/dashboard.php#modalBillingCorrections')"
        )->execute();
        $insertOk = true;
    } catch (PDOException $e) {
        $insertOk = false;
    }
    p16dAssert($insertOk, 'P1-4 Live MariaDB: svc_financial_core CAN INSERT into payment_notifications');

    $feesUpdateDenied1142 = false;
    try {
        $finPdo->exec("UPDATE fees SET default_amount = '1.00' WHERE fee_id = 1641");
    } catch (PDOException $e) {
        $code = (int) ($e->errorInfo[1] ?? 0);
        $feesUpdateDenied1142 = ($code === 1142 || str_contains($e->getMessage(), '1142') || str_contains($e->getMessage(), 'command denied'));
    }
    p16dAssert($feesUpdateDenied1142, 'P1-4 Live MariaDB: svc_financial_core is DENIED UPDATE on fees with MariaDB error 1142');
} finally {
    try {
        $rootPdo->exec("DROP USER IF EXISTS '{$tmpFinUser}'@'127.0.0.1'");
    } catch (Throwable) {
    }
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
        $rootPdo->exec('FLUSH PRIVILEGES');
    } catch (Throwable) {
    }
}

echo "\nPhase 16D Accounting Officer Batch 4 MariaDB Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
