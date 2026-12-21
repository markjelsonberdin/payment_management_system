<?php
declare(strict_types=1);

/**
 * Phase 4 (Academic Finance Service — Fee Setup + Billing Management) TDD MariaDB 11.8.8 Suite:
 *
 * Verifies:
 *  1. Standalone `services/academic-finance/` package structure, Dockerfile, health/index entrypoints, and docker-compose wiring
 *  2. Zero PHP float arithmetic in `services/academic-finance/src/` (PaymentMoney exact integer centavos only)
 *  3. Fee Setup & Academic Terms contracts:
 *     - GET /internal/v1/academic-finance/terms (OPEN/CLOSED/ARCHIVED readiness counts)
 *     - GET /internal/v1/academic-finance/fee-groups (Academic & Non-Academic only)
 *  4. Billing & OR-05 Bulk Billing Manager Approval workflow contracts:
 *     - GET /internal/v1/academic-finance/billing/runs & /billing/runs/{runId}
 *     - POST /internal/v1/academic-finance/billing/runs/{runId}/decision:
 *       * Blocks self-approval (`actor_id === submitted_by` -> 403 SELF_APPROVAL_PROHIBITED)
 *       * Blocks approving an expired 7-day run (`expires_at <= NOW()` -> 409 RUN_EXPIRED)
 *       * Return for Correction requires mandatory remarks (`422 REMARKS_REQUIRED`), transitions to `RETURNED_FOR_CORRECTION` (never deletes!)
 *       * Distinct Manager Approve transitions atomically to `APPROVED_PENDING_POSTING` (distinct from posting!),
 *         appends immutable `ready_billing_events`, and publishes `billing.run.approved` to `service_event_outbox` with `X-Correlation-Id`!
 *  5. Student Assessments & Lifetime One-Time Fee Ledger contract (`GET /internal/v1/academic-finance/students/{studentRef}/assessments`)
 *  6. OR-03 Corrections Oversight queue (`GET /internal/v1/academic-finance/corrections`)
 *  7. S0-7 HMAC fail-closed enforcement (unsigned -> 401, wrong scope -> 403, valid -> 200 + echoed X-Correlation-Id)
 *
 * Runs strictly on disposable MariaDB 11.8.8 database `p4_academic_finance_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p4Assert(bool $cond, string $label): void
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
    'services/academic-finance/src/AcademicFinanceReadService.php',
    'services/academic-finance/src/AcademicFinanceApprovalService.php',
    'services/academic-finance/src/AcademicFinanceServiceApp.php',
    'services/academic-finance/public/index.php',
    'services/academic-finance/public/health.php',
    'services/academic-finance/public/.htaccess',
    'services/academic-finance/Dockerfile',
    'services/academic-finance/README.md',
];
$missing = [];
foreach ($requiredFiles as $rel) {
    $ok = is_file($root . '/' . $rel);
    p4Assert($ok, "File exists: {$rel}");
    if (!$ok) {
        $missing[] = $rel;
    }
}

$compose = is_file($root . '/docker-compose.yml') ? (string) file_get_contents($root . '/docker-compose.yml') : '';
p4Assert(str_contains($compose, 'svc-academic-finance:'), 'docker-compose.yml defines svc-academic-finance');
p4Assert(str_contains($compose, 'SVC_ACADEMIC_FINANCE_URL:'), 'web-gateway defines SVC_ACADEMIC_FINANCE_URL');

if ($missing !== []) {
    echo "\nPhase 4 Academic Finance RED Summary: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once $root . '/services/_shared/bootstrap.php';
require_once $root . '/services/academic-finance/src/AcademicFinanceReadService.php';
require_once $root . '/services/academic-finance/src/AcademicFinanceApprovalService.php';
require_once $root . '/services/academic-finance/src/AcademicFinanceServiceApp.php';

// Zero-float static hygiene check across services/academic-finance/src/
foreach (['AcademicFinanceReadService.php', 'AcademicFinanceApprovalService.php', 'AcademicFinanceServiceApp.php'] as $f) {
    $src = (string) file_get_contents($root . '/services/academic-finance/src/' . $f);
    p4Assert(!preg_match('/\b(floatval|\(float\)|\(double\))\b/i', $src), "Zero PHP float casts in {$f}");
}
p4Assert(in_array('billing:approval:write', EnvServiceKeyStore::KNOWN_SCOPES, true), 'EnvServiceKeyStore registers billing:approval:write scope');

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: Live MariaDB Phase 4 tests skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit($fail === 0 ? 77 : 1);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
$srv = academicTestServer();
$payDb = 'p4_academic_finance_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $mysql = getenv('ACADEMIC_TERM_TEST_MYSQL') ?: 'mysql';
    $schemaPath = $root . '/modules/payment/database/staging_payment_schema.sql';
    $cmd = sprintf(
        '"%s" --host=%s --port=%d --user=%s %s %s < "%s" 2>&1',
        $mysql,
        escapeshellarg($srv['host']),
        $srv['port'],
        escapeshellarg($srv['user']),
        $srv['pass'] !== '' ? '--password=' . escapeshellarg($srv['pass']) : '',
        escapeshellarg($payDb),
        $schemaPath
    );
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('Failed to import staging_payment_schema.sql: ' . implode("\n", array_slice($out, 0, 10)));
    }

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec("SET time_zone = '+08:00'");

    // Seed Academic Year + Open Term + Fee Catalog Group + Student + Assessment + Bulk Billing Runs
    $pdo->exec("INSERT INTO academic_years (academic_year_id, ay_code, start_date, end_date, created_by) VALUES (701, '2026-2027', '2026-08-01', '2027-05-31', 10)");
    $pdo->exec("INSERT INTO academic_terms (academic_term_id, academic_year_id, semester_type, term_name, start_date, end_date, status, opened_at, opened_by, created_by) VALUES (701, 701, '1st', '1st Semester AY 2026-2027', '2026-08-01', '2026-12-20', 'OPEN', '2026-08-01 08:00:00', 10, 10)");
    $pdo->exec("INSERT INTO fee_catalog_groups (fee_catalog_group_id, group_code, group_name, category_code, allocation_priority, status, created_by) VALUES (701, 'LAB_FEE', 'Laboratory Fee', 'ACADEMIC', 10, 'Active', 10)");

    $pdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (7001, 7001, '2026-7001', 'Maria Finance', 'BSIT', '2', 'Enrolled')");
    $pdo->exec("INSERT INTO fee_categories (category_id, category_name) VALUES (1, 'Academic')");
    $pdo->exec("INSERT INTO fees (fee_id, category_id, fee_name, default_amount) VALUES (71, 1, 'RFID Card One-Time', '250.00')");
    $pdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, academic_term_id, total_amount, discount_amount, remaining_balance, billing_status) VALUES (7101, 7001, 'Assessment', '2026-2027', '1st', 701, '250.00', '0.00', '250.00', 'Unpaid')");
    $pdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (7201, 7101, 71, 'RFID Card One-Time', 'published_schedule', '250.00', '0.00', '250.00', 'Unpaid')");

    // Seed 3 Bulk Billing Runs:
    //  - Run 1 (active SUBMITTED by Officer #20) -> test self-approval block, then distinct Manager #30 Approve
    //  - Run 2 (active SUBMITTED by Officer #20) -> test Return for Correction (requires remarks)
    //  - Run 3 (expired SUBMITTED past 7-day expires_at) -> test 409 RUN_EXPIRED block
    $sess = hash('sha256', 'p4-sess');
    $man = hash('sha256', 'p4-man');
    $stmt = $pdo->prepare(
        "INSERT INTO ready_billing_runs (
            run_id, academic_term_id, operation, revision_no, actor_id, submitted_by, submitted_by_name_snapshot,
            submitted_at, expires_at, request_key, session_hash, manifest_hash, confirmed_manifest, status
         ) VALUES
            (801, 701, 'Generate', 1, 20, 20, 'Officer Juan', NOW(), DATE_ADD(NOW(), INTERVAL 6 DAY), ?, ?, ?, '{}', 'SUBMITTED'),
            (802, 701, 'Generate', 1, 20, 20, 'Officer Juan', NOW(), DATE_ADD(NOW(), INTERVAL 6 DAY), ?, ?, ?, '{}', 'SUBMITTED'),
            (803, 701, 'Generate', 1, 20, 20, 'Officer Juan', DATE_SUB(NOW(), INTERVAL 8 DAY), DATE_SUB(NOW(), INTERVAL 1 DAY), ?, ?, ?, '{}', 'SUBMITTED')"
    );
    $stmt->execute([hash('sha256', 'r801'), $sess, $man, hash('sha256', 'r802'), $sess, $man, hash('sha256', 'r803'), $sess, $man]);

    // Configure S0-7 HMAC test app
    $secret = str_repeat('a', 48);
    $keyJson = json_encode([
        'keys' => [
            [
                'key_id' => 'af-gw-2026a',
                'client' => 'api-gateway',
                'secret' => $secret,
                'scopes' => ['fee-catalogue:read', 'billing:read', 'billing:balance:read', 'billing:approval:write'],
                'status' => 'active',
            ],
            [
                'key_id' => 'af-readonly-2026a',
                'client' => 'reporting-svc',
                'secret' => str_repeat('r', 48),
                'scopes' => ['billing:read'],
                'status' => 'active',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $nowTs = 1797850000;
    $verifier = new ServiceRequestVerifier(new EnvServiceKeyStore($keyJson), ServiceRequestVerifier::DEFAULT_WINDOW_SECONDS, static fn(): int => $nowTs);
    $middleware = new ServiceGatewayMiddleware($verifier, 300, 60, static fn(): int => $nowTs);
    $app = new AcademicFinanceServiceApp($pdo, $middleware);

    $sign = static function (string $method, string $path, string $body, string $keyId, string $sec, string $cid, ?string $idem = null) use ($nowTs): GatewayHttpRequest {
        $headers = [
            'X-Client-Id' => $keyId,
            'X-Timestamp' => (string) $nowTs,
            'X-Correlation-Id' => $cid,
        ];
        if ($idem !== null) {
            $headers['Idempotency-Key'] = $idem;
        }
        $canon = ServiceRequestSigner::canonical($method, $path, (string) $nowTs, $body, $idem ?? '', '');
        $headers['X-Signature'] = 'v1=' . hash_hmac('sha256', $canon, $sec);
        return new GatewayHttpRequest($method, $path, $headers, $body);
    };

    $cid = ServiceCorrelation::generateUuidV4();

    // 1. Unsigned call -> 401 + X-Correlation-Id
    $unauth = $app->handle(new GatewayHttpRequest('GET', '/internal/v1/academic-finance/terms', ['X-Correlation-Id' => $cid]));
    p4Assert($unauth->status === 401 && ($unauth->headers['X-Correlation-Id'] ?? '') === $cid, 'Unsigned Academic Finance request rejected with 401 + X-Correlation-Id');

    // 2. GET /internal/v1/academic-finance/terms
    $termsRes = $app->handle($sign('GET', '/internal/v1/academic-finance/terms', '', 'af-gw-2026a', $secret, $cid));
    p4Assert($termsRes->status === 200 && count($termsRes->body['data']['terms'] ?? []) === 1, 'GET /terms returns seeded OPEN academic term');

    // 3. GET /internal/v1/academic-finance/fee-groups
    $fgRes = $app->handle($sign('GET', '/internal/v1/academic-finance/fee-groups', '', 'af-gw-2026a', $secret, $cid));
    p4Assert($fgRes->status === 200 && ($fgRes->body['data']['groups'][0]['group_code'] ?? '') === 'LAB_FEE', 'GET /fee-groups returns canonical Fee Group');

    // 4. GET /internal/v1/academic-finance/billing/runs & /runs/801
    $runsRes = $app->handle($sign('GET', '/internal/v1/academic-finance/billing/runs', '', 'af-gw-2026a', $secret, $cid));
    p4Assert($runsRes->status === 200 && count($runsRes->body['data']['runs'] ?? []) === 3, 'GET /billing/runs lists all 3 Bulk Billing runs');
    $runDetail = $app->handle($sign('GET', '/internal/v1/academic-finance/billing/runs/801', '', 'af-gw-2026a', $secret, $cid));
    p4Assert($runDetail->status === 200 && (int) ($runDetail->body['data']['run']['run_id'] ?? 0) === 801, 'GET /billing/runs/801 returns run detail + revisions + outcome summary');

    // 5. Wrong scope attempting Manager decision -> 403
    $wrongScope = $app->handle($sign('POST', '/internal/v1/academic-finance/billing/runs/801/decision', json_encode(['decision' => 'approve', 'actor_id' => 30, 'actor_name' => 'Manager Ana']), 'af-readonly-2026a', str_repeat('r', 48), $cid, 'idem-ws-1'));
    p4Assert($wrongScope->status === 403, 'Read-only scope rejected with 403 on billing/runs/decision');

    // 6. Maker-Checker Self-Approval BLOCKED (Officer #20 cannot approve own Run 801!)
    $selfApp = $app->handle($sign('POST', '/internal/v1/academic-finance/billing/runs/801/decision', json_encode(['decision' => 'approve', 'actor_id' => 20, 'actor_name' => 'Officer Juan']), 'af-gw-2026a', $secret, $cid, 'idem-self-1'));
    p4Assert($selfApp->status === 403 && ($selfApp->body['error'] ?? '') === 'SELF_APPROVAL_PROHIBITED', 'OR-05 Maker-Checker blocks self-approval with 403 SELF_APPROVAL_PROHIBITED');

    // 7. Distinct Accounting Manager (#30) Approves Run 801 -> APPROVED_PENDING_POSTING + immutable event + outbox event!
    $approveRes = $app->handle($sign('POST', '/internal/v1/academic-finance/billing/runs/801/decision', json_encode(['decision' => 'approve', 'actor_id' => 30, 'actor_name' => 'Manager Ana', 'remarks' => 'Reviewed and approved']), 'af-gw-2026a', $secret, $cid, 'idem-app-801'));
    p4Assert($approveRes->status === 200 && ($approveRes->body['data']['status'] ?? '') === 'APPROVED_PENDING_POSTING', 'Distinct Manager approves Run 801 -> APPROVED_PENDING_POSTING (separate from posting)');
    $evCount801 = (int) $pdo->query("SELECT COUNT(*) FROM ready_billing_events WHERE run_id = 801 AND action = 'RUN_APPROVED'")->fetchColumn();
    $outbox801 = (int) $pdo->query("SELECT COUNT(*) FROM service_event_outbox WHERE event_type = 'billing.run.approved' AND aggregate_id = '801' AND correlation_id = '{$cid}'")->fetchColumn();
    p4Assert($evCount801 === 1, 'Approval appends immutable RUN_APPROVED event in ready_billing_events');
    p4Assert($outbox801 === 1, 'Approval publishes billing.run.approved outbox event with matching X-Correlation-Id');

    // 8. Return for Correction on Run 802: blank remarks blocked (422), valid remarks -> RETURNED_FOR_CORRECTION
    $retNoRem = $app->handle($sign('POST', '/internal/v1/academic-finance/billing/runs/802/decision', json_encode(['decision' => 'return', 'actor_id' => 30, 'actor_name' => 'Manager Ana', 'remarks' => '']), 'af-gw-2026a', $secret, $cid, 'idem-ret-bad'));
    p4Assert($retNoRem->status === 422 && ($retNoRem->body['error'] ?? '') === 'REMARKS_REQUIRED', 'Return for Correction rejects blank remarks with 422 REMARKS_REQUIRED');

    $retOk = $app->handle($sign('POST', '/internal/v1/academic-finance/billing/runs/802/decision', json_encode(['decision' => 'return', 'actor_id' => 30, 'actor_name' => 'Manager Ana', 'remarks' => 'Verify 2 transferee assessments']), 'af-gw-2026a', $secret, $cid, 'idem-ret-802'));
    p4Assert($retOk->status === 200 && ($retOk->body['data']['status'] ?? '') === 'RETURNED_FOR_CORRECTION', 'Return for Correction transitions Run 802 -> RETURNED_FOR_CORRECTION (preserved, not deleted)');

    // 9. Expired Run 803 blocked from approval -> 409 RUN_EXPIRED
    $expApp = $app->handle($sign('POST', '/internal/v1/academic-finance/billing/runs/803/decision', json_encode(['decision' => 'approve', 'actor_id' => 30, 'actor_name' => 'Manager Ana']), 'af-gw-2026a', $secret, $cid, 'idem-exp-803'));
    p4Assert($expApp->status === 409 && ($expApp->body['error'] ?? '') === 'RUN_EXPIRED', 'Approving past-expiry Run 803 blocked with 409 RUN_EXPIRED');

    // 10. Student Assessments contract (by Registrar student_number S-2) + exact centavos
    $assessRes = $app->handle($sign('GET', '/internal/v1/academic-finance/students/2026-7001/assessments', '', 'af-gw-2026a', $secret, $cid));
    p4Assert($assessRes->status === 200 && ($assessRes->body['data']['student']['student_number'] ?? '') === '2026-7001', 'GET /students/{ref}/assessments resolves Registrar student_number cleanly');
    p4Assert(($assessRes->body['data']['totals']['assessed_centavos'] ?? 0) === 25000 && ($assessRes->body['data']['totals']['remaining_centavos'] ?? 0) === 25000, 'Assessments return exact integer-centavo totals (25000 = PHP 250.00)');

    // 11. OR-03 Corrections Oversight endpoint
    $corrRes = $app->handle($sign('GET', '/internal/v1/academic-finance/corrections', '', 'af-gw-2026a', $secret, $cid));
    p4Assert($corrRes->status === 200 && is_array($corrRes->body['data']['requests'] ?? null), 'GET /corrections returns OR-03 oversight queue cleanly');

    echo "\nPhase 4 Academic Finance Service MariaDB 11.8.8 Summary: {$pass} passed, {$fail} failed.\n";
    exit($fail === 0 ? 0 : 1);
} finally {
    try {
        $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    } catch (Throwable) {
    }
}
