<?php
declare(strict_types=1);

/**
 * Phase 8 (Bank Reconciliation Service) TDD MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  1. Standalone `services/bank-reconciliation/` structure, Dockerfile, entrypoints, Compose wiring, and Obsidian Hub
 *  2. Zero PHP floats & V-01 clean (zero direct SQL writes to `payments`)
 *  3. S0-7 HMAC enforcement (`401` unsigned, `403` wrong scope, `200`/`201` signed + echoed `X-Correlation-Id`)
 *  4. AUB CSV Import (`POST /internal/v1/bank-reconciliation/statements/import`):
 *     - Atomic valid CSV import + candidate evaluation (`UNIQUE_SUGGESTION`, `NO_CANDIDATE`, `AMOUNT_DISCREPANCY`)
 *     - SHA-256 exact duplicate file rejection (`409 DUPLICATE_STATEMENT_FILE`)
 *     - Malformed CSV atomic rollback (`422 INVALID_STATEMENT_CSV`, zero orphaned statement/rows)
 *     - Overlapping statement import skips exact duplicate row and flags near-duplicate row for review
 *     - Emits `reconciliation.statement_imported` outbox event carrying `X-Correlation-Id`
 *  5. Matching & Exception Lifecycle:
 *     - Unique candidate is `Suggested` (NEVER auto-confirmed)
 *     - Manual `confirm-match` on `Pending` payment confirms match WITHOUT auto-posting/allocating/mutating `payments.payment_status`
 *     - `unlink-match` requires mandatory reason (`422` when empty) and restores reviewable state
 *     - `not-applicable` requires mandatory reason (`422` when empty) and resolves exception
 *     - 1-to-many shared bank row <-> multiple Payment Concerns (`link-concern` for 2 distinct concerns on 1 bank row)
 *  6. Statement Completion & Reopening:
 *     - `complete` is blocked (`422`) while any row remains unresolved/exception/suggested
 *     - Once all rows are confirmed/NA, `complete` succeeds (`Completed`) and emits `reconciliation.completed` outbox event
 *     - `reopen` rejects blank reason (`422`), succeeds with mandatory reason (`In Progress`), and preserves append-only audit trail
 *
 * Runs strictly on disposable MariaDB 11.8.8 database `p8_bank_recon_test` (dropped in finally).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

$root = dirname(__DIR__);
$pass = 0;
$fail = 0;

function p8Assert(bool $cond, string $label): void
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
    'services/bank-reconciliation/src/BankReconciliationServiceApp.php',
    'services/bank-reconciliation/public/index.php',
    'services/bank-reconciliation/public/health.php',
    'services/bank-reconciliation/public/.htaccess',
    'services/bank-reconciliation/Dockerfile',
    'services/bank-reconciliation/README.md',
];
$missing = [];
foreach ($requiredFiles as $rel) {
    $ok = is_file($root . '/' . $rel);
    p8Assert($ok, "File exists: {$rel}");
    if (!$ok) {
        $missing[] = $rel;
    }
}

$compose = is_file($root . '/docker-compose.yml') ? (string) file_get_contents($root . '/docker-compose.yml') : '';
p8Assert(str_contains($compose, 'svc-bank-reconciliation:'), 'docker-compose.yml defines svc-bank-reconciliation');
p8Assert(str_contains($compose, 'SVC_BANK_RECONCILIATION_URL:'), 'web-gateway defines SVC_BANK_RECONCILIATION_URL');

if ($missing !== []) {
    echo "\nPhase 8 Bank Reconciliation RED Summary: {$pass} passed, {$fail} failed (RED expected before implementation).\n";
    exit(1);
}

require_once $root . '/services/_shared/bootstrap.php';
require_once $root . '/services/bank-reconciliation/src/BankReconciliationServiceApp.php';
require_once $root . '/modules/payment/includes/PaymentConcernWorkflowService.php';
require_once $root . '/modules/payment/includes/PaymentConcernAvailabilityService.php';

// Static hygiene: zero float, V-01 clean, scopes registered
$appSrc = (string) file_get_contents($root . '/services/bank-reconciliation/src/BankReconciliationServiceApp.php');
p8Assert(!preg_match('/\b(floatval|\(float\)|\(double\))\b/i', $appSrc), 'Zero PHP float casts in BankReconciliationServiceApp.php');
p8Assert(!preg_match('/\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?payments`?\b/i', $appSrc), 'V-01 clean: zero direct SQL writes to payments in BankReconciliationServiceApp.php');
foreach (['bank-recon:read', 'bank-recon:import', 'bank-recon:write'] as $scope) {
    p8Assert(in_array($scope, EnvServiceKeyStore::KNOWN_SCOPES, true), "EnvServiceKeyStore registers scope {$scope}");
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: Live MariaDB Phase 8 tests skipped because ACADEMIC_TERM_TEST_* env vars are not set.\n";
    exit($fail === 0 ? 77 : 1);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
$srv = academicTestServer();
$payDb = 'p8_bank_recon_test';

$rootPdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $srv['host'], $srv['port']),
    $srv['user'],
    $srv['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$p8RunSql = static function (string $db, string $sqlPath) use ($srv): void {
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

$secret = str_repeat('r', 40);
$now = 1798000000;
$keyStore = new EnvServiceKeyStore(json_encode([
    'keys' => [
        [
            'key_id' => 'gw-br-2026a',
            'client' => 'payment-gateway',
            'secret' => $secret,
            'scopes' => ['bank-recon:read', 'bank-recon:import', 'bank-recon:write'],
            'status' => 'active',
        ],
        [
            'key_id' => 'ro-br-2026a',
            'client' => 'reporting-reader',
            'secret' => $secret,
            'scopes' => ['bank-recon:read'],
            'status' => 'active',
        ],
    ],
], JSON_THROW_ON_ERROR));

$signReq = static function (
    string $method,
    string $path,
    string $rawBody,
    string $keyId,
    string $cid,
    string $idem = ''
) use ($secret, $now): GatewayHttpRequest {
    $canon = ServiceRequestSigner::canonical($method, $path, (string) $now, $rawBody, $idem, '');
    $sig = 'v1=' . hash_hmac('sha256', $canon, $secret);
    $headers = [
        'X-Client-Id' => $keyId,
        'X-Timestamp' => (string) $now,
        'X-Correlation-Id' => $cid,
        'X-Signature' => $sig,
    ];
    if ($idem !== '') {
        $headers['Idempotency-Key'] = $idem;
    }
    $parts = explode('?', $path, 2);
    $query = [];
    if (isset($parts[1])) {
        parse_str($parts[1], $query);
    }
    return new GatewayHttpRequest($method, $path, $headers, $rawBody, $query);
};

try {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("CREATE DATABASE `{$payDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $p8RunSql($payDb, $root . '/modules/payment/database/staging_payment_schema.sql');

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $srv['host'], $srv['port'], $payDb),
        $srv['user'],
        $srv['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->exec("SET time_zone = '+08:00'");

    // Seed student, billing, Official Verified payment, Pending payment, and 2 Concerns
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (8801, '2026-880001', 'Elena Cruz', 'BSIT', '2', 'Enrolled')");
    $sid1 = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO students (user_id, student_number, full_name, course, year_level, status) VALUES (8802, '2026-880002', 'Marco Reyes', 'BSCS', '3', 'Enrolled')");
    $sid2 = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO billing (student_id, academic_year, semester, billing_type, total_amount, remaining_balance, billing_status) VALUES ({$sid1}, '2026-2027', '1st', 'Assessment', 10000.00, 10000.00, 'Unpaid')");
    $bid1 = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date) VALUES ({$sid1}, {$bid1}, 'Payment Concern', 'Bank Transfer', 1500.00, 'Bank', 'AUB-OFF-801', 'Verified', '2026-12-18')");
    $payOfficial = (int) $pdo->lastInsertId();

    $pdo->exec("INSERT INTO payments (student_id, billing_id, transaction_type, payment_method, amount, payment_channel, reference_number, payment_status, payment_date) VALUES ({$sid1}, {$bid1}, 'Online', 'Online', 2200.00, 'Bank', 'AUB-PEND-802', 'Pending', '2026-12-18')");
    $payPending = (int) $pdo->lastInsertId();

    $avail = new PaymentConcernAvailabilityService($pdo);
    $avail->setOwnStatus(701, 'Officer Recon', 'accounting_officer', 'Available');
    $concernWf = new PaymentConcernWorkflowService($pdo);
    $c1 = $concernWf->submitConcern($sid1, '2026-880001', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-BR-801',
        'payment_date' => '2026-12-18',
        'claimed_amount' => '999.00',
        'description' => 'Bank deposit check 1',
    ]);
    $c2 = $concernWf->submitConcern($sid2, '2026-880002', [
        'concern_category' => 'Payment Not Reflected',
        'hellomoney_reference' => 'HM-BR-802',
        'payment_date' => '2026-12-18',
        'claimed_amount' => '999.00',
        'description' => 'Bank deposit check 2 (shared receipt)',
    ]);

    $verifier = new ServiceRequestVerifier($keyStore, 300, static fn(): int => $now);
    $middleware = new ServiceGatewayMiddleware($verifier);
    $app = new BankReconciliationServiceApp($pdo, $middleware);

    // 1. S0-7 HMAC Security: unsigned -> 401, wrong scope -> 403
    $cidAuth = '88888888-8888-4888-8888-888888888801';
    $res401 = $app->handle(new GatewayHttpRequest('GET', '/internal/v1/bank-reconciliation/transactions', ['x-correlation-id' => $cidAuth], '', []));
    p8Assert($res401->status === 401 && ($res401->headers['X-Correlation-Id'] ?? '') === $cidAuth, 'Unsigned GET /transactions returns 401 and echoes X-Correlation-Id');

    $importBodyEmpty = json_encode(['filename' => 'x.csv', 'csv_content' => '', 'uploader_id' => 701], JSON_THROW_ON_ERROR);
    $res403 = $app->handle($signReq('POST', '/internal/v1/bank-reconciliation/statements/import', $importBodyEmpty, 'ro-br-2026a', $cidAuth, 'idem-br-403'));
    p8Assert($res403->status === 403, 'Read-only key blocked with 403 on POST /statements/import');

    // 2. Malformed CSV -> 422 + atomic rollback (0 statements, 0 rows)
    $badCsv = "Date,Time,Reference,Description,Amount\n2026-12-18,09:00:00,AUB-BAD-1,Bad row,NOT_A_NUMBER\n";
    $badBody = json_encode(['filename' => 'bad.csv', 'csv_content' => $badCsv, 'uploader_id' => 701], JSON_THROW_ON_ERROR);
    $resBad = $app->handle($signReq('POST', '/internal/v1/bank-reconciliation/statements/import', $badBody, 'gw-br-2026a', '88888888-8888-4888-8888-888888888802', 'idem-br-bad'));
    $stmtCountAfterBad = (int) $pdo->query('SELECT COUNT(*) FROM bank_statements')->fetchColumn();
    p8Assert($resBad->status === 422 && $stmtCountAfterBad === 0, 'Malformed AUB CSV returns 422 and rolls back atomically (0 statements left)');

    // 3. Valid AUB CSV import with 3 rows (Official match suggestion, Pending match suggestion, Unmatched exception)
    $csv1 = implode("\n", [
        'Date,Time,Reference,Description,Amount',
        '2026-12-18,09:10:00,AUB-OFF-801,INSTAPAY 2026-880001 TUITION,1500.00',
        '2026-12-18,09:15:00,AUB-PEND-802,INSTAPAY 2026-880001 PENDING,2200.00',
        '2026-12-18,09:30:00,AUB-UNM-803,BANK SERVICE INTEREST CREDIT,999.00',
    ]) . "\n";
    $cidImp = '88888888-8888-4888-8888-888888888803';
    $impBody = json_encode(['filename' => 'aub_dec18_batch1.csv', 'csv_content' => $csv1, 'uploader_id' => 701], JSON_THROW_ON_ERROR);
    $resImp = $app->handle($signReq('POST', '/internal/v1/bank-reconciliation/statements/import', $impBody, 'gw-br-2026a', $cidImp, 'idem-br-imp1'));
    p8Assert($resImp->status === 201 && (int) ($resImp->body['data']['rows_imported'] ?? 0) === 3, 'Valid AUB CSV import returns 201 with 3 rows imported');
    $statementId = (int) ($resImp->body['data']['statement_id'] ?? 0);

    // Check outbox event for statement_imported
    $outboxImp = $pdo->prepare("SELECT correlation_id FROM service_event_outbox WHERE source_service = 'bank_reconciliation' AND event_type = 'reconciliation.statement_imported' AND aggregate_id = ?");
    $outboxImp->execute([(string) $statementId]);
    p8Assert((string) $outboxImp->fetchColumn() === $cidImp, 'Statement import emits reconciliation.statement_imported outbox event with X-Correlation-Id');

    // 4. Exact duplicate file rejected with 409 DUPLICATE_STATEMENT_FILE
    $resDup = $app->handle($signReq('POST', '/internal/v1/bank-reconciliation/statements/import', $impBody, 'gw-br-2026a', '88888888-8888-4888-8888-888888888804', 'idem-br-dup1'));
    p8Assert($resDup->status === 409 && ($resDup->body['error'] ?? '') === 'DUPLICATE_STATEMENT_FILE', 'Exact duplicate CSV file rejected with 409 DUPLICATE_STATEMENT_FILE');

    // 5. Overlapping statement skips exact duplicate row and flags near-duplicate row
    $csv2 = implode("\n", [
        'Date,Time,Reference,Description,Amount',
        '2026-12-18,09:10:00,AUB-OFF-801,INSTAPAY 2026-880001 TUITION,1500.00',
        '2026-12-18,09:10:00,AUB-OFF-801-RETRY,INSTAPAY 2026-880001 RETRY,1500.00',
    ]) . "\n";
    $impBody2 = json_encode(['filename' => 'aub_dec18_overlap.csv', 'csv_content' => $csv2, 'uploader_id' => 701], JSON_THROW_ON_ERROR);
    $resImp2 = $app->handle($signReq('POST', '/internal/v1/bank-reconciliation/statements/import', $impBody2, 'gw-br-2026a', '88888888-8888-4888-8888-888888888805', 'idem-br-imp2'));
    p8Assert(
        $resImp2->status === 201
            && (int) ($resImp2->body['data']['rows_skipped_exact_duplicate'] ?? 0) === 1
            && (int) ($resImp2->body['data']['rows_flagged_near_duplicate'] ?? 0) === 1,
        'Overlapping statement skips 1 exact duplicate row and flags 1 near-duplicate row'
    );

    // 6. Inspect transactions for statement 1 (unique candidates are Suggested, never auto-confirmed!)
    $resTx = $app->handle($signReq('GET', "/internal/v1/bank-reconciliation/transactions?statement_id={$statementId}", '', 'ro-br-2026a', '88888888-8888-4888-8888-888888888806'));
    $rows = $resTx->body['data']['rows'] ?? [];
    $byRef = [];
    foreach ($rows as $r) {
        $byRef[(string) $r['reference_number']] = $r;
    }
    p8Assert(
        $resTx->status === 200
            && ($byRef['AUB-OFF-801']['status'] ?? '') === 'Suggested'
            && ($byRef['AUB-PEND-802']['status'] ?? '') === 'Suggested'
            && ($byRef['AUB-UNM-803']['status'] ?? '') === 'Exception',
        'Unique candidates start as Suggested (never auto-confirmed); unmatched row starts as Exception'
    );

    $rowOffId = (int) $byRef['AUB-OFF-801']['id'];
    $rowPendId = (int) $byRef['AUB-PEND-802']['id'];
    $rowUnmId = (int) $byRef['AUB-UNM-803']['id'];

    // 7. Row detail & candidate payment search
    $resDetail = $app->handle($signReq('GET', "/internal/v1/bank-reconciliation/rows/{$rowOffId}", '', 'ro-br-2026a', '88888888-8888-4888-8888-888888888807'));
    p8Assert($resDetail->status === 200 && isset($resDetail->body['data']['row']['id']), 'GET /rows/{id} returns full bank row detail');

    $resSearch = $app->handle($signReq('GET', '/internal/v1/bank-reconciliation/payments/search?query=AUB-OFF-801', '', 'ro-br-2026a', '88888888-8888-4888-8888-888888888808'));
    p8Assert($resSearch->status === 200 && count($resSearch->body['data']['payments'] ?? []) >= 1, 'GET /payments/search finds candidate SMS2 payments');

    // 8. Complete statement MUST be blocked (409 Conflict) while unresolved rows/exceptions exist
    $compBody = json_encode(['actor_id' => 701, 'actor_role' => 'accounting_officer'], JSON_THROW_ON_ERROR);
    $resCompBlocked = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/statements/{$statementId}/complete", $compBody, 'gw-br-2026a', '88888888-8888-4888-8888-888888888809', 'idem-br-comp-blk'));
    p8Assert($resCompBlocked->status === 409 && ($resCompBlocked->body['error'] ?? '') === 'OPEN_EXCEPTIONS_BLOCK_COMPLETION', 'Complete statement blocked (409 OPEN_EXCEPTIONS_BLOCK_COMPLETION) while Suggested/Exception rows remain');

    // 9. Confirm match on Official payment and on Pending payment (Pending MUST stay Pending!)
    $cmOff = json_encode(['payment_id' => $payOfficial, 'actor_id' => 701, 'actor_role' => 'accounting_officer', 'notes' => 'Verified official AUB deposit'], JSON_THROW_ON_ERROR);
    $resCmOff = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$rowOffId}/confirm-match", $cmOff, 'gw-br-2026a', '88888888-8888-4888-8888-888888888810', 'idem-br-cmoff'));
    p8Assert($resCmOff->status === 200 && ($resCmOff->body['data']['status'] ?? '') === 'Matched', 'Confirm match on Official payment succeeds -> Matched');

    $cmPend = json_encode(['payment_id' => $payPending, 'actor_id' => 701, 'actor_role' => 'accounting_officer', 'notes' => 'Pending submission matched to bank'], JSON_THROW_ON_ERROR);
    $resCmPend = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$rowPendId}/confirm-match", $cmPend, 'gw-br-2026a', '88888888-8888-4888-8888-888888888811', 'idem-br-cmpend'));
    $pendStatusAfter = (string) $pdo->query("SELECT payment_status FROM payments WHERE payment_id = {$payPending}")->fetchColumn();
    p8Assert($resCmPend->status === 200 && $pendStatusAfter === 'Pending', 'Confirm match on Pending payment NEVER auto-posts or mutates payments.payment_status');

    // 10. Unlink requires mandatory reason, then succeeds and re-confirm works
    $unlinkBad = json_encode(['actor_id' => 701, 'actor_role' => 'accounting_officer', 'reason' => ''], JSON_THROW_ON_ERROR);
    $resUnlinkBad = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$rowOffId}/unlink-match", $unlinkBad, 'gw-br-2026a', '88888888-8888-4888-8888-888888888812', 'idem-br-ulbad'));
    p8Assert($resUnlinkBad->status === 422, 'Unlink match without mandatory reason returns 422');

    $unlinkOk = json_encode(['actor_id' => 701, 'actor_role' => 'accounting_officer', 'reason' => 'Re-verifying student receipt'], JSON_THROW_ON_ERROR);
    $resUnlinkOk = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$rowOffId}/unlink-match", $unlinkOk, 'gw-br-2026a', '88888888-8888-4888-8888-888888888813', 'idem-br-ulok'));
    p8Assert($resUnlinkOk->status === 200, 'Unlink match with mandatory reason succeeds');

    $resReConfirm = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$rowOffId}/confirm-match", $cmOff, 'gw-br-2026a', '88888888-8888-4888-8888-888888888814', 'idem-br-recm'));
    p8Assert($resReConfirm->status === 200, 'Re-confirming unlinked bank row succeeds');

    // 11. Link 1 shared bank row to 2 separate Payment Concerns (1-to-many)
    $link1 = json_encode(['concern_id' => (int) $c1['concern_id'], 'actor_id' => 701, 'actor_role' => 'accounting_officer', 'notes' => 'Shared bank deposit link 1'], JSON_THROW_ON_ERROR);
    $link2 = json_encode(['concern_id' => (int) $c2['concern_id'], 'actor_id' => 701, 'actor_role' => 'accounting_officer', 'notes' => 'Shared bank deposit link 2'], JSON_THROW_ON_ERROR);
    $resL1 = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$rowUnmId}/link-concern", $link1, 'gw-br-2026a', '88888888-8888-4888-8888-888888888815', 'idem-br-l1'));
    $resL2 = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$rowUnmId}/link-concern", $link2, 'gw-br-2026a', '88888888-8888-4888-8888-888888888816', 'idem-br-l2'));
    $linkCount = (int) $pdo->query("SELECT COUNT(*) FROM bank_statement_row_concerns WHERE bank_row_id = {$rowUnmId}")->fetchColumn();
    p8Assert($resL1->status === 200 && $resL2->status === 200 && $linkCount === 2, 'One shared bank_statement_rows record links cleanly to 2 Payment Concerns');

    // 12. Investigate exception + Mark Not Applicable (mandatory reason enforced)
    $invBody = json_encode(['actor_id' => 701, 'actor_role' => 'accounting_officer', 'notes' => 'Confirmed bank interest credit unrelated to tuition'], JSON_THROW_ON_ERROR);
    $resInv = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$rowUnmId}/investigate", $invBody, 'gw-br-2026a', '88888888-8888-4888-8888-888888888817', 'idem-br-inv'));
    p8Assert($resInv->status === 200, 'Investigate exception records notes');

    $naBad = json_encode(['actor_id' => 701, 'actor_role' => 'accounting_officer', 'reason' => ''], JSON_THROW_ON_ERROR);
    $resNaBad = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$rowUnmId}/not-applicable", $naBad, 'gw-br-2026a', '88888888-8888-4888-8888-888888888818', 'idem-br-nabad'));
    p8Assert($resNaBad->status === 422, 'Mark Not Applicable without mandatory reason returns 422');

    $naOk = json_encode(['actor_id' => 701, 'actor_role' => 'accounting_officer', 'reason' => 'Institutional bank interest credit — not student payment'], JSON_THROW_ON_ERROR);
    $resNaOk = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/rows/{$rowUnmId}/not-applicable", $naOk, 'gw-br-2026a', '88888888-8888-4888-8888-888888888819', 'idem-br-naok'));
    p8Assert($resNaOk->status === 200 && ($resNaOk->body['data']['status'] ?? '') === 'Not Applicable', 'Mark Not Applicable with reason resolves row to Not Applicable');

    // 13. Complete Statement -> Completed + outbox reconciliation.completed
    $cidComp = '88888888-8888-4888-8888-888888888820';
    $resCompOk = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/statements/{$statementId}/complete", $compBody, 'gw-br-2026a', $cidComp, 'idem-br-comp-ok'));
    $outboxComp = $pdo->prepare("SELECT correlation_id FROM service_event_outbox WHERE source_service = 'bank_reconciliation' AND event_type = 'reconciliation.completed' AND aggregate_id = ?");
    $outboxComp->execute([(string) $statementId]);
    p8Assert($resCompOk->status === 200 && ($resCompOk->body['data']['status'] ?? '') === 'Completed' && (string) $outboxComp->fetchColumn() === $cidComp, 'Statement completes cleanly and publishes reconciliation.completed outbox event with X-Correlation-Id');

    // 14. Reopen Statement (mandatory reason enforced, preserves audit history)
    $reopenBad = json_encode(['actor_id' => 701, 'actor_role' => 'accounting_officer', 'reason' => ''], JSON_THROW_ON_ERROR);
    $resReopenBad = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/statements/{$statementId}/reopen", $reopenBad, 'gw-br-2026a', '88888888-8888-4888-8888-888888888821', 'idem-br-robad'));
    p8Assert($resReopenBad->status === 422, 'Reopen statement without mandatory reason returns 422');

    $reopenOk = json_encode(['actor_id' => 701, 'actor_role' => 'accounting_officer', 'reason' => 'Audit review requested re-check of NA row'], JSON_THROW_ON_ERROR);
    $resReopenOk = $app->handle($signReq('POST', "/internal/v1/bank-reconciliation/statements/{$statementId}/reopen", $reopenOk, 'gw-br-2026a', '88888888-8888-4888-8888-888888888822', 'idem-br-rook'));
    p8Assert($resReopenOk->status === 200 && ($resReopenOk->body['data']['status'] ?? '') === 'Reopened', 'Reopen statement with mandatory reason transitions to Reopened');

    // 15. Statement Overview & Audit History
    $resOv = $app->handle($signReq('GET', "/internal/v1/bank-reconciliation/statements/{$statementId}/overview", '', 'ro-br-2026a', '88888888-8888-4888-8888-888888888823'));
    $resAud = $app->handle($signReq('GET', "/internal/v1/bank-reconciliation/audit?statement_id={$statementId}", '', 'ro-br-2026a', '88888888-8888-4888-8888-888888888824'));
    p8Assert($resOv->status === 200 && isset($resOv->body['data']['statement']['id']) && $resAud->status === 200 && count($resAud->body['data']['events'] ?? []) >= 6, 'Statement overview and append-only audit history preserved across complete + reopen');
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
}

echo "\nPhase 8 Bank Reconciliation Service MariaDB 11.8.8 Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
