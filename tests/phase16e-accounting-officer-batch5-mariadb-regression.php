<?php
declare(strict_types=1);

/**
 * Phase 16E (Accounting Officer Portal Hardening — Batch 5) Live MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. Live MariaDB 11.8.8 Dashboard & Open-Term Accuracy:
 *     - `AccountingOfficerDashboardService` prioritizes the `OPEN` academic term (`2026-2027 2nd`)
 *       over older `CLOSED` terms (`2026-2027 1st`) when no explicit term filter is passed.
 *     - `assessmentTrend()` reads canonical `billing` rows (`billing_type IN ('Assessment','Enrollment')`
 *       excluding bulk-linked rows) for the Individual series instead of empty `managed_assessment_headers`.
 *     - `attention()['pending_concerns']` matches `kpis()['pending_concerns']` identically via unified
 *       Phase 3B workflow + legacy fallback counting.
 *     - `work_queue` and `attention` emit canonical OR-05 bulk status codes.
 *  2. Live PHP-CGI `search-student.php` Open-Term SOA Scoping:
 *     - Returns `existing_billing_id === null` for a student billed ONLY in a prior `CLOSED` term (`1st`).
 *     - Returns the exact `2nd`-term `billing_id` for a student billed in the `OPEN` term (`2nd`).
 *     - Returns `existing_billing_id === null` when no `OPEN` academic term exists.
 *  3. Live MariaDB `AccountingReportingPageService` Zero-Float Centavo Reconciliation:
 *     - Exact integer-centavo reconciliation (`reconciliation.status === 'matched'`) with zero `(float)` casts.
 *  4. Static Zero-Float, Deep-Link, Dark-Mode, Print & Icon Guardrails:
 *     - Zero `(float)` / `floatval()` in `export-history.php`, `AccountingReportingPageService.php`,
 *       `view-soa.php`, `payment-concern-portal.php`, `AccountingOfficerDashboardService.php`.
 *     - `billing-invoicing.js` reads `URLSearchParams` (`run_id`, `bulk_status`, `tab`) and formats
 *       `'Summer'` as `'Summer term'` (never `'2nd semester'`).
 *     - `accounting-officer-dashboard.js` uses OR-05 statuses (`APPROVED_PENDING_POSTING`, `POSTING_FAILED`,
 *       `RETURNED_FOR_CORRECTION`), `"Summer Term"`, and `getComputedStyle` for dark-mode Chart.js colors.
 *     - `dashboard-integrated.php` avoids forcing `semester=1st` on initial load (auto-resolves `OPEN` term).
 *     - `ready-to-bill.php` deep-links Officer notifications to `?tab=bulk&run_id=` and
 *       `billing-corrections.php` deep-links to `view-soa.php?id=`.
 *     - `view-soa.php` has fixed `BASE_URL . '/modules/payment/pages/accounting/student-billing-invoicing.php'`
 *       breadcrumb, `@media print` hiding `#or03CorrectionSection` & `.no-print`, zero stray comment
 *       `ETO YUNG NAWAWALA BRO!`, and zero `bg-white`/`bg-light`/`text-dark`/`btn-light`/`table-light`.
 *     - `payment-history-ledger-system.php` has zero `bg-white`/`bg-light`/`text-dark`/`btn-light`/`text-bg-light`
 *       and zero FontAwesome (`fas ` / `fa-`) icons (100% Tabler Icons).
 *
 * Runs strictly on disposable MariaDB 11.8.8 databases `p16e_core_test` and `p16e_pay_test` (dropped in `finally`).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/AccountingOfficerDashboardService.php';
require_once ROOT_PATH . '/modules/payment/includes/AccountingReportingPageService.php';

$pass = 0;
$fail = 0;
function p16eAssert(bool $cond, string $label): void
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

$cgiCandidates = array_filter([
    (string) (getenv('RBAC_EV_PHP_CGI') ?: ''),
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi.exe',
    dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'php-cgi',
    'C:/xampp/php/php-cgi.exe',
]);
$cgi = '';
foreach ($cgiCandidates as $candidate) {
    if ($candidate !== '' && is_file($candidate)) {
        $cgi = $candidate;
        break;
    }
}
if ($cgi === '') {
    throw new RuntimeException('BLOCKED: php-cgi executable is required for Phase 16E live endpoint tests.');
}

// ============================================================================
// PART 1: Static Zero-Float, Deep-Link, Dark-Mode, Print & Icon Guardrails
// ============================================================================
$stripComments = static function (string $source): string {
    $out = '';
    foreach (token_get_all($source) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
};

$zeroFloatTargets = [
    'modules/payment/api/export-history.php',
    'modules/payment/includes/AccountingReportingPageService.php',
    'modules/payment/pages/accounting/view-soa.php',
    'modules/payment/pages/accounting/payment-concern-portal.php',
    'modules/payment/includes/AccountingOfficerDashboardService.php',
];
foreach ($zeroFloatTargets as $rel) {
    $src = (string) file_get_contents(ROOT_PATH . '/' . $rel);
    $code = $stripComments($src);
    p16eAssert(
        !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $code),
        "Zero-Float Static: {$rel} contains zero (float) casts or floatval() calls"
    );
}

$exportHistSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/export-history.php');
p16eAssert(
    str_contains($exportHistSrc, 'PaymentMoney::') && !str_contains($exportHistSrc, 'number_format('),
    'Zero-Float Static: export-history.php formats money via PaymentMoney without number_format()'
);

$reportingPageSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/includes/AccountingReportingPageService.php');
p16eAssert(
    str_contains($reportingPageSrc, 'PaymentMoney::')
        && !str_contains($reportingPageSrc, '<0.01')
        && !str_contains($reportingPageSrc, '< 0.01'),
    'Zero-Float Static: AccountingReportingPageService.php uses PaymentMoney centavo arithmetic with exact === 0 reconciliation'
);

$offDashPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/dashboard-integrated.php');
$offDashJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/accounting-officer-dashboard.js');
p16eAssert(
    (bool) preg_match('/<select[^>]*id="officerSemester"[^>]*>.*?<option\s+value=""/s', $offDashPhp),
    'Open-Term Static: dashboard-integrated.php provides blank auto-term default option on #officerSemester'
);
p16eAssert(
    str_contains($offDashJs, 'APPROVED_PENDING_POSTING')
        && str_contains($offDashJs, 'POSTING_FAILED')
        && str_contains($offDashJs, 'RETURNED_FOR_CORRECTION')
        && !str_contains($offDashJs, "bulk_status: 'Approved'")
        && !str_contains($offDashJs, 'Running,CompletedWithExceptions')
        && str_contains($offDashJs, 'Summer Term')
        && !str_contains($offDashJs, '${data.scope.semester} Semester')
        && str_contains($offDashJs, 'getComputedStyle')
        && str_contains($offDashJs, '--ap-ink-muted')
        && str_contains($offDashJs, '--ap-border')
        && !str_contains($offDashJs, "'#444651'")
        && !str_contains($offDashJs, "'#757682'"),
    'Dashboard JS Static: accounting-officer-dashboard.js emits OR-05 deep-links, fixes Summer Term label, and reads CSS custom properties via getComputedStyle'
);

$billPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/student-billing-invoicing.php');
$billJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/billing-invoicing.js');
p16eAssert(
    str_contains($billJs, 'URLSearchParams')
        && str_contains($billJs, "'run_id'")
        && str_contains($billJs, "'bulk_status'")
        && str_contains($billJs, "'tab'")
        && str_contains($billJs, 'Summer term')
        && !str_contains($billJs, "semester_type === '1st' ? '1st semester' : '2nd semester'")
        && (bool) preg_match('/billing-invoicing\.js\?v=([5-9]|\d{2,})/', $billPhp),
    'Billing Workspace Static: billing-invoicing.js consumes URLSearchParams (tab/run_id/bulk_status), formats Summer term cleanly, and bumps (>=v5)'
);

$readyApi = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/ready-to-bill.php');
$corrApi = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/billing-corrections.php');
p16eAssert(
    str_contains($readyApi, '/modules/payment/pages/accounting/student-billing-invoicing.php?tab=bulk&run_id='),
    'Notification Deep-Link Static: ready-to-bill.php deep-links Officer decision notifications to ?tab=bulk&run_id='
);
p16eAssert(
    str_contains($corrApi, '/modules/payment/pages/accounting/view-soa.php?id='),
    'Notification Deep-Link Static: billing-corrections.php deep-links Officer decision notifications to view-soa.php?id='
);

$viewSoa = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/view-soa.php');
p16eAssert(
    str_contains($viewSoa, "BASE_URL . '/modules/payment/pages/accounting/student-billing-invoicing.php'")
        && !str_contains($viewSoa, "'url' => 'accounting/student-billing-invoicing.php'")
        && !str_contains($viewSoa, 'ETO YUNG NAWAWALA BRO!')
        && str_contains($viewSoa, '@media print')
        && str_contains($viewSoa, 'or03CorrectionSection')
        && !preg_match('/\b(?:bg-white|bg-light|text-dark|btn-light|table-light)\b/', $viewSoa),
    'View SOA Static: view-soa.php fixes breadcrumb URL, removes stray comment, adds @media print, and removes all light-only classes'
);

$histPhp = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/payment-history-ledger-system.php');
p16eAssert(
    !preg_match('/\b(?:bg-white|bg-light|text-dark|btn-light|text-bg-light)\b/', $histPhp)
        && !preg_match('/\b(?:fas|far)\s+fa-|\bfa-(?:sort|sort-up|sort-down|3x)\b/', $histPhp)
        && str_contains($histPhp, 'ti-arrows-sort')
        && str_contains($histPhp, 'ti-sort-ascending')
        && str_contains($histPhp, 'ti-sort-descending'),
    'Payment History Static: payment-history-ledger-system.php removes light-only classes and uses 100% Tabler sort icons (zero FontAwesome)'
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 Dashboard, Open-Term SOA Lookup & Reporting Tests
// ============================================================================
$srv = academicTestServer();
$coreDb = 'p16e_core_test';
$payDb = 'p16e_pay_test';
$sessDir = sys_get_temp_dir() . '/p16e-cgi-' . bin2hex(random_bytes(8));
$tempFiles = [];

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
    foreach ([$coreDb, $payDb] as $dbName) {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
        $rootPdo->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $importSql($coreDb, ROOT_PATH . '/database/pms_core_schema.sql');
    $importSql($payDb, ROOT_PATH . '/modules/payment/database/staging_payment_schema.sql');

    $corePdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $coreDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($corePdo);

    $payPdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        academicTestPdoOptions()
    );
    academicTestApplySession($payPdo);

    if (!mkdir($sessDir, 0700)) {
        throw new RuntimeException('Cannot create private PHP-CGI session directory.');
    }

    // Seed Officer user in core DB for PHP-CGI search-student.php calls
    $officerId = 9916501;
    $corePdo->prepare(
        "INSERT INTO users(id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at)
         VALUES(?, 'p16e-officer', 'p16e-officer@example.invalid', ?, 'P16E Synthetic Officer', 'accounting_officer', 'active', 0, NOW())"
    )->execute([$officerId, '$2y$10$' . str_repeat('x', 53)]);

    $cgiGet = static function (string $apiRelPath, string $queryString) use ($cgi, $sessDir, $officerId, $srv, $coreDb, $payDb, &$tempFiles): array {
        $sessionId = bin2hex(random_bytes(16));
        $csrfToken = bin2hex(random_bytes(32));
        $sessionFile = $sessDir . '/sess_' . $sessionId;
        $sessionData = [
            'user_id' => $officerId,
            'user_name' => 'P16E Synthetic Officer',
            'full_name' => 'P16E Synthetic Officer',
            'user_role' => 'accounting_officer',
            'user_role_key' => 'accounting_officer',
            'login_at' => time(),
            'last_activity' => time(),
            'csrf_token' => $csrfToken,
        ];
        $encoded = '';
        foreach ($sessionData as $k => $v) {
            $encoded .= $k . '|' . serialize($v);
        }
        file_put_contents($sessionFile, $encoded);
        $tempFiles[] = $sessionFile;

        $env = [];
        foreach (['SystemRoot', 'SYSTEMROOT', 'WINDIR', 'PATH', 'Path', 'TEMP', 'TMP', 'COMSPEC'] as $ek) {
            if (getenv($ek) !== false) {
                $env[$ek] = (string) getenv($ek);
            }
        }
        $env += [
            'GATEWAY_INTERFACE' => 'CGI/1.1',
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'SERVER_SOFTWARE' => 'p16e-cgi',
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => 'GET',
            'SCRIPT_FILENAME' => ROOT_PATH . $apiRelPath,
            'SCRIPT_NAME' => $apiRelPath,
            'PHP_SELF' => $apiRelPath,
            'REQUEST_URI' => $apiRelPath . ($queryString !== '' ? '?' . $queryString : ''),
            'QUERY_STRING' => $queryString,
            'DOCUMENT_ROOT' => ROOT_PATH,
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => '80',
            'HTTP_HOST' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1',
            'REMOTE_PORT' => '50165',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => 'P16E Regression Runner',
            'HTTP_COOKIE' => 'SMS2SESSID=' . $sessionId,
            'SMS2_DB_HOST' => $srv['host'],
            'SMS2_DB_PORT' => (string) $srv['port'],
            'SMS2_DB_DATABASE' => $coreDb,
            'SMS2_DB_USER' => $srv['user'],
            'SMS2_DB_PASS' => $srv['pass'],
            'PAYMENT_DB_HOST' => $srv['host'],
            'PAYMENT_DB_PORT' => (string) $srv['port'],
            'PAYMENT_DB_DATABASE' => $payDb,
            'PAYMENT_DB_USER' => $srv['user'],
            'PAYMENT_DB_PASS' => $srv['pass'],
            'APP_ENV' => 'test',
            'SMS2_APP_KEY' => '',
        ];

        $outFile = $sessDir . '/out-' . $sessionId;
        $errFile = $sessDir . '/err-' . $sessionId;
        array_push($tempFiles, $outFile, $errFile);
        $proc = proc_open(
            [$cgi, '-d', 'session.save_path=' . $sessDir, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $errFile],
            [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'a']],
            $pipes,
            ROOT_PATH,
            $env,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('Cannot start php-cgi process.');
        }
        fclose($pipes[0]);
        $exitCode = proc_close($proc);
        $rawOut = (string) file_get_contents($outFile);
        if ($exitCode !== 0) {
            throw new RuntimeException('php-cgi exited ' . $exitCode . ': ' . (string) file_get_contents($errFile));
        }
        $parts = preg_split('/\r?\n\r?\n/', $rawOut, 2);
        $headers = $parts[0] ?? '';
        $jsonRaw = $parts[1] ?? '';
        $status = preg_match('/^Status:\s*(\d+)/mi', $headers, $m) ? (int) $m[1] : 200;
        return ['status' => $status, 'body' => json_decode($jsonRaw, true), 'raw' => $jsonRaw];
    };

    // Seed AY 2026-2027 with 1st (CLOSED) and 2nd (OPEN)
    $payPdo->exec("INSERT INTO academic_years (ay_code, start_date, end_date, created_by) VALUES ('2026-2027', '2026-08-01', '2027-05-31', 1)");
    $ayId = (int) $payPdo->lastInsertId();
    $payPdo->exec("INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, closed_at, closed_by, close_reason, created_by) VALUES ({$ayId}, '1st', '1st Semester AY 2026-2027', '2026-08-01', '2026-12-20', 'CLOSED', '2026-08-01 08:00:00', 1, '2026-12-20 17:00:00', 1, 'End of 1st semester', 1)");
    $term1Id = (int) $payPdo->lastInsertId();
    $payPdo->exec("INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by) VALUES ({$ayId}, '2nd', '2nd Semester AY 2026-2027', '2027-01-10', '2027-05-31', 'OPEN', '2027-01-10 08:00:00', 1, 1)");
    $term2Id = (int) $payPdo->lastInsertId();

    // Seed students:
    //  - Student A (S202600165): billed ONLY in 1st (CLOSED)
    //  - Student B (S202600166): billed in 2nd (OPEN) via canonical billing row (individual, NOT bulk)
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (1651, 51651, 'S202600165', 'Reyes, Juan Carlos', 'BSIT', '2', 'Enrolled'), (1652, 51652, 'S202600166', 'Dela Cruz, Ana Maria', 'BSCS', '3', 'Enrolled')");

    $nowSql = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
    $payPdo->prepare("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, academic_term_id, total_amount, discount_amount, remaining_balance, billing_status, created_at) VALUES (16501, 1651, 'Assessment', '2026-2027', '1st', ?, '8000.00', '0.00', '8000.00', 'Unpaid', ?)")->execute([$term1Id, $nowSql]);
    $payPdo->prepare("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, academic_term_id, total_amount, discount_amount, remaining_balance, billing_status, created_at) VALUES (16502, 1652, 'Assessment', '2026-2027', '2nd', ?, '9500.00', '0.00', '9500.00', 'Unpaid', ?)")->execute([$term2Id, $nowSql]);

    // Seed Phase 3B concern workflow rows where legacy verification_status differs from workflow_status:
    //  - Concern #1651: legacy 'Verified', workflow 'Waiting for Bank Verification' (OPEN in Phase 3B!)
    //  - Concern #1652: legacy 'Pending', workflow 'Resolved' (CLOSED in Phase 3B!)
    //  - Concern #1653: legacy 'Verified', workflow 'Under Review' (OPEN in Phase 3B -> total open = 2, legacy Pending = 1)
    $payPdo->exec("INSERT INTO payment_concerns (concern_id, student_id, receipt_path, verification_status, ocr_status) VALUES (1651, 1651, 'uploads/receipts/p16e-1.jpg', 'Verified', 'Not Scanned'), (1652, 1652, 'uploads/receipts/p16e-2.jpg', 'Pending', 'Not Scanned'), (1653, 1652, 'uploads/receipts/p16e-3.jpg', 'Verified', 'Not Scanned')");
    $todayDate = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $payPdo->prepare("INSERT INTO payment_concern_workflows (concern_id, student_number_snapshot, concern_category, hellomoney_reference, claimed_payment_date, claimed_amount, concern_description, workflow_status) VALUES (1651, 'S202600165', 'Bank Transfer Verification', 'HM-P16E-001', ?, '4000.00', 'Awaiting AUB check', 'Waiting for Bank Verification'), (1652, 'S202600166', 'Payment Not Reflected', 'HM-P16E-002', ?, '3000.00', 'Already resolved', 'Resolved'), (1653, 'S202600166', 'Payment Not Reflected', 'HM-P16E-003', ?, '2500.00', 'Under officer review', 'Under Review')")->execute([$todayDate, $todayDate, $todayDate]);

    // Seed 1 ready_billing_run in OPEN term (POSTING_FAILED) to verify canonical OR-05 attention metadata
    $payPdo->prepare("INSERT INTO ready_billing_runs (run_id, academic_term_id, operation, status, actor_id, revision_no, request_key, session_hash, manifest_hash, confirmed_manifest) VALUES (1651, ?, 'Generate', 'POSTING_FAILED', ?, 1, ?, ?, ?, '{}')")->execute([$term2Id, $officerId, str_repeat('r', 64), str_repeat('s', 64), str_repeat('a', 64)]);

    // 1. Live Dashboard Service checks
    $dashSvc = new AccountingOfficerDashboardService($payPdo);
    $dash = $dashSvc->load([], $officerId);

    p16eAssert(
        ($dash['scope']['academic_year'] ?? '') === '2026-2027'
            && ($dash['scope']['semester'] ?? '') === '2nd'
            && (int) ($dash['scope']['academic_term_id'] ?? 0) === $term2Id
            && ($dash['filter_options']['terms'][0]['semester'] ?? '') === '2nd',
        'Live MariaDB Dashboard: defaults to OPEN term (2026-2027 2nd) over CLOSED term (2026-2027 1st)'
    );

    $indivSum = array_sum($dash['assessment_trend']['individual'] ?? []);
    p16eAssert(
        $indivSum >= 1,
        "Live MariaDB Dashboard: assessmentTrend() computes non-zero Individual series from canonical billing table (sum={$indivSum})"
    );

    $kpiConcerns = (int) ($dash['kpis']['pending_concerns'] ?? -1);
    $attnConcerns = (int) ($dash['attention']['pending_concerns'] ?? -2);
    p16eAssert(
        $kpiConcerns === 2 && $attnConcerns === $kpiConcerns,
        "Live MariaDB Dashboard: attention() pending_concerns ({$attnConcerns}) matches kpis() pending_concerns ({$kpiConcerns}) via unified Phase 3B logic"
    );

    $attnItems = $dash['attention']['items'] ?? [];
    $hasFailedRunAttn = false;
    foreach ($attnItems as $it) {
        if ((int) ($it['run_id'] ?? 0) === 1651 && ($it['bulk_status'] ?? '') === 'POSTING_FAILED') {
            $hasFailedRunAttn = true;
            break;
        }
    }
    p16eAssert($hasFailedRunAttn, 'Live MariaDB Dashboard: attention() emits canonical OR-05 bulk_status (POSTING_FAILED) for failed run');

    // 2. Live PHP-CGI search-student.php Open-Term SOA Lookup
    $rClosedStudent = $cgiGet('/modules/payment/api/search-student.php', 'student_number=S202600165');
    p16eAssert(
        $rClosedStudent['status'] === 200
            && ($rClosedStudent['body']['success'] ?? false) === true
            && array_key_exists('existing_billing_id', $rClosedStudent['body'] ?? [])
            && $rClosedStudent['body']['existing_billing_id'] === null,
        'Live HTTP search-student.php: returns existing_billing_id=null for student billed ONLY in CLOSED 1st term'
    );

    $rOpenStudent = $cgiGet('/modules/payment/api/search-student.php', 'student_number=S202600166');
    p16eAssert(
        $rOpenStudent['status'] === 200
            && ($rOpenStudent['body']['success'] ?? false) === true
            && (int) ($rOpenStudent['body']['existing_billing_id'] ?? 0) === 16502,
        'Live HTTP search-student.php: returns exact OPEN 2nd-term billing_id (16502) for student billed in OPEN term'
    );

    // Close the OPEN term -> verify search-student.php returns null instead of stale SOA
    $payPdo->exec("UPDATE academic_terms SET status = 'CLOSED', closed_at = NOW(), closed_by = 1, close_reason = 'End of 2nd semester' WHERE academic_term_id = {$term2Id}");
    $rNoOpenTerm = $cgiGet('/modules/payment/api/search-student.php', 'student_number=S202600166');
    p16eAssert(
        $rNoOpenTerm['status'] === 200
            && ($rNoOpenTerm['body']['success'] ?? false) === true
            && array_key_exists('existing_billing_id', $rNoOpenTerm['body'] ?? [])
            && $rNoOpenTerm['body']['existing_billing_id'] === null,
        'Live HTTP search-student.php: returns existing_billing_id=null when no OPEN term exists'
    );

    // 3. Live MariaDB Zero-Float AccountingReportingPageService check
    $payPdo->exec("INSERT INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1651, 'Tuition', 1, 'Active')");
    $payPdo->exec("INSERT INTO fees (fee_id, fee_name, category_id, default_amount, is_required, status) VALUES (1651, 'Tuition Fee', 1651, '9500.00', 1, 'Active')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (16502, 16502, 1651, 'Tuition Fee', 'Assessment', '9500.00', '0.00', '9500.00', 'Unpaid')");
    $payPdo->prepare("INSERT INTO payments (payment_id, student_id, billing_id, verified_by, transaction_type, payment_method, amount, payment_channel, reference_number, receipt_number, payment_status, payment_date, verified_at) VALUES (16501, 1652, 16502, ?, 'Walk-in', 'Walk-in', '3250.75', 'Cash', 'REF-P16E-1', 'OR-P16E-1', 'Verified', ?, ?)")->execute([$officerId, $todayDate, $nowSql]);
    $payPdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES (16501, 16502, '3250.75')");
    $payPdo->exec("UPDATE billing SET remaining_balance = '6249.25', billing_status = 'Partial' WHERE billing_id = 16502");

    $repSvc = new AccountingReportingPageService($payPdo);
    $rep = $repSvc->loadForDashboard([
        'academic_year' => '2026-2027',
        'semester' => '2nd',
        'period' => 'today',
    ]);
    p16eAssert(
        ($rep['reconciliation']['status'] ?? '') === 'matched'
            && ($rep['reconciliation']['collections_total'] ?? '') === '3250.75'
            && ($rep['reconciliation']['category_total'] ?? '') === '3250.75'
            && ($rep['reconciliation']['payment_method_total'] ?? '') === '3250.75'
            && ($rep['dashboard_metrics']['progress']['available'] ?? false) === true,
        'Live MariaDB Reporting: AccountingReportingPageService reconciles exact centavos (3250.75) with zero floats'
    );
} finally {
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
    } catch (Throwable) {
    }
    foreach ($tempFiles as $tf) {
        if (is_file($tf)) {
            @unlink($tf);
        }
    }
    if (is_dir($sessDir)) {
        foreach (glob($sessDir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($sessDir);
    }
}

echo "\nPhase 16E Accounting Officer Batch 5 MariaDB Regression Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
