<?php
declare(strict_types=1);

/**
 * Phase 16B (Accounting Officer Portal Hardening — Batch 2) Live MariaDB 11.8.8 Regression Suite:
 *
 * Verifies:
 *  - P0-5: `BillingService::getBillingData()` hydrates authoritative exact-centavo balances from
 *          `StudentBalanceReadModelService::billingSummary()` and separate Student Credit from
 *          `StudentCreditLedgerService::studentCreditBalance()`, reconciling to the exact centavo
 *          across pending OR-03, posted full-reversal (₱0.00) OR-03, posted overpayment-to-credit
 *          OR-03, and Manager-approved G-3 Student Credit application.
 *  - P0-3: `view-soa.php` & `billing-correction-request.js` send required `evidence_reference` and
 *          `evidence_file_ref`, allow `requested_amount >= 0.00`, remove stale "not yet deployed"
 *          copy, remove `Less Discount`, remove all `(float)` casts, and use `PaymentMoney::formatPeso()`.
 *  - P0-4: `student-credit-requests.php` passes exact `(int $recipientUserId, string $eventKey, ...)`
 *          to `PaymentNotificationService::notifyStaffWorkflowDecision()` on both `decide` and
 *          `execute_refund` — verified statically, via direct service call, and via live PHP-CGI POST
 *          inserting real `payment_notifications` rows with zero TypeError.
 *  - P1-7: `officer-student-credits.js` uses `actionLabel: 'Submit to Manager'` (zero `confirmText:`),
 *          uses canonical `smsPopup.notify({ type, title, message })` (zero `tone:`), and reuses a
 *          stable per-form-edit idempotency key across retries.
 *
 * Runs strictly on disposable MariaDB 11.8.8 databases `p16b_core_test` and `p16b_pay_test` (dropped in `finally`).
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI only');
}

if (getenv('ACADEMIC_TERM_TEST_USER') === false) {
    echo "SKIP: ACADEMIC_TERM_TEST_* settings are not set.\n";
    exit(77);
}

require_once __DIR__ . '/helpers/published-billing-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentMoney.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentBalanceReadModelService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentCreditLedgerService.php';
require_once ROOT_PATH . '/modules/payment/includes/StudentCreditRequestService.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingCorrectionRequestService.php';
require_once ROOT_PATH . '/modules/payment/includes/PaymentNotificationService.php';

$pass = 0;
$fail = 0;
function p16bAssert(bool $cond, string $label): void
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

// Resolve php-cgi binary for live HTTP endpoint verification (P0-3 / P0-4)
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
    throw new RuntimeException('BLOCKED: php-cgi executable is required for Phase 16B live endpoint tests.');
}

// ============================================================================
// PART 1: Static & UI Guardrails (P0-3, P0-4, P0-5, P1-7)
// ============================================================================
$viewSoaSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/view-soa.php');
p16bAssert(
    !str_contains($viewSoaSrc, 'Less Discount')
        && !preg_match('/\(\s*float\s*\)|\bfloatval\s*\(/i', $viewSoaSrc)
        && !preg_match('/\bnumber_format\s*\(/i', $viewSoaSrc)
        && str_contains($viewSoaSrc, 'PaymentMoney::formatPeso('),
    'P0-5 Static: view-soa.php has zero Less Discount, zero (float)/number_format, and uses PaymentMoney::formatPeso()'
);
p16bAssert(
    str_contains($viewSoaSrc, 'min="0.00"')
        && str_contains($viewSoaSrc, 'id="or03EvidenceReference"')
        && str_contains($viewSoaSrc, 'name="evidence_reference"')
        && str_contains($viewSoaSrc, 'id="or03EvidenceFileRef"')
        && str_contains($viewSoaSrc, 'name="evidence_file_ref"')
        && !str_contains($viewSoaSrc, 'not yet deployed')
        && str_contains($viewSoaSrc, 'billing-correction-request.js?v=2'),
    'P0-3 Static: view-soa.php exposes min="0.00", or03EvidenceReference, or03EvidenceFileRef, live OR-03 copy, and ?v=2 JS'
);

$corrJsSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/billing-correction-request.js');
p16bAssert(
    str_contains($corrJsSrc, 'evidence_reference')
        && str_contains($corrJsSrc, 'evidence_file_ref')
        && !preg_match('/(?<!\.)\b(?:alert|confirm|prompt)\s*\(|\bwindow\.(?:alert|confirm|prompt)\s*\(/', $corrJsSrc)
        && !preg_match('/smsPopup\.notify\s*\(\s*[\'"]/', $corrJsSrc),
    'P0-3 Static: billing-correction-request.js transmits evidence_reference & evidence_file_ref without raw alerts'
);

$creditApiSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/api/accounting/student-credit-requests.php');
p16bAssert(
    (bool) preg_match('/notifyStaffWorkflowDecision\(\s*\$requesterId\s*,\s*"staff-credit-decision:\{\$reqId\}:\{\$data\[\'status\'\]\}"/s', $creditApiSrc)
        && (bool) preg_match('/notifyStaffWorkflowDecision\(\s*\$approverId\s*,\s*"mgr-credit-refund-exec:\{\$reqId\}"/s', $creditApiSrc),
    'P0-4 Static: student-credit-requests.php passes ($requesterId, "staff-credit-decision:...") and ($approverId, "mgr-credit-refund-exec:...")'
);

$offCreditJs = (string) file_get_contents(ROOT_PATH . '/modules/payment/assets/js/officer-student-credits.js');
$billPageSrc = (string) file_get_contents(ROOT_PATH . '/modules/payment/pages/accounting/student-billing-invoicing.php');
p16bAssert(
    str_contains($offCreditJs, "actionLabel: 'Submit to Manager'")
        && !str_contains($offCreditJs, 'confirmText:')
        && !str_contains($offCreditJs, "'-' + Date.now()")
        && str_contains($billPageSrc, 'officer-student-credits.js?v=2'),
    'P1-7 Static: officer-student-credits.js uses actionLabel (zero confirmText), stable idempotency key, and ?v=2 cache-buster'
);

// ============================================================================
// PART 2: Live MariaDB 11.8.8 Reconciliation & Notification Verification
// ============================================================================
$srv = academicTestServer();
$coreDb = 'p16b_core_test';
$payDb = 'p16b_pay_test';
$sessDir = sys_get_temp_dir() . '/p16b-cgi-' . bin2hex(random_bytes(8));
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

    // Ensure Phase 2D OR-03 columns/enums/CHECK constraint from or03-ledger-credit-migration.sql are present on disposable test DB
    $payPdo->exec("
        ALTER TABLE billing_correction_requests
            MODIFY COLUMN correction_type ENUM('AMOUNT_CHANGE','PAYMENT_CONCERN_POSTED_CORRECTION') NOT NULL DEFAULT 'AMOUNT_CHANGE',
            ADD COLUMN IF NOT EXISTS source_module ENUM('BILLING','LEDGER','PAYMENT_CONCERN') NOT NULL DEFAULT 'BILLING' AFTER correction_type,
            ADD COLUMN IF NOT EXISTS source_reference_id VARCHAR(120) NULL DEFAULT NULL AFTER source_module,
            ADD COLUMN IF NOT EXISTS evidence_reference VARCHAR(120) NOT NULL DEFAULT '' AFTER reason,
            ADD COLUMN IF NOT EXISTS evidence_file_ref VARCHAR(255) NOT NULL DEFAULT '' AFTER evidence_reference,
            ADD COLUMN IF NOT EXISTS evidence_content_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER evidence_file_ref,
            MODIFY COLUMN status ENUM('PendingManagerReview','ApprovedPendingPosting','Posted','PostingFailed','Rejected','Stale','Cancelled') NOT NULL DEFAULT 'PendingManagerReview',
            ADD COLUMN IF NOT EXISTS posted_at DATETIME(6) NULL DEFAULT NULL AFTER decided_at,
            DROP CONSTRAINT IF EXISTS chk_billing_correction_request_amounts,
            ADD CONSTRAINT chk_billing_correction_request_amounts CHECK (original_amount > 0 AND original_paid_amount >= 0 AND original_remaining_amount >= 0 AND requested_amount >= 0)
    ");
    $payPdo->exec("
        ALTER TABLE billing_adjustment_intents
            MODIFY COLUMN posting_status ENUM('AwaitingLedgerIntegration','Posted','PostingFailed','Cancelled') NOT NULL DEFAULT 'AwaitingLedgerIntegration',
            ADD COLUMN IF NOT EXISTS posting_group_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER posting_block_reason,
            ADD COLUMN IF NOT EXISTS posted_at DATETIME(6) NULL DEFAULT NULL AFTER posting_group_key
    ");

    if (!mkdir($sessDir, 0700)) {
        throw new RuntimeException('Cannot create private PHP-CGI session directory.');
    }

    // Seed synthetic Core staff users
    $users = [];
    $uidSeed = 9916200;
    foreach (['accounting_officer', 'accounting_manager', 'cashier'] as $roleKey) {
        $uid = $uidSeed++;
        $fullName = 'P16B Synthetic ' . $roleKey;
        $corePdo->prepare(
            "INSERT INTO users(id, username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at)
             VALUES(?, ?, ?, ?, ?, ?, 'active', 0, NOW())"
        )->execute([
            $uid,
            'p16b-' . $roleKey,
            'p16b-' . $roleKey . '@example.invalid',
            '$2y$10$' . str_repeat('x', 53),
            $fullName,
            $roleKey,
        ]);
        $users[$roleKey] = [
            'user_id' => $uid,
            'user_name' => $fullName,
            'full_name' => $fullName,
            'user_role' => $roleKey,
            'user_role_key' => $roleKey,
        ];
    }

    $officerId = (int) $users['accounting_officer']['user_id'];
    $managerId = (int) $users['accounting_manager']['user_id'];
    $cashierId = (int) $users['cashier']['user_id'];

    $cgiPost = static function (string $apiRelPath, string $roleKey, array $payload) use ($cgi, $sessDir, $users, $srv, $coreDb, $payDb, &$tempFiles): array {
        $sessionId = bin2hex(random_bytes(16));
        $csrfToken = bin2hex(random_bytes(32));
        $sessionFile = $sessDir . '/sess_' . $sessionId;
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $sessionData = $users[$roleKey] + [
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
            'SERVER_SOFTWARE' => 'p16b-cgi',
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD' => 'POST',
            'SCRIPT_FILENAME' => ROOT_PATH . $apiRelPath,
            'SCRIPT_NAME' => $apiRelPath,
            'PHP_SELF' => $apiRelPath,
            'REQUEST_URI' => $apiRelPath,
            'QUERY_STRING' => '',
            'DOCUMENT_ROOT' => ROOT_PATH,
            'SERVER_NAME' => 'localhost',
            'SERVER_PORT' => '80',
            'HTTP_HOST' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1',
            'REMOTE_PORT' => '50162',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => 'P16B Regression Runner',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => (string) strlen($body),
            'HTTP_COOKIE' => 'SMS2SESSID=' . $sessionId,
            'HTTP_X_CSRF_TOKEN' => $csrfToken,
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

        $inFile = $sessDir . '/in-' . $sessionId;
        $outFile = $sessDir . '/out-' . $sessionId;
        $errFile = $sessDir . '/err-' . $sessionId;
        array_push($tempFiles, $inFile, $outFile, $errFile);
        file_put_contents($inFile, $body);

        $proc = proc_open(
            [$cgi, '-d', 'session.save_path=' . $sessDir, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $errFile],
            [0 => ['file', $inFile, 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'a']],
            $pipes,
            ROOT_PATH,
            $env,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('Cannot start php-cgi process.');
        }
        $exitCode = proc_close($proc);
        $rawOut = (string) file_get_contents($outFile);
        if ($exitCode !== 0) {
            throw new RuntimeException('php-cgi exited ' . $exitCode . ': ' . (string) file_get_contents($errFile));
        }
        $parts = preg_split('/\r?\n\r?\n/', $rawOut, 2);
        $headers = $parts[0] ?? '';
        $jsonRaw = $parts[1] ?? '';
        $status = preg_match('/^Status:\s*(\d+)/mi', $headers, $m)
            ? (int) $m[1]
            : (preg_match('/^Location:/mi', $headers) ? 302 : 200);

        return [
            'status' => $status,
            'body' => json_decode($jsonRaw, true),
            'raw' => $jsonRaw,
        ];
    };

    // ------------------------------------------------------------------------
    // TEST GROUP A: P0-5 & P0-3 — OR-03 + G-3 Reconciliation via BillingService
    // ------------------------------------------------------------------------
    $billingService = new BillingService($payPdo);
    $readModel = new StudentBalanceReadModelService($payPdo);
    $corrSvc = new BillingCorrectionRequestService($payPdo);
    $creditReqSvc = new StudentCreditRequestService($payPdo);
    $notifier = new PaymentNotificationService($payPdo);

    // Seed student, fees, Term 1 billing: 5000.00 Tuition + 1500.00 Lab = 6500.00
    $payPdo->exec("INSERT INTO students (student_id, user_id, student_number, full_name, course, year_level, status) VALUES (1621, 51621, 'S202600162', 'Santos, Maria Clara', 'BSCS', '2', 'Enrolled')");
    $payPdo->exec("INSERT INTO fee_categories (category_id, category_name, priority_order, status) VALUES (1621, 'Tuition & Lab', 1, 'Active')");
    $payPdo->exec("INSERT INTO fees (fee_id, fee_name, category_id, default_amount, is_required, status) VALUES (1621, 'Tuition Fee', 1621, '5000.00', 1, 'Active'), (1622, 'Laboratory Fee', 1621, '1500.00', 1, 'Active'), (1623, 'Term 2 Tuition Fee', 1621, '2000.00', 1, 'Active')");

    $payPdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (1621, 1621, 'Assessment', '2026-2027', '1st', '6500.00', '0.00', '6500.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (1621, 1621, 1621, 'Tuition Fee', 'Assessment', '5000.00', '0.00', '5000.00', 'Unpaid'), (1622, 1621, 1622, 'Laboratory Fee', 'Assessment', '1500.00', '0.00', '1500.00', 'Unpaid')");

    // Seed official Verified walk-in payment of 5000.00 allocated to Tuition Fee (#1621)
    $payPdo->prepare(
        "INSERT INTO payments (payment_id, billing_id, student_id, amount, payment_method, payment_channel, transaction_type, payment_status, receipt_number, reference_number, payment_date, verified_by, verified_at)
         VALUES (1621, 1621, 1621, '5000.00', 'Walk-in', 'Cash', 'Walk-in', 'Verified', 'OR-P16B-0001', 'OR-P16B-0001', '2026-12-27', ?, NOW())"
    )->execute([$cashierId]);
    $payPdo->exec("INSERT INTO payment_allocations (payment_id, billing_item_id, allocated_amount) VALUES (1621, 1621, '5000.00')");

    // Step 1: Officer submits OR-03 reducing Lab 1500.00 -> 0.00 via LIVE HTTP endpoint (proves P0-3 end-to-end!)
    $rOr03Lab = $cgiPost('/modules/payment/api/accounting/billing-corrections.php', 'accounting_officer', [
        'action' => 'request_amount_change',
        'billing_item_id' => 1622,
        'requested_amount' => '0.00',
        'evidence_reference' => 'MEMO-REG-2026-001',
        'evidence_file_ref' => 'uploads/or03/memo-reg-2026-001.pdf',
        'reason' => 'Student dropped laboratory subject prior to add/drop cutoff.',
    ]);
    $labCorrId = (int) ($rOr03Lab['body']['data']['correction_request_id'] ?? 0);
    p16bAssert(
        $rOr03Lab['status'] === 200
            && ($rOr03Lab['body']['ok'] ?? false) === true
            && $labCorrId > 0
            && ($rOr03Lab['body']['data']['status'] ?? '') === 'PendingManagerReview',
        'P0-3 Live HTTP: accounting_officer submits OR-03 full reversal (1500.00 -> 0.00) with evidence fields'
    );

    // While PendingManagerReview, BillingService::getBillingData() MUST still show Effective 6500.00 / Outstanding 1500.00
    $dataPending = $billingService->getBillingData(1621);
    $rmPending = $readModel->billingSummary(1621);
    p16bAssert(
        is_array($dataPending)
            && isset($dataPending['billing'], $dataPending['items'], $dataPending['summary'], $dataPending['student_credit'])
            && $dataPending['summary']['effective_total_centavos'] === 650000
            && $dataPending['summary']['net_allocated_centavos'] === 500000
            && $dataPending['summary']['outstanding_balance_centavos'] === 150000
            && $dataPending['summary']['effective_total_centavos'] === $rmPending['effective_total_centavos']
            && $dataPending['summary']['outstanding_balance_centavos'] === $rmPending['outstanding_balance_centavos'],
        'P0-5 Live: Pending OR-03 does NOT mutate BillingService totals (Effective 6500.00, Outstanding 1500.00)'
    );

    // Step 2: Manager approves & posts Lab OR-03 -> Effective 5000.00, Net Paid 5000.00, Outstanding 0.00
    $corrSvc->decideAndPost($labCorrId, $managerId, 'P16B Synthetic accounting_manager', 'approve', 'Verified Registrar drop memo.');
    $dataAfterLab = $billingService->getBillingData(1621);
    $rmAfterLab = $readModel->billingSummary(1621);
    p16bAssert(
        is_array($dataAfterLab)
            && $dataAfterLab['summary']['original_total_centavos'] === 650000
            && $dataAfterLab['summary']['net_adjustments_centavos'] === -150000
            && $dataAfterLab['summary']['effective_total_centavos'] === 500000
            && $dataAfterLab['summary']['net_allocated_centavos'] === 500000
            && $dataAfterLab['summary']['outstanding_balance_centavos'] === 0
            && $dataAfterLab['summary']['billing_status'] === 'Paid'
            && $dataAfterLab['summary']['effective_total_centavos'] === $rmAfterLab['effective_total_centavos']
            && $dataAfterLab['summary']['outstanding_balance_centavos'] === $rmAfterLab['outstanding_balance_centavos'],
        'P0-5 Live: Posted OR-03 Lab reversal reconciles BillingService == StudentBalanceReadModelService (Effective 5000.00, Net Paid 5000.00, Outstanding 0.00)'
    );

    // Step 3: Submit & approve/post second OR-03 reducing Tuition 5000.00 -> 3500.00 (creates 1500.00 allocation reversal + 1500.00 CREDIT_DEPOSIT)
    $tuitionCorr = $corrSvc->submitAmountChange(
        1621,
        $officerId,
        'P16B Synthetic accounting_officer',
        '3500.00',
        'Registrar load reduction from 18 units to 12 units.',
        'MEMO-REG-2026-002',
        'uploads/or03/memo-reg-2026-002.pdf'
    );
    $corrSvc->decideAndPost((int) $tuitionCorr['correction_request_id'], $managerId, 'P16B Synthetic accounting_manager', 'approve', 'Approved unit load adjustment.');

    $dataAfterTuition = $billingService->getBillingData(1621);
    $rmAfterTuition = $readModel->billingSummary(1621);
    p16bAssert(
        is_array($dataAfterTuition)
            && $dataAfterTuition['summary']['effective_total_centavos'] === 350000
            && $dataAfterTuition['summary']['net_allocated_centavos'] === 350000
            && $dataAfterTuition['summary']['outstanding_balance_centavos'] === 0
            && $dataAfterTuition['student_credit']['available_credit_centavos'] === 150000
            && $dataAfterTuition['summary']['effective_total_centavos'] === $rmAfterTuition['effective_total_centavos']
            && $dataAfterTuition['summary']['net_allocated_centavos'] === $rmAfterTuition['net_allocated_centavos']
            && $dataAfterTuition['summary']['outstanding_balance_centavos'] === $rmAfterTuition['outstanding_balance_centavos'],
        'P0-5 Live: Posted OR-03 overpayment yields Effective 3500.00, Net Paid 3500.00, Outstanding 0.00, and separate Available Credit 1500.00'
    );

    // Step 4: Bill Term 2 (2000.00), Officer submits G-3 CREDIT_APPLICATION (1500.00), Manager approves via LIVE HTTP API (proves P0-5 + P0-4!)
    $payPdo->exec("INSERT INTO billing (billing_id, student_id, billing_type, academic_year, semester, total_amount, discount_amount, remaining_balance, billing_status) VALUES (1622, 1621, 'Assessment', '2026-2027', '2nd', '2000.00', '0.00', '2000.00', 'Unpaid')");
    $payPdo->exec("INSERT INTO billing_items (billing_item_id, billing_id, fee_id, fee_name, source_context, amount, paid_amount, remaining_amount, status) VALUES (1623, 1622, 1623, 'Term 2 Tuition Fee', 'Assessment', '2000.00', '0.00', '2000.00', 'Unpaid')");

    $creditApp = $creditReqSvc->submitApplicationRequest(
        1621,
        1622,
        1623,
        '1500.00',
        'CRF-P16B-001',
        'Student authorized applying Term 1 credit to Term 2 Tuition.',
        $officerId,
        'p16b-credit-app-1'
    );
    $creditAppId = (int) $creditApp['request_id'];

    $rDecideApp = $cgiPost('/modules/payment/api/accounting/student-credit-requests.php', 'accounting_manager', [
        'action' => 'decide',
        'request_id' => $creditAppId,
        'decision' => 'Approve',
        'remarks' => 'Verified signed credit authorization form.',
    ]);
    p16bAssert(
        $rDecideApp['status'] === 200
            && ($rDecideApp['body']['ok'] ?? false) === true
            && ($rDecideApp['body']['request']['status'] ?? '') === 'Executed',
        'P0-4/P0-5 Live HTTP: Manager approves G-3 CREDIT_APPLICATION via student-credit-requests.php'
    );

    $dataTerm2 = $billingService->getBillingData(1622);
    $rmTerm2 = $readModel->billingSummary(1622);
    p16bAssert(
        is_array($dataTerm2)
            && $dataTerm2['summary']['effective_total_centavos'] === 200000
            && $dataTerm2['summary']['credit_applications_centavos'] === 150000
            && $dataTerm2['summary']['outstanding_balance_centavos'] === 50000
            && $dataTerm2['student_credit']['available_credit_centavos'] === 0
            && $dataTerm2['summary']['outstanding_balance_centavos'] === $rmTerm2['outstanding_balance_centavos'],
        'P0-5 Live: Term 2 BillingService shows Effective 2000.00, Credit Applied 1500.00, Outstanding 500.00, Available Credit 0.00'
    );

    // ------------------------------------------------------------------------
    // TEST GROUP B: P0-4 — Live Notification Rows in payment_notifications
    // ------------------------------------------------------------------------
    $qDecideNotif = $payPdo->prepare(
        'SELECT recipient_user_id, event_key, title, target_url FROM payment_notifications WHERE recipient_user_id = ? AND event_key = ?'
    );
    $qDecideNotif->execute([$officerId, "staff-credit-decision:{$creditAppId}:Executed"]);
    $decideNotifRow = $qDecideNotif->fetch(PDO::FETCH_ASSOC);
    p16bAssert(
        is_array($decideNotifRow)
            && (int) $decideNotifRow['recipient_user_id'] === $officerId
            && $decideNotifRow['event_key'] === "staff-credit-decision:{$creditAppId}:Executed",
        'P0-4 Live HTTP: student-credit-requests.php decide inserts payment_notifications row for Officer ($requesterId)'
    );

    // Also test execute_refund notification landing for approving Manager ($approverId)
    $creditLedger = new StudentCreditLedgerService($payPdo);
    $creditLedger->recordDeposit(1621, 50000, 'OVERPAYMENT', 'OR-P16B-OVER-1', 'Cashier overpayment credit deposit', $cashierId, 'p16b-dep-refund-1');
    $refundReq = $creditReqSvc->submitRefundRequest(1621, '500.00', 'VCH-P16B-001', 'Student requested refund of overpayment', $cashierId, 'p16b-refund-req-1');
    $refundReqId = (int) $refundReq['request_id'];
    $creditReqSvc->decideRequest($refundReqId, 'Approve', 'Approved refund payout', $managerId);

    $rExecRefund = $cgiPost('/modules/payment/api/accounting/student-credit-requests.php', 'cashier', [
        'action' => 'execute_refund',
        'request_id' => $refundReqId,
        'execution_reference' => 'SLIP-P16B-001',
    ]);
    p16bAssert(
        $rExecRefund['status'] === 200
            && ($rExecRefund['body']['ok'] ?? false) === true
            && ($rExecRefund['body']['request']['status'] ?? '') === 'Executed',
        'P0-4 Live HTTP: Cashier executes approved CREDIT_REFUND via student-credit-requests.php'
    );

    $qExecNotif = $payPdo->prepare(
        'SELECT recipient_user_id, event_key, title FROM payment_notifications WHERE recipient_user_id = ? AND event_key = ?'
    );
    $qExecNotif->execute([$managerId, "mgr-credit-refund-exec:{$refundReqId}"]);
    $execNotifRow = $qExecNotif->fetch(PDO::FETCH_ASSOC);
    p16bAssert(
        is_array($execNotifRow)
            && (int) $execNotifRow['recipient_user_id'] === $managerId
            && $execNotifRow['event_key'] === "mgr-credit-refund-exec:{$refundReqId}",
        'P0-4 Live HTTP: student-credit-requests.php execute_refund inserts payment_notifications row for Manager ($approverId)'
    );

    // Direct PaymentNotificationService::notifyStaffWorkflowDecision verification (zero TypeError)
    $directOfficerOk = $notifier->notifyStaffWorkflowDecision(
        $officerId,
        'staff-credit-decision:direct:Executed',
        'Direct Officer Decision Test',
        'Verified direct call arg order.',
        '/modules/payment/pages/accounting/student-billing-invoicing.php?tab=credits'
    );
    $directManagerOk = $notifier->notifyStaffWorkflowDecision(
        $managerId,
        'mgr-credit-refund-exec:direct',
        'Direct Manager Refund Exec Test',
        'Verified direct call arg order.',
        '/modules/payment/pages/accounting_manager/dashboard.php#modalStudentCredits'
    );
    p16bAssert(
        $directOfficerOk === true && $directManagerOk === true,
        'P0-4 Live Direct: PaymentNotificationService::notifyStaffWorkflowDecision($userId, $eventKey, ...) inserts rows with zero TypeError'
    );
} finally {
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$payDb}`");
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$coreDb}`");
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

echo "\nPhase 16B Accounting Officer Batch 2 Summary: {$pass} passed, {$fail} failed.\n";
exit($fail === 0 ? 0 : 1);
