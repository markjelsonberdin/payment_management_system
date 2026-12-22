<?php
declare(strict_types=1);

/**
 * Phase 10 (Reporting & Analytics Service) TDD MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. Standalone `services/reporting/` structure, Dockerfile, entrypoints, and Compose wiring
 *  2. Strictly READ-ONLY hygiene:
 *     - Zero PHP float casts in `ReportingServiceApp.php`
 *     - Zero `INSERT`, `UPDATE`, `DELETE`, `DROP`, `ALTER`, or `TRUNCATE` SQL statements in `services/reporting/`
 *     - Live MariaDB 11.8.8 execution under an engine-enforced `SELECT`-ONLY database user (`p10_svc_reporting`)
 *       that CANNOT write to `payments`, `billing`, or any other table!
 *  3. S0-7 HMAC & Role-Scoped Authorization:
 *     - Unsigned -> `401` + echoed `X-Correlation-Id`
 *     - Officer-only key blocked (`403`) on Manager financial oversight & collections report
 *     - Admin-only key blocked (`403`) on Manager financial oversight
 *     - Non-GET write verb (`POST /internal/v1/reporting/collections`) rejected (`405`/`404`)
 *  4. Accounting Manager Financial Oversight Dashboard (`GET /internal/v1/reporting/dashboards/manager`):
 *     - Exact centavo totals (`net_assessed_amount`, `outstanding_balance`, `official_academic_collections`),
 *       pending approval counts, bank reconciliation overview, open payment concerns
 *  5. Accounting Officer Operational Dashboard (`GET /internal/v1/reporting/dashboards/officer`):
 *     - Operational queue & KPIs with zero collection/receivables leakage
 *  6. Accounting Admin Dashboard (`GET /internal/v1/reporting/dashboards/admin`):
 *     - Term readiness & online gateway configuration
 *  7. Paginated Collections Report (`GET /internal/v1/reporting/collections`) in `Asia/Manila` + CSV export contract
 *     with formula-injection neutralization (`=`, `+`, `-`, `@` prefixed with `'`)
 *  8. Separated `SCHOOL_SALES_ONLY` Report (`GET /internal/v1/reporting/school-sales`, `excludes_academic_tuition_and_fees: true`)
 *  9. Bank Reconciliation Summary Report (`GET /internal/v1/reporting/bank-reconciliation`)
 *
 * Runs strictly on disposable MariaDB 11.8.8 database `p10_reporting_test` & disposable user `p10_svc_reporting` (cleaned up in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p10Assert(bool $cond, string $label): void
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

$requiredFiles = [
    'services/reporting/src/ReportingServiceApp.php',
    'services/reporting/public/index.php',
    'services/reporting/public/health.php',
    'services/reporting/public/.htaccess',
    'services/reporting/Dockerfile',
    'services/reporting/README.md',
];
$missing = [];
foreach ($requiredFiles as $rel) {
    $ok = is_file($root . '/' . $rel);
    p10Assert($ok, "File exists: {$rel}");
    if (!$ok) {
        $missing[] = $rel;
    }
}

$compose = is_file($root . '/docker-compose.yml') ? (string) file_get_contents($root . '/docker-compose.yml') : '';
p10Assert(str_contains($compose, 'svc-reporting:'), 'docker-compose.yml defines svc-reporting');
p10Assert(str_contains($compose, 'SVC_REPORTING_URL:'), 'web-gateway defines SVC_REPORTING_URL');

if ($missing !== []) {
    echo "\nPhase 10 Reporting RED Summary: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once $root . '/services/_shared/bootstrap.php';
require_once $root . '/services/reporting/src/ReportingServiceApp.php';

$appSrc = (string) file_get_contents($root . '/services/reporting/src/ReportingServiceApp.php');
p10Assert(!preg_match('/\b(floatval|\(float\)|\(double\))\b/i', $appSrc), 'Zero PHP float casts in ReportingServiceApp.php');
p10Assert(!preg_match('/\b(INSERT\s+INTO|UPDATE\s+`?[a-z_]|DELETE\s+FROM|DROP\s+TABLE|ALTER\s+TABLE|TRUNCATE\s+TABLE)\b/i', $appSrc), 'Strictly read-only SQL in ReportingServiceApp.php (zero DML/DDL mutations)');
foreach ([
    'reporting:manager:read',
    'reporting:officer:read',
    'reporting:admin:read',
    'reporting:school-sales:read',
    'reporting:reconciliation:read',
] as $scope) {
    p10Assert(in_array($scope, EnvServiceKeyStore::KNOWN_SCOPES, true), "EnvServiceKeyStore registers scope {$scope}");
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: Live MariaDB Phase 10 tests skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit($fail === 0 ? 77 : 1);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
$srv = academicTestServer();
$payDb = 'p10_reporting_test';
$roUser = 'p10_svc_reporting';
$roPass = 'P10ReadOnly!2026';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$p10RunSql = static function (string $db, string $sqlPath) use ($srv): void {
    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        $srv['port'],
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($db),
        $sqlPath
    );
    exec($cmd, $out, $code);
    if ($code !== 0) {
        throw new RuntimeException('SQL failed (' . basename($sqlPath) . '): ' . implode("\n", $out));
    }
};

$secret = str_repeat('p', 40);
$now = 1798001000;
$keyStore = new EnvServiceKeyStore(json_encode([
    'keys' => [
        [
            'key_id' => 'mgr-rep-2026a',
            'client' => 'manager-portal',
            'secret' => $secret,
            'scopes' => ['reporting:manager:read', 'reporting:school-sales:read', 'reporting:reconciliation:read'],
            'status' => 'active',
        ],
        [
            'key_id' => 'off-rep-2026a',
            'client' => 'officer-portal',
            'secret' => $secret,
            'scopes' => ['reporting:officer:read', 'reporting:reconciliation:read'],
            'status' => 'active',
        ],
        [
            'key_id' => 'adm-rep-2026a',
            'client' => 'admin-portal',
            'secret' => $secret,
            'scopes' => ['reporting:admin:read'],
            'status' => 'active',
        ],
    ],
], JSON_THROW_ON_ERROR));

$signReq = static function (
    string $method,
    string $path,
    string $keyId,
    string $cid
) use ($secret, $now): GatewayHttpRequest {
    $canon = ServiceRequestSigner::canonical($method, $path, (string) $now, '', '', '');
    $sig = 'v1=' . hash_hmac('sha256', $canon, $secret);
    $headers = [
        'X-Client-Id' => $keyId,
        'X-Timestamp' => (string) $now,
        'X-Correlation-Id' => $cid,
        'X-Signature' => $sig,
    ];
    $parts = explode('?', $path, 2);
    $query = [];
    if (isset($parts[1])) {
        parse_str($parts[1], $query);
    }
    return new GatewayHttpRequest($method, $path, $headers, '', $query);
};

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("DROP USER IF EXISTS '{$roUser}'@'127.0.0.1'");
    $rootPdo->exec("DROP USER IF EXISTS '{$roUser}'@'localhost'");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $p10RunSql($payDb, $root . '/modules/payment/database/staging_payment_schema.sql');

    // Seed realistic data as root, then switch to strictly SELECT-ONLY `p10_svc_reporting`!
    $seedPdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $seedPdo->exec("SET time_zone = '+08:00'");

    // Academic year/term + fee category + fee + student + billing + verified official payment + allocation
    $seedPdo->exec("INSERT INTO academic_years (ay_code, start_date, end_date, created_by) VALUES ('2026-2027', '2026-08-01', '2027-05-31', 1)");
    $ayId = (int) $seedPdo->lastInsertId();
    $seedPdo->exec("INSERT INTO academic_terms (academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by) VALUES ({$ayId}, '1st', '1st Semester AY 2026-2027', '2026-08-01', '2026-12-20', 'OPEN', '2026-08-01 08:00:00', 1, 1)");
    $seedPdo->exec("INSERT INTO fee_categories (category_name, status) VALUES ('Academic', 'Active')");
    $fcId = (int) $seedPdo->lastInsertId();
    $seedPdo->exec("INSERT INTO fees (category_id, fee_name, default_amount, is_required, status) VALUES ({$fcId}, 'Tuition Fee', 10000.00, 1, 'Active')");
    $feeId = (int) $seedPdo->lastInsertId();

    // Student with formula-injection attempt in name to test CSV neutralization!
    $seedPdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (1001, '2026-100001', '=CMD|calc!A0 Alice', 'BSIT', '2', 'Enrolled')");
    $sid = (int) $seedPdo->lastInsertId();
    $seedPdo->exec("INSERT INTO billing (student_id, academic_year, semester, billing_type, total_amount, discount_amount, remaining_balance, billing_status) VALUES ({$sid}, '2026-2027', '1st', 'Assessment', 10000.00, 0.00, 6000.00, 'Partial')");
    $bid = (int) $seedPdo->lastInsertId();
    $seedPdo->exec("INSERT INTO billing_items (billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount) VALUES ({$bid}, {$feeId}, 'Tuition Fee', 'TEST_SEED', 10000.00, 0.00, 10000.00)");
    $biId = (int) $seedPdo->lastInsertId();

    $todayManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
    $nowManila = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s');
    $seedPdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, gateway_environment, reference_number, receipt_number, payment_status, payment_date, verified_at, verified_by) VALUES ({$sid}, {$bid}, 'Walk-in', 'Walk-in', 4000.00, 'Cash', 'live', 'REF-P10-001', 'OR-P10-001', 'Verified', '{$todayManila}', '{$nowManila}', 10)");
    $payId = (int) $seedPdo->lastInsertId();
    $seedPdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES ({$payId}, {$biId}, 4000.00)");
    $seedPdo->exec("UPDATE billing SET remaining_balance = 6000.00, billing_status = 'Partial' WHERE billing_id = {$bid}");

    // Seed 1 bank statement + 2 rows (1 Matched, 1 Exception)
    $seedPdo->exec("INSERT INTO bank_statements (source_bank, filename, file_hash, uploaded_by, status, row_count) VALUES ('AUB', 'aub_p10.csv', '" . hash('sha256', 'p10-aub') . "', 10, 'In Progress', 2)");
    $stId = (int) $seedPdo->lastInsertId();
    $fp1 = hash('sha256', 'p10-row-1');
    $fp2 = hash('sha256', 'p10-row-2');
    $seedPdo->exec("INSERT INTO bank_statement_rows (statement_id, transaction_date, transaction_time, reference_number, description, amount, status, row_fingerprint) VALUES ({$stId}, '{$todayManila}', '09:00:00', 'AUB-P10-1', 'Match row', 4000.00, 'Matched', '{$fp1}')");
    $seedPdo->exec("INSERT INTO bank_statement_rows (statement_id, transaction_date, transaction_time, reference_number, description, amount, status, row_fingerprint) VALUES ({$stId}, '{$todayManila}', '09:05:00', 'AUB-P10-2', 'Exception row', 500.00, 'Exception', '{$fp2}')");

    // Create STRICTLY SELECT-ONLY MariaDB user mirroring `svc_reporting` in d4-ten-service-db-users.sql
    $rootPdo->exec("CREATE USER '{$roUser}'@'127.0.0.1' IDENTIFIED BY '{$roPass}'");
    $rootPdo->exec("GRANT SELECT ON `{$payDb}`.* TO '{$roUser}'@'127.0.0.1'");
    $rootPdo->exec('FLUSH PRIVILEGES');

    $roPdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $roUser,
        $roPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $roPdo->exec("SET time_zone = '+08:00'");

    // Proof that MariaDB engine itself blocks ANY write from `roPdo`
    $writeBlocked = false;
    try {
        $roPdo->exec("DELETE FROM payments WHERE payment_id = {$payId}");
    } catch (PDOException) {
        $writeBlocked = true;
    }
    p10Assert($writeBlocked, 'MariaDB engine enforces SELECT-ONLY privilege on svc_reporting connection (DELETE rejected)');

    $verifier = new ServiceRequestVerifier($keyStore, 300, static fn(): int => $now);
    $middleware = new ServiceGatewayMiddleware($verifier);
    $app = new ReportingServiceApp($roPdo, $middleware);

    // 1. S0-7 HMAC & Role Scope Isolation
    $cid1 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa01';
    $res401 = $app->handle(new GatewayHttpRequest('GET', '/internal/v1/reporting/dashboards/manager', ['X-Correlation-Id' => $cid1], '', []));
    p10Assert($res401->status === 401 && ($res401->headers['X-Correlation-Id'] ?? '') === $cid1, 'Unsigned GET /dashboards/manager rejected with 401 + echoed X-Correlation-Id');

    $resOffBlocked = $app->handle($signReq('GET', '/internal/v1/reporting/dashboards/manager', 'off-rep-2026a', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa02'));
    p10Assert($resOffBlocked->status === 403, 'Accounting Officer key blocked (403) from Accounting Manager financial oversight');

    $resAdmBlocked = $app->handle($signReq('GET', '/internal/v1/reporting/collections?academic_year=2026-2027&semester=1st', 'adm-rep-2026a', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa03'));
    p10Assert($resAdmBlocked->status === 403, 'Accounting Admin key blocked (403) from Manager financial collections report');

    $resPostBlocked = $app->handle(new GatewayHttpRequest('POST', '/internal/v1/reporting/collections', ['X-Correlation-Id' => $cid1], '{}', []));
    p10Assert(in_array($resPostBlocked->status, [404, 405], true), 'Reporting service exposes zero POST/write routes');

    // 2. Accounting Manager Financial Oversight Dashboard (exact centavos!)
    $resMgr = $app->handle($signReq('GET', '/internal/v1/reporting/dashboards/manager?academic_year=2026-2027&semester=1st', 'mgr-rep-2026a', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa04'));
    $mgrData = $resMgr->body['data'] ?? [];
    $mgrOk = $resMgr->status === 200
        && ($mgrData['financial_overview']['net_assessed_amount'] ?? '') === '10000.00'
        && ($mgrData['financial_overview']['outstanding_balance'] ?? '') === '6000.00'
        && ($mgrData['financial_overview']['official_academic_collections'] ?? '') === '4000.00'
        && (int) ($mgrData['reconciliation_summary']['statements_in_progress'] ?? -1) === 1;
    if (!$mgrOk) {
        echo 'DEBUG_MGR status=' . $resMgr->status . ' body=' . json_encode($resMgr->body) . "\n";
    }
    p10Assert($mgrOk, 'Accounting Manager dashboard returns exact centavo financial oversight under SELECT-only DB user');

    // 3. Accounting Officer Operational Dashboard (zero financial oversight analytics!)
    $resOff = $app->handle($signReq('GET', '/internal/v1/reporting/dashboards/officer?academic_year=2026-2027&semester=1st', 'off-rep-2026a', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa05'));
    $offData = $resOff->body['data'] ?? [];
    p10Assert(
        $resOff->status === 200
            && isset($offData['kpis'], $offData['work_queue'])
            && !isset($offData['financial_overview']),
        'Accounting Officer dashboard returns operational KPIs/queue with zero collection/receivables leakage'
    );

    // 4. Accounting Admin Dashboard (Term readiness + online gateway configuration)
    $resAdm = $app->handle($signReq('GET', '/internal/v1/reporting/dashboards/admin?period=today', 'adm-rep-2026a', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa06'));
    $admData = $resAdm->body['data'] ?? [];
    p10Assert(
        $resAdm->status === 200
            && (int) ($admData['term_readiness']['open_terms'] ?? -1) === 1
            && isset($admData['gateway_overview']['configuration']),
        'Accounting Admin dashboard returns term readiness & gateway configuration under SELECT-only DB user'
    );

    // 5. Paginated Collections Report (`Asia/Manila`)
    $resCol = $app->handle($signReq('GET', '/internal/v1/reporting/collections?academic_year=2026-2027&semester=1st&period=today&page=1&page_size=10', 'mgr-rep-2026a', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa07'));
    $colData = $resCol->body['data'] ?? [];
    p10Assert(
        $resCol->status === 200
            && ($colData['timezone'] ?? '') === 'Asia/Manila'
            && (int) ($colData['kpis']['verified_payment_count'] ?? 0) === 1
            && count($colData['recent_collections'] ?? []) === 1,
        'Collections report returns Asia/Manila scoped verified collections with pagination'
    );

    // 6. Collections CSV Export with spreadsheet formula-injection neutralization
    $resCsv = $app->handle($signReq('GET', '/internal/v1/reporting/export/collections?academic_year=2026-2027&semester=1st&period=today', 'mgr-rep-2026a', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa08'));
    $csvText = (string) ($resCsv->body['data']['csv'] ?? '');
    p10Assert(
        $resCsv->status === 200
            && str_contains($csvText, 'OR-P10-001')
            && str_contains($csvText, "'=CMD|calc!A0 Alice")
            && !str_contains($csvText, ',=CMD|calc'),
        'Collections CSV export neutralizes spreadsheet formula injection (=CMD -> \'=CMD)'
    );

    // 7. Separated School Sales Report
    $resSs = $app->handle($signReq('GET', "/internal/v1/reporting/school-sales?start_date={$todayManila}&end_date={$todayManila}", 'mgr-rep-2026a', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa09'));
    $ssData = $resSs->body['data'] ?? [];
    p10Assert(
        $resSs->status === 200
            && ($ssData['revenue_stream'] ?? '') === 'SCHOOL_SALES_ONLY'
            && ($ssData['excludes_academic_tuition_and_fees'] ?? false) === true,
        'School Sales report strictly separated (SCHOOL_SALES_ONLY) under SELECT-only DB user'
    );

    // 8. Bank Reconciliation Summary Report
    $resBr = $app->handle($signReq('GET', '/internal/v1/reporting/bank-reconciliation', 'off-rep-2026a', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaa10'));
    $brData = $resBr->body['data'] ?? [];
    p10Assert(
        $resBr->status === 200
            && (int) ($brData['statements']['total'] ?? 0) === 1
            && (int) ($brData['rows']['matched'] ?? 0) === 1
            && (int) ($brData['rows']['exception'] ?? 0) === 1,
        'Bank Reconciliation summary report returns exact statement & row status breakdown'
    );
} finally {
    $rootPdo->exec("DROP USER IF EXISTS '{$roUser}'@'127.0.0.1'");
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec('FLUSH PRIVILEGES');
}

echo "\nPhase 10 Reporting Service MariaDB 11.8.8 Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
